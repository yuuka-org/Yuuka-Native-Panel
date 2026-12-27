#!/usr/bin/env bash
# ==============================================================================
# panel-exec.sh - THE sole privilege boundary between the panel (running as
# the unprivileged 'panel' user) and root-level system operations.
#
# Invoked ONLY via: sudo /opt/server-panel/scripts/panel-exec.sh <subcommand> [args...]
# The sudoers rule (installed by modules/panel.sh) restricts the 'panel' user
# to executing exactly this script as root, nothing else.
#
# Design rules (do not weaken):
#   - Fixed whitelist of subcommands (case statement below). Unknown
#     subcommand => exit 2, nothing executed.
#   - Every argument is validated against a strict regex BEFORE use.
#   - No eval. No unquoted variable expansion in executed commands.
#   - File paths are always re-derived from validated identifiers and
#     confined under a fixed base directory (realpath prefix check) -
#     never taken as a raw path from the caller.
#   - Bulk content (nginx config, PM2 ecosystem file) is read from STDIN,
#     never from argv, to avoid argv-length/quoting foot-guns.
#   - Every invocation is appended to the audit log with timestamp, caller
#     uid and subcommand - never with secret payloads (env values, tokens).
# ==============================================================================

# --- Penjaga waktu & process group --------------------------------------------
# Executor (PHP) menghentikan sudo saat timeout-nya habis. sudo hanya
# meneruskan sinyal ke proses yang ia jalankan (skrip ini), bukan ke anak-
# anaknya (git, tar, mysqldump, certbot, pm2, ...), yang akan terus hidup
# sebagai yatim. Karena itu pekerjaan sebenarnya berjalan di bawah `timeout`,
# yang menjadi pemimpin process group-nya sendiri; proses ini (penjaga)
# mematikan seluruh group saat menerima TERM/INT/HUP. `timeout` juga memberi
# batas mutlak bila PHP-nya sendiri mati sebelum sempat menghentikan.
# Tidak aktif bila stdin terminal (root menjalankan langsung lewat SSH, bisa
# Ctrl-C) - group latar belakang tidak boleh membaca dari terminal.
PANEL_EXEC_HARD_LIMIT=3700
if [[ "${YUUKA_EXEC_GUARDED:-}" != "1" && ! -t 0 ]] && command -v timeout >/dev/null 2>&1; then
    export YUUKA_EXEC_GUARDED=1
    exec 3<&0
    timeout -k 10 "$PANEL_EXEC_HARD_LIMIT" /bin/bash "${BASH_SOURCE[0]}" "$@" <&3 3<&- &
    _guard_child=$!
    exec 3<&-
    _guard_stop() {
        trap '' TERM INT HUP
        kill -TERM -- "-${_guard_child}" 2>/dev/null || kill -TERM "$_guard_child" 2>/dev/null || true
        local _i
        for _i in 1 2 3 4 5 6 7 8 9 10; do
            kill -0 -- "-${_guard_child}" 2>/dev/null || exit 143
            sleep 0.5
        done
        kill -KILL -- "-${_guard_child}" 2>/dev/null || true
        exit 143
    }
    trap _guard_stop TERM INT HUP
    _guard_rc=0
    wait "$_guard_child" || _guard_rc=$?
    exit "$_guard_rc"
fi

set -euo pipefail
umask 027
# Never run in the caller's directory: tools probed as root below (WP-CLI
# reads wp-cli.yml with `require:` PHP files, Composer loads project
# plugins, go reads go.mod/toolchain) would otherwise execute whatever
# a writable current directory contains, as root.
cd / || exit 1

AUDIT_LOG="/opt/server-panel/storage/logs/panel-exec-audit.log"
NGINX_AVAILABLE="/etc/nginx/sites-available"
NGINX_ENABLED="/etc/nginx/sites-enabled"
NGINX_SNIPPETS="/etc/nginx/snippets"
# Per-rule htpasswd files for Website Settings > Limit Access - one file
# per rule (never shared across rules/sites), so a credential added for
# one path can never accidentally also work on another rule's path.
HTPASSWD_DIR="/etc/nginx/htpasswd"
WWW_BASE="/var/www"
NODEAPPS_BASE="/home/nodeapps/apps"
NODEAPPS_HOME="/home/nodeapps"
UV_BIN="/usr/local/bin/uv"
# Go / Bun (Sistem > Tools, modules/tools.sh): one root-owned system version each.
GO_BIN="/usr/local/go/bin/go"
BUN_BIN="/usr/local/bin/bun"
# uv-managed Python builds (modules/python.sh), installed by nodeapps itself.
PY_INSTALL_DIR="${NODEAPPS_HOME}/.local/share/uv/python"
# Live log for app "foo" is always ${PM2_LOG_DIR}/foo.log (see
# nodejs_build_ecosystem_config() - out_file AND error_file both point
# here, merging stdout+stderr into one file). Archived per-run files sit
# right next to it as ${PM2_LOG_DIR}/foo<17-digit-timestamp>.log, written
# by rotate_pm2_log() below.
PM2_LOG_DIR="/home/nodeapps/.pm2/logs"
BACKUP_BASE="/opt/server-panel/storage/backups"
ACME_WEBROOT="/var/www/_letsencrypt"
INSTALLER_DIR="/opt/yuuka-installer"
SELF_UPDATE_LOG="/opt/server-panel/storage/logs/self-update.log"
RUNTIME_TASK_LOG="/opt/server-panel/storage/logs/runtime-task.log"
# Deploy di background (pm2-deploy-start): job root-only + satu log per app.
DEPLOY_JOB_DIR="/opt/server-panel/storage/deploy-jobs"
DEPLOY_LOG_DIR="/opt/server-panel/storage/logs/deploy"
PANEL_SSL_APPLY_LOG="/opt/server-panel/storage/logs/ssl-apply.log"
# Mirrors modules/panel.sh's PANEL_ROOT/PANEL_POOL_SOCK exactly - this
# script is standalone (not sourced from modules/panel.sh), so these are
# duplicated constants rather than a shared include, matching how every
# other path in this file is already hardcoded rather than sourced.
PANEL_ROOT="/opt/server-panel"
PANEL_POOL_SOCK="/run/php/panel.sock"
BASICAUTH_HTPASSWD="/etc/nginx/panel.htpasswd"
# Plugin system - see op_plugin_exec() below for the trust model (an
# enabled plugin's OWN scripts run with full root privilege, by explicit
# operator choice over a sandboxed alternative). Never inside PANEL_ROOT
# itself (deploy's rsync target) - a plugin surviving `sudo bash
# update.sh` re-deploys is unrelated to that directory's own lifecycle.
PLUGIN_DIR="/opt/server-panel-plugins"

# Mirrors yp's own panel_vhost_file() - the panel vhost is the only file
# generated with this naming pattern (modules/panel.sh), so a glob is
# sufficient without needing to know PANEL_DOMAIN in this standalone script.
panel_vhost_file() {
    find "$NGINX_AVAILABLE" -maxdepth 1 -name 'panel-*.conf' 2>/dev/null | head -1
}

mkdir -p "$(dirname "$AUDIT_LOG")"
audit() {
    echo "$(date -Iseconds) uid=$(id -u) caller=${SUDO_USER:-unknown} subcommand=$1 status=$2" >> "$AUDIT_LOG"
}

fail() {
    echo "ERROR: $1" >&2
    audit "${SUBCOMMAND:-unknown}" "error:$1"
    exit 1
}

# ---------------------------------------------------------------------------
# Validators - exit non-zero (via fail) on mismatch
# ---------------------------------------------------------------------------
require_match() {
    local value="$1" pattern="$2" label="$3"
    [[ "$value" =~ $pattern ]] || fail "Argumen tidak valid untuk ${label}: '${value}'"
}

require_path_within() {
    # require_path_within <path> <base-dir>
    local path="$1" base="$2"
    local resolved
    resolved=$(realpath -m -- "$path")
    local resolved_base
    resolved_base=$(realpath -m -- "$base")
    case "$resolved" in
        "$resolved_base"/*) ;;
        *) fail "Path di luar batas yang diizinkan: $path" ;;
    esac
    printf '%s' "$resolved"
}

# Karakter pertama bukan '-' / '.': nama tidak pernah terbaca sebagai opsi perintah.
RE_SITENAME='^[a-zA-Z0-9_][a-zA-Z0-9._-]{0,199}$'
RE_APPNAME='^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,63}$'
RE_DOMAIN='^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+$'
# HTTPS only, deliberately - no git@host:path SSH form, which would need
# a deploy key provisioned for the www-data user (a whole separate
# credential-management surface not built here). A private repo is still
# reachable by embedding a token in the URL itself
# (https://user:TOKEN@host/...), which git supports natively.
# {1,200}, not a rounder/larger number - some regex engines' bounded-
# repetition (RE_DUP_MAX) silently fails to match ANYTHING once the
# upper bound crosses an implementation-defined ceiling (confirmed
# empirically: {1,256} already breaks in one environment tested against
# this exact codebase, {1,200} does not) - 200 is comfortably clear of
# that while still far more than any real git URL needs.
RE_GIT_URL='^https://[a-zA-Z0-9._~:/?#@!$&*+,;=%-]{1,200}$'
RE_GIT_BRANCH='^[a-zA-Z0-9._/-]{1,200}$'
RE_EMAIL='^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$'
RE_DBNAME='^[a-zA-Z0-9_]{1,64}$'
RE_LINES='^[0-9]{1,4}$'
RE_BYTE_OFFSET='^[0-9]{1,19}$'
RE_PORT='^[0-9]{1,5}$'
RE_PLUGIN_SLUG='^[a-z0-9][a-z0-9_-]{0,63}$'
RE_PLUGIN_SCRIPT='^[a-zA-Z0-9_-]{1,64}$'
RE_NODE_VERSION='^[0-9]{1,3}$'
# Mirrors Validator::buildCommand()/NodeService's own PHP-side regex - no
# shell metacharacters (;&|`$(){}<>) at all, so even though as_nodeapps
# below interpolates this into a `bash -lc "..."` string, it cannot be
# used to chain or inject additional commands.
RE_BUILD_COMMAND='^[a-zA-Z0-9_./ -]{1,255}$'
RE_PY_VERSION='^3\.1[0-9]$'
# pm2-deploy 5th arg: Python version (3.x), or the system-wide "go" / "bun".
RE_DEPLOY_RUNTIME='^(3\.1[0-9]|go|bun)$'
# Same whitelist op_service_status already enforces via its own case
# statement - factored into a regex here for op_service_restart, which is
# a mutating action and deserves the exact same explicit require_match
# pattern used everywhere else in this file.
RE_RESTARTABLE_SERVICE='^(nginx|mariadb|cloudflared|php7\.4-fpm|php8\.0-fpm|php8\.1-fpm|php8\.2-fpm|php8\.3-fpm|php8\.4-fpm)$'
RE_ENABLE_DISABLE='^(enable|disable)$'
RE_BASICAUTH_USERNAME='^[a-zA-Z0-9_.-]{3,64}$'
# PHP's password_hash($pw, PASSWORD_BCRYPT) format: $2y$<cost>$<53 chars> -
# validated here too (defense in depth) even though PHP already only ever
# sends its own freshly-computed hash, never a user-supplied string.
RE_BCRYPT_HASH='^\$2[abxy]\$[0-9]{2}\$[A-Za-z0-9./]{53}$'
RE_SECURITY_ENTRANCE_PATH='^[a-zA-Z0-9_-]{3,64}$'

# ---------------------------------------------------------------------------
# Nginx operations
# ---------------------------------------------------------------------------
op_nginx_test() {
    nginx -t
}

op_nginx_reload() {
    nginx -t
    systemctl reload nginx
}

# Mirrors modules/nginx.sh's module_nginx_fallback_ssl_cert() exactly. Vhosts
# whose Let's Encrypt certificate isn't issued yet still listen on 443 with
# this self-signed certificate (nginx_listen_http_with_fallback_ssl()), so
# Cloudflare SSL "Full" reaches the site instead of the 444 catch-all.
# Created on demand here so a server installed before this existed doesn't
# fail `nginx -t` on the include.
ensure_fallback_ssl() {
    local dir="/etc/nginx/ssl" snippet="${NGINX_SNIPPETS}/yuuka-fallback-ssl.conf"
    # CN generik (localhost): CN lama "yuuka-default" membuat server mudah
    # dikenali sebagai Yuuka Panel lewat scan TLS - sertifikat lama itu
    # dibuat ulang sekali.
    if [[ ! -s "${dir}/default.crt" || ! -s "${dir}/default.key" ]] \
        || openssl x509 -noout -subject -in "${dir}/default.crt" 2>/dev/null | grep -q 'yuuka-default'; then
        mkdir -p "$dir"
        openssl req -x509 -nodes -newkey rsa:2048 -days 3650 -subj "/CN=localhost" \
            -keyout "${dir}/default.key" -out "${dir}/default.crt" >/dev/null 2>&1 || return 0
        chmod 600 "${dir}/default.key"
    fi
    if [[ ! -s "$snippet" ]]; then
        mkdir -p "$NGINX_SNIPPETS"
        cat > "$snippet" <<EOF
# Dikelola Yuuka Panel - sertifikat sementara (self-signed) untuk domain yang
# sertifikat Let's Encrypt-nya belum terbit. Cukup untuk Cloudflare SSL "Full".
ssl_certificate     ${dir}/default.crt;
ssl_certificate_key ${dir}/default.key;
ssl_protocols TLSv1.2 TLSv1.3;
ssl_ciphers HIGH:!aNULL:!MD5;
EOF
        chmod 644 "$snippet"
    fi
}

op_nginx_write_config() {
    local site="$1"
    require_match "$site" "$RE_SITENAME" "sitename"
    local target="${NGINX_AVAILABLE}/${site}.conf"
    require_path_within "$target" "$NGINX_AVAILABLE" >/dev/null

    local tmp
    tmp=$(mktemp)
    cat > "$tmp"

    if [[ ! -s "$tmp" ]]; then
        rm -f "$tmp"
        fail "Konten konfigurasi kosong"
    fi

    local previous_backup=""
    if [[ -f "$target" ]]; then
        previous_backup=$(mktemp)
        cp -a "$target" "$previous_backup"
    fi

    ensure_fallback_ssl

    mv "$tmp" "$target"
    chown root:root "$target"
    chmod 644 "$target"

    if ! nginx -t 2>/tmp/nginx-test-err.$$; then
        if [[ -n "$previous_backup" ]]; then
            mv "$previous_backup" "$target"
        else
            rm -f "$target"
        fi
        local err
        err=$(cat /tmp/nginx-test-err.$$ 2>/dev/null || true)
        rm -f "/tmp/nginx-test-err.$$"
        fail "nginx -t gagal, konfigurasi dibatalkan: ${err}"
    fi
    rm -f "/tmp/nginx-test-err.$$" "$previous_backup" 2>/dev/null || true
    echo "OK: konfigurasi ${site} ditulis dan valid"
}

# Baca isi konfigurasi vhost (sites-available) untuk editor "Konfigurasi Nginx".
op_nginx_read_config() {
    local site="$1"
    require_match "$site" "$RE_SITENAME" "sitename"
    local target="${NGINX_AVAILABLE}/${site}.conf"
    require_path_within "$target" "$NGINX_AVAILABLE" >/dev/null
    [[ -f "$target" ]] || fail "Konfigurasi ${site} tidak ditemukan"
    cat "$target"
}

# Server "default" (catch-all host tak dikenal, HTTP 80 + HTTPS 443). Satu berkas
# tetap yang dikelola panel; ditulis dengan pola yang sama: nginx -t gagal -> rollback.
NGINX_DEFAULT_CONF="/etc/nginx/conf.d/00-yuuka-default-ssl.conf"

op_nginx_default_read() {
    [[ -f "$NGINX_DEFAULT_CONF" ]] || fail "Konfigurasi default belum ada"
    cat "$NGINX_DEFAULT_CONF"
}

op_nginx_default_write() {
    local tmp
    tmp=$(mktemp)
    cat > "$tmp"
    [[ -s "$tmp" ]] || { rm -f "$tmp"; fail "Konten konfigurasi kosong"; }

    local previous_backup=""
    if [[ -f "$NGINX_DEFAULT_CONF" ]]; then
        previous_backup=$(mktemp)
        cp -a "$NGINX_DEFAULT_CONF" "$previous_backup"
    fi

    ensure_fallback_ssl
    mkdir -p /etc/nginx/conf.d
    mv "$tmp" "$NGINX_DEFAULT_CONF"
    chown root:root "$NGINX_DEFAULT_CONF"
    chmod 644 "$NGINX_DEFAULT_CONF"

    if ! nginx -t 2>/tmp/nginx-test-err.$$; then
        if [[ -n "$previous_backup" ]]; then
            mv "$previous_backup" "$NGINX_DEFAULT_CONF"
        else
            rm -f "$NGINX_DEFAULT_CONF"
        fi
        local err
        err=$(cat /tmp/nginx-test-err.$$ 2>/dev/null || true)
        rm -f "/tmp/nginx-test-err.$$"
        fail "nginx -t gagal, konfigurasi default dibatalkan: ${err}"
    fi
    rm -f "/tmp/nginx-test-err.$$" "$previous_backup" 2>/dev/null || true
    systemctl reload nginx
    echo "OK: konfigurasi default ditulis, valid, dan nginx di-reload"
}

# `limit_req_zone` is only valid at nginx's http{} context, never inside a
# single server{} block - every rate-limited site's zone is declared
# together in this ONE shared file instead, auto-included at http level
# by Debian/Ubuntu's stock nginx.conf (`include /etc/nginx/conf.d/*.conf;`)
# with no further wiring needed. Full content always comes from
# NginxService, fully regenerated from the current DB state on every call
# - this just validates+applies it (same test-then-rollback safety net as
# op_nginx_write_config above).
op_nginx_write_ratelimit_zones() {
    local target="/etc/nginx/conf.d/panel-rate-limits.conf"
    local tmp
    tmp=$(mktemp)
    cat > "$tmp"
    [[ -s "$tmp" ]] || { rm -f "$tmp"; fail "Konten kosong"; }

    local previous_backup=""
    if [[ -f "$target" ]]; then
        previous_backup=$(mktemp)
        cp -a "$target" "$previous_backup"
    fi

    mv "$tmp" "$target"
    chown root:root "$target"
    chmod 644 "$target"

    if ! nginx -t 2>/tmp/nginx-test-err.$$; then
        if [[ -n "$previous_backup" ]]; then
            mv "$previous_backup" "$target"
        else
            rm -f "$target"
        fi
        local err
        err=$(cat /tmp/nginx-test-err.$$ 2>/dev/null || true)
        rm -f "/tmp/nginx-test-err.$$"
        fail "nginx -t gagal, rate limit dibatalkan: ${err}"
    fi
    rm -f "/tmp/nginx-test-err.$$" "$previous_backup" 2>/dev/null || true
    systemctl reload nginx
    echo "OK: rate limit zones diterapkan"
}

# Fail2ban hanya meng-expand glob logpath saat jail dimuat: setelah vhost baru
# aktif (access log-nya baru dibuat Nginx), jail WordPress dimuat ulang supaya
# website itu ikut diawasi. Di background - tidak memperlambat respons panel.
f2b_rescan_logs() {
    command -v fail2ban-client >/dev/null 2>&1 || return 0
    [[ -f "$F2B_JAIL_FILE" ]] || return 0
    ( sleep 2; fail2ban-client reload yuuka-wordpress >/dev/null 2>&1 || true ) </dev/null >/dev/null 2>&1 &
    disown 2>/dev/null || true
}

op_nginx_enable() {
    local site="$1"
    require_match "$site" "$RE_SITENAME" "sitename"
    local src="${NGINX_AVAILABLE}/${site}.conf"
    local dst="${NGINX_ENABLED}/${site}.conf"
    [[ -f "$src" ]] || fail "Konfigurasi ${site} tidak ditemukan"
    ln -sf "$src" "$dst"
    if ! nginx -t; then
        rm -f "$dst"
        fail "nginx -t gagal setelah enable, dibatalkan"
    fi
    systemctl reload nginx
    f2b_rescan_logs
    echo "OK: ${site} enabled"
}

op_nginx_disable() {
    local site="$1"
    require_match "$site" "$RE_SITENAME" "sitename"
    local dst="${NGINX_ENABLED}/${site}.conf"
    rm -f "$dst"
    nginx -t
    systemctl reload nginx
    echo "OK: ${site} disabled"
}

# ---------------------------------------------------------------------------
# Panel BasicAuth - an additional Nginx-level login prompt in front of the
# panel's own vhost (Settings > General). Only ever writes a small snippet
# file (included at server-block level by module_panel_nginx_vhost, same
# self-healing pattern as pma_include/terminal_include) plus the htpasswd
# file - never the vhost itself, so a bad toggle can't corrupt the whole
# panel config. PHP always sends an already-computed bcrypt hash (never a
# raw password), matching how panel_users passwords are already hashed
# before ever reaching a privileged layer.
# ---------------------------------------------------------------------------
op_panel_basicauth_set() {
    local mode="$1"
    require_match "$mode" "$RE_ENABLE_DISABLE" "mode"
    local snippet="${NGINX_SNIPPETS}/includes/panel-basicauth.conf"
    mkdir -p "$(dirname "$snippet")"

    # module_panel_nginx_vhost (modules/panel.sh) only wires this snippet's
    # 'include' line into the panel vhost the NEXT time the vhost itself is
    # regenerated (install/repair) - it never runs from here. Without also
    # syncing that line in THIS function, enabling silently has no effect
    # until some unrelated 'yp repair panel' happens to pick it up, and
    # disabling leaves a dangling include pointing at a now-deleted file,
    # which breaks 'nginx -t' (and therefore every future reload) until
    # someone notices and runs a repair manually.
    local vhost
    vhost=$(panel_vhost_file)
    local include_line="include ${snippet};"

    local prev_snippet="" prev_htpasswd="" prev_vhost=""
    if [[ -f "$snippet" ]]; then
        prev_snippet=$(mktemp)
        cp -a "$snippet" "$prev_snippet"
    fi
    if [[ -f "$BASICAUTH_HTPASSWD" ]]; then
        prev_htpasswd=$(mktemp)
        cp -a "$BASICAUTH_HTPASSWD" "$prev_htpasswd"
    fi
    if [[ -n "$vhost" && -f "$vhost" ]]; then
        prev_vhost=$(mktemp)
        cp -a "$vhost" "$prev_vhost"
    fi

    if [[ "$mode" == "disable" ]]; then
        rm -f "$snippet" "$BASICAUTH_HTPASSWD"
        if [[ -n "$vhost" && -f "$vhost" ]]; then
            grep -vF "$include_line" "$vhost" > "${vhost}.tmp" && mv "${vhost}.tmp" "$vhost"
        fi
    else
        local username="$2" hash="$3"
        require_match "$username" "$RE_BASICAUTH_USERNAME" "username"
        require_match "$hash" "$RE_BCRYPT_HASH" "hash"
        printf '%s:%s\n' "$username" "$hash" > "$BASICAUTH_HTPASSWD"
        # ngx_http_auth_basic_module reads this file on every request (not
        # just once at config-load time, precisely so credentials can be
        # rotated without a reload) - it's the WORKER process (user
        # www-data, not root) that needs read access, not just the master.
        chown root:www-data "$BASICAUTH_HTPASSWD"
        chmod 640 "$BASICAUTH_HTPASSWD"
        cat > "$snippet" <<EOF
auth_basic "Restricted";
auth_basic_user_file ${BASICAUTH_HTPASSWD};
EOF
        chown root:root "$snippet"
        chmod 644 "$snippet"
        if [[ -n "$vhost" && -f "$vhost" ]] && ! grep -qF "$include_line" "$vhost"; then
            # Deliberately NOT "\$i\\${include_line}" - a literal backslash
            # immediately before a bash ${...} expansion (i.e. "\\${var}")
            # suppresses the expansion entirely in this shell, inserting the
            # unexpanded text "${include_line}" into the file instead of its
            # value. GNU sed's one-line 'i' extension needs no backslash
            # continuation at all, which sidesteps the problem.
            sed -i "\$i${include_line}" "$vhost"
        fi
    fi

    if ! nginx -t 2>/tmp/nginx-test-err.$$; then
        if [[ -n "$prev_snippet" ]]; then mv "$prev_snippet" "$snippet"; else rm -f "$snippet"; fi
        if [[ -n "$prev_htpasswd" ]]; then mv "$prev_htpasswd" "$BASICAUTH_HTPASSWD"; else rm -f "$BASICAUTH_HTPASSWD"; fi
        if [[ -n "$prev_vhost" ]]; then mv "$prev_vhost" "$vhost"; fi
        local err
        err=$(cat /tmp/nginx-test-err.$$ 2>/dev/null || true)
        rm -f "/tmp/nginx-test-err.$$"
        fail "nginx -t gagal, BasicAuth dibatalkan: ${err}"
    fi
    rm -f "/tmp/nginx-test-err.$$" "$prev_snippet" "$prev_htpasswd" "$prev_vhost" 2>/dev/null || true
    systemctl reload nginx
    echo "OK: basicauth ${mode}"
}

# ---------------------------------------------------------------------------
# Per-rule htpasswd files - Website Settings > Limit Access. Content
# (username:bcrypt-hash) is generated PHP-side (same PASSWORD_BCRYPT
# scheme as panel_users) and passed already-hashed, same pattern
# op_panel_basicauth_set above uses - this script never sees a plaintext
# password. $id is caller-chosen but always re-derived from validated
# identifiers (nginx site name + rule id), never a raw path.
# ---------------------------------------------------------------------------
op_nginx_write_htpasswd() {
    local id="$1"
    require_match "$id" "$RE_SITENAME" "htpasswd id"
    mkdir -p "$HTPASSWD_DIR"
    local target
    target=$(require_path_within "${HTPASSWD_DIR}/${id}.htpasswd" "$HTPASSWD_DIR")

    local tmp
    tmp=$(mktemp)
    cat > "$tmp"
    [[ -s "$tmp" ]] || { rm -f "$tmp"; fail "Konten htpasswd kosong"; }
    mv "$tmp" "$target"
    # ngx_http_auth_basic_module's WORKER process (www-data, not root)
    # needs read access, not just the master - same reasoning as
    # BASICAUTH_HTPASSWD above.
    chown root:www-data "$target"
    chmod 640 "$target"
    echo "OK: htpasswd ${id} ditulis"
}

op_nginx_delete_htpasswd() {
    local id="$1"
    require_match "$id" "$RE_SITENAME" "htpasswd id"
    local target
    target=$(require_path_within "${HTPASSWD_DIR}/${id}.htpasswd" "$HTPASSWD_DIR")
    rm -f "$target"
    echo "OK: htpasswd ${id} dihapus"
}

# ---------------------------------------------------------------------------
# Panel Security Entrance - moves the panel login form off the guessable
# /login path. `internal;` (identical pattern to terminal_auth.php's
# location block) makes /login return 404 for any DIRECT external
# request - it's only reachable via the nginx-internal rewrite from the
# secret path, which never touches the browser's address bar as a
# separate hop. Login itself (username+password+RBAC) is completely
# unchanged; this only decides whether a request ever reaches that logic.
#
# BOTH /login and /login.php get their own `internal;` block, not just
# one - the panel vhost's own extension-less URL support (module_panel_
# nginx_vhost in modules/panel.sh) does `try_files $uri $uri.php ...`,
# which is ITSELF an internal redirect. Without a matching `internal;`
# block for the exact /login path too, a direct external request for
# plain "/login" would satisfy that try_files fallback to login.php and
# nginx would treat the whole chain as internal-origin, completely
# bypassing this feature's entire purpose - only blocking the .php form
# left the clean-URL form wide open.
#
# The one real risk here is a self-inflicted lockout (wrong/forgotten
# path = nobody can reach /login at all, including to undo this) -
# that's what `yp security-entrance` (SSH, bypasses the panel and this
# script entirely) exists for.
# ---------------------------------------------------------------------------
op_panel_security_entrance_set() {
    local mode="$1"
    require_match "$mode" "$RE_ENABLE_DISABLE" "mode"
    # Validasi path sebelum menyentuh apa pun (mkdir / salinan cadangan).
    [[ "$mode" == "disable" ]] || require_match "${2:-}" "$RE_SECURITY_ENTRANCE_PATH" "path"
    local snippet="${NGINX_SNIPPETS}/includes/security-entrance.conf"
    mkdir -p "$(dirname "$snippet")"

    # Same reasoning as op_panel_basicauth_set above: the panel vhost's
    # 'include' line for this snippet is only synced by module_panel_nginx_vhost
    # (modules/panel.sh), which doesn't run from here - so this function has
    # to keep it in sync itself, or enabling silently does nothing and
    # disabling leaves a dangling include that breaks 'nginx -t'. That
    # second failure mode is especially bad here since 'off' is the
    # documented lockout-recovery escape hatch (see yp's cmd_security_entrance).
    local vhost
    vhost=$(panel_vhost_file)
    local include_line="include ${snippet};"

    local prev_snippet="" prev_vhost=""
    if [[ -f "$snippet" ]]; then
        prev_snippet=$(mktemp)
        cp -a "$snippet" "$prev_snippet"
    fi
    if [[ -n "$vhost" && -f "$vhost" ]]; then
        prev_vhost=$(mktemp)
        cp -a "$vhost" "$prev_vhost"
    fi

    if [[ "$mode" == "disable" ]]; then
        rm -f "$snippet"
        if [[ -n "$vhost" && -f "$vhost" ]]; then
            grep -vF "$include_line" "$vhost" > "${vhost}.tmp" && mv "${vhost}.tmp" "$vhost"
        fi
    else
        local path="$2"
        require_match "$path" "$RE_SECURITY_ENTRANCE_PATH" "path"
        cat > "$snippet" <<EOF
location = /login.php {
    internal;
    include snippets/fastcgi-php.conf;
    fastcgi_pass unix:${PANEL_POOL_SOCK};
    fastcgi_param SCRIPT_FILENAME ${PANEL_ROOT}/public/login.php;
}
location = /login {
    internal;
    include snippets/fastcgi-php.conf;
    fastcgi_pass unix:${PANEL_POOL_SOCK};
    fastcgi_param SCRIPT_FILENAME ${PANEL_ROOT}/public/login.php;
}
location = /${path} {
    rewrite ^ /login last;
}
EOF
        chown root:root "$snippet"
        chmod 644 "$snippet"
        if [[ -n "$vhost" && -f "$vhost" ]] && ! grep -qF "$include_line" "$vhost"; then
            # See op_panel_basicauth_set's comment on this exact line shape -
            # "\\${include_line}" would silently insert the LITERAL text
            # "${include_line}" instead of its value.
            sed -i "\$i${include_line}" "$vhost"
        fi
    fi

    if ! nginx -t 2>/tmp/nginx-test-err.$$; then
        if [[ -n "$prev_snippet" ]]; then mv "$prev_snippet" "$snippet"; else rm -f "$snippet"; fi
        if [[ -n "$prev_vhost" ]]; then mv "$prev_vhost" "$vhost"; fi
        local err
        err=$(cat /tmp/nginx-test-err.$$ 2>/dev/null || true)
        rm -f "/tmp/nginx-test-err.$$"
        fail "nginx -t gagal, Security Entrance dibatalkan: ${err}"
    fi
    rm -f "/tmp/nginx-test-err.$$" "$prev_snippet" "$prev_vhost" 2>/dev/null || true
    systemctl reload nginx
    echo "OK: security-entrance ${mode}"
}

op_nginx_delete() {
    local site="$1"
    require_match "$site" "$RE_SITENAME" "sitename"
    rm -f "${NGINX_ENABLED}/${site}.conf" "${NGINX_AVAILABLE}/${site}.conf"
    nginx -t
    systemctl reload nginx
    echo "OK: ${site} deleted"
}

# ---------------------------------------------------------------------------
# PM2 / Node.js operations - always executed as the 'nodeapps' user
# ---------------------------------------------------------------------------

# Runs one command (argv, no shell string) as an unprivileged user, with
# that user's own HOME. Used for every read/write inside a directory that
# user (and therefore the code it runs - Node apps, PHP sites) can modify:
# symlinks or config planted there then only ever reach what that user
# could access anyway, never what root can.
run_as_user() {
    local user="$1"; shift
    local home
    home=$(getent passwd "$user" | cut -d: -f6)
    (cd / && runuser -u "$user" -- env HOME="${home:-/}" "$@")
}

# run_fn_as <user> <u_function> [args...] - runs one of the u_* functions
# below as <user>. Their definitions are shipped with `declare -f`, so the
# unprivileged shell carries no state from this root process except the
# arguments (and stdin).
run_fn_as() {
    local user="$1" fn="$2"; shift 2
    local home defs
    home=$(getent passwd "$user" | cut -d: -f6)
    # shellcheck disable=SC2046
    defs=$(declare -f ufail $(compgen -A function u_))
    (cd / && runuser -u "$user" -- env HOME="${home:-/}" bash -c "set -euo pipefail; umask 027
${defs}
\"\$@\"" bash "$fn" "$@")
}

ufail() {
    echo "ERROR: $1" >&2
    exit 1
}

# Creates a NEW file (fails if the path already exists) from stdin, as
# <user>, creating missing parent directories as that user too.
write_new_file_as() {
    local user="$1" path="$2" mode="${3:-644}"
    run_as_user "$user" sh -c 'set -C; umask 022; mkdir -p -- "$(dirname -- "$1")" && cat > "$1" && chmod "$2" -- "$1"' \
        sh "$path" "$mode"
}

as_nodeapps() {
    # cd into a directory 'nodeapps' can always access first: this process
    # inherits whatever cwd panel-exec.sh itself was started with (which may
    # be root-owned and unreadable by 'nodeapps', e.g. an operator's shell
    # cwd during manual debugging, or an unrelated PHP-FPM worker cwd). If
    # left inherited, Node/libuv's child-process setup fails to resolve the
    # working directory and PM2 reports this as a misleading "spawn EACCES"
    # that looks like a permission problem on the node binary itself.
    # umask 002: a PM2 daemon spawned from here creates its sockets
    # ACL-writable for the Terminal (see modules/terminal.sh).
    runuser -u nodeapps -- bash -lc "umask 002; cd '${NODEAPPS_HOME}' && export NVM_DIR='${NODEAPPS_HOME}/.nvm'; [ -s \"\$NVM_DIR/nvm.sh\" ] && . \"\$NVM_DIR/nvm.sh\"; $*"
}

# Gives every PM2 (re)start its own log file ("<app><17-digit
# YYYYMMDDHHMMSSmmm timestamp>.log") instead of one file that just grows
# forever - called right before every op that (re)starts an app's
# process. PM2 keeps an already-open, append-mode file descriptor on the
# LIVE path (${PM2_LOG_DIR}/${app}.log) for as long as the process is up.
# Renaming that path away would NOT give it a fresh file - file
# descriptors follow the inode, not the path, so PM2 would keep silently
# writing into the (now differently-named) archived file forever.
# Copying the content out and then truncating the SAME inode in place
# sidesteps that entirely: PM2's existing fd stays perfectly valid and
# next write() just lands at offset 0 again - no signal/reopen needed on
# PM2's side (relying on that, e.g. via `pm2 reloadLogs`, would also
# affect every OTHER app sharing this same PM2 daemon, not just this one).
rotate_pm2_log() {
    local app="$1"
    local live_log="${PM2_LOG_DIR}/${app}.log"
    [[ -s "$live_log" ]] || return 0
    local ts
    ts=$(date +%Y%m%d%H%M%S%3N)
    # As nodeapps, never root: PM2_LOG_DIR is writable by every app's code,
    # so a planted "<app>.log -> /etc/passwd" symlink would otherwise make
    # root copy and then TRUNCATE the link target.
    run_as_user nodeapps sh -c '[ -L "$1" ] && exit 0; cp -p -- "$1" "$2" 2>/dev/null; : > "$1"' \
        sh "$live_log" "${PM2_LOG_DIR}/${app}${ts}.log" || true
}

# Prints the "name" of every entry in an app's ecosystem.config.cjs, one
# per line - the main app plus any worker/extra processes
# (nodejs_build_ecosystem_config() writes them as additional apps[] entries).
ecosystem_app_names() {
    local file="$1"
    [[ -f "$file" ]] || return 0
    as_nodeapps "node -e 'const c=require(process.argv[1]); process.stdout.write([].concat(c.apps||[]).map(function(a){return String(a&&a.name||String())}).join(String.fromCharCode(10)))' '${file}'" 2>/dev/null || true
}

# ---------------------------------------------------------------------------
# Python apps (runtime "python", same PM2 daemon/user as Node.js apps).
# Everything below runs as nodeapps: the app folder, its .venv and the uv
# cache all belong to it. uv is a root-owned binary in /usr/local/bin.
# ---------------------------------------------------------------------------
# uv as nodeapps, managed Pythons only (see modules/python.sh).
# Deploy steps that run project-controlled tooling (dependency install,
# go build, build command) get a hard limit: Executor never kills
# panel-exec itself (proc_close() waits), so a hung step would otherwise
# hold a root process and a PHP-FPM worker forever. GNU timeout signals
# the whole process group (runuser -> bash -> build tool).
DEPLOY_STEP_TIMEOUT=900
as_nodeapps_timed() {
    local rc=0
    timeout -k 15 "$DEPLOY_STEP_TIMEOUT" runuser -u nodeapps -- bash -lc "umask 002; cd '${NODEAPPS_HOME}' && export NVM_DIR='${NODEAPPS_HOME}/.nvm'; [ -s \"\$NVM_DIR/nvm.sh\" ] && . \"\$NVM_DIR/nvm.sh\"; $*" || rc=$?
    (( rc == 124 || rc == 137 )) && echo "Dihentikan: melebihi batas waktu ${DEPLOY_STEP_TIMEOUT} detik" >&2
    return "$rc"
}

uv_as_nodeapps() {
    as_nodeapps "export UV_PYTHON_PREFERENCE=only-managed UV_NO_PROGRESS=1; $*"
}

python_installed() {
    local v="$1" d
    for d in "${PY_INSTALL_DIR}"/cpython-"${v}".*-linux-*; do
        [[ -d "$d" && ! -L "$d" && "$d" != *freethreaded* ]] && return 0
    done
    return 1
}

# python_prepare_app <app> <app_dir> <3.x>: .venv on that Python version,
# dependencies, and a placeholder app.py when the start file is missing.
python_prepare_app() {
    # Dua `local`: dalam satu `local`, ${app_dir} masih nilai lama (milik pemanggil).
    local app="$1" app_dir="$2" v="$3" out
    local venv="${app_dir}/.venv"
    [[ -x "$UV_BIN" ]] || fail "uv belum terpasang - jalankan 'sudo bash update.sh' (atau 'sudo yp python add ${v}')"
    python_installed "$v" || fail "Python ${v} belum terpasang - tambahkan di Sistem > Python"
    [[ -L "$venv" ]] && fail "Folder .venv aplikasi adalah symlink, ditolak"

    # (Re)create the venv when missing, broken, or on another minor version.
    local cur=""
    cur=$(run_as_user nodeapps "${venv}/bin/python" -c 'import sys; print("%d.%d" % sys.version_info[:2])' 2>/dev/null) || cur=""
    if [[ "$cur" != "$v" ]]; then
        out=$(uv_as_nodeapps "cd '${app_dir}' && '${UV_BIN}' venv --clear --python '${v}' .venv" 2>&1) \
            || fail "Gagal membuat virtualenv Python ${v}: $(tail -n 5 <<< "$out")"
    fi

    # Placeholder (fresh, empty app only - never overwrites), same idea as
    # the Node.js one, so a new app is reachable before its code exists:
    #  - "app.py ..."                   -> app.py: tiny http.server page
    #  - "-m uvicorn|gunicorn mod:attr" -> mod.py with an ASGI/WSGI `attr`,
    #    plus requirements.txt with that server (no dependency file yet).
    local args first
    args=$(as_nodeapps "node -e 'const c=require(process.argv[1]); process.stdout.write(String(c.apps[0].args||String()))' '${app_dir}/ecosystem.config.cjs'" 2>/dev/null) || args=""
    first="${args%% *}"
    local -a words=()
    read -r -a words <<< "$args"
    local kind="" target="" attr="app" server=""
    if [[ "$first" =~ ^[A-Za-z0-9_][A-Za-z0-9_./-]*\.py$ && "$first" != *..* ]]; then
        kind="script"; target="$first"
    elif [[ "${words[0]:-}" == "-m" && ( "${words[1]:-}" == "uvicorn" || "${words[1]:-}" == "gunicorn" ) ]]; then
        server="${words[1]}"
        local w
        for w in "${words[@]:2}"; do
            if [[ "$w" =~ ^([A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*):([A-Za-z_][A-Za-z0-9_]*)$ ]]; then
                target="${BASH_REMATCH[1]//.//}.py"; attr="${BASH_REMATCH[3]}"
                [[ "$server" == "uvicorn" ]] && kind="asgi" || kind="wsgi"
                break
            fi
        done
    fi
    local has_deps=0
    [[ -f "${app_dir}/requirements.txt" || -f "${app_dir}/pyproject.toml" || -f "${app_dir}/uv.lock" ]] && has_deps=1
    if [[ -n "$kind" ]] && { [[ "$kind" == "script" ]] || (( ! has_deps )); }; then
        local target_path
        target_path=$(require_path_within "${app_dir}/${target}" "$app_dir")
        if [[ ! -e "$target_path" && ! -L "$target_path" ]]; then
            python_placeholder "$kind" "$attr" | write_new_file_as nodeapps "$target_path" 640 || true
            if [[ "$kind" != "script" ]]; then
                printf '%s\n' "$server" | write_new_file_as nodeapps "${app_dir}/requirements.txt" 640 || true
            fi
        fi
    fi

    # Dependencies: uv.lock (uv project) > requirements.txt > pyproject.toml.
    local dep_cmd=""
    if [[ -f "${app_dir}/uv.lock" && -f "${app_dir}/pyproject.toml" ]]; then
        dep_cmd="UV_PROJECT_ENVIRONMENT='${venv}' '${UV_BIN}' sync --frozen --no-dev --python '${v}'"
    elif [[ -f "${app_dir}/requirements.txt" ]]; then
        dep_cmd="'${UV_BIN}' pip install --python '${venv}/bin/python' -r requirements.txt"
    elif [[ -f "${app_dir}/pyproject.toml" ]]; then
        dep_cmd="'${UV_BIN}' pip install --python '${venv}/bin/python' -r pyproject.toml"
    fi
    if [[ -n "$dep_cmd" ]]; then
        out=$(as_nodeapps_timed "export UV_PYTHON_PREFERENCE=only-managed UV_NO_PROGRESS=1; cd '${app_dir}' && ${dep_cmd}" 2>&1) \
            || fail "Gagal memasang dependency Python: $(tail -n 8 <<< "$out")"
    fi
}

# python_placeholder <script|asgi|wsgi> <attr>: placeholder source on stdout.
python_placeholder() {
    local kind="$1" attr="$2" page_b64
    page_b64=$(default_index_html "Runtime" "Python" \
        "Replace the placeholder entry script with your application code, then redeploy the app from the panel." | base64 -w0)
    printf '%s\n' "# yuuka-default-index: placeholder dari Yuuka Panel - ganti dengan kode aplikasi Anda lalu redeploy."
    printf "import base64, os\nPAGE = base64.b64decode('%s')\nHEADERS = [('Content-Type', 'text/html; charset=utf-8'), ('Content-Length', str(len(PAGE))), ('Cache-Control', 'no-store')]\n\n" "$page_b64"
    case "$kind" in
        asgi) cat <<PY_ASGI_EOF


async def ${attr}(scope, receive, send):
    if scope['type'] != 'http':
        return
    await send({'type': 'http.response.start', 'status': 200,
                'headers': [(k.lower().encode(), v.encode()) for k, v in HEADERS]})
    await send({'type': 'http.response.body', 'body': b'' if scope.get('method') == 'HEAD' else PAGE})
PY_ASGI_EOF
        ;;
        wsgi) cat <<PY_WSGI_EOF


def ${attr}(environ, start_response):
    start_response('200 OK', HEADERS)
    return [b''] if environ.get('REQUEST_METHOD') == 'HEAD' else [PAGE]
PY_WSGI_EOF
        ;;
        *) cat <<'PY_TEMPLATE_EOF'
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer


class Handler(BaseHTTPRequestHandler):
    def _send(self, body):
        self.send_response(200)
        for k, v in HEADERS:
            self.send_header(k, v)
        self.end_headers()
        if body:
            self.wfile.write(PAGE)

    def do_GET(self):
        self._send(True)

    def do_HEAD(self):
        self._send(False)


port = int(os.environ.get('PORT', '8000'))
print(f'[template] listening on port {port}', flush=True)
ThreadingHTTPServer(('127.0.0.1', port), Handler).serve_forever()
PY_TEMPLATE_EOF
        ;;
    esac
}

# --- Go / Bun apps --------------------------------------------------------------
# Same PM2 machinery as Node.js; the toolchain is the single root-owned system
# version from Sistem > Tools (modules/tools.sh), used as nodeapps.
# Strict, reproducible Go environment: only the admin-installed toolchain
# (GOTOOLCHAIN=local - a go.mod `toolchain` line never downloads and runs
# another one), no per-user go env file (GOENV=off - `go env -w GOSUMDB=off`
# written by app code is ignored), official module proxy + checksum
# database pinned, no insecure/unchecked module patterns.
go_env() {
    printf "export PATH='%s':\$PATH GOPATH='%s/go' GOCACHE='%s/.cache/go-build' GOFLAGS=-buildvcs=false GOTOOLCHAIN=local GOENV=off GOPROXY=https://proxy.golang.org,direct GOSUMDB=sum.golang.org GOINSECURE= GONOSUMDB= GONOSUMCHECK= GONOPROXY= GOPRIVATE=; " \
        "${GO_BIN%/go}" "$NODEAPPS_HOME" "$NODEAPPS_HOME"
}

# Relative path of the main process' program/script from the ecosystem file
# the panel just wrote (Go: the binary - apps[0].script; Bun: the first
# word of apps[0].args).
ecosystem_main_field() {
    local app_dir="$1" field="$2"
    as_nodeapps "node -e 'const c=require(process.argv[1]); process.stdout.write(String(c.apps[0][process.argv[2]]||String()))' '${app_dir}/ecosystem.config.cjs' '${field}'" 2>/dev/null
}

# go_prepare_app <app> <dir>: checks the binary path, placeholder for an
# empty app. Sets GO_APP_BIN (binary, relative) for go_build_app.
GO_APP_BIN=""
go_prepare_app() {
    local app="$1" app_dir="$2" bin_rel bin_path
    [[ -x "$GO_BIN" ]] || fail "Go belum terpasang - pasang di Sistem > Tools"
    bin_rel=$(ecosystem_main_field "$app_dir" script) || bin_rel=""
    bin_rel="${bin_rel#"${app_dir}"/}"
    [[ "$bin_rel" =~ ^[A-Za-z0-9_][A-Za-z0-9_./-]*$ && "$bin_rel" != *..* ]] \
        || fail "Path binary Go tidak valid: ${bin_rel}"
    bin_path=$(require_path_within "${app_dir}/${bin_rel}" "$app_dir")
    [[ -L "$bin_path" || -d "$bin_path" ]] && fail "Path binary Go (${bin_rel}) adalah folder/symlink, ditolak"
    # `go build -o` would overwrite it: never a source/module file.
    [[ "$bin_rel" == *.go || "${bin_rel##*/}" == go.mod || "${bin_rel##*/}" == go.sum ]] \
        && fail "Start command Go harus path binary hasil build (mis. bin/app), bukan ${bin_rel}"

    # The placeholder main.go goes away by itself once real code is there
    # (own go.mod, or other .go files), so it never breaks `go build`.
    if run_as_user nodeapps grep -qs 'yuuka-default-index' -- "${app_dir}/main.go"; then
        local -a gofiles=("${app_dir}"/*.go)
        if ! run_as_user nodeapps grep -qs 'yuuka-default-index' -- "${app_dir}/go.mod" || (( ${#gofiles[@]} > 1 )); then
            run_as_user nodeapps rm -f -- "${app_dir}/main.go"
        fi
    fi
    if [[ ! -e "${app_dir}/go.mod" ]] && ! compgen -G "${app_dir}/*.go" >/dev/null; then
        local page_b64
        page_b64=$(default_index_html "Runtime" "Go" \
            "Replace the placeholder main.go with your application code, then redeploy the app from the panel." | base64 -w0)
        printf '// yuuka-default-index: placeholder dari Yuuka Panel\nmodule app\n\ngo 1.22\n' | write_new_file_as nodeapps "${app_dir}/go.mod" 640 || true
        {
            printf '%s\n' "// yuuka-default-index: placeholder dari Yuuka Panel - ganti dengan kode aplikasi Anda lalu redeploy."
            cat <<'GO_TEMPLATE_EOF'
package main

import (
	"encoding/base64"
	"log"
	"net/http"
	"os"
)

GO_TEMPLATE_EOF
            printf 'const pageB64 = "%s"\n' "$page_b64"
            cat <<'GO_TEMPLATE_EOF'

func main() {
	page, _ := base64.StdEncoding.DecodeString(pageB64)
	port := os.Getenv("PORT")
	if port == "" {
		port = "8080"
	}
	http.HandleFunc("/", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		w.Write(page)
	})
	log.Printf("[template] listening on port %s", port)
	log.Fatal(http.ListenAndServe("127.0.0.1:"+port, nil))
}
GO_TEMPLATE_EOF
        } | write_new_file_as nodeapps "${app_dir}/main.go" 640 || true
    fi

    GO_APP_BIN="$bin_rel"
}

# go_build_app <dir> <build_command>: after the build command (go mod tidy,
# go generate ./..., ...) the default `go build -o <binary> .` - unless the
# build command is itself a `go build` (e.g. go build -o bin/app ./cmd/server).
go_build_app() {
    local app_dir="$1" build_command="$2" out
    [[ "$build_command" =~ (^|[[:space:]])go[[:space:]]+build([[:space:]]|$) ]] && return 0
    [[ -f "${app_dir}/go.mod" ]] \
        || fail "go.mod tidak ditemukan - isi Build Command (mis. go build -o ${GO_APP_BIN} ./cmd/server)"
    out=$(as_nodeapps_timed "$(go_env)cd '${app_dir}' && mkdir -p -- \"\$(dirname -- '${GO_APP_BIN}')\" && go build -o '${GO_APP_BIN}' ." 2>&1) || {
        local hint=""
        [[ "$out" == *"missing go.sum entry"* ]] && hint=" (sertakan go.sum di project, atau isi Build Command: go mod tidy)"
        [[ "$out" == *"GOTOOLCHAIN=local"* ]] && hint=" (go.mod butuh Go lebih baru - update Go di Sistem > Tools)"
        fail "go build gagal${hint}: $(tail -n 10 <<< "$out")"
    }
}

# bun_prepare_app <app> <dir>: placeholder for an empty app, then
# `bun install` when the app has a package.json.
bun_prepare_app() {
    local app="$1" app_dir="$2" out args first
    [[ -x "$BUN_BIN" ]] || fail "Bun belum terpasang - pasang di Sistem > Tools"
    args=$(ecosystem_main_field "$app_dir" args) || args=""
    first="${args%% *}"
    if [[ "$first" =~ ^[A-Za-z0-9_][A-Za-z0-9_./-]*\.(ts|tsx|js|jsx|mjs|cjs)$ && "$first" != *..* ]]; then
        local target page_b64
        target=$(require_path_within "${app_dir}/${first}" "$app_dir")
        if [[ ! -e "$target" && ! -L "$target" ]]; then
            page_b64=$(default_index_html "Runtime" "Bun" \
                "Replace the placeholder entry script with your application code, then redeploy the app from the panel." | base64 -w0)
            {
                printf '%s\n' "// yuuka-default-index: placeholder dari Yuuka Panel - ganti dengan kode aplikasi Anda lalu redeploy."
                printf "const page = Buffer.from('%s', 'base64');\n" "$page_b64"
                cat <<'BUN_TEMPLATE_EOF'
const port = Number(process.env.PORT || 3000);
Bun.serve({
  hostname: '127.0.0.1',
  port,
  fetch: () => new Response(page, {
    headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' },
  }),
});
console.log(`[template] listening on port ${port}`);
BUN_TEMPLATE_EOF
            } | write_new_file_as nodeapps "$target" 640 || true
        fi
    fi
    if [[ -f "${app_dir}/package.json" ]]; then
        # With a lockfile it is authoritative (--frozen-lockfile): what was
        # tested is what gets installed, never a silently newer dependency.
        local frozen=""
        [[ -f "${app_dir}/bun.lock" || -f "${app_dir}/bun.lockb" ]] && frozen="--frozen-lockfile"
        out=$(as_nodeapps_timed "cd '${app_dir}' && '${BUN_BIN}' install --no-progress ${frozen}" 2>&1) || {
            local hint=""
            [[ -n "$frozen" && "$out" == *ockfile* ]] && hint=" (bun.lock tidak cocok dengan package.json - jalankan bun install di lokal lalu commit bun.lock)"
            fail "bun install gagal${hint}: $(tail -n 10 <<< "$out")"
        }
    fi
}

# ---------------------------------------------------------------------------
# Deploy tanpa jeda (zero-downtime), diaktifkan per aplikasi dari tab Deploy.
# Vhost Nginx app itu lalu memakai `proxy_pass http://yuuka_zd_<app>` dengan
# upstream di /etc/nginx/conf.d/yuuka-zd-<app>.conf (satu server: port app),
# dan ecosystem dari panel berisi `yuukaBridge` = entri app utama dengan
# PORT = port cadangan (nodejs_build_ecosystem_config()).
# Deploy app yang sedang online:
#   1. versi baru dijalankan sebagai proses "<app>__zd" di port cadangan,
#      tunggu port terbuka (gagal/crash -> deploy gagal, versi lama tidak
#      disentuh sama sekali);
#   2. upstream -> port cadangan, `nginx reload` (graceful: worker lama
#      menyelesaikan request yang sedang berjalan), tunggu koneksi ke proses
#      lama habis;
#   3. proses utama di-delete + start seperti deploy biasa, tunggu siap;
#   4. upstream -> port utama, reload, tunggu koneksi ke cadangan habis,
#      hapus proses cadangan.
# Request baru tidak pernah ditolak dan request yang sedang berjalan tidak
# diputus (kecuali koneksi panjang seperti WebSocket yang melewati
# ZD_DRAIN_MAX - klien menyambung ulang ke proses berikutnya).
# ---------------------------------------------------------------------------
ZD_READY_TIMEOUT=90   # detik menunggu port terbuka
ZD_DRAIN_MAX=30       # detik maksimum menunggu koneksi lama selesai

port_listening() {
    local port="$1"
    ss -Hltn "( sport = :${port} )" 2>/dev/null | grep -q .
}

# Semua instance proses PM2 itu berstatus salah satu dari $2 (dipisah koma).
pm2_status_is() {
    local name="$1" want="$2"
    as_nodeapps "pm2 jlist 2>/dev/null | node -e 'let s=\`\`; process.stdin.on(\`data\`, d => s += d).on(\`end\`, () => { let l = []; try { const i = s.search(/^\[[{\]]/m); l = JSON.parse(s.slice(i < 0 ? 0 : i)); } catch (e) {} const p = l.filter(x => x && x.name === process.argv[1]); process.exit(p.length > 0 && p.every(x => x.pm2_env && process.argv[2].split(\`,\`).includes(x.pm2_env.status)) ? 0 : 1); })' '${name}' '${want}'"
}

# Tunggu sampai port terbuka selama proses PM2 itu masih hidup. Gagal kalau
# prosesnya keluar/crash lebih dulu atau batas waktu habis.
zd_wait_ready() {
    local name="$1" port="$2" waited=0
    while (( waited < ZD_READY_TIMEOUT * 2 )); do
        if ! pm2_status_is "$name" online,launching; then
            sleep 1
            pm2_status_is "$name" online,launching || return 1
        fi
        port_listening "$port" && return 0
        sleep 0.5
        waited=$((waited + 1))
    done
    return 1
}

# Tunggu sampai tidak ada koneksi (dari Nginx) ke port itu lagi.
zd_drain() {
    local port="$1" i
    sleep 1 # worker Nginx baru selesai start setelah reload
    for (( i = 0; i < ZD_DRAIN_MAX * 2; i++ )); do
        [[ -z "$(ss -Htn state established "( dport = :${port} )" 2>/dev/null)" ]] && return 0
        sleep 0.5
    done
    echo "PERINGATAN: masih ada koneksi ke port ${port} setelah ${ZD_DRAIN_MAX} detik, dilanjutkan"
}

zd_upstream_file() { printf '%s\n' "/etc/nginx/conf.d/yuuka-zd-$1.conf"; }

# Tulis upstream app ke satu port, nginx -t (gagal -> isi lama dikembalikan).
zd_upstream_write() {
    local app="$1" port="$2" f tmp prev=""
    f=$(zd_upstream_file "$app")
    tmp=$(mktemp)
    printf '# Dikelola Yuuka Panel (deploy zero-downtime %s) - jangan diedit.\nupstream yuuka_zd_%s {\n    server 127.0.0.1:%s;\n}\n' \
        "$app" "$app" "$port" > "$tmp"
    if [[ -f "$f" ]]; then prev=$(mktemp); cp -a -- "$f" "$prev"; fi
    mkdir -p /etc/nginx/conf.d
    mv -f -- "$tmp" "$f"
    chown root:root "$f"; chmod 644 "$f"
    if ! nginx -t >/dev/null 2>&1; then
        if [[ -n "$prev" ]]; then mv -f -- "$prev" "$f"; else rm -f -- "$f"; fi
        return 1
    fi
    [[ -z "$prev" ]] || rm -f -- "$prev"
}

zd_switch() {
    zd_upstream_write "$1" "$2" && systemctl reload nginx
}

# Port yang sedang dipakai upstream app itu (kosong kalau belum ada).
zd_upstream_port() {
    local f
    f=$(zd_upstream_file "$1")
    [[ -f "$f" ]] || return 0
    sed -n 's/^[[:space:]]*server 127\.0\.0\.1:\([0-9]\{1,5\}\);$/\1/p' "$f" | head -n 1
}

# "<port utama> <port cadangan>" dari ecosystem; kosong kalau tidak ada
# yuukaBridge atau port tidak valid / sama.
zd_ports() {
    local eco="$1" out main bridge
    out=$(as_nodeapps "node -e 'const c=require(process.argv[1]); const a=[].concat(c.apps||[])[0]||{}; const b=c.yuukaBridge; if (b && typeof b === \`object\`) process.stdout.write(String((a.env||{}).PORT||String())+String.fromCharCode(32)+String((b.env||{}).PORT||String()))' '${eco}'" 2>/dev/null) || return 0
    read -r main bridge <<<"$out"
    [[ "$main" =~ ^[0-9]{4,5}$ && "$bridge" =~ ^[0-9]{4,5}$ ]] || return 0
    (( main >= 1024 && main <= 65535 && bridge >= 1024 && bridge <= 65535 && main != bridge )) || return 0
    printf '%s %s\n' "$main" "$bridge"
}

# File PM2 untuk proses cadangan: entri yuukaBridge dari ecosystem app itu
# sendiri, nama dipaksa "<app>__zd" dan tidak di-autorestart. Di home
# nodeapps (bukan folder app) supaya tidak muncul di git status proyek.
# Akhiran ".config.cjs" wajib: PM2 hanya membaca file bernama *.config.cjs
# sebagai ecosystem, nama lain dijalankan sebagai script.
zd_bridge_file() {
    local app="$1" app_dir="$2" dir="${NODEAPPS_HOME}/.yuuka-zd"
    run_as_user nodeapps mkdir -p -- "$dir"
    run_as_user nodeapps chmod 700 -- "$dir"
    printf "module.exports = { apps: [Object.assign({}, require('%s').yuukaBridge, { name: '%s', autorestart: false, watch: false })] };\n" \
        "${app_dir}/ecosystem.config.cjs" "${app}__zd" | run_fn_as nodeapps u_write_file "${dir}/${app}.config.cjs"
    printf '%s\n' "${dir}/${app}.config.cjs"
}

zd_bridge_delete() {
    local app="$1"
    as_nodeapps "pm2 delete '${app}__zd' >/dev/null 2>&1 || true"
    run_as_user nodeapps rm -f -- "${NODEAPPS_HOME}/.yuuka-zd/${app}.config.cjs"
}

# Bersihkan sisa deploy zero-downtime yang terputus: upstream dikembalikan
# ke port utama (kalau proses utama siap) sebelum cadangan dihapus.
zd_recover() {
    local app="$1" main="$2" cur
    cur=$(zd_upstream_port "$app")
    if [[ -n "$cur" && "$cur" != "$main" ]]; then
        pm2_status_is "$app" online && port_listening "$main" || return 1
        zd_switch "$app" "$main" || return 1
        zd_drain "$cur"
    fi
    zd_bridge_delete "$app"
}

# nginx-zd-upstream <app> <port|delete>: dipanggil panel saat zero-downtime
# diaktifkan (SEBELUM vhost memakai upstream-nya), port app berubah, atau
# dinonaktifkan (SETELAH vhost tidak lagi memakainya).
op_nginx_zd_upstream() {
    local app="${1:-}" port="${2:-}" f
    require_match "$app" "$RE_APPNAME" "appname"
    f=$(zd_upstream_file "$app")
    if [[ "$port" == "delete" ]]; then
        [[ -f "$f" ]] || { echo "OK: tidak ada upstream ${app}"; return 0; }
        local prev
        prev=$(mktemp); cp -a -- "$f" "$prev"; rm -f -- "$f"
        if ! nginx -t >/dev/null 2>&1; then mv -f -- "$prev" "$f"; fail "Upstream ${app} masih dipakai vhost - nonaktifkan dulu di vhost"; fi
        rm -f -- "$prev"
        systemctl reload nginx
        echo "OK: upstream ${app} dihapus"
        return 0
    fi
    require_match "$port" "$RE_PORT" "port"
    (( port >= 1024 && port <= 65535 )) || fail "Port di luar rentang 1024-65535"
    zd_switch "$app" "$port" || fail "nginx -t gagal untuk upstream ${app}"
    echo "OK: upstream ${app} -> 127.0.0.1:${port}"
}

op_pm2_deploy() {
    # $4 (optional): comma-separated PM2 names to remove as well - workers
    # the panel just deleted/disabled, which are therefore no longer in the
    # new ecosystem file and would otherwise keep running orphaned.
    # $5 (optional): runtime - a Python version (3.x), "go" or "bun";
    # empty = Node.js.
    local app="$1" node_version="${2:-}" build_command="${3:-}" extra_delete="${4:-}" runtime="${5:-}"
    require_match "$app" "$RE_APPNAME" "appname"
    [[ -z "$runtime" ]] || require_match "$runtime" "$RE_DEPLOY_RUNTIME" "runtime"
    [[ -z "$build_command" ]] || require_match "$build_command" "$RE_BUILD_COMMAND" "build command"
    local py_version=""
    [[ "$runtime" =~ $RE_PY_VERSION ]] && py_version="$runtime"
    local app_dir="${NODEAPPS_BASE}/${app}"
    require_path_within "$app_dir" "$NODEAPPS_BASE" >/dev/null
    # Deploy lewat panel (sudo) tidak boleh menimpa deploy background yang
    # sedang jalan untuk app yang sama; job background-nya sendiri berjalan
    # tanpa sudo (unit systemd) sehingga lolos pengecekan ini.
    if [[ -n "${SUDO_USER:-}" ]] && deploy_running "$app"; then
        fail "Deploy ${app} masih berjalan di background - tunggu sampai selesai"
    fi

    [[ -L "$app_dir" ]] && fail "Folder aplikasi adalah symlink, ditolak"
    ensure_site_root_dir "$app_dir" nodeapps
    local tmp
    tmp=$(mktemp)
    cat > "$tmp"
    [[ -s "$tmp" ]] || { rm -f "$tmp"; fail "Ecosystem config kosong"; }

    # .cjs (not .js) is deliberate: the content we write is always
    # CommonJS (`module.exports = {...}`), but if the app's OWN
    # package.json declares "type": "module", Node treats any plain .js
    # file as an ES module and PM2 crashes immediately with "ReferenceError:
    # module is not defined in ES module scope" before ever reaching the
    # app's actual script. .cjs is exempt from that package.json-driven
    # detection no matter the app's own module type, so this always loads
    # as CommonJS. Remove any stale pre-.cjs-fix file from an older deploy
    # so it can't linger and confuse a manual `pm2 start`.
    run_as_user nodeapps rm -f -- "${app_dir}/ecosystem.config.js"
    # An existing file that no longer even loads (hand edit with a syntax
    # error) is kept next to it before being replaced, so whatever was
    # written into it by hand is never lost without a trace.
    local current_eco="${app_dir}/ecosystem.config.cjs"
    if [[ -f "$current_eco" && ! -L "$current_eco" ]] \
        && ! as_nodeapps "node -e 'require(process.argv[1])' '${current_eco}'" >/dev/null 2>&1; then
        run_as_user nodeapps cp -p -- "$current_eco" "${current_eco}.invalid-$(date +%Y%m%d%H%M%S)" || true
    fi
    # Written by nodeapps itself (root only holds the validated content
    # in its own temp file).
    run_fn_as nodeapps u_write_file "${app_dir}/ecosystem.config.cjs" < "$tmp"
    rm -f "$tmp"
    run_as_user nodeapps chmod 640 -- "${app_dir}/ecosystem.config.cjs"
    run_as_user nodeapps chmod 750 -- "$app_dir"
    fm_reapply_terminal_acl "$app_dir"

    # First-ever deploy runs against a directory that's still empty by
    # design - real project files are meant to be uploaded/git-cloned
    # AFTER the app is registered (see NodeService::createApp()'s
    # comment) - so `pm2 start` against a genuinely missing script file
    # used to hard-fail app creation entirely (RuntimeException thrown,
    # DB row never inserted, operator stuck before they could even upload
    # code). Scaffold a tiny placeholder HTTP server at the configured
    # script path instead, ONLY when nothing is there yet, so the app
    # comes up successfully and the operator can swap in real code +
    # redeploy whenever it's ready. Never touches a file that already
    # exists. Detects ESM vs CommonJS from the app's own package.json (if
    # any) so the placeholder itself doesn't hit the same "type": "module"
    # trap that .cjs above just fixed for the ecosystem file.
    local script_rel script_path
    script_rel=""
    # Python / Go / Bun apps: their own placeholder + dependencies / build.
    case "$runtime" in
        go)  go_prepare_app "$app" "$app_dir" ;;
        bun) bun_prepare_app "$app" "$app_dir" ;;
        '')  ;;
        *)   python_prepare_app "$app" "$app_dir" "$py_version" ;;
    esac
    [[ -z "$runtime" ]] && { script_rel=$(as_nodeapps "node -e 'const c=require(process.argv[1]); process.stdout.write(String(c.apps[0].script))' '${app_dir}/ecosystem.config.cjs'" 2>/dev/null) || script_rel=""; }
    if [[ -n "$script_rel" ]]; then
        script_path=$(require_path_within "${app_dir}/${script_rel}" "$app_dir")
        if [[ ! -e "$script_path" && ! -L "$script_path" ]]; then
            local is_esm=0
            if run_as_user nodeapps grep -qs '"type"[[:space:]]*:[[:space:]]*"module"' -- "${app_dir}/package.json"; then
                is_esm=1
            fi
            # Serves the same default landing page websites get (see
            # default_index_html), embedded as base64 so no extra file is
            # needed next to the script.
            local page_b64 import_line
            page_b64=$(default_index_html "Runtime" "Node.js" \
                "Replace the placeholder entry script with your application code, then redeploy the app from the panel." | base64 -w0)
            if [[ "$is_esm" == "1" ]]; then
                import_line="import http from 'node:http';"
            else
                import_line="const http = require('node:http');"
            fi
            {
                printf '%s\n' "// yuuka-default-index: placeholder dari Yuuka Panel - ganti dengan kode aplikasi Anda lalu redeploy."
                printf '%s\n' "$import_line"
                printf "const page = Buffer.from('%s', 'base64');\n" "$page_b64"
                cat <<'TEMPLATE_EOF'
const port = process.env.PORT || 3000;
http.createServer((req, res) => {
  res.writeHead(200, {
    'Content-Type': 'text/html; charset=utf-8',
    'Content-Length': page.length,
    'Cache-Control': 'no-store',
  });
  res.end(req.method === 'HEAD' ? undefined : page);
}).listen(port, () => console.log(`[template] listening on port ${port}`));
TEMPLATE_EOF
            } | write_new_file_as nodeapps "$script_path" 640 || true
        fi
    fi

    # "nvm use <version>" only changes PATH for THIS shell invocation, but
    # that's enough: PM2 resolves its default 'node' interpreter to an
    # absolute path via PATH at the moment `pm2 start`/`pm2 restart` is
    # run, then keeps using that resolved path for the process from then
    # on - the standard documented way to pin a per-app Node version under
    # a single shared PM2 daemon. 'unknown' (see NodeService::importUnmanaged)
    # or empty means "don't touch PATH, use whatever nvm's own default is".
    local nvm_use=""
    if [[ -n "$node_version" && "$node_version" != "unknown" ]]; then
        require_match "$node_version" "$RE_NODE_VERSION" "node_version"
        nvm_use="nvm use ${node_version} >/dev/null 2>&1 || true; "
    fi

    # Python: the build command runs inside the app's venv (pip, python,
    # manage.py collectstatic, ...).
    local py_env=""
    [[ -n "$py_version" ]] && py_env="export VIRTUAL_ENV='${app_dir}/.venv' PATH='${app_dir}/.venv/bin':\$PATH; "
    # Go: the toolchain + nodeapps' module/build caches. Bun: the app's
    # node_modules/.bin first (bunx-installed CLIs).
    [[ "$runtime" == "go" ]] && py_env="$(go_env)"
    [[ "$runtime" == "bun" ]] && py_env="export PATH='${app_dir}/node_modules/.bin':\$PATH; "
    if [[ -n "$build_command" ]]; then
        as_nodeapps_timed "${nvm_use}${py_env}cd '${app_dir}' && ${build_command}" \
            || fail "Build command gagal: ${build_command}"
    fi
    [[ "$runtime" == "go" ]] && go_build_app "$app_dir" "$build_command"

    # 'pm2' itself is only installed as a global npm package under whichever
    # Node version was active at setup time (modules/nodejs.sh's `npm
    # install -g pm2`) - nvm scopes global installs PER version, so once
    # 'nvm use <version>' above swaps PATH to the app's own chosen version,
    # 'pm2' silently disappears from PATH for any app pinned to a version
    # other than the one it was installed under ("pm2: command not found",
    # only ever hit on deploy since this is the only op that calls nvm use
    # at all). Resolve pm2's absolute path FIRST, while the default nvm
    # version (where it actually lives) is still active, then invoke that
    # absolute path AFTER switching - 'env node' inside pm2's own shebang
    # still resolves to the just-switched target version, which is what
    # actually determines the app's runtime interpreter.
    # Every process in the new file (main app + workers) plus the ones the
    # panel asked to drop - each re-registered fresh below, same reason as
    # the main app (see the long comment that follows).
    local -a proc_names=()
    local name seen=","
    while IFS= read -r name; do
        [[ -n "$name" && "$name" =~ $RE_APPNAME && "$seen" != *",${name},"* ]] || continue
        proc_names+=("$name"); seen+="${name},"
    done < <(printf '%s\n' "$app"; ecosystem_app_names "${app_dir}/ecosystem.config.cjs"; echo; printf '%s\n' "${extra_delete//,/$'\n'}")

    for name in "${proc_names[@]}"; do
        rotate_pm2_log "$name"
    done

    # Zero-downtime: hanya kalau upstream app sudah ada (vhost memakainya)
    # dan app memang sedang melayani. App yang Stop / belum pernah jalan
    # di-start biasa.
    local zd_main="" zd_port="" zd_on=0 zd_file
    read -r zd_main zd_port <<<"$(zd_ports "${app_dir}/ecosystem.config.cjs")" || true
    [[ "$app" == *__zd ]] && zd_port=""
    if [[ -n "$zd_port" ]]; then
        if [[ ! -f "$(zd_upstream_file "$app")" ]]; then
            echo "Zero-downtime dilewati: upstream Nginx ${app} belum ada (aktifkan ulang di tab Deploy)"
        elif ! zd_recover "$app" "$zd_main"; then
            echo "Zero-downtime dilewati: deploy sebelumnya belum tuntas, Nginx masih memakai port cadangan"
        elif ! pm2_status_is "$app" online || ! port_listening "$zd_main"; then
            echo "Zero-downtime dilewati: ${app} tidak sedang online di port ${zd_main}"
        elif port_listening "$zd_port"; then
            echo "PERINGATAN: port cadangan ${zd_port} dipakai proses lain - zero-downtime dilewati, deploy biasa"
        else
            echo "Zero-downtime: menjalankan versi baru di port cadangan ${zd_port}..."
            zd_file=$(zd_bridge_file "$app" "$app_dir")
            as_nodeapps "PM2_BIN=\$(command -v pm2); ${nvm_use}\"\${PM2_BIN:?pm2 tidak ditemukan di PATH}\" start '${zd_file}' --update-env" >/dev/null \
                || { zd_bridge_delete "$app"; fail "Versi baru gagal dijalankan di port cadangan - versi lama tetap berjalan"; }
            if ! zd_wait_ready "${app}__zd" "$zd_port"; then
                as_nodeapps "pm2 logs '${app}__zd' --nostream --raw --lines 30 2>&1" | tail -n 30 || true
                zd_bridge_delete "$app"
                fail "Versi baru tidak siap di port cadangan ${zd_port} dalam ${ZD_READY_TIMEOUT} detik (crash, atau aplikasi tidak memakai env PORT). Versi lama tetap berjalan, tidak ada yang di-restart."
            fi
            if ! zd_switch "$app" "$zd_port"; then
                zd_bridge_delete "$app"
                fail "Nginx gagal dialihkan ke port cadangan - versi lama tetap berjalan"
            fi
            echo "Zero-downtime: versi baru siap di port ${zd_port}, Nginx dialihkan ke sana; menunggu request ke versi lama selesai..."
            zd_drain "$zd_main"
            zd_on=1
        fi
    fi

    # 'pm2 start ecosystem.config.js --update-env' on an app that's ALREADY
    # registered does not reliably re-apply structural launch options like
    # out_file/error_file - only env vars are guaranteed to update that
    # way. PM2 keeps using whatever log paths were set the very FIRST time
    # this app name was started, so a deploy predating out_file/error_file
    # being pointed at PM2_LOG_DIR/${app}.log (see
    # nodejs_build_ecosystem_config()) kept silently writing to PM2's own
    # default <name>-out-N.log/<name>-error-N.log forever - confirmed live
    # (every existing app's log dir still had exactly that split-file
    # pattern, panel's combined Logs tab showing "Belum ada output log."
    # for all of them). Deleting first forces every deploy to register the
    # process fresh, so out_file/error_file (and anything else PM2 only
    # honors at creation time) are always current. Harmless no-op (the
    # `|| true`) on a genuinely first-ever deploy, where there's nothing to
    # delete yet.
    for name in "${proc_names[@]}"; do
        as_nodeapps "pm2 delete '${name}' >/dev/null 2>&1 || true"
    done
    as_nodeapps "PM2_BIN=\$(command -v pm2); ${nvm_use}\"\${PM2_BIN:?pm2 tidak ditemukan di PATH}\" start '${app_dir}/ecosystem.config.cjs' --update-env"
    if (( zd_on )); then
        if ! zd_wait_ready "$app" "$zd_main" || ! zd_switch "$app" "$zd_main"; then
            # Nginx tetap di versi baru lewat cadangan; jangan dimatikan.
            as_nodeapps "pm2 save" || true
            fail "Proses utama ${app} tidak siap di port ${zd_main} dalam ${ZD_READY_TIMEOUT} detik. Versi baru tetap melayani lewat port cadangan ${zd_port} (proses ${app}__zd); deploy berikutnya membereskannya - cek Logs."
        fi
        zd_drain "$zd_port"
        zd_bridge_delete "$app"
        echo "Zero-downtime: proses utama siap di port ${zd_main}, Nginx kembali ke sana, proses cadangan dihapus"
    elif [[ -n "$zd_port" && -f "$(zd_upstream_file "$app")" ]]; then
        # App tadinya tidak online, tapi Nginx masih di port lain (sisa
        # deploy terputus / port app diganti) atau proses cadangan masih
        # ada: bereskan setelah proses utama siap.
        local zd_cur
        zd_cur=$(zd_upstream_port "$app")
        if [[ "$zd_cur" != "$zd_main" ]] || pm2_has_process "${app}__zd"; then
            if zd_wait_ready "$app" "$zd_main" && zd_recover "$app" "$zd_main"; then
                echo "Zero-downtime: Nginx kembali ke port utama ${zd_main}"
            else
                echo "PERINGATAN: proses utama belum siap, Nginx tetap di port ${zd_cur}"
            fi
        fi
    fi
    as_nodeapps "pm2 save"
    echo "OK: ${app} deployed via PM2"
}

# ---------------------------------------------------------------------------
# Deploy di background
# ---------------------------------------------------------------------------
# Build (npm/go/bun/uv) bisa jauh lebih lama dari batas request HTTP - deploy
# yang dipicu dari UI dijalankan sebagai unit systemd sementara
# "yuuka-deploy-<app>" (nama unit tetap = kunci: satu deploy per app), dengan
# langkah persis sama dengan pm2-deploy (build tetap sebagai nodeapps).
#   - Argumen divalidasi di sini lalu disimpan ke file root-only (NUL-separated);
#     tidak pernah disisipkan ke string shell / command line unit.
#   - ProtectSystem=full = sandbox yang sama dengan PHP-FPM panel, tempat
#     pm2-deploy biasa berjalan.
#   - KillMode=process: kalau daemon PM2 nodeapps kebetulan baru dinyalakan
#     dari deploy ini, ia tidak ikut dimatikan saat unit selesai.
deploy_unit() {
    printf 'yuuka-deploy-%s.service' "$1"
}

deploy_running() {
    local st
    st=$(systemctl is-active "$(deploy_unit "$1")" 2>/dev/null) || true
    [[ "$st" == "active" || "$st" == "activating" || "$st" == "reloading" ]]
}

deploy_validate_args() {
    local app="$1" node_version="$2" build_command="$3" extra_delete="$4" runtime="$5" name
    require_match "$app" "$RE_APPNAME" "appname"
    [[ -z "$runtime" ]] || require_match "$runtime" "$RE_DEPLOY_RUNTIME" "runtime"
    [[ -z "$build_command" ]] || require_match "$build_command" "$RE_BUILD_COMMAND" "build command"
    if [[ -n "$node_version" && "$node_version" != "unknown" ]]; then
        require_match "$node_version" "$RE_NODE_VERSION" "node_version"
    fi
    if [[ -n "$extra_delete" ]]; then
        for name in ${extra_delete//,/ }; do
            require_match "$name" "$RE_APPNAME" "nama proses"
        done
    fi
    require_path_within "${NODEAPPS_BASE}/${app}" "$NODEAPPS_BASE" >/dev/null
}

op_pm2_deploy_start() {
    local app="${1:-}" node_version="${2:-}" build_command="${3:-}" extra_delete="${4:-}" runtime="${5:-}"
    deploy_validate_args "$app" "$node_version" "$build_command" "$extra_delete" "$runtime"
    command -v systemd-run >/dev/null 2>&1 || fail "systemd-run tidak tersedia"

    install -d -m 700 -o root -g root "$DEPLOY_JOB_DIR" "$DEPLOY_LOG_DIR"
    exec 9>"${DEPLOY_JOB_DIR}/${app}.lock"
    flock -n 9 || fail "Deploy ${app} sedang dijadwalkan, coba lagi sebentar"
    deploy_running "$app" && fail "Deploy ${app} masih berjalan - tunggu sampai selesai"

    local eco="${DEPLOY_JOB_DIR}/${app}.eco" args="${DEPLOY_JOB_DIR}/${app}.args" log="${DEPLOY_LOG_DIR}/${app}.log"
    rm -f -- "$eco" "$args"
    ( umask 077; cat > "$eco" )
    [[ -s "$eco" ]] || { rm -f -- "$eco"; fail "Ecosystem config kosong"; }
    ( umask 077; printf '%s\0' "$node_version" "$build_command" "$extra_delete" "$runtime" > "$args" )
    [[ -f "$log" ]] && mv -f -- "$log" "${DEPLOY_LOG_DIR}/${app}.prev.log"
    ( umask 077; : > "$log" )

    local self
    self=$(readlink -f -- "${BASH_SOURCE[0]}")
    systemctl reset-failed "$(deploy_unit "$app")" >/dev/null 2>&1 || true
    if ! systemd-run --unit="$(deploy_unit "$app")" --collect --quiet \
        --description="Yuuka Panel: deploy ${app}" \
        -p KillMode=process -p RuntimeMaxSec=3600 -p ProtectSystem=full \
        -- /bin/bash "$self" pm2-deploy-job "$app" < /dev/null > /dev/null 2>&1 9>&-; then
        rm -f -- "$eco" "$args"
        echo "=== $(date -Iseconds) gagal dijadwalkan ===" >> "$log"
        fail "Gagal menjadwalkan deploy di background"
    fi
    echo "OK: deploy ${app} dimulai di background"
}

# Dijalankan HANYA oleh unit dari op_pm2_deploy_start (root, tanpa sudo).
op_pm2_deploy_job() {
    local app="${1:-}"
    [[ -z "${SUDO_USER:-}" && "$EUID" -eq 0 ]] || fail "pm2-deploy-job hanya dijalankan oleh unit deploy background"
    require_match "$app" "$RE_APPNAME" "appname"
    local eco="${DEPLOY_JOB_DIR}/${app}.eco" args="${DEPLOY_JOB_DIR}/${app}.args" log="${DEPLOY_LOG_DIR}/${app}.log"
    [[ -f "$eco" && -f "$args" && ! -L "$eco" && ! -L "$args" ]] || fail "Job deploy ${app} tidak ditemukan"

    local -a a=()
    mapfile -d '' -t a < "$args"
    rm -f -- "$args"
    exec >> "$log" 2>&1
    echo "=== $(date -Iseconds) deploy ${app} dimulai ==="
    # Bukan "( ... ) || rc=$?": bash mematikan errexit di dalam subshell yang
    # status keluarnya diuji, sehingga langkah yang gagal tidak lagi
    # menghentikan deploy. set +e hanya di shell induk, subshell tetap -e.
    local rc
    set +e
    ( set -e; op_pm2_deploy "$app" "${a[0]:-}" "${a[1]:-}" "${a[2]:-}" "${a[3]:-}" < "$eco" )
    rc=$?
    set -e
    rm -f -- "$eco"
    echo "=== $(date -Iseconds) selesai (exit=${rc}) ==="
    audit "pm2-deploy-job" "${app}:exit=${rc}"
    return "$rc"
}

# state:running|success|failed|none, exit:, started:, finished:, lalu "---" + log.
op_pm2_deploy_status() {
    local app="${1:-}" lines="${2:-200}"
    require_match "$app" "$RE_APPNAME" "appname"
    [[ "$lines" =~ ^[0-9]{1,4}$ ]] && (( lines >= 1 && lines <= 2000 )) || lines=200
    local log="${DEPLOY_LOG_DIR}/${app}.log" state="none" code="" started="" finished="" end_line=""
    if deploy_running "$app"; then
        state="running"
    elif [[ -s "$log" ]]; then
        end_line=$(grep -a '^=== .* selesai (exit=[0-9]*) ===$' "$log" | tail -n 1) || true
        if [[ "$end_line" =~ exit=([0-9]+) ]]; then
            code="${BASH_REMATCH[1]}"
            [[ "$code" == "0" ]] && state="success" || state="failed"
        else
            state="failed" # dihentikan (timeout / reboot / gagal dijadwalkan)
        fi
    fi
    if [[ -s "$log" ]]; then
        started=$(grep -a -m1 '^=== .* dimulai ===$' "$log" | awk '{print $2}') || true
        [[ -n "$end_line" ]] && finished=$(awk '{print $2}' <<<"$end_line")
    fi
    echo "state:${state}"
    echo "exit:${code}"
    echo "started:${started}"
    echo "finished:${finished}"
    echo "---"
    [[ -f "$log" ]] && tail -n "$lines" -- "$log"
    return 0
}

# Nama app yang deploy background-nya sedang berjalan, satu per baris.
op_pm2_deploy_list() {
    systemctl list-units --type=service --state=active,activating --no-legend --plain 'yuuka-deploy-*' 2>/dev/null \
        | awk '{print $1}' | sed -n 's/^yuuka-deploy-\([a-zA-Z0-9_-]*\)\.service$/\1/p'
    return 0
}

# ---------------------------------------------------------------------------
# Firewall (UFW) & Fail2ban
# ---------------------------------------------------------------------------
# PHP-FPM panel berjalan dengan ProtectSystem=full: /etc read-only kecuali
# /etc/nginx, /etc/cron.d, /etc/letsencrypt. Aturan UFW (/etc/ufw) dan
# konfigurasi Fail2ban (/etc/fail2ban) karena itu diubah dari unit systemd
# sementara di luar sandbox (security_outside, systemd-run --wait --pipe),
# pola yang sama dengan runtime-task. Semua argumen divalidasi di kedua sisi.
#
# Pengunjung lewat Cloudflare / Cloudflare Tunnel tersambung dari IP
# Cloudflare / 127.0.0.1, jadi ban iptables/nftables tidak mengenai mereka:
# jail panel & WordPress juga menulis "deny <ip>;" ke /etc/nginx/yuuka-banned/
# (di-include di http{}; real_ip Cloudflare per vhost membuat deny memakai IP
# asli pengunjung).
F2B_ENV="/etc/fail2ban/yuuka-panel.env"
F2B_JAIL_FILE="/etc/fail2ban/jail.d/yuuka.local"
NGINX_BAN_DIR="/etc/nginx/yuuka-banned"
NGINX_BAN_HELPER="/usr/local/sbin/yuuka-nginx-ban"
PANEL_AUTH_FAIL_LOG="/opt/server-panel/storage/logs/auth-fail.log"
RE_F2B_JAIL='^(sshd|yuuka-panel|yuuka-wordpress|recidive)$'
RE_FW_PORT='^(any|[0-9]{1,5}(:[0-9]{1,5})?)(/(tcp|udp))?$'

# Satu alamat IP (v4/v6), tanpa prefix.
valid_ip() {
    [[ "$1" =~ ^[0-9a-fA-F:.]{2,45}$ ]] || return 1
    python3 -I -c 'import ipaddress,sys; ipaddress.ip_address(sys.argv[1])' "$1" 2>/dev/null
}

# IP atau network CIDR (v4/v6).
valid_cidr() {
    [[ "$1" =~ ^[0-9a-fA-F:.]{2,45}(/[0-9]{1,3})?$ ]] || return 1
    python3 -I -c 'import ipaddress,sys; ipaddress.ip_network(sys.argv[1], strict=False)' "$1" 2>/dev/null
}

ssh_ports() {
    local ports=""
    if command -v sshd >/dev/null 2>&1 || [[ -x /usr/sbin/sshd ]]; then
        ports=$(/usr/sbin/sshd -T 2>/dev/null | awk '$1=="port"{print $2}')
        [[ -n "$ports" ]] || ports=$(grep -hiE '^[[:space:]]*Port[[:space:]]+[0-9]+' /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf 2>/dev/null | awk '{print $2}')
        [[ -n "$ports" ]] || ports=22
    fi
    printf '%s\n' $ports | grep -E '^[0-9]{1,5}$' | sort -un | tr '\n' ' ' | sed 's/ $//'
}

panel_listen_ports() {
    local vhost
    vhost=$(panel_vhost_file)
    [[ -n "$vhost" && -f "$vhost" ]] || return 0
    grep -hoE '^[[:space:]]*listen[[:space:]]+(\[::\]:)?[0-9]{1,5}' "$vhost" | grep -oE '[0-9]{1,5}$' | sort -un | tr '\n' ' ' | sed 's/ $//'
}

protected_ports() {
    printf '%s %s\n' "$(ssh_ports)" "$(panel_listen_ports)" | tr ' ' '\n' | grep -E '^[0-9]+$' | sort -un | tr '\n' ' ' | sed 's/ $//'
}

# Menjalankan "security-inner <args>" di luar sandbox PHP-FPM bila /etc
# read-only di sini; return 1 = sudah di luar sandbox, jalankan langsung.
security_outside() {
    if ( : > /etc/.yuuka-rw-probe ) 2>/dev/null; then
        rm -f /etc/.yuuka-rw-probe
        return 1
    fi
    command -v systemd-run >/dev/null 2>&1 || fail "systemd-run tidak tersedia"
    local self rc=0
    self=$(readlink -f -- "${BASH_SOURCE[0]}")
    systemd-run --quiet --wait --pipe --collect --unit="yuuka-security-$$-$(date +%s)" \
        --description="Yuuka Panel: security $*" -- /bin/bash "$self" security-inner "$@" < /dev/null || rc=$?
    exit "$rc"
}

op_security_inner() {
    [[ -z "${SUDO_USER:-}" && "$EUID" -eq 0 ]] || fail "security-inner hanya dijalankan oleh unit systemd panel"
    local kind="${1:-}"; shift || true
    case "$kind" in
        fw)  security_fw_do "$@" ;;
        f2b) security_f2b_do "$@" ;;
        *)   fail "Aksi keamanan tidak dikenal" ;;
    esac
}

ufw_active() {
    command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q '^Status: active'
}

f2b_active() {
    command -v fail2ban-client >/dev/null 2>&1 && fail2ban-client ping >/dev/null 2>&1
}

# --- Konfigurasi Fail2ban panel (key=value, tidak pernah di-source) --------
f2b_key_regex() {
    case "$1" in
        MAXRETRY) echo '^([1-9]|[1-9][0-9]|100)$' ;;
        WP_MAXRETRY) echo '^([1-9]|[1-9][0-9]|1[0-9][0-9]|200)$' ;;
        FINDTIME) echo '^[0-9]{2,6}$' ;;
        BANTIME) echo '^[0-9]{2,8}$' ;;
        JAIL_SSHD|JAIL_PANEL|JAIL_WORDPRESS|JAIL_RECIDIVE) echo '^[01]$' ;;
        IGNOREIP) echo '^[0-9a-fA-F:./ ]{0,2000}$' ;;
        *) return 1 ;;
    esac
}

f2b_default() {
    case "$1" in
        MAXRETRY) echo 5 ;; WP_MAXRETRY) echo 10 ;; FINDTIME) echo 600 ;; BANTIME) echo 3600 ;;
        JAIL_SSHD|JAIL_PANEL|JAIL_WORDPRESS|JAIL_RECIDIVE) echo 1 ;;
        IGNOREIP) echo "" ;;
    esac
}

f2b_env_get() {
    local key="$1" re val=""
    re=$(f2b_key_regex "$key") || return 1
    [[ -f "$F2B_ENV" ]] && val=$(grep -E "^${key}=" "$F2B_ENV" | tail -n 1 | cut -d= -f2-)
    [[ "$val" =~ $re ]] || val=$(f2b_default "$key")
    printf '%s' "$val"
}

f2b_env_set() {
    local key="$1" val="$2" re tmp
    re=$(f2b_key_regex "$key") || fail "Kunci pengaturan Fail2ban tidak dikenal"
    [[ "$val" =~ $re ]] || fail "Nilai tidak valid untuk ${key}"
    case "$key" in
        FINDTIME) (( val >= 60 && val <= 604800 )) || fail "Rentang deteksi harus 60-604800 detik" ;;
        BANTIME)  (( val >= 60 && val <= 31536000 )) || fail "Lama blokir harus 60 detik - 1 tahun" ;;
    esac
    install -d -m 755 "$(dirname "$F2B_ENV")"
    tmp=$(mktemp "${F2B_ENV}.XXXXXX")
    [[ -f "$F2B_ENV" ]] && grep -vE "^${key}=" "$F2B_ENV" > "$tmp" || true
    printf '%s=%s\n' "$key" "$val" >> "$tmp"
    chmod 644 "$tmp"
    mv -f "$tmp" "$F2B_ENV"
}

f2b_write_static_files() {
    install -d -m 755 "$NGINX_BAN_DIR"
    cat > "$NGINX_BAN_HELPER" <<'HELPER_EOF'
#!/bin/bash
# Dikelola Yuuka Panel (panel-exec.sh security-f2b apply) - dipanggil
# action Fail2ban "yuuka-nginx-deny": add|del <jail> <ip>, flush <jail>.
set -euo pipefail
dir=/etc/nginx/yuuka-banned
cmd="${1:-}" jail="${2:-}" ip="${3:-}"
[[ "$jail" =~ ^[a-z0-9-]{1,32}$ ]] || exit 2
if [[ "$cmd" == add || "$cmd" == del ]]; then
    [[ "$ip" =~ ^[0-9a-fA-F:.]{2,45}$ ]] || exit 2
    python3 -I -c 'import ipaddress,sys; ipaddress.ip_address(sys.argv[1])' "$ip" 2>/dev/null || exit 2
fi
mkdir -p "$dir"
f="$dir/$jail.conf"
exec 9>"$dir/.lock"
flock 9
[[ -f "$f" ]] || : > "$f"
cp -p "$f" "$f.bak"
case "$cmd" in
    add)   grep -qxF "deny $ip;" "$f" || printf 'deny %s;\n' "$ip" >> "$f" ;;
    del)   grep -vxF "deny $ip;" "$f" > "$f.new" || true; mv -f "$f.new" "$f" ;;
    flush) : > "$f" ;;
    *)     rm -f "$f.bak"; exit 2 ;;
esac
if nginx -t >/dev/null 2>&1; then
    systemctl reload nginx >/dev/null 2>&1 || nginx -s reload >/dev/null 2>&1 || true
else
    mv -f "$f.bak" "$f"
fi
rm -f "$f.bak"
HELPER_EOF
    chmod 755 "$NGINX_BAN_HELPER"

    cat > /etc/fail2ban/action.d/yuuka-nginx-deny.conf <<'ACTION_EOF'
# Dikelola Yuuka Panel. Blokir di Nginx (pengunjung lewat Cloudflare/Tunnel).
[Definition]
actionstart = /usr/local/sbin/yuuka-nginx-ban flush <name>
actionstop = /usr/local/sbin/yuuka-nginx-ban flush <name>
actioncheck =
actionban = /usr/local/sbin/yuuka-nginx-ban add <name> <ip>
actionunban = /usr/local/sbin/yuuka-nginx-ban del <name> <ip>
allowipv6 = auto

[Init]
name = default
ACTION_EOF

    # Baris ditulis panel (Auth::recordAuthFailure): hanya timestamp + IP
    # yang sudah divalidasi - username tidak pernah ikut, jadi tidak bisa
    # dipakai untuk menyelipkan IP lain ke regex.
    cat > /etc/fail2ban/filter.d/yuuka-panel.conf <<'FILTER_EOF'
# Dikelola Yuuka Panel: login panel / kode 2FA salah.
[Definition]
failregex = ^\s*yuuka-panel-auth-fail ip=<ADDR>$
ignoreregex =
datepattern = ^%%Y-%%m-%%dT%%H:%%M:%%S%%z
FILTER_EOF

    # Format log Nginx "combined": $remote_addr di awal baris (IP asli via
    # real_ip Cloudflare). wp-login.php yang gagal menjawab 200 (form tampil
    # lagi), yang berhasil 302 - jadi hanya POST berstatus 200 dihitung.
    cat > /etc/fail2ban/filter.d/yuuka-wordpress.conf <<'FILTER_EOF'
# Dikelola Yuuka Panel: brute force wp-login.php / xmlrpc.php.
[Definition]
# Fail2ban membuang teks tanggal dari baris sebelum failregex dicocokkan,
# sehingga "[26/Dec/2026:10:00:00 +0000]" tersisa "[]".
failregex = ^<ADDR> \S+ \S+ \[\] "POST /(?:[^" ]*/)?(?:wp-login\.php|xmlrpc\.php)(?:\?[^" ]*)? HTTP/[0-9.]+" 200 
ignoreregex =
datepattern = ^[^\[]*\[({DATE})
FILTER_EOF

    printf '%s\n' "# Dikelola Yuuka Panel: IP yang diblokir Fail2ban (jail panel & WordPress)." \
        "include ${NGINX_BAN_DIR}/*.conf;" > /etc/nginx/conf.d/yuuka-banned.conf
    chmod 644 /etc/nginx/conf.d/yuuka-banned.conf

    # Glob logpath jail WordPress harus selalu cocok minimal satu file,
    # kalau tidak jail gagal dimuat di server yang belum punya website.
    if [[ -d /var/log/nginx && ! -e /var/log/nginx/yuuka-f2b-access.log ]]; then
        install -m 640 -o root -g adm /dev/null /var/log/nginx/yuuka-f2b-access.log 2>/dev/null \
            || install -m 640 /dev/null /var/log/nginx/yuuka-f2b-access.log
    fi

    if [[ ! -f "$PANEL_AUTH_FAIL_LOG" ]]; then
        install -m 640 -o panel -g panel /dev/null "$PANEL_AUTH_FAIL_LOG" 2>/dev/null \
            || install -m 640 /dev/null "$PANEL_AUTH_FAIL_LOG"
    fi
}

f2b_build_jail() {
    local maxretry findtime bantime wp_max ignore ssh_p panel_p sshd_on=false sshd_backend="" panel_on=false wp_on=false rec_on=false
    maxretry=$(f2b_env_get MAXRETRY); findtime=$(f2b_env_get FINDTIME); bantime=$(f2b_env_get BANTIME)
    wp_max=$(f2b_env_get WP_MAXRETRY); ignore=$(f2b_env_get IGNOREIP)
    ssh_p=$(ssh_ports); panel_p=$(panel_listen_ports)

    local cidr clean=""
    for cidr in $ignore; do valid_cidr "$cidr" && clean+=" ${cidr}"; done

    if [[ "$(f2b_env_get JAIL_SSHD)" == 1 && -n "$ssh_p" ]]; then
        if [[ -d /run/systemd/system ]] && python3 -I -c 'import systemd.journal' 2>/dev/null; then
            sshd_on=true; sshd_backend="backend = systemd"
        elif [[ -f /var/log/auth.log ]]; then
            sshd_on=true; sshd_backend=$'backend = auto\nlogpath = /var/log/auth.log'
        fi
    fi
    [[ "$(f2b_env_get JAIL_PANEL)" == 1 ]] && panel_on=true
    [[ "$(f2b_env_get JAIL_WORDPRESS)" == 1 ]] && wp_on=true
    if [[ "$(f2b_env_get JAIL_RECIDIVE)" == 1 ]] && grep -qE '^[[:space:]]*logtarget[[:space:]]*=[[:space:]]*/var/log/fail2ban.log' /etc/fail2ban/fail2ban.conf /etc/fail2ban/fail2ban.local 2>/dev/null; then
        rec_on=true
    fi
    local panel_ports_csv="http,https"
    [[ -n "$panel_p" ]] && panel_ports_csv+=",${panel_p// /,}"

    cat <<JAIL_EOF
# Dikelola Yuuka Panel (Sistem > Keamanan Server) - jangan diedit manual,
# ditulis ulang setiap perubahan. Nilai: ${F2B_ENV}.
[DEFAULT]
ignoreip = 127.0.0.1/8 ::1${clean}
bantime = ${bantime}
findtime = ${findtime}
maxretry = ${maxretry}

[sshd]
enabled = ${sshd_on}
port = ${ssh_p// /,}
${sshd_backend}

[yuuka-panel]
enabled = ${panel_on}
filter = yuuka-panel
backend = auto
logpath = ${PANEL_AUTH_FAIL_LOG}
port = ${panel_ports_csv}
action = yuuka-nginx-deny[name=yuuka-panel]
         %(action_)s

[yuuka-wordpress]
enabled = ${wp_on}
filter = yuuka-wordpress
backend = auto
logpath = /var/log/nginx/*-access.log
maxretry = ${wp_max}
port = http,https
action = yuuka-nginx-deny[name=yuuka-wordpress]
         %(action_)s

[recidive]
enabled = ${rec_on}
backend = auto
logpath = /var/log/fail2ban.log
banaction = %(banaction_allports)s
bantime = 604800
findtime = 86400
maxretry = 5
JAIL_EOF
}

f2b_restart_service() {
    if [[ -d /run/systemd/system ]]; then
        systemctl enable fail2ban >/dev/null 2>&1 || true
        if systemctl is-active --quiet fail2ban; then
            fail2ban-client reload >/dev/null 2>&1 || systemctl restart fail2ban
        else
            systemctl restart fail2ban
        fi
    elif f2b_active; then
        fail2ban-client reload >/dev/null 2>&1
    else
        fail2ban-client -x start >/dev/null
    fi
}

security_f2b_apply() {
    command -v fail2ban-client >/dev/null 2>&1 || fail "Fail2ban belum terpasang - pasang dulu dari halaman Keamanan Server"
    f2b_write_static_files
    if ! nginx -t >/dev/null 2>&1; then
        rm -f /etc/nginx/conf.d/yuuka-banned.conf
        nginx -t >/dev/null 2>&1 && fail "Konfigurasi blokir Nginx ditolak nginx -t (dibatalkan)"
    fi
    local new old=""
    new=$(mktemp)
    f2b_build_jail > "$new"
    [[ -f "$F2B_JAIL_FILE" ]] && { old=$(mktemp); cp -p "$F2B_JAIL_FILE" "$old"; }
    install -m 644 "$new" "$F2B_JAIL_FILE"
    rm -f "$new"
    local test_out
    if ! test_out=$(fail2ban-client -t 2>&1); then
        if [[ -n "$old" ]]; then mv -f "$old" "$F2B_JAIL_FILE"; else rm -f "$F2B_JAIL_FILE"; fi
        fail "Konfigurasi Fail2ban ditolak (dibatalkan): $(tail -n 3 <<<"$test_out" | tr '\n' ' ')"
    fi
    rm -f "${old:-/nonexistent}"
    systemctl reload nginx >/dev/null 2>&1 || nginx -s reload >/dev/null 2>&1 || true
    f2b_restart_service || fail "Fail2ban gagal dijalankan ulang, cek: journalctl -u fail2ban"
    echo "OK: konfigurasi Fail2ban diterapkan"
}

security_f2b_do() {
    local action="${1:-}"; shift || true
    case "$action" in
        apply) security_f2b_apply ;;
        set)
            local key="${1:-}" val="${2:-}"
            [[ "$key" != "IGNOREIP" ]] || fail "Pakai ignore-add / ignore-del untuk whitelist"
            f2b_env_set "$key" "$val"
            if command -v fail2ban-client >/dev/null 2>&1; then security_f2b_apply; else echo "OK: disimpan"; fi
            ;;
        ignore-add|ignore-del)
            local cidr="${1:-}" cur out="" x
            valid_cidr "$cidr" || fail "IP / CIDR tidak valid"
            cur=$(f2b_env_get IGNOREIP)
            for x in $cur; do [[ "$x" == "$cidr" ]] || out+="${out:+ }${x}"; done
            if [[ "$action" == "ignore-add" ]]; then
                (( $(wc -w <<<"$out") < 50 )) || fail "Whitelist maksimal 50 entri"
                out+="${out:+ }${cidr}"
            fi
            f2b_env_set IGNOREIP "$out"
            if command -v fail2ban-client >/dev/null 2>&1; then security_f2b_apply; else echo "OK: disimpan"; fi
            ;;
        ban)
            local jail="${1:-}" ip="${2:-}"
            require_match "$jail" "$RE_F2B_JAIL" "jail"
            valid_ip "$ip" || fail "IP tidak valid"
            f2b_active || fail "Fail2ban tidak berjalan"
            fail2ban-client set "$jail" banip "$ip" >/dev/null || fail "Gagal memblokir ${ip} (jail ${jail} aktif?)"
            echo "OK: ${ip} diblokir (${jail})"
            ;;
        unban)
            local jail="${1:-}" ip="${2:-}"
            valid_ip "$ip" || fail "IP tidak valid"
            f2b_active || fail "Fail2ban tidak berjalan"
            if [[ "$jail" == "all" ]]; then
                fail2ban-client unban "$ip" >/dev/null || fail "Gagal membuka blokir ${ip}"
            else
                require_match "$jail" "$RE_F2B_JAIL" "jail"
                fail2ban-client set "$jail" unbanip "$ip" >/dev/null || fail "Gagal membuka blokir ${ip}"
            fi
            echo "OK: blokir ${ip} dibuka"
            ;;
        *) fail "Aksi Fail2ban tidak dikenal" ;;
    esac
}

# --- UFW ------------------------------------------------------------------
ufw_port_is_protected() {
    local port="$1" p
    for p in $(protected_ports); do [[ "$port" == "$p" ]] && return 0; done
    return 1
}

security_fw_do() {
    command -v ufw >/dev/null 2>&1 || fail "UFW tidak terpasang"
    local action="${1:-}"; shift || true
    case "$action" in
        enable)
            local p
            for p in $(protected_ports); do ufw allow "${p}/tcp" >/dev/null; done
            ufw --force enable >/dev/null
            echo "OK: firewall aktif (port terlindungi dibuka: $(protected_ports))"
            ;;
        disable)
            ufw disable >/dev/null
            echo "OK: firewall dimatikan"
            ;;
        allow|deny)
            local spec="${1:-}" from="${2:-}" port proto="" lo hi
            require_match "$spec" "$RE_FW_PORT" "port"
            port="${spec%%/*}"; [[ "$spec" == */* ]] && proto="${spec##*/}"
            [[ -z "$from" ]] || valid_cidr "$from" || fail "IP / CIDR sumber tidak valid"
            if [[ "$port" == "any" ]]; then
                [[ -n "$from" ]] || fail "Port 'any' hanya bisa dipakai bersama IP sumber"
                [[ -z "$proto" ]] || fail "Port 'any' tidak memakai protokol"
            else
                lo="${port%%:*}"; hi="${port##*:}"
                (( lo >= 1 && lo <= 65535 && hi >= 1 && hi <= 65535 && lo <= hi )) || fail "Port harus 1-65535"
                [[ "$port" != *:* || -n "$proto" ]] || fail "Rentang port wajib memilih tcp atau udp"
            fi
            if [[ "$action" == "deny" && -z "$from" ]]; then
                [[ "$port" != *:* ]] || fail "Deny rentang port tanpa IP sumber tidak diizinkan dari panel"
                ufw_port_is_protected "$port" && fail "Port ${port} dipakai SSH/panel - menutupnya akan mengunci akses ke server"
            fi
            local -a argv=()
            if [[ -z "$from" ]]; then
                argv=("$action" "$spec")
            else
                [[ "$action" == "deny" ]] && argv=(prepend deny) || argv=(allow)
                argv+=(from "$from")
                if [[ "$port" != "any" ]]; then
                    argv+=(to any port "$port")
                    [[ -n "$proto" ]] && argv+=(proto "$proto")
                fi
            fi
            local out
            out=$(ufw "${argv[@]}" 2>&1) || fail "UFW menolak aturan: ${out}"
            echo "OK: ${out}"
            ;;
        delete)
            local idx="${1:-}" spec="${2:-}" line p
            [[ "$idx" =~ ^[0-9]{1,4}$ ]] || fail "Nomor aturan tidak valid"
            [[ "$spec" =~ ^ufw\ [A-Za-z0-9\ ./:\'_-]{1,200}$ ]] || fail "Aturan tidak valid"
            mapfile -t _rules < <(ufw show added 2>/dev/null | grep '^ufw ')
            line="${_rules[$idx]:-}"
            [[ -n "$line" && "$line" == "$spec" ]] || fail "Daftar aturan sudah berubah - muat ulang halaman"
            if [[ "$spec" =~ ^ufw\ (allow|limit)\  && ! "$spec" =~ \ from\  ]]; then
                [[ "$spec" == *OpenSSH* ]] && fail "Aturan SSH tidak bisa dihapus dari panel (mencegah terkunci di luar server)"
                for p in $(protected_ports); do
                    [[ "$spec" =~ (^|[^0-9])${p}(/|$|\ ) ]] && fail "Aturan untuk port ${p} (SSH/panel) tidak bisa dihapus dari panel"
                done
            fi
            local -a words=()
            mapfile -t words < <(xargs -n1 <<<"$spec")
            [[ "${words[0]:-}" == "ufw" && ${#words[@]} -ge 2 ]] || fail "Aturan tidak valid"
            ufw --force delete "${words[@]:1}" >/dev/null || fail "Gagal menghapus aturan"
            echo "OK: aturan dihapus"
            ;;
        *) fail "Aksi firewall tidak dikenal" ;;
    esac
}

# Validasi sintaks argumen SEBELUM keluar sandbox (systemd-run): argumen
# yang jelas salah tidak pernah sampai ke unit root di luar sandbox.
# Pengecekan yang butuh kondisi sistem (port terlindungi, daftar aturan
# saat ini, status fail2ban) tetap di security_fw_do / security_f2b_do.
security_fw_precheck() {
    case "${1:-}" in
        enable|disable) ;;
        allow|deny)
            require_match "${2:-}" "$RE_FW_PORT" "port"
            local port="${2%%/*}"
            if [[ "$port" != "any" ]]; then
                local lo="${port%%:*}" hi="${port##*:}"
                (( 10#$lo >= 1 && 10#$lo <= 65535 && 10#$hi >= 1 && 10#$hi <= 65535 && 10#$lo <= 10#$hi )) || fail "Port harus 1-65535"
            fi
            [[ -z "${3:-}" ]] || valid_cidr "$3" || fail "IP / CIDR sumber tidak valid"
            ;;
        delete)
            [[ "${2:-}" =~ ^[0-9]{1,4}$ ]] || fail "Nomor aturan tidak valid"
            [[ "${3:-}" =~ ^ufw\ [A-Za-z0-9\ ./:\'_-]{1,200}$ ]] || fail "Aturan tidak valid"
            ;;
        *) fail "Aksi firewall tidak dikenal" ;;
    esac
}

security_f2b_precheck() {
    case "${1:-}" in
        apply) ;;
        set)
            local re
            [[ "${2:-}" != "IGNOREIP" ]] || fail "Pakai ignore-add / ignore-del untuk whitelist"
            re=$(f2b_key_regex "${2:-}") || fail "Kunci pengaturan Fail2ban tidak dikenal"
            [[ "${3:-}" =~ $re ]] || fail "Nilai tidak valid untuk ${2}"
            ;;
        ignore-add|ignore-del) valid_cidr "${2:-}" || fail "IP / CIDR tidak valid" ;;
        ban|unban)
            [[ "$1" == "unban" && "${2:-}" == "all" ]] || require_match "${2:-}" "$RE_F2B_JAIL" "jail"
            valid_ip "${3:-}" || fail "IP tidak valid"
            ;;
        *) fail "Aksi Fail2ban tidak dikenal" ;;
    esac
}

op_security_fw() {
    security_fw_precheck "$@"
    security_outside fw "$@" || security_fw_do "$@"
}

op_security_f2b() {
    security_f2b_precheck "$@"
    security_outside f2b "$@" || security_f2b_do "$@"
}

# Status (read-only, berjalan di dalam sandbox).
op_security_status() {
    echo "ssh_ports:$(ssh_ports)"
    echo "panel_ports:$(panel_listen_ports)"
    echo "protected:$(protected_ports)"
    if command -v ufw >/dev/null 2>&1; then
        echo "ufw:1"
        ufw_active && echo "ufw_active:1" || echo "ufw_active:0"
        ufw status verbose 2>/dev/null | sed -n 's/^Default: /ufw_default:/p'
        ufw show added 2>/dev/null | grep '^ufw ' | sed 's/^/rule:/'
    else
        echo "ufw:0"
    fi
    if command -v fail2ban-client >/dev/null 2>&1; then
        echo "f2b:1"
        local k
        for k in MAXRETRY WP_MAXRETRY FINDTIME BANTIME JAIL_SSHD JAIL_PANEL JAIL_WORDPRESS JAIL_RECIDIVE IGNOREIP; do
            echo "conf:${k}=$(f2b_env_get "$k")"
        done
        if f2b_active; then
            echo "f2b_active:1"
            local jails j st
            jails=$(fail2ban-client status 2>/dev/null | sed -n 's/.*Jail list:[[:space:]]*//p' | tr -d ' ' | tr ',' ' ')
            for j in $jails; do
                [[ "$j" =~ ^[a-zA-Z0-9_-]{1,40}$ ]] || continue
                st=$(fail2ban-client status "$j" 2>/dev/null) || continue
                printf 'jail:%s|%s|%s|%s|%s\n' "$j" \
                    "$(sed -n 's/.*Currently failed:[[:space:]]*//p' <<<"$st")" \
                    "$(sed -n 's/.*Currently banned:[[:space:]]*//p' <<<"$st")" \
                    "$(sed -n 's/.*Total banned:[[:space:]]*//p' <<<"$st")" \
                    "$(sed -n 's/.*Banned IP list:[[:space:]]*//p' <<<"$st" | tr -s ' ')"
            done
        else
            echo "f2b_active:0"
        fi
    else
        echo "f2b:0"
    fi
    return 0
}

# JSON array of the apps[] entries currently in an app's
# ecosystem.config.cjs ("[]" if there is no file yet) - lets the panel adopt
# worker entries that were added to the file by hand into its own
# database (NodeService::adoptManualWorkers()), so the next regenerate
# keeps them instead of silently dropping them.
op_pm2_ecosystem_read() {
    local app="$1"
    require_match "$app" "$RE_APPNAME" "appname"
    local file="${NODEAPPS_BASE}/${app}/ecosystem.config.cjs"
    require_path_within "$(dirname "$file")" "$NODEAPPS_BASE" >/dev/null
    if [[ ! -f "$file" ]]; then
        echo '{"apps":[],"repaired":false,"error":null}'
        return 0
    fi
    # Output: {"apps":[...], "repaired":bool, "error":string|null}. A file
    # with a syntax error used to be reported as "no extra entries" and
    # then silently overwritten; now the error (with line number) is
    # returned, and the most common hand-edit mistake - a missing comma
    # between two apps[] objects - is repaired for reading only.
    # Evaluated as nodeapps (the file is writable by the app's own code).
    as_nodeapps "node - '${file}'" <<'ECOSYSTEM_READ_JS' || fail "ecosystem.config.cjs tidak bisa dibaca"
const fs = require('fs'), vm = require('vm'), path = require('path');
const file = process.argv[process.argv.length - 1];
const out = { apps: [], repaired: false, error: null };
function load(src) {
  const m = { exports: {} };
  vm.runInNewContext(src, {
    module: m, exports: m.exports, require: require, process: process, console: console,
    __filename: file, __dirname: path.dirname(file),
  }, { filename: file, timeout: 5000 });
  return m.exports;
}
function describe(e) {
  const msg = String((e && e.message) || e);
  const m = String((e && e.stack) || '').split('\n')[0].match(/:(\d+)$/);
  return m ? msg + ' (baris ' + m[1] + ')' : msg;
}
let cfg = null;
const src = fs.readFileSync(file, 'utf8');
try {
  cfg = load(src);
} catch (e) {
  out.error = describe(e);
  // Kesalahan tulis-tangan paling umum: koma hilang di antara dua objek
  // apps[] ("} {"). Hanya dipakai kalau hasilnya benar-benar valid.
  const fixed = src.replace(/\}(\s*)\{/g, '},$1{');
  if (fixed !== src) {
    try { cfg = load(fixed); out.repaired = true; } catch (e2) { /* tetap error asli */ }
  }
}
if (cfg) {
  out.apps = [].concat((cfg && cfg.apps) || []).filter(function (a) { return a && typeof a === 'object'; });
}
process.stdout.write(JSON.stringify(out));
ECOSYSTEM_READ_JS
}

# True if a process with exactly this name is registered in PM2. `pm2 start
# <name>` on a name PM2 doesn't know treats it as a SCRIPT PATH relative to
# the cwd ("Script not found: /home/nodeapps/<name>"), so start/restart/
# reload refuse instead and the panel redeploys from the ecosystem file.
pm2_has_process() {
    local app="$1"
    as_nodeapps "pm2 jlist 2>/dev/null | node -e 'let s=\`\`; process.stdin.on(\`data\`, d => s += d).on(\`end\`, () => { let l = []; try { const i = s.search(/^\[[{\]]/m); l = JSON.parse(s.slice(i < 0 ? 0 : i)); } catch (e) {} process.exit(l.some(p => p && p.name === process.argv[1]) ? 0 : 1); })' '${app}'"
}

require_pm2_process() {
    pm2_has_process "$1" || fail "PM2_NOT_REGISTERED: proses '$1' belum terdaftar di PM2"
}

op_pm2_start() {
    local app="$1"; require_match "$app" "$RE_APPNAME" "appname"
    require_pm2_process "$app"
    rotate_pm2_log "$app"
    as_nodeapps "pm2 start '${app}'"
    as_nodeapps "pm2 save"
}

op_pm2_stop() {
    local app="$1"; require_match "$app" "$RE_APPNAME" "appname"
    as_nodeapps "pm2 stop '${app}'"
    as_nodeapps "pm2 save"
}

op_pm2_restart() {
    local app="$1"; require_match "$app" "$RE_APPNAME" "appname"
    require_pm2_process "$app"
    rotate_pm2_log "$app"
    as_nodeapps "pm2 restart '${app}'"
}

op_pm2_reload() {
    local app="$1"; require_match "$app" "$RE_APPNAME" "appname"
    require_pm2_process "$app"
    rotate_pm2_log "$app"
    as_nodeapps "pm2 reload '${app}'"
}

op_pm2_delete() {
    local app="$1"; require_match "$app" "$RE_APPNAME" "appname"
    as_nodeapps "pm2 delete '${app}'" || true
    as_nodeapps "pm2 save"
}

op_pm2_jlist() {
    as_nodeapps "pm2 jlist"
}

# Bulk "restart all Node.js apps" for Sistem > Status & Restart Layanan -
# distinct from op_pm2_restart's single-app form (used from each app's own
# page). Rotates every app's live log first, same as the single-app path,
# so a bulk restart doesn't silently mix multiple runs into one log file.
op_pm2_restart_all() {
    local app
    while IFS= read -r app; do
        [[ -n "$app" ]] || continue
        rotate_pm2_log "$app"
    done < <(as_nodeapps "pm2 jlist" | jq -r '.[].name' 2>/dev/null)
    as_nodeapps "pm2 restart all"
}

op_pm2_describe() {
    local app="$1"; require_match "$app" "$RE_APPNAME" "appname"
    as_nodeapps "pm2 describe '${app}'"
}

# Reads the raw live log FILE directly instead of `pm2 logs` (the CLI
# command decorates every line with "<pm_id>|<app-name> |", meant for a
# human watching several apps interleaved in one terminal - there's only
# ever one app on screen here, so that prefix was pure noise the panel
# had no way to strip cleanly).
op_pm2_logs() {
    local app="$1" lines="${2:-100}"
    require_match "$app" "$RE_APPNAME" "appname"
    require_match "$lines" "$RE_LINES" "lines"
    [[ "$lines" -le 1000 ]] || lines=1000
    local live_log="${PM2_LOG_DIR}/${app}.log"
    [[ -f "$live_log" ]] && run_as_user nodeapps tail -n "$lines" -- "$live_log"
    return 0
}

# Current live log file size in bytes - lets the panel start a real-time
# stream exactly where the initial (separately-fetched, N-line) view left
# off, without re-sending or re-requesting any content just to find that
# starting point.
op_pm2_logs_size() {
    local app="$1"
    require_match "$app" "$RE_APPNAME" "appname"
    local live_log="${PM2_LOG_DIR}/${app}.log"
    if [[ -f "$live_log" ]]; then
        run_as_user nodeapps stat -c%s -- "$live_log"
    else
        echo "0"
    fi
}

# Incremental read for the real-time log viewer (nodejs_logs_stream.php) -
# avoids re-sending the whole tail on every poll tick. First line of
# output is always the new byte offset to pass back in next time; every
# byte after that first newline is the raw new content (may be nothing).
op_pm2_logs_tail() {
    local app="$1" offset="${2:-0}"
    require_match "$app" "$RE_APPNAME" "appname"
    require_match "$offset" "$RE_BYTE_OFFSET" "offset"
    local live_log="${PM2_LOG_DIR}/${app}.log"
    if [[ ! -f "$live_log" ]]; then
        echo "0"
        return 0
    fi
    local size
    size=$(run_as_user nodeapps stat -c%s -- "$live_log")
    # File is smaller than the offset we were tracking - it was rotated
    # (a start/restart happened) since the last poll, so that offset no
    # longer means anything against this now-different file. Start over.
    if (( offset > size )); then
        offset=0
    fi
    echo "$size"
    run_as_user nodeapps tail -c "+$((offset + 1))" -- "$live_log"
}

# Archived run files for $app, newest first - filename alone doubles as
# the human-readable "run started at" label since it IS the timestamp.
op_pm2_logs_list() {
    local app="$1"
    require_match "$app" "$RE_APPNAME" "appname"
    [[ -d "$PM2_LOG_DIR" ]] || run_as_user nodeapps mkdir -p "$PM2_LOG_DIR"
    find "$PM2_LOG_DIR" -maxdepth 1 -type f \
        -name "${app}[0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9].log" \
        -printf '%f\n' 2>/dev/null | sort -r
}

op_pm2_logs_read_archive() {
    local app="$1" file="$2" lines="${3:-1000}"
    require_match "$app" "$RE_APPNAME" "appname"
    require_match "$lines" "$RE_LINES" "lines"
    [[ "$lines" -le 1000 ]] || lines=1000
    # Tied to THIS specific app (not just "looks like some archive name")
    # so one app's log history can't be used to read another's.
    require_match "$file" "^${app}[0-9]{17}\.log\$" "log file"
    local path
    path=$(require_path_within "${PM2_LOG_DIR}/${file}" "$PM2_LOG_DIR")
    [[ -f "$path" ]] || fail "File log tidak ditemukan"
    run_as_user nodeapps tail -n "$lines" -- "$path"
}

op_pm2_flush() {
    local app="$1"; require_match "$app" "$RE_APPNAME" "appname"
    as_nodeapps "pm2 flush '${app}'"
}

op_pm2_reset() {
    local app="$1"; require_match "$app" "$RE_APPNAME" "appname"
    as_nodeapps "pm2 reset '${app}'"
}

op_pm2_save() {
    as_nodeapps "pm2 save"
}

# ---------------------------------------------------------------------------
# 9Router (App Installer) - AI gateway berbasis Next.js dari npm ('9router').
# Dipasang sebagai dependency LOKAL di folder app Node.js-nya sendiri
# (${NODEAPPS_BASE}/<app>/node_modules/9router), BUKAN `npm install -g`, dan
# dijalankan PM2 lewat node_modules/9router/app/custom-server.js langsung -
# CLI bawaan paketnya (`9router`) sengaja tidak dipakai sama sekali: CLI itu
# menu TUI interaktif, dan sebelum start ia membunuh (kill -9) SEMUA proses
# di server yang command line-nya mengandung "next-server" - termasuk app
# Next.js milik pelanggan lain yang jalan di bawah user nodeapps yang sama.
#
# mode=fresh  : folder app harus belum ada/kosong (instal baru).
# mode=update : folder app harus sudah berisi node_modules/9router (update
#               versi di tempat - PHP yang men-stop/start PM2 di sekitarnya).
#
# --ignore-scripts disengaja: postinstall paketnya memasang runtime SQLite
# (better-sqlite3) ke $HOME/.9router (bukan DATA_DIR app ini) DAN systray2
# (ikon tray desktop, tidak berguna di server). Runtime SQLite dipasang
# manual di bawah dengan DATA_DIR yang benar; systray2 dilewati. Gagal
# memasang better-sqlite3 tidak fatal - 9Router fallback ke node:sqlite
# (built-in Node 22) lalu sql.js.
# ---------------------------------------------------------------------------
RE_NINEROUTER_VERSION='^(latest|[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4})$'

op_ninerouter_install() {
    local app="$1" node_version="$2" version="$3" mode="${4:-fresh}"
    require_match "$app" "$RE_APPNAME" "appname"
    require_match "$node_version" "$RE_NODE_VERSION" "node_version"
    require_match "$version" "$RE_NINEROUTER_VERSION" "versi 9router"
    require_match "$mode" '^(fresh|update)$' "mode"

    local app_dir
    app_dir=$(require_path_within "${NODEAPPS_BASE}/${app}" "$NODEAPPS_BASE")
    local pkg_dir="${app_dir}/node_modules/9router"
    local data_dir="${app_dir}/data"

    if [[ "$mode" == "fresh" ]]; then
        if [[ -e "$app_dir" && -n "$(ls -A -- "$app_dir" 2>/dev/null)" ]]; then
            fail "Folder ${app_dir} sudah ada dan tidak kosong - pakai nama aplikasi lain"
        fi
        ensure_site_root_dir "$app_dir" nodeapps
        run_as_user nodeapps mkdir -p -- "$data_dir"
        printf '{\n  "name": "yuuka-9router",\n  "private": true\n}\n' | run_fn_as nodeapps u_write_file "${app_dir}/package.json"
    else
        [[ -f "${pkg_dir}/package.json" ]] || fail "Folder ${app_dir} bukan instalasi 9Router"
        run_as_user nodeapps mkdir -p -- "$data_dir"
    fi
    run_as_user nodeapps chmod 750 -- "$app_dir"
    fm_reapply_terminal_acl "$app_dir"

    # `|| exit 97` (bukan `|| true` seperti op_pm2_deploy): 9Router butuh
    # versi Node spesifik ini (better-sqlite3/node:sqlite), diam-diam jatuh
    # ke versi default nvm justru menghasilkan instalasi rusak yang baru
    # ketahuan saat app di-start.
    local nvm_use="nvm use ${node_version} >/dev/null 2>&1 || { echo 'Node.js ${node_version} belum terpasang di nvm user nodeapps' >&2; exit 97; }; "

    # Instal baru yang gagal di tengah jalan menghapus folder yang BARU SAJA
    # dibuatnya sendiri di atas (dijamin kosong sebelumnya oleh cek mode
    # fresh) - supaya percobaan ulang dengan nama yang sama tidak mentok di
    # "folder sudah ada". Mode update tidak pernah menghapus apa pun: folder
    # itu milik app yang sedang berjalan.
    local failed_msg=""
    if ! as_nodeapps "${nvm_use}cd '${app_dir}' && npm install --save-exact --omit=dev --ignore-scripts --no-audit --no-fund --no-progress '9router@${version}'"; then
        failed_msg="npm install 9router@${version} gagal"
    elif [[ ! -f "${pkg_dir}/app/custom-server.js" ]]; then
        failed_msg="Paket 9router terpasang tapi app/custom-server.js tidak ditemukan - struktur paket berubah?"
    fi
    if [[ -n "$failed_msg" ]]; then
        [[ "$mode" == "fresh" ]] && remove_site_root_dir "$app_dir" nodeapps
        fail "$failed_msg"
    fi

    local sqlite_result
    sqlite_result=$(as_nodeapps "${nvm_use}cd '${app_dir}' && DATA_DIR='${data_dir}' node -e 'process.stdout.write(JSON.stringify(require(\"./node_modules/9router/hooks/sqliteRuntime.js\").ensureSqliteRuntime({silent:true})))'" 2>/dev/null) \
        || sqlite_result="gagal (fallback ke node:sqlite/sql.js)"

    # jq is installed by modules/system.sh, but a server provisioned before
    # that (or with it removed) still gets the version via grep - the first
    # "version" key in an npm package.json is always the top-level one,
    # whether the file is pretty-printed or a single line.
    local installed=""
    if command -v jq >/dev/null 2>&1; then
        installed=$(jq -r '.version // empty' "${pkg_dir}/package.json" 2>/dev/null) || installed=""
    fi
    if [[ -z "$installed" ]]; then
        installed=$(grep -o '"version"[[:space:]]*:[[:space:]]*"[^"]*"' "${pkg_dir}/package.json" 2>/dev/null \
            | head -1 | sed 's/.*"\([^"]*\)"$/\1/') || installed=""
    fi
    echo "SQLITE_RUNTIME=${sqlite_result}"
    echo "VERSION=${installed}"
}

# ---------------------------------------------------------------------------
# Hermes Agent (App Installer) - agent AI Nous Research (Python). Dipasang
# lewat installer resminya ke ${NODEAPPS_BASE}/<app>/data (HERMES_HOME per
# app), dijalankan PM2 sebagai app Node.js biasa lewat launcher kecil
# (yuuka-hermes.cjs) yang menjalankan `hermes dashboard --host 127.0.0.1` +
# `hermes gateway run`. Selama instalasi belum selesai, launcher menyajikan
# halaman status generik (tanpa isi log - halaman ini publik sampai Hermes
# sendiri aktif dengan login-nya) dan meneruskan install.log ke log PM2,
# yang terlihat di panel (Node.js Apps > Logs, di balik login panel).
#
#   prepare : buat folder app (harus belum ada/kosong) + tulis launcher
#   start   : mulai instalasi pertama di background
#   update  : jalankan ulang installer resmi (update ke rilis stable
#             terbaru) di background, lalu `pm2 restart` app-nya
#
# Instalasi butuh 3-10 menit (uv, Python terkelola, Node, ripgrep, ffmpeg,
# build UI) - jauh di atas fastcgi_read_timeout panel, jadi dijalankan
# lewat systemd-run (unit terpisah, lolos dari cgroup + mount namespace
# PHP-FPM, sama seperti op_installer_self_update). Nama unit tetap per app
# supaya instalasi ganda untuk app yang sama ditolak.
#
# Batas keamanan: root di sini TIDAK PERNAH menulis ke dalam folder milik
# nodeapps (symlink yang disiapkan nodeapps bisa membelokkan tulisan root
# ke file sistem) - semua file app ditulis lewat `runuser -u nodeapps --
# tee`. Bagian yang berjalan sebagai root di unit hanya string tetap di
# bawah (libatomic1, dibutuhkan toolchain Hermes, best-effort) lalu
# langsung exec runuser ke runner milik nodeapps.
# ---------------------------------------------------------------------------
HERMES_INSTALL_URL="https://hermes-agent.nousresearch.com/install.sh"

hermes_write_as_nodeapps() {
    # hermes_write_as_nodeapps <path> <mode>  (konten dari stdin)
    # chmod too - as root it would follow a symlink planted at $1.
    runuser -u nodeapps -- tee "$1" >/dev/null || fail "Gagal menulis $1"
    runuser -u nodeapps -- chmod "$2" "$1" || fail "Gagal mengatur izin $1"
}

op_hermes_install() {
    local app="$1" mode="${2:-}"
    require_match "$app" "$RE_APPNAME" "appname"
    require_match "$mode" '^(prepare|start|update)$' "mode"
    local app_dir
    app_dir=$(require_path_within "${NODEAPPS_BASE}/${app}" "$NODEAPPS_BASE")
    local launcher="${app_dir}/yuuka-hermes.cjs"
    local runner="${app_dir}/.yuuka-hermes-runner.sh"

    if [[ "$mode" == "prepare" ]]; then
        if [[ -e "$app_dir" && -n "$(ls -A -- "$app_dir" 2>/dev/null)" ]]; then
            fail "Folder ${app_dir} sudah ada dan tidak kosong - pakai nama aplikasi lain"
        fi
        ensure_site_root_dir "$app_dir" nodeapps
        run_as_user nodeapps mkdir -p -- "${app_dir}/data"
        run_as_user nodeapps chmod 750 -- "$app_dir"
        fm_reapply_terminal_acl "$app_dir"
    else
        [[ -f "$launcher" ]] || fail "Folder ${app_dir} bukan instalasi Hermes dari panel"
        if [[ "$mode" == "update" && ! -d "${app_dir}/data/hermes-agent" ]]; then
            fail "Hermes di ${app_dir} belum pernah selesai terpasang - tunggu instalasi pertama atau hapus & instal ulang"
        fi
    fi

    # Launcher ditulis ulang di setiap mode supaya perbaikan launcher ikut
    # terbawa saat Update.
    hermes_write_as_nodeapps "$launcher" 640 <<'LAUNCHER_EOF'
// yuuka-hermes.cjs - dibuat panel-exec.sh (hermes-install), ditulis ulang
// setiap install/update - jangan diedit manual.
'use strict';
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');

const DIR = __dirname;
const HOME = process.env.HERMES_HOME || path.join(DIR, 'data');
const PORT = Number(process.env.PORT || 0);
const OK = path.join(DIR, '.install-ok');
const FAILED = path.join(DIR, '.install-failed');
const LOG = path.join(DIR, 'install.log');

function hermesBin() {
  const home = process.env.HOME || '/home/nodeapps';
  return [process.env.HERMES_BIN,
    path.join(HOME, 'hermes-agent', '.venv', 'bin', 'hermes'),
    path.join(HOME, 'hermes-agent', 'venv', 'bin', 'hermes'),
    path.join(home, '.local', 'bin', 'hermes')].find((c) => c && fs.existsSync(c)) || null;
}

// Copies whatever the background installer appended to install.log since
// the last call into this process's stdout - i.e. into the PM2 log the
// panel shows (behind the panel login) - instead of exposing it on the
// public progress page.
let logOffset = 0;
function mirrorInstallLog() {
  try {
    const fd = fs.openSync(LOG, 'r');
    const size = fs.fstatSync(fd).size;
    if (size < logOffset) logOffset = 0;
    if (size > logOffset) {
      const buf = Buffer.alloc(size - logOffset);
      fs.readSync(fd, buf, 0, buf.length, logOffset);
      logOffset = size;
      // Drop the chunk's own trailing newline before prefixing - otherwise
      // /^/gm also prefixes the empty "line" after it, leaving a dangling
      // "[install] " that the next console.log line gets glued onto.
      process.stdout.write(buf.toString('utf8').replace(/\n$/, '').replace(/^/gm, '[install] ') + '\n');
    }
    fs.closeSync(fd);
  } catch { /* log not created yet */ }
}

// Status page while the background installer runs. Public until Hermes
// itself (with its login) takes over the port, so it shows no details.
function placeholder() {
  const srv = http.createServer((req, res) => {
    const failed = fs.existsSync(FAILED);
    const title = failed ? 'Instalasi Hermes gagal' : 'Hermes sedang diinstal...';
    const hint = failed
      ? 'Detail error ada di panel: Node.js Apps &gt; Logs. Setelah penyebabnya diperbaiki, jalankan App Installer &gt; Update.'
      : 'Biasanya 3-10 menit. Halaman ini memuat ulang sendiri setiap 10 detik; progres detail ada di panel (Node.js Apps &gt; Logs).';
    res.writeHead(failed ? 500 : 503, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store', 'Retry-After': '10' });
    res.end(`<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${failed ? '' : '<meta http-equiv="refresh" content="10">'}<title>${title}</title></head>`
      + `<body style="font-family:system-ui,sans-serif;max-width:720px;margin:3rem auto;padding:0 1rem"><h2>${title}</h2><p>${hint}</p></body></html>`);
  });
  srv.listen(PORT, '127.0.0.1', () => console.log(`[yuuka] menunggu instalasi Hermes selesai - halaman progres di 127.0.0.1:${PORT}`));
  const timer = setInterval(() => {
    if (fs.existsSync(OK) && hermesBin()) {
      clearInterval(timer);
      srv.close(() => start());
      if (srv.closeAllConnections) srv.closeAllConnections();
    }
  }, 5000);
}

const children = new Set();
let stopping = false;

function run(name, args, onExit) {
  const child = spawn(hermesBin(), args, {
    cwd: HOME,
    env: { ...process.env, HERMES_HOME: HOME, PYTHONUNBUFFERED: '1', NO_COLOR: '1' },
    stdio: ['ignore', 'inherit', 'inherit'],
  });
  children.add(child);
  child.on('error', (e) => console.error(`[yuuka] gagal menjalankan ${name}: ${e.message}`));
  child.on('exit', (code, sig) => {
    children.delete(child);
    if (!stopping) onExit(code, sig);
  });
}

let gatewayDelay = 5000;
function startGateway() {
  const startedAt = Date.now();
  run('gateway', ['gateway', 'run'], (code, sig) => {
    // A gateway that ran a while before dying gets a fresh short delay;
    // one that keeps dying right away (typically: no model provider
    // configured yet) backs off up to 5 minutes instead of spamming logs.
    gatewayDelay = Date.now() - startedAt > 120000 ? 5000 : Math.min(gatewayDelay * 2, 300000);
    console.error(`[yuuka] gateway berhenti (code=${code}, signal=${sig}) - dicoba lagi dalam ${gatewayDelay / 1000} detik. Biasanya karena provider model belum diatur di dashboard.`);
    setTimeout(() => { if (!stopping) startGateway(); }, gatewayDelay);
  });
}

function start() {
  if (!hermesBin()) {
    console.error('[yuuka] binary hermes tidak ditemukan setelah instalasi - lihat install.log');
    process.exit(1);
  }
  console.log(`[yuuka] menjalankan Hermes dashboard (127.0.0.1:${PORT}) + gateway, HERMES_HOME=${HOME}`);
  // The dashboard IS this app from PM2's/Nginx's point of view - if it
  // dies, exit so PM2 restarts the whole thing.
  run('dashboard', ['dashboard', '--host', '127.0.0.1', '--port', String(PORT), '--no-open'], (code, sig) => {
    console.error(`[yuuka] dashboard berhenti (code=${code}, signal=${sig}) - keluar supaya PM2 menjalankan ulang`);
    shutdown(1);
  });
  startGateway();
}

function shutdown(code) {
  stopping = true;
  for (const c of children) {
    try { c.kill('SIGTERM'); } catch { /* already gone */ }
  }
  setTimeout(() => process.exit(code), 3000);
}
process.on('SIGTERM', () => shutdown(0));
process.on('SIGINT', () => shutdown(0));

if (!PORT) {
  console.error('[yuuka] env PORT tidak diset');
  process.exit(1);
}
// install.log keeps being mirrored in both modes, so an Update's progress
// (which runs while Hermes itself is up) shows in the panel too. Starting
// straight into Hermes mode (PM2 restart) skips what's already there
// instead of re-dumping the whole history into the PM2 log each time.
if (fs.existsSync(OK) && hermesBin()) {
  try { logOffset = fs.statSync(LOG).size; } catch { /* no log */ }
  start();
} else {
  placeholder();
}
setInterval(mirrorInstallLog, 5000);
LAUNCHER_EOF

    [[ "$mode" == "prepare" ]] && { echo "OK: ${app_dir} disiapkan"; return 0; }

    hermes_write_as_nodeapps "$runner" 750 <<RUNNER_EOF
#!/usr/bin/env bash
# Dibuat panel-exec.sh (hermes-install), dijalankan sebagai nodeapps di unit
# systemd yuuka-hermes-${app}. Ditulis ulang setiap install/update.
set -uo pipefail
export HOME='${NODEAPPS_HOME}' NO_COLOR=1
DIR='${app_dir}'
exec >>"\$DIR/install.log" 2>&1
echo "[yuuka] \$(date -Iseconds) mulai: ${mode}"
rm -f "\$DIR/.install-failed"
if curl -fsSL '${HERMES_INSTALL_URL}' -o "\$DIR/install-hermes.sh" \\
    && bash "\$DIR/install-hermes.sh" --non-interactive --hermes-home "\$DIR/data" \\
        --skip-browser --skip-computer-use --channel stable; then
    touch "\$DIR/.install-ok"
    echo "[yuuka] \$(date -Iseconds) instalasi selesai"
    if [ '${mode}' = update ]; then
        export NVM_DIR='${NODEAPPS_HOME}/.nvm'
        set +u  # nvm.sh is not nounset-safe
        . "\$NVM_DIR/nvm.sh"
        pm2 restart '${app}' && echo "[yuuka] proses Hermes dijalankan ulang dengan versi baru"
    fi
else
    touch "\$DIR/.install-failed"
    echo "[yuuka] \$(date -Iseconds) instalasi GAGAL - lihat pesan di atas"
fi
RUNNER_EOF

    systemd-run --unit="yuuka-hermes-${app}" --collect \
        --description="Yuuka Panel - instalasi Hermes (${app})" \
        -- /bin/bash -c 'ldconfig -p 2>/dev/null | grep -q "libatomic\.so\.1" || DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends libatomic1 || true; exec runuser -u nodeapps -- /bin/bash "$1"' \
        yuuka-hermes "$runner" \
        < /dev/null \
        || fail "Instalasi Hermes untuk ${app} masih berjalan (unit yuuka-hermes-${app}) atau gagal dijadwalkan"
    echo "OK: instalasi Hermes (${mode}) berjalan di background, log: ${app_dir}/install.log"
}

# ---------------------------------------------------------------------------
# hermes-config <app> custom <base_url> <model> <key_env|->
#
# Mengarahkan model utama Hermes ke endpoint OpenAI-compatible yang berjalan
# di server ini (App Installer > Hubungkan 9Router). Ditulis lewat CLI resmi
# `hermes config set/unset` yang dijalankan sebagai nodeapps: root tidak
# menyentuh config.yaml milik nodeapps, dan format serta validasi YAML tetap
# urusan Hermes sendiri. API key TIDAK lewat sini - key_env hanya NAMA env
# var; nilainya disimpan terenkripsi di panel dan disuntikkan PM2 ke proses
# Hermes, sehingga key tidak pernah muncul di argv maupun di disk.
#
# Urutan penting: mengganti model.provider membuang base_url/api_mode/
# key_env milik provider lama, jadi provider di-set paling awal. Sisa route
# lama (api_key inline mengalahkan key_env; api_mode/transport lama bisa
# salah untuk endpoint chat completions) dihapus - "Config key not set"
# untuk kunci yang memang belum ada itu wajar dan diabaikan.
# ---------------------------------------------------------------------------
RE_HERMES_LOCAL_BASE_URL='^http://127\.0\.0\.1:[0-9]{1,5}/v1$'
RE_HERMES_MODEL='^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,199}$'
RE_HERMES_KEY_ENV='^(-|[A-Z_][A-Z0-9_]{0,63})$'

hermes_cli_as_nodeapps() {
    # hermes_cli_as_nodeapps <bin> <hermes_home> <args...> - selalu sebagai
    # nodeapps, tidak pernah root (bin & config ada di folder milik nodeapps).
    local bin="$1" home="$2"
    shift 2
    runuser -u nodeapps -- env -C "$home" HOME="$NODEAPPS_HOME" HERMES_HOME="$home" NO_COLOR=1 \
        "$bin" "$@" < /dev/null 2>&1
}

op_hermes_config() {
    local app="$1" mode="${2:-}" base_url="${3:-}" model="${4:-}" key_env="${5:-}"
    require_match "$app" "$RE_APPNAME" "appname"
    require_match "$mode" '^custom$' "mode"
    require_match "$base_url" "$RE_HERMES_LOCAL_BASE_URL" "base_url"
    require_match "$model" "$RE_HERMES_MODEL" "model"
    require_match "$key_env" "$RE_HERMES_KEY_ENV" "key_env"
    local app_dir
    app_dir=$(require_path_within "${NODEAPPS_BASE}/${app}" "$NODEAPPS_BASE")
    [[ -f "${app_dir}/yuuka-hermes.cjs" ]] || fail "Folder ${app_dir} bukan instalasi Hermes dari panel"
    [[ -f "${app_dir}/.install-ok" ]] || fail "Hermes ${app} belum selesai terpasang - tunggu instalasinya selesai (Node.js Apps > Logs)"

    # Same candidates, same order as the launcher's hermesBin().
    local bin="" candidate
    for candidate in "${app_dir}/data/hermes-agent/.venv/bin/hermes" \
                     "${app_dir}/data/hermes-agent/venv/bin/hermes" \
                     "${NODEAPPS_HOME}/.local/bin/hermes"; do
        if [[ -x "$candidate" ]]; then
            bin="$candidate"
            break
        fi
    done
    [[ -n "$bin" ]] || fail "Binary hermes untuk ${app} tidak ditemukan - jalankan App Installer > Update"

    local home="${app_dir}/data" out pair key value
    for pair in "model.provider=custom" "model.base_url=${base_url}" "model.default=${model}"; do
        key="${pair%%=*}"
        value="${pair#*=}"
        out=$(hermes_cli_as_nodeapps "$bin" "$home" config set "$key" "$value") \
            || fail "hermes config set ${key} gagal: $(tail -n 5 <<<"$out")"
    done
    for key in model.api_key model.api model.api_mode model.transport; do
        hermes_cli_as_nodeapps "$bin" "$home" config unset "$key" >/dev/null || true
    done
    if [[ "$key_env" == "-" ]]; then
        hermes_cli_as_nodeapps "$bin" "$home" config unset model.key_env >/dev/null || true
    else
        out=$(hermes_cli_as_nodeapps "$bin" "$home" config set model.key_env "$key_env") \
            || fail "hermes config set model.key_env gagal: $(tail -n 5 <<<"$out")"
    fi
    echo "OK: Hermes ${app} memakai model ${model} lewat ${base_url}"
}

# ---------------------------------------------------------------------------
# Certbot / SSL
# ---------------------------------------------------------------------------
op_certbot_issue() {
    local domain="$1" email="$2" key_type="${3:-rsa}"
    require_match "$domain" "$RE_DOMAIN" "domain"
    require_match "$email" "$RE_EMAIL" "email"
    require_match "$key_type" '^(rsa|ecdsa)$' "key_type"
    # RSA is the default (not ECDSA) - some CDN/proxy trust stores lag
    # behind Let's Encrypt's newer ECDSA intermediate chain, causing the
    # origin's TLS handshake to fail from the proxy's side specifically
    # even though the cert is perfectly valid to any client with an
    # up-to-date trust store. RSA's intermediate chain is far more widely
    # trusted, at the cost of a slightly larger handshake - the safer
    # default for a domain that's typically going through a
    # third-party proxy (see Settings > Domain > SSL for the ECDSA option
    # once compatibility is confirmed).
    certbot certonly --webroot -w "$ACME_WEBROOT" -d "$domain" \
        --non-interactive --agree-tos -m "$email" --no-eff-email \
        --key-type "$key_type"
}

op_certbot_remove() {
    local domain="$1"
    require_match "$domain" "$RE_DOMAIN" "domain"
    if certbot delete --cert-name "$domain" --non-interactive 2>/dev/null; then
        echo "OK: sertifikat ${domain} dihapus"
        return 0
    fi
    # certbot has no record of this domain - it's not a certbot-tracked
    # cert to begin with (a manually uploaded one via op_ssl_manual_upload
    # below never goes through `certbot certonly`, so it has no entry in
    # /etc/letsencrypt/renewal/). Fall back to removing the cert files
    # directly so "Remove SSL" still works regardless of how the cert got
    # there - SSLService::removeCertificate has already reverted Nginx to
    # plain HTTP by the time this runs, so these files are unused either way.
    local live_dir
    live_dir=$(require_path_within "/etc/letsencrypt/live/${domain}" "/etc/letsencrypt/live")
    if [[ -d "$live_dir" ]]; then
        rm -rf -- "$live_dir"
        echo "OK: berkas sertifikat manual untuk ${domain} dihapus"
        return 0
    fi
    fail "Tidak ada sertifikat ditemukan untuk ${domain}"
}

# Manual SSL cert/key upload (Domain Management > Upload SSL Manual) - an
# alternative to Let's Encrypt for domains that already have a
# commercially-issued cert, or that certbot's HTTP-01 challenge can't
# reach (e.g. traffic only ever arrives through Cloudflare with no direct
# port 80 access). Content arrives as one JSON object over stdin
# ({"cert":"...","key":"..."}) rather than two separate Executor calls, so
# the cert/key pairing can be validated as a unit before anything touches
# disk. Written to the EXACT SAME path convention certbot itself uses
# (/etc/letsencrypt/live/<domain>/{fullchain,privkey}.pem) so
# nginx_ssl_cert_directives() (nginx.php) needs no notion of "cert
# source" at all - Nginx always reads from one place regardless of how
# the cert got there.
op_ssl_manual_upload() {
    local domain="$1"
    require_match "$domain" "$RE_DOMAIN" "domain"
    command -v jq >/dev/null 2>&1 || fail "jq tidak ditemukan di server"

    local tmp
    tmp=$(mktemp)
    cat > "$tmp"
    [[ -s "$tmp" ]] || { rm -f "$tmp"; fail "Konten kosong"; }

    local cert_content key_content
    cert_content=$(jq -r '.cert // empty' "$tmp")
    key_content=$(jq -r '.key // empty' "$tmp")
    rm -f "$tmp"

    [[ -n "$cert_content" ]] || fail "Konten sertifikat kosong"
    [[ -n "$key_content" ]] || fail "Konten private key kosong"

    # Defense in depth - SSLService already validated cert/key match,
    # expiry, and domain coverage with PHP's openssl_* functions before
    # this was ever called, but the ONLY thing this script trusts as a
    # privilege boundary is its own input, never the caller's say-so.
    printf '%s\n' "$cert_content" | openssl x509 -noout -in /dev/stdin >/dev/null 2>&1 \
        || fail "Sertifikat tidak valid (openssl x509 gagal membaca)"
    printf '%s\n' "$key_content" | openssl pkey -noout -in /dev/stdin >/dev/null 2>&1 \
        || fail "Private key tidak valid (openssl pkey gagal membaca)"

    local cert_modulus key_modulus
    cert_modulus=$(printf '%s\n' "$cert_content" | openssl x509 -noout -modulus -in /dev/stdin 2>/dev/null)
    key_modulus=$(printf '%s\n' "$key_content" | openssl pkey -noout -modulus -in /dev/stdin 2>/dev/null)
    [[ -n "$cert_modulus" && "$cert_modulus" == "$key_modulus" ]] \
        || fail "Private key tidak cocok dengan sertifikat (modulus berbeda)"

    local live_dir
    live_dir=$(require_path_within "/etc/letsencrypt/live/${domain}" "/etc/letsencrypt/live")
    mkdir -p "$live_dir"

    local tmp_cert tmp_key
    tmp_cert=$(mktemp)
    tmp_key=$(mktemp)
    printf '%s\n' "$cert_content" > "$tmp_cert"
    printf '%s\n' "$key_content" > "$tmp_key"
    mv "$tmp_cert" "${live_dir}/fullchain.pem"
    mv "$tmp_key" "${live_dir}/privkey.pem"
    chown root:root "${live_dir}/fullchain.pem" "${live_dir}/privkey.pem"
    chmod 644 "${live_dir}/fullchain.pem"
    chmod 600 "${live_dir}/privkey.pem"

    echo "OK: sertifikat manual untuk ${domain} disimpan"
}

# Issues SSL specifically for the PANEL'S OWN domain (Settings > SSL
# Panel), not a generic website domain - see SSLService::issueForPanelDomain().
# Deliberately takes no domain argument from the caller: derives it from
# the already-live panel vhost on disk, so this can never be pointed at an
# arbitrary domain by a buggy/compromised PHP layer.
#
# certbot itself runs synchronously (fast, no service restart involved -
# safe to wait for and report errors from). Applying it, though
# ('yp repair panel' - regenerates the vhost's 443 block and syncs .env's
# SESSION_SECURE_COOKIE/APP_URL), restarts the panel's OWN PHP-FPM pool.
# Running that synchronously here would kill the very worker process
# handling THIS request before it can ever send a response - confirmed
# live as a 502 Bad Gateway on the settings.php POST that triggered this.
# Same escape hatch op_installer_self_update() already uses for the exact
# same class of problem: schedule it as an independent transient unit and
# return immediately - the cert is already safely on disk by that point,
# only the vhost/.env sync is deferred by a few seconds.
op_panel_ssl_issue() {
    local email="$1"
    require_match "$email" "$RE_EMAIL" "email"

    local vhost domain
    vhost=$(find /etc/nginx/sites-available -maxdepth 1 -name 'panel-*.conf' 2>/dev/null | head -1)
    [[ -n "$vhost" ]] || fail "Vhost panel tidak ditemukan"
    domain=$(grep -h 'server_name' "$vhost" | head -1 | awk '{print $2}' | tr -d ';')
    require_match "$domain" "$RE_DOMAIN" "domain (dari vhost panel)"

    certbot certonly --webroot -w "$ACME_WEBROOT" -d "$domain" \
        --non-interactive --agree-tos -m "$email" --no-eff-email \
        || fail "Penerbitan sertifikat gagal (pastikan DNS ${domain} sudah mengarah ke server ini)"

    command -v yp >/dev/null 2>&1 || fail "Sertifikat terbit untuk ${domain} tapi 'yp' tidak ditemukan di PATH - jalankan manual: sudo yp repair panel"

    mkdir -p "$(dirname "$PANEL_SSL_APPLY_LOG")"
    systemd-run --unit=yuuka-panel-ssl-apply --collect \
        --description="Yuuka Panel: terapkan SSL domain panel" \
        -- /bin/bash -c "{ echo \"=== \$(date -Iseconds) mulai ===\"; yp repair panel; echo \"=== \$(date -Iseconds) selesai (exit=\$?) ===\"; } >>'${PANEL_SSL_APPLY_LOG}' 2>&1" \
        < /dev/null \
        || fail "Sertifikat terbit untuk ${domain} tapi gagal menjadwalkan penerapannya - jalankan manual: sudo yp repair panel"

    echo "OK: sertifikat terbit untuk ${domain}, menerapkan konfigurasi di background (PHP-FPM panel akan restart sebentar - refresh halaman dalam beberapa detik)"
}

# ---------------------------------------------------------------------------
# Service status (whitelist only - never arbitrary systemctl targets)
# ---------------------------------------------------------------------------
op_service_status() {
    local svc="$1"
    case "$svc" in
        nginx|mariadb|cloudflared) ;;
        php7.4-fpm|php8.0-fpm|php8.1-fpm|php8.2-fpm|php8.3-fpm|php8.4-fpm) ;;
        *) fail "Service tidak diizinkan: $svc" ;;
    esac
    systemctl is-active "$svc" 2>/dev/null || true
}

# Deferred via systemd-run (NOT `& disown`) - a plain backgrounded job stays
# in the calling PHP-FPM pool's cgroup, and that pool's unit uses systemd's
# default KillMode=control-group, which kills every process still in that
# cgroup (reparenting to PID 1 does NOT change cgroup membership) the
# moment the pool itself is restarted. Since restarting THIS pool is
# exactly what this operation can trigger (transitively, via
# service-restart on the panel's own php-fpm, or via installer-self-update
# -> update.sh -> yp repair panel), a plain `&` job would be killed
# mid-restart. `systemd-run` places the job in its own transient unit under
# system.slice, fully decoupled from the caller's cgroup - the only
# primitive here that is actually immune to that kill.
op_service_restart() {
    local svc="$1"
    require_match "$svc" "$RE_RESTARTABLE_SERVICE" "service"
    local unit
    unit="yuuka-panel-restart-$(echo "$svc" | tr -c 'a-zA-Z0-9' '-')"
    systemd-run --unit="$unit" --collect \
        --description="Yuuka Panel: restart ${svc}" \
        -- /bin/bash -c "sleep 1; systemctl restart '${svc}'" \
        || fail "Gagal menjadwalkan restart ${svc}"
    echo "OK: restart ${svc} dijadwalkan"
}

# ---------------------------------------------------------------------------
# Installer self-update - version info / update-check are read-only;
# self-update actually runs update.sh (the same script an operator already
# runs manually over SSH) rather than reimplementing its steps here, so a
# fix shipped in update.sh/modules/*.sh/yp itself is never silently skipped
# by a UI-triggered update (see plan notes: `yp update` alone never
# reinstalls /usr/local/bin/yp, only update.sh's
# module_panel_setup_installer_copy does).
# ---------------------------------------------------------------------------
op_installer_version_info() {
    local commit="" commit_date=""
    if [[ -d "${INSTALLER_DIR}/.git" ]]; then
        commit=$(git -C "$INSTALLER_DIR" rev-parse --short HEAD 2>/dev/null)
        commit_date=$(git -C "$INSTALLER_DIR" log -1 --format=%cd --date=short 2>/dev/null)
    fi
    echo "commit:${commit}"
    echo "commit_date:${commit_date}"
    echo "nginx:$(nginx -v 2>&1 | sed 's/nginx version: //')"
    echo "mariadb:$(mariadb --version 2>/dev/null)"
    echo "cloudflared:$(cloudflared --version 2>/dev/null | head -1)"
}

op_installer_check_update() {
    [[ -d "${INSTALLER_DIR}/.git" ]] || fail "Installer bukan git clone"
    GIT_TERMINAL_PROMPT=0 git -C "$INSTALLER_DIR" fetch --quiet origin \
        || fail "git fetch gagal (cek koneksi/kredensial di server)"
    local behind
    behind=$(git -C "$INSTALLER_DIR" rev-list HEAD..origin/master --count 2>/dev/null) || behind="0"
    echo "behind:${behind}"
}

op_installer_self_update_status() {
    systemctl is-active yuuka-panel-self-update.service 2>/dev/null || true
}

op_installer_self_update() {
    [[ -d "${INSTALLER_DIR}/.git" ]] || fail "Installer bukan git clone"

    # Fast-forward only, checked BEFORE update.sh is ever invoked - a
    # non-linear history (needs a real merge) or a stuck credential prompt
    # must fail clean here, not partway through update.sh with the panel
    # pool possibly already mid-restart.
    GIT_TERMINAL_PROMPT=0 git -C "$INSTALLER_DIR" fetch --quiet origin \
        || fail "git fetch gagal (cek koneksi/kredensial di server)"
    git -C "$INSTALLER_DIR" merge --ff-only --quiet \
        || fail "git merge --ff-only gagal - riwayat tidak linear, perlu penanganan manual lewat SSH"

    mkdir -p "$(dirname "$SELF_UPDATE_LOG")"

    # --collect (CollectMode=inactive-or-failed) auto-removes the unit once
    # it finishes - and a fixed --unit name IS the lock: systemd-run refuses
    # to start a second unit with the same name while one is still active,
    # so there is no separate lock file to go stale.
    # NOTE: \$(date ...) and \$? below are escaped so they're evaluated
    # INSIDE the scheduled bash -c at its own run time - if left
    # unescaped, panel-exec.sh's own shell would substitute them
    # immediately while building this string, making both timestamps (and
    # the "exit=" code) reflect the moment the update was SCHEDULED, not
    # when it actually started/finished.
    systemd-run --unit=yuuka-panel-self-update --collect \
        --description="Yuuka Panel self-update" \
        -- /bin/bash -c "export NONINTERACTIVE=1; { echo \"=== \$(date -Iseconds) update dimulai ===\"; timeout 900 bash '${INSTALLER_DIR}/update.sh'; echo \"=== \$(date -Iseconds) update selesai (exit=\$?) ===\"; } >>'${SELF_UPDATE_LOG}' 2>&1" \
        < /dev/null \
        || fail "Update sudah berjalan (unit yuuka-panel-self-update masih aktif) atau gagal dijadwalkan"
    echo "OK: update dimulai di background, log: ${SELF_UPDATE_LOG}"
}

# ---------------------------------------------------------------------------
# Runtime (PHP / Node.js / tool CLI) - lihat Sistem > PHP, Node.js, Tools.
# 'runtime-status' hanya membaca (cepat, tanpa apt/nvm). 'runtime-task' menjalankan
# 'yp php|node|tool ...' di background lewat unit systemd (apt/nvm bisa lama dan
# pool PHP-FPM panel ikut ter-restart oleh paket PHP), nama unit tetap = lock.
# ---------------------------------------------------------------------------
op_runtime_status() {
    local v list="" pkgver
    for v in 7.4 8.0 8.1 8.2 8.3 8.4; do
        if dpkg-query -W -f='${db:Status-Abbrev}' "php${v}-fpm" 2>/dev/null | grep -q '^ii'; then
            list+="${list:+,}${v}"
            pkgver=$(dpkg-query -W -f='${Version}' "php${v}-fpm" 2>/dev/null)
            pkgver="${pkgver#*:}"
            echo "php_v:${v}:${pkgver%%[-+~]*}"
        fi
    done
    echo "php_installed:${list}"
    local cur
    cur=$(basename "$(readlink -f /etc/alternatives/php 2>/dev/null)" 2>/dev/null)
    [[ "$cur" =~ ^php([0-9]+\.[0-9]+)$ ]] && echo "php_default:${BASH_REMATCH[1]}" || echo "php_default:"

    local nvm_versions="${NODEAPPS_HOME}/.nvm/versions/node" d full major nlist=""
    declare -A best_full=()
    if [[ -d "$nvm_versions" ]]; then
        for d in "$nvm_versions"/v*; do
            [[ -d "$d" ]] || continue
            full=$(basename "$d"); full="${full#v}"
            major="${full%%.*}"
            if [[ -z "${best_full[$major]:-}" ]] || [[ "$(printf '%s\n%s\n' "${best_full[$major]}" "$full" | sort -V | tail -1)" == "$full" ]]; then
                best_full[$major]="$full"
            fi
        done
        for major in $(printf '%s\n' "${!best_full[@]}" | sort -n); do
            nlist+="${nlist:+,}${major}"
            echo "node_v:${major}:${best_full[$major]}"
        done
    fi
    echo "node_installed:${nlist}"
    local nd=""
    [[ -f "${NODEAPPS_HOME}/.nvm/alias/default" ]] && nd=$(tr -d 'v \n' < "${NODEAPPS_HOME}/.nvm/alias/default")
    echo "node_default:${nd%%.*}"

    local cv="" wv=""
    [[ -x /usr/local/bin/composer ]] && cv=$(env -C / COMPOSER_ALLOW_SUPERUSER=1 /usr/local/bin/composer --version --no-ansi --no-plugins --no-scripts < /dev/null 2>/dev/null | sed -nE 's/^Composer (version )?([0-9][^ ]*).*/\2/p' | head -1)
    [[ -x /usr/local/bin/wp ]] && wv=$(env -C / /usr/local/bin/wp --version --allow-root --skip-packages < /dev/null 2>/dev/null | sed -nE 's/^WP-CLI ([0-9][^ ]*).*/\1/p' | head -1)
    echo "tool:composer:${cv}"
    echo "tool:wp-cli:${wv}"
    local gv="" bv=""
    [[ -x "$GO_BIN" ]] && gv=$(env -C / GOTOOLCHAIN=local GOENV=off "$GO_BIN" env GOVERSION < /dev/null 2>/dev/null | sed -nE 's/^go([0-9][^ ]*).*/\1/p' | head -1)
    [[ -x "$BUN_BIN" ]] && bv=$(env -C / "$BUN_BIN" --version < /dev/null 2>/dev/null | head -1)
    echo "tool:go:${gv}"
    echo "tool:bun:${bv}"

    # Python (uv-managed, per nodeapps): cpython-3.12.16-linux-x86_64-gnu.
    local pdir n pminor pfull plist=""
    declare -A best_py=()
    for pdir in "${PY_INSTALL_DIR}"/cpython-3.*-linux-*; do
        [[ -d "$pdir" && ! -L "$pdir" ]] || continue
        n=$(basename "$pdir")
        [[ "$n" == *freethreaded* ]] && continue
        [[ "$n" =~ ^cpython-((3\.[0-9]+)\.[0-9]+) ]] || continue
        pfull="${BASH_REMATCH[1]}"; pminor="${BASH_REMATCH[2]}"
        if [[ -z "${best_py[$pminor]:-}" ]] || [[ "$(printf '%s\n%s\n' "${best_py[$pminor]}" "$pfull" | sort -V | tail -1)" == "$pfull" ]]; then
            best_py[$pminor]="$pfull"
        fi
    done
    for pminor in $(printf '%s\n' "${!best_py[@]}" | sort -V); do
        plist+="${plist:+,}${pminor}"
        echo "python_v:${pminor}:${best_py[$pminor]}"
    done
    echo "python_installed:${plist}"
    local uvv=""
    [[ -x "$UV_BIN" ]] && uvv=$(env -C / "$UV_BIN" --version < /dev/null 2>/dev/null | awk '{print $2}')
    echo "uv:${uvv}"
    return 0
}

PHP_EXT_BASE=(bcmath curl gd intl mbstring mysql opcache readline soap sqlite3 xml zip)
PHP_EXT_EXTRA=(apcu bz2 gmp imagick imap ldap memcached mongodb pgsql redis snmp ssh2 tidy xdebug yaml)
RE_PHP_VER='^(7\.4|8\.0|8\.1|8\.2|8\.3|8\.4)$'
PHP_INI_DROPIN_NAME="99-yuuka-panel.ini"

# 'ext:<nama>:<terpasang|tersedia|tidak-tersedia>:<inti|tambahan>' per ekstensi.
op_php_ext_status() {
    local v="${1:-}" e state kind
    require_match "$v" "$RE_PHP_VER" "versi PHP"
    dpkg-query -W -f='${db:Status-Abbrev}' "php${v}-fpm" 2>/dev/null | grep -q '^ii' || fail "PHP ${v} belum terpasang"
    for e in "${PHP_EXT_BASE[@]}" "${PHP_EXT_EXTRA[@]}"; do
        kind="tambahan"; [[ " ${PHP_EXT_BASE[*]} " == *" ${e} "* ]] && kind="inti"
        if dpkg-query -W -f='${db:Status-Abbrev}' "php${v}-${e}" 2>/dev/null | grep -q '^ii'; then
            state="terpasang"
        elif apt-cache show "php${v}-${e}" >/dev/null 2>&1; then
            state="tersedia"
        else
            state="tidak-tersedia"
        fi
        echo "ext:${e}:${state}:${kind}"
    done
    return 0
}

# Nilai php.ini efektif (drop-in panel menimpa php.ini bawaan).
PHP_INI_KEYS=(memory_limit upload_max_filesize post_max_size max_execution_time max_input_vars max_input_time)
op_php_ini_get() {
    local v="${1:-}" k val dropin
    require_match "$v" "$RE_PHP_VER" "versi PHP"
    [[ -f "/etc/php/${v}/fpm/php.ini" ]] || fail "PHP ${v} belum terpasang"
    dropin="/etc/php/${v}/fpm/conf.d/${PHP_INI_DROPIN_NAME}"
    for k in "${PHP_INI_KEYS[@]}"; do
        val=""
        [[ -f "$dropin" ]] && val=$(sed -nE "s/^[[:space:]]*${k}[[:space:]]*=[[:space:]]*([^;[:space:]]+).*/\1/p" "$dropin" | tail -1)
        [[ -n "$val" ]] || val=$(sed -nE "s/^[[:space:]]*${k}[[:space:]]*=[[:space:]]*([^;[:space:]]+).*/\1/p" "/etc/php/${v}/fpm/php.ini" | tail -1)
        echo "ini:${k}:${val}"
    done
    return 0
}

op_php_ini_set() {
    local v="${1:-}" k="${2:-}" val="${3:-}" dropin tmp
    require_match "$v" "$RE_PHP_VER" "versi PHP"
    [[ " ${PHP_INI_KEYS[*]} " == *" ${k} "* ]] || fail "Pengaturan php.ini tidak diizinkan: ${k}"
    case "$k" in
        memory_limit) require_match "$val" '^(-1|[0-9]{1,6}[KMG]?)$' "nilai ${k}" ;;
        upload_max_filesize|post_max_size) require_match "$val" '^[0-9]{1,5}[KMG]?$' "nilai ${k}" ;;
        *) require_match "$val" '^[0-9]{1,7}$' "nilai ${k}" ;;
    esac
    [[ -d "/etc/php/${v}/fpm/conf.d" ]] || fail "PHP ${v} belum terpasang"
    dropin="/etc/php/${v}/fpm/conf.d/${PHP_INI_DROPIN_NAME}"
    touch "$dropin"
    tmp=$(mktemp)
    grep -vE "^[[:space:]]*${k}[[:space:]]*=" "$dropin" > "$tmp" || true
    echo "${k} = ${val}" >> "$tmp"
    { echo "; Dikelola oleh Yuuka Panel (Sistem > PHP > Pengaturan)"; grep -v '^; Dikelola' "$tmp"; } > "$dropin"
    rm -f "$tmp"
    chmod 644 "$dropin"
    # Uji konfigurasi sebelum restart supaya pool tidak mati karena nilai salah.
    if ! "php-fpm${v}" -t >/dev/null 2>&1; then
        sed -i -E "/^[[:space:]]*${k}[[:space:]]*=/d" "$dropin"
        fail "Konfigurasi PHP ${v} tidak valid dengan nilai tersebut, dibatalkan"
    fi
    systemctl reload "php${v}-fpm" 2>/dev/null || systemctl restart "php${v}-fpm" 2>/dev/null || true
    echo "OK: ${k}=${val} untuk PHP ${v}"
}

RE_RUNTIME_PHP_ARG='^(7\.4|8\.0|8\.1|8\.2|8\.3|8\.4|all)$'
RE_RUNTIME_NODE_ARG='^(18|20|22|24|all)$'
RE_RUNTIME_TOOL_ARG='^(composer|wp-cli|go|bun)$'
RE_RUNTIME_PY_ARG='^(3\.10|3\.11|3\.12|3\.13|3\.14|3\.15|all)$'

op_runtime_task_status() {
    systemctl is-active yuuka-panel-runtime-task.service 2>/dev/null || true
}

op_runtime_task() {
    local kind="${1:-}" action="${2:-}" arg="${3:-}"
    case "${kind}:${action}" in
        php:ext-add|php:ext-remove)
            require_match "$arg" '^(7\.4|8\.0|8\.1|8\.2|8\.3|8\.4) (apcu|bz2|gmp|imagick|imap|ldap|memcached|mongodb|pgsql|redis|snmp|ssh2|tidy|xdebug|yaml)$' "ekstensi PHP" ;;
        php:add|php:update|php:default)    require_match "$arg" "$RE_RUNTIME_PHP_ARG" "versi PHP" ;;
        node:add|node:update|node:default) require_match "$arg" "$RE_RUNTIME_NODE_ARG" "versi Node.js" ;;
        python:add|python:update)          require_match "$arg" "$RE_RUNTIME_PY_ARG" "versi Python" ;;
        tool:install|tool:update|tool:remove) require_match "$arg" "$RE_RUNTIME_TOOL_ARG" "tool" ;;
        security:install|security:remove) require_match "$arg" '^fail2ban$' "paket keamanan" ;;
        *) fail "Aksi runtime tidak dikenal: ${kind} ${action}" ;;
    esac
    [[ "$action" == "add" || "$action" == "default" ]] && [[ "$arg" == "all" ]] && fail "'all' hanya untuk update"
    [[ -x /usr/local/bin/yp ]] || fail "yp belum terpasang di /usr/local/bin - jalankan update panel dulu"

    mkdir -p "$(dirname "$RUNTIME_TASK_LOG")"
    # Nama unit tetap = lock (systemd-run menolak unit kedua selagi yang pertama
    # aktif) - sama seperti op_installer_self_update. \$(date)/\$? di-escape agar
    # dievaluasi di dalam bash -c saat tugas benar-benar jalan.
    systemd-run --unit=yuuka-panel-runtime-task --collect \
        --description="Yuuka Panel: ${kind} ${action} ${arg}" \
        -- /bin/bash -c "export NONINTERACTIVE=1 HOME=/root COMPOSER_HOME=/root/.composer COMPOSER_ALLOW_SUPERUSER=1; { echo \"=== \$(date -Iseconds) yp ${kind} ${action} ${arg} dimulai ===\"; timeout 1800 /usr/local/bin/yp ${kind} ${action} ${arg}; rc=\$?; echo \"=== \$(date -Iseconds) selesai (exit=\$rc) ===\"; } >>'${RUNTIME_TASK_LOG}' 2>&1" \
        < /dev/null \
        || fail "Ada tugas runtime lain yang masih berjalan, atau gagal dijadwalkan"
    echo "OK: ${kind} ${action} ${arg} dimulai di background"
}

# ---------------------------------------------------------------------------
# Database backup / restore (mysqldump runs as root via unix_socket auth)
# ---------------------------------------------------------------------------
op_mysqldump_db() {
    local db="$1" outfile="$2"
    require_match "$db" "$RE_DBNAME" "dbname"
    require_path_within "$outfile" "$BACKUP_BASE" >/dev/null
    # mysqldump butuh root (unix_socket), tapi file hasilnya ditulis oleh user
    # panel: BACKUP_BASE milik panel, jadi symlink yang ditanam di sana tidak
    # bisa membuat root menimpa file sistem.
    run_as_user panel mkdir -p "$(dirname "$outfile")"
    mysqldump --single-transaction --routines --triggers -u root "$db" \
        | run_as_user panel sh -c 'umask 027; t=$(mktemp "$1.tmp.XXXXXX") && cat > "$t" && chmod 640 "$t" && mv -f -T "$t" "$1"' sh "$outfile" \
        || fail "mysqldump ${db} gagal"
    echo "OK: backup ${db} -> ${outfile}"
}

op_mysql_restore_db() {
    local db="$1" infile="$2"
    require_match "$db" "$RE_DBNAME" "dbname"
    require_path_within "$infile" "$BACKUP_BASE" >/dev/null
    [[ -f "$infile" ]] || fail "File backup tidak ditemukan: $infile"
    # Dibaca sebagai user panel agar symlink ke file root tidak bisa dibaca.
    run_as_user panel cat -- "$infile" | mysql -u root "$db"
    echo "OK: restore ${db} <- ${infile}"
}

# ---------------------------------------------------------------------------
# Cloudflared control
# ---------------------------------------------------------------------------
op_cloudflared_status() {
    systemctl is-active cloudflared 2>/dev/null || true
}
op_cloudflared_restart() { systemctl restart cloudflared; }
op_cloudflared_stop()    { systemctl stop cloudflared; }
op_cloudflared_start()   { systemctl start cloudflared; }
op_cloudflared_version() {
    cloudflared --version 2>/dev/null | head -1 || true
}

# ---------------------------------------------------------------------------
# Filesystem helpers (confined to fixed base directories)
# ---------------------------------------------------------------------------
# Default landing page ("It works. Welcome!") shown by a brand-new site
# until the operator uploads real files: written into an EMPTY public/ of
# a PHP/HTML website (op_fs_mkdir_website, op_git_clone_website when the
# repo has no public/, fs-default-index-backfill) and served by the Node
# placeholder server (op_pm2_deploy). Never overwrites anything. The
# marker comment on line 2 identifies an untouched copy.
#   $1 = label of the path row   $2 = path shown   $3 = "Next step" text
# All three are HTML-escaped here.
default_index_html() {
    local label root next html restore=0
    label=$(html_escape "$1"); root=$(html_escape "$2"); next=$(html_escape "$3")
    html=$(cat <<'DEFAULT_INDEX_EOF'
<!DOCTYPE html>
<!-- yuuka-default-index: halaman default Yuuka Panel, aman diganti/dihapus -->
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#09090b">
    <title>Welcome | Default Server Page</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background: #09090b;
            color: #fafafa;
            font-family: Inter, -apple-system, BlinkMacSystemFont,
                "Segoe UI", sans-serif;
        }

        .container {
            width: 100%;
            max-width: 650px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 35px;
        }

        .brand-icon {
            width: 42px;
            height: 42px;
            display: grid;
            place-items: center;
            border: 1px solid #27272a;
            border-radius: 12px;
            background: #18181b;
            color: #a1a1aa;
            font-size: 20px;
        }

        .brand-name {
            font-size: 15px;
            font-weight: 650;
            letter-spacing: -.3px;
        }

        .brand-label {
            display: block;
            color: #71717a;
            font-size: 11px;
            margin-top: 3px;
        }

        .panel {
            padding: 38px;
            border: 1px solid #27272a;
            border-radius: 16px;
            background: #111113;
        }

        .status {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 6px 11px;
            border: 1px solid #3f3f46;
            border-radius: 30px;
            color: #a1a1aa;
            font-size: 11px;
            font-weight: 600;
            letter-spacing: .5px;
            text-transform: uppercase;
        }

        .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #22c55e;
            box-shadow: 0 0 10px #22c55e66;
        }

        h1 {
            margin-top: 25px;
            font-size: clamp(28px, 5vw, 38px);
            letter-spacing: -1.5px;
            line-height: 1.2;
        }

        .description {
            margin-top: 16px;
            color: #a1a1aa;
            font-size: 14px;
            line-height: 1.8;
        }

        .divider {
            height: 1px;
            margin: 30px 0;
            background: #27272a;
        }

        .info-title {
            margin-bottom: 16px;
            color: #71717a;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .info {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            padding: 12px 0;
            border-bottom: 1px solid #27272a;
            font-size: 13px;
        }

        .info:last-child {
            border: 0;
        }

        .info span:first-child {
            color: #71717a;
        }

        .info span:last-child {
            color: #d4d4d8;
            font-family: monospace;
            text-align: right;
            overflow-wrap: anywhere;
        }

        .notice {
            margin-top: 25px;
            padding: 15px;
            border: 1px solid #27272a;
            border-radius: 9px;
            background: #18181b;
            color: #a1a1aa;
            font-size: 12px;
            line-height: 1.7;
        }

        footer {
            margin-top: 24px;
            color: #52525b;
            font-size: 11px;
            text-align: center;
        }

        @media (max-width: 480px) {
            .panel {
                padding: 25px 20px;
            }

            .info {
                flex-direction: column;
                gap: 5px;
            }

            .info span:last-child {
                text-align: left;
            }
        }
    </style>
</head>

<body>
    <main class="container">

        <div class="brand">
            <div class="brand-icon">⌘</div>
            <div>
                <div class="brand-name">Web Server</div>
                <span class="brand-label">Default Server Page</span>
            </div>
        </div>

        <section class="panel">

            <div class="status">
                <span class="status-dot"></span>
                Server Online
            </div>

            <h1>It works. Welcome!</h1>

            <p class="description">
                Your web server is running successfully and this domain
                is responding to requests. This is the default index page
                served by the web hosting environment.
            </p>

            <div class="divider"></div>

            <div class="info-title">Server Information</div>

            <div class="info">
                <span>Domain</span>
                <span id="hostname">Loading...</span>
            </div>

            <div class="info">
                <span>{{ROOT_LABEL}}</span>
                <span>{{DOCUMENT_ROOT}}</span>
            </div>

            <div class="info">
                <span>Server Status</span>
                <span>Operational</span>
            </div>

            <div class="info">
                <span>Protocol</span>
                <span id="protocol">HTTPS</span>
            </div>

            <div class="notice">
                <strong>Next step:</strong>
                {{NEXT_STEP}}
            </div>

        </section>

        <footer>
            Powered by Web Server Infrastructure
            <br><br>
            &copy; <span id="year"></span> All rights reserved.
        </footer>

    </main>

    <script>
        document.getElementById("hostname").textContent =
            window.location.hostname || "localhost";

        document.getElementById("protocol").textContent =
            window.location.protocol.replace(":", "").toUpperCase();

        document.getElementById("year").textContent =
            new Date().getFullYear();
    </script>
</body>
</html>
DEFAULT_INDEX_EOF
)
    # bash 5.2+: '&' in a ${var//pat/rep} replacement would mean "the
    # match" - the escaped values above contain '&amp;' etc.
    if shopt -q patsub_replacement 2>/dev/null; then shopt -u patsub_replacement; restore=1; fi
    html=${html//'{{ROOT_LABEL}}'/$label}
    html=${html//'{{DOCUMENT_ROOT}}'/$root}
    html=${html//'{{NEXT_STEP}}'/$next}
    (( restore )) && shopt -s patsub_replacement
    printf '%s\n' "$html"
}

html_escape() {
    local s="$1" restore=0
    if shopt -q patsub_replacement 2>/dev/null; then shopt -u patsub_replacement; restore=1; fi
    s=${s//&/&amp;}; s=${s//</&lt;}; s=${s//>/&gt;}; s=${s//\"/&quot;}
    (( restore )) && shopt -s patsub_replacement
    printf '%s' "$s"
}

website_default_index_html() {
    default_index_html "Document Root" "/public" \
        "Replace this default index.html file with your website application files to publish your own website."
}

# Writes the default page into a website's public/ ONLY when that folder
# is completely empty (hidden files count as content).
# Written as www-data (the folder's owner), never root - see run_as_user.
# Returns 1 when nothing was written.
website_write_default_index() {
    local public_dir="$1"
    [[ -d "$public_dir" && ! -L "$public_dir" ]] || return 1
    [[ -z "$(find "$public_dir" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]] || return 1
    website_default_index_html | write_new_file_as www-data "${public_dir}/index.html" 644 2>/dev/null
}

# Root-only maintenance op (called by 'yp repair panel', NOT whitelisted in
# Executor.php): gives every existing website whose public/ is still
# completely empty the default page instead of nginx's bare 403.
op_fs_default_index_backfill() {
    local pub domain n=0
    for pub in "${WWW_BASE}"/*/public; do
        [[ -d "$pub" && ! -L "$pub" ]] || continue
        domain=$(basename "$(dirname "$pub")")
        [[ "$domain" =~ $RE_DOMAIN ]] || continue
        website_write_default_index "$pub" || continue
        echo "$domain"; n=$((n + 1))
    done
    echo "TOTAL=${n}"
}

op_fs_mkdir_website() {
    local domain="$1"
    require_match "$domain" "$RE_DOMAIN" "domain"
    local dir="${WWW_BASE}/${domain}"
    require_path_within "$dir" "$WWW_BASE" >/dev/null
    ensure_site_root_dir "$dir" www-data
    run_as_user www-data mkdir -p -- "${dir}/public"
    website_write_default_index "${dir}/public" || true
    echo "$dir"
}

# Creates <dir> (a direct child of WWW_BASE / NODEAPPS_BASE) for <user>.
# NODEAPPS_BASE belongs to nodeapps, so that user creates it itself; only
# WWW_BASE (root-owned) needs root - and only for this one empty folder,
# which is handed to www-data before anything is written into it.
ensure_site_root_dir() {
    local dir="$1" user="$2"
    if [[ -L "$dir" ]]; then
        fail "Path adalah symlink, ditolak: $dir"
    fi
    if [[ ! -e "$dir" ]]; then
        if ! run_as_user "$user" mkdir -m 750 -- "$dir" 2>/dev/null; then
            mkdir -m 750 -- "$dir"
            chown "${user}:${user}" -- "$dir"
        fi
    fi
    [[ -d "$dir" ]] || fail "Bukan folder: $dir"
}

# Empties <dir> as <user>, then removes the (now empty) folder itself.
remove_site_root_dir() {
    local dir="$1" user="$2"
    [[ -L "$dir" ]] && fail "Path adalah symlink, ditolak: $dir"
    [[ -d "$dir" ]] || return 0
    run_as_user "$user" find "$dir" -mindepth 1 -delete 2>/dev/null || true
    if ! run_as_user "$user" rmdir -- "$dir" 2>/dev/null; then
        # Parent is root-owned (WWW_BASE): removing the EMPTY folder entry
        # is the only thing root does here; rmdir refuses anything else.
        rmdir -- "$dir" 2>/dev/null \
            || fail "Sebagian isi ${dir} bukan milik ${user} sehingga tidak bisa dihapus otomatis - hapus manual: sudo rm -r ${dir}"
    fi
}

# Clones a git repo directly into the website's root dir (NOT its own
# subfolder) - the panel's Nginx template always serves from
# {dir}/public (see NginxService::createWebsite), so this expects the
# repo to already contain its own public/ folder at the top level, the
# same convention Laravel/Symfony/Slim/CodeIgniter 4 etc. all use. A repo
# without one still clones fine, it just won't serve anything useful
# until one exists (mkdir -p below only guarantees the directory itself
# is there so Nginx doesn't hard-error on a missing document root).
op_git_clone_website() {
    local domain="$1" repo_url="$2" branch="${3:-}"
    if [[ -n "${GIT_BASE:-}" ]]; then
        require_match "$domain" "$RE_APPNAME" "appname"
    else
        require_match "$domain" "$RE_DOMAIN" "domain"
    fi
    require_match "$repo_url" "$RE_GIT_URL" "repo url"
    git_resolve_site_dir "$domain"
    local dir="$GIT_SITE_DIR" user="$GIT_USER"
    [[ -e "$dir" || -L "$dir" ]] && fail "Direktori sudah ada: $dir"

    local branch_args=()
    if [[ -n "$branch" ]]; then
        require_match "$branch" "$RE_GIT_BRANCH" "branch"
        branch_args=(--branch "$branch")
    fi

    ensure_site_root_dir "$dir" "$user"
    local out
    if ! out=$(run_as_user "$user" git clone --depth 1 "${branch_args[@]}" -- "$repo_url" "$dir" 2>&1); then
        remove_site_root_dir "$dir" "$user" || true
        fail "Gagal clone repository: ${out}"
    fi
    run_as_user "$user" chmod 750 -- "$dir"

    if [[ -z "${GIT_BASE:-}" ]]; then
        run_as_user "$user" mkdir -p -- "${dir}/public"
        website_write_default_index "${dir}/public" || true
    fi
    fm_reapply_terminal_acl "$dir"
    echo "$dir"
}

# Only ever fast-forwards (--ff-only) - never merges/rebases on the
# server unattended. A diverged/conflicting history fails cleanly with a
# clear error instead of silently producing a merge commit or, worse, a
# half-applied working tree nobody asked for.
op_git_pull_website() {
    local name="$1"
    git_resolve_site_dir "$name"
    local dir="$GIT_SITE_DIR" user="$GIT_USER"
    [[ -d "${dir}/.git" ]] || fail "Website ini bukan deployment git (tidak ada .git)"

    # As the site's own user, never root: .git/config and .git/hooks are
    # writable by the site's code, and git runs hooks (post-merge, ...) and
    # config-defined commands (core.fsmonitor, ...) on pull. safe.directory
    # covers repos created from the Terminal (owned by panelterm).
    local out
    if ! out=$(run_as_user "$user" git -c safe.directory="$dir" -C "$dir" pull --ff-only 2>&1); then
        fail "Gagal git pull (kemungkinan ada perubahan lokal yang konflik, atau branch sudah divergen): ${out}"
    fi
    fm_reapply_terminal_acl "$dir"
    echo "OK: pulled $name"
}

# Resolves a website's project directory from its folder name under
# WWW_BASE (NOT necessarily equal to the domain - sites whose folder was
# created/renamed by hand, e.g. via terminal, have a different name).
# Sets GIT_SITE_DIR.
git_resolve_site_dir() {
    local name="$1"
    require_match "$name" '^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$' "site dir"
    GIT_SITE_DIR="${GIT_BASE:-$WWW_BASE}/${name}"
    require_path_within "$GIT_SITE_DIR" "${GIT_BASE:-$WWW_BASE}" >/dev/null
    GIT_USER="${GIT_OWNER:-www-data:www-data}"
    GIT_USER="${GIT_USER%%:*}"
}

# NUL-terminated key\tvalue records (same reasoning as op_files_list -
# a commit message could legally contain a literal newline).
op_git_status_website() {
    local name="$1"
    git_resolve_site_dir "$name"
    local dir="$GIT_SITE_DIR"
    if [[ ! -d "${dir}/.git" ]]; then
        printf 'is_git\tno\0'
        return 0
    fi

    local g=(run_as_user "$GIT_USER" git -c safe.directory="$dir" -C "$dir")
    local branch commit message date remote
    branch=$("${g[@]}" rev-parse --abbrev-ref HEAD 2>/dev/null) || branch="unknown"
    commit=$("${g[@]}" rev-parse --short HEAD 2>/dev/null) || commit="unknown"
    message=$("${g[@]}" log -1 --format=%s 2>/dev/null) || message=""
    date=$("${g[@]}" log -1 --format=%cd --date=relative 2>/dev/null) || date=""
    remote=$("${g[@]}" remote get-url origin 2>/dev/null | sed -E 's#(https?://)[^/@]*@#\1#') || remote=""

    printf 'is_git\tyes\0branch\t%s\0commit\t%s\0message\t%s\0date\t%s\0remote\t%s\0' "$branch" "$commit" "$message" "$date" "$remote"
}

# Daftar commit untuk halaman Deploy (pilihan rollback). Record NUL-terminated:
#   head<TAB><hash HEAD>
#   upstream<TAB><hash @{u}>            (kalau branch punya upstream)
#   commit<TAB><hash><TAB><short><TAB><unix time><TAB><author><TAB><subject>
# Commit dari HEAD DAN dari upstream (setelah rollback, commit yang lebih baru
# hanya ada di origin/<branch> - tetap ditampilkan supaya bisa maju lagi).
# --first-parent: satu baris per merge, bukan isi branch fitur. Clone panel
# dangkal (--depth 1), jadi riwayatnya mulai dari commit pertama yang di-clone.
op_git_log_website() {
    local name="$1" limit="${2:-30}"
    [[ "$limit" =~ ^[0-9]{1,3}$ ]] && (( limit >= 1 && limit <= 100 )) || limit=30
    git_resolve_site_dir "$name"
    local dir="$GIT_SITE_DIR"
    [[ -d "${dir}/.git" ]] || fail "Bukan repo git (tidak ada .git)"
    local g=(run_as_user "$GIT_USER" git -c safe.directory="$dir" -C "$dir")
    local head upstream="" line
    head=$("${g[@]}" rev-parse --verify -q HEAD 2>/dev/null) || fail "Repo belum punya commit"
    printf 'head\t%s\0' "$head"
    local revs=(HEAD)
    if upstream=$("${g[@]}" rev-parse --verify -q '@{upstream}' 2>/dev/null); then
        printf 'upstream\t%s\0' "$upstream"
        revs+=('@{upstream}')
    fi
    # %x09 = TAB; subject terakhir supaya TAB di dalamnya (jarang) tidak
    # menggeser kolom lain. Newline tidak mungkin ada di %s.
    while IFS= read -r line; do
        printf 'commit\t%s\0' "$line"
    done < <("${g[@]}" log --first-parent -n "$limit" --date-order --format='%H%x09%h%x09%ct%x09%an%x09%s' "${revs[@]}" -- 2>/dev/null)
    return 0
}

# Rollback (atau maju lagi) ke commit tertentu: `git reset --keep`, sebagai
# user pemilik situs (bukan root - lihat op_git_pull_website).
#   - Hanya commit yang ada di riwayat HEAD atau upstream branch ini (tidak
#     bisa "rollback" ke commit sembarang / dangling / dari branch lain).
#   - --keep (bukan --hard): perubahan lokal yang belum di-commit TIDAK
#     pernah dibuang - git menolak kalau file yang berubah ikut berbeda di
#     commit tujuan. File untracked (upload, .env, node_modules) tidak
#     disentuh sama sekali.
#   - Branch tetap sama; Git Pull / push berikutnya fast-forward lagi ke
#     commit terbaru di remote.
op_git_rollback_website() {
    local name="$1" target="${2:-}"
    require_match "$target" '^[a-f0-9]{40}$' "commit (40 hex)"
    git_resolve_site_dir "$name"
    local dir="$GIT_SITE_DIR"
    [[ -d "${dir}/.git" ]] || fail "Bukan repo git (tidak ada .git)"
    local g=(run_as_user "$GIT_USER" git -c safe.directory="$dir" -C "$dir")
    "${g[@]}" cat-file -e "${target}^{commit}" 2>/dev/null || fail "Commit ${target:0:12} tidak ada di repo server"
    local branch
    branch=$("${g[@]}" symbolic-ref -q --short HEAD 2>/dev/null) || fail "HEAD tidak menunjuk ke branch (detached) - checkout branch dulu"
    if ! "${g[@]}" merge-base --is-ancestor "$target" HEAD 2>/dev/null \
        && ! "${g[@]}" merge-base --is-ancestor "$target" '@{upstream}' 2>/dev/null; then
        fail "Commit ${target:0:12} bukan bagian dari riwayat branch ${branch}"
    fi
    local out
    if ! out=$("${g[@]}" reset --keep "$target" 2>&1); then
        fail "Rollback ditolak: ada perubahan lokal yang belum di-commit pada file yang berbeda di commit tujuan. ${out}"
    fi
    fm_reapply_terminal_acl "$dir"
    echo "OK: ${branch} sekarang di $("${g[@]}" rev-parse --short HEAD)"
}

# Varian Node.js App untuk operasi git di atas (basis folder + pemilik beda).
op_git_clone_nodeapp()  { GIT_BASE="$NODEAPPS_BASE" GIT_OWNER="nodeapps:nodeapps" op_git_clone_website "$@"; }
op_git_pull_nodeapp()   { GIT_BASE="$NODEAPPS_BASE" GIT_OWNER="nodeapps:nodeapps" op_git_pull_website "$@"; }
op_git_status_nodeapp() { GIT_BASE="$NODEAPPS_BASE" GIT_OWNER="nodeapps:nodeapps" op_git_status_website "$@"; }
op_git_log_nodeapp()    { GIT_BASE="$NODEAPPS_BASE" GIT_OWNER="nodeapps:nodeapps" op_git_log_website "$@"; }
op_git_rollback_nodeapp() { GIT_BASE="$NODEAPPS_BASE" GIT_OWNER="nodeapps:nodeapps" op_git_rollback_website "$@"; }

# Clone isi proyek satu Website/Node.js App ke yang lain (mis. satu repo Git
# berisi bagian PHP dan Node). Hanya MENAMBAH/MENIMPA file - tidak pernah
# menghapus file di tujuan - dan tidak menyentuh node_modules, .venv, .env,
# ecosystem.config.cjs, .trash (dan .git kecuali diminta), supaya konfigurasi
# milik tujuan tetap utuh. Bisa dijalankan berulang untuk sinkronisasi.
# Args: <src_kind> <src_name> <dest_kind> <dest_name> [with-git|no-git] [path...]
# Tanpa path = seluruh proyek; dengan path = hanya folder/file itu (relatif ke
# root proyek, posisinya dipertahankan di tujuan).
op_project_clone() {
    local src_kind="$1" src_name="$2" dest_kind="$3" dest_name="$4" with_git="${5:-}"
    shift $(( $# < 5 ? $# : 5 ))
    local paths=("$@")
    local src_dir dest_dir src_user dest_user
    case "$src_kind" in
        website) require_match "$src_name" '^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$' "src"; src_dir="${WWW_BASE}/${src_name}"; require_path_within "$src_dir" "$WWW_BASE" >/dev/null; src_user=www-data ;;
        nodeapp) require_match "$src_name" "$RE_APPNAME" "src"; src_dir="${NODEAPPS_BASE}/${src_name}"; require_path_within "$src_dir" "$NODEAPPS_BASE" >/dev/null; src_user=nodeapps ;;
        *) fail "Jenis sumber tidak dikenal" ;;
    esac
    case "$dest_kind" in
        website) require_match "$dest_name" '^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$' "dest"; dest_dir="${WWW_BASE}/${dest_name}"; require_path_within "$dest_dir" "$WWW_BASE" >/dev/null; dest_user=www-data ;;
        nodeapp) require_match "$dest_name" "$RE_APPNAME" "dest"; dest_dir="${NODEAPPS_BASE}/${dest_name}"; require_path_within "$dest_dir" "$NODEAPPS_BASE" >/dev/null; dest_user=nodeapps ;;
        *) fail "Jenis tujuan tidak dikenal" ;;
    esac
    [[ -d "$src_dir" && ! -L "$src_dir" ]] || fail "Folder sumber tidak ditemukan: $src_dir"
    [[ -d "$dest_dir" && ! -L "$dest_dir" ]] || fail "Folder tujuan tidak ditemukan: $dest_dir"
    [[ "$(realpath -m -- "$src_dir")" != "$(realpath -m -- "$dest_dir")" ]] || fail "Sumber dan tujuan tidak boleh sama"

    # .venv / __pycache__: a Python virtualenv holds absolute paths of its
    # own app (shebangs, pyvenv.cfg) - the destination builds its own on deploy.
    local excludes=(--exclude=node_modules --exclude=./.venv --exclude=__pycache__ --exclude=./.env --exclude=./ecosystem.config.cjs --exclude=./.trash)
    [[ "$with_git" == "with-git" ]] || excludes+=(--exclude=./.git)
    local members=(.) p
    if (( ${#paths[@]} > 0 )); then
        members=()
        for p in "${paths[@]}"; do
            p="${p%/}"
            [[ -n "$p" && "$p" != /* && "$p" != -* ]] || fail "Path tidak valid: $p"
            case "/${p}/" in */../*|*/./*) fail "Path tidak valid: $p" ;; esac
            require_path_within "${src_dir}/${p}" "$src_dir" >/dev/null
            [[ -e "${src_dir}/${p}" ]] || fail "Tidak ditemukan di sumber: $p"
            members+=("./${p}")
        done
    fi
    # Each side as its own owner (source reads, destination writes).
    run_as_user "$src_user" tar -C "$src_dir" "${excludes[@]}" -cf - -- "${members[@]}" \
        | run_as_user "$dest_user" tar -C "$dest_dir" -xf - --no-same-owner

    fm_reapply_terminal_acl "$dest_dir"
    echo "OK: clone ${src_kind}/${src_name} -> ${dest_kind}/${dest_name}"
}

op_fs_remove_website() {
    local domain="$1"
    require_match "$domain" "$RE_DOMAIN" "domain"
    local dir="${WWW_BASE}/${domain}"
    require_path_within "$dir" "$WWW_BASE" >/dev/null
    [[ "$dir" == "$WWW_BASE" ]] && fail "Refusing to remove base directory"
    remove_site_root_dir "$dir" www-data
    echo "OK: removed $dir"
}

op_fs_remove_nodeapp() {
    local app="$1"
    require_match "$app" "$RE_APPNAME" "appname"
    local dir="${NODEAPPS_BASE}/${app}"
    require_path_within "$dir" "$NODEAPPS_BASE" >/dev/null
    [[ "$dir" == "$NODEAPPS_BASE" ]] && fail "Refusing to remove base directory"
    remove_site_root_dir "$dir" nodeapps
    echo "OK: removed $dir"
}

op_disk_usage() {
    # Emits: total_bytes used_bytes avail_bytes for the root filesystem.
    # Not privileged (df needs no root), but routed through this audited
    # channel for consistency - the panel PHP-FPM pool's open_basedir does
    # not include '/', so it cannot call disk_total_space() itself.
    df -B1 --output=size,used,avail / | tail -n 1
}

op_port_check() {
    local port="$1"
    require_match "$port" "$RE_PORT" "port"
    if ss -ltn 2>/dev/null | awk '{print $4}' | grep -q ":${port}\$"; then
        echo "listening"
    else
        echo "free"
    fi
}

# ---------------------------------------------------------------------------
# File Manager - browse/upload/download/edit/extract, scoped to either a
# website's document root (${WWW_BASE}/<domain>) or a node app's project
# directory (${NODEAPPS_BASE}/<app>). Filenames are NOT restricted to a
# strict charset (real-world uploads/zips legitimately contain spaces and
# unicode) - the actual escape-prevention guarantee is realpath containment
# (require_path_within), applied to every resolved path before use, exactly
# like the rest of this script.
# ---------------------------------------------------------------------------
RE_FM_SCOPE='^(website|nodeapp|www|nodeapps)$'
FM_MAX_READ_BYTES=209715200  # 200MB hard backstop, independent of the
                             # app-level FILEMANAGER_MAX_UPLOAD_MB cap in
                             # .env - protects PHP-FPM memory even if that
                             # softer limit is ever bypassed or misconfigured.

fm_require_safe_relpath() {
    local value="$1" label="$2"
    if [[ "$value" == *".."* ]]; then
        fail "Path tidak valid untuk ${label}: mengandung '..'"
    fi
    if [[ "$value" == /* ]]; then
        fail "Path tidak valid untuk ${label}: tidak boleh path absolut"
    fi
    if [[ ${#value} -gt 4096 ]]; then
        fail "Path tidak valid untuk ${label}: terlalu panjang"
    fi
}

fm_require_basename() {
    local value="$1" label="$2"
    if [[ -z "$value" || "$value" == "." || "$value" == ".." || "$value" == */* ]]; then
        fail "Nama tidak valid untuk ${label}: '${value}'"
    fi
}

fm_owner_for_scope() {
    case "$1" in
        website|www)      printf 'www-data:www-data' ;;
        nodeapp|nodeapps) printf 'nodeapps:nodeapps' ;;
    esac
}

# Unix user that owns (and therefore operates on) a scope's files.
fm_user_for_scope() {
    case "$1" in
        website|www)      printf 'www-data' ;;
        nodeapp|nodeapps) printf 'nodeapps' ;;
        *) fail "Scope tidak dikenal: $1" ;;
    esac
}

# Owner user of a path under WWW_BASE / NODEAPPS_BASE.
tree_user_for_path() {
    case "$1" in
        "$WWW_BASE"|"$WWW_BASE"/*)           printf 'www-data' ;;
        "$NODEAPPS_BASE"|"$NODEAPPS_BASE"/*) printf 'nodeapps' ;;
        *) fail "Path di luar folder website/aplikasi: $1" ;;
    esac
}

# The top level of the "Jelajahi semua" scopes is /var/www itself, which
# belongs to root: creating, renaming, moving or deleting entries there
# would need root, which this script no longer uses for website/app
# content at all.
fm_refuse_top_level() {
    local scope="$1" relpath="$2" what="$3"
    if fm_is_root_scope "$scope" && [[ "$relpath" != */* ]] && [[ "$(fm_resolve_base "$scope" "")" == "$WWW_BASE" ]]; then
        fail "Tidak bisa ${what} langsung di ${WWW_BASE} (folder milik root) - buka website-nya, atau kelola lewat menu Website"
    fi
}

# Terminal di Panel (modules/terminal.sh) grants 'panelterm' a real POSIX
# ACL on WWW_BASE/NODEAPPS_BASE so its sandboxed shell can read/write
# website/app files without being www-data/nodeapps itself. Default ACLs
# are only auto-inherited by the KERNEL for content created DIRECTLY in
# an already-ACL'd directory - several ops below (mktemp+mv, and zip/
# unzip's own internal write-to-temp-then-rename behavior) create the
# real content elsewhere first and move/rename it into place, which does
# NOT trigger that inheritance. Left unfixed, every file touched through
# File Manager silently loses panelterm's grant, and Terminal can `ls`
# but not read/write anything the panel itself created. Re-asserted
# explicitly instead of trusting inheritance. A cheap no-op if Terminal
# was never installed (id panelterm fails) - this file has no other
# dependency on modules/terminal.sh ever having run.
fm_reapply_terminal_acl() {
    local path="$1"
    id panelterm &>/dev/null || return 0
    run_fn_as "$(tree_user_for_path "$path")" u_terminal_acl "$path" || true
}

# ---------------------------------------------------------------------------
# User-side File Manager helpers - only ever run through run_fn_as as
# www-data / nodeapps, never as root.
# ---------------------------------------------------------------------------

# Re-asserts panelterm's ACL (see fm_reapply_terminal_acl). -P: never
# follow a symlink, even as the unprivileged owner.
u_terminal_acl() {
    local path="$1"
    [[ -L "$path" ]] && return 0
    if [[ -d "$path" ]]; then
        setfacl -P -R -m "u:panelterm:rwX" -d -m "u:panelterm:rwX" -- "$path" 2>/dev/null || true
    elif [[ -e "$path" ]]; then
        setfacl -m "u:panelterm:rwX" -- "$path" 2>/dev/null || true
    fi
}

# stdin -> <target>, atomically (temp file in the same folder, then
# rename). An existing file keeps its mode; a new one gets 640.
u_write_file() {
    local target="$1" dir tmp
    dir=$(dirname -- "$target")
    mkdir -p -- "$dir"
    [[ -d "$target" && ! -L "$target" ]] && ufail "Tujuan adalah folder"
    tmp=$(mktemp -p "$dir" .fm-write.XXXXXX)
    if ! cat > "$tmp"; then rm -f -- "$tmp"; ufail "Gagal menulis file"; fi
    if [[ -f "$target" && ! -L "$target" ]]; then
        chmod --reference="$target" -- "$tmp" 2>/dev/null || chmod 640 -- "$tmp"
    else
        chmod 640 -- "$tmp"
    fi
    mv -fT -- "$tmp" "$target"
}

u_trash_item() {
    local trash_dir="$1" target="$2" trash_name="$3" relpath="$4"
    if [[ ! -d "$trash_dir" ]]; then
        mkdir -- "$trash_dir" 2>/dev/null \
            || ufail "Folder Recycle Bin ${trash_dir} belum ada dan tidak bisa dibuat - jalankan 'sudo yp repair panel'"
        chmod 750 -- "$trash_dir"
    fi
    mv -T -- "$target" "${trash_dir}/${trash_name}"
    printf '%s' "$relpath" > "${trash_dir}/${trash_name}.origpath"
}

u_zip_slip_check() {
    local dir="$1" entry resolved
    while IFS= read -r -d '' entry; do
        resolved=$(realpath -m -- "$entry")
        case "$resolved" in
            "$dir"/*) ;;
            *) ufail "ZIP ditolak: berisi entry yang mencoba keluar dari direktori tujuan" ;;
        esac
    done < <(find "$dir" -mindepth 1 -print0)
}

# <dir>/index.html is removed only when it is still byte-for-byte the
# untouched default page (sha256 computed by the caller).
u_remove_untouched_default_index() {
    local f="${1}/index.html" sha="$2"
    [[ -n "$sha" && -f "$f" && ! -L "$f" ]] || return 0
    if [[ "$(sha256sum < "$f" | cut -d' ' -f1)" == "$sha" ]]; then
        rm -f -- "$f"
    fi
    return 0
}

# stdin (.zip) -> extracted into <target_dir>.
u_extract_zip_stdin() {
    local target_dir="$1" default_sha="$2"
    mkdir -p -- "$target_dir"
    # Global, bukan local: trap EXIT jalan setelah fungsi selesai.
    U_TMP_ZIP=$(mktemp --suffix=.zip)
    U_TMP_EXTRACT=$(mktemp -d)
    trap 'rm -rf -- "${U_TMP_ZIP:-}" "${U_TMP_EXTRACT:-}"' EXIT
    cat > "$U_TMP_ZIP"
    [[ -s "$U_TMP_ZIP" ]] || ufail "File ZIP kosong"
    unzip -q -o "$U_TMP_ZIP" -d "$U_TMP_EXTRACT" || ufail "Gagal mengekstrak ZIP (format tidak valid atau rusak)"
    u_zip_slip_check "$U_TMP_EXTRACT"
    u_remove_untouched_default_index "$target_dir" "$default_sha"
    shopt -s dotglob nullglob
    local items=("$U_TMP_EXTRACT"/*)
    shopt -u dotglob nullglob
    (( ${#items[@]} == 0 )) || cp -a -- "${items[@]}" "$target_dir"/
}

# On-disk .zip -> new folder <dest_dir> (extracted next to it first, then
# renamed into place).
u_extract_zip_file() {
    local zip="$1" dest_dir="$2"
    U_TMP_EXTRACT=$(mktemp -d -p "$(dirname -- "$dest_dir")" .fm-extract.XXXXXX)
    trap 'rm -rf -- "${U_TMP_EXTRACT:-}"' EXIT
    unzip -q -o "$zip" -d "$U_TMP_EXTRACT" || ufail "Gagal mengekstrak ZIP (format tidak valid atau rusak)"
    u_zip_slip_check "$U_TMP_EXTRACT"
    chmod 750 -- "$U_TMP_EXTRACT"
    mv -T -- "$U_TMP_EXTRACT" "$dest_dir"
    U_TMP_EXTRACT=""
}

# -y stores symlinks as links instead of following them into whatever
# they point at.
u_compress() {
    local dir="$1" dest_name="$2"; shift 2
    cd -- "$dir"
    zip -r -q -y "./${dest_name}" -- "$@"
}

u_copy_or_move() {
    local mode="$1" src="$2" dest="$3"
    mkdir -p -- "$(dirname -- "$dest")"
    if [[ "$mode" == "copy" ]]; then
        cp -a -T -- "$src" "$dest"
    else
        mv -T -- "$src" "$dest"
    fi
}

# Cross-owner copy (website <-> Node.js app): the source side archives as
# its owner, the destination side extracts as ITS owner.
u_tar_out() {
    local src="$1"
    tar -C "$(dirname -- "$src")" -cf - -- "$(basename -- "$src")"
}

u_tar_in() {
    local dest="$1" member="$2" parent
    parent=$(dirname -- "$dest")
    mkdir -p -- "$parent"
    # Global (bukan local): trap EXIT jalan setelah fungsi selesai, saat
    # variabel local sudah hilang.
    U_TAR_TMP=$(mktemp -d -p "$parent" .fm-copy.XXXXXX)
    trap 'rm -rf -- "${U_TAR_TMP:-}"' EXIT
    tar -C "$U_TAR_TMP" -xf - --no-same-owner
    [[ -e "${U_TAR_TMP}/${member}" || -L "${U_TAR_TMP}/${member}" ]] || ufail "Salinan tidak lengkap"
    mv -T -- "${U_TAR_TMP}/${member}" "$dest"
}

u_trash_list() {
    local trash_dir="$1" entry entry_base origpath mtime size type
    [[ -d "$trash_dir" ]] || return 0
    shopt -s nullglob
    for entry in "$trash_dir"/*; do
        case "$entry" in *.origpath) continue ;; esac
        entry_base=$(basename -- "$entry")
        origpath=""
        [[ -f "${entry}.origpath" && ! -L "${entry}.origpath" ]] && origpath=$(cat -- "${entry}.origpath" 2>/dev/null)
        mtime=$(stat -c '%Y' -- "$entry" 2>/dev/null || echo 0)
        size=$(stat -c '%s' -- "$entry" 2>/dev/null || echo 0)
        type="f"
        [[ -d "$entry" ]] && type="d"
        printf '%s\t%s\t%s\t%s\t%s\0' "$type" "$size" "$mtime" "$entry_base" "$origpath"
    done
}

u_trash_restore() {
    local target="$1" dest="$2" sidecar="$3"
    mkdir -p -- "$(dirname -- "$dest")"
    mv -T -- "$target" "$dest"
    rm -f -- "$sidecar"
}

u_trash_empty() {
    local trash_dir="$1"
    [[ -d "$trash_dir" ]] || return 0
    find "$trash_dir" -mindepth 1 -delete
}

# "www"/"nodeapps" are root-browse scopes (Explorer-style: no specific
# website/app needs to be picked first, "name" is ignored) - used by the
# two "Jelajahi semua" entries in the File Manager picker.
fm_is_root_scope() {
    [[ "$1" == "www" || "$1" == "nodeapps" ]]
}

# fm_resolve_base <scope> <name> -> prints absolute (realpath-canonicalized)
# base directory, verified to exist and be confined under the scope's fixed
# root. Returns the realpath'd form (not the raw concatenation) so that
# later exact-match comparisons (e.g. "is target == base") are comparing
# like with like.
fm_resolve_base() {
    local scope="$1" name="$2" dir="" resolved=""
    case "$scope" in
        website)
            require_match "$name" "$RE_DOMAIN" "domain"
            dir="${WWW_BASE}/${name}"
            resolved=$(require_path_within "$dir" "$WWW_BASE")
            ;;
        nodeapp)
            require_match "$name" "$RE_APPNAME" "appname"
            dir="${NODEAPPS_BASE}/${name}"
            resolved=$(require_path_within "$dir" "$NODEAPPS_BASE")
            ;;
        www)
            # Root-browse scope: base IS WWW_BASE itself, "name" ignored.
            resolved=$(realpath -m -- "$WWW_BASE")
            ;;
        nodeapps)
            resolved=$(realpath -m -- "$NODEAPPS_BASE")
            ;;
        *)
            fail "Scope tidak dikenal: $scope"
            ;;
    esac
    [[ -d "$resolved" ]] || fail "Direktori scope tidak ditemukan: $resolved"
    printf '%s' "$resolved"
}

# fm_resolve_target <scope> <name> <relpath> -> prints absolute resolved
# target path, guaranteed confined under the scope's base dir (does NOT
# require the target to already exist - safe for mkdir/write of new paths).
# Empty relpath means "the scope root itself" - handled as a direct
# short-circuit because require_path_within() only accepts paths STRICTLY
# nested under base (base itself does not match "$base/*"), so calling it
# with target==base would incorrectly fail even though base was already
# validated by fm_resolve_base() above.
fm_resolve_target() {
    local scope="$1" name="$2" relpath="$3" base=""
    require_match "$scope" "$RE_FM_SCOPE" "scope"
    fm_require_safe_relpath "$relpath" "path"
    base=$(fm_resolve_base "$scope" "$name")
    if [[ -z "$relpath" ]]; then
        printf '%s' "$base"
        return 0
    fi
    require_path_within "${base}/${relpath}" "$base"
}

op_files_list() {
    local scope="$1" name="$2" relpath="${3:-}"
    local target
    target=$(fm_resolve_target "$scope" "$name" "$relpath")
    [[ -d "$target" ]] || fail "Direktori tidak ditemukan: $relpath"
    # NUL-terminated (\0), NOT newline - a filename legally containing a
    # literal \n byte could otherwise make ONE find record look like TWO
    # rows once explode()'d in PHP. .trash is Recycle Bin storage (see
    # op_files_delete) - never shown in normal listings.
    run_as_user "$(fm_user_for_scope "$scope")" \
        find "$target" -mindepth 1 -maxdepth 1 -not -name '.trash' -printf '%y\t%s\t%T@\t%m\t%f\0' 2>/dev/null
}

op_files_read() {
    local scope="$1" name="$2" relpath="$3"
    [[ -n "$relpath" ]] || fail "Path file wajib diisi"
    local target user
    target=$(fm_resolve_target "$scope" "$name" "$relpath")
    user=$(fm_user_for_scope "$scope")
    [[ -f "$target" ]] || fail "File tidak ditemukan: $relpath"
    local size
    size=$(run_as_user "$user" stat -c%s -- "$target" 2>/dev/null || echo 0)
    [[ "$size" -le "$FM_MAX_READ_BYTES" ]] || fail "File terlalu besar untuk dibuka lewat File Manager (${size} bytes)"
    run_as_user "$user" cat -- "$target"
}

op_files_write() {
    local scope="$1" name="$2" relpath="$3"
    [[ -n "$relpath" ]] || fail "Path file wajib diisi"
    local target base
    target=$(fm_resolve_target "$scope" "$name" "$relpath")
    base=$(fm_resolve_base "$scope" "$name")
    [[ "$target" == "$base" ]] && fail "Path file tidak valid"
    fm_refuse_top_level "$scope" "$relpath" "membuat file"
    run_fn_as "$(fm_user_for_scope "$scope")" u_write_file "$target"
    fm_reapply_terminal_acl "$target"
    echo "OK: written $relpath"
}

op_files_mkdir() {
    local scope="$1" name="$2" relpath="$3"
    [[ -n "$relpath" ]] || fail "Nama folder wajib diisi"
    local target
    target=$(fm_resolve_target "$scope" "$name" "$relpath")
    fm_refuse_top_level "$scope" "$relpath" "membuat folder"
    run_as_user "$(fm_user_for_scope "$scope")" mkdir -p -- "$target"
    fm_reapply_terminal_acl "$target"
    echo "OK: mkdir $relpath"
}

fm_encode_trash_name() {
    printf '%s' "$1" | tr '/' '__'
}

# Soft-delete: moves into a hidden ${base}/.trash/ (Recycle Bin) instead of
# rm -rf, restorable via op_files_trash_restore. Deleting something that's
# ALREADY inside .trash (relpath starts with ".trash") means "permanently
# empty this one item" instead - that's how op_files_trash_delete reuses
# this same function rather than duplicating the rm -rf logic.
op_files_delete() {
    local scope="$1" name="$2" relpath="$3" orphan_confirmed="${4:-}"
    [[ -n "$relpath" ]] || fail "Refusing to delete scope root"
    if fm_is_root_scope "$scope" && [[ "$relpath" != */* ]] && [[ "$orphan_confirmed" != "orphan-confirmed" ]]; then
        fail "Tidak bisa menghapus folder website/aplikasi lewat mode 'Jelajahi semua' - gunakan menu Hapus Website/Aplikasi supaya database & konfigurasi ikut dibersihkan"
    fi
    local target base user
    target=$(fm_resolve_target "$scope" "$name" "$relpath")
    base=$(fm_resolve_base "$scope" "$name")
    user=$(fm_user_for_scope "$scope")
    [[ "$target" == "$base" ]] && fail "Refusing to delete scope root"
    [[ -e "$target" || -L "$target" ]] || fail "Target tidak ditemukan: $relpath"

    case "$relpath" in
        .trash|.trash/*)
            run_as_user "$user" rm -rf -- "$target"
            echo "OK: permanently deleted $relpath"
            return 0
            ;;
    esac
    fm_refuse_top_level "$scope" "$relpath" "menghapus folder"

    local trash_name
    trash_name="$(date +%Y%m%d%H%M%S%N)_$$_$(fm_encode_trash_name "$relpath")"
    # Mode "Jelajahi semua" (/var/www milik root): .trash dibuat sekali
    # sebagai folder kosong milik www-data, sisanya tetap sebagai user itu.
    ensure_site_root_dir "${base}/.trash" "$user"
    run_fn_as "$user" u_trash_item "${base}/.trash" "$target" "$trash_name" "$relpath"
    echo "OK: moved to trash: $relpath"
}

op_files_rename() {
    local scope="$1" name="$2" relpath="$3" newbasename="$4" orphan_confirmed="${5:-}"
    [[ -n "$relpath" ]] || fail "Path sumber wajib diisi"
    fm_require_basename "$newbasename" "nama baru"
    if fm_is_root_scope "$scope" && [[ "$relpath" != */* ]] && [[ "$orphan_confirmed" != "orphan-confirmed" ]]; then
        fail "Tidak bisa mengganti nama folder website/aplikasi lewat mode 'Jelajahi semua' - itu akan memutus koneksi ke domain/PM2 yang sudah terdaftar"
    fi
    fm_refuse_top_level "$scope" "$relpath" "mengganti nama folder"
    local target base
    target=$(fm_resolve_target "$scope" "$name" "$relpath")
    [[ -e "$target" || -L "$target" ]] || fail "Target tidak ditemukan: $relpath"
    base=$(fm_resolve_base "$scope" "$name")
    [[ "$target" == "$base" ]] && fail "Refusing to rename scope root"

    local parent dest
    parent=$(dirname "$target")
    dest="${parent}/${newbasename}"
    require_path_within "$dest" "$base" >/dev/null
    [[ -e "$dest" || -L "$dest" ]] && fail "Sudah ada file/folder dengan nama itu"
    run_as_user "$(fm_user_for_scope "$scope")" mv -T -- "$target" "$dest"
    fm_reapply_terminal_acl "$dest"
    echo "OK: renamed to $newbasename"
}

op_files_extract_zip() {
    local scope="$1" name="$2" relpath="${3:-}"
    require_match "$scope" "$RE_FM_SCOPE" "scope"
    fm_require_safe_relpath "$relpath" "path"
    local base target_dir
    base=$(fm_resolve_base "$scope" "$name")
    target_dir="$base"
    if [[ -n "$relpath" ]]; then
        target_dir=$(require_path_within "${base}/${relpath}" "$base")
    fi
    [[ "$target_dir" == "$WWW_BASE" ]] && fail "Tidak bisa mengekstrak langsung ke ${WWW_BASE} (folder milik root) - pilih folder website-nya"
    local default_sha
    default_sha=$(website_default_index_html | sha256sum | cut -d' ' -f1)
    run_fn_as "$(fm_user_for_scope "$scope")" u_extract_zip_stdin "$target_dir" "$default_sha"
    fm_reapply_terminal_acl "$target_dir"
    echo "OK: extracted zip to ${relpath:-/}"
}

# Extracts a .zip file ALREADY on disk (right-click "Extract" in File
# Manager) into a new sibling folder named after the archive (basename
# minus its extension) - as opposed to op_files_extract_zip above, which
# extracts a freshly-uploaded archive that never touches disk as a .zip
# itself. Same zip-slip guard (extract to a scratch dir, verify every
# entry stays confined, THEN move into place) as op_files_extract_zip.
op_files_extract() {
    local scope="$1" name="$2" relpath="$3"
    require_match "$scope" "$RE_FM_SCOPE" "scope"
    [[ -n "$relpath" ]] || fail "Path file ZIP wajib diisi"
    fm_refuse_top_level "$scope" "$relpath" "mengekstrak"
    local target
    target=$(fm_resolve_target "$scope" "$name" "$relpath")
    [[ -f "$target" ]] || fail "File ZIP tidak ditemukan: $relpath"

    local parent base_no_ext dest_dir
    parent=$(dirname "$target")
    base_no_ext=$(basename -- "$target")
    base_no_ext="${base_no_ext%.*}"
    [[ -n "$base_no_ext" ]] || fail "Nama file ZIP tidak valid"
    dest_dir="${parent}/${base_no_ext}"
    [[ -e "$dest_dir" || -L "$dest_dir" ]] && fail "Sudah ada file/folder bernama '${base_no_ext}' di tujuan - ganti nama salah satunya dulu"

    run_fn_as "$(fm_user_for_scope "$scope")" u_extract_zip_file "$target" "$dest_dir"
    fm_reapply_terminal_acl "$dest_dir"
    echo "OK: extracted $relpath -> ${base_no_ext}/"
}

# Creates a new .zip from one or more existing files/folders in the same
# directory (multi-select "Compress" in File Manager). Items are bare
# basenames (fm_require_basename rejects '/', so no traversal possible),
# resolved and confinement-checked individually via fm_resolve_target
# before being handed to `zip` - `zip` does not follow symlinks into
# targets outside the selection by default (no -y), storing them as
# symlink entries instead, so it can't be used to smuggle content from
# outside the confined tree into the archive.
op_files_compress() {
    local scope="$1" name="$2" relpath="$3" dest_name="$4"
    shift 4
    require_match "$scope" "$RE_FM_SCOPE" "scope"
    fm_require_basename "$dest_name" "nama ZIP"
    case "$dest_name" in
        *.zip) ;;
        *) dest_name="${dest_name}.zip" ;;
    esac
    [[ $# -ge 1 ]] || fail "Tidak ada item dipilih untuk dikompres"
    [[ $# -le 100 ]] || fail "Maksimal 100 item per kompres"

    local target_dir
    target_dir=$(fm_resolve_target "$scope" "$name" "$relpath")
    [[ -d "$target_dir" ]] || fail "Direktori tidak ditemukan: $relpath"
    [[ "$target_dir" == "$WWW_BASE" ]] && fail "Tidak bisa membuat ZIP langsung di ${WWW_BASE} (folder milik root) - buka folder website-nya"

    local dest_zip="${target_dir}/${dest_name}"
    [[ -e "$dest_zip" || -L "$dest_zip" ]] && fail "Sudah ada file bernama '${dest_name}' di tujuan - ganti nama dulu"

    local item
    for item in "$@"; do
        fm_require_basename "$item" "item"
        require_path_within "${target_dir}/${item}" "$target_dir" >/dev/null
        [[ -e "${target_dir}/${item}" || -L "${target_dir}/${item}" ]] || fail "Item tidak ditemukan: $item"
    done

    # "./" prefix: a dest_name starting with '-' can't be read as a zip
    # option (Info-ZIP refuses `--` before the archive name).
    run_fn_as "$(fm_user_for_scope "$scope")" u_compress "$target_dir" "$dest_name" "$@"
    [[ -f "$dest_zip" ]] || fail "Gagal membuat ZIP"
    fm_reapply_terminal_acl "$dest_zip"
    echo "OK: compressed $# item(s) -> $dest_name"
}

# Normalizes a File Manager scope to its "family" (website vs nodeapp) -
# www/nodeapps (root-browse) are just variants of the same family as
# website/nodeapp. Used to gate cross-scope copy/move below: every
# website is www-data:www-data regardless of domain, every node app is
# nodeapps:nodeapps regardless of name (no per-site/per-tenant Unix user
# isolation exists anywhere in this codebase) - so copying/moving between
# two DIFFERENT websites (or two different node apps) never crosses a
# Unix ownership boundary, only website<->nodeapp would.
fm_scope_family() {
    case "$1" in
        website|www)      printf 'website' ;;
        nodeapp|nodeapps) printf 'nodeapp' ;;
        *) fail "Scope tidak dikenal: $1" ;;
    esac
}

# First free name in <dir> for a pasted item whose name is taken:
# "laporan.pdf" -> "laporan_1.pdf", "laporan_2.pdf", ...; double
# extensions stay together ("arsip.tar.gz" -> "arsip_1.tar.gz"). Folders
# and dotfiles without a further dot get the suffix at the end
# (".env" -> ".env_1", "assets" -> "assets_1").
fm_unique_name() {
    local dir="$1" name="$2" kind="$3" stem ext="" i candidate
    stem="$name"
    if [[ "$kind" != "dir" ]]; then
        local lower="${name,,}" e
        for e in .tar.gz .tar.bz2 .tar.xz .tar.zst .tar.lz .tar.lzma; do
            if [[ "$lower" == *?"$e" ]]; then
                ext="${name: -${#e}}"; stem="${name:0:${#name}-${#e}}"
                break
            fi
        done
        if [[ -z "$ext" ]]; then
            local body="$name" lead=""
            if [[ "$name" == .* ]]; then lead="."; body="${name:1}"; fi
            if [[ "$body" == *.* && "${body##*.}" != "" && "${body%.*}" != "" ]]; then
                ext=".${body##*.}"; stem="${lead}${body%.*}"
            fi
        fi
    fi
    for ((i = 1; i <= 9999; i++)); do
        candidate="${stem}_${i}${ext}"
        (( ${#candidate} <= 255 )) || fail "Nama hasil duplikat terlalu panjang: ${candidate}"
        if [[ ! -e "${dir}/${candidate}" && ! -L "${dir}/${candidate}" ]]; then
            printf '%s' "$candidate"
            return 0
        fi
    done
    fail "Tidak ada nama duplikat yang tersedia untuk ${name}"
}

_fm_copy_or_move() {
    local mode="$1" src_scope="$2" src_name="$3" src_relpath="$4" dest_scope="$5" dest_name="$6" dest_relpath="$7" orphan_confirmed="${8:-}"

    require_match "$src_scope" "$RE_FM_SCOPE" "src scope"
    require_match "$dest_scope" "$RE_FM_SCOPE" "dest scope"
    [[ -n "$src_relpath" ]] || fail "Path sumber wajib diisi"
    [[ -n "$dest_relpath" ]] || fail "Path tujuan wajib diisi"

    # Website <-> Node.js App is allowed: the destination side always runs
    # as the destination's own owner (see u_tar_in), so nothing ends up
    # owned by the wrong user.
    local src_user dest_user
    src_user=$(fm_user_for_scope "$src_scope")
    dest_user=$(fm_user_for_scope "$dest_scope")

    if fm_is_root_scope "$src_scope" && [[ "$src_relpath" != */* ]] && [[ "$orphan_confirmed" != "orphan-confirmed" ]]; then
        fail "Tidak bisa memindahkan/menyalin folder website/aplikasi lewat mode 'Jelajahi semua' - gunakan menu Hapus/Kelola Website/Aplikasi"
    fi
    [[ "$mode" == "move" ]] && fm_refuse_top_level "$src_scope" "$src_relpath" "memindahkan folder"
    fm_refuse_top_level "$dest_scope" "$dest_relpath" "menempel"
    case "$src_relpath" in
        .trash|.trash/*) fail "Tidak bisa menyalin/memindahkan isi Recycle Bin" ;;
    esac

    local src_target src_base
    src_target=$(fm_resolve_target "$src_scope" "$src_name" "$src_relpath")
    src_base=$(fm_resolve_base "$src_scope" "$src_name")
    [[ "$src_target" == "$src_base" ]] && fail "Tidak bisa memindahkan/menyalin folder utama"
    [[ -e "$src_target" || -L "$src_target" ]] || fail "Sumber tidak ditemukan: $src_relpath"

    local dest_target
    dest_target=$(fm_resolve_target "$dest_scope" "$dest_name" "$dest_relpath")
    if [[ -e "$dest_target" || -L "$dest_target" ]]; then
        # Cut + paste back into the very same folder: nothing to do.
        if [[ "$mode" == "move" && "$src_target" == "$dest_target" ]]; then
            echo "FINAL=${dest_relpath}"
            echo "OK: ${mode} $src_relpath -> $dest_relpath (tidak berubah)"
            return 0
        fi
        # Name taken -> paste as a duplicate: name_1.ext, name_2.ext, ...
        local unique_name
        unique_name=$(fm_unique_name "$(dirname "$dest_target")" "$(basename "$dest_target")" "$([[ -d "$src_target" && ! -L "$src_target" ]] && echo dir || echo file)")
        if [[ "$dest_relpath" == */* ]]; then
            dest_relpath="${dest_relpath%/*}/${unique_name}"
        else
            dest_relpath="$unique_name"
        fi
        dest_target=$(fm_resolve_target "$dest_scope" "$dest_name" "$dest_relpath")
    fi

    # Refuse a self-referential copy/move (dest nested inside src).
    local src_target_slash="${src_target}/"
    case "${dest_target}/" in
        "$src_target_slash"*) fail "Tujuan tidak boleh berada di dalam sumber itu sendiri" ;;
    esac

    if [[ "$src_user" == "$dest_user" ]]; then
        run_fn_as "$src_user" u_copy_or_move "$mode" "$src_target" "$dest_target"
    else
        run_fn_as "$src_user" u_tar_out "$src_target" \
            | run_fn_as "$dest_user" u_tar_in "$dest_target" "$(basename -- "$src_target")"
        if [[ "$mode" == "move" ]]; then
            run_as_user "$src_user" rm -rf -- "$src_target"
        fi
    fi

    fm_reapply_terminal_acl "$dest_target"
    echo "FINAL=${dest_relpath}"
    echo "OK: ${mode} $src_relpath -> $dest_relpath"
}

op_files_copy() { _fm_copy_or_move "copy" "$@"; }
op_files_move() { _fm_copy_or_move "move" "$@"; }

RE_CHMOD_MODE='^[0-7][0-7][0-7]$'

# Mode must be EXACTLY 3 octal digits - this structurally rejects a 4th
# digit (setuid/setgid/sticky bit) via the regex itself, not just "not
# offered in the UI". The last digit (other/world) may not have the
# write bit set (2/3/6/7 rejected) - owner and group here are ALWAYS the
# shared service account (www-data or nodeapps, never a per-site user),
# so restricting those digits wouldn't add any real isolation; "other" is
# the one class that genuinely includes a different principal (another
# site/app's owner if ever isolated, or unrelated system processes).
op_files_chmod() {
    local scope="$1" name="$2" relpath="$3" mode="$4" orphan_confirmed="${5:-}"
    require_match "$mode" "$RE_CHMOD_MODE" "mode"
    case "${mode: -1}" in
        2|3|6|7) fail "Mode tidak diizinkan: 'other' (dunia) tidak boleh punya izin tulis" ;;
    esac
    [[ -n "$relpath" ]] || fail "Path wajib diisi"
    if fm_is_root_scope "$scope" && [[ "$relpath" != */* ]] && [[ "$orphan_confirmed" != "orphan-confirmed" ]]; then
        fail "Tidak bisa mengubah izin folder website/aplikasi lewat mode 'Jelajahi semua'"
    fi
    local target base
    target=$(fm_resolve_target "$scope" "$name" "$relpath")
    base=$(fm_resolve_base "$scope" "$name")
    [[ "$target" == "$base" ]] && fail "Tidak bisa mengubah izin folder utama"
    [[ -e "$target" ]] || fail "Target tidak ditemukan: $relpath"
    [[ -L "$target" ]] && fail "Tidak bisa mengubah izin symlink"
    run_as_user "$(fm_user_for_scope "$scope")" chmod "$mode" -- "$target"
    echo "OK: chmod $mode $relpath"
}

FM_SEARCH_TIMEOUT_SECONDS=20
FM_SEARCH_MAX_RESULTS=500

op_files_search() {
    local scope="$1" name="$2" query="$3"
    require_match "$scope" "$RE_FM_SCOPE" "scope"
    [[ -n "$query" ]] || fail "Kata kunci pencarian wajib diisi"
    [[ ${#query} -le 200 ]] || fail "Kata kunci terlalu panjang"
    local base
    base=$(fm_resolve_base "$scope" "$name")

    # Escapes find's own glob metacharacters so the query is a literal
    # substring match (correctness, not a security boundary).
    local escaped
    escaped=$(printf '%s' "$query" | sed 's/[]*?[]/\\&/g')

    run_as_user "$(fm_user_for_scope "$scope")" timeout "$FM_SEARCH_TIMEOUT_SECONDS" find "$base" -mindepth 1 \
        -not -path "${base}/.trash" -not -path "${base}/.trash/*" \
        -iname "*${escaped}*" \
        -printf '%y\t%s\t%T@\t%P\0' 2>/dev/null \
        | head -z -n "$FM_SEARCH_MAX_RESULTS"
}

# ---------------------------------------------------------------------------
# Recycle Bin - .trash/ lives INSIDE each scope's own base directory (see
# op_files_delete), never a centralized location, so it never crosses the
# Unix ownership boundary the rest of File Manager already respects.
# ---------------------------------------------------------------------------
op_files_trash_list() {
    local scope="$1" name="$2"
    local base
    base=$(fm_resolve_base "$scope" "$name")
    run_fn_as "$(fm_user_for_scope "$scope")" u_trash_list "${base}/.trash"
}

op_files_trash_restore() {
    local scope="$1" name="$2" trash_entry="$3"
    fm_require_basename "$trash_entry" "trash entry"
    local base trash_dir target sidecar origpath dest user
    base=$(fm_resolve_base "$scope" "$name")
    user=$(fm_user_for_scope "$scope")
    trash_dir="${base}/.trash"
    target="${trash_dir}/${trash_entry}"
    sidecar="${target}.origpath"
    [[ -e "$target" || -L "$target" ]] || fail "Item trash tidak ditemukan: $trash_entry"
    [[ -f "$sidecar" ]] || fail "Info lokasi asal tidak ditemukan untuk: $trash_entry"
    origpath=$(run_as_user "$user" cat -- "$sidecar")
    fm_require_safe_relpath "$origpath" "lokasi asal"
    # realpath-based containment, not just a string check - closes off
    # traversal/symlink escape even from a crafted sidecar file.
    dest=$(require_path_within "${base}/${origpath}" "$base")
    [[ -e "$dest" || -L "$dest" ]] && fail "Sudah ada item di lokasi asal ($origpath) - pindahkan/hapus dulu yang ada, baru restore"
    fm_refuse_top_level "$scope" "$origpath" "memulihkan folder"
    run_fn_as "$user" u_trash_restore "$target" "$dest" "$sidecar"
    fm_reapply_terminal_acl "$dest"
    echo "OK: restored $trash_entry -> $origpath"
}

op_files_trash_delete() {
    local scope="$1" name="$2" trash_entry="$3"
    fm_require_basename "$trash_entry" "trash entry"
    local base target
    base=$(fm_resolve_base "$scope" "$name")
    target="${base}/.trash/${trash_entry}"
    [[ -e "$target" || -L "$target" ]] || fail "Item trash tidak ditemukan: $trash_entry"
    run_as_user "$(fm_user_for_scope "$scope")" rm -rf -- "$target" "${target}.origpath"
    echo "OK: permanently deleted $trash_entry"
}

op_files_trash_empty() {
    local scope="$1" name="$2"
    local base
    base=$(fm_resolve_base "$scope" "$name")
    run_fn_as "$(fm_user_for_scope "$scope")" u_trash_empty "${base}/.trash"
    echo "OK: trash emptied"
}

# ---------------------------------------------------------------------------
# File backup / restore (tar) for website document roots and Node.js apps -
# needed because 'panel' cannot read files owned by www-data/nodeapps.
# ---------------------------------------------------------------------------
op_backup_tar_website() {
    local domain="$1" outfile="$2"
    require_match "$domain" "$RE_DOMAIN" "domain"
    require_path_within "$outfile" "$BACKUP_BASE" >/dev/null
    local src="${WWW_BASE}/${domain}"
    [[ -d "$src" && ! -L "$src" ]] || fail "Direktori website tidak ditemukan: $src"
    backup_tar_as www-data "$WWW_BASE" "$domain" "$outfile"
    echo "OK: backup ${domain} -> ${outfile}"
}

op_backup_tar_nodeapp() {
    local app="$1" outfile="$2"
    require_match "$app" "$RE_APPNAME" "appname"
    require_path_within "$outfile" "$BACKUP_BASE" >/dev/null
    local src="${NODEAPPS_BASE}/${app}"
    [[ -d "$src" && ! -L "$src" ]] || fail "Direktori aplikasi tidak ditemukan: $src"
    backup_tar_as nodeapps "$NODEAPPS_BASE" "$app" "$outfile"
    echo "OK: backup ${app} -> ${outfile}"
}

# The site is READ by its owner (tar streams to stdout) and the archive is
# WRITTEN by 'panel' into its own backup folder - root touches neither.
# Recycle Bin contents are excluded (see op_files_delete).
backup_tar_as() {
    local user="$1" base="$2" name="$3" outfile="$4"
    run_as_user panel mkdir -p -- "$(dirname "$outfile")"
    run_as_user "$user" tar -czf - --exclude="${name}/.trash" -C "$base" -- "$name" \
        | run_as_user panel sh -c 'umask 027; t=$(mktemp -p "$(dirname -- "$1")" .backup.XXXXXX) || exit 1; if cat > "$t"; then chmod 640 -- "$t" && mv -f -- "$t" "$1"; else rm -f -- "$t"; exit 1; fi' sh "$outfile" \
        || fail "Gagal membuat arsip ${name}"
}

op_restore_tar_website() {
    local infile="$1" domain="$2"
    require_match "$domain" "$RE_DOMAIN" "domain"
    infile=$(require_path_within "$infile" "$BACKUP_BASE")
    [[ -f "$infile" ]] || fail "File backup tidak ditemukan: $infile"
    restore_tar_as www-data "$WWW_BASE" "$domain" "$infile"
    echo "OK: restore ${domain} <- ${infile}"
}

op_restore_tar_nodeapp() {
    local infile="$1" app="$2"
    require_match "$app" "$RE_APPNAME" "appname"
    infile=$(require_path_within "$infile" "$BACKUP_BASE")
    [[ -f "$infile" ]] || fail "File backup tidak ditemukan: $infile"
    restore_tar_as nodeapps "$NODEAPPS_BASE" "$app" "$infile"
    echo "OK: restore ${app} <- ${infile}"
}

# Extracts ONLY the "<name>/..." members of the archive (a tampered backup
# can't reach another site), as the site's owner (no root-owned or
# setuid files, no writes outside what that user may write).
restore_tar_as() {
    local user="$1" base="$2" name="$3" infile="$4"
    ensure_site_root_dir "${base}/${name}" "$user"
    run_as_user panel cat -- "$infile" \
        | run_as_user "$user" tar -xzf - -C "$base" --no-same-owner --no-same-permissions -- "$name" \
        || fail "Gagal memulihkan ${name} dari ${infile}"
    fm_reapply_terminal_acl "${base}/${name}"
}

# Mirrors an already-completed local backup to S3-compatible remote
# storage (AWS S3, or Backblaze B2 via its own --endpoint-url - same API,
# one code path). $filename is a bare basename re-derived against
# BACKUP_BASE (never a raw path from the caller, same rule every other op
# in this file follows) - credentials arrive over stdin as JSON, never
# argv, so they never show up in `ps` output; they're only ever exported
# as env vars for the single `aws` subprocess call below, not written to
# disk or logged anywhere.
# ---------------------------------------------------------------------------
# Cloud backup targets. Every aws / rclone call runs as the 'panel' user
# (owner of storage/backups), never root. Config (with secrets) always comes
# from stdin as JSON, never argv.
# ---------------------------------------------------------------------------

# Object key / Drive path of a backup in the cloud: relative, no "..".
RE_CLOUD_KEY='^[A-Za-z0-9._-][A-Za-z0-9._/-]{0,511}$'

require_cloud_key() {
    require_match "$1" "$RE_CLOUD_KEY" "cloud key"
    case "/$1/" in */../*|*/./*|*//*) fail "Cloud key tidak valid: $1" ;; esac
}

# Reads the S3 config JSON (stdin) into the S3_* globals. Backblaze B2: the
# signing region MUST be the one in the endpoint (s3.<region>.backblazeb2.com,
# e.g. eu-central-003) - a shorter "eu-central" typed in the form made every
# request fail its signature check, so it's taken from a B2 endpoint.
s3_load_config() {
    command -v jq >/dev/null 2>&1 || fail "jq tidak ditemukan di server"
    local f
    f=$(mktemp)
    cat > "$f"
    [[ -s "$f" ]] || { rm -f "$f"; fail "Konfigurasi cloud storage kosong"; }
    S3_ENDPOINT=$(jq -r '.endpoint // empty' "$f")
    S3_REGION=$(jq -r '.region // empty' "$f")
    S3_BUCKET=$(jq -r '.bucket // empty' "$f")
    S3_PREFIX=$(jq -r '.prefix // empty' "$f")
    S3_ACCESS_KEY=$(jq -r '.access_key // empty' "$f")
    S3_SECRET_KEY=$(jq -r '.secret_key // empty' "$f")
    rm -f "$f"
    [[ -n "$S3_BUCKET" ]] || fail "Bucket belum dikonfigurasi"
    [[ "$S3_BUCKET" =~ ^[a-zA-Z0-9._-]{1,255}$ ]] || fail "Nama bucket tidak valid"
    [[ -n "$S3_ACCESS_KEY" && -n "$S3_SECRET_KEY" ]] || fail "Access key/secret key belum dikonfigurasi"
    [[ -z "$S3_PREFIX" || "$S3_PREFIX" =~ ^[a-zA-Z0-9._/-]{1,200}$ ]] || fail "Path prefix tidak valid"
    if [[ "$S3_ENDPOINT" =~ ^https?://s3\.([a-z0-9-]+)\.backblazeb2\.com/?$ ]]; then
        S3_REGION="${BASH_REMATCH[1]}"
    fi
    [[ -n "$S3_REGION" ]] || S3_REGION="us-east-1"
    [[ "$S3_REGION" =~ ^[a-z0-9-]{1,64}$ ]] || fail "Region tidak valid: ${S3_REGION}"
}

# aws s3 <args...> as 'panel'. The two checksum settings switch off AWS CLI
# v2's newer default integrity headers, which S3-compatible services such
# as Backblaze B2 reject; plain AWS S3 works the same either way.
s3_aws_as_panel() {
    local what="$1"; shift
    local out
    command -v aws >/dev/null 2>&1 || fail "AWS CLI tidak ditemukan di server - jalankan ulang 'sudo bash update.sh'"
    local -a args=(s3 "$@" --only-show-errors --region "$S3_REGION")
    [[ -n "$S3_ENDPOINT" ]] && args+=(--endpoint-url "$S3_ENDPOINT")
    if ! out=$(run_as_user panel env \
        AWS_ACCESS_KEY_ID="$S3_ACCESS_KEY" AWS_SECRET_ACCESS_KEY="$S3_SECRET_KEY" \
        AWS_REQUEST_CHECKSUM_CALCULATION=when_required AWS_RESPONSE_CHECKSUM_VALIDATION=when_required \
        AWS_EC2_METADATA_DISABLED=true AWS_PAGER="" \
        aws "${args[@]}" 2>&1); then
        fail "${what} gagal: ${out:-tanpa pesan dari aws} (bucket ${S3_BUCKET}, region ${S3_REGION}${S3_ENDPOINT:+, endpoint ${S3_ENDPOINT}})"
    fi
}

# Path of an existing local backup file by bare filename.
backup_local_file() {
    local filename="$1" p
    require_match "$filename" '^[a-zA-Z0-9._-]{1,255}$' "filename"
    p=$(require_path_within "${BACKUP_BASE}/${filename}" "$BACKUP_BASE")
    printf '%s' "$p"
}

op_backup_upload_s3() {
    local filename="$1" local_path
    local_path=$(backup_local_file "$filename")
    [[ -f "$local_path" ]] || fail "Berkas backup tidak ditemukan: ${filename}"
    s3_load_config
    s3_aws_as_panel "Upload S3" cp "$local_path" "s3://${S3_BUCKET}/${S3_PREFIX}${filename}"
    echo "OK: ${filename} diunggah ke s3://${S3_BUCKET}/${S3_PREFIX}${filename}"
}

# Connection test from Settings > Backup: writes a tiny marker object
# (<prefix>.yuuka-panel-test.txt, overwritten on every test) - proves the
# key can actually WRITE to the bucket, not just list it.
op_backup_test_s3() {
    s3_load_config
    local marker rc=0
    marker=$(run_as_user panel mktemp) || fail "Gagal membuat file tes"
    printf 'Yuuka Panel - tes koneksi backup %s\n' "$(date -Iseconds)" | run_as_user panel tee "$marker" >/dev/null
    ( s3_aws_as_panel "Upload S3" cp "$marker" "s3://${S3_BUCKET}/${S3_PREFIX}.yuuka-panel-test.txt" ) || rc=$?
    run_as_user panel rm -f -- "$marker"
    (( rc == 0 )) || exit "$rc"
    echo "OK: tes berhasil - s3://${S3_BUCKET}/${S3_PREFIX}.yuuka-panel-test.txt (region ${S3_REGION})"
}

# Fetch a backup that only lives in the cloud back into storage/backups
# (restore / download). Never overwrites an existing local file.
op_backup_download_s3() {
    local filename="$1" key="$2" local_path
    local_path=$(backup_local_file "$filename")
    require_cloud_key "$key"
    [[ -e "$local_path" || -L "$local_path" ]] && fail "Berkas lokal sudah ada: ${filename}"
    s3_load_config
    local tmp
    tmp=$(run_as_user panel mktemp -p "$BACKUP_BASE" ".download.XXXXXX") || fail "Gagal membuat file sementara"
    if ! ( s3_aws_as_panel "Download S3" cp "s3://${S3_BUCKET}/${key}" "$tmp" ); then
        run_as_user panel rm -f -- "$tmp"
        exit 1
    fi
    run_as_user panel chmod 640 -- "$tmp"
    run_as_user panel mv -n -T -- "$tmp" "$local_path" || true
    run_as_user panel rm -f -- "$tmp"
    [[ -f "$local_path" ]] || fail "Gagal menyimpan hasil download: ${filename}"
    echo "OK: ${key} diunduh ke ${filename}"
}

op_backup_delete_s3() {
    local key="$1"
    require_cloud_key "$key"
    s3_load_config
    s3_aws_as_panel "Hapus S3" rm "s3://${S3_BUCKET}/${key}"
    echo "OK: s3://${S3_BUCKET}/${key} dihapus"
}

# Builds a per-call rclone config (owned by panel, 600) from the Drive JSON
# on stdin; path in GDRIVE_CONF. Values with a newline are refused - they
# would inject extra keys into the config file.
gdrive_load_config() {
    command -v rclone >/dev/null 2>&1 || fail "rclone tidak ditemukan di server - jalankan ulang 'sudo bash update.sh'"
    command -v jq >/dev/null 2>&1 || fail "jq tidak ditemukan di server"
    local f
    f=$(mktemp)
    cat > "$f"
    [[ -s "$f" ]] || { rm -f "$f"; fail "Konfigurasi Google Drive kosong"; }
    local token client_id client_secret folder_id v
    token=$(jq -r '.token // empty' "$f")
    client_id=$(jq -r '.client_id // empty' "$f")
    client_secret=$(jq -r '.client_secret // empty' "$f")
    folder_id=$(jq -r '.folder_id // empty' "$f")
    GDRIVE_PREFIX=$(jq -r '.prefix // empty' "$f")
    rm -f "$f"
    [[ -n "$token" ]] || fail "Token Google Drive belum dikonfigurasi"
    for v in "$token" "$client_id" "$client_secret" "$folder_id" "$GDRIVE_PREFIX"; do
        [[ "$v" != *$'\n'* && "$v" != *$'\r'* ]] || fail "Konfigurasi Google Drive tidak valid (mengandung baris baru)"
    done
    GDRIVE_CONF=$(mktemp)
    chmod 600 "$GDRIVE_CONF"
    {
        echo "[gdrive]"
        echo "type = drive"
        echo "token = ${token}"
        [[ -n "$client_id" ]] && echo "client_id = ${client_id}"
        [[ -n "$client_secret" ]] && echo "client_secret = ${client_secret}"
        [[ -n "$folder_id" ]] && echo "root_folder_id = ${folder_id}"
        # Only files rclone itself created/opened, never the whole Drive.
        echo "scope = drive.file"
    } > "$GDRIVE_CONF"
    # rclone may rewrite the config when it refreshes the token.
    chown panel:panel "$GDRIVE_CONF"
}

rclone_as_panel() {
    local what="$1"; shift
    local err rc=0
    err=$(run_as_user panel rclone --config "$GDRIVE_CONF" "$@" 2>&1) || rc=$?
    rm -f "$GDRIVE_CONF"
    (( rc == 0 )) || fail "${what} Google Drive gagal: ${err}"
}

op_backup_upload_gdrive() {
    local filename="$1" local_path
    local_path=$(backup_local_file "$filename")
    [[ -f "$local_path" ]] || fail "Berkas backup tidak ditemukan: ${filename}"
    gdrive_load_config
    rclone_as_panel "Upload ke" copyto "$local_path" "gdrive:${GDRIVE_PREFIX}${filename}"
    echo "OK: ${filename} diunggah ke Google Drive (${GDRIVE_PREFIX}${filename})"
}

op_backup_download_gdrive() {
    local filename="$1" remote="$2" local_path
    local_path=$(backup_local_file "$filename")
    require_cloud_key "$remote"
    [[ -e "$local_path" || -L "$local_path" ]] && fail "Berkas lokal sudah ada: ${filename}"
    gdrive_load_config
    local tmp rc=0
    tmp=$(run_as_user panel mktemp -p "$BACKUP_BASE" ".download.XXXXXX") || { rm -f "$GDRIVE_CONF"; fail "Gagal membuat file sementara"; }
    ( rclone_as_panel "Download dari" copyto "gdrive:${remote}" "$tmp" ) || rc=$?
    rm -f "$GDRIVE_CONF"
    if (( rc != 0 )); then
        run_as_user panel rm -f -- "$tmp"
        exit "$rc"
    fi
    run_as_user panel chmod 640 -- "$tmp"
    run_as_user panel mv -n -T -- "$tmp" "$local_path" || true
    run_as_user panel rm -f -- "$tmp"
    [[ -f "$local_path" ]] || fail "Gagal menyimpan hasil download: ${filename}"
    echo "OK: ${remote} diunduh dari Google Drive ke ${filename}"
}

op_backup_delete_gdrive() {
    local remote="$1"
    require_cloud_key "$remote"
    gdrive_load_config
    rclone_as_panel "Hapus file" deletefile "gdrive:${remote}"
    echo "OK: ${remote} dihapus dari Google Drive"
}

# ---------------------------------------------------------------------------
# Terminal runtime map - which PHP/Node.js version the in-panel Terminal
# uses per project folder (read by /etc/yuuka-panel/terminal/bashrc inside
# the sandbox; /etc is bind-mounted read-only there). stdin: one entry per
# line, "<abs path>\t<php version or empty>\t<node major or empty>".
# Every line is validated; the file is root-owned 644 (data only, never
# executed - the rcfile only compares the path and checks the versions
# against the same patterns again).
# ---------------------------------------------------------------------------
TERMINAL_RUNTIME_MAP="/etc/yuuka-panel/terminal/runtime.map"

op_terminal_runtime_map() {
    local tmp line path php node count=0
    tmp=$(mktemp)
    while IFS= read -r line || [[ -n "$line" ]]; do
        [[ -z "$line" ]] && continue
        (( count < 2000 )) || { rm -f "$tmp"; fail "Terlalu banyak entri runtime"; }
        # Manual split: read with IFS=$'\t' would merge an empty middle
        # column (tab is IFS whitespace).
        [[ "$line" == *$'\t'*$'\t'* ]] || { rm -f "$tmp"; fail "Format entri runtime tidak valid"; }
        path="${line%%$'\t'*}"; line="${line#*$'\t'}"
        php="${line%%$'\t'*}"; node="${line#*$'\t'}"
        [[ "$path" =~ ^/[A-Za-z0-9._@+/-]{1,255}$ ]] || { rm -f "$tmp"; fail "Path runtime tidak valid"; }
        case "/${path}/" in */../*|*/./*) rm -f "$tmp"; fail "Path runtime tidak valid" ;; esac
        case "$path" in
            "${WWW_BASE}"/?*|"${NODEAPPS_BASE}"/?*) ;;
            *) rm -f "$tmp"; fail "Path runtime di luar folder project: $path" ;;
        esac
        [[ -z "$php" || "$php" =~ ^[0-9]{1,2}\.[0-9]{1,2}$ ]] || { rm -f "$tmp"; fail "Versi PHP tidak valid: $php"; }
        [[ -z "$node" || "$node" =~ $RE_NODE_VERSION ]] || { rm -f "$tmp"; fail "Versi Node.js tidak valid: $node"; }
        printf '%s\t%s\t%s\n' "${path%/}" "$php" "$node" >> "$tmp"
        count=$(( count + 1 ))
    done
    # 755 on both levels: panelterm (sandbox) must be able to traverse.
    install -d -m 755 /etc/yuuka-panel "$(dirname "$TERMINAL_RUNTIME_MAP")"
    chmod 644 "$tmp"
    mv -f -- "$tmp" "$TERMINAL_RUNTIME_MAP"
    echo "OK: ${count} entri runtime terminal"
}

# ---------------------------------------------------------------------------
# Cron job files - written as discrete /etc/cron.d/ files (one per job id),
# never by editing a shared crontab in place.
# ---------------------------------------------------------------------------
RE_CRONID='^(panel-[0-9]+|plugin-[a-z0-9][a-z0-9_-]{0,63})$'

op_cron_write() {
    local jobid="$1"
    require_match "$jobid" "$RE_CRONID" "cron job id"
    local target="/etc/cron.d/${jobid}"
    local tmp
    tmp=$(mktemp)
    cat > "$tmp"
    [[ -s "$tmp" ]] || { rm -f "$tmp"; fail "Konten cron kosong"; }
    mv "$tmp" "$target"
    chown root:root "$target"
    chmod 644 "$target"
    echo "OK: cron ${jobid} written"
}

op_cron_delete() {
    local jobid="$1"
    require_match "$jobid" "$RE_CRONID" "cron job id"
    rm -f "/etc/cron.d/${jobid}"
    echo "OK: cron ${jobid} removed"
}

# ---------------------------------------------------------------------------
# Log tail - whitelisted log keys only, mapped internally to fixed paths.
# ---------------------------------------------------------------------------
op_log_tail() {
    local logkey="$1" lines="${2:-200}"
    require_match "$lines" "$RE_LINES" "lines"
    [[ "$lines" -le 2000 ]] || lines=2000

    local path=""
    case "$logkey" in
        nginx-access:*)
            local d="${logkey#nginx-access:}"
            require_match "$d" "$RE_DOMAIN" "domain"
            path="/var/log/nginx/${d}-access.log"
            ;;
        nginx-error:*)
            local d="${logkey#nginx-error:}"
            require_match "$d" "$RE_DOMAIN" "domain"
            path="/var/log/nginx/${d}-error.log"
            ;;
        phpfpm-error:*)
            local v="${logkey#phpfpm-error:}"
            case "$v" in
                7.4|8.0|8.1|8.2|8.3|8.4) ;;
                *) fail "Versi PHP tidak diizinkan: $v" ;;
            esac
            path="/var/log/php${v}-fpm.log"
            ;;
        deployment)
            path="/var/log/yuuka-installer/deployment.log"
            ;;
        self-update)
            path="$SELF_UPDATE_LOG"
            ;;
        runtime-task)
            path="$RUNTIME_TASK_LOG"
            ;;
        *) fail "Log key tidak dikenal: $logkey" ;;
    esac

    [[ -f "$path" ]] || { echo ""; return 0; }
    tail -n "$lines" "$path"
}

op_log_clear() {
    local logkey="$1"
    # Reuse the same whitelist/path resolution as op_log_tail by calling it
    # with 0 lines is not safe (still reads); resolve path again explicitly.
    local path=""
    case "$logkey" in
        nginx-access:*)
            local d="${logkey#nginx-access:}"; require_match "$d" "$RE_DOMAIN" "domain"
            path="/var/log/nginx/${d}-access.log" ;;
        nginx-error:*)
            local d="${logkey#nginx-error:}"; require_match "$d" "$RE_DOMAIN" "domain"
            path="/var/log/nginx/${d}-error.log" ;;
        *) fail "Log key tidak dapat dikosongkan: $logkey" ;;
    esac
    [[ -f "$path" ]] && : > "$path"
    echo "OK: cleared $logkey"
}

# Requests-per-day for a domain's Nginx access log, for the panel's
# Traffic Analysis tab - reads the live log plus whatever Ubuntu's stock
# logrotate for nginx (/etc/logrotate.d/nginx, matches /var/log/nginx/*.log,
# already covers per-site logs since they live in the same directory) has
# rotated so far (.1 uncompressed, .N.gz compressed). Default combined log
# format's date sits inside "[$time_local]" as e.g. "29/Jul/2026:10:15:32
# +0000" - reformatted to YYYY-MM-DD (sortable, unlike the original
# day/Mon/year order) and counted per day. Output: "YYYY-MM-DD<TAB>count",
# chronological.
op_log_traffic_daily() {
    local domain="$1"
    require_match "$domain" "$RE_DOMAIN" "domain"
    local suffix base found=0
    for suffix in "" "-ssl"; do
        base="/var/log/nginx/${domain}${suffix}-access.log"
        if [[ -f "$base" ]] || compgen -G "${base}.*" >/dev/null; then found=1; fi
    done
    # Bedakan "log tidak ada" (salah nama/belum pernah ada request/nginx
    # belum di-reload) dari "log ada tapi memang 0 request".
    (( found )) || fail "Access log Nginx tidak ditemukan: /var/log/nginx/${domain}-access.log (atau -ssl-access.log)"
    {
        local gz
        for suffix in "" "-ssl"; do
            base="/var/log/nginx/${domain}${suffix}-access.log"
            [[ -f "$base" ]] && cat "$base"
            [[ -f "${base}.1" ]] && cat "${base}.1"
            for gz in "${base}".*.gz; do
                [[ -f "$gz" ]] && zcat "$gz"
            done
        done
        # Penting: tanpa ini status grup = status `[[ -f ]]` terakhir (false bila
        # tidak ada file .gz) dan `set -o pipefail` membuat SELURUH op dianggap
        # gagal walau datanya sudah tercetak -> panel menampilkan datanya sebagai
        # pesan error / 0 request.
        true
    } 2>/dev/null | awk '
        {
            # Cari timestamp [dd/Mon/yyyy: di mana pun di baris (bukan
            # hanya "[" pertama - IPv6 "[::1]" juga memakai kurung siku).
            if (!match($0, /\[[0-9][0-9]\/[A-Za-z][A-Za-z][A-Za-z]\/[0-9][0-9][0-9][0-9]:/)) next;
            ts = substr($0, RSTART + 1, 11);
            split(ts, p, "/");
            m["Jan"]="01"; m["Feb"]="02"; m["Mar"]="03"; m["Apr"]="04";
            m["May"]="05"; m["Jun"]="06"; m["Jul"]="07"; m["Aug"]="08";
            m["Sep"]="09"; m["Oct"]="10"; m["Nov"]="11"; m["Dec"]="12";
            if (!(p[2] in m)) next;
            count[p[3] "-" m[p[2]] "-" p[1]]++;
        }
        END { for (k in count) print k "\t" count[k]; }
    ' | sort
}

# ---------------------------------------------------------------------------
# Plugin system - see PLUGIN_DIR comment near the top of this file for the
# trust model. Every op below re-validates slug/script/path containment
# independently of whatever PHP already checked (PluginService) - same
# double-whitelist discipline as every other privileged operation in this
# script, not weakened just because plugins themselves are trusted.
# ---------------------------------------------------------------------------
# Slug is deliberately NOT a caller-supplied argument here - it comes
# from INSIDE the package's own plugin.json (read via the system PHP CLI
# for real JSON parsing, not a regex guess), which isn't knowable until
# after extraction. Extract to a throwaway temp name first, read the
# slug, THEN move into its final PLUGIN_DIR/<slug> home - the two-step
# avoids ever having to guess a destination before the content that
# determines it has actually been inspected.
plugin_prepare_dir() {
    # This script's `umask 027` would otherwise leave a freshly-created
    # PLUGIN_DIR at 750 (root:root) - the unprivileged 'panel' user
    # (PHP-FPM) couldn't even traverse INTO it to reach an individual
    # plugin's own 755 directory, regardless of that directory's own
    # permissions (every ancestor in the path needs execute/traverse
    # access too, not just the final target).
    mkdir -p "$PLUGIN_DIR"
    chmod 755 "$PLUGIN_DIR"
}

plugin_read_slug() {
    local manifest="$1"
    php -r '
        $d = json_decode(file_get_contents($argv[1]), true);
        echo (is_array($d) && isset($d["slug"]) && is_string($d["slug"])) ? $d["slug"] : "";
    ' "$manifest" 2>/dev/null
}

op_plugin_install_zip() {
    plugin_prepare_dir

    local tmp_zip tmp_extract
    tmp_zip=$(mktemp --suffix=.zip)
    cat > "$tmp_zip"
    if [[ ! -s "$tmp_zip" ]]; then
        rm -f "$tmp_zip"
        fail "File ZIP kosong"
    fi

    tmp_extract=$(mktemp -d)
    if ! unzip -q "$tmp_zip" -d "$tmp_extract"; then
        rm -rf "$tmp_zip" "$tmp_extract"
        fail "Gagal ekstrak ZIP plugin (bukan file ZIP valid?)"
    fi
    rm -f "$tmp_zip"

    # A zip with exactly one top-level folder (GitHub "Download ZIP"
    # style, e.g. "myplugin-main/") uses THAT folder's contents directly,
    # rather than nesting the plugin one level too deep.
    local top_entries top_only content_dir
    top_entries=$(find "$tmp_extract" -mindepth 1 -maxdepth 1 | wc -l)
    top_only=$(find "$tmp_extract" -mindepth 1 -maxdepth 1)
    if [[ "$top_entries" -eq 1 && -d "$top_only" ]]; then
        content_dir="$top_only"
    else
        content_dir="$tmp_extract"
    fi

    if [[ ! -f "${content_dir}/plugin.json" ]]; then
        rm -rf "$tmp_extract"
        fail "plugin.json tidak ditemukan di paket - bukan plugin yang valid"
    fi

    local slug dest
    slug=$(plugin_read_slug "${content_dir}/plugin.json")
    require_match "$slug" "$RE_PLUGIN_SLUG" "plugin slug (dari plugin.json)"
    dest="${PLUGIN_DIR}/${slug}"
    if [[ -e "$dest" ]]; then
        rm -rf "$tmp_extract"
        fail "Plugin '${slug}' sudah ada"
    fi

    mv "$content_dir" "$dest"
    rm -rf "$tmp_extract" 2>/dev/null || true

    plugin_fix_permissions "$dest"
    echo "OK: plugin ${slug} diinstall di ${dest}"
    echo "SLUG:${slug}"
}

op_plugin_install_git() {
    local repo_url="$1" branch="${2:-}"
    require_match "$repo_url" "$RE_GIT_URL" "git url"
    [[ -n "$branch" ]] && require_match "$branch" "$RE_GIT_BRANCH" "branch"
    plugin_prepare_dir

    local tmp_clone
    tmp_clone=$(mktemp -d)
    rmdir "$tmp_clone"
    local clone_args=(--depth 1)
    [[ -n "$branch" ]] && clone_args+=(--branch "$branch")
    if ! GIT_TERMINAL_PROMPT=0 git clone --quiet "${clone_args[@]}" -- "$repo_url" "$tmp_clone"; then
        rm -rf "$tmp_clone"
        fail "Gagal clone repository plugin"
    fi

    if [[ ! -f "${tmp_clone}/plugin.json" ]]; then
        rm -rf "$tmp_clone"
        fail "plugin.json tidak ditemukan di repo - bukan plugin yang valid"
    fi

    local slug dest
    slug=$(plugin_read_slug "${tmp_clone}/plugin.json")
    require_match "$slug" "$RE_PLUGIN_SLUG" "plugin slug (dari plugin.json)"
    dest="${PLUGIN_DIR}/${slug}"
    if [[ -e "$dest" ]]; then
        rm -rf "$tmp_clone"
        fail "Plugin '${slug}' sudah ada"
    fi

    rm -rf "${tmp_clone}/.git"
    mv "$tmp_clone" "$dest"

    plugin_fix_permissions "$dest"
    echo "OK: plugin ${slug} di-clone ke ${dest}"
    echo "SLUG:${slug}"
}

# Manifest (plugin.json) and the plugin's own PHP page files must stay
# readable by the UNPRIVILEGED 'panel' user (PHP-FPM reads them directly
# on every page load - routing through the root-exec bridge for that
# would be needless overhead for content that isn't sensitive). ONLY
# bin/*.sh (the root-exec scripts, see op_plugin_exec below) are locked
# to root-only - that boundary is what actually enforces "root access
# only through the sudo bridge", not a mode a plugin package might ship
# with, so it's reasserted here unconditionally rather than trusted from
# the zip/git source.
plugin_fix_permissions() {
    local dest="$1"
    chown -R root:root "$dest"
    find "$dest" -type d -exec chmod 755 {} \;
    find "$dest" -type f -exec chmod 644 {} \;
    if [[ -d "${dest}/bin" ]]; then
        find "${dest}/bin" -maxdepth 1 -type f -name '*.sh' -exec chmod 700 {} \;
    fi
    if [[ -d "${dest}/cron" ]]; then
        find "${dest}/cron" -maxdepth 1 -type f -exec chmod 700 {} \;
    fi
}

op_plugin_remove() {
    local slug="$1"
    require_match "$slug" "$RE_PLUGIN_SLUG" "plugin slug"
    local dest
    dest=$(require_path_within "${PLUGIN_DIR}/${slug}" "$PLUGIN_DIR")
    [[ -d "$dest" ]] || fail "Plugin tidak ditemukan"
    rm -rf "$dest"
    echo "OK: plugin ${slug} dihapus"
}

# THE trusted root-exec dispatch (chosen explicitly over a sandboxed
# alternative - see migration 2026072902's comment). Whatever script
# exists at PLUGIN_DIR/<slug>/bin/<script>.sh runs with FULL ROOT
# privilege, by design: the whole plugin is trusted at install time, not
# individually whitelisted per-operation the way core panel features are.
# PluginService (PHP) is responsible for only ever calling this for a
# plugin that is actually installed AND enabled, and only for a script
# name present in that plugin's OWN manifest - this layer re-validates
# structurally (path containment, file actually exists) but has no
# database access to re-check "is this plugin enabled" itself.
#
# Runs via `systemd-run --pipe --wait`, NOT as a direct child of this
# process - panel-exec.sh itself is normally invoked as a child of a
# PHP-FPM worker, which (unlike an interactive root shell) runs inside
# ITS OWN systemd sandbox (ProtectSystem=full etc - see
# modules/panel.sh's module_panel_configure_fpm_pool). Confirmed live on
# a real server: ReadWritePaths= punching a hole in that sandbox for
# something as broad as /usr does NOT reliably work even though
# systemd's own docs say it should (reproduced in complete isolation via
# `systemd-run --property=ProtectSystem=full
# --property=ReadWritePaths=/usr` - still read-only). Since plugins are
# explicitly a FULL ROOT trust model (an operator's deliberate choice -
# see wiki/Plugin-Development.md), a plugin script must never end up MORE
# constrained than a plain root shell would be - systemd-run launches it
# as a brand new, independent unit with systemd's normal DEFAULT
# (unsandboxed) properties, escaping the calling PHP-FPM worker's sandbox
# entirely, exactly like installer-self-update already runs update.sh
# for the identical reason. --pipe transparently connects the new unit's
# stdin/stdout/stderr back to this process's own, so Executor::run() on
# the PHP side sees no difference at all.
op_plugin_exec() {
    local slug="$1" script="$2"; shift 2
    require_match "$slug" "$RE_PLUGIN_SLUG" "plugin slug"
    require_match "$script" "$RE_PLUGIN_SCRIPT" "plugin script"
    local script_path
    script_path=$(require_path_within "${PLUGIN_DIR}/${slug}/bin/${script}.sh" "${PLUGIN_DIR}/${slug}")
    [[ -f "$script_path" ]] || fail "Script plugin tidak ditemukan: ${script}"
    systemd-run --pipe --wait --quiet --collect \
        --unit="yuuka-plugin-exec-${slug}-$$" \
        --description="Yuuka plugin exec: ${slug}/${script}" \
        -- bash "$script_path" "$@"
}

# ---------------------------------------------------------------------------
# Dispatch
# ---------------------------------------------------------------------------
SUBCOMMAND="${1:-}"
[[ -n "$SUBCOMMAND" ]] || { echo "Usage: panel-exec.sh <subcommand> [args...]" >&2; exit 2; }
shift || true

case "$SUBCOMMAND" in
    nginx-test)            op_nginx_test ;;
    nginx-reload)          op_nginx_reload ;;
    nginx-write-config)    op_nginx_write_config "$@" ;;
    nginx-read-config)     op_nginx_read_config "$@" ;;
    nginx-default-read)    op_nginx_default_read ;;
    nginx-default-write)   op_nginx_default_write ;;
    nginx-write-ratelimit-zones) op_nginx_write_ratelimit_zones ;;
    nginx-enable)          op_nginx_enable "$@" ;;
    nginx-disable)         op_nginx_disable "$@" ;;
    nginx-delete)          op_nginx_delete "$@" ;;
    panel-basicauth-set)          op_panel_basicauth_set "$@" ;;
    nginx-write-htpasswd)         op_nginx_write_htpasswd "$@" ;;
    nginx-delete-htpasswd)        op_nginx_delete_htpasswd "$@" ;;
    panel-security-entrance-set)  op_panel_security_entrance_set "$@" ;;
    pm2-deploy)            op_pm2_deploy "$@" ;;
    nginx-zd-upstream)     op_nginx_zd_upstream "$@" ;;
    pm2-deploy-start)      op_pm2_deploy_start "$@" ;;
    pm2-deploy-job)        op_pm2_deploy_job "$@" ;;
    pm2-deploy-status)     op_pm2_deploy_status "$@" ;;
    pm2-deploy-list)       op_pm2_deploy_list ;;
    security-status)       op_security_status ;;
    security-fw)           op_security_fw "$@" ;;
    security-f2b)          op_security_f2b "$@" ;;
    security-inner)        op_security_inner "$@" ;;
    pm2-ecosystem-read)    op_pm2_ecosystem_read "$@" ;;
    pm2-start)             op_pm2_start "$@" ;;
    pm2-stop)              op_pm2_stop "$@" ;;
    pm2-restart)           op_pm2_restart "$@" ;;
    pm2-reload)            op_pm2_reload "$@" ;;
    pm2-delete)            op_pm2_delete "$@" ;;
    pm2-jlist)             op_pm2_jlist ;;
    pm2-restart-all)       op_pm2_restart_all ;;
    pm2-describe)          op_pm2_describe "$@" ;;
    pm2-logs)              op_pm2_logs "$@" ;;
    pm2-logs-size)         op_pm2_logs_size "$@" ;;
    pm2-logs-tail)         op_pm2_logs_tail "$@" ;;
    pm2-logs-list)         op_pm2_logs_list "$@" ;;
    pm2-logs-read-archive) op_pm2_logs_read_archive "$@" ;;
    pm2-flush)             op_pm2_flush "$@" ;;
    pm2-reset)             op_pm2_reset "$@" ;;
    pm2-save)              op_pm2_save ;;
    ninerouter-install)    op_ninerouter_install "$@" ;;
    hermes-install)        op_hermes_install "$@" ;;
    hermes-config)         op_hermes_config "$@" ;;
    certbot-issue)         op_certbot_issue "$@" ;;
    certbot-remove)        op_certbot_remove "$@" ;;
    panel-ssl-issue)       op_panel_ssl_issue "$@" ;;
    ssl-manual-upload)     op_ssl_manual_upload "$@" ;;
    service-status)        op_service_status "$@" ;;
    service-restart)       op_service_restart "$@" ;;
    runtime-status)               op_runtime_status ;;
    runtime-task)                 op_runtime_task "$@" ;;
    runtime-task-status)          op_runtime_task_status ;;
    php-ext-status)               op_php_ext_status "$@" ;;
    php-ini-get)                  op_php_ini_get "$@" ;;
    php-ini-set)                  op_php_ini_set "$@" ;;
    installer-version-info)       op_installer_version_info ;;
    installer-check-update)       op_installer_check_update ;;
    installer-self-update)        op_installer_self_update ;;
    installer-self-update-status) op_installer_self_update_status ;;
    mysqldump-db)          op_mysqldump_db "$@" ;;
    mysql-restore-db)      op_mysql_restore_db "$@" ;;
    cloudflared-status)    op_cloudflared_status ;;
    cloudflared-restart)   op_cloudflared_restart ;;
    cloudflared-stop)      op_cloudflared_stop ;;
    cloudflared-start)     op_cloudflared_start ;;
    cloudflared-version)   op_cloudflared_version ;;
    disk-usage)            op_disk_usage ;;
    fs-mkdir-website)      op_fs_mkdir_website "$@" ;;
    fs-default-index-backfill) op_fs_default_index_backfill ;;
    git-clone-website)     op_git_clone_website "$@" ;;
    git-pull-website)      op_git_pull_website "$@" ;;
    git-status-website)    op_git_status_website "$@" ;;
    git-log-website)       op_git_log_website "$@" ;;
    git-rollback-website)  op_git_rollback_website "$@" ;;
    git-clone-nodeapp)     op_git_clone_nodeapp "$@" ;;
    git-pull-nodeapp)      op_git_pull_nodeapp "$@" ;;
    git-status-nodeapp)    op_git_status_nodeapp "$@" ;;
    git-log-nodeapp)       op_git_log_nodeapp "$@" ;;
    git-rollback-nodeapp)  op_git_rollback_nodeapp "$@" ;;
    project-clone)         op_project_clone "$@" ;;
    fs-remove-website)     op_fs_remove_website "$@" ;;
    fs-remove-nodeapp)     op_fs_remove_nodeapp "$@" ;;
    port-check)            op_port_check "$@" ;;
    plugin-install-zip)    op_plugin_install_zip "$@" ;;
    plugin-install-git)    op_plugin_install_git "$@" ;;
    plugin-remove)         op_plugin_remove "$@" ;;
    plugin-exec)           op_plugin_exec "$@" ;;
    files-list)            op_files_list "$@" ;;
    files-read)            op_files_read "$@" ;;
    files-write)           op_files_write "$@" ;;
    files-mkdir)           op_files_mkdir "$@" ;;
    files-delete)          op_files_delete "$@" ;;
    files-rename)          op_files_rename "$@" ;;
    files-extract-zip)     op_files_extract_zip "$@" ;;
    files-extract)         op_files_extract "$@" ;;
    files-compress)        op_files_compress "$@" ;;
    files-copy)            op_files_copy "$@" ;;
    files-move)            op_files_move "$@" ;;
    files-chmod)           op_files_chmod "$@" ;;
    files-search)          op_files_search "$@" ;;
    files-trash-list)      op_files_trash_list "$@" ;;
    files-trash-restore)   op_files_trash_restore "$@" ;;
    files-trash-delete)    op_files_trash_delete "$@" ;;
    files-trash-empty)     op_files_trash_empty "$@" ;;
    backup-tar-website)    op_backup_tar_website "$@" ;;
    backup-tar-nodeapp)    op_backup_tar_nodeapp "$@" ;;
    backup-test-s3)        op_backup_test_s3 "$@" ;;
    backup-download-s3)    op_backup_download_s3 "$@" ;;
    backup-delete-s3)      op_backup_delete_s3 "$@" ;;
    backup-download-gdrive) op_backup_download_gdrive "$@" ;;
    backup-delete-gdrive)  op_backup_delete_gdrive "$@" ;;
    backup-upload-s3)      op_backup_upload_s3 "$@" ;;
    backup-upload-gdrive)  op_backup_upload_gdrive "$@" ;;
    restore-tar-website)   op_restore_tar_website "$@" ;;
    restore-tar-nodeapp)   op_restore_tar_nodeapp "$@" ;;
    terminal-runtime-map)  op_terminal_runtime_map "$@" ;;
    cron-write)            op_cron_write "$@" ;;
    cron-delete)           op_cron_delete "$@" ;;
    log-tail)              op_log_tail "$@" ;;
    log-clear)             op_log_clear "$@" ;;
    log-traffic-daily)     op_log_traffic_daily "$@" ;;
    *)
        echo "ERROR: subcommand tidak dikenal: ${SUBCOMMAND}" >&2
        audit "$SUBCOMMAND" "rejected:unknown-subcommand"
        exit 2
        ;;
esac

audit "$SUBCOMMAND" "ok"
