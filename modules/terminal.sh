#!/usr/bin/env bash
# ==============================================================================
# terminal.sh - Real interactive terminal inside the panel, confined to
#                /var/www/* and /home/nodeapps/apps/* - not by filtering
#                command text (which is fundamentally bypassable: shell
#                escaping, $(), symlinks, etc), but by real Linux kernel
#                mechanisms:
#
#                  - bubblewrap (bwrap) creates a new mount namespace where
#                    only explicitly-bound paths exist AT ALL - everything
#                    else is genuinely absent, not just permission-denied.
#                  - POSIX ACLs (setfacl) grant the dedicated 'panelterm'
#                    user real read-write on the two allowed trees,
#                    additively, without touching www-data's/nodeapps's own
#                    existing ownership/permission bits at all.
#
#                Served by ttyd (WebSocket terminal daemon, xterm.js
#                frontend bundled) bound to 127.0.0.1 only - never public
#                directly. Reachable only through the panel's own Nginx
#                vhost, gated by auth_request against the panel's existing
#                PHP session + RBAC (admin only) - ttyd itself has no idea
#                the panel login even exists.
# ==============================================================================

TERMINAL_USER="panelterm"
TERMINAL_HOME="/home/panelterm"
TERMINAL_WWW_BASE="/var/www"
TERMINAL_NODEAPPS_HOME="/home/nodeapps"
TERMINAL_NODEAPPS_BASE="/home/nodeapps/apps"
TERMINAL_PORT="7682"
TERMINAL_SYSTEMD_UNIT="panelterm-ttyd"
# PM2 daemon of 'nodeapps' - shared with the Terminal so `pm2 list` there
# shows the panel's apps (instead of spawning an empty daemon of its own).
TERMINAL_PM2_HOME="/home/nodeapps/.pm2"

# ---------------------------------------------------------------------------
# Ubuntu 24.04+ restricts unprivileged user namespaces (CLONE_NEWUSER) via
# AppArmor by default - plain `bwrap` fails outright ("Permission denied"
# during uid map setup) unless something grants an exception. This used to
# just flip the `kernel.apparmor_restrict_unprivileged_userns` sysctl to 0
# system-wide - functional, but that lifts the kernel's protection for
# EVERY unprivileged process on the box, not just bwrap.
#
# Scoped instead: a small AppArmor profile attached directly to the bwrap
# BINARY PATH (AppArmor confines by executable, not by caller/user), using
# the `flags=(unconfined) { userns, }` idiom - grants exactly the userns
# mediation bit to processes executing that one binary, `unconfined`
# otherwise so it doesn't ALSO need bwrap's own extensive file-access
# ruleset hand-written here. This is the same pattern Ubuntu itself ships
# for other unprivileged-userns tools (LXC, Chromium's sandbox, distrobox,
# flatpak) - every OTHER unconfined/unprivileged process on the system
# keeps the kernel restriction, only bwrap is exempted. Written as a plain
# file directly under /etc/apparmor.d/ (not relying on Ubuntu's own
# `bwrap-userns-restrict` profile template, which was confirmed on a real
# 24.04 test server to not reliably exist there across point
# releases/apparmor package versions) so it's loaded automatically by the
# system's normal apparmor boot service on every reboot, no separate
# persistence mechanism needed.
#
# Runs AFTER module_terminal_install_packages (not before) so
# `command -v bwrap` resolves the real installed path instead of guessing.
# ---------------------------------------------------------------------------
module_terminal_check_userns() {
    log_step "Memeriksa dukungan user namespace untuk bubblewrap"

    if [[ ! -f /proc/sys/kernel/apparmor_restrict_unprivileged_userns ]]; then
        log_info "Kernel ini tidak mengenal restriksi unprivileged user namespace - lanjut tanpa pengecualian AppArmor"
        state_mark "terminal:userns_checked"
        return 0
    fi

    log_info "Kernel membatasi unprivileged user namespace lewat AppArmor - membuat pengecualian khusus untuk bwrap (bukan mematikan proteksinya untuk seluruh sistem)"

    # Clean up a global sysctl override an older version of this script may
    # have left behind on this server - the scoped AppArmor profile below
    # supersedes it, so every OTHER process on the system gets the kernel's
    # protection back.
    if [[ -f /etc/sysctl.d/99-yuuka-terminal-userns.conf ]]; then
        rm -f /etc/sysctl.d/99-yuuka-terminal-userns.conf
        sysctl -w kernel.apparmor_restrict_unprivileged_userns=1 >>"$INSTALL_LOG_FILE" 2>&1 || true
        log_info "Override sysctl global lama dihapus - digantikan profil AppArmor khusus bwrap"
    fi

    local bwrap_bin
    bwrap_bin=$(command -v bwrap 2>/dev/null || echo /usr/bin/bwrap)

    local profile_file="/etc/apparmor.d/yuuka-panelterm-bwrap"
    write_file_if_changed "$profile_file" <<EOF
${bwrap_bin} flags=(unconfined) {
  userns,
}
EOF

    if command_exists apparmor_parser; then
        if apparmor_parser -r "$profile_file" >>"$INSTALL_LOG_FILE" 2>&1; then
            log_ok "Profil AppArmor untuk bwrap dimuat - user namespace diizinkan khusus untuk ${bwrap_bin}, restriksi tetap aktif untuk proses lain"
        else
            log_warn "Gagal memuat profil AppArmor untuk bwrap - Terminal mungkin tidak berfungsi. Cek: $INSTALL_LOG_FILE"
        fi
    else
        log_warn "apparmor_parser tidak ditemukan - profil ditulis ke ${profile_file} tapi belum dimuat"
    fi

    state_mark "terminal:userns_checked"
}

module_terminal_install_packages() {
    log_step "Install ttyd, bubblewrap, acl"

    apt_install ttyd bubblewrap acl

    if ! command_exists ttyd || ! command_exists bwrap || ! command_exists setfacl; then
        log_error "Gagal menginstall ttyd/bubblewrap/acl - Terminal di Panel tidak akan berfungsi"
        return 1
    fi

    # A setuid-root bwrap would be a system-wide privilege-escalation
    # surface for EVERY local account (panel, nodeapps, www-data), not just
    # this feature - modern Ubuntu (20.04/22.04/24.04, all supporting
    # unprivileged user namespaces) should never package it setuid, but
    # this is cheap to assert rather than assume.
    local bwrap_path bwrap_perm bwrap_owner
    bwrap_path=$(command -v bwrap)
    read -r bwrap_perm bwrap_owner < <(stat -c '%a %U' "$bwrap_path")
    if [[ "$bwrap_owner" == "root" && "$bwrap_perm" == 4* ]]; then
        log_error "bwrap terpasang sebagai setuid-root (mode ${bwrap_perm}) - ini celah privilege escalation SISTEM, bukan cuma fitur Terminal. Setup dihentikan. Cek 'apt policy bubblewrap'."
        return 1
    fi
    log_ok "bwrap tidak setuid-root (mode ${bwrap_perm})"

    # Functional smoke test - a no-op sandboxed command. AppArmor/userns
    # restrictions (see module_terminal_check_userns above) fail exactly
    # here, not later when an admin actually tries to use the terminal -
    # catching it now with a clear message beats a silently broken feature.
    # /lib + /lib64 must be bound too, matching the real systemd unit's
    # bind set - without them the dynamic linker itself
    # (/lib64/ld-linux-x86-64.so.2) is unreachable inside the sandbox, and
    # execve() fails with a misleading "No such file or directory" on the
    # binary being run (confirmed on a real test server) even though
    # namespace creation itself succeeded fine.
    if bwrap --unshare-all --die-with-parent \
        --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib --ro-bind-try /lib64 /lib64 \
        --proc /proc --dev /dev \
        /usr/bin/true >>"$INSTALL_LOG_FILE" 2>&1; then
        log_ok "bwrap bisa membuat sandbox namespace (smoke test lolos)"
    else
        log_error "bwrap GAGAL membuat sandbox namespace - kemungkinan AppArmor/userns dibatasi kernel. Terminal di Panel TIDAK akan berfungsi sampai ini diperbaiki manual di server (cek 'dmesg | tail' setelah mencoba lagi)."
        return 1
    fi

    state_mark "terminal:packages_installed"
}

module_terminal_create_user() {
    log_step "Membuat user sistem '${TERMINAL_USER}'"

    if id "$TERMINAL_USER" &>/dev/null; then
        log_ok "User sistem '${TERMINAL_USER}' sudah ada"
    else
        useradd --system --create-home --home-dir "$TERMINAL_HOME" --shell /usr/sbin/nologin "$TERMINAL_USER"
        log_ok "User sistem '${TERMINAL_USER}' dibuat (tanpa login sendiri, tanpa sudoers)"
    fi

    state_mark "terminal:user_created"
}

# Grants panelterm real read-write on the two trees ADDITIVELY (ACLs never
# touch the existing www-data:www-data / nodeapps:nodeapps ownership or
# 750/640 mode bits - see panel-exec.sh's fm_owner_for_scope) - a bind
# mount inside bwrap does NOT bypass the underlying permission check, so
# without this panelterm could see the paths but not actually write them.
# Lets the Terminal (panelterm, sandboxed) talk to nodeapps' PM2 daemon:
#  - ACLs on ~nodeapps/.pm2, set BY nodeapps itself (owner - no root
#    touching that tree). Applies to the daemon's current sockets too, so
#    no app has to restart for this.
#  - The daemon runs with umask 0002 from now on (systemd drop-in +
#    as_nodeapps): sockets it creates later are group/ACL-writable - with
#    the default 022 the ACL mask would cap panelterm at r-x and connect()
#    is refused.
# panelterm can already edit every app's code, which nodeapps runs, so
# controlling the same apps through PM2 grants nothing new.
module_terminal_share_pm2() {
    id nodeapps &>/dev/null || return 0
    runuser -u nodeapps -- mkdir -p "$TERMINAL_PM2_HOME" 2>/dev/null || true
    if [[ -d "$TERMINAL_PM2_HOME" && ! -L "$TERMINAL_PM2_HOME" ]]; then
        runuser -u nodeapps -- setfacl -P -R -m "u:${TERMINAL_USER}:rwX" -d -m "u:${TERMINAL_USER}:rwX" -d -m "u:nodeapps:rwX" "$TERMINAL_PM2_HOME" 2>/dev/null \
            || log_warn "Sebagian ACL ${TERMINAL_PM2_HOME} gagal diterapkan (file bukan milik nodeapps?)"
    fi

    local dropin_dir="/etc/systemd/system/pm2-nodeapps.service.d"
    mkdir -p "$dropin_dir"
    if write_file_if_changed "${dropin_dir}/yuuka-umask.conf" <<'UMASK_EOF'
# Dikelola Yuuka Panel (modules/terminal.sh): socket PM2 bisa dipakai
# Terminal panel (ACL panelterm) - umask 022 memotong izin tulis ACL.
[Service]
UMask=0002
UMASK_EOF
    then
        systemctl daemon-reload 2>/dev/null || true
    fi

    # Daemon PM2 kosong yang dulu dibuat Terminal sendiri (HOME=/var/www).
    if [[ -d "${TERMINAL_WWW_BASE}/.pm2" && ! -L "${TERMINAL_WWW_BASE}/.pm2" ]] \
        && [[ "$(stat -c %U "${TERMINAL_WWW_BASE}/.pm2")" == "$TERMINAL_USER" ]]; then
        runuser -u "$TERMINAL_USER" -- rm -rf -- "${TERMINAL_WWW_BASE}/.pm2" 2>/dev/null || true
    fi
}

module_terminal_apply_acls() {
    log_step "Menerapkan ACL baca-tulis untuk ${TERMINAL_USER}"

    mkdir -p "$TERMINAL_WWW_BASE" "$TERMINAL_NODEAPPS_BASE"

    # -P: never follow a symlink planted inside the tree.
    setfacl -P -R -m "u:${TERMINAL_USER}:rwX" -d -m "u:${TERMINAL_USER}:rwX" "$TERMINAL_WWW_BASE" \
        || log_warn "Gagal menerapkan ACL ke ${TERMINAL_WWW_BASE}"
    setfacl -P -R -m "u:${TERMINAL_USER}:rwX" -d -m "u:${TERMINAL_USER}:rwX" "$TERMINAL_NODEAPPS_BASE" \
        || log_warn "Gagal menerapkan ACL ke ${TERMINAL_NODEAPPS_BASE}"

    # The reverse direction: files the Terminal creates are owned by
    # ${TERMINAL_USER}, while File Manager / git / backups now run as the
    # tree's own user (www-data / nodeapps), never as root. Default ACLs
    # for those owners keep everything made in the Terminal editable there.
    setfacl -P -R -m "u:www-data:rwX" -d -m "u:www-data:rwX" "$TERMINAL_WWW_BASE" \
        || log_warn "Gagal menerapkan ACL www-data ke ${TERMINAL_WWW_BASE}"
    setfacl -P -R -m "u:nodeapps:rwX" -d -m "u:nodeapps:rwX" "$TERMINAL_NODEAPPS_BASE" \
        || log_warn "Gagal menerapkan ACL nodeapps ke ${TERMINAL_NODEAPPS_BASE}"

    # Execute-only (traverse, no read/write) on the PARENT of the node apps
    # tree - an ACL on a subdirectory is useless if the parent itself
    # blocks entering it. /home/nodeapps is only ever created via
    # `useradd --create-home` (modules/system.sh) - never chmod'd
    # explicitly anywhere in this codebase - so this is not redundant.
    setfacl -m "u:${TERMINAL_USER}:--x" "$TERMINAL_NODEAPPS_HOME" \
        || log_warn "Gagal menerapkan ACL traverse ke ${TERMINAL_NODEAPPS_HOME}"

    # Verifies the grant actually works end-to-end, reproducing
    # op_fs_mkdir_website's EXACT sequence (panel-exec.sh) rather than a
    # simplified approximation: mkdir "$dir/public" -> chown -R -> chmod
    # 750 "$dir" (deliberately NOT recursive - only the top site folder
    # itself, not "public/" inside it). That non-recursive chmod resets
    # the ACL mask on "$dir" alone, which would effectively strip
    # panelterm's write bit there specifically - but every real website's
    # actual content lives under "$dir/public/", which never gets that
    # chmod and keeps the full inherited default ACL. Testing inside
    # public/ (not the bare top dir) is what makes this an accurate
    # check instead of a misleading false-negative.
    local test_dir="${TERMINAL_WWW_BASE}/.terminal-acl-test-$$"
    mkdir -p "${test_dir}/public"
    chown -R www-data:www-data "$test_dir"
    chmod 750 "$test_dir"
    local test_file="${test_dir}/public/probe"
    if runuser -u www-data -- touch "$test_file" 2>/dev/null \
        && runuser -u "$TERMINAL_USER" -- test -w "$test_file" 2>/dev/null; then
        log_ok "ACL terverifikasi: ${TERMINAL_USER} bisa baca-tulis file milik www-data"
    else
        log_warn "Verifikasi ACL gagal - ${TERMINAL_USER} mungkin belum bisa baca-tulis penuh di ${TERMINAL_WWW_BASE}"
    fi
    rm -rf "$test_dir" 2>/dev/null

    module_terminal_share_pm2

    state_mark "terminal:acls_applied"
}

# Writes+enables the systemd unit that runs `ttyd` (bound to 127.0.0.1
# only) which in turn runs `bwrap` (not a plain shell) which in turn runs
# `bash` - three layers, each doing one job. Deliberately does NOT pass
# bwrap's `--new-session`: that flag's only purpose is preventing
# CVE-2017-5226 (TIOCSTI keystroke injection via a controlling terminal
# SHARED with something outside the sandbox), which cannot happen here -
# the pty is a fresh one ttyd allocates purely for this one WebSocket
# connection, never touched by anything outside the sandbox. Including it
# anyway would cost real functionality (setsid() breaks Ctrl+C/Ctrl+Z/fg/bg
# job control in the sandboxed shell) for a threat that doesn't apply.
#
# `-a` (--url-arg) lets the connecting client pass an initial directory
# via ?arg=<path> (used by File Manager's "Open in Terminal" to land the
# session in the folder that was right-clicked, instead of always
# /var/www) - this is NOT a new privilege boundary: the arg only ever
# reaches a plain `cd` inside the ALREADY-sandboxed bash, so at most it
# can move the cwd to somewhere else bwrap already bind-mounted (still
# just ${TERMINAL_WWW_BASE}/${TERMINAL_NODEAPPS_BASE}) - a bogus or
# malicious path simply fails `cd` silently and falls through to the
# --chdir default, never anything outside the sandbox. Only reachable at
# all through the same auth_request-gated /terminal/ Nginx location every
# other Terminal session already goes through.
#
# .nvm is bind-mounted READ-ONLY so `node`/`npm`/`npx` are actually usable
# inside the sandbox (e.g. `npm install` for a Node app) - it otherwise
# lives entirely outside /var/www and /home/nodeapps/apps, the only two
# trees this sandbox can normally see at all. Read-only is deliberate:
# nothing run in here should be able to install/remove Node VERSIONS
# system-wide (that stays an install/repair-time operation via
# modules/nodejs.sh), only use whatever's already installed. `pm2` itself
# is ALSO reachable this way (it lives in the same nvm-managed bin dir),
# but running it here talks to a SEPARATE daemon under panelterm's own
# $HOME (/var/www, not nodeapps' $HOME) - it will not see or control the
# real, panel-managed PM2 processes at all. Managing those stays through
# the panel's own Start/Stop/Restart buttons and Settings pages, which
# always run as the real 'nodeapps' user via panel-exec.sh.
# NPM_CONFIG_CACHE points at the already-provisioned --tmpfs /tmp instead
# of npm's default $HOME/.npm, so a stray cache dir doesn't get created
# under /var/www (this sandbox's $HOME) on every use.
#
# /run/systemd/resolve is bind-mounted READ-ONLY because /etc/resolv.conf
# on stock Ubuntu (systemd-resolved) is a SYMLINK into that directory
# (usually /run/systemd/resolve/stub-resolv.conf) - --ro-bind /etc /etc
# above only carries the symlink itself, not its target. Without this the
# symlink dangles inside the sandbox, DNS resolution breaks for anything
# run in the Terminal, and something like `npm install` (many registry
# lookups, each retried with backoff) can look like it "runs forever"
# rather than failing fast.
# ---------------------------------------------------------------------------
# Shell rcfile for the Terminal (read-only inside the sandbox via the /etc
# bind): prompt <panel user>@<hostname> instead of panelterm@localhost, and
# per-project PHP/Node.js versions from /etc/yuuka-panel/terminal/
# runtime.map (written by the panel - panel-exec.sh terminal-runtime-map).
# ---------------------------------------------------------------------------
TERMINAL_RCFILE="/etc/yuuka-panel/terminal/bashrc"

module_terminal_write_rcfile() {
    install -d -m 755 /etc/yuuka-panel /etc/yuuka-panel/terminal
    if write_file_if_changed "$TERMINAL_RCFILE" <<'YP_BASHRC_EOF'
# Dikelola Yuuka Panel (modules/terminal.sh) - jangan diedit manual,
# ditimpa saat update. rcfile shell Terminal di panel (di dalam sandbox bwrap).
#
#  - Prompt: <user panel>@<hostname> (dikirim panel lewat URL ttyd, disaring
#    ke [A-Za-z0-9._-] di sini), bukan panelterm@localhost.
#  - Versi PHP / Node.js mengikuti project tempat folder aktif berada
#    (/etc/yuuka-panel/terminal/runtime.map, ditulis panel dari pengaturan
#    website/aplikasi). Project PHP + Node.js mendapat keduanya. Tanpa
#    pengaturan: .php-version / .nvmrc / .node-version di folder project,
#    lalu default server.

[ -f /etc/bash.bashrc ] && . /etc/bash.bashrc

if [ -s "${NVM_DIR:-}/nvm.sh" ]; then
    . "$NVM_DIR/nvm.sh"
fi

YP_USER="${YP_USER//[^A-Za-z0-9._-]/}"
YP_HOST="${YP_HOST//[^A-Za-z0-9._-]/}"
YP_USER="${YP_USER:0:64}"
YP_HOST="${YP_HOST:0:253}"
[ -n "$YP_USER" ] || YP_USER="$(id -un 2>/dev/null)"
[ -n "$YP_HOST" ] || YP_HOST="$(hostname 2>/dev/null)"

__YP_MAP=/etc/yuuka-panel/terminal/runtime.map
__YP_BIN=/tmp/.yp-bin
__YP_BASE_PATH="$PATH"
__YP_LAST=""
__YP_RT=""

# Versi node "20" -> folder nvm v20.x.y terbaru yang terpasang.
__yp_node_bin() {
    local want="${1#v}" d best="" bestv="" v
    [ -n "$want" ] && [ -d "${NVM_DIR:-/nonexistent}/versions/node" ] || return 1
    for d in "$NVM_DIR"/versions/node/v"$want" "$NVM_DIR"/versions/node/v"$want".*; do
        [ -x "$d/bin/node" ] || continue
        v="${d##*/v}"
        if [ -z "$bestv" ] || [ "$(printf '%s\n%s\n' "$bestv" "$v" | sort -V | tail -n1)" = "$v" ]; then
            bestv="$v"; best="$d/bin"
        fi
    done
    [ -n "$best" ] && printf '%s' "$best"
}

# Cari berkas versi (.php-version, .nvmrc, ...) dari folder aktif ke atas,
# berhenti di root project ($2).
__yp_find_up() {
    local name="$1" stop="$2" dir="$PWD"
    while :; do
        if [ -f "$dir/$name" ]; then
            head -c 32 -- "$dir/$name" | tr -d ' \r\n'
            return 0
        fi
        [ "$dir" = "$stop" ] || [ "$dir" = "/" ] || [ -z "$dir" ] && return 1
        dir="${dir%/*}"; [ -n "$dir" ] || dir=/
    done
}

__yp_runtime() {
    [ "$PWD" = "$__YP_LAST" ] && return 0
    __YP_LAST="$PWD"

    local php="" node="" root="" best=0 line p rest v1 v2
    if [ -r "$__YP_MAP" ]; then
        while IFS= read -r line || [ -n "$line" ]; do
            p="${line%%$'\t'*}"; rest="${line#*$'\t'}"
            v1="${rest%%$'\t'*}"; v2="${rest#*$'\t'}"
            [ -n "$p" ] || continue
            case "$PWD/" in
                "$p"/*)
                    if [ "${#p}" -gt "$best" ]; then
                        best=${#p}; root="$p"; php="$v1"; node="$v2"
                    fi ;;
            esac
        done < "$__YP_MAP"
    fi

    # Root project tanpa entri di peta: /var/www/<site> atau
    # /home/nodeapps/apps/<app> - tetap dipakai untuk mencari berkas versi.
    if [ -z "$root" ]; then
        case "$PWD/" in
            /var/www/?*) p="${PWD#/var/www/}"; root="/var/www/${p%%/*}" ;;
            /home/nodeapps/apps/?*) p="${PWD#/home/nodeapps/apps/}"; root="/home/nodeapps/apps/${p%%/*}" ;;
        esac
    fi
    if [ -n "$root" ]; then
        [ -n "$php" ] || php="$(__yp_find_up .php-version "$root")"
        [ -n "$node" ] || node="$(__yp_find_up .nvmrc "$root")"
        [ -n "$node" ] || node="$(__yp_find_up .node-version "$root")"
    fi
    case "$php" in [0-9]*.[0-9]*) php="${php%%[!0-9.]*}" ;; *) php="" ;; esac
    node="${node#v}"; node="${node%%.*}"
    case "$node" in ''|*[!0-9]*) node="" ;; esac

    local path="$__YP_BASE_PATH" nbin
    __YP_RT=""
    local t
    for t in php phpize php-config; do rm -f -- "$__YP_BIN/$t" 2>/dev/null; done
    if [ -n "$php" ] && [ -x "/usr/bin/php$php" ]; then
        mkdir -p -- "$__YP_BIN" 2>/dev/null
        for t in php phpize php-config; do
            [ -x "/usr/bin/$t$php" ] && ln -sf -- "/usr/bin/$t$php" "$__YP_BIN/$t" 2>/dev/null
        done
        path="$__YP_BIN:$path"
        __YP_RT="php $php"
    elif [ -n "$php" ]; then
        __YP_RT="php $php belum terpasang - pakai default"
    fi
    if [ -n "$node" ] && nbin="$(__yp_node_bin "$node")"; then
        path="$nbin:$path"
        export NVM_BIN="$nbin"
        __YP_RT="${__YP_RT:+$__YP_RT · }node $node"
    elif [ -n "$node" ]; then
        __YP_RT="${__YP_RT:+$__YP_RT · }node $node belum terpasang - pakai default"
    fi
    # Python: the project's virtualenv (.venv, made by the panel with uv) is
    # active automatically - python/pip/gunicorn/... are the app's own.
    unset VIRTUAL_ENV
    if [ -n "$root" ] && [ -x "$root/.venv/bin/python" ]; then
        local pyv=""
        pyv="$(sed -n 's/^version_info *= *\([0-9]*\.[0-9]*\).*/\1/p; s/^version *= *\([0-9]*\.[0-9]*\).*/\1/p' "$root/.venv/pyvenv.cfg" 2>/dev/null | head -n 1)"
        path="$root/.venv/bin:$path"
        export VIRTUAL_ENV="$root/.venv"
        __YP_RT="${__YP_RT:+$__YP_RT · }py ${pyv:-venv}"
    fi
    # Go / Bun project (one system version each, Sistem > Tools).
    if [ -n "$root" ] && [ -f "$root/go.mod" ] && [ -x /usr/local/bin/go ]; then
        __YP_RT="${__YP_RT:+$__YP_RT · }go"
    fi
    if [ -n "$root" ] && { [ -f "$root/bun.lock" ] || [ -f "$root/bun.lockb" ] || [ -f "$root/bunfig.toml" ]; } && [ -x /usr/local/bin/bun ]; then
        __YP_RT="${__YP_RT:+$__YP_RT · }bun"
    fi
    export PATH="$path"
    hash -r
}

__yp_prompt() {
    __yp_runtime
    __YP_RT_SHOW="${__YP_RT:+ ($__YP_RT)}"
}

# pm2 talks to the daemon of user nodeapps (PM2_HOME=/home/nodeapps/.pm2).
# If that daemon isn't running, plain pm2 would start ITS OWN daemon as
# panelterm inside nodeapps' PM2_HOME - refuse instead.
pm2() {
    if [ -n "${PM2_HOME:-}" ]; then
        if [ ! -S "$PM2_HOME/rpc.sock" ] || [ -O "$PM2_HOME/rpc.sock" ]; then
            echo "Daemon PM2 (user nodeapps) tidak berjalan - start aplikasi dari panel (Node.js Apps) dulu." >&2
            return 1
        fi
    fi
    command pm2 "$@"
}

PROMPT_COMMAND="__yp_prompt${PROMPT_COMMAND:+; $PROMPT_COMMAND}"
# \w would show /var/www (HOME in the sandbox) as "~" - full path instead.
PS1='\[\e[1;32m\]${YP_USER}@${YP_HOST}\[\e[0m\]:\[\e[1;34m\]${PWD}\[\e[0;33m\]${__YP_RT_SHOW}\[\e[0m\]\$ '
YP_BASHRC_EOF
    then
        log_ok "rcfile Terminal diperbarui: ${TERMINAL_RCFILE}"
    fi
    chmod 644 "$TERMINAL_RCFILE"
}

module_terminal_systemd_unit() {
    log_step "Konfigurasi service ttyd (Terminal di Panel)"

    local unit_file="/etc/systemd/system/${TERMINAL_SYSTEMD_UNIT}.service"
    local bwrap_bin ttyd_bin
    bwrap_bin=$(command -v bwrap)
    ttyd_bin=$(command -v ttyd)

    # GIT_CONFIG_*: inside the sandbox every repo is owned by www-data or
    # nodeapps (shown as uid 65534 in the user namespace), so git refuses
    # them as "dubious ownership", and HOME (/var/www, owned by root) has no
    # writable ~/.gitconfig. safe.directory='*' only covers what the sandbox
    # can see (/var/www, /home/nodeapps/apps). It adds no attack surface:
    # anyone who can plant a malicious .git/config there can also plant code
    # that the admin runs from this same terminal (npm run, artisan, ...).
    local unit_changed=0
    write_file_if_changed "$unit_file" <<EOF && unit_changed=1
[Unit]
Description=Yuuka Panel - Terminal (ttyd + bwrap, dibatasi ke ${TERMINAL_WWW_BASE} dan ${TERMINAL_NODEAPPS_BASE})
After=network.target

[Service]
Type=simple
User=${TERMINAL_USER}
Group=${TERMINAL_USER}
ExecStart=${ttyd_bin} -i 127.0.0.1 -p ${TERMINAL_PORT} -b /terminal -W -O -a ${bwrap_bin} \\
    --ro-bind /usr /usr --ro-bind /bin /bin --ro-bind /lib /lib \\
    --ro-bind-try /lib64 /lib64 --ro-bind /etc /etc \\
    --ro-bind-try /run/systemd/resolve /run/systemd/resolve \\
    --ro-bind-try ${TERMINAL_NODEAPPS_HOME}/.nvm ${TERMINAL_NODEAPPS_HOME}/.nvm \\
    --ro-bind-try ${TERMINAL_NODEAPPS_HOME}/.local/share/uv/python ${TERMINAL_NODEAPPS_HOME}/.local/share/uv/python \\
    --bind-try ${TERMINAL_PM2_HOME} ${TERMINAL_PM2_HOME} \\
    --bind ${TERMINAL_WWW_BASE} ${TERMINAL_WWW_BASE} --bind ${TERMINAL_NODEAPPS_BASE} ${TERMINAL_NODEAPPS_BASE} \\
    --proc /proc --dev /dev --tmpfs /tmp --chdir ${TERMINAL_WWW_BASE} \\
    --unshare-all --share-net --die-with-parent \\
    --clearenv --setenv HOME ${TERMINAL_WWW_BASE} --setenv PATH /usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin --setenv TERM xterm-256color --setenv LANG C.UTF-8 \\
    --setenv NVM_DIR ${TERMINAL_NODEAPPS_HOME}/.nvm --setenv NPM_CONFIG_CACHE /tmp/npm-cache --setenv PM2_HOME ${TERMINAL_PM2_HOME} \\
    --setenv UV_PYTHON_INSTALL_DIR ${TERMINAL_NODEAPPS_HOME}/.local/share/uv/python --setenv UV_PYTHON_PREFERENCE only-managed --setenv UV_CACHE_DIR /tmp/uv-cache \\
    --setenv GOPATH /tmp/go --setenv GOCACHE /tmp/go-cache --setenv GOFLAGS -buildvcs=false --setenv GOTOOLCHAIN local --setenv BUN_INSTALL_CACHE_DIR /tmp/bun-cache \\
    --setenv GIT_CONFIG_COUNT 1 --setenv GIT_CONFIG_KEY_0 safe.directory --setenv GIT_CONFIG_VALUE_0 '*' \\
    bash -c 'if [ -n "\$1" ]; then cd -- "\$1" 2>/dev/null || true; fi; export YP_USER="\$2" YP_HOST="\$3"; if [ -r ${TERMINAL_RCFILE} ]; then exec bash --rcfile ${TERMINAL_RCFILE} -i; fi; [ -s "\$NVM_DIR/nvm.sh" ] && . "\$NVM_DIR/nvm.sh"; exec bash' bash
Restart=on-failure
RestartSec=2

[Install]
WantedBy=multi-user.target
EOF

    systemctl daemon-reload
    service_enable_now "$TERMINAL_SYSTEMD_UNIT"
    # A changed ExecStart only applies after a restart (open Terminal
    # sessions reconnect on their own).
    if (( unit_changed )); then
        systemctl restart "$TERMINAL_SYSTEMD_UNIT" 2>/dev/null || true
    fi

    state_mark "terminal:systemd_configured"
}

# Writes the Nginx snippet only - does NOT touch the panel's own vhost
# file here (module_panel_nginx_vhost in modules/panel.sh does that, via
# its own $terminal_include check, exactly mirroring how phpMyAdmin's
# path-mode snippet is picked up). Must run BEFORE the panel vhost is
# (re)generated so the include actually finds this file on a fresh
# install - see install.sh's section ordering.
module_terminal_generate_nginx() {
    log_step "Generate konfigurasi Nginx untuk Terminal di Panel"

    mkdir -p "${NGINX_SNIPPETS}/includes"
    write_file_if_changed "${NGINX_SNIPPETS}/includes/terminal.conf" <<EOF
location = /internal/terminal_auth.php {
    internal;
    fastcgi_pass_request_body off;
    fastcgi_param CONTENT_LENGTH "";
    include snippets/fastcgi-php.conf;
    fastcgi_pass unix:${PANEL_POOL_SOCK};
    fastcgi_param SCRIPT_FILENAME ${PANEL_ROOT}/public/internal/terminal_auth.php;
}

location = /terminal {
    # Exact-match location ('location =', nginx's HIGHEST-priority match -
    # beats even '^~' below) for the PHP page's own clean URL. Required
    # to exist explicitly - without it, a bare request for exactly
    # "/terminal" (no trailing slash) never reaches location / at all:
    # nginx's core module auto-redirects ANY request that exactly equals
    # a declared prefix location's name minus its trailing slash (here,
    # "/terminal/" two lines down) straight to that slash-appended form -
    # purely at the location-matching phase, with zero filesystem access
    # and zero involvement of location /'s own try_files/rewrite logic
    # (confirmed via strace on a real deployment: no stat()/openat() at
    # all for this exact request). That 301 then lands on
    # "/terminal/" below, whose own Sec-Fetch-Dest check 302s a real
    # top-level navigation straight back to "/terminal" - an infinite
    # loop (ERR_TOO_MANY_REDIRECTS) entirely independent of HTTPS/
    # Cloudflare, caused purely by these two locations sharing the same
    # name up to a trailing slash. rewrite ... last hands off to the
    # exact same terminal.php the panel's own clean-URL routing
    # (modules/panel.sh's @clean_url) would have reached anyway.
    rewrite ^ /terminal.php last;
}

location ^~ /terminal/ {
    # A direct top-level browser navigation to this raw ttyd endpoint
    # (bookmarked, typed manually, opened via right-click "open frame in
    # new tab") would otherwise render with NO panel chrome at all - just
    # the bare terminal, no sidebar/header, no way back except the
    # browser's own back button. Sec-Fetch-Dest distinguishes a real
    # top-level navigation ('document') from this same URL being loaded
    # inside terminal.php's own iframe ('iframe') - a sub-resource fetch/
    # WebSocket upgrade from an ALREADY-loaded terminal page is never
    # tagged 'document' either, so this only redirects the exact case
    # being worked around here, never breaks the terminal once it's
    # actually embedded. Deliberately a plain Nginx-level redirect (this
    # part), separate from the sub_filter injection below - keeping them
    # independent means a problem with one never masks/compounds with a
    # problem in the other.
    if (\$http_sec_fetch_dest = document) {
        return 302 /terminal;
    }
    auth_request /internal/terminal_auth.php;
    include ${NGINX_SNIPPETS}/proxy-params.conf;

    # Patches ttyd's OWN bundled frontend to stop it ever arming a
    # 'beforeunload' warning in the first place, by intercepting
    # addEventListener('beforeunload', ...) calls before ttyd's own
    # script runs. NOT the same technique as an earlier, reverted attempt
    # (see git history) that used Object.defineProperty to permanently
    # lock the window.onbeforeunload PROPERTY, hardcoding its getter to
    # always return null - that broke ttyd's reconnect logic, which
    # apparently reads/writes that exact property for its own
    # bookkeeping, sending the terminal into an unrecoverable
    # auto-refresh loop. This patch deliberately never touches
    # .onbeforeunload's read/write behavior at all - it only intercepts
    # NEW listener registrations for the 'beforeunload' event type via
    # the OTHER mechanism (addEventListener), which is a fully separate
    # code path from the property ttyd's reconnect logic depends on.
    # Accept-Encoding "" forces ttyd to answer uncompressed - sub_filter
    # operates on the raw response body and can't match text inside a
    # gzip-compressed stream. sub_filter_once on: only the very first
    # "<head>" (ttyd's own page shell) should ever match here.
    proxy_set_header Accept-Encoding "";
    sub_filter '<head>' '<head><script>(function(){var o=EventTarget.prototype.addEventListener;EventTarget.prototype.addEventListener=function(t,l,p){if(t==="beforeunload"){return;}return o.call(this,t,l,p);};window.onbeforeunload=null;})();</script>';
    sub_filter_once on;

    # No URI part after the host:port (deliberately no trailing slash) -
    # this makes nginx forward the ORIGINAL request URI unchanged
    # (including the /terminal/ prefix). ttyd is started with -b /terminal
    # (see module_terminal_systemd_unit) specifically because it needs to
    # see that same prefix to generate correct asset/WebSocket URLs - a
    # trailing slash here would strip the prefix before forwarding,
    # leaving ttyd unable to match anything and returning a bare 404
    # (confirmed on a real test server).
    proxy_pass http://127.0.0.1:${TERMINAL_PORT};
}
EOF

    log_ok "Snippet Nginx Terminal dibuat di ${NGINX_SNIPPETS}/includes/terminal.conf"

    # Reloading here picks up CONTENT changes to this snippet on a re-run
    # (e.g. this fix) as long as the panel vhost already includes it - it
    # does NOT solve the very-first-time chicken-and-egg (the panel vhost
    # itself only gains the `include` line the next time it's
    # regenerated), hence the log_warn below still applies for a truly
    # fresh setup.
    if nginx -t >>"$INSTALL_LOG_FILE" 2>&1; then
        systemctl reload nginx
    fi
    log_warn "Kalau ini pertama kali setup Terminal, jalankan 'sudo yp repair panel' sekali lagi setelah ini supaya vhost panel meng-include Terminal (sama seperti phpMyAdmin mode path)."

    state_mark "terminal:nginx_generated"
}

module_terminal_run_all() {
    module_terminal_install_packages || return 0
    module_terminal_check_userns
    module_terminal_create_user
    module_terminal_apply_acls
    module_terminal_write_rcfile
    module_terminal_systemd_unit
    module_terminal_generate_nginx
}
