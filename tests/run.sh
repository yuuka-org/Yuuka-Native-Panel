#!/usr/bin/env bash
# Menjalankan seluruh tes lokal - sama dengan yang dijalankan CI.
#
#   bash tests/run.sh            # semua (lint, unit, panel-exec, integrasi)
#   bash tests/run.sh --no-e2e   # tanpa tes integrasi (tanpa MariaDB/Chromium)
#
# Kebutuhan: php >= 8.1 (+pdo_mysql untuk integrasi), composer, bash,
# ShellCheck opsional, node >= 18. Integrasi: MariaDB lokal (root lewat
# socket atau DB_ROOT_PASSWORD) dan Playwright Chromium.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "${ROOT}/tests" || exit 1

E2E=1
[[ "${1:-}" == "--no-e2e" ]] && E2E=0

declare -a results=()
overall=0
run() {
    local name="$1"; shift
    printf '\n\033[1;35m### %s\033[0m\n' "$name"
    if "$@"; then
        results+=("PASS  ${name}")
    else
        results+=("FAIL  ${name}")
        overall=1
    fi
}

[[ -x vendor/bin/phpunit ]] || composer install --no-interaction --no-progress --quiet

run "Lint (PHP, bash, ShellCheck, JS)" bash lint.sh
run "Unit test PHP (PHPUnit)" vendor/bin/phpunit
run "panel-exec.sh (validasi argumen)" bash bash/panel_exec_test.sh

if [[ $E2E -eq 1 ]]; then
    if [[ ! -d node_modules/playwright ]] && ! node -e "require('playwright')" >/dev/null 2>&1; then
        npm install --no-audit --no-fund --silent
    fi
    run "Integrasi: setup (DB + migrasi 2x + server)" bash integration/setup.sh
    run "Integrasi: browser (Playwright)" node --test --test-concurrency=1 --test-reporter=spec integration/e2e.test.js
    bash integration/teardown.sh
fi

printf '\n\033[1m==== Ringkasan ====\033[0m\n'
printf '%s\n' "${results[@]}"
exit $overall
