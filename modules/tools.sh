#!/usr/bin/env bash
# ==============================================================================
# tools.sh - Tool CLI opsional (Composer, WP-CLI, Go, Bun) yang dipasang atas
#            pilihan operator dari panel (Sistem > Tools) atau 'sudo yp tool ...'.
#            Tidak dipasang saat instalasi awal. Semuanya milik root di
#            /usr/local (bin, atau /usr/local/go untuk toolchain Go), sehingga
#            otomatis juga bisa dipakai di Terminal panel (sandbox-nya
#            me-mount /usr read-only) dan oleh aplikasi Go/Bun (user nodeapps).
# ==============================================================================

TOOLS_CATALOG=("composer" "wp-cli" "go" "bun")
TOOLS_GO_ROOT="/usr/local/go"
TOOLS_BIN_DIR="/usr/local/bin"

module_tools_binary_name() {
    case "$1" in
        composer) echo "composer" ;;
        wp-cli)   echo "wp" ;;
        go)       echo "go" ;;
        bun)      echo "bun" ;;
        *) return 1 ;;
    esac
}

module_tools_installed() {
    local bin
    bin=$(module_tools_binary_name "$1") || return 1
    [[ -x "${TOOLS_BIN_DIR}/${bin}" ]]
}

# Versi singkat untuk ditampilkan di panel ("2.8.4"), kosong bila belum terpasang.
# Semua tool di sini dijalankan sebagai ROOT: selalu dari "/" dan tanpa
# konfigurasi project. WP-CLI membaca wp-cli.yml (opsi `require:` memuat file
# PHP) dan Composer memuat plugin project dari folder aktif - tanpa ini,
# `sudo yp tool list` dari dalam folder website menjalankan kode website itu
# sebagai root. go: hanya toolchain terpasang, tanpa file go env.
tools_as_root() {
    env -C / GOTOOLCHAIN=local GOENV=off COMPOSER_ALLOW_SUPERUSER=1 "$@" < /dev/null
}

module_tools_version() {
    module_tools_installed "$1" || return 0
    case "$1" in
        composer)
            tools_as_root "${TOOLS_BIN_DIR}/composer" --version --no-ansi --no-plugins --no-scripts 2>/dev/null \
                | sed -nE 's/^Composer (version )?([0-9][^ ]*).*/\2/p' | head -1
            ;;
        wp-cli)
            tools_as_root "${TOOLS_BIN_DIR}/wp" --version --allow-root --skip-packages 2>/dev/null | sed -nE 's/^WP-CLI ([0-9][^ ]*).*/\1/p' | head -1
            ;;
        go)
            tools_as_root "${TOOLS_BIN_DIR}/go" env GOVERSION 2>/dev/null | sed -nE 's/^go([0-9][^ ]*).*/\1/p' | head -1
            ;;
        bun)
            tools_as_root "${TOOLS_BIN_DIR}/bun" --version 2>/dev/null | head -1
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
    tools_as_root php "${tmp}/composer-setup.php" --quiet --install-dir="$TOOLS_BIN_DIR" --filename=composer || { log_error "Installer Composer gagal"; return 1; }
    chmod 755 "${TOOLS_BIN_DIR}/composer"
}

module_tools_install_wpcli() {
    module_tools_require_php || return 1
    local tmp
    tmp=$(mktemp -d)
    # shellcheck disable=SC2064
    trap "rm -rf '${tmp}'" RETURN

    curl -fsSL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o "${tmp}/wp-cli.phar" || { log_error "Gagal mengunduh WP-CLI"; return 1; }
    tools_as_root php "${tmp}/wp-cli.phar" --info --skip-packages >/dev/null 2>&1 || { log_error "File WP-CLI yang diunduh tidak valid"; return 1; }
    install -m 755 "${tmp}/wp-cli.phar" "${TOOLS_BIN_DIR}/wp"
}

# --- Go -----------------------------------------------------------------------
# Toolchain resmi dari proxy.golang.org (modul golang.org/toolchain, sama
# dengan yang diunduh `go` sendiri saat GOTOOLCHAIN berpindah versi), dicek
# terhadap transparency log sum.golang.org (hash h1 = dirhash isi zip).
# Dipasang di /usr/local/go milik root, symlink go/gofmt di /usr/local/bin.
module_tools_go_arch() {
    case "$(uname -m)" in
        x86_64|amd64) echo "amd64" ;;
        aarch64|arm64) echo "arm64" ;;
        *) log_error "Arsitektur $(uname -m) tidak didukung untuk Go"; return 1 ;;
    esac
}

module_tools_install_go() {
    command -v python3 >/dev/null 2>&1 || { log_error "python3 dibutuhkan untuk memverifikasi unduhan Go"; return 1; }
    apt_install unzip curl ca-certificates || { log_error "Gagal memasang unzip/curl"; return 1; }
    local arch ver mod tmp want got
    arch=$(module_tools_go_arch) || return 1
    # Rilis stabil terbaru (tanpa rc/beta): v0.0.1-go1.27.5.linux-amd64
    ver=$(curl -fsSL "https://proxy.golang.org/golang.org/toolchain/@v/list" \
        | sed -nE "s/^v0\.0\.1-go([0-9]+\.[0-9]+\.[0-9]+)\.linux-${arch}\$/\1/p" | sort -V | tail -n 1)
    [[ "$ver" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { log_error "Gagal membaca versi Go terbaru dari proxy.golang.org"; return 1; }
    mod="v0.0.1-go${ver}.linux-${arch}"
    if [[ "$(module_tools_version go)" == "$ver" && -x "${TOOLS_GO_ROOT}/bin/go" ]]; then
        log_info "Go ${ver} sudah versi terbaru"
        return 0
    fi

    tmp=$(mktemp -d)
    # shellcheck disable=SC2064
    trap "rm -rf '${tmp}'" RETURN
    log_info "Mengunduh Go ${ver} (${arch})"
    curl -fsSL -o "${tmp}/go.zip" "https://proxy.golang.org/golang.org/toolchain/@v/${mod}.zip" \
        || { log_error "Gagal mengunduh Go ${ver}"; return 1; }
    want=$(curl -fsSL "https://sum.golang.org/lookup/golang.org/toolchain@${mod}" \
        | awk -v m="golang.org/toolchain" -v v="$mod" '$1 == m && $2 == v { print $3; exit }')
    [[ "$want" == h1:* ]] || { log_error "Gagal membaca checksum Go dari sum.golang.org"; return 1; }
    got=$(python3 -I - "${tmp}/go.zip" <<'GO_H1_EOF'
import base64, hashlib, sys, zipfile
z = zipfile.ZipFile(sys.argv[1])
lines = ''.join('%s  %s\n' % (hashlib.sha256(z.read(n)).hexdigest(), n)
                for n in sorted(i.filename for i in z.infolist() if not i.is_dir()))
print('h1:' + base64.b64encode(hashlib.sha256(lines.encode()).digest()).decode())
GO_H1_EOF
    ) || got=""
    [[ -n "$got" && "$got" == "$want" ]] || { log_error "Checksum Go tidak cocok (${got:-?} != ${want}) - dibatalkan"; return 1; }

    unzip -q "${tmp}/go.zip" -d "${tmp}/x" || { log_error "Gagal mengekstrak Go"; return 1; }
    local src="${tmp}/x/golang.org/toolchain@${mod}"
    [[ -f "${src}/bin/go" ]] || { log_error "Isi arsip Go tidak dikenali"; return 1; }
    # Zip modul tidak menyimpan bit eksekusi; `go` sendiri juga menyetelnya
    # untuk bin/ dan pkg/tool/ saat memasang toolchain.
    chmod -R u=rwX,go=rX "$src"
    find "${src}/bin" "${src}/pkg/tool" -type f -exec chmod 755 {} +
    tools_as_root "${src}/bin/go" version >/dev/null 2>&1 || { log_error "Binary Go hasil unduhan tidak bisa dijalankan"; return 1; }

    rm -rf "${TOOLS_GO_ROOT}.new" "${TOOLS_GO_ROOT}.old"
    mv "$src" "${TOOLS_GO_ROOT}.new"
    chown -R root:root "${TOOLS_GO_ROOT}.new"
    [[ -d "$TOOLS_GO_ROOT" ]] && mv "$TOOLS_GO_ROOT" "${TOOLS_GO_ROOT}.old"
    mv "${TOOLS_GO_ROOT}.new" "$TOOLS_GO_ROOT"
    rm -rf "${TOOLS_GO_ROOT}.old"
    ln -sfn "${TOOLS_GO_ROOT}/bin/go" "${TOOLS_BIN_DIR}/go"
    ln -sfn "${TOOLS_GO_ROOT}/bin/gofmt" "${TOOLS_BIN_DIR}/gofmt"
}

# --- Bun ----------------------------------------------------------------------
# Binary tunggal rilis resmi GitHub oven-sh/bun, dicek dengan SHASUMS256.txt
# rilis yang sama. CPU x86_64 tanpa AVX2 memakai build "baseline".
module_tools_install_bun() {
    apt_install unzip curl ca-certificates || { log_error "Gagal memasang unzip/curl"; return 1; }
    local asset tag tmp want got
    case "$(uname -m)" in
        x86_64|amd64)
            if grep -qw avx2 /proc/cpuinfo 2>/dev/null; then asset="bun-linux-x64"; else asset="bun-linux-x64-baseline"; fi ;;
        aarch64|arm64) asset="bun-linux-aarch64" ;;
        *) log_error "Arsitektur $(uname -m) tidak didukung untuk Bun"; return 1 ;;
    esac
    # Tag rilis dari redirect latest/download (tanpa mengikutinya):
    # .../releases/download/bun-v1.5.0/SHASUMS256.txt
    tag=$(curl -fsS -o /dev/null -w '%{redirect_url}' "https://github.com/oven-sh/bun/releases/latest/download/SHASUMS256.txt") || tag=""
    tag="${tag%/SHASUMS256.txt}"; tag="${tag##*/}"
    [[ "$tag" =~ ^bun-v[0-9]+\.[0-9]+\.[0-9]+$ ]] || { log_error "Gagal membaca rilis Bun terbaru dari GitHub"; return 1; }

    if [[ ! -L "${TOOLS_BIN_DIR}/bun" && "$(module_tools_version bun)" == "${tag#bun-v}" ]]; then
        log_info "Bun ${tag#bun-v} sudah versi terbaru"
        ln -sfn bun "${TOOLS_BIN_DIR}/bunx"
        return 0
    fi
    tmp=$(mktemp -d)
    # shellcheck disable=SC2064
    trap "rm -rf '${tmp}'" RETURN
    log_info "Mengunduh Bun ${tag#bun-v} (${asset})"
    curl -fsSL -o "${tmp}/bun.zip" "https://github.com/oven-sh/bun/releases/download/${tag}/${asset}.zip" \
        || { log_error "Gagal mengunduh Bun"; return 1; }
    want=$(curl -fsSL "https://github.com/oven-sh/bun/releases/download/${tag}/SHASUMS256.txt" \
        | awk -v f="${asset}.zip" '$2 == f { print $1; exit }')
    got=$(sha256sum "${tmp}/bun.zip" | awk '{print $1}')
    [[ -n "$want" && "$got" == "$want" ]] || { log_error "Checksum Bun tidak cocok - dibatalkan"; return 1; }
    unzip -q "${tmp}/bun.zip" -d "${tmp}/x" || { log_error "Gagal mengekstrak Bun"; return 1; }
    [[ -f "${tmp}/x/${asset}/bun" ]] || { log_error "Isi arsip Bun tidak dikenali"; return 1; }
    chmod 755 "${tmp}/x/${asset}/bun"
    tools_as_root "${tmp}/x/${asset}/bun" --version >/dev/null 2>&1 || { log_error "Binary Bun hasil unduhan tidak bisa dijalankan"; return 1; }
    # Symlink lama (mis. bun yang dipasang manual di /root/.bun) diganti
    # file asli - user nodeapps tidak bisa membaca /root.
    rm -f "${TOOLS_BIN_DIR}/bun.new"
    install -o root -g root -m 755 "${tmp}/x/${asset}/bun" "${TOOLS_BIN_DIR}/bun.new"
    mv -f "${TOOLS_BIN_DIR}/bun.new" "${TOOLS_BIN_DIR}/bun"
    ln -sfn bun "${TOOLS_BIN_DIR}/bunx"
}

module_tools_install() {
    local tool="$1"
    [[ " ${TOOLS_CATALOG[*]} " =~ " ${tool} " ]] || { log_error "Tool tidak dikenal: ${tool} (pilihan: ${TOOLS_CATALOG[*]})"; return 1; }
    log_step "Memasang ${tool}"
    case "$tool" in
        composer) module_tools_install_composer || return 1 ;;
        wp-cli)   module_tools_install_wpcli || return 1 ;;
        go)       module_tools_install_go || return 1 ;;
        bun)      module_tools_install_bun || return 1 ;;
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
            tools_as_root "${TOOLS_BIN_DIR}/composer" self-update --no-interaction --no-ansi --no-plugins --no-scripts 2>&1 \
                || { log_error "composer self-update gagal"; return 1; }
            ;;
        wp-cli)
            module_tools_install_wpcli || return 1
            ;;
        go)  module_tools_install_go || return 1 ;;
        bun) module_tools_install_bun || return 1 ;;
    esac
    log_ok "${tool} sekarang: $(module_tools_version "$tool")"
}

module_tools_remove() {
    local tool="$1" bin
    bin=$(module_tools_binary_name "$tool") || { log_error "Tool tidak dikenal: ${tool}"; return 1; }
    rm -f "${TOOLS_BIN_DIR}/${bin}"
    case "$tool" in
        go)  rm -f "${TOOLS_BIN_DIR}/gofmt"; rm -rf "$TOOLS_GO_ROOT" ;;
        bun) rm -f "${TOOLS_BIN_DIR}/bunx" ;;
    esac
    log_ok "${tool} dihapus"
}
