#!/usr/bin/env bash
# ==============================================================================
# nodejs.sh - Install NVM, multiple Node.js versions and PM2 under a dedicated
#              'nodeapps' OS user. PM2 is the single process manager for every
#              Node.js application created through the panel.
# ==============================================================================

NODEAPPS_HOME="/home/nodeapps"
NVM_DIR="${NODEAPPS_HOME}/.nvm"
# Katalog versi (major) yang DIDUKUNG - bukan daftar yang dipasang. Instalasi
# baru hanya memasang SATU (NODE_INITIAL_VERSION); sisanya ditambah operator
# dari panel (Sistem > Node.js) atau 'sudo yp node add <major>'.
NODE_VERSIONS=("18" "20" "22" "24")
NODE_INITIAL_VERSION="22"
NODE_DEFAULT_VERSION="${NODE_INITIAL_VERSION}"

as_nodeapps() {
    # Run a command as the nodeapps user with NVM loaded into the shell
    # umask 002: PM2 daemon sockets stay ACL-writable for the panel Terminal.
    runuser -u nodeapps -- bash -lc "umask 002; export NVM_DIR='${NVM_DIR}'; [ -s \"\$NVM_DIR/nvm.sh\" ] && . \"\$NVM_DIR/nvm.sh\"; $*"
}

module_nodejs_install_nvm() {
    log_step "Install NVM untuk user nodeapps"

    if [[ -s "${NVM_DIR}/nvm.sh" ]]; then
        log_ok "NVM sudah terinstall di ${NVM_DIR}"
    else
        local nvm_version="v0.39.7"
        spinner_run "Download & install NVM ${nvm_version}" -- \
            runuser -u nodeapps -- bash -c "curl -o- https://raw.githubusercontent.com/nvm-sh/nvm/${nvm_version}/install.sh | bash"
    fi

    grep -q "NVM_DIR" "${NODEAPPS_HOME}/.bashrc" 2>/dev/null || {
        cat >> "${NODEAPPS_HOME}/.bashrc" <<EOF

export NVM_DIR="${NVM_DIR}"
[ -s "\$NVM_DIR/nvm.sh" ] && \. "\$NVM_DIR/nvm.sh"
[ -s "\$NVM_DIR/bash_completion" ] && \. "\$NVM_DIR/bash_completion"
EOF
        chown nodeapps:nodeapps "${NODEAPPS_HOME}/.bashrc"
    }

    state_mark "nodejs:nvm_installed"
}

# Major Node.js yang terpasang di nvm user nodeapps, satu per baris, urut naik
# (dari nama folder versions/node/vXX.Y.Z - tanpa memuat nvm).
module_nodejs_installed_majors() {
    local d
    for d in "${NVM_DIR}"/versions/node/v*; do
        [[ -d "$d" ]] || continue
        d=$(basename "$d")
        d="${d#v}"
        printf '%s\n' "${d%%.*}"
    done | sort -nu
}

# Major yang jadi default nvm (alias default) - kosong kalau belum diset.
module_nodejs_current_default() {
    local alias_file="${NVM_DIR}/alias/default" v
    [[ -f "$alias_file" ]] || return 1
    v=$(tr -d 'v \n' < "$alias_file")
    v="${v%%.*}"
    [[ "$v" =~ ^[0-9]+$ ]] || return 1
    printf '%s' "$v"
}

module_nodejs_install_versions() {
    log_step "Install Node.js"

    local installed=()
    mapfile -t installed < <(module_nodejs_installed_majors)

    # Server baru: pasang SATU versi. Server yang sudah punya Node.js tidak
    # pernah diisi versi lain oleh update - menambah versi adalah pilihan operator.
    if [[ ${#installed[@]} -eq 0 ]]; then
        local initial="$NODE_INITIAL_VERSION"
        ask initial "Versi Node.js yang dipasang saat instalasi (versi lain bisa ditambah nanti dari panel: Sistem)" "$NODE_INITIAL_VERSION"
        if [[ ! " ${NODE_VERSIONS[*]} " =~ " ${initial} " ]]; then
            log_warn "Versi ${initial} tidak didukung, memakai ${NODE_INITIAL_VERSION}"
            initial="$NODE_INITIAL_VERSION"
        fi
        spinner_run "Install Node.js ${initial} via NVM" -- as_nodeapps "nvm install ${initial}"
        mapfile -t installed < <(module_nodejs_installed_majors)
        NODE_DEFAULT_VERSION="$initial"
    else
        log_ok "Node.js terpasang: ${installed[*]} - lewati"
        NODE_DEFAULT_VERSION=$(module_nodejs_current_default || true)
        [[ -n "$NODE_DEFAULT_VERSION" ]] || NODE_DEFAULT_VERSION="${installed[-1]}"
    fi

    module_nodejs_set_default_alias "$NODE_DEFAULT_VERSION" || \
        log_warn "Gagal set alias default Node.js, gunakan versi tertinggi yang terinstall"

    export NODE_DEFAULT_VERSION
    state_mark "nodejs:versions_installed"
}

# Hanya mengatur alias default nvm - tanpa memasang pm2/startup (lihat
# module_nodejs_set_default untuk alur lengkap saat default DIGANTI).
module_nodejs_set_default_alias() {
    local major="$1"
    as_nodeapps "nvm alias default ${major}" >>"$INSTALL_LOG_FILE" 2>&1
}

# Tambah satu major Node.js (dari panel / 'yp node add'). Tidak mengubah default.
module_nodejs_add_version() {
    local major="$1"
    if [[ ! " ${NODE_VERSIONS[*]} " =~ " ${major} " ]]; then
        log_error "Versi Node.js tidak didukung: ${major} (pilihan: ${NODE_VERSIONS[*]})"
        return 1
    fi
    if module_nodejs_installed_majors | grep -qx "$major"; then
        log_ok "Node.js ${major} sudah terpasang"
        return 0
    fi
    spinner_run "Install Node.js ${major} via NVM" -- as_nodeapps "nvm install ${major}" || return 1
    log_ok "Node.js ${major} terpasang. Sekarang bisa dipilih saat membuat/mengedit aplikasi Node.js."
}

# Update ke patch terbaru dari satu major (atau semua). Paket global (mis. pm2)
# dibawa ke versi baru lewat --reinstall-packages-from. Bila major itu adalah
# default, daemon PM2 + unit startup systemd diperbarui supaya memakai binary baru.
module_nodejs_update_versions() {
    local target="${1:-all}" majors=() m
    if [[ "$target" == "all" ]]; then
        mapfile -t majors < <(module_nodejs_installed_majors)
    else
        module_nodejs_installed_majors | grep -qx "$target" || { log_error "Node.js ${target} belum terpasang"; return 1; }
        majors=("$target")
    fi
    [[ ${#majors[@]} -gt 0 ]] || { log_error "Tidak ada Node.js yang terpasang"; return 1; }

    local default_major touched_default=0 rc=0
    default_major=$(module_nodejs_current_default || true)
    for m in "${majors[@]}"; do
        local old
        old=$(as_nodeapps "nvm version ${m}" 2>/dev/null | tail -1)
        if spinner_run "Update Node.js ${m} (dari ${old:-?}) ke patch terbaru" -- \
            as_nodeapps "nvm install ${m} --reinstall-packages-from=${m} --latest-npm"; then
            [[ "$m" == "$default_major" ]] && touched_default=1
        else
            rc=1
        fi
    done

    if [[ "$touched_default" == "1" ]]; then
        module_nodejs_refresh_pm2
    fi
    return "$rc"
}

# Setelah versi default berubah/diupdate: pastikan pm2 ada di versi itu, restart
# daemon PM2 (pm2 update - proses tersimpan dijalankan ulang) dan perbarui unit
# systemd karena path binary node/pm2 ada di dalamnya.
module_nodejs_refresh_pm2() {
    if ! as_nodeapps "command -v pm2 >/dev/null 2>&1"; then
        spinner_run "npm install -g pm2 (versi default baru)" -- as_nodeapps "npm install -g pm2" || return 1
    fi
    as_nodeapps "pm2 update" >>"$INSTALL_LOG_FILE" 2>&1 || log_warn "pm2 update gagal"
    module_nodejs_configure_startup || true
}

# Ganti Node.js default (yang dipakai daemon PM2 dan app tanpa versi khusus).
module_nodejs_set_default() {
    local major="$1"
    module_nodejs_installed_majors | grep -qx "$major" || { log_error "Node.js ${major} belum terpasang - tambahkan dulu."; return 1; }
    module_nodejs_set_default_alias "$major" || { log_error "Gagal set alias default ke ${major}"; return 1; }
    NODE_DEFAULT_VERSION="$major"
    export NODE_DEFAULT_VERSION
    module_nodejs_refresh_pm2
    log_ok "Node.js default: ${major}"
}

module_nodejs_install_pm2() {
    log_step "Install PM2 (process manager global untuk nodeapps)"

    if as_nodeapps "command -v pm2 >/dev/null 2>&1"; then
        log_ok "PM2 sudah terinstall"
    else
        spinner_run "npm install -g pm2" -- as_nodeapps "npm install -g pm2"
    fi

    mkdir -p "${NODEAPPS_HOME}/apps"
    chown -R nodeapps:nodeapps "${NODEAPPS_HOME}/apps"

    state_mark "nodejs:pm2_installed"
}

module_nodejs_configure_startup() {
    log_step "Konfigurasi PM2 startup (auto-run setelah reboot)"

    local node_bin_dir
    node_bin_dir=$(as_nodeapps "dirname \$(nvm which default)" 2>/dev/null | tail -1)

    if [[ -z "$node_bin_dir" ]]; then
        log_warn "Tidak dapat menentukan path Node.js default, startup PM2 dilewati"
        return 1
    fi

    local startup_cmd
    startup_cmd=$(as_nodeapps "pm2 startup systemd -u nodeapps --hp ${NODEAPPS_HOME} 2>&1 | grep '^sudo ' || true")

    if [[ -n "$startup_cmd" ]]; then
        # Strip the leading "sudo " since we are already root
        local exec_cmd="${startup_cmd#sudo }"
        spinner_run "Mengaktifkan systemd unit PM2" -- bash -c "$exec_cmd"
    else
        log_warn "PM2 tidak menghasilkan perintah startup baru (mungkin sudah dikonfigurasi)"
    fi

    as_nodeapps "pm2 save" >>"$INSTALL_LOG_FILE" 2>&1 || true

    if service_exists "pm2-nodeapps"; then
        service_enable_now "pm2-nodeapps"
    fi

    log_ok "PM2 dikonfigurasi untuk autostart setelah reboot"
    state_mark "nodejs:pm2_startup"
}

module_nodejs_verify() {
    log_step "Verifikasi instalasi Node.js & PM2"
    local nv pv
    nv=$(as_nodeapps "node -v" 2>/dev/null | tail -1)
    pv=$(as_nodeapps "pm2 -v" 2>/dev/null | tail -1)
    log_info "Node.js aktif: ${nv:-unknown}"
    log_info "PM2 version : ${pv:-unknown}"
    as_nodeapps "pm2 list" >>"$INSTALL_LOG_FILE" 2>&1 || true
}

module_nodejs_run_all() {
    module_nodejs_install_nvm
    module_nodejs_install_versions
    module_nodejs_install_pm2
    module_nodejs_configure_startup
    module_nodejs_verify
}
