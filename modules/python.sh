#!/usr/bin/env bash
# ==============================================================================
# python.sh - uv + managed Python versions for Python apps (Node.js Apps menu,
#             runtime "python"). Apps run under the same 'nodeapps' user and the
#             same PM2 daemon as Node.js apps; each app gets its own .venv.
#
#   - uv itself: /usr/local/bin/uv (root-owned system file, official release
#     tarball from GitHub, sha256-checked). Never run as root.
#   - Python builds: installed BY nodeapps with `uv python install` into
#     ~nodeapps/.local/share/uv/python. uv keeps a minor-version link
#     (cpython-3.12-linux-...) that venvs point at, so a patch upgrade does not
#     break existing .venv folders.
# ==============================================================================

PY_NODEAPPS_HOME="/home/nodeapps"
PY_UV_BIN="/usr/local/bin/uv"
PY_INSTALL_DIR="${PY_NODEAPPS_HOME}/.local/share/uv/python"
# Supported catalog (major.minor) - mirrored by RuntimeService::PYTHON_CATALOG
# and RE_PY_VERSION in panel-exec.sh. A fresh install only installs one; the
# rest are added from the panel (Sistem > Python) or 'sudo yp python add'.
PYTHON_VERSIONS=("3.10" "3.11" "3.12" "3.13" "3.14" "3.15")
PYTHON_INITIAL_VERSION="3.13"

as_uv() {
    # uv as nodeapps, managed Pythons only (never the system python3, whose
    # version changes with apt and is missing venv/pip on Ubuntu).
    (cd "$PY_NODEAPPS_HOME" && runuser -u nodeapps -- env HOME="$PY_NODEAPPS_HOME" \
        UV_PYTHON_PREFERENCE=only-managed UV_NO_PROGRESS=1 "$PY_UV_BIN" "$@")
}

module_python_uv_version() {
    [[ -x "$PY_UV_BIN" ]] || return 1
    env -C / "$PY_UV_BIN" --version < /dev/null 2>/dev/null | awk '{print $2}'
}

# Installs (or with "force", replaces) uv from the latest GitHub release.
module_python_install_uv() {
    local force="${1:-}"
    if [[ -x "$PY_UV_BIN" && "$force" != "force" ]]; then
        log_ok "uv sudah terpasang ($(module_python_uv_version))"
        return 0
    fi
    local arch
    case "$(uname -m)" in
        x86_64|amd64) arch="x86_64" ;;
        aarch64|arm64) arch="aarch64" ;;
        *) log_error "Arsitektur $(uname -m) tidak didukung uv"; return 1 ;;
    esac
    local name="uv-${arch}-unknown-linux-gnu"
    local url="https://github.com/astral-sh/uv/releases/latest/download/${name}.tar.gz"
    local tmp
    tmp=$(mktemp -d)
    if ! spinner_run "Download uv (${arch})" -- \
        bash -c "curl -fsSL --retry 3 -o '${tmp}/uv.tgz' '${url}' && curl -fsSL --retry 3 -o '${tmp}/uv.sha256' '${url}.sha256'"; then
        rm -rf "$tmp"; log_error "Gagal mengunduh uv"; return 1
    fi
    local want got
    want=$(awk '{print $1}' "${tmp}/uv.sha256")
    got=$(sha256sum "${tmp}/uv.tgz" | awk '{print $1}')
    if [[ ! "$want" =~ ^[0-9a-f]{64}$ || "$want" != "$got" ]]; then
        rm -rf "$tmp"; log_error "Checksum uv tidak cocok - dibatalkan"; return 1
    fi
    tar -xzf "${tmp}/uv.tgz" -C "$tmp" || { rm -rf "$tmp"; log_error "Arsip uv rusak"; return 1; }
    install -o root -g root -m 755 "${tmp}/${name}/uv" "$PY_UV_BIN"
    install -o root -g root -m 755 "${tmp}/${name}/uvx" /usr/local/bin/uvx
    rm -rf "$tmp"
    log_ok "uv terpasang: $(module_python_uv_version)"
}

# Installed minors (3.12, 3.13, ...), one per line, ascending. Read from the
# folder names, no uv call. Free-threaded builds are not offered.
module_python_installed_minors() {
    local d n
    for d in "${PY_INSTALL_DIR}"/cpython-3.*-linux-*; do
        [[ -d "$d" && ! -L "$d" ]] || continue
        n=$(basename "$d")
        [[ "$n" == *freethreaded* ]] && continue
        [[ "$n" =~ ^cpython-(3\.[0-9]+)\.[0-9]+ ]] && printf '%s\n' "${BASH_REMATCH[1]}"
    done | sort -uV
}

# Newest installed patch of one minor (3.12 -> 3.12.16).
module_python_full_version() {
    local minor="$1" d n best=""
    for d in "${PY_INSTALL_DIR}"/cpython-"${minor}".*-linux-*; do
        [[ -d "$d" && ! -L "$d" ]] || continue
        n=$(basename "$d")
        [[ "$n" == *freethreaded* ]] && continue
        [[ "$n" =~ ^cpython-(${minor//./\\.}\.[0-9]+) ]] || continue
        best=$(printf '%s\n%s\n' "$best" "${BASH_REMATCH[1]}" | sed '/^$/d' | sort -V | tail -1)
    done
    printf '%s' "$best"
}

module_python_add_version() {
    local minor="$1"
    if [[ ! " ${PYTHON_VERSIONS[*]} " =~ " ${minor} " ]]; then
        log_error "Versi Python tidak didukung: ${minor} (pilihan: ${PYTHON_VERSIONS[*]})"
        return 1
    fi
    module_python_install_uv || return 1
    if module_python_installed_minors | grep -qx "$minor"; then
        log_ok "Python ${minor} sudah terpasang"
        return 0
    fi
    spinner_run "Install Python ${minor} (uv)" -- as_uv python install "$minor" || return 1
    log_ok "Python ${minor} terpasang ($(module_python_full_version "$minor")). Sekarang bisa dipilih untuk aplikasi Python."
}

# Latest uv + latest patch of one minor (or all). Existing venvs keep working
# through uv's minor-version link; apps pick the new patch up on restart.
module_python_update_versions() {
    local target="${1:-all}" minors=() m rc=0
    module_python_install_uv force || rc=1
    if [[ "$target" == "all" ]]; then
        mapfile -t minors < <(module_python_installed_minors)
    else
        module_python_installed_minors | grep -qx "$target" || { log_error "Python ${target} belum terpasang"; return 1; }
        minors=("$target")
    fi
    for m in "${minors[@]}"; do
        local old
        old=$(module_python_full_version "$m")
        spinner_run "Update Python ${m} (dari ${old:-?}) ke patch terbaru" -- as_uv python upgrade "$m" || rc=1
    done
    return "$rc"
}

module_python_install_initial() {
    log_step "Install Python (uv)"
    module_python_install_uv || return 1
    local installed=()
    mapfile -t installed < <(module_python_installed_minors)
    if [[ ${#installed[@]} -gt 0 ]]; then
        log_ok "Python terpasang: ${installed[*]} - lewati"
        return 0
    fi
    local initial="$PYTHON_INITIAL_VERSION"
    ask initial "Versi Python yang dipasang (versi lain bisa ditambah nanti dari panel: Sistem)" "$PYTHON_INITIAL_VERSION"
    if [[ ! " ${PYTHON_VERSIONS[*]} " =~ " ${initial} " ]]; then
        log_warn "Versi ${initial} tidak didukung, memakai ${PYTHON_INITIAL_VERSION}"
        initial="$PYTHON_INITIAL_VERSION"
    fi
    spinner_run "Install Python ${initial} (uv)" -- as_uv python install "$initial" || return 1
    state_mark "python:installed"
}

module_python_run_all() {
    id nodeapps >/dev/null 2>&1 || { log_warn "User nodeapps belum ada - Python dilewati (pasang Node.js dulu)"; return 1; }
    module_python_install_initial
}
