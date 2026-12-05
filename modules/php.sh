#!/usr/bin/env bash
# ==============================================================================
# php.sh - Install multiple parallel PHP-FPM versions with common extensions
# ==============================================================================

# Katalog versi yang DIDUKUNG - bukan daftar yang dipasang. Instalasi baru hanya
# memasang SATU versi (PHP_INITIAL_VERSION); versi lain ditambah belakangan dari
# panel (Sistem > PHP) atau 'sudo yp php add <versi>'.
PHP_VERSIONS=("7.4" "8.0" "8.1" "8.2" "8.3" "8.4")
PHP_INITIAL_VERSION="8.3"
PHP_EXTENSIONS=(bcmath curl fpm gd intl mbstring mysql opcache readline soap sqlite3 xml zip)
PHP_OPTIONAL_EXTENSIONS=(redis imagick)
# Ekstensi tambahan yang bisa dipasang/dihapus dari panel (paket php<versi>-<nama>).
# Ekstensi inti (PHP_EXTENSIONS) tidak boleh dihapus karena dipakai panel & situs.
PHP_EXTRA_EXTENSIONS=(apcu bz2 gmp imagick imap ldap memcached mongodb pgsql redis snmp ssh2 tidy xdebug yaml)
PHP_INSTALLED_VERSIONS=()

module_php_add_repo() {
    log_step "Menambahkan repository PHP (ondrej/php PPA)"

    if grep -Rq "ondrej/php" /etc/apt/sources.list.d/ 2>/dev/null; then
        log_ok "Repository ondrej/php sudah terdaftar"
    else
        spinner_run "add-apt-repository ppa:ondrej/php" -- add-apt-repository -y ppa:ondrej/php
        spinner_run "apt-get update setelah menambah PPA" -- apt-get update -y
    fi
    state_mark "php:repo_added"
}

module_php_install_version() {
    local version="$1"
    log_info "Memproses PHP ${version} ..."

    local pkg_list=("php${version}")
    local ext
    for ext in "${PHP_EXTENSIONS[@]}"; do
        pkg_list+=("php${version}-${ext}")
    done

    # Probe availability first so one missing package doesn't abort the whole run
    local available_pkgs=()
    for pkg in "${pkg_list[@]}"; do
        if apt-cache show "$pkg" >/dev/null 2>&1; then
            available_pkgs+=("$pkg")
        else
            log_warn "Package tidak tersedia untuk PHP ${version}: ${pkg} (dilewati)"
        fi
    done

    if [[ ${#available_pkgs[@]} -eq 0 ]]; then
        log_warn "PHP ${version} tidak tersedia di repository untuk distro ini, dilewati"
        return 1
    fi

    if ! apt_install "${available_pkgs[@]}"; then
        log_warn "Sebagian package PHP ${version} gagal terinstall"
        return 1
    fi

    # Optional extensions - best effort, never fatal
    for ext in "${PHP_OPTIONAL_EXTENSIONS[@]}"; do
        local pkg="php${version}-${ext}"
        if apt-cache show "$pkg" >/dev/null 2>&1; then
            apt_install "$pkg" || log_warn "Gagal install extension opsional ${pkg}"
        fi
    done

    if ! pkg_installed "php${version}-fpm"; then
        log_warn "php${version}-fpm tidak berhasil terinstall, versi ini tidak akan diaktifkan"
        return 1
    fi

    module_php_configure_pool "$version"
    service_enable_now "php${version}-fpm"

    PHP_INSTALLED_VERSIONS+=("$version")
    log_ok "PHP ${version} siap (php${version}-fpm)"
    state_mark "php:installed:${version}"
    return 0
}

module_php_configure_pool() {
    local version="$1"
    local pool_conf="/etc/php/${version}/fpm/pool.d/www.conf"
    [[ -f "$pool_conf" ]] || return 0

    backup_path "$pool_conf"

    # Sensible production-ready defaults, applied idempotently
    sed -i \
        -e "s/^;\?pm\.max_children.*/pm.max_children = 20/" \
        -e "s/^;\?pm\.start_servers.*/pm.start_servers = 4/" \
        -e "s/^;\?pm\.min_spare_servers.*/pm.min_spare_servers = 2/" \
        -e "s/^;\?pm\.max_spare_servers.*/pm.max_spare_servers = 8/" \
        -e "s/^;\?pm\.max_requests.*/pm.max_requests = 500/" \
        "$pool_conf"

    local ini_file="/etc/php/${version}/fpm/php.ini"
    if [[ -f "$ini_file" ]]; then
        backup_path "$ini_file"
        sed -i \
            -e "s/^expose_php.*/expose_php = Off/" \
            -e "s/^upload_max_filesize.*/upload_max_filesize = 64M/" \
            -e "s/^post_max_size.*/post_max_size = 64M/" \
            -e "s/^;\?cgi\.fix_pathinfo.*/cgi.fix_pathinfo = 0/" \
            "$ini_file"
    fi
}

module_php_ensure_extensions() {
    # Handles the case where PHP_EXTENSIONS grows a new entry (e.g. sqlite3
    # for DbCredentialsStore) after a version was already installed on a
    # server - module_php_run_all's "already installed, lewati" branch used
    # to skip package installation entirely for such versions, so the new
    # extension would silently never arrive no matter how many times
    # 'update.sh'/'yp custom-build php' ran. apt_install() only touches
    # packages that aren't already present, so this is a cheap no-op when
    # nothing is missing.
    local version="$1"
    local missing=()
    local ext pkg
    for ext in "${PHP_EXTENSIONS[@]}"; do
        pkg="php${version}-${ext}"
        apt-cache show "$pkg" >/dev/null 2>&1 || continue
        pkg_installed "$pkg" || missing+=("$pkg")
    done

    [[ ${#missing[@]} -eq 0 ]] && return 0

    log_info "PHP ${version}: extension baru terdeteksi, memasang: ${missing[*]}"
    if apt_install "${missing[@]}"; then
        systemctl restart "php${version}-fpm" 2>/dev/null || true
        log_ok "Extension PHP ${version} dilengkapi: ${missing[*]}"
    else
        log_warn "Gagal memasang sebagian extension PHP ${version}: ${missing[*]}"
    fi
}

# ---------------------------------------------------------------------------
# php2shell - CVE-2026-109618 + CVE-2026-109619 (dirilis 21 Okt 2026,
# CVSS v4 9.2, RCE tanpa autentikasi, detail bocor sehari sebelumnya).
#
#   109618: alokasi memori gagal di tengah parsing request (nama field form
#           raksasa / multipart yang menghabiskan memory_limit) meninggalkan
#           bucket $_POST setengah jadi yang lalu "dibersihkan" sebagai data
#           valid.
#   109619: state dari request sebelumnya di worker yang sama menunjuk ke
#           memori yang sudah di-free - dieksploitasi lewat session upload
#           progress (AKTIF secara default, jalan bahkan tanpa
#           session_start()) dan, khusus 8.5, fatal_error_backtraces.
#
# Server ini hanya PHP-FPM di belakang Nginx (tidak ada mod_php) - jalur
# eksploit 109618 yang sudah didemonstrasikan butuh mod_php (FPM mematikan
# worker saat startup gagal), tapi jalur session/upload-progress 109619
# terkonfirmasi juga di FPM. Satu-satunya perbaikan tuntas: versi upstream
# di PHP2SHELL_FIXED_VERSION, atau paket distro/PPA yang mem-backport
# keduanya (7.4/8.0/8.1 sudah EOL - upstream hanya merilis patch sumber).
#
# Sengaja TIDAK diterapkan: memory_limit=-1 (mitigasi 109618 versi advisory)
# - di server multi-situs, satu skrip bocor memori bisa menghabiskan RAM
# seluruh server, dan jalur yang dimitigasinya sudah tertutup di FPM.
# ---------------------------------------------------------------------------
# -g: php.sh is sourced from INSIDE a function by yp (cmd_custom_build,
# cmd_php_security) - a plain `declare -A` there would be local to that
# function call, not a module-level constant.
declare -gA PHP2SHELL_FIXED_VERSION=([8.2]=8.2.35 [8.3]=8.3.36 [8.4]=8.4.27 [8.5]=8.5.12)
PHP2SHELL_INI_NAME="99-yuuka-php2shell.ini"

# Versi yang php-fpm-nya benar-benar terpasang - dipakai saat dipanggil di
# luar module_php_run_all (yp php-security), di mana PHP_INSTALLED_VERSIONS
# belum terisi.
module_php_detect_installed_versions() {
    local v
    for v in "${PHP_VERSIONS[@]}"; do
        pkg_installed "php${v}-fpm" && echo "$v"
    done
}

# Versi upstream dari paket terpasang, mis. "8.3.36-1+ubuntu24.04.1+deb.sury.org+1"
# -> "8.3.36" (epoch "1:" dan revisi Debian/PPA dibuang).
module_php_upstream_version() {
    local pkg_ver
    pkg_ver=$(dpkg-query -W -f='${Version}' "php${1}-fpm" 2>/dev/null) || return 1
    [[ -n "$pkg_ver" ]] || return 1
    pkg_ver="${pkg_ver#*:}"
    printf '%s' "${pkg_ver%%[-+~]*}"
}

# patched | backport | vulnerable | unknown
#   patched    - versi upstream >= versi perbaikan resmi
#   backport   - changelog paket menyebut kedua CVE (PPA/distro mem-backport
#                tanpa menaikkan versi upstream - satu-satunya jalan untuk
#                7.4/8.0/8.1)
#   vulnerable - versi lebih lama & tidak ada bukti backport
#   unknown    - cabang EOL dan changelog tidak tersedia (image Ubuntu
#                "minimized" membuang /usr/share/doc), jadi tidak bisa
#                dipastikan
module_php_php2shell_state() {
    local version="$1" upstream fixed cl has_changelog=0
    upstream=$(module_php_upstream_version "$version") || { echo unknown; return; }
    fixed="${PHP2SHELL_FIXED_VERSION[$version]:-}"
    if [[ -n "$fixed" ]] && dpkg --compare-versions "$upstream" ge "$fixed"; then
        echo patched; return
    fi
    for cl in "/usr/share/doc/php${version}-fpm/changelog.Debian.gz" "/usr/share/doc/php${version}-common/changelog.Debian.gz"; do
        [[ -f "$cl" ]] || continue
        has_changelog=1
        if zgrep -q 'CVE-2026-109618' "$cl" && zgrep -q 'CVE-2026-109619' "$cl"; then
            echo backport; return
        fi
    done
    if [[ -n "$fixed" || "$has_changelog" == "1" ]]; then
        echo vulnerable
    else
        echo unknown
    fi
}

# Config-level mitigasi yang tetap berguna walau sudah dipatch (defense in
# depth) - conf.d berlaku untuk SEMUA pool versi itu (www/panel/phpmyadmin).
# Harus di config yang dimuat SEBELUM request di-parse: ini_set() dan
# .user.ini aplikasi datang terlambat, jadi juga tidak bisa dipakai situs
# untuk menyalakannya kembali sebelum fase parsing. Fitur yang dimatikan
# hanya progress bar upload berbasis session (jarang dipakai); upload-nya
# sendiri tetap jalan normal. Return 0 kalau file berubah (perlu restart).
module_php_php2shell_harden() {
    local version="$1"
    local conf_dir="/etc/php/${version}/fpm/conf.d"
    [[ -d "$conf_dir" ]] || return 1

    local backtraces=""
    if dpkg --compare-versions "$version" ge 8.5; then
        backtraces=$'\n; Jalur 109619 khusus PHP 8.5 (backtrace fatal error).\nfatal_error_backtraces = 0'
    fi

    write_file_if_changed "${conf_dir}/${PHP2SHELL_INI_NAME}" <<EOF
; Dikelola oleh modules/php.sh (Yuuka Panel) - jangan diedit manual.
; Mitigasi php2shell: CVE-2026-109618 / CVE-2026-109619.
; Jalur 109619 lewat session upload progress (default aktif, jalan tanpa
; session_start()). Tetap dipasang setelah PHP dipatch sebagai lapisan
; pertahanan tambahan.
session.upload_progress.enabled = 0${backtraces}
EOF
}

# Hanya meng-upgrade paket php<versi>* yang SUDAH terpasang (--only-upgrade
# tidak pernah memasang paket baru), config yang sudah disesuaikan installer
# (php.ini, www.conf) dipertahankan lewat --force-confold.
module_php_php2shell_upgrade() {
    local pkgs=() v pkg
    for v in "$@"; do
        while IFS= read -r pkg; do
            [[ -n "$pkg" ]] && pkgs+=("$pkg")
        done < <(dpkg-query -W -f='${db:Status-Abbrev} ${Package}\n' "php${v}*" 2>/dev/null | awk '$1 == "ii" {print $2}')
    done
    [[ ${#pkgs[@]} -gt 0 ]] || return 0

    spinner_run "apt-get update (cek patch PHP terbaru)" -- module_php_apt_noninteractive update -y || return 1

    # Not behind spinner_run: ~15 packages x every installed PHP version,
    # each php-fpm restarted by its own maintainer script, is legitimately
    # several minutes - a silent spinner that long is indistinguishable from
    # a hang (reported live). Progress lines are shown, the full output still
    # goes to the install log.
    log_info "Upgrade ${#pkgs[@]} paket PHP terpasang - bisa beberapa menit (setiap PHP-FPM ikut di-restart oleh paketnya):"
    module_php_apt_noninteractive install -y --only-upgrade --no-remove "${pkgs[@]}" 2>&1 \
        | tee -a "$INSTALL_LOG_FILE" \
        | grep --line-buffered -E '^(Get:[0-9]+ |Unpacking |Setting up |E: |W: )' \
        | sed -u 's/^/    /'
    local rc=${PIPESTATUS[0]}
    if [[ "$rc" -ne 0 ]]; then
        log_error "Upgrade paket PHP gagal (exit ${rc}) - detail lengkap di ${INSTALL_LOG_FILE}"
        return 1
    fi
    log_ok "Upgrade paket PHP selesai"
}

# apt-get with every prompt source on Ubuntu's path closed, plus stdin from
# /dev/null so anything that still asks fails fast instead of waiting -
# these calls run with stdout captured (spinner_run / pipe), so a question
# would be written somewhere invisible and block on the operator's terminal
# forever (reported live: update.sh "stuck" right after apt-get update).
#   DEBIAN_FRONTEND        debconf questions
#   --force-conf{def,old}  dpkg conffile prompts (keep the local version)
#   UCF_FORCE_CONFFOLD     php.ini is ucf-managed, not a dpkg conffile, and
#                          module_php_configure_pool edits it - keep ours
#   NEEDRESTART_*          Ubuntu's post-upgrade "restart which services?"
#                          dialog (php-fpm is restarted explicitly anyway)
#   DPkg::Lock::Timeout    wait up to 5 min for unattended-upgrades' lock
#                          instead of failing right away
# --no-remove (install only): an upgrade that would need to REMOVE a
# package aborts instead of -y silently accepting it.
module_php_apt_noninteractive() {
    env DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=a NEEDRESTART_SUSPEND=1 UCF_FORCE_CONFFOLD=1 \
        apt-get -o DPkg::Lock::Timeout=300 \
        -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold "$@" </dev/null
}

# Satu baris status per versi + petunjuk tindakan. Return = jumlah versi
# yang belum aman (vulnerable/unknown) supaya pemanggil bisa memberi
# ringkasan/exit code.
module_php_php2shell_report() {
    local not_safe=0 v state upstream mitig
    for v in "$@"; do
        state=$(module_php_php2shell_state "$v")
        upstream=$(module_php_upstream_version "$v" || echo '?')
        if [[ -f "/etc/php/${v}/fpm/conf.d/${PHP2SHELL_INI_NAME}" ]]; then mitig="mitigasi config aktif"; else mitig="mitigasi config BELUM ada"; fi
        case "$state" in
            patched)  log_ok   "PHP ${v} (${upstream}): sudah dipatch (>= ${PHP2SHELL_FIXED_VERSION[$v]}), ${mitig}" ;;
            backport) log_ok   "PHP ${v} (${upstream}): patch backport terdeteksi di changelog paket, ${mitig}" ;;
            vulnerable)
                not_safe=$((not_safe + 1))
                if [[ -n "${PHP2SHELL_FIXED_VERSION[$v]:-}" ]]; then
                    log_warn "PHP ${v} (${upstream}): MASIH RENTAN - butuh ${PHP2SHELL_FIXED_VERSION[$v]}, belum tersedia di repository. ${mitig}. Coba lagi nanti: sudo yp php-security"
                else
                    log_warn "PHP ${v} (${upstream}): MASIH RENTAN - cabang EOL tanpa backport. ${mitig}. Pindahkan situs ke PHP 8.2+ (Website > Settings > Umum)"
                fi
                ;;
            *)
                not_safe=$((not_safe + 1))
                log_warn "PHP ${v} (${upstream}): status patch TIDAK BISA dipastikan (cabang EOL, changelog paket tidak ada). ${mitig}. Anggap rentan - pindahkan situs ke PHP 8.2+"
                ;;
        esac
    done
    return "$not_safe"
}

# Indikator kompromi dari advisory (log + proses) - informatif saja, tidak
# mengubah apa pun. Kecocokan bukan bukti pasti (OOM/segfault juga terjadi
# di beban normal), jadi ditandai "periksa", bukan "terinfeksi".
module_php_php2shell_ioc_scan() {
    log_step "Memeriksa indikator eksploitasi php2shell (informatif)"
    local hits
    hits=$(grep -h 'Allowed memory size' /var/log/nginx/*error.log /opt/server-panel/storage/logs/*.log 2>/dev/null | grep -c 'Unknown on line 0' || true)
    if [[ "${hits:-0}" -gt 0 ]]; then
        log_warn "${hits} baris 'Allowed memory size ... Unknown on line 0' di log error (kehabisan memori SAAT PARSING request - pola eksploit 109618). Periksa: grep -h 'Unknown on line 0' /var/log/nginx/*error.log"
    else
        log_ok "Tidak ada pola OOM saat parsing request di log error Nginx/panel"
    fi
    hits=$(cat /var/log/php*-fpm.log 2>/dev/null | grep -cE 'SIGSEGV|signal 11' || true)
    if [[ "${hits:-0}" -gt 0 ]]; then
        log_warn "${hits} crash worker PHP-FPM (SIGSEGV) di /var/log/php*-fpm.log - bisa jadi percobaan eksploit yang gagal. Periksa waktunya: grep -h SIGSEGV /var/log/php*-fpm.log"
    else
        log_ok "Tidak ada crash worker PHP-FPM (SIGSEGV)"
    fi
    # Shell yang induknya worker php-fpm = bukti paling langsung menurut
    # advisory. 'sudo' sengaja dikecualikan: panel sendiri memanggil
    # panel-exec.sh lewat sudo dari pool-nya (Executor.php).
    local shells
    shells=$(ps -eo pid=,ppid=,user=,comm= 2>/dev/null | awk '
        { pid[NR] = $1; ppid[NR] = $2; user[NR] = $3; comm[NR] = $4; name[$1] = $4 }
        END {
            for (i = 1; i <= NR; i++)
                if (comm[i] ~ /^(sh|bash|dash|zsh|nc|ncat|socat|perl|python3?)$/ && name[ppid[i]] ~ /^php-fpm/)
                    print "    pid " pid[i] " (" comm[i] ", user " user[i] ") dari php-fpm pid " ppid[i]
        }' || true)
    if [[ -n "$shells" ]]; then
        log_warn "Ada shell/interpreter yang dijalankan langsung oleh worker PHP-FPM - periksa apakah memang wajar untuk situs itu:"
        echo "$shells"
    else
        log_ok "Tidak ada shell yang sedang dijalankan oleh worker PHP-FPM"
    fi
}

# Alur lengkap: upgrade -> hardening -> restart pool yang berubah -> laporan.
module_php_php2shell_mitigate() {
    local versions=("$@")
    [[ ${#versions[@]} -gt 0 ]] || return 0
    log_step "Mitigasi php2shell (CVE-2026-109618, CVE-2026-109619)"

    local -A before=()
    local v
    for v in "${versions[@]}"; do
        before[$v]=$(dpkg-query -W -f='${Version}' "php${v}-fpm" 2>/dev/null || true)
    done

    module_php_php2shell_upgrade "${versions[@]}" || log_warn "Upgrade paket PHP gagal sebagian - mitigasi config tetap diterapkan, cek log di atas"

    for v in "${versions[@]}"; do
        local changed=0 after
        module_php_php2shell_harden "$v" && changed=1
        after=$(dpkg-query -W -f='${Version}' "php${v}-fpm" 2>/dev/null || true)
        [[ "$after" != "${before[$v]}" ]] && changed=1
        # Semua worker WAJIB direstart - state basi (109619) hidup di worker
        # yang sudah jalan, dan ini baru terbaca saat worker start.
        if [[ "$changed" == "1" ]]; then
            if systemctl restart "php${v}-fpm" >>"$INSTALL_LOG_FILE" 2>&1; then
                log_ok "php${v}-fpm direstart (paket/konfigurasi baru aktif)"
            else
                log_error "Gagal restart php${v}-fpm - cek: journalctl -u php${v}-fpm -n 50"
            fi
        fi
    done

    local not_safe=0
    module_php_php2shell_report "${versions[@]}" || not_safe=$?
    if [[ "$not_safe" -gt 0 ]]; then
        log_warn "${not_safe} versi PHP belum aman dari php2shell. Selama itu, aktifkan BasicAuth panel (Settings > Umum atau 'sudo yp basicauth') supaya request tanpa kredensial ditolak Nginx sebelum sempat di-parse PHP."
    fi
    return 0
}

# Versi PHP CLI default saat ini, dibaca dari update-alternatives ("8.3"), atau kosong.
module_php_current_default() {
    local target
    target=$(readlink -f /etc/alternatives/php 2>/dev/null) || return 1
    target=$(basename "$target")
    [[ "$target" =~ ^php([0-9]+\.[0-9]+)$ ]] || return 1
    printf '%s' "${BASH_REMATCH[1]}"
}

# Versi yang terpasang (php-fpm-nya ada), satu per baris, urut naik.
module_php_installed_list() {
    module_php_detect_installed_versions | sort -V
}

module_php_set_default() {
    local version="$1"
    if [[ ! " ${PHP_VERSIONS[*]} " =~ " ${version} " ]]; then
        log_error "Versi PHP tidak dikenal: ${version}"
        return 1
    fi
    if ! pkg_installed "php${version}-fpm" || [[ ! -x "/usr/bin/php${version}" ]]; then
        log_error "PHP ${version} belum terpasang - tambahkan dulu."
        return 1
    fi
    if ! update-alternatives --set php "/usr/bin/php${version}" >>"$INSTALL_LOG_FILE" 2>&1; then
        log_error "update-alternatives gagal mengganti php ke ${version}"
        return 1
    fi
    PHP_DEFAULT_VERSION="$version"
    export PHP_DEFAULT_VERSION
    log_ok "PHP CLI default: ${version}"
    state_mark "php:default_selected"
}

module_php_select_default() {
    log_step "Memilih versi PHP default"

    if [[ ${#PHP_INSTALLED_VERSIONS[@]} -eq 0 ]]; then
        log_warn "Tidak ada versi PHP yang berhasil diinstall, lewati pemilihan default"
        return 0
    fi

    # Satu versi = otomatis default. Banyak versi: pilihan yang SUDAH ada
    # (dari panel / yp php default) dipertahankan - update.sh tidak boleh
    # menimpa pilihan operator tiap kali dijalankan.
    local chosen current
    current=$(module_php_current_default || true)
    if [[ ${#PHP_INSTALLED_VERSIONS[@]} -eq 1 ]]; then
        chosen="${PHP_INSTALLED_VERSIONS[0]}"
    elif [[ -n "$current" && " ${PHP_INSTALLED_VERSIONS[*]} " =~ " ${current} " ]]; then
        chosen="$current"
    else
        echo -e "${C_DIM}Versi PHP yang terinstall: ${PHP_INSTALLED_VERSIONS[*]}${C_RESET}"
        local recommended="${PHP_INSTALLED_VERSIONS[-1]}"
        ask chosen "Pilih versi PHP default untuk CLI & phpMyAdmin" "$recommended"
        if [[ ! " ${PHP_INSTALLED_VERSIONS[*]} " =~ " ${chosen} " ]]; then
            log_warn "Versi ${chosen} tidak valid, menggunakan ${recommended}"
            chosen="$recommended"
        fi
    fi

    module_php_set_default "$chosen" || true
    PHP_DEFAULT_VERSION="$chosen"
    export PHP_DEFAULT_VERSION
}

# Tambah satu versi PHP (dari panel / 'yp php add'): repo -> paket + ekstensi ->
# hardening php2shell -> restart. Tidak mengubah default.
module_php_add_version() {
    local version="$1"
    if [[ ! " ${PHP_VERSIONS[*]} " =~ " ${version} " ]]; then
        log_error "Versi PHP tidak didukung: ${version} (pilihan: ${PHP_VERSIONS[*]})"
        return 1
    fi
    if pkg_installed "php${version}-fpm"; then
        log_ok "PHP ${version} sudah terpasang"
        return 0
    fi
    module_php_add_repo
    PHP_INSTALLED_VERSIONS=()
    module_php_install_version "$version" || { log_error "Gagal memasang PHP ${version}"; return 1; }
    module_php_php2shell_mitigate "$version"
    log_ok "PHP ${version} terpasang. Sekarang bisa dipilih saat membuat/mengedit Website."
}

# Pasang / hapus satu ekstensi PHP (paket php<versi>-<ekstensi>) lalu restart FPM.
module_php_ext_install() {
    local version="$1" ext="$2" pkg
    pkg="php${version}-${ext}"
    pkg_installed "php${version}-fpm" || { log_error "PHP ${version} belum terpasang"; return 1; }
    [[ " ${PHP_EXTENSIONS[*]} ${PHP_EXTRA_EXTENSIONS[*]} " =~ " ${ext} " ]] || { log_error "Ekstensi tidak dikenal: ${ext}"; return 1; }
    if pkg_installed "$pkg"; then log_ok "${pkg} sudah terpasang"; return 0; fi
    apt-cache show "$pkg" >/dev/null 2>&1 || { log_error "Paket ${pkg} tidak tersedia di repository"; return 1; }
    apt_install "$pkg" || { log_error "Gagal memasang ${pkg}"; return 1; }
    systemctl restart "php${version}-fpm" 2>/dev/null || true
    log_ok "Ekstensi ${ext} terpasang untuk PHP ${version}"
}

module_php_ext_remove() {
    local version="$1" ext="$2" pkg
    pkg="php${version}-${ext}"
    [[ " ${PHP_EXTRA_EXTENSIONS[*]} " =~ " ${ext} " ]] || { log_error "Ekstensi ${ext} adalah ekstensi inti dan tidak boleh dihapus"; return 1; }
    pkg_installed "$pkg" || { log_ok "${pkg} memang belum terpasang"; return 0; }
    DEBIAN_FRONTEND=noninteractive apt-get remove -y "$pkg" || { log_error "Gagal menghapus ${pkg}"; return 1; }
    systemctl restart "php${version}-fpm" 2>/dev/null || true
    log_ok "Ekstensi ${ext} dihapus dari PHP ${version}"
}

# Update paket PHP yang terpasang (patch terbaru dari repo): satu versi, atau semua.
module_php_update_versions() {
    local target="${1:-all}" versions=()
    if [[ "$target" == "all" ]]; then
        mapfile -t versions < <(module_php_installed_list)
    else
        pkg_installed "php${target}-fpm" || { log_error "PHP ${target} belum terpasang"; return 1; }
        versions=("$target")
    fi
    [[ ${#versions[@]} -gt 0 ]] || { log_error "Tidak ada PHP yang terpasang"; return 1; }
    module_php_php2shell_mitigate "${versions[@]}"
}

module_php_run_all() {
    log_step "Install PHP-FPM"
    module_php_add_repo

    PHP_INSTALLED_VERSIONS=()
    local v
    while IFS= read -r v; do
        [[ -n "$v" ]] || continue
        log_ok "PHP ${v} sudah terinstall, lewati"
        PHP_INSTALLED_VERSIONS+=("$v")
        state_mark "php:installed:${v}"
        module_php_ensure_extensions "$v"
    done < <(module_php_installed_list)

    # Server baru: pasang SATU versi saja. Server yang sudah punya PHP tidak
    # pernah diisi versi lain oleh update.sh - menambah versi adalah pilihan operator.
    if [[ ${#PHP_INSTALLED_VERSIONS[@]} -eq 0 ]]; then
        local initial="$PHP_INITIAL_VERSION"
        ask initial "Versi PHP yang dipasang saat instalasi (versi lain bisa ditambah nanti dari panel: Sistem)" "$PHP_INITIAL_VERSION"
        if [[ ! " ${PHP_VERSIONS[*]} " =~ " ${initial} " ]]; then
            log_warn "Versi ${initial} tidak didukung, memakai ${PHP_INITIAL_VERSION}"
            initial="$PHP_INITIAL_VERSION"
        fi
        module_php_install_version "$initial" || true
    fi

    if [[ ${#PHP_INSTALLED_VERSIONS[@]} -eq 0 ]]; then
        die "Tidak ada satupun versi PHP yang berhasil diinstall. Periksa koneksi internet / repository."
    fi

    # Every install/update/custom-build run re-checks for the php2shell
    # fix and re-applies the config mitigation - cheap no-op once patched
    # (apt has nothing to upgrade, ini unchanged -> no restart).
    module_php_php2shell_mitigate "${PHP_INSTALLED_VERSIONS[@]}"

    module_php_select_default
    export PHP_INSTALLED_VERSIONS
}
