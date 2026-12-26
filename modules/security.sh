#!/usr/bin/env bash
# =============================================================================
# Module: security.sh - Fail2ban (brute force SSH, login panel, WordPress)
#
# Konfigurasi jail dibuat oleh panel-exec.sh "security-f2b apply" (satu sumber
# yang sama dengan halaman Sistem > Keamanan Server dan 'yp security'), jadi
# modul ini hanya memasang paket lalu memanggilnya. Fail2ban berjalan sebagai
# root (perlu iptables/nftables) dan hanya membaca log - tidak menjalankan
# kode pengguna.
# =============================================================================

SECURITY_F2B_JAIL="/etc/fail2ban/jail.d/yuuka.local"

module_security_fail2ban_installed() {
    command -v fail2ban-client >/dev/null 2>&1
}

# Jail Yuuka sudah pernah dibuat (dipakai update.sh: jangan memasang Fail2ban
# di server yang pemiliknya sengaja tidak memakainya).
module_security_fail2ban_managed() {
    [[ -f "$SECURITY_F2B_JAIL" ]]
}

module_security_fail2ban_apply() {
    # PANEL_ROOT berasal dari panel.sh (di-source setelah modul ini).
    local exec_script="${PANEL_ROOT:-/opt/server-panel}/scripts/panel-exec.sh"
    [[ -f "$exec_script" ]] || { log_warn "panel-exec.sh belum ada - konfigurasi Fail2ban dilewati"; return 1; }
    local out rc=0
    out=$(bash "$exec_script" security-f2b apply 2>&1) || rc=$?
    printf '%s\n' "$out" >>"${INSTALL_LOG_FILE:-/dev/null}"
    if (( rc != 0 )); then
        log_warn "Konfigurasi Fail2ban gagal: $(tail -n 1 <<<"$out")"
        return 1
    fi
    log_ok "Fail2ban aktif (jail: sshd, yuuka-panel, yuuka-wordpress, recidive)"
}

module_security_fail2ban_install() {
    log_step "Fail2ban"
    if ! module_security_fail2ban_installed; then
        export DEBIAN_FRONTEND=noninteractive
        apt-get install -y -qq fail2ban python3-systemd >>"${INSTALL_LOG_FILE:-/dev/null}" 2>&1 \
            || { log_error "Gagal memasang paket fail2ban"; return 1; }
        log_ok "Paket fail2ban terpasang"
    fi
    module_security_fail2ban_apply
}

module_security_fail2ban_remove() {
    log_step "Hapus Fail2ban"
    if module_security_fail2ban_installed; then
        systemctl disable --now fail2ban >/dev/null 2>&1 || true
        export DEBIAN_FRONTEND=noninteractive
        apt-get purge -y -qq fail2ban >>"${INSTALL_LOG_FILE:-/dev/null}" 2>&1 || { log_error "Gagal menghapus paket fail2ban"; return 1; }
    fi
    rm -f "$SECURITY_F2B_JAIL" /etc/fail2ban/yuuka-panel.env \
        /etc/fail2ban/filter.d/yuuka-panel.conf /etc/fail2ban/filter.d/yuuka-wordpress.conf \
        /etc/fail2ban/action.d/yuuka-nginx-deny.conf
    # Daftar blokir Nginx dikosongkan (file include tetap ada supaya vhost
    # lama tidak rusak; isinya kosong = tidak memblokir apa pun).
    if [[ -d /etc/nginx/yuuka-banned ]]; then
        find /etc/nginx/yuuka-banned -maxdepth 1 -name '*.conf' -exec sh -c ': > "$1"' _ {} \;
        nginx -t >/dev/null 2>&1 && systemctl reload nginx >/dev/null 2>&1 || true
    fi
    log_ok "Fail2ban dihapus"
}

# install.sh: dipasang secara default (bisa ditolak di prompt).
module_security_run_all() {
    if confirm "Pasang Fail2ban (blokir otomatis brute force SSH, login panel & wp-login)?" "Y"; then
        module_security_fail2ban_install || return 1
    else
        log_info "Fail2ban dilewati - bisa dipasang nanti dari Sistem > Keamanan Server atau 'sudo yp security install fail2ban'"
    fi
    state_mark "security:fail2ban"
}

# update.sh: hanya menyegarkan file konfigurasi Yuuka bila sudah dipakai.
module_security_refresh() {
    if module_security_fail2ban_installed && module_security_fail2ban_managed; then
        module_security_fail2ban_apply || true
    fi
}
