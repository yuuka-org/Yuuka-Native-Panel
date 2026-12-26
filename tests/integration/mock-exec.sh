#!/bin/bash
# panel-exec.sh tiruan untuk tes integrasi: tidak menyentuh sistem sama
# sekali. Setiap panggilan dicatat (dicek tes) lalu dijawab "OK" atau
# keluaran kosong yang valid untuk operasi baca.
#
# Repo git tiruan: website/app bernama X dianggap repo git bila file
# $YUUKA_MOCK_GIT/X ada (isinya nomor commit); git-pull menaikkan nomornya.
# File $YUUKA_MOCK_GIT/.slow membuat git-pull makan 3 detik (tes antrian).
echo "$(date +%T) $*" >> "${YUUKA_MOCK_LOG:-/dev/null}"
git_state="${YUUKA_MOCK_GIT:-/nonexistent}"
case "$1" in
    pm2-jlist|pm2-list-raw) echo '[]' ;;
    git-status-website|git-status-nodeapp)
        if [[ -f "${git_state}/$2" ]]; then
            printf 'is_git\tyes\0branch\tmain\0commit\tc%06d\0message\tmock\0date\tbaru saja\0remote\thttps://example.invalid/repo.git\0' "$(cat "${git_state}/$2")"
        else
            printf 'is_git\tno\0'
        fi
        ;;
    git-pull-website|git-pull-nodeapp)
        [[ -f "${git_state}/$2" ]] || { echo "fatal: unable to access 'https://user:rahasia@example.invalid/repo.git/': bukan repo" >&2; exit 1; }
        [[ -f "${git_state}/.slow" ]] && sleep 3
        echo $(( $(cat "${git_state}/$2") + 1 )) > "${git_state}/$2"
        echo "Fast-forward"
        ;;
    *-status|*-read|*-list|*-check|log-*|files-*|security-*|runtime-*) exit 0 ;;
    *) echo "OK" ;;
esac
