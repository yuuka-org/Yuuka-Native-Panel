#!/bin/bash
# panel-exec.sh tiruan untuk tes integrasi: tidak menyentuh sistem sama
# sekali. Setiap panggilan dicatat (dicek tes) lalu dijawab "OK" atau
# keluaran kosong yang valid untuk operasi baca.
echo "$(date +%T) $*" >> "${YUUKA_MOCK_LOG:-/dev/null}"
case "$1" in
    pm2-jlist|pm2-list-raw) echo '[]' ;;
    *-status|*-read|*-list|*-check|log-*|files-*|security-*|runtime-*) exit 0 ;;
    *) echo "OK" ;;
esac
