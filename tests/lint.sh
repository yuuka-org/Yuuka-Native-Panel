#!/usr/bin/env bash
# Lint cepat tanpa dependensi selain php, bash, node dan shellcheck.
#   bash tests/lint.sh
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1
shopt -s nullglob
SHELL_FILES=(install.sh update.sh yp modules/*.sh panel-src/scripts/*.sh tests/*.sh tests/bash/*.sh tests/integration/*.sh)
rc=0
step() { printf '\n== %s\n' "$*"; }

step "PHP syntax ($(php -r 'echo PHP_VERSION;'))"
n=0
while IFS= read -r -d '' f; do
    out=$(php -l "$f" 2>&1) || { echo "$out"; rc=1; }
    n=$((n + 1))
done < <(find panel-src tests/unit tests/bootstrap.php sql -name '*.php' -not -path '*/vendor/*' -print0 2>/dev/null)
echo "${n} file PHP"

step "Bash syntax"
for f in "${SHELL_FILES[@]}"; do
    [[ -f "$f" ]] || continue
    bash -n "$f" || { echo "SYNTAX: $f"; rc=1; }
done

step "ShellCheck (warning)"
if command -v shellcheck >/dev/null 2>&1; then
    shellcheck -S warning -x "${SHELL_FILES[@]}" || rc=1
else
    echo "shellcheck tidak terpasang - dilewati"
fi

step "JavaScript syntax"
if command -v node >/dev/null 2>&1; then
    for f in panel-src/public/assets/js/*.js; do
        node --check "$f" || rc=1
    done
else
    echo "node tidak terpasang - dilewati"
fi

step "Tidak ada sisa debug / rahasia"
if grep -rnE '\b(var_dump|print_r|dd)\(|console\.log\(' panel-src --include='*.php' --include='*.js' \
        | grep -v '/assets/vendor/' | grep -v 'print_r([^)]*, true)'; then
    echo "^ sisa debug"; rc=1
fi
if grep -rnE --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.git \
        -e '-----BEGIN [A-Z ]*PRIVATE KEY-----|AKIA[0-9A-Z]{16}|gh[pousr]_[A-Za-z0-9]{36}' . ; then
    echo "^ kemungkinan rahasia ikut ter-commit"; rc=1
fi

[[ $rc -eq 0 ]] && printf '\nLint OK\n' || printf '\nLint GAGAL\n'
exit $rc
