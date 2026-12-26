#!/usr/bin/env bash
# Menghentikan server tes integrasi (database dibiarkan untuk diperiksa).
WORK="${YUUKA_IT_WORK:-${RUNNER_TEMP:-/tmp}/yuuka-it}"
if [[ -f "${WORK}/php-server.pid" ]]; then
    pid=$(cat "${WORK}/php-server.pid")
    kill -- "-${pid}" 2>/dev/null || kill "$pid" 2>/dev/null || true
    rm -f "${WORK}/php-server.pid"
fi
