#!/bin/bash
# panel-exec.sh tiruan untuk ExecutorTest. Argumen pertama = subcommand
# (harus ada di whitelist Executor), kedua = skenario.
mode="${2:-}"
case "$mode" in
    echo)       printf 'args=%s\n' "${*:3}" ;;
    stdin)      cat ;;
    fail)       echo "pesan gagal" >&2; exit 3 ;;
    sleep)      sleep "${3:-30}" ;;
    sleepchild) sleep 30 & wait ;;
    bigerr)     head -c 3000000 /dev/zero | tr '\0' 'e' >&2; echo done ;;
    bgholder)   (sleep 30 >/dev/null 2>&1 &); sleep 30 & disown; echo started; exit 0 ;;
    *)          echo "OK $*" ;;
esac
