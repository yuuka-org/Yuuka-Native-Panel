#!/usr/bin/env bash
# ==============================================================================
# nginx.sh - Install & configure Nginx as the sole web server / reverse proxy
# ==============================================================================

NGINX_SITES_AVAILABLE="/etc/nginx/sites-available"
NGINX_SITES_ENABLED="/etc/nginx/sites-enabled"
NGINX_SNIPPETS="/etc/nginx/snippets"
ACME_WEBROOT="/var/www/_letsencrypt"

module_nginx_install() {
    log_step "Install Nginx"

    if command_exists nginx; then
        log_ok "Nginx sudah terinstall"
    else
        apt_install nginx
    fi

    mkdir -p "$NGINX_SITES_AVAILABLE" "$NGINX_SITES_ENABLED" "$NGINX_SNIPPETS" "$ACME_WEBROOT"
    chown -R www-data:www-data "$ACME_WEBROOT"

    # Remove default enabled site symlink only (keep the available file, user might reference it)
    if [[ -L "${NGINX_SITES_ENABLED}/default" ]]; then
        rm -f "${NGINX_SITES_ENABLED}/default"
        log_info "Default site nginx dinonaktifkan"
    fi

    service_enable_now nginx
    state_mark "nginx:installed"
}

module_nginx_snippets() {
    log_step "Menulis snippet konfigurasi Nginx bersama"

    write_file_if_changed "${NGINX_SNIPPETS}/security-headers.conf" <<'EOF'
# Shared security headers - included by generated site configs
add_header X-Content-Type-Options "nosniff" always;
add_header X-Frame-Options "SAMEORIGIN" always;
add_header X-XSS-Protection "1; mode=block" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;
EOF
    log_ok "snippets/security-headers.conf"

    write_file_if_changed "${NGINX_SNIPPETS}/acme-challenge.conf" <<EOF
# Shared Let's Encrypt HTTP-01 challenge location - included by every server block
location ^~ /.well-known/acme-challenge/ {
    # auth_basic is inherited from the server block regardless of location
    # ordering - the panel vhost can turn it on (Settings > General >
    # BasicAuth), and without this override Let's Encrypt's own renewal
    # requests here (which obviously carry no credentials) would get a 401
    # and cert auto-renewal would silently start failing. Harmless no-op
    # for every other vhost, which never sets auth_basic in the first place.
    auth_basic off;
    root ${ACME_WEBROOT};
    default_type "text/plain";
    try_files \$uri =404;
}
EOF
    log_ok "snippets/acme-challenge.conf"

    # php2shell (CVE-2026-109618) - lapisan depan untuk vhost yang body-nya
    # besar (panel: client_max_body_size 512m). Jalur eksploit memakai form
    # application/x-www-form-urlencoded dengan nama field raksasa supaya PHP
    # kehabisan memory_limit SAAT MEM-PARSE request - sebelum kode aplikasi
    # (termasuk cek login panel) sempat jalan. Upload sah di panel selalu
    # multipart (File Manager editor pun pakai FormData), jadi form
    # urlencoded >= 2 MB, atau yang tanpa Content-Length (chunked - browser
    # tidak pernah mengirim form begitu), ditolak di sini.
    #
    # Sengaja berdiri sendiri (set + if di level server, tanpa map di
    # conf.d): vhost yang meng-include-nya tidak pernah bisa gagal nginx -t
    # karena variabel map belum ada. Content-Type yang aneh (mengandung
    # ':') lolos (fail-open) - lebih baik daripada memblokir request sah.
    # Vhost situs & phpMyAdmin tidak butuh ini: tanpa client_max_body_size
    # mereka memakai batas bawaan Nginx 1 MB.
    write_file_if_changed "${NGINX_SNIPPETS}/php2shell-guard.conf" <<'EOF'
# php2shell (CVE-2026-109618) - dikelola modules/nginx.sh, jangan diedit manual.
set $yuuka_p2s "$request_method:$content_type:$content_length";
if ($yuuka_p2s ~* "^(POST|PUT|PATCH):application/x-www-form-urlencoded[^:]*:([2-9][0-9]{6}|[0-9]{8,})?$") {
    return 413;
}
EOF
    log_ok "snippets/php2shell-guard.conf"

    write_file_if_changed "${NGINX_SNIPPETS}/proxy-params.conf" <<'EOF'
# Shared reverse-proxy headers for Node.js applications
proxy_http_version 1.1;
proxy_set_header Upgrade $http_upgrade;
proxy_set_header Connection "upgrade";
proxy_set_header Host $host;
proxy_set_header X-Real-IP $remote_addr;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_cache_bypass $http_upgrade;
proxy_read_timeout 60s;
proxy_send_timeout 60s;
EOF
    log_ok "snippets/proxy-params.conf"

    # Non-WebSocket variant - Website Settings > Reverse Proxy lets an
    # admin turn WebSocket support OFF per-rule (some backends reject
    # unexpected Upgrade/Connection headers outright rather than ignoring
    # them) - everything else identical to proxy-params.conf above.
    write_file_if_changed "${NGINX_SNIPPETS}/proxy-params-basic.conf" <<'EOF'
# Same as proxy-params.conf but without WebSocket Upgrade/Connection
# headers - used when a Reverse Proxy rule has WebSocket Support off.
proxy_set_header Host $host;
proxy_set_header X-Real-IP $remote_addr;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
proxy_set_header X-Forwarded-Proto $scheme;
proxy_read_timeout 60s;
proxy_send_timeout 60s;
EOF
    log_ok "snippets/proxy-params-basic.conf"

    # Shared cache pool for Website Settings > Reverse Proxy's "Enable
    # Caching" toggle - ONE pool for every proxy rule across every site
    # that opts in (not per-rule), since proxy_cache_path can only be
    # declared at http{} context. Rules that don't enable caching are
    # completely unaffected - this only takes effect where a generated
    # location block explicitly adds `proxy_cache panel_proxy_cache;`.
    mkdir -p /var/cache/nginx/panel-proxy
    chown -R www-data:www-data /var/cache/nginx/panel-proxy
    write_file_if_changed "/etc/nginx/conf.d/panel-proxy-cache.conf" <<'EOF'
proxy_cache_path /var/cache/nginx/panel-proxy levels=1:2 keys_zone=panel_proxy_cache:10m max_size=1g inactive=60m use_temp_path=off;
EOF
    log_ok "conf.d/panel-proxy-cache.conf"

    # Cloudflare real-IP restoration (only meaningful if traffic comes via Cloudflare)
    write_file_if_changed "${NGINX_SNIPPETS}/cloudflare-realip.conf" <<'EOF'
# Trust Cloudflare edge IPs to restore real visitor IP from CF-Connecting-IP.
# Safe to include even when Cloudflare is not used - it only takes effect
# when the connecting IP actually matches one of the ranges below.
set_real_ip_from 173.245.48.0/20;
set_real_ip_from 103.21.244.0/22;
set_real_ip_from 103.22.200.0/22;
set_real_ip_from 103.31.4.0/22;
set_real_ip_from 141.101.64.0/18;
set_real_ip_from 108.162.192.0/18;
set_real_ip_from 190.93.240.0/20;
set_real_ip_from 188.114.96.0/20;
set_real_ip_from 197.234.240.0/22;
set_real_ip_from 198.41.128.0/17;
set_real_ip_from 162.158.0.0/15;
set_real_ip_from 104.16.0.0/13;
set_real_ip_from 104.24.0.0/14;
set_real_ip_from 172.64.0.0/13;
set_real_ip_from 131.0.72.0/22;
set_real_ip_from 2400:cb00::/32;
set_real_ip_from 2606:4700::/32;
set_real_ip_from 2803:f800::/32;
set_real_ip_from 2405:b500::/32;
set_real_ip_from 2405:8100::/32;
set_real_ip_from 2a06:98c0::/29;
set_real_ip_from 2c0f:f248::/32;
# Cloudflare Tunnel (cloudflared) meneruskan request dari mesin ini sendiri
# (127.0.0.1 / ::1) dengan header CF-Connecting-IP berisi IP asli pengunjung.
# Tanpa dua baris ini access log hanya mencatat 127.0.0.1. Aman: hanya proses
# lokal di server ini yang bisa menyambung dari alamat loopback.
set_real_ip_from 127.0.0.1;
set_real_ip_from ::1;
real_ip_header CF-Connecting-IP;
EOF
    log_ok "snippets/cloudflare-realip.conf"

    state_mark "nginx:snippets"
}

# Catch-all HTTPS (443). Tanpa ini, domain yang belum punya blok 443 sendiri
# (mis. website baru yang SSL-nya belum terbit, sementara Cloudflare/Tunnel
# menyambung ke origin lewat HTTPS) jatuh ke server block 443 PERTAMA - yaitu
# vhost panel - sehingga browser menampilkan HTML panel di domain website.
# Dengan default_server eksplisit, host tak dikenal ditutup (444) dan panel
# hanya melayani server_name-nya sendiri. Sertifikat self-signed hanya agar
# handshake bisa selesai; tidak pernah dipercaya klien.
# Self-signed fallback certificate + snippets/yuuka-fallback-ssl.conf.
# Mirrors panel-exec.sh's ensure_fallback_ssl() exactly (same paths) - used
# by the HTTPS catch-all below AND by every vhost whose Let's Encrypt
# certificate isn't issued yet (nginx_listen_http_with_fallback_ssl() in
# app/scripts/nginx.php).
module_nginx_fallback_ssl_cert() {
    local dir="/etc/nginx/ssl" snippet="/etc/nginx/snippets/yuuka-fallback-ssl.conf"
    command_exists openssl || return 1
    mkdir -p "$dir" /etc/nginx/snippets
    # CN generik (localhost): CN lama "yuuka-default" membuat server mudah
    # dikenali sebagai Yuuka Panel lewat scan TLS - sertifikat lama itu
    # dibuat ulang sekali.
    if [[ ! -s "${dir}/default.crt" || ! -s "${dir}/default.key" ]] \
        || openssl x509 -noout -subject -in "${dir}/default.crt" 2>/dev/null | grep -q 'yuuka-default'; then
        openssl req -x509 -nodes -newkey rsa:2048 -days 3650 -subj "/CN=localhost" \
            -keyout "${dir}/default.key" -out "${dir}/default.crt" >/dev/null 2>&1 || return 1
        chmod 600 "${dir}/default.key"
    fi
    write_file_if_changed "$snippet" <<EOF || true
# Dikelola Yuuka Panel - sertifikat sementara (self-signed) untuk domain yang
# sertifikat Let's Encrypt-nya belum terbit. Cukup untuk Cloudflare SSL "Full".
ssl_certificate     ${dir}/default.crt;
ssl_certificate_key ${dir}/default.key;
ssl_protocols TLSv1.2 TLSv1.3;
ssl_ciphers HIGH:!aNULL:!MD5;
EOF
}

# Vhost lama yang dibuat sebelum fallback 443 ada (hanya `listen 80`):
# tambahkan listener 443 + sertifikat sementara supaya Cloudflare (SSL
# "Full") tidak lagi kena catch-all 444 -> error 52x. Hanya menyentuh file
# yang digenerate panel (site-*/node-*) dengan tepat satu server block dan
# belum punya listen 443; dibatalkan seluruhnya kalau nginx -t gagal.
module_nginx_fallback_ssl_existing_vhosts() {
    [[ -s /etc/nginx/snippets/yuuka-fallback-ssl.conf ]] || return 0
    local f bak_dir
    local -a patched=()
    bak_dir=$(mktemp -d)
    for f in /etc/nginx/sites-available/site-*.conf /etc/nginx/sites-available/node-*.conf; do
        [[ -f "$f" ]] || continue
        grep -q 'listen[[:space:]]\+443' "$f" && continue
        [[ $(grep -c '^server[[:space:]]*{' "$f") -eq 1 ]] || continue
        [[ $(grep -c '^[[:space:]]*listen \[::\]:80;' "$f") -eq 1 ]] || continue
        cp -a "$f" "${bak_dir}/$(basename "$f")"
        sed -i 's|^\([[:space:]]*\)listen \[::\]:80;|&\n\1listen 443 ssl http2;\n\1listen [::]:443 ssl http2;\n\1include snippets/yuuka-fallback-ssl.conf;|' "$f"
        patched+=("$f")
    done
    if [[ ${#patched[@]} -eq 0 ]]; then
        rm -rf "$bak_dir"
        return 0
    fi
    if nginx -t >>"$INSTALL_LOG_FILE" 2>&1; then
        systemctl reload nginx 2>/dev/null || true
        log_ok "Listener HTTPS sementara ditambahkan ke ${#patched[@]} vhost yang SSL-nya belum terbit"
    else
        for f in "${patched[@]}"; do cp -a "${bak_dir}/$(basename "$f")" "$f"; done
        log_warn "Penambahan listener HTTPS sementara membuat nginx -t gagal - dikembalikan"
    fi
    rm -rf "$bak_dir"
}

module_nginx_default_ssl_catchall() {
    local dir="/etc/nginx/ssl" conf="/etc/nginx/conf.d/00-yuuka-default-ssl.conf"
    command_exists openssl || { log_warn "openssl tidak ada, catch-all HTTPS dilewati"; return 0; }
    mkdir -p /etc/nginx/conf.d
    module_nginx_fallback_ssl_cert || { log_warn "Gagal membuat sertifikat default, catch-all HTTPS dilewati"; return 0; }
    # default_server 443 milik konfigurasi lain (manual) -> jangan bentrok.
    if grep -rlsE "listen[^;]*443[^;]*default_server" /etc/nginx/sites-enabled/ /etc/nginx/conf.d/ 2>/dev/null \
        | grep -qv "00-yuuka-default-ssl.conf"; then
        log_info "default_server 443 sudah ada di konfigurasi lain, catch-all HTTPS dilewati"
        return 0
    fi
    write_file_if_changed "$conf" <<EOF
# Dikelola Yuuka Panel - host HTTPS tak dikenal tidak boleh jatuh ke vhost panel.
server {
    listen 443 ssl http2 default_server;
    listen [::]:443 ssl http2 default_server;
    server_name _;
    ssl_certificate     ${dir}/default.crt;
    ssl_certificate_key ${dir}/default.key;
    return 444;
}
EOF
    if nginx -t >>"$INSTALL_LOG_FILE" 2>&1; then
        systemctl reload nginx 2>/dev/null || true
        log_ok "Catch-all HTTPS (443) aktif: host tak dikenal tidak lagi menampilkan panel"
    else
        log_warn "Catch-all HTTPS membuat konfigurasi nginx tidak valid, dibatalkan"
        rm -f "$conf"
        nginx -t >>"$INSTALL_LOG_FILE" 2>&1 && systemctl reload nginx 2>/dev/null || true
    fi
}

module_nginx_hardening() {
    log_step "Menerapkan hardening dasar nginx.conf"

    local conf="/etc/nginx/nginx.conf"
    backup_path "$conf"

    if ! grep -q "server_tokens off" "$conf"; then
        sed -i '/http {/a \\tserver_tokens off;' "$conf"
        log_ok "server_tokens off ditambahkan"
    else
        log_ok "server_tokens off sudah dikonfigurasi"
    fi

    if nginx -t >>"$INSTALL_LOG_FILE" 2>&1; then
        systemctl reload nginx
        log_ok "nginx.conf valid, service di-reload"
    else
        log_error "nginx.conf tidak valid setelah perubahan, mengembalikan backup"
        die "Perbaiki konfigurasi nginx secara manual, backup tersedia di $BACKUP_ROOT"
    fi
    state_mark "nginx:hardened"
}

module_nginx_run_all() {
    module_nginx_install
    module_nginx_snippets
    module_nginx_hardening
    module_nginx_default_ssl_catchall
    module_nginx_fallback_ssl_existing_vhosts
}
