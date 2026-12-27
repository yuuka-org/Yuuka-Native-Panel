# Tes & CI

[← Kembali ke Home](Home.md)

Semua tes ada di `tests/` dan **tidak ikut terpasang** di server: installer
hanya menyalin `panel-src/` ke `/opt/server-panel`. Panel tetap tanpa build
step. PHPUnit dan Playwright adalah dependensi dev milik `tests/` saja.

## Menjalankan

```bash
bash tests/run.sh            # semua: lint, unit, panel-exec, integrasi
bash tests/run.sh --no-e2e   # tanpa MariaDB/Chromium
```

Kebutuhan: PHP ≥ 8.1, Composer, Node ≥ 18. ShellCheck opsional. Untuk tes
integrasi juga butuh MariaDB lokal (root lewat socket, atau set
`DB_ROOT_PASSWORD`), ekstensi `pdo_mysql`, dan Chromium Playwright
(`cd tests && npm ci && npx playwright install chromium`).

> ⚠️ Tes integrasi membuat dan menghapus database `yuuka_it` beserta user
> MariaDB uji. Jangan jalankan di server produksi. `setup.sh` menolak jalan
> bila `/opt/server-panel/.env` ada, kecuali `YUUKA_IT_FORCE=1`.

## Isi

| Bagian | File | Yang dijaga |
|---|---|---|
| Lint | `tests/lint.sh` | Sintaks semua PHP/bash/JS, ShellCheck level `warning` (`.shellcheckrc`), sisa debug (`var_dump`, `console.log`) dan pola rahasia (private key, token AWS/GitHub). |
| Validator | `tests/unit/ValidatorTest.php` | Contoh valid/invalid tiap validator. Setiap validator menolak metakarakter shell, NUL, dan **newline di akhir** (regresi PCRE `$` tanpa modifier `D`). |
| Paritas PHP ↔ bash | `tests/unit/ValidatorParityTest.php` | Setiap nilai yang lolos `Validator` juga lolos regex padanannya di `panel-exec.sh` (korpus tetap + 400 string acak dengan seed tetap). |
| Kriptografi | `TotpServiceTest`, `CryptoTest` | Vektor RFC 6238, jendela ±1 step, anti-replay; AES-256-GCM menolak ciphertext/tag/IV yang diubah satu bit. |
| Executor | `tests/unit/ExecutorTest.php` | Whitelist, argumen tanpa shell, stdin 2 MB utuh, stderr besar tanpa deadlock, timeout membunuh proses anak (exit 124), proses latar yang memegang pipe tidak menggantung. Memakai `sudo` dan `panel-exec.sh` tiruan (`tests/fixtures/`), tanpa root. |
| Header & helper | `tests/unit/SecurityHelpersTest.php` | CIDR v4/v6, kebijakan CSP (tanpa `unsafe-inline`/`unsafe-eval`/host luar), token CSRF, matriks RBAC (permission tak dikenal = tolak). |
| Deploy tanpa jeda | `tests/unit/ZeroDowntimeTest.php` | Entri `yuukaBridge` identik dengan app utama kecuali `PORT` (juga di argumen Python), bukan bagian dari `apps`; vhost domain/wildcard memakai upstream, `/v1/` tetap langsung; nama upstream divalidasi. |
| Rollback | `tests/unit/DeployServiceTest.php` | Parsing keluaran `git-log-*` (TAB di subjek, record rusak diabaikan), pemetaan status deploy. |
| Webhook | `tests/unit/WebhookServiceTest.php` | Tanda tangan GitHub/Gitea/Forgejo/Bitbucket/GitLab/token (body diubah, secret lain, SHA-1, header campuran ditolak), deteksi provider, parsing event push/tag/hapus branch/ping per provider, payload aneh tidak error, redaksi token di URL, validasi nama branch. |
| Invarian kode | `tests/unit/StaticInvariantsTest.php` | Setiap form POST punya `Csrf::field()`; setiap halaman yang menerima POST memanggil `Csrf::validateRequest()`; setiap subcommand `Executor::run` ada di whitelist **dan** ditangani `panel-exec.sh`; setiap permission `Rbac::require/can` ada di matriks; tidak ada `onclick=`/`javascript:`/`<script>` tanpa nonce/aset CDN; tidak ada `exec`/`system`/`eval` selain `proc_open` di Executor; kunci terjemahan `id`/`en` sama dan semua `t('...')` ada. |
| `panel-exec.sh` | `tests/bash/panel_exec_test.sh` | Uji black-box sebagai user biasa (salinan script, audit log dialihkan). Subcommand tak dikenal (exit 2), injeksi (`;`, `$()`, backtick, newline, `../`, `-x`, `--help`) ke nama site/app/service, email/port/CIDR/jail/kunci Fail2ban salah ditolak (exit 1) **sebelum** menyentuh sistem. Nilai valid tidak ikut ditolak. `security-inner` menolak dipanggil lewat sudo. |
| Integrasi | `tests/integration/` | `setup.sh`: skema + **semua migrasi dua kali** (setiap migrasi wajib idempoten), akun uji, panel di `php -S` dengan `panel-exec.sh` tiruan. `e2e.test.js` (Chromium): header CSP + nonce cocok, cookie `HttpOnly`/`SameSite`, login + pergantian ID sesi, semua halaman sidebar 200 & ter-style tanpa pelanggaran CSP/error JS/request ke host luar, CSRF ditolak, RBAC viewer (halaman & POST langsung), 2FA (aktivasi, kode wajib, anti-replay), webhook auto-deploy (secret sekali tampil, ping, tanda tangan salah/kosong/di query string/SHA-1 ditolak, branch lain & tag diabaikan, push GitHub & token GitLab menjalankan git pull, ganti secret, jeda, viewer tidak bisa mengelola, hapus = 404, folder bukan repo = 409, aplikasi Node.js), rollback (mundur & maju lagi, jeda webhook, commit di luar riwayat dan format bukan 40 hex ditolak, viewer tanpa tombol, aplikasi Node.js lanjut build & restart), deploy tanpa jeda (upstream dibuat sebelum vhost memakainya, deploy membawa entri cadangan, dilepas dengan urutan terbalik), logout, rate limit + format log Fail2ban, dan panel tidak pernah memanggil subcommand di luar whitelist. |

## CI (GitHub Actions)

`.github/workflows/ci.yml` berjalan di setiap push ke `master`, setiap pull
request, dan bisa dijalankan manual:

- **lint**: `tests/lint.sh` (PHP 8.3, Node 22, ShellCheck runner).
- **unit**: matriks PHP 8.1 / 8.2 / 8.3 / 8.4 (semua versi yang bisa jadi
  PHP default panel): `php -l` + PHPUnit.
- **panel-exec**: `tests/bash/panel_exec_test.sh`.
- **integration**: service MariaDB 10.11, PHP 8.3, Playwright Chromium.
  Bila gagal, screenshot dan log (`php-server.log`, `mock-exec.log`,
  log panel) diunggah sebagai artifact `integration-artifacts`.

## Menambah tes

- Validator baru → tambah contoh di `STRING_VALIDATORS` (otomatis ikut diuji
  newline/metakarakter) dan, bila ada regex padanan di `panel-exec.sh`, di
  `ValidatorParityTest::PAIRS`.
- Subcommand baru → cukup didaftarkan di whitelist dan dispatch; tes statis
  memastikan keduanya sinkron. Tambahkan kasus penolakan di
  `tests/bash/panel_exec_test.sh`.
- Halaman baru di sidebar otomatis ikut dijelajahi tes integrasi.
- Migrasi baru wajib idempoten (`CREATE TABLE IF NOT EXISTS`,
  `ADD COLUMN IF NOT EXISTS`, dst). `setup.sh` menjalankannya dua kali.
