<?php
declare(strict_types=1);

/**
 * Low-level Nginx config builders + Executor wrappers. Callers (NginxService)
 * are responsible for validating domain/php-version/paths beforehand.
 */

/**
 * Must match exactly between a site's own `limit_req zone=X` reference and
 * the shared conf.d zone declaration (nginx_build_rate_limit_zones_config)
 * - both derive the name from the domain via this one function so they
 * can never drift apart. Hashed rather than a lossy character-replacement
 * scheme (e.g. stripping non-alnum) - two DIFFERENT domains like
 * "a.b.com" and "a-b.com" would otherwise both sanitize to the exact same
 * "zone_a_b_com", silently sharing one rate limit bucket between two
 * unrelated sites (or failing nginx -t outright on the duplicate zone
 * declaration).
 */
function nginx_rate_limit_zone_name(string $domain): string
{
    return 'zone_' . substr(md5(strtolower($domain)), 0, 12);
}

/** Same collision-safe hashing as nginx_rate_limit_zone_name() - sitewide (not per-IP) total connection cap. */
function nginx_conn_zone_name_total(string $domain): string
{
    return 'connt_' . substr(md5(strtolower($domain)), 0, 12);
}

/** Same collision-safe hashing as nginx_rate_limit_zone_name() - per-client-IP connection cap. */
function nginx_conn_zone_name_perip(string $domain): string
{
    return 'connip_' . substr(md5(strtolower($domain)), 0, 12);
}

/**
 * `limit_req_zone`/`limit_conn_zone` are only valid at http{} context,
 * never inside a single server{} block - every site's zones are declared
 * together in ONE shared file (conf.d, auto-included at http level by
 * Debian/Ubuntu's stock nginx.conf), fully regenerated from the current
 * DB state whenever any site's Traffic Control setting changes.
 * @param array<int,array{domain:string,rate_limit_enabled?:bool,rate_limit_rps?:int,max_conn_total?:int,max_conn_per_ip?:int}> $sites
 */
function nginx_build_rate_limit_zones_config(array $sites): string
{
    $lines = ["# Auto-generated - jangan edit manual, akan ditimpa dari Settings tiap situs"];
    $hasAny = false;
    foreach ($sites as $s) {
        if (!empty($s['rate_limit_enabled'])) {
            $zone = nginx_rate_limit_zone_name($s['domain']);
            $rps = max(1, (int) ($s['rate_limit_rps'] ?? 1));
            $lines[] = "limit_req_zone \$binary_remote_addr zone={$zone}:10m rate={$rps}r/s;";
            $hasAny = true;
        }
        if ((int) ($s['max_conn_total'] ?? 0) > 0) {
            $zone = nginx_conn_zone_name_total($s['domain']);
            $lines[] = "limit_conn_zone \$server_name zone={$zone}:10m;";
            $hasAny = true;
        }
        if ((int) ($s['max_conn_per_ip'] ?? 0) > 0) {
            $zone = nginx_conn_zone_name_perip($s['domain']);
            $lines[] = "limit_conn_zone \$binary_remote_addr zone={$zone}:10m;";
            $hasAny = true;
        }
    }
    if (!$hasAny) {
        return "# Tidak ada situs dengan Traffic Control aktif saat ini\n";
    }
    return implode("\n", $lines) . "\n";
}

/** @param array{extensions:string,referrers:string,response_code?:int,allow_empty_referer?:bool} $hotlink */
function nginx_build_hotlink_block(string $domain, array $hotlink): string
{
    // extensions is comma-separated (tag-chip UI, same convention Deny
    // Access uses) but nginx's regex alternation needs pipes.
    $extensionsCsv = trim($hotlink['extensions']) !== '' ? $hotlink['extensions'] : 'jpg,jpeg,png,gif,webp,svg,mp4,mp3,css,js';
    $extensions = str_replace(',', '|', $extensionsCsv);
    $referrers = array_values(array_filter(array_map('trim', explode("\n", (string) $hotlink['referrers']))));
    $allowList = implode(' ', array_merge([$domain, "*.{$domain}"], $referrers));
    $responseCode = (int) ($hotlink['response_code'] ?? 403);
    // "none" in valid_referers is what lets a request with NO Referer
    // header at all (direct access/curl) through - omitting it makes
    // hotlink protection strict enough to also reject those.
    $allowEmpty = ($hotlink['allow_empty_referer'] ?? true) ? 'none ' : '';

    return <<<CONF

    location ~* \.({$extensions})\$ {
        valid_referers {$allowEmpty}blocked {$allowList};
        if (\$invalid_referer) {
            return {$responseCode};
        }
        try_files \$uri =404;
    }
CONF;
}

/**
 * @param array{
 *   default_index?:string, custom_rewrite_rules?:string,
 *   redirect_target?:string, redirect_status_code?:int, redirect_include_uri_params?:bool,
 *   rate_limit?:array{rps:int,burst:int}|null,
 *   max_conn_total?:int, max_conn_per_ip?:int, max_bandwidth_kbps?:int,
 *   hotlink?:array{extensions:string,referrers:string}|null,
 *   reverse_proxies?:array<int,array{path_prefix:string,target_url:string,websocket_enabled?:bool,cache_enabled?:bool,send_domain?:string,show_proxy_path?:bool}>,
 *   limit_access?:array<int,array{path_prefix:string,htpasswd_path:string}>,
 *   deny_rules?:array<int,array{path_prefix:string,suffixes:string}>,
 *   ssl_enabled?:bool
 * } $options
 */
function nginx_build_php_site_config(string $domain, string $phpVersion, string $documentRoot, array $options = []): string
{
    // A full-site Redirect short-circuits everything else below - nothing
    // is actually served from disk for this domain, every request just
    // bounces onward. Still needs its own SSL branch though - a redirect
    // domain (e.g. old.com -> new.com) legitimately wants a valid cert too,
    // so the browser never sees a TLS warning before the redirect ever
    // fires.
    if (!empty($options['redirect_target'])) {
        $target = $options['redirect_target'];
        $statusCode = (int) ($options['redirect_status_code'] ?? 301);
        $uriSuffix = ($options['redirect_include_uri_params'] ?? true) ? '$request_uri' : '';
        if (empty($options['ssl_enabled'])) {
            $listenHttp = nginx_listen_http_with_fallback_ssl();
            return <<<CONF
server {
{$listenHttp}
    server_name {$domain};
    include snippets/acme-challenge.conf;
    return {$statusCode} {$target}{$uriSuffix};
}
CONF;
        }
        $sslDirectives = nginx_ssl_cert_directives($domain);
        $mainBlock = <<<CONF
server {
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name {$domain};
{$sslDirectives}
    return {$statusCode} {$target}{$uriSuffix};
}
CONF;
        return $mainBlock . "\n\n" . nginx_http_redirect_block($domain);
    }

    $ssl = !empty($options['ssl_enabled']);
    $sock = "/run/php/php{$phpVersion}-fpm.sock";
    $index = trim((string) ($options['default_index'] ?? '')) !== '' ? trim($options['default_index']) : 'index.php index.html';

    $extra = '';
    if (!empty($options['rate_limit'])) {
        $zone = nginx_rate_limit_zone_name($domain);
        $burst = max(0, (int) $options['rate_limit']['burst']);
        $extra .= "    limit_req zone={$zone} burst={$burst} nodelay;\n";
    }
    if ((int) ($options['max_conn_total'] ?? 0) > 0) {
        $zone = nginx_conn_zone_name_total($domain);
        $extra .= "    limit_conn {$zone} " . (int) $options['max_conn_total'] . ";\n";
    }
    if ((int) ($options['max_conn_per_ip'] ?? 0) > 0) {
        $zone = nginx_conn_zone_name_perip($domain);
        $extra .= "    limit_conn {$zone} " . (int) $options['max_conn_per_ip'] . ";\n";
    }
    if ((int) ($options['max_bandwidth_kbps'] ?? 0) > 0) {
        $extra .= "    limit_rate " . (int) $options['max_bandwidth_kbps'] . "k;\n";
    }
    if (!empty($options['hotlink'])) {
        $extra .= nginx_build_hotlink_block($domain, $options['hotlink']);
    }

    $rewriteBlock = '';
    if (!empty($options['custom_rewrite_rules'])) {
        $rewriteBlock = "\n    # Custom URL Rewrite (dari Settings > Traffic & Rewrite)\n    " . trim($options['custom_rewrite_rules']) . "\n";
    }

    $reverseProxyLocations = '';
    foreach ($options['reverse_proxies'] ?? [] as $rp) {
        // Show Proxy Path: ON (default) preserves the matched prefix in
        // the upstream request (proxy_pass with NO trailing slash/URI -
        // nginx passes the original URI through unchanged); OFF strips it
        // (trailing slash on proxy_pass makes nginx replace the matched
        // location prefix with that slash instead).
        $proxyTarget = !empty($rp['show_proxy_path']) ? $rp['target_url'] : rtrim($rp['target_url'], '/') . '/';
        $paramsSnippet = !empty($rp['websocket_enabled']) ? 'proxy-params.conf' : 'proxy-params-basic.conf';
        $sendDomain = ($rp['send_domain'] ?? '') !== '' ? $rp['send_domain'] : '$host';
        $cacheDirectives = !empty($rp['cache_enabled'])
            ? "        proxy_cache panel_proxy_cache;\n        proxy_cache_valid 200 302 10m;\n        proxy_cache_valid 404 1m;\n"
            : '';

        $reverseProxyLocations .= <<<LOC

    location {$rp['path_prefix']} {
        proxy_pass {$proxyTarget};
        include snippets/{$paramsSnippet};
        proxy_set_header Host {$sendDomain};
{$cacheDirectives}    }
LOC;
    }

    // Plain prefix location (not regex) - same convention as reverse
    // proxy locations above, so a path both proxied AND access-limited
    // isn't ambiguous about which "wins" (longest literal prefix, same
    // as nginx's own rule for non-regex locations).
    $limitAccessLocations = '';
    foreach ($options['limit_access'] ?? [] as $la) {
        $limitAccessLocations .= <<<LOC

    location {$la['path_prefix']} {
        auth_basic "Restricted Access";
        auth_basic_user_file {$la['htpasswd_path']};
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
LOC;
    }

    // Regex location (path prefix escaped so a literal "." in it can
    // never behave as a wildcard) - placed BEFORE the hotlink block below
    // so an extension deny rule always wins over hotlink protection's own
    // regex location when both would otherwise match the same request
    // (nginx picks the first matching regex location in file order).
    $denyLocations = '';
    foreach ($options['deny_rules'] ?? [] as $dr) {
        $escapedPath = preg_quote($dr['path_prefix'], '~');
        $suffixPattern = str_replace(',', '|', $dr['suffixes']);
        $denyLocations .= <<<LOC

    location ~* ^{$escapedPath}.*\.({$suffixPattern})\$ {
        deny all;
        return 403;
    }
LOC;
    }

    // SSL sites split into two server{} blocks: this one on 443 serving
    // the real site, plus a companion 80 block (appended below) that only
    // keeps ACME renewal alive and redirects everything else to https -
    // the acme-challenge include has no reason to live in the 443 block
    // since certbot's webroot method always talks to port 80.
    $listen = $ssl
        ? "    listen 443 ssl http2;\n    listen [::]:443 ssl http2;"
        : nginx_listen_http_with_fallback_ssl();
    $acmeInclude = $ssl ? '' : "    include snippets/acme-challenge.conf;\n";
    $sslDirectives = $ssl ? nginx_ssl_cert_directives($domain) . "\n" : '';
    $logSuffix = $ssl ? '-ssl' : '';

    $mainBlock = <<<CONF
server {
{$listen}
    server_name {$domain};
{$acmeInclude}{$sslDirectives}    include snippets/cloudflare-realip.conf;

    root {$documentRoot};
    index {$index};

    access_log /var/log/nginx/{$domain}{$logSuffix}-access.log;
    error_log  /var/log/nginx/{$domain}{$logSuffix}-error.log;
{$extra}
    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }
{$rewriteBlock}
    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:{$sock};
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
    }

    location ~ /\.(?!well-known) { deny all; }
{$denyLocations}{$limitAccessLocations}{$reverseProxyLocations}
    include snippets/security-headers.conf;
}
CONF;

    return $ssl ? $mainBlock . "\n\n" . nginx_http_redirect_block($domain) : $mainBlock;
}

/**
 * $proxyProfile (nodejs_apps.proxy_profile, see migration 2026101900):
 *   'default'   - snippets/proxy-params.conf apa adanya (perilaku lama).
 *   'streaming' - untuk AI gateway (9Router, App Installer): respons
 *                 di-stream token demi token selama bermenit-menit dan
 *                 request membawa konteks percakapan besar (sering >1 MB,
 *                 batas default Nginx). proxy_buffering off supaya tiap
 *                 chunk langsung diteruskan ke klien, timeout 15 menit,
 *                 body 100 MB. Header proxy ditulis inline (BUKAN include
 *                 proxy-params.conf + override) karena proxy_read_timeout/
 *                 proxy_send_timeout tidak boleh muncul dua kali di satu
 *                 context - nginx -t akan menolak "directive is duplicate".
 *
 * $apiPort (nodejs_apps.api_proxy_port): kalau diisi, /v1/ diteruskan ke
 * port lokal kedua itu, selalu dengan pengaturan streaming - dipakai API
 * server OpenAI-compatible Hermes, yang berjalan terpisah dari dashboard di
 * $port. `^~` supaya prefix ini menang atas location regex apa pun.
 *
 * $zdUpstream: nama upstream deploy tanpa jeda (nginx_zd_upstream_name()),
 * didefinisikan panel-exec.sh di conf.d - menggantikan 127.0.0.1:$port
 * supaya deploy bisa mengalihkan trafik ke port cadangan dengan reload.
 */
function nginx_build_nodejs_proxy_config(string $domain, int $port, bool $sslEnabled = false, string $proxyProfile = 'default', ?int $apiPort = null, ?string $zdUpstream = null): string
{
    $target = $zdUpstream !== null ? $zdUpstream : "127.0.0.1:{$port}";
    $listen = $sslEnabled
        ? "    listen 443 ssl http2;\n    listen [::]:443 ssl http2;"
        : nginx_listen_http_with_fallback_ssl();
    $acmeInclude = $sslEnabled ? '' : "    include snippets/acme-challenge.conf;\n";
    $sslDirectives = $sslEnabled ? nginx_ssl_cert_directives($domain) . "\n" : '';
    $logSuffix = $sslEnabled ? '-ssl' : '';

    $streamingDirectives = <<<CONF
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_cache_bypass \$http_upgrade;
        proxy_buffering off;
        proxy_request_buffering off;
        proxy_read_timeout 900s;
        proxy_send_timeout 900s;
CONF;

    if ($proxyProfile === 'streaming') {
        $bodyLimit = "    client_max_body_size 100m;\n";
        $proxyDirectives = $streamingDirectives;
    } else {
        $bodyLimit = '';
        $proxyDirectives = '        include snippets/proxy-params.conf;';
    }

    $apiLocation = '';
    if ($apiPort !== null) {
        $apiLocation = <<<CONF
    location ^~ /v1/ {
        proxy_pass http://127.0.0.1:{$apiPort};
        client_max_body_size 100m;
{$streamingDirectives}
    }


CONF;
    }

    $mainBlock = <<<CONF
server {
{$listen}
    server_name {$domain};
{$acmeInclude}{$sslDirectives}    include snippets/cloudflare-realip.conf;
{$bodyLimit}
    access_log /var/log/nginx/{$domain}{$logSuffix}-access.log;
    error_log  /var/log/nginx/{$domain}{$logSuffix}-error.log;

{$apiLocation}    location / {
        proxy_pass http://{$target};
{$proxyDirectives}
    }

    include snippets/security-headers.conf;
}
CONF;

    return $sslEnabled ? $mainBlock . "\n\n" . nginx_http_redirect_block($domain) : $mainBlock;
}

/**
 * Cloudflare for SaaS "Custom Hostnames": Cloudflare forwards traffic for
 * arbitrary customer-owned domains to a single fallback origin, so this
 * vhost can't be registered per-domain like every other site here - it
 * has to accept ANY Host header. `default_server` makes it nginx's
 * catch-all for this listen socket (only one site may hold this per
 * PORT, enforced in NginxService::findFreeWildcardPort()/wildcardSlots()
 * before this is ever written - each site gets its own dedicated port
 * so more than one wildcard slot can coexist, see migration
 * 2026072901) - `server_name _` alone does nothing without it, "_" isn't
 * special syntax, it's just a conventional placeholder hostname nobody
 * would ever actually send as a real Host header.
 */
/**
 * Port 80 keeps its historical bind-all-interfaces behavior (it's the
 * server's normal shared public HTTP port - every other site's traffic,
 * ACME challenges, etc already share this exact same listening socket,
 * and the very first wildcard slot deliberately being reachable via
 * direct IP access, not just through Cloudflare, is already documented,
 * pre-existing, accepted behavior). Every OTHER wildcard port is a
 * brand-new dedicated port that nothing else on the server binds to -
 * its only intended access path is its own dedicated Cloudflare Tunnel
 * instance connecting locally, so it's bound to loopback only. This is a
 * real security improvement, not just style: without it, each additional
 * wildcard slot would be a brand-new bare HTTP port wide open to the
 * entire internet, bypassing Cloudflare's proxy/WAF/TLS entirely.
 */
function nginx_wildcard_listen_directives(int $listenPort): string
{
    if ($listenPort === 80) {
        return "    listen 80 default_server;\n    listen [::]:80 default_server;";
    }
    return "    listen 127.0.0.1:{$listenPort} default_server;\n    listen [::1]:{$listenPort} default_server;";
}

/**
 * $listenPort is this wildcard SLOT's own dedicated local port - NOT
 * always 80. More than one site can hold a wildcard slot at once (see
 * migration 2026072901), each bound to a DIFFERENT $listenPort, which is
 * what makes that possible at all: nginx allows exactly one
 * default_server per listen address:PORT, but any number of DIFFERENT
 * ports may each have their own. Reaching a given slot from Cloudflare
 * still needs its own independent Tunnel instance whose Catch-All Rule
 * points at this exact port - see wiki/Fitur-Panel.md.
 */
function nginx_build_php_wildcard_site_config(string $phpVersion, string $documentRoot, int $listenPort): string
{
    $sock = "/run/php/php{$phpVersion}-fpm.sock";
    $listen = nginx_wildcard_listen_directives($listenPort);

    return <<<CONF
server {
{$listen}
    server_name _;

    include snippets/cloudflare-realip.conf;

    root {$documentRoot};
    index index.php index.html;

    access_log /var/log/nginx/wildcard-php-{$listenPort}-access.log;
    error_log  /var/log/nginx/wildcard-php-{$listenPort}-error.log;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:{$sock};
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
    }

    location ~ /\.(?!well-known) { deny all; }

    include snippets/security-headers.conf;
}
CONF;
}

/**
 * $appPort is the Node.js app's own PM2/proxy target port (unrelated to
 * $listenPort, this wildcard SLOT's dedicated local port) - same
 * multi-slot reasoning as nginx_build_php_wildcard_site_config() above.
 */
function nginx_build_nodejs_wildcard_proxy_config(int $appPort, int $listenPort, ?string $zdUpstream = null): string
{
    $listen = nginx_wildcard_listen_directives($listenPort);
    $target = $zdUpstream !== null ? $zdUpstream : "127.0.0.1:{$appPort}";

    return <<<CONF
server {
{$listen}
    server_name _;

    include snippets/cloudflare-realip.conf;

    access_log /var/log/nginx/wildcard-nodejs-{$listenPort}-access.log;
    error_log  /var/log/nginx/wildcard-nodejs-{$listenPort}-error.log;

    location / {
        proxy_pass http://{$target};
        include snippets/proxy-params.conf;
    }

    include snippets/security-headers.conf;
}
CONF;
}

/**
 * Listen lines for a domain whose Let's Encrypt certificate does NOT exist
 * yet: port 80 as before PLUS 443 with the server-wide self-signed fallback
 * certificate (snippets/yuuka-fallback-ssl.conf, created by panel-exec.sh's
 * ensure_fallback_ssl / modules/nginx.sh).
 *
 * Without the 443 listener, a domain behind Cloudflare's proxy with SSL
 * mode "Full" (Cloudflare -> origin over HTTPS) hit the HTTPS catch-all
 * (return 444, connection dropped) for as long as the certificate wasn't
 * issued yet - Cloudflare showed error 523/521/525 right after a site was
 * created, or for good when issuance failed. Now the site itself answers
 * on 443 from the first second; once the real certificate exists the
 * config is regenerated with ssl_enabled and this fallback disappears.
 * ("Full (strict)" still needs the real certificate - a self-signed one is
 * never trusted there.)
 */
function nginx_listen_http_with_fallback_ssl(): string
{
    return "    listen 80;\n    listen [::]:80;\n    listen 443 ssl http2;\n    listen [::]:443 ssl http2;\n    include snippets/yuuka-fallback-ssl.conf;";
}

/** Shared ssl_certificate/protocol/cipher directives - both PHP site and Node.js proxy configs point at the same Let's Encrypt path convention. */
function nginx_ssl_cert_directives(string $domain): string
{
    return <<<CONF
    ssl_certificate     /etc/letsencrypt/live/{$domain}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/{$domain}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers HIGH:!aNULL:!MD5;
CONF;
}

/** Companion 80 block for an SSL-enabled domain - keeps ACME renewal reachable and bounces everything else to https. */
function nginx_http_redirect_block(string $domain): string
{
    return <<<CONF
server {
    listen 80;
    listen [::]:80;
    server_name {$domain};
    include snippets/acme-challenge.conf;
    location / {
        return 301 https://\$host\$request_uri;
    }
}
CONF;
}

/**
 * Satu-satunya pintu penulisan vhost. Bila admin menyimpan konfigurasi manual untuk
 * vhost ini (tabel nginx_overrides, lihat NginxConfigService), isi manual itulah yang
 * ditulis - bukan hasil generator - supaya tidak tertimpa saat pengaturan situs diubah.
 * $abaikanOverride = true hanya dipakai NginxConfigService saat menyimpan override itu sendiri.
 */
function nginx_write_config(string $siteName, string $content, bool $abaikanOverride = false): array
{
    if (!$abaikanOverride) {
        $manual = NginxConfigService::override($siteName);
        if ($manual !== null) {
            $content = $manual;
        }
    }
    return Executor::run('nginx-write-config', [$siteName], $content, 20);
}

function nginx_read_config(string $siteName): array
{
    return Executor::run('nginx-read-config', [$siteName], null, 10);
}

function nginx_default_read(): array
{
    return Executor::run('nginx-default-read', [], null, 10);
}

function nginx_default_write(string $content): array
{
    return Executor::run('nginx-default-write', [], $content, 30);
}

function nginx_enable_site(string $siteName): array
{
    return Executor::run('nginx-enable', [$siteName], null, 20);
}

function nginx_disable_site(string $siteName): array
{
    return Executor::run('nginx-disable', [$siteName], null, 20);
}

function nginx_delete_site(string $siteName): array
{
    return Executor::run('nginx-delete', [$siteName], null, 20);
}

function nginx_reload(): array
{
    return Executor::run('nginx-reload', [], null, 20);
}

/** $content is "username:bcrypt-hash" - already hashed PHP-side (PASSWORD_BCRYPT), never a plaintext password. */
function nginx_write_htpasswd(string $id, string $content): array
{
    return Executor::run('nginx-write-htpasswd', [$id], $content, 20);
}

function nginx_delete_htpasswd(string $id): array
{
    return Executor::run('nginx-delete-htpasswd', [$id], null, 20);
}

/** Upstream deploy tanpa jeda milik satu aplikasi (lihat op_nginx_zd_upstream di panel-exec.sh). */
function nginx_zd_upstream_name(string $pm2Name): string
{
    if (!Validator::appName($pm2Name)) {
        throw new InvalidArgumentException('Nama aplikasi tidak valid');
    }
    return "yuuka_zd_{$pm2Name}";
}
