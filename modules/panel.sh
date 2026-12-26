#!/usr/bin/env bash
# ==============================================================================
# panel.sh - Deploy the web management panel: PHP-FPM pool, .env, sudoers
#             privilege bridge, database admin account, Nginx vhost
# ==============================================================================

PANEL_ROOT="/opt/server-panel"
PANEL_POOL_SOCK="/run/php/panel.sock"
YP_INSTALLER_DIR="/opt/yuuka-installer"

# Keeps a permanent copy of this installer (ideally a live git clone) at
# YP_INSTALLER_DIR, independent of wherever the operator originally ran
# `install.sh` from - the `yp` CLI (installed below) sources modules/*.sh
# from this fixed location, so it keeps working even if the original
# clone directory is later moved or deleted. Runs on every install.sh
# execution (not state_mark-guarded) so both the copy and /usr/local/bin/yp
# stay in sync with whatever version of the code is currently running.
module_panel_setup_installer_copy() {
    log_step "Menyiapkan salinan installer permanen untuk CLI 'yp'"

    if [[ -d "${YP_INSTALLER_DIR}/.git" ]]; then
        if git -C "$YP_INSTALLER_DIR" pull >>"$INSTALL_LOG_FILE" 2>&1; then
            log_ok "${YP_INSTALLER_DIR} sudah ada (git clone), disinkronkan ke commit terbaru"
        else
            # A plain 'pull' fails outright on a non-fast-forward (e.g.
            # upstream history was rewritten/force-pushed - has happened
            # to this very repo) - fall back to a hard sync against
            # whatever the remote's current branch tip is, since this is
            # meant to be a disposable mirror of upstream, not a clone
            # with local commits worth preserving. Only if THIS also
            # fails (e.g. no network) do we actually give up and keep
            # stale content - previously that was the ONLY outcome for
            # any pull failure, silently leaving 'yp' (and the "Commit
            # installer" version shown in Settings) stuck on an old
            # commit with no visible error.
            local current_branch
            current_branch=$(git -C "$YP_INSTALLER_DIR" rev-parse --abbrev-ref HEAD 2>/dev/null || echo "master")
            if git -C "$YP_INSTALLER_DIR" fetch origin >>"$INSTALL_LOG_FILE" 2>&1 \
                && git -C "$YP_INSTALLER_DIR" reset --hard "origin/${current_branch}" >>"$INSTALL_LOG_FILE" 2>&1; then
                log_ok "${YP_INSTALLER_DIR} disinkronkan paksa ke origin/${current_branch} (git pull biasa gagal, kemungkinan riwayat upstream ditulis ulang)"
            else
                log_warn "git pull/fetch di ${YP_INSTALLER_DIR} gagal, melanjutkan dengan isi yang ada"
            fi
        fi
    elif [[ "$(realpath -m "$SCRIPT_DIR")" == "$(realpath -m "$YP_INSTALLER_DIR")" ]]; then
        log_ok "Installer sudah berjalan langsung dari ${YP_INSTALLER_DIR}"
    else
        local remote_url=""
        if command_exists git && git -C "$SCRIPT_DIR" rev-parse --is-inside-work-tree >/dev/null 2>&1; then
            remote_url=$(git -C "$SCRIPT_DIR" remote get-url origin 2>/dev/null || true)
        fi
        rm -rf "$YP_INSTALLER_DIR"
        mkdir -p "$(dirname "$YP_INSTALLER_DIR")"
        if [[ -n "$remote_url" ]] && git clone "$remote_url" "$YP_INSTALLER_DIR" >>"$INSTALL_LOG_FILE" 2>&1; then
            log_ok "Installer di-clone ke ${YP_INSTALLER_DIR} (independen dari ${SCRIPT_DIR})"
        else
            cp -a "$SCRIPT_DIR" "$YP_INSTALLER_DIR"
            log_ok "Installer disalin ke ${YP_INSTALLER_DIR} (tanpa histori git - 'yp update' perlu sync manual kalau bukan clone git)"
        fi
    fi

    # Install from YP_INSTALLER_DIR (not SCRIPT_DIR) - that's what `yp` will
    # actually source modules/*.sh from at runtime, so the installed binary
    # should always match that copy, not whatever SCRIPT_DIR happens to be.
    if [[ -f "${YP_INSTALLER_DIR}/yp" ]]; then
        install -m 755 "${YP_INSTALLER_DIR}/yp" /usr/local/bin/yp
        log_ok "CLI 'yp' terpasang di /usr/local/bin/yp"
    else
        log_warn "File 'yp' tidak ditemukan di ${YP_INSTALLER_DIR}, CLI tidak terpasang"
    fi
}

module_panel_deploy_files() {
    log_step "Deploy source panel ke ${PANEL_ROOT}"

    mkdir -p "$PANEL_ROOT"

    # Copy everything except storage/ (never overwrite existing runtime data/logs)
    # and .env (never overwrite existing secrets) on re-runs.
    rsync -a --exclude 'storage/' --exclude '.env' "${SCRIPT_DIR}/panel-src/" "${PANEL_ROOT}/" \
        2>>"$INSTALL_LOG_FILE" || cp -a "${SCRIPT_DIR}/panel-src/." "${PANEL_ROOT}/"

    mkdir -p "${PANEL_ROOT}/storage/logs" "${PANEL_ROOT}/storage/backups" "${PANEL_ROOT}/storage/sessions"

    chown -R panel:panel "$PANEL_ROOT"
    find "$PANEL_ROOT" -type d -exec chmod 750 {} \;
    find "$PANEL_ROOT" -type f -exec chmod 640 {} \;
    chmod 750 "${PANEL_ROOT}/scripts/panel-exec.sh" 2>/dev/null || true

    # storage/pma-signon (see modules/phpmyadmin.sh's
    # module_phpmyadmin_configure_fpm_pool) is shared with phpMyAdmin's own
    # dedicated FPM pool, which runs as 'panel' too (both sides must share
    # the same UID - PHP's 'files' session handler refuses to read a
    # session file whose owning UID doesn't match the reading process's
    # UID, no matter what the permission bits say). Re-asserted here in
    # case the blanket chmod/chown above ever runs against a directory
    # that predates this being owned panel:panel.
    if [[ -d "${PANEL_ROOT}/storage/pma-signon" ]]; then
        chown panel:panel "${PANEL_ROOT}/storage/pma-signon"
        chmod 770 "${PANEL_ROOT}/storage/pma-signon"
    fi

    # Nginx workers run as www-data, not panel - without this, group-only
    # 750/640 permissions above leave Nginx unable to even stat() the
    # document root (try_files runs in the Nginx worker, not in the
    # panel-user PHP-FPM pool), causing a hard 404 on every request.
    if id www-data &>/dev/null; then
        usermod -a -G panel www-data
    fi

    log_ok "File panel di-deploy ke ${PANEL_ROOT}"
    state_mark "panel:deployed"
}

module_panel_configure_fpm_pool() {
    log_step "Konfigurasi PHP-FPM pool khusus panel (PHP ${PHP_DEFAULT_VERSION})"

    # Only ONE PHP version may define this pool (fixed socket path) - see
    # php_fpm_pool_claim in lib.sh.
    php_fpm_pool_claim panel "$PHP_DEFAULT_VERSION"

    local pool_file="/etc/php/${PHP_DEFAULT_VERSION}/fpm/pool.d/panel.conf"

    write_file_if_changed "$pool_file" <<EOF
[panel]
user = panel
group = panel
listen = ${PANEL_POOL_SOCK}
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500

; /proc is included read-only so SystemService can read CPU/RAM/uptime
; stats (/proc/stat, /proc/meminfo, /proc/uptime) directly - these are
; virtual, world-readable kernel counters, not real user files. Disk usage
; and every other privileged/system operation still goes exclusively
; through panel-exec.sh via sudo (see app/services/Executor.php).
; /opt/server-panel-plugins (PluginService's PLUGIN_DIR, mirrors
; panel-exec.sh's own constant of the same name) is a SIBLING of
; PANEL_ROOT, not nested inside it - deliberately, so rsync redeploying
; the panel itself never touches installed plugins. Without it listed
; here too, PHP-FPM's own open_basedir silently blocks PluginService from
; ever reading a plugin's manifest.json/pages back after panel-exec.sh
; (running as root, unaffected by this PHP-level restriction) has
; already installed it - the install itself reports success, but the
; panel can never see the result ("Plugin terpasang tapi manifest tidak
; terbaca").
php_admin_value[open_basedir] = ${PANEL_ROOT}:/tmp:/proc:/opt/server-panel-plugins
php_admin_value[disable_functions] = exec,passthru,shell_exec,system,popen,pcntl_exec
php_admin_flag[allow_url_fopen] = off
; Set to a generous static ceiling, matching Nginx's client_max_body_size
; for the panel vhost - the REAL, admin-adjustable limit for File Manager
; uploads/ZIP-extract is FILEMANAGER_MAX_UPLOAD_MB in .env (checked in
; PHP before anything is written), not this ini value. This just needs to
; stay out of the way so changing .env alone is enough, without ever
; needing to touch php-fpm config or restart anything.
php_admin_value[upload_max_filesize] = 512M
php_admin_value[post_max_size] = 512M
php_admin_value[memory_limit] = 512M
; php_value (NOT php_admin_value) - pma_redirect.php needs to swap this at
; runtime via session_save_path() to bridge a signon session into
; phpMyAdmin's shared storage/pma-signon dir. php_admin_value locks the
; setting at PHP_INI_SYSTEM scope, silently ignoring any runtime
; ini_set()/session_save_path() override - the signon session ends up
; written here instead, mixed into the panel's own session store.
php_value[session.save_path] = ${PANEL_ROOT}/storage/sessions
php_admin_value[error_log] = ${PANEL_ROOT}/storage/logs/php-fpm-error.log
php_admin_flag[log_errors] = on
EOF

    # Some php-fpm package builds ship ProtectSystem=full (or stricter) on
    # the systemd unit itself, which mounts /etc (among others) read-only
    # inside a private mount namespace for the service AND every process
    # it spawns - INCLUDING panel-exec.sh invoked via sudo from a PHP-FPM
    # worker (sudo elevates uid/gid but does not escape the mount
    # namespace it inherited). Without this override, every panel
    # operation that writes under /etc (Nginx vhost create/enable/disable,
    # cron job create, Certbot certificate issuance) fails with a
    # confusing "Read-only file system" error - even though the exact same
    # panel-exec.sh command succeeds when run directly from an interactive
    # root shell, which was never inside that namespace to begin with.
    # A systemd drop-in (not editing the vendor unit file, which package
    # updates would overwrite) re-opens exactly the /etc subpaths the
    # panel needs, leaving the rest of ProtectSystem=full's hardening
    # intact.
    local dropin_dir="/etc/systemd/system/php${PHP_DEFAULT_VERSION}-fpm.service.d"
    mkdir -p "$dropin_dir"
    # /etc/nginx and /etc/cron.d always exist by this point (nginx.sh and
    # cron are always installed). /etc/letsencrypt does NOT exist on a
    # tunnel-mode deployment that never ran Certbot - the "-" prefix marks
    # it optional, since systemd fails the ENTIRE unit start if any
    # non-prefixed ReadWritePaths= entry doesn't exist (this exact
    # oversight took a panel down on a tunnel-mode server before it was
    # caught and fixed here).
    #
    # /usr was added for the plugin system's trusted root-exec bridge
    # (see PLUGIN_DIR in panel-exec.sh) - a plugin's bin/*.sh may
    # legitimately need `apt-get install` (the WAF reference plugin does,
    # to install the ModSecurity Nginx connector), and ProtectSystem=full
    # otherwise mounts /usr read-only too, which surfaces as every dpkg
    # unpack step failing with "Read-only file system" (confirmed live -
    # apt found and "installed" the packages, dpkg just couldn't unpack
    # any of them). This does widen what a plugin could touch beyond /etc
    # alone, but plugins in this panel are ALREADY explicitly trusted with
    # full root via plugin-exec (an operator choice made before ever
    # installing one - see wiki/Plugin-Development.md) - this is that same
    # trust boundary, not a new one.
    write_file_if_changed "${dropin_dir}/panel-write-paths.conf" <<'EOF'
[Service]
ReadWritePaths=/etc/nginx /etc/cron.d -/etc/letsencrypt /usr
EOF
    systemctl daemon-reload

    systemctl restart "php${PHP_DEFAULT_VERSION}-fpm"
    log_ok "Pool 'panel' aktif pada php${PHP_DEFAULT_VERSION}-fpm (${PANEL_POOL_SOCK})"
    state_mark "panel:fpm_pool"
}

module_panel_write_env() {
    log_step "Menulis file konfigurasi .env panel"

    local env_file="${PANEL_ROOT}/.env"

    if [[ -f "$env_file" ]]; then
        log_ok ".env sudah ada, konfigurasi sebelumnya dipertahankan"
        state_mark "panel:env_written"
        return 0
    fi

    local app_key
    app_key=$(openssl rand -hex 32)

    # APP_URL/SESSION_SECURE_COOKIE start HTTP/off here on purpose - this
    # function only runs once, before SSL is even attempted (see
    # install.sh's step ordering). module_panel_sync_ssl_env() runs right
    # after every module_panel_run_all() and upgrades both to https/1 the
    # moment a real cert exists for PANEL_DOMAIN, so this is just the
    # honest starting state, never a value an operator needs to fix by hand.
    cat > "$env_file" <<EOF
APP_NAME="Yuuka Server Panel"
APP_ENV=production
APP_KEY=${app_key}
APP_URL=http://${PANEL_DOMAIN}
APP_DEPLOYMENT_MODE=${PANEL_DEPLOYMENT_MODE:-direct}

DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=${PANEL_APP_DB_NAME}
DB_USERNAME=${PANEL_APP_DB_USER}
DB_PASSWORD=${PANEL_APP_DB_PASS}

DB_PROVISIONER_USERNAME=${PANEL_DB_PROVISIONER_USER}
DB_PROVISIONER_PASSWORD=${PANEL_DB_PROVISIONER_PASS}

SESSION_LIFETIME=43200
SESSION_IDLE_TIMEOUT=3600
SESSION_REFRESH_DAYS=14
SESSION_SECURE_COOKIE=0

PANEL_EXEC_SCRIPT=${PANEL_ROOT}/scripts/panel-exec.sh
NODEAPPS_HOME=/home/nodeapps
NGINX_SITES_AVAILABLE=/etc/nginx/sites-available
NGINX_SITES_ENABLED=/etc/nginx/sites-enabled
ACME_WEBROOT=/var/www/_letsencrypt

LOG_PATH=${PANEL_ROOT}/storage/logs
BACKUP_PATH=${PANEL_ROOT}/storage/backups

FILEMANAGER_MAX_UPLOAD_MB=100
APP_INSTALLER_MAX_DOWNLOAD_MB=200
EOF

    chown panel:panel "$env_file"
    chmod 600 "$env_file"

    log_ok ".env dibuat dengan permission 600 (owner: panel)"
    state_mark "panel:env_written"
}

module_panel_setup_sudoers() {
    log_step "Konfigurasi jembatan privilese (sudoers) untuk panel-exec.sh"

    local exec_script="${PANEL_ROOT}/scripts/panel-exec.sh"
    chown root:root "$exec_script"
    chmod 700 "$exec_script"

    local sudoers_file="/etc/sudoers.d/panel-exec"
    local sudoers_content="panel ALL=(root) NOPASSWD: ${exec_script}
Defaults!${exec_script} !requiretty
Defaults!${exec_script} secure_path=\"/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin\""

    local tmp_sudoers
    tmp_sudoers=$(mktemp)
    echo "$sudoers_content" > "$tmp_sudoers"

    if visudo -c -f "$tmp_sudoers" >>"$INSTALL_LOG_FILE" 2>&1; then
        if [[ -f "$sudoers_file" ]] && cmp -s "$tmp_sudoers" "$sudoers_file"; then
            log_ok "sudoers rule sudah sesuai"
        else
            backup_path "$sudoers_file"
            cp "$tmp_sudoers" "$sudoers_file"
            chmod 440 "$sudoers_file"
            log_ok "sudoers rule dipasang: user 'panel' hanya boleh menjalankan ${exec_script} sebagai root, tanpa password"
        fi
    else
        die "sudoers rule tidak valid, instalasi dibatalkan demi keamanan. Cek log: $INSTALL_LOG_FILE"
    fi
    rm -f "$tmp_sudoers"

    state_mark "panel:sudoers"
}

module_panel_create_admin() {
    log_step "Membuat akun administrator pertama"

    if mysql -u root "$PANEL_APP_DB_NAME" -N -e "SELECT COUNT(*) FROM panel_users;" 2>/dev/null | grep -qv '^0$'; then
        log_ok "Sudah ada user panel terdaftar, lewati pembuatan admin"
        state_mark "panel:admin_created"
        return 0
    fi

    ask PANEL_ADMIN_USERNAME "Username administrator panel" "admin"
    ask PANEL_ADMIN_EMAIL_LOCAL "Email administrator" "$PANEL_ADMIN_EMAIL"
    ask_secret PANEL_ADMIN_PASSWORD "Password administrator (min 8 karakter)"

    local hash
    hash=$(php -r 'echo password_hash($argv[1], PASSWORD_BCRYPT);' "$PANEL_ADMIN_PASSWORD")

    local esc_user esc_email esc_hash
    esc_user=$(mysql_escape "$PANEL_ADMIN_USERNAME")
    esc_email=$(mysql_escape "$PANEL_ADMIN_EMAIL_LOCAL")
    esc_hash=$(mysql_escape "$hash")

    mysql -u root "$PANEL_APP_DB_NAME" -e \
        "INSERT INTO panel_users (username, email, password_hash, role, is_active, created_at) VALUES ('${esc_user}', '${esc_email}', '${esc_hash}', 'admin', 1, NOW());" \
        >>"$INSTALL_LOG_FILE" 2>&1 || die "Gagal membuat akun administrator"

    log_ok "Akun administrator '${PANEL_ADMIN_USERNAME}' dibuat"
    state_mark "panel:admin_created"
}

mysql_escape() {
    printf '%s' "$1" | sed "s/'/''/g; s/\\\\/\\\\\\\\/g"
}

module_panel_nginx_vhost() {
    log_step "Generate konfigurasi Nginx untuk Panel (${PANEL_DOMAIN})"

    local conf_file="${NGINX_SITES_AVAILABLE}/panel-${PANEL_DOMAIN}.conf"

    # phpMyAdmin "path" mode writes this snippet (module_phpmyadmin_generate_nginx
    # in modules/phpmyadmin.sh) but never touches the panel vhost itself -
    # since THIS function rewrites the panel vhost from scratch on every
    # install/update/repair, wiring it in here (instead of requiring a
    # manual `include` edit that a future regen would silently wipe) is
    # what makes it survive repeated 'yp repair panel' runs.
    local pma_include=""
    if [[ -f "${NGINX_SNIPPETS}/includes/phpmyadmin.conf" ]]; then
        pma_include="    include ${NGINX_SNIPPETS}/includes/phpmyadmin.conf;"
    fi

    # Same self-healing pattern as $pma_include above - modules/terminal.sh
    # writes this snippet but never touches the panel vhost itself.
    local terminal_include=""
    if [[ -f "${NGINX_SNIPPETS}/includes/terminal.conf" ]]; then
        terminal_include="    include ${NGINX_SNIPPETS}/includes/terminal.conf;"
    fi

    # Same self-healing pattern again - written by panel-exec.sh's
    # op_panel_basicauth_set/op_panel_security_entrance_set (Settings >
    # General in the panel UI), never by this function. auth_basic set
    # anywhere in the server block is inherited by every location
    # (including the PHP one) regardless of where in this block it's
    # declared - unlike terminal_include/pma_include this isn't its own
    # location, just a directive, so it's included at server level here.
    local basicauth_include=""
    if [[ -f "${NGINX_SNIPPETS}/includes/panel-basicauth.conf" ]]; then
        basicauth_include="    include ${NGINX_SNIPPETS}/includes/panel-basicauth.conf;"
    fi

    local security_entrance_include=""
    if [[ -f "${NGINX_SNIPPETS}/includes/security-entrance.conf" ]]; then
        security_entrance_include="    include ${NGINX_SNIPPETS}/includes/security-entrance.conf;"
    fi

    # Written by module_nginx_snippets (modules/nginx.sh) - see the comment
    # there. Same self-healing existence check, so regenerating this vhost
    # on a server that hasn't run the nginx module yet never produces a
    # dangling include.
    local php2shell_include=""
    if [[ -f "${NGINX_SNIPPETS}/php2shell-guard.conf" ]]; then
        php2shell_include="    include ${NGINX_SNIPPETS}/php2shell-guard.conf;"
    fi

    # Self-healing SSL detection: this decides both whether the vhost gets
    # an HTTPS listener at all AND (right below) whether location / needs
    # the Cloudflare-safe redirect guard - no caller-passed flag to keep in
    # sync with reality. Mirrors module_panel_sync_ssl_env()'s own check,
    # so both always agree regardless of call order/timing relative to SSL
    # issuance (which may succeed on this very run, on a later run, or
    # never, e.g. tunnel mode where TLS terminates at Cloudflare's edge).
    local cert_file="/etc/letsencrypt/live/${PANEL_DOMAIN}/fullchain.pem"

    # Cloudflare's "Flexible" SSL mode always connects to the ORIGIN over
    # plain HTTP, even for a visitor whose own browser reached Cloudflare's
    # edge over HTTPS - so in that mode, every real request lands on this
    # vhost's port 80, never 443. A location / that blindly 301'd straight
    # to https:// (the old behaviour) would bounce that already-secure
    # visitor right back here as ANOTHER plain-HTTP request: an infinite
    # loop (ERR_TOO_MANY_REDIRECTS - this is what broke /terminal).
    # Cloudflare's CF-Visitor header carries the visitor's REAL original
    # scheme regardless of proxy mode, so only redirect when we're BOTH
    # (a) on the plain-HTTP listener AND (b) CF-Visitor doesn't already
    # say https - i.e. genuine direct HTTP access, or Cloudflare in
    # Full/Strict mode (which talks to port 443 directly, so this rarely
    # even fires there). Left empty for the no-cert branch below, which
    # has nothing to redirect to yet anyway.
    #
    # The condition itself is computed via TWO 'map' blocks (below,
    # emitted before the server{} block, http{} context only) rather than
    # chained 'if's directly inside location / - a first version of this
    # fix used three sequential 'if's there and it broke the /terminal
    # clean-URL rewrite on a real deployment: requests to /terminal
    # started 301-redirecting to /terminal/ (nginx's OWN
    # add-a-trailing-slash redirect, not this guard - confirmed by the
    # Location header keeping scheme=http, and by /terminal.php requested
    # directly working fine), which then round-tripped forever against
    # location ^~ /terminal/'s own Sec-Fetch-Dest redirect back to
    # /terminal. Root cause: nginx's rewrite-module 'if' is documented to
    # interact unpredictably with try_files/named-location fallbacks
    # (later directives in the same location) once more than one is
    # stacked up - the notorious "IfIsEvil" nginx wiki gotcha. map{} runs
    # in an entirely separate phase before location matching even starts,
    # so it can't touch try_files/rewrite state at all - location / ends
    # up with exactly one 'if' again, same as before this feature existed.
    local https_redirect_guard=""
    local panel_https_redirect_maps=""
    if [[ -f "$cert_file" ]]; then
        https_redirect_guard="        if (\$panel_needs_https_redirect) { return 301 https://\$host\$request_uri; }
"
        panel_https_redirect_maps="map \$http_cf_visitor \$panel_cf_visitor_is_https {
    default 0;
    '~\"scheme\":\"https\"' 1;
}
map \"\$scheme:\$panel_cf_visitor_is_https\" \$panel_needs_https_redirect {
    default 0;
    http:0 1;
}
"
    fi

    # Shared between the plain-HTTP-only vhost and the merged HTTP+HTTPS
    # vhost below - captured once via command substitution so a literal
    # '$' written here (backslash-escaped, e.g. \$request_uri) survives as
    # a literal '$' in the variable's value. Interpolating ${panel_body}
    # into the OUTER heredoc further down does NOT re-expand it (bash
    # never rescans an already-substituted variable's contents for more
    # '$...'), so nginx's own variables stay untouched either way this
    # function branches.
    local panel_body
    panel_body=$(cat <<EOF
    include ${NGINX_SNIPPETS}/cloudflare-realip.conf;
${basicauth_include}
${php2shell_include}

    root ${PANEL_ROOT}/public;
    index index.php;

    access_log /var/log/nginx/panel-${PANEL_DOMAIN}-access.log;
    error_log  /var/log/nginx/panel-${PANEL_DOMAIN}-error.log;

    client_max_body_size 512m;

    location / {
${https_redirect_guard}        # Extension-less URLs: /nodejs serves nodejs.php directly (no
        # visible redirect), and any remaining hardcoded ".php" link (old
        # bookmark, an external reference) gets a visible 301 to the clean
        # form instead. \$request_uri (unlike \$uri) reflects what the
        # CLIENT actually requested and is untouched by the rewrite below,
        # which is what keeps this from looping - resolving /nodejs to the
        # real nodejs.php file underneath does NOT re-trigger this
        # redirect, only an externally requested *.php URL does.
        if (\$request_uri ~ "^(/[^?]*)\.php(\?.*)?\$") {
            return 301 \$1\$2;
        }
        # NOT 'try_files \$uri \$uri.php ...' - when try_files' OWN
        # existence check finds \$uri.php as a real file, nginx serves it
        # through its static-file path rather than handing off to the
        # .php\$ fastcgi location below, and static serving rejects
        # anything but GET/HEAD - every POST to a clean URL (e.g. the
        # login form) came back 405 Method Not Allowed (confirmed on a
        # real deployment). 'rewrite ... last' plus a named location is
        # the standard, method-safe way to do this: it always re-enters
        # full location matching for the rewritten URI, landing on the
        # fastcgi handler regardless of request method.
        try_files \$uri \$uri/ @clean_url;
    }

    location @clean_url {
        # -f a real on-disk check (not try_files, see above) - a
        # genuinely bogus/mistyped URL falls through to index.php exactly
        # like it always did, instead of handing PHP-FPM a script that
        # was never there.
        if (-f \$document_root\$uri.php) {
            rewrite ^ \$uri.php last;
        }
        rewrite ^ /index.php last;
    }

    # Server-Sent Events endpoints (real-time Node.js logs/stats, traffic
    # analysis - see app/helpers/sse.php) - matched BEFORE the generic PHP
    # location below by filename convention (anything ending in
    # _stream.php) so only these get fastcgi_buffering off. Left on
    # (default) for every other PHP script, where buffering the full
    # response before sending is harmless and avoids tying up a
    # slow-client connection against Nginx's buffer instead of PHP-FPM's.
    location ~ _stream\.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:${PANEL_POOL_SOCK};
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_buffering off;
        fastcgi_read_timeout 3600;
    }

    # Webhook auto-deploy (public/webhook.php): server git (GitHub, GitLab,
    # ...) tidak bisa mengisi Basic Auth panel, jadi auth_basic dilepas di
    # SINI SAJA - setiap request dibuktikan sendiri dengan HMAC/token per
    # webhook. Exact match, jadi menang dari location / dan .php\$ di
    # bawah; /webhook (URL yang ditampilkan panel) di-rewrite ke sini
    # sebelum fase akses, sehingga auth_basic off yang berlaku.
    location = /webhook {
        auth_basic off;
        rewrite ^ /webhook.php last;
    }
    location = /webhook.php {
        auth_basic off;
        client_max_body_size 6m;
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:${PANEL_POOL_SOCK};
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_read_timeout 60;
    }

    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:${PANEL_POOL_SOCK};
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_read_timeout 120;
    }

    location ~ /\.(?!well-known) { deny all; }
    location ~* ^/(app|storage|scripts|internal)/ { deny all; }

${pma_include}
${terminal_include}
${security_entrance_include}
    include ${NGINX_SNIPPETS}/security-headers.conf;
EOF
)

    if [[ -f "$cert_file" ]]; then
        # ONE server block for both ports (not a separate 80-only
        # redirect block like before) - required so this vhost has real
        # content to serve on port 80 too, for when the guard above
        # decides NOT to redirect (Cloudflare Flexible mode). nginx only
        # performs the TLS handshake on listeners flagged 'ssl', so the
        # ssl_certificate/ssl_protocols directives below are simply
        # inert for the plain port 80 listener - completely standard.
        write_file_if_changed "$conf_file" <<EOF
${panel_https_redirect_maps}
server {
    listen 80;
    listen [::]:80;
    listen 443 ssl http2;
    listen [::]:443 ssl http2;
    server_name ${PANEL_DOMAIN};

    ssl_certificate     ${cert_file};
    ssl_certificate_key /etc/letsencrypt/live/${PANEL_DOMAIN}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers HIGH:!aNULL:!MD5;

    include ${NGINX_SNIPPETS}/acme-challenge.conf;
${panel_body}
}
EOF
    else
        write_file_if_changed "$conf_file" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name ${PANEL_DOMAIN};

    include ${NGINX_SNIPPETS}/acme-challenge.conf;
${panel_body}
}
EOF
    fi

    ln -sf "$conf_file" "${NGINX_SITES_ENABLED}/panel-${PANEL_DOMAIN}.conf"

    if nginx -t >>"$INSTALL_LOG_FILE" 2>&1; then
        systemctl reload nginx
        if [[ -f "$cert_file" ]]; then
            log_ok "Nginx panel aktif untuk https://${PANEL_DOMAIN} (HTTP otomatis redirect ke HTTPS)"
        else
            log_ok "Nginx panel aktif untuk http://${PANEL_DOMAIN}"
        fi
    else
        die "Konfigurasi Nginx panel tidak valid. Cek: $INSTALL_LOG_FILE"
    fi

    state_mark "panel:nginx_vhost"
}

# Keeps .env's SESSION_SECURE_COOKIE/APP_URL truthful to whether the panel's
# own domain ACTUALLY has a working HTTPS listener right now (see
# module_panel_nginx_vhost() just above, which decides that from the exact
# same cert-file check). Without this, a 'Secure' session cookie served over
# plain HTTP is silently refused by every browser - the panel then LOOKS
# fine (login page renders, PHP never errors) but every successful login
# just bounces straight back to /login, because the cookie proving the
# session never actually got stored client-side. Runs unconditionally on
# every module_panel_run_all() call (install, update, 'yp repair panel') so
# this self-heals whichever direction reality just changed - SSL freshly
# issued, or a cert that expired/got removed.
module_panel_sync_ssl_env() {
    local env_file="${PANEL_ROOT}/.env"
    [[ -f "$env_file" ]] || return 0

    local cert_file="/etc/letsencrypt/live/${PANEL_DOMAIN}/fullchain.pem"
    local want_secure="0" want_proto="http"
    if [[ -f "$cert_file" ]]; then
        want_secure="1"
        want_proto="https"
    fi

    local cur_secure
    cur_secure=$(grep -m1 '^SESSION_SECURE_COOKIE=' "$env_file" | cut -d= -f2-)

    if [[ "$cur_secure" != "$want_secure" ]]; then
        sed -i "s|^SESSION_SECURE_COOKIE=.*|SESSION_SECURE_COOKIE=${want_secure}|" "$env_file"
        sed -i "s|^APP_URL=.*|APP_URL=${want_proto}://${PANEL_DOMAIN}|" "$env_file"
        log_ok "Sinkronisasi .env ke status SSL nyata: SESSION_SECURE_COOKIE=${want_secure}, APP_URL=${want_proto}://${PANEL_DOMAIN}"
    fi
}

module_panel_logrotate() {
    log_step "Konfigurasi logrotate untuk log panel"

    write_file_if_changed "/etc/logrotate.d/server-panel" <<EOF
${PANEL_ROOT}/storage/logs/*.log {
    daily
    rotate 14
    compress
    delaycompress
    missingok
    notifempty
    create 0640 panel panel
}

/var/log/yuuka-installer/deployment.log {
    weekly
    rotate 8
    compress
    delaycompress
    missingok
    notifempty
    create 0640 root adm
}
EOF
    log_ok "logrotate dikonfigurasi (retensi 14 hari)"
    state_mark "panel:logrotate"
}

module_panel_write_settings() {
    log_step "Menyimpan daftar versi PHP terinstall ke database panel"

    # PhpService (panel side) reads this from the settings table rather than
    # probing /etc/php directly, because the panel PHP-FPM pool's
    # open_basedir is intentionally locked to ${PANEL_ROOT}:/tmp only.
    local versions_csv
    versions_csv=$(IFS=,; echo "${PHP_INSTALLED_VERSIONS[*]}")

    # Node.js: sama alasannya (panel tidak boleh membaca nvm langsung). Hanya
    # bila modules/nodejs.sh ikut di-source (install.sh) - 'yp php/node ...'
    # menyegarkan nilai ini sendiri setiap kali versi ditambah/diganti.
    local node_csv="" node_def=""
    if declare -F module_nodejs_installed_majors >/dev/null; then
        node_csv=$(module_nodejs_installed_majors | paste -sd, -)
        node_def=$(module_nodejs_current_default || true)
    fi
    local node_sql=""
    if [[ "$node_csv" =~ ^[0-9,]+$ && "$node_def" =~ ^[0-9]*$ ]]; then
        node_sql=", ('node_installed_versions', '${node_csv}'), ('node_default_version', '${node_def}')"
    fi
    if declare -F module_python_installed_minors >/dev/null; then
        local py_csv
        py_csv=$(module_python_installed_minors | paste -sd, -)
        [[ "$py_csv" =~ ^[0-9.,]+$ ]] && node_sql+=", ('python_installed_versions', '${py_csv}')"
    fi
    if declare -F module_tools_version >/dev/null; then
        local tv t
        for t in go bun; do
            tv=$(module_tools_version "$t")
            [[ "$tv" =~ ^[0-9.]+$ ]] && node_sql+=", ('${t}_version', '${tv}')"
        done
    fi

    mysql -u root "$PANEL_APP_DB_NAME" -e \
        "INSERT INTO settings (setting_key, setting_value) VALUES ('php_installed_versions', '${versions_csv}'), ('php_default_version', '${PHP_DEFAULT_VERSION}')${node_sql}
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value);" \
        >>"$INSTALL_LOG_FILE" 2>&1 || log_warn "Gagal menyimpan daftar versi PHP ke database panel"

    log_ok "Versi PHP terdaftar di panel: ${versions_csv}"
    state_mark "panel:settings_written"
}

module_panel_health_check_cron() {
    log_step "Menjadwalkan health check runner (setiap menit)"

    write_file_if_changed "/etc/cron.d/panel-health-check" <<EOF
* * * * * panel /usr/bin/php${PHP_DEFAULT_VERSION} ${PANEL_ROOT}/scripts/health_check_runner.php >/dev/null 2>&1
EOF
    log_ok "Health check runner terjadwal via /etc/cron.d/panel-health-check"
    state_mark "panel:health_check_cron"
}

# ---------------------------------------------------------------------------
# Backup > Cloud Storage (Settings > Backup) - AWS CLI v2 is the client used
# to talk to any S3-compatible endpoint (real AWS S3, or Backblaze B2's own
# S3-compatible API via --endpoint-url) - see panel-exec.sh's
# op_backup_upload_s3. Installed via AWS's own bundled installer (a static
# binary, no Python dependency) rather than the outdated `awscli` apt
# package - this is AWS's own officially supported install path and works
# identically for both providers.
# ---------------------------------------------------------------------------
module_panel_install_awscli() {
    log_step "Memasang AWS CLI v2 (untuk Backup > Cloud Storage)"

    if command_exists aws; then
        log_ok "AWS CLI sudah terpasang ($(aws --version 2>&1 | head -1))"
        state_mark "panel:awscli_installed"
        return 0
    fi

    local tmp_dir
    tmp_dir=$(mktemp -d)
    if ! curl -fsSL "https://awscli.amazonaws.com/awscli-exe-linux-x86_64.zip" -o "${tmp_dir}/awscliv2.zip" >>"$INSTALL_LOG_FILE" 2>&1; then
        log_warn "Gagal mengunduh AWS CLI - fitur Backup > Cloud Storage tidak akan berfungsi sampai ini dipasang manual"
        rm -rf "$tmp_dir"
        return 0
    fi
    (cd "$tmp_dir" && unzip -q awscliv2.zip && ./aws/install) >>"$INSTALL_LOG_FILE" 2>&1
    rm -rf "$tmp_dir"

    if command_exists aws; then
        log_ok "AWS CLI v2 terpasang ($(aws --version 2>&1 | head -1))"
        state_mark "panel:awscli_installed"
    else
        log_warn "AWS CLI gagal terpasang - fitur Backup > Cloud Storage tidak akan berfungsi sampai ini dipasang manual"
    fi
}

# rclone is the client for the Google Drive backup target (see
# panel-exec.sh's op_backup_upload_gdrive) - Google's OAuth model has no
# static-API-key equivalent, so rclone (not this installer) is what the
# admin authenticates against Google with, once, on their own machine.
# Installed via rclone's own official install script (single static
# binary, no package manager dependency).
module_panel_install_rclone() {
    log_step "Memasang rclone (untuk Backup > Cloud Storage > Google Drive)"

    if command_exists rclone; then
        log_ok "rclone sudah terpasang ($(rclone version 2>&1 | head -1))"
        state_mark "panel:rclone_installed"
        return 0
    fi

    if curl -fsSL https://rclone.org/install.sh | bash >>"$INSTALL_LOG_FILE" 2>&1; then
        log_ok "rclone terpasang ($(rclone version 2>&1 | head -1))"
        state_mark "panel:rclone_installed"
    else
        log_warn "rclone gagal terpasang - fitur Backup > Google Drive tidak akan berfungsi sampai ini dipasang manual"
    fi
}

# Same "cheap per-minute poll, skip if not due" design as the health check
# runner above - one fixed cron entry regardless of how many backup
# schedules exist, rather than a dynamic per-schedule cron file, since
# due-ness (elapsed time since last_run_at vs. the configured interval) is
# computed in PHP (BackupScheduleService::isDue()) - see that class for
# why cron step syntax alone can't express "every N months/years" exactly.
module_panel_backup_scheduler_cron() {
    log_step "Menjadwalkan backup scheduler (setiap menit)"

    write_file_if_changed "/etc/cron.d/panel-backup-scheduler" <<EOF
* * * * * panel /usr/bin/php${PHP_DEFAULT_VERSION:-8.3} ${PANEL_ROOT}/scripts/backup_scheduler_runner.php >/dev/null 2>&1
EOF
    log_ok "Backup scheduler terjadwal via /etc/cron.d/panel-backup-scheduler"
    state_mark "panel:backup_scheduler_cron"
}

module_panel_run_all() {
    module_panel_setup_installer_copy
    module_panel_deploy_files
    module_panel_configure_fpm_pool
    module_panel_write_env
    module_panel_setup_sudoers
    module_panel_create_admin
    module_panel_write_settings
    module_panel_nginx_vhost
    module_panel_sync_ssl_env
    module_panel_health_check_cron
    module_panel_install_awscli
    module_panel_install_rclone
    module_panel_backup_scheduler_cron
    module_panel_logrotate
}
