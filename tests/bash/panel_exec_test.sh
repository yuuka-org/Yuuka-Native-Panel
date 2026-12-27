#!/usr/bin/env bash
# Tes black-box panel-exec.sh: argumen berbahaya harus ditolak SEBELUM
# menyentuh sistem. Script dijalankan sebagai user biasa (bukan root) dari
# salinan yang audit log-nya dialihkan ke folder sementara - jadi tes ini
# aman dijalankan di laptop maupun CI tanpa efek samping.
#
#   bash tests/bash/panel_exec_test.sh
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
SRC="${ROOT}/panel-src/scripts/panel-exec.sh"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
chmod 755 "$TMP"

SCRIPT="${TMP}/panel-exec.sh"
sed "s#^AUDIT_LOG=.*#AUDIT_LOG=\"${TMP}/audit.log\"#" "$SRC" > "$SCRIPT"
grep -q "^AUDIT_LOG=\"${TMP}/audit.log\"" "$SCRIPT" || { echo "FAIL: AUDIT_LOG tidak bisa dialihkan"; exit 1; }
touch "${TMP}/audit.log"; chmod 666 "${TMP}/audit.log"; chmod 755 "$SCRIPT"

# Sebagai root, jalankan lewat user tanpa hak istimewa (nobody) - tes
# penolakan tidak boleh bergantung pada izin root.
RUN=(bash "$SCRIPT")
if [[ $EUID -eq 0 ]]; then
    RUN=(setpriv --reuid=nobody --regid=nogroup --clear-groups bash "$SCRIPT")
fi

pass=0; failc=0
ok()   { pass=$((pass + 1)); }
bad()  { failc=$((failc + 1)); echo "FAIL: $*"; }

# expect_reject <kode-exit> <pola-stderr> <subcommand> [args...]
expect_reject() {
    local want_rc="$1" want_msg="$2"; shift 2
    local out rc
    out=$("${RUN[@]}" "$@" </dev/null 2>&1); rc=$?
    if [[ $rc -ne $want_rc ]]; then
        bad "$(printf '%q ' "$@")-> exit ${rc}, harap ${want_rc}: ${out:0:200}"
    elif [[ -n "$want_msg" && ! "$out" =~ $want_msg ]]; then
        bad "$(printf '%q ' "$@")-> pesan tidak sesuai: ${out:0:200}"
    else
        ok
    fi
}

INVALID='Argumen tidak valid|tidak valid|tidak dikenal|ditolak|harus|Usage'

# --- Dispatcher ---
expect_reject 2 'Usage'                       ""
expect_reject 2 'subcommand tidak dikenal'    "rm-rf"
expect_reject 2 'subcommand tidak dikenal'    "nginx-test;id"
expect_reject 2 'subcommand tidak dikenal'    "NGINX-TEST"

# --- Injeksi lewat argumen (nilai valid + muatan) ---
PAYLOADS=('x;id' 'x$(id)' 'x`id`' 'x|id' 'x&&id' $'x\nid' 'x id' '../x' 'x/../../etc' '-x' '--help' '')
for p in "${PAYLOADS[@]}"; do
    expect_reject 1 "$INVALID" nginx-enable "$p"
    expect_reject 1 "$INVALID" nginx-delete "$p"
    expect_reject 1 "$INVALID" pm2-start "$p"
    expect_reject 1 "$INVALID" pm2-delete "$p"
    expect_reject 1 "$INVALID" service-restart "$p"
done
# Nilai yang hampir valid tapi tetap harus ditolak.
expect_reject 1 "$INVALID" service-restart "ssh"
expect_reject 1 "$INVALID" service-restart "nginx "
expect_reject 1 "$INVALID" pm2-start "$(printf 'a%.0s' {1..65})"
expect_reject 1 "$INVALID" certbot-issue "example.com" "bukan-email" "rsa"
expect_reject 1 "$INVALID" certbot-issue "example.com" "a@b.co" "dsa"
expect_reject 1 "$INVALID" certbot-issue "-d evil.com" "a@b.co" "rsa"
expect_reject 1 "$INVALID" mysqldump-db 'db;drop' "/tmp/x.sql"
expect_reject 1 "$INVALID" log-tail "../../etc/shadow"
expect_reject 1 "$INVALID" panel-security-entrance-set enable "a/b"
expect_reject 1 "$INVALID" panel-security-entrance-set enable $'abc\nx'
expect_reject 1 "$INVALID" panel-security-entrance-set sideways
expect_reject 1 "$INVALID" security-fw allow "22;id"
expect_reject 1 "$INVALID" security-fw allow "99999"
expect_reject 1 "$INVALID" security-fw allow "22" "1.2.3.4/99"
expect_reject 1 "$INVALID" security-fw explode
expect_reject 1 "$INVALID" security-f2b ban sshd "not-an-ip"
expect_reject 1 "$INVALID" security-f2b ban 'jail;id' "1.2.3.4"
expect_reject 1 "$INVALID" security-f2b set MAXRETRY "abc"
expect_reject 1 "$INVALID" security-f2b set EVIL "1"
# Rollback git: hanya hash 40 hex, nama folder ketat (sebelum git dipanggil).
HASH=$(printf 'a%.0s' {1..40})
for c in "${HASH:0:7}" "${HASH^^}" '--hard' 'HEAD~1' "${HASH};id" "-${HASH:1}" "${HASH}"$'\n' ''; do
    expect_reject 1 "$INVALID" git-rollback-website site.test "$c"
    expect_reject 1 "$INVALID" git-rollback-nodeapp app "$c"
done
# Upstream deploy tanpa jeda: nama app ketat, port angka 1024-65535 / "delete".
for p in '80' '1023' '65536' '99999' 'abc' '3000;id' '-1' ''; do
    expect_reject 1 '' nginx-zd-upstream app "$p"
done
for p in '../x' '-x' 'x;id' 'x y' ''; do
    expect_reject 1 "$INVALID" nginx-zd-upstream "$p" 3000
    expect_reject 1 "$INVALID" nginx-zd-upstream "$p" delete
done
for p in '../x' 'x/../../etc' '-x' 'x;id' ''; do
    expect_reject 1 "$INVALID" git-rollback-website "$p" "$HASH"
    expect_reject 1 "$INVALID" git-log-website "$p"
    expect_reject 1 "$INVALID" git-log-nodeapp "$p"
done

# --- Nilai valid TIDAK boleh ditolak validasi (operasinya sendiri boleh
# gagal di lingkungan tes karena bukan root / tanpa systemd). ---
expect_valid() {
    local out
    out=$("${RUN[@]}" "$@" </dev/null 2>&1)
    if [[ "$out" =~ (Argumen tidak valid|tidak valid|tidak dikenal|Port harus) ]]; then
        bad "$(printf '%q ' "$@")ditolak padahal valid: ${out:0:200}"
    else
        ok
    fi
}
expect_valid security-fw allow "22/tcp"
expect_valid security-fw allow "8000:8100/udp"
expect_valid security-fw deny "any" "203.0.113.0/24"
expect_valid security-fw allow "443" "2001:db8::/32"
expect_valid security-f2b set MAXRETRY "5"
expect_valid security-f2b ban sshd "192.0.2.7"
expect_valid security-f2b unban all "2001:db8::7"
expect_valid security-f2b ignore-add "10.0.0.0/8"

# --- Op yang tidak boleh dipanggil lewat sudo (hanya dari systemd-run) ---
out=$(SUDO_USER=panel "${RUN[@]}" security-inner fw enable </dev/null 2>&1); rc=$?
[[ $rc -ne 0 && "$out" =~ "hanya dijalankan oleh unit systemd" ]] && ok || bad "security-inner lewat sudo tidak ditolak (rc=${rc}): ${out:0:160}"

# --- Tidak ada percobaan menulis di luar folder tes ---
if grep -q 'status=ok' "${TMP}/audit.log"; then
    bad "ada operasi yang tercatat sukses: $(grep 'status=ok' "${TMP}/audit.log" | head -3)"
else
    ok
fi

echo "panel-exec.sh: ${pass} lulus, ${failc} gagal"
[[ $failc -eq 0 ]]
