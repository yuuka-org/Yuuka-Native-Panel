#!/bin/bash
# panel-exec.sh tiruan untuk tes integrasi: tidak menyentuh sistem sama
# sekali. Setiap panggilan dicatat (dicek tes) lalu dijawab "OK" atau
# keluaran kosong yang valid untuk operasi baca.
#
# Repo git tiruan: website/app bernama X dianggap repo git bila file
# $YUUKA_MOCK_GIT/X ada (isinya nomor commit HEAD); X.up = nomor commit
# terbaru di remote. Commit ke-k punya hash sha1("yuuka-k").
# git-pull: maju ke remote, atau (kalau sudah sama) remote dapat commit baru.
# git-rollback: HEAD pindah ke commit k <= remote; selain itu ditolak.
# File $YUUKA_MOCK_GIT/.slow membuat git-pull makan 3 detik (tes antrian).
echo "$(date +%T) $*" >> "${YUUKA_MOCK_LOG:-/dev/null}"
git_state="${YUUKA_MOCK_GIT:-/nonexistent}"
# Isi stdin operasi tulis disimpan (dicek tes): mock-stdin/<op>-<arg1>.
case "$1" in
    nginx-write-config|pm2-deploy|pm2-deploy-start)
        if [[ -n "${YUUKA_MOCK_LOG:-}" ]]; then
            mkdir -p "$(dirname "$YUUKA_MOCK_LOG")/mock-stdin"
            cat > "$(dirname "$YUUKA_MOCK_LOG")/mock-stdin/$1-$2"
        fi ;;
esac
mock_hash() { printf 'yuuka-%s' "$1" | sha1sum | cut -c1-40; }
mock_head() { cat "${git_state}/$1"; }
mock_up() { if [[ -f "${git_state}/$1.up" ]]; then cat "${git_state}/$1.up"; else mock_head "$1"; fi; }
case "$1" in
    pm2-jlist|pm2-list-raw) echo '[]' ;;
    port-check) echo free ;;
    git-status-website|git-status-nodeapp)
        if [[ -f "${git_state}/$2" ]]; then
            printf 'is_git\tyes\0branch\tmain\0commit\t%s\0message\tmock\0date\tbaru saja\0remote\thttps://example.invalid/repo.git\0' "$(mock_hash "$(mock_head "$2")" | cut -c1-7)"
        else
            printf 'is_git\tno\0'
        fi
        ;;
    git-pull-website|git-pull-nodeapp)
        [[ -f "${git_state}/$2" ]] || { echo "fatal: unable to access 'https://user:rahasia@example.invalid/repo.git/': bukan repo" >&2; exit 1; }
        [[ -f "${git_state}/.slow" ]] && sleep 3
        head=$(mock_head "$2"); up=$(mock_up "$2")
        if (( up > head )); then head=$up; else head=$((head + 1)); up=$head; fi
        echo "$head" > "${git_state}/$2"; echo "$up" > "${git_state}/$2.up"
        echo "Fast-forward"
        ;;
    git-log-website|git-log-nodeapp)
        [[ -f "${git_state}/$2" ]] || { echo "Bukan repo git" >&2; exit 1; }
        head=$(mock_head "$2"); up=$(mock_up "$2")
        printf 'head\t%s\0upstream\t%s\0' "$(mock_hash "$head")" "$(mock_hash "$up")"
        for (( k = up; k >= 1; k-- )); do
            h=$(mock_hash "$k")
            printf 'commit\t%s\t%s\t%s\tPenguji\tversi %s\0' "$h" "${h:0:7}" "$((1798000000 + k * 60))" "$k"
        done
        ;;
    git-rollback-website|git-rollback-nodeapp)
        [[ -f "${git_state}/$2" ]] || { echo "Bukan repo git" >&2; exit 1; }
        up=$(mock_up "$2")
        for (( k = 1; k <= up; k++ )); do
            if [[ "$(mock_hash "$k")" == "${3:-}" ]]; then
                echo "$up" > "${git_state}/$2.up"; echo "$k" > "${git_state}/$2"
                echo "OK: main sekarang di ${3:0:7}"; exit 0
            fi
        done
        echo "Commit ${3:0:12} bukan bagian dari riwayat branch main" >&2; exit 1
        ;;
    *-status|*-read|*-list|*-check|log-*|files-*|security-*|runtime-*) exit 0 ;;
    *) echo "OK" ;;
esac
