#!/usr/bin/env bash
# ==============================================================================
# tools.sh - Tool CLI opsional (Composer, WP-CLI) yang dipasang atas pilihan
#            operator dari panel (Sistem > Tools) atau 'sudo yp tool ...'.
#            Tidak dipasang saat instalasi awal. Semuanya satu file PHAR di
#            /usr/local/bin, sehingga otomatis juga bisa dipakai di Terminal
#            panel (sandbox-nya me-mount /usr read-only).
# ==============================================================================

TOOLS_CATALOG=("composer" "wp-cli")
TOOLS_BIN_DIR="/usr/local/bin"

module_tools_binary_name() {
    case "$1" in
        composer) echo "composer" ;;
        wp-cli)   echo "wp" ;;
        *) return 1 ;;
    esac
}

module_tools_installed() {
    local bin
    bin=$(module_tools_binary_name "$1") || return 1
    [[ -x "${TOOLS_BIN_DIR}/${bin}" ]]
}

# Versi singkat untuk ditampilkan di panel ("2.8.4"), kosong bila belum terpasang.
module_tools_version() {
    module_tools_installed "$1" || return 0
    case "$1" in
        composer)
            COMPOSER_ALLOW_SUPERUSER=1 "${TOOLS_BIN_DIR}/composer" --version --no-ansi 2>/dev/null \
                | sed -nE 's/^Composer (version )?([0-9][^ ]*).*/\2/p' | head -1
            ;;
        wp-cli)
            "${TOOLS_BIN_DIR}/wp" --version --allow-root 2>/dev/null | sed -nE 's/^WP-CLI ([0-9][^ ]*).*/\1/p' | head -1
            ;;
    esac
}

module_tools_require_php() {
    command -v php >/dev/null 2>&1 || {
        log_error "PHP CLI belum terpasang - pasang/pilih versi PHP dulu."
        return 1
    }
}

# Composer menolak jalan tanpa HOME/COMPOSER_HOME (unit systemd dari panel tidak membawanya).
module_tools_composer_env() {
    export HOME="${HOME:-/root}"
    export COMPOSER_HOME="${COMPOSER_HOME:-${HOME}/.composer}"
    export COMPOSER_ALLOW_SUPERUSER=1
    mkdir -p "$COMPOSER_HOME" 2>/dev/null || true
}

module_tools_install_composer() {
    module_tools_composer_env
    module_tools_require_php || return 1
    apt_install unzip git curl ca-certificates || log_warn "Gagal memasang unzip/git/curl - Composer tetap dicoba"

    local tmp sig
    tmp=$(mktemp -d)
    # shellcheck disable=SC2064
    trap "rm -rf '${tmp}'" RETURN

    curl -fsSL https://getcomposer.org/installer -o "${tmp}/composer-setup.php" || { log_error "Gagal mengunduh installer Composer"; return 1; }
    sig=$(curl -fsSL https://composer.github.io/installer.sig | tr -d '[:space:]') || { log_error "Gagal mengunduh checksum Composer"; return 1; }
    if [[ -z "$sig" || "$(php -r "echo hash_file('sha384', '${tmp}/composer-setup.php');")" != "$sig" ]]; then
        log_error "Checksum installer Composer tidak cocok - dibatalkan"
        return 1
    fi
    php "${tmp}/composer-setup.php" --quiet --install-dir="$TOOLS_BIN_DIR" --filename=composer || { log_error "Installer Composer gagal"; return 1; }
    chmod 755 "${TOOLS_BIN_DIR}/composer"
}

module_tools_install_wpcli() {
    module_tools_require_php || return 1
    local tmp
    tmp=$(mktemp -d)
    # shellcheck disable=SC2064
    trap "rm -rf '${tmp}'" RETURN

    curl -fsSL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o "${tmp}/wp-cli.phar" || { log_error "Gagal mengunduh WP-CLI"; return 1; }
    php "${tmp}/wp-cli.phar" --info >/dev/null 2>&1 || { log_error "File WP-CLI yang diunduh tidak valid"; return 1; }
    install -m 755 "${tmp}/wp-cli.phar" "${TOOLS_BIN_DIR}/wp"
}

module_tools_install() {
    local tool="$1"
    [[ " ${TOOLS_CATALOG[*]} " =~ " ${tool} " ]] || { log_error "Tool tidak dikenal: ${tool} (pilihan: ${TOOLS_CATALOG[*]})"; return 1; }
    log_step "Memasang ${tool}"
    case "$tool" in
        composer) module_tools_install_composer || return 1 ;;
        wp-cli)   module_tools_install_wpcli || return 1 ;;
    esac
    log_ok "${tool} terpasang: $(module_tools_version "$tool")"
}

module_tools_update() {
    local tool="$1"
    module_tools_installed "$tool" || { log_error "${tool} belum terpasang"; return 1; }
    log_step "Update ${tool}"
    case "$tool" in
        composer)
            module_tools_composer_env
            "${TOOLS_BIN_DIR}/composer" self-update --no-interaction --no-ansi 2>&1 \
                || { log_error "composer self-update gagal"; return 1; }
            ;;
        wp-cli)
            module_tools_install_wpcli || return 1
            ;;
    esac
    log_ok "${tool} sekarang: $(module_tools_version "$tool")"
}

module_tools_remove() {
    local tool="$1" bin
    bin=$(module_tools_binary_name "$tool") || { log_error "Tool tidak dikenal: ${tool}"; return 1; }
    rm -f "${TOOLS_BIN_DIR}/${bin}"
    log_ok "${tool} dihapus"
}
