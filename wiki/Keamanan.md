# Model Keamanan

[← Kembali ke Home](Home.md)

| Lapisan | Mekanisme |
|---|---|
| Isolasi proses | Panel = user `panel` (pool PHP-FPM sendiri). Website PHP = `www-data`. Node.js/PM2 = user `nodeapps`. Ketiganya tidak saling bisa membaca file satu sama lain. |
| Privilese sistem | Satu jembatan: `panel-exec.sh` (root-owned, mode 700), dipanggil via `sudo -n` dari PHP. Sudoers (`/etc/sudoers.d/panel-exec`) membatasi user `panel` HANYA boleh menjalankan file itu, tanpa password. |
| Whitelist command | `panel-exec.sh` memakai `case` statement tertutup — subcommand di luar daftar langsung ditolak (exit 2). Setiap argumen divalidasi regex ketat (nama domain, nama app, nama db, port, dst) **di dua lapis**: sekali di PHP (`Validator` class) sebelum dikirim, sekali lagi di bash sebelum dieksekusi. Regex PHP memakai modifier `D` (`$` = akhir string, bukan "sebelum newline terakhir") dan nama app/site tidak boleh diawali `-` (tidak bisa jadi opsi perintah). Kedua lapis diuji otomatis, lihat [Tes & CI](Testing.md). Daftar lengkap subcommand: [Referensi panel-exec.sh](Panel-Exec-Reference.md). |
| Tanpa shell injection | `Executor::run()` (satu-satunya pemanggil proses eksternal di seluruh panel) memakai `proc_open()` dengan command dalam bentuk **array**, bukan string — argumen tidak pernah melewati parser shell, sehingga karakter apa pun dalam argumen tidak bisa menjadi metacharacter shell. |
| Tanpa `eval` | Tidak ada satupun `eval()` PHP maupun `eval` bash di seluruh codebase. |
| Fungsi berbahaya dimatikan | Pool PHP-FPM panel menonaktifkan `exec, passthru, shell_exec, system, popen, pcntl_exec` di `php.ini` (hanya `proc_open` yang aktif, dan hanya dipakai oleh `Executor`). |
| Sandbox filesystem | `open_basedir` pool panel dikunci ke `/opt/server-panel:/tmp:/proc` (`/proc` untuk statistik CPU/RAM read-only). Panel **tidak pernah** membaca langsung file milik `www-data`/`nodeapps` — semua lewat `panel-exec.sh`. |
| Autentikasi | `password_hash()` (bcrypt), session regenerasi setelah login & tiap 5 menit, idle timeout + absolute timeout, cookie `HttpOnly` + `Secure` + `SameSite=Lax`, rate limiting brute force (`Auth::isRateLimited()`, tabel `login_attempts`, jendela 15 menit): 5x gagal untuk pasangan username + IP mengunci pasangan itu; 20x gagal dari satu IP (username apa pun) mengunci IP itu untuk semua akun (password spraying). Sengaja tidak ada kunci per username lintas IP, supaya orang luar tidak bisa mengunci akun admin hanya dengan salah password berulang. Serangan terdistribusi ke satu akun ditahan bcrypt, 2FA, dan Fail2ban (jail `yuuka-panel`), log semua percobaan login. |
| 2FA (TOTP) | Opsional per user, bisa diwajibkan untuk admin / semua user (Pengaturan > Umum). RFC 6238 (SHA1, 6 digit, 30 detik, toleransi ±1 step), cocok dengan Google Authenticator/Authy/Aegis/1Password/Bitwarden. Secret 160-bit dienkripsi AES-256-GCM dengan `APP_KEY`; 10 kode cadangan disimpan sebagai HMAC-SHA256. Anti-replay (`totp_last_step`, UPDATE atomik). Langkah kode: sesi hanya menyimpan status "menunggu kode" (tanpa data user) selama 5 menit, salah kode dihitung ke rate limit login yang sama + maks 5x per login. Aktifkan/matikan/buat ulang kode butuh password (matikan juga butuh kode). Aktifkan 2FA mencabut refresh token perangkat lain. QR code dibuat di browser (library lokal `assets/vendor/qrcode-generator`) — secret tidak pernah dikirim ke layanan QR/CDN pihak ketiga. User yang wajib tapi belum setup hanya bisa membuka Pengaturan (halaman lain di-redirect, AJAX 403, terminal 403). |
| Deploy background | Unit `yuuka-deploy-<app>` berjalan dengan sandbox yang sama seperti PHP-FPM panel (`ProtectSystem=full`), build tetap sebagai `nodeapps`. Argumen job divalidasi regex lalu disimpan ke file root-only (tidak lewat string shell); `pm2-deploy-job` menolak dipanggil lewat sudo; log deploy root-only, dibaca panel hanya lewat `pm2-deploy-status`. Batas waktu: tiap langkah 900 detik, unit 3600 detik. |
| Firewall & Fail2ban | UFW dikelola dari panel tanpa bisa menutup port SSH (dibaca dari `sshd -T`) dan port panel; aturan tolak yang mencakup IP admin yang sedang login ditolak. Fail2ban: jail `sshd`, `yuuka-panel` (login/2FA panel gagal), `yuuka-wordpress`, `recidive`. Log panel hanya berisi waktu + IP yang sudah divalidasi `FILTER_VALIDATE_IP` (username tidak pernah ditulis), sehingga isi log tidak bisa dipakai untuk menyelipkan IP orang lain ke regex. Blokir juga dipasang di Nginx (`/etc/nginx/yuuka-banned/`) untuk pengunjung lewat Cloudflare. Karena PHP-FPM berjalan dengan `/etc` read-only, perubahan `/etc/ufw` & `/etc/fail2ban` dijalankan dari unit systemd sementara (`systemd-run --wait --pipe`); `security-inner` menolak dipanggil lewat sudo. Setiap konfigurasi diuji (`fail2ban-client -t`, `nginx -t`) dan dikembalikan bila gagal. |
| CSRF | Token per-session, divalidasi di setiap POST (`Csrf::validateRequest()`), dibandingkan dengan `hash_equals()`. |
| SQL Injection | Seluruh query panel pakai PDO prepared statement. Untuk operasi DDL (nama database/user, yang tidak bisa di-bind sebagai parameter), identifier divalidasi whitelist regex ketat sebelum interpolasi. |
| XSS | Semua output ke HTML lewat helper `e()` (htmlspecialchars ENT_QUOTES). Lapis kedua: Content-Security-Policy dengan nonce per request — skrip sisipan, handler `on...=` dan `javascript:` tidak dijalankan browser walau lolos ke HTML. Detail: [Content-Security-Policy](#content-security-policy--aset-self-hosted). |
| Aset pihak ketiga | Bootstrap, Bootstrap Icons, font IBM Plex, Simple Icons, CodeMirror dan qrcode-generator dilayani dari `public/assets/vendor/` (versi + integritas npm + SHA-256 di `assets/vendor/README.md`). Panel tidak memuat apa pun dari CDN, jadi tidak ada pihak luar yang bisa menyuntik skrip ke halaman admin dan panel tetap utuh tanpa internet. |
| Path traversal | `Validator::relativeScriptPath()` menolak `..` dan path absolut; semua operasi filesystem privileged di `panel-exec.sh` memvalidasi hasil `realpath` berada di dalam base directory yang diizinkan sebelum bertindak (`require_path_within()`). |
| Secret at rest | Environment variable aplikasi Node.js dienkripsi AES-256-GCM (`EnvService`, kunci dari `APP_KEY` di `.env`, permission 600). Cloudflare Tunnel token tidak pernah masuk database, tidak pernah dicatat ke log, tidak pernah ditampilkan di UI (lihat [Cloudflare Tunnel](Cloudflare-Tunnel.md)). |
| RBAC | 4 role (`admin`, `operator`, `developer`, `viewer`), matriks permission di `Rbac` class, diperiksa di setiap action state-changing. Detail: [RBAC & Role](RBAC.md). |
| Audit trail | Setiap aksi penting (login, create/delete website/app/db, restart PM2, dst) dicatat ke tabel `activity_log`. `panel-exec.sh` sendiri juga punya audit log terpisah di `/opt/server-panel/storage/logs/panel-exec-audit.log` (timestamp, uid pemanggil, subcommand, status — **tanpa** payload rahasia). |
| Wildcard hostname | Cloudflare for SaaS Custom Hostname (`NginxService::enableWildcard()`/`NodeService::enableWildcard()`) sengaja membuat satu situs menjadi `default_server` Nginx yang menerima domain APA PUN, termasuk akses langsung ke IP server — kebalikan dari model "satu vhost = satu domain terdaftar" yang berlaku di semua situs lain. Dibatasi ke **satu situs saja di seluruh server** (`NginxService::wildcardHolder()` mengecek tabel `websites` dan `nodejs_apps` sekaligus) supaya tidak ada dua situs berebut slot `default_server` yang sama. |

## Prinsip Desain `panel-exec.sh`

Dari header komentar file itu sendiri (`panel-src/scripts/panel-exec.sh:10-22`) — aturan yang **tidak boleh dilonggarkan**:

- Whitelist subcommand tetap (blok `case` di paling bawah file). Subcommand
  tak dikenal → `exit 2`, tidak ada yang dieksekusi.
- Setiap argumen divalidasi regex ketat **sebelum** dipakai.
- Tidak ada `eval`. Tidak ada ekspansi variabel tanpa quote di command yang
  dieksekusi.
- Path file selalu diturunkan ulang dari identifier yang sudah divalidasi
  dan dikunci di bawah direktori dasar tetap (cek prefix via `realpath`) —
  **tidak pernah** menerima path mentah langsung dari pemanggil.
- Konten besar (config Nginx, file ecosystem PM2) dibaca dari **STDIN**,
  bukan dari argv, untuk menghindari jebakan panjang/quoting argv.
- Setiap pemanggilan dicatat ke audit log dengan timestamp, uid pemanggil,
  dan subcommand — **tidak pernah** dengan payload rahasia (nilai env,
  token).
- File di folder yang bisa diubah user lain (`/home/nodeapps/.pm2/logs`,
  folder app Node.js, `public/` website) **tidak pernah** dibaca, ditulis
  atau dipotong sebagai root. Gunakan `run_as_user <user> <cmd...>` /
  `write_new_file_as <user> <path>` (sebagai `nodeapps` / `www-data`).
  Root mengikuti symlink, jadi `App.log -> /etc/shadow` yang ditanam kode
  aplikasi dulu membuat viewer log menampilkan `/etc/shadow` dan rotasi
  log mengosongkannya. Sebagai user pemilik folder, symlink seperti itu
  hanya menjangkau file yang memang bisa diakses user tersebut.
- **Konten user tidak pernah disentuh sebagai root.** Semua operasi File
  Manager (`files-*`), git clone/pull/status, backup/restore tar, project
  clone, deploy PM2, dan installer 9router/hermes berjalan sebagai pemilik
  folder (`www-data` untuk `/var/www`, `nodeapps` untuk
  `/home/nodeapps/apps`). Logika sisi-user ditulis sebagai fungsi `u_*`
  dan dijalankan dengan `run_fn_as <user> u_fungsi args...`. Root hanya
  memvalidasi path, lalu menyerahkan pekerjaannya.
  - Salin/pindah lintas pemilik (website ↔ aplikasi Node.js) memakai pipa
    `tar`. Sisi sumber membaca sebagai pemiliknya, sisi tujuan menulis
    sebagai pemiliknya.
  - Git berjalan sebagai pemilik situs. Hook atau `core.fsmonitor` di
    `.git` yang bisa ditulis `www-data` tidak bisa lagi dijalankan sebagai
    root.
  - Arsip backup dan dump database ditulis dan dibaca oleh user `panel`.
    Symlink yang ditanam di `storage/backups` tidak bisa membuat root
    menimpa file sistem.
  - Restore hanya mengekstrak anggota arsip milik situs itu, sebagai
    pemilik situs, dengan `--no-same-owner --no-same-permissions`.
  - Root hanya membuat **folder kosong** level-teratas (folder situs baru
    di `/var/www` yang milik root, atau `/var/www/.trash`), lalu langsung
    `chown` ke pemiliknya. Karena itu tambah, hapus, atau rename langsung
    di `/var/www` lewat mode "Jelajahi semua" ditolak. Kelola lewat menu
    Website atau Node.js.
  - Yang masih butuh root hanya file sistem: vhost/snippet Nginx,
    sertifikat, `/etc/cron.d`, `systemctl`, `certbot`, dan instalasi
    plugin oleh admin.
- **Tool yang dijalankan sebagai root selalu dari `/`, tanpa konfigurasi
  project.** `panel-exec.sh` memulai dengan `cd /`, dan pengecekan versi di
  `modules/tools.sh` / `python.sh` memakai `tools_as_root` (`env -C /`).
  WP-CLI membaca `wp-cli.yml` dari folder aktif dan opsi `require:` memuat
  file PHP; Composer memuat plugin project. Dulu `sudo yp tool list` dari
  dalam folder website menjalankan PHP milik website itu **sebagai root**
  (terbukti dengan uji `uid=0`). Composer juga memakai `--no-plugins
  --no-scripts`, WP-CLI `--skip-packages`, Go `GOTOOLCHAIN=local GOENV=off`.
- **Langkah deploy punya batas waktu keras** (`DEPLOY_STEP_TIMEOUT`, 900
  detik): pemasangan dependency (uv/bun), `go build`, dan build command
  berjalan lewat `as_nodeapps_timed` (`timeout -k 15`, mengirim sinyal ke
  seluruh process group), jadi satu langkah yang macet tidak menghabiskan
  seluruh jatah waktu deploy. Di atasnya berlaku batas waktu setiap
  pemanggilan `Executor::run` (lihat
  [Batas waktu proses](#batas-waktu-proses-executorrun--panel-execsh)).
- **Build Go ketat:** hanya toolchain yang dipasang admin
  (`GOTOOLCHAIN=local` - baris `toolchain` di `go.mod` tidak mengunduh dan
  menjalankan toolchain lain), tanpa file `go env` user (`GOENV=off` - `go
  env -w GOSUMDB=off` dari kode aplikasi diabaikan), proxy & checksum
  database resmi dipatok, `GOINSECURE`/`GONOSUMDB`/`GOPRIVATE` dikosongkan.
- **Lockfile Bun mengikat:** dengan `bun.lock`/`bun.lockb`, deploy memakai
  `bun install --frozen-lockfile` (Python: `uv sync --frozen` untuk
  `uv.lock`) - versi dependency tidak bisa berubah diam-diam.
- **Start command Python/Go/Bun tanpa path absolut** (`/...`, juga setelah
  `=` atau `:`) dan tanpa `..`: aplikasi hanya menjalankan/menyajikan isi
  foldernya sendiri. Binary Go harus di dalam folder app dan bukan file
  `.go`/`go.mod`/`go.sum` (`go build -o` akan menimpanya).
- **Unduhan runtime diverifikasi sebelum diekstrak:** Go terhadap
  transparency log `sum.golang.org` (hash `h1:`), Bun & uv dengan SHA-256
  dari rilis resminya. Semua dipasang milik root; build Python uv milik
  `nodeapps`, dan root hanya membaca **nama** foldernya (divalidasi regex),
  tidak pernah menjalankan binary di sana.
- Sertifikat fallback (self-signed, untuk domain yang sertifikat Let's
  Encrypt-nya belum terbit) memakai `CN=localhost`, bukan nama yang
  mengidentifikasi panel. Sertifikat lama `CN=yuuka-default` dibuat ulang
  otomatis.

## Alur Privilege Bridge

```
Browser (admin/operator)
   │  HTTPS + CSRF token + session
   ▼
Nginx  →  PHP-FPM pool "panel" (user: panel, open_basedir terkunci)
   │  Validator::xxx() divalidasi dulu di PHP
   ▼
Executor::run($subcommand, $args, $stdin, $timeout)
   │  proc_open() dengan argv array (bukan string shell)
   ▼
sudo -n /opt/server-panel/scripts/panel-exec.sh <subcommand> [args...]
   │  (sudoers: user panel HANYA boleh menjalankan file ini, NOPASSWD)
   ▼
panel-exec.sh (root) — validasi ulang regex, whitelist case statement
   │
   ▼
Operasi sistem sesungguhnya (nginx -t, pm2, mysqldump, certbot, dst)
   │
   ▼
Audit log: timestamp, uid, subcommand, status
```

Lihat [Referensi panel-exec.sh](Panel-Exec-Reference.md) untuk daftar
lengkap subcommand yang diizinkan lewat jembatan ini.

## Batas waktu proses (`Executor::run` + `panel-exec.sh`)

Setiap pemanggilan punya batas waktu nyata (`$timeoutSeconds`, maks 3600):

- **Sisi PHP (`Executor::run`)**: stdin ditulis dan stdout/stderr dibaca
  bersamaan lewat `stream_select` (tidak bisa macet saling menunggu walau
  stderr berisi megabyte), dengan deadline. Saat waktu habis: `SIGTERM` ke
  sudo, `SIGKILL` 6 detik kemudian bila belum keluar. Hasilnya `ok=false`,
  `exitCode=124`, `timedOut=true`, pesan "Waktu habis: operasi X dihentikan
  setelah N detik". Output stdout+stderr dibatasi 256 MiB (proses dihentikan
  bila lebih). Proses yang sudah selesai tetapi pipanya masih dipegang anak
  latar belakang tidak ditunggu lebih dari 2 detik. Setiap panggilan
  dicatat di `storage/logs/executor.log` dengan exit code dan durasinya.
- **Sisi root (`panel-exec.sh`)**: user `panel` boleh memberi sinyal ke
  sudo, dan sudo meneruskannya, tetapi hanya ke proses skrip, bukan anak-
  anaknya (git, tar, mysqldump, certbot, pm2), yang akan terus hidup sebagai
  root. Karena itu skrip menjalankan dirinya sendiri di bawah `timeout`
  (pemimpin process group sendiri); proses induknya (penjaga) menangkap
  `TERM`/`INT`/`HUP` dan mematikan **seluruh group** (`TERM`, lalu `KILL`
  setelah 5 detik). `timeout` juga memberi batas mutlak 3700 detik bila PHP
  mati sebelum sempat menghentikan. Penjaga tidak aktif bila stdin adalah
  terminal (root menjalankan langsung lewat SSH).
- Pekerjaan yang memang lama berjalan di unit systemd tersendiri, bukan di
  dalam request: deploy background, tugas runtime (Sistem > PHP/Node/Tools),
  self-update. Nginx memutus request panel setelah 120 detik
  (`fastcgi_read_timeout`), tetapi operasi berat yang berjalan di request
  (backup/restore, dump database, kompres/ekstrak, salin, git clone) diberi
  batas sampai 600-3600 detik supaya tetap selesai di belakang.

## Webhook auto-deploy

`/webhook` adalah satu-satunya endpoint panel yang bisa dipanggil tanpa
login (server git tidak bisa login atau mengisi Basic Auth):

- **Nginx** melepas `auth_basic` hanya untuk `location = /webhook` dan
  `location = /webhook.php` (exact match, dicek dengan nginx sungguhan:
  `/webhookx`, `/webhook/`, `/Webhook` tetap 401). Body dibatasi 6 MB di
  Nginx dan 5 MB di PHP.
- **Tanpa sesi**: `PANEL_STATELESS` membuat `bootstrap.php` berhenti sebelum
  `session_start()`, jadi tidak ada cookie dan tidak ada sesi yang bisa
  ditunggangi. Karena itu juga tanpa CSRF; buktinya tanda tangan.
- **Verifikasi**: HMAC-SHA256 atas body mentah (`X-Hub-Signature-256`,
  `X-Gitea-Signature`/`X-Forgejo-Signature`/`X-Gogs-Signature`,
  Bitbucket `X-Hub-Signature: sha256=`) atau token (`X-Gitlab-Token`,
  `X-Yuuka-Token`), semua dengan `hash_equals`. Semua header yang dikenal
  dan ada harus valid, minimal satu harus ada. SHA-1 tidak diterima. Secret
  tidak pernah diterima lewat query string (akan tercatat di log akses).
  Secret per webhook, 192 bit acak, terenkripsi di DB.
- **Payload tidak pernah jadi perintah**: yang dipakai hanya nama branch
  (dibandingkan dengan branch yang dipantau) dan commit (hex saja, untuk
  riwayat). Pull selalu dari remote & branch yang sudah ada di repo server,
  jadi pengirim dengan secret yang benar pun paling jauh hanya memicu
  `git pull --ff-only` / redeploy yang sama dengan tombol panel, lewat
  `Executor` dan `panel-exec.sh` yang sama (user `www-data` / `nodeapps`).
- `public_id` hanya penunjuk: ID tak dikenal, target terhapus, dan
  webhook yang dihapus semuanya `404` tanpa menulis ke DB. Maks. 30
  kiriman/menit per webhook (`429`), riwayat 50 baris, satu deploy per
  webhook (`GET_LOCK`).
- Kiriman dengan tanda tangan salah dicatat di riwayat (`rejected`) tetapi
  **tidak** ke `auth-fail.log` Fail2ban: secret yang salah ketik di GitHub
  tidak boleh membuat IP GitHub di-ban.
- Tanpa HTTPS, token GitLab / `X-Yuuka-Token` terkirim apa adanya (UI
  memperingatkan); HMAC tidak membocorkan secret.

### Rollback

`git-rollback-*` menerima hash 40 hex saja (validasi di PHP dan bash) dan
memastikan commit itu leluhur HEAD atau `@{upstream}` branch yang sama,
jadi tidak bisa dipakai untuk memasang commit sembarang yang kebetulan ada
di object store (mis. di-fetch dari branch lain). `git reset --keep`
dijalankan sebagai pemilik proyek, bukan root, dan tidak pernah membuang
perubahan lokal.

### Deploy tanpa jeda

Proses cadangan berjalan sebagai `nodeapps` seperti app utama (root hanya
menulis upstream Nginx dari nama app + port tervalidasi dan menjalankan
reload). Upstream hanya pernah berisi satu server: tidak ada port "backup"
permanen di vhost, jadi proses lain yang kebetulan listen di port cadangan
tidak pernah menerima trafik — deploy menolak memakainya.

## Content-Security-Policy & aset self-hosted

Setiap respons panel membawa header (dikirim dari PHP, `app/helpers/csp.php`,
dipanggil `bootstrap.php` sebelum output apa pun):

```
default-src 'self'; script-src 'self' 'nonce-<acak>'; style-src 'self' 'unsafe-inline';
img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-src 'self';
frame-ancestors 'self'; form-action 'self'; base-uri 'self'; object-src 'none'
```

- **Nonce** 144-bit dari `random_bytes`, baru tiap request. Setiap `<script>`
  inline panel memakai `nonce="<?= e(csp_nonce()) ?>"`. Skrip yang
  disisipkan lewat XSS tidak tahu nonce-nya sehingga diblokir browser.
- **Tanpa handler inline.** `onclick=`, `onchange=`, `onsubmit=` dan
  `href="javascript:"` sudah dihapus dari markup. Penggantinya atribut
  `data-*` yang ditangani `app.js` (bagian "Aksi deklaratif"):
  `data-action` / `data-action-change` (+ `data-args` JSON),
  `data-autosubmit`, `data-confirm-click`, `data-set-value` + `data-value`,
  `data-prevent-submit`.
- **`data-action` hanya memanggil fungsi yang didaftarkan halaman ke
  `window.PanelActions`.** Tidak pernah `window[nama]`, jadi markup sisipan
  dengan `data-action="eval"` / `"constructor"` tidak melakukan apa-apa.
- **Style inline tetap boleh** (`'unsafe-inline'` di `style-src`). Markup
  memakai atribut `style=""`, dan Bootstrap/CodeMirror mengatur style lewat
  JS. Injeksi CSS jauh lebih terbatas daripada injeksi skrip.
- `form-action 'self'` mencegah form sisipan mengirim data ke domain luar.
  `frame-ancestors 'self'` mencegah clickjacking (selain `X-Frame-Options`
  dari Nginx). `base-uri 'self'` mencegah pembajakan URL relatif lewat
  `<base>`.
- **Halaman plugin** (`/plugin?slug=...`) memakai `script-src 'self'
  'unsafe-inline'`, karena kode plugin sudah dipercaya penuh (lihat
  [Plugin Development](Plugin-Development.md)). Plugin baru sebaiknya tetap
  memakai `csp_nonce()`.
- Kebijakan ini hanya untuk panel. Website pengguna dan phpMyAdmin tidak
  terpengaruh, karena header dikirim dari PHP panel, bukan dari
  `security-headers.conf` Nginx yang dipakai semua situs.
- `.env` `CSP_MODE=enforce` (default) | `report-only` | `off`. Hanya untuk
  diagnosis. Kalau ada tombol yang tidak berfungsi, buka Console browser
  (F12): pelanggaran tercatat sebagai `Refused to execute inline ...`.

Aset di `public/assets/vendor/` diambil dengan `npm pack`, integritas
tarball dicocokkan dengan `dist.integrity` registry, dan file disalin tanpa
diubah. Satu-satunya pengecualian adalah `fonts/fonts.css`, gabungan CSS
@fontsource dengan woff2 saja. Prosedur memperbarui ada di
`assets/vendor/README.md`.

## Mitigasi php2shell (CVE-2026-109618 / CVE-2026-109619)

Dua bug inti PHP yang dirilis 21 Oktober 2026 (CVSS v4 9.2, RCE tanpa
autentikasi, detailnya bocor sehari sebelum patch keluar):

- **CVE-2026-109618**: alokasi memori gagal di tengah parsing request
  (form dengan nama field raksasa, atau multipart yang menghabiskan
  `memory_limit`) meninggalkan data `$_POST` setengah jadi yang kemudian
  "dibersihkan" sebagai data valid.
- **CVE-2026-109619**: state dari request sebelumnya di worker yang sama
  menunjuk ke memori yang sudah di-free. Bisa dieksploitasi lewat *session
  upload progress* (aktif secara default, tetap jalan walau aplikasi tidak
  memanggil `session_start()`), dan di PHP 8.5 lewat `fatal_error_backtraces`.

Perbaikan resmi: **8.2.35, 8.3.36, 8.4.27, 8.5.12**. Cabang 7.4/8.0/8.1 sudah
EOL, upstream hanya merilis patch sumber, jadi aman atau tidaknya bergantung
pada backport paket PPA/distro.

### Yang dipasang panel (`modules/php.sh`, `modules/nginx.sh`, `modules/panel.sh`)

Berjalan otomatis di setiap `sudo bash update.sh` / `install.sh` /
`yp custom-build php`, atau sendiri lewat `sudo yp php-security`:

| Lapisan | Isi | Menutup |
|---|---|---|
| Patch | `apt-get install --only-upgrade` untuk semua paket `php<versi>*` yang terpasang (config yang sudah disesuaikan dipertahankan) | Keduanya (satu-satunya perbaikan tuntas) |
| `conf.d/99-yuuka-php2shell.ini` per versi | `session.upload_progress.enabled = 0` (+ `fatal_error_backtraces = 0` untuk 8.5+). Dimuat sebelum request di-parse dan berlaku untuk semua pool (situs, panel, phpMyAdmin). Tetap dipasang walau sudah dipatch, sebagai lapisan tambahan | Jalur session 109619 |
| Restart pool | Hanya versi yang paket atau ini-nya berubah. State basi hidup di worker yang sudah berjalan | — |
| Penyaring Nginx vhost panel | `snippets/php2shell-guard.conf`: tolak (413) form `application/x-www-form-urlencoded` ≥ 2 MB atau tanpa `Content-Length`. Upload sah panel selalu multipart | Jalur nama-field-raksasa 109618 |
| Laporan | Status per versi: *patched* / *backport* / *vulnerable* / *unknown* + pindaian indikator | — |

**Kenapa vhost panel yang paling penting:** PHP mem-parse body POST
**sebelum** kode panel sempat mengecek login, dan pool panel bisa memanggil
`panel-exec.sh` sebagai root. Jadi RCE di pool panel praktis setara root.
Vhost situs pelanggan dan phpMyAdmin tidak mengatur `client_max_body_size`,
jadi sudah dibatasi bawaan Nginx 1 MB dan tidak perlu penyaring yang sama.

**Sengaja tidak diterapkan:** `memory_limit=-1` (mitigasi 109618 dari
advisory). Di server multi-situs, satu skrip yang bocor memori bisa
menghabiskan RAM seluruh server, dan jalur yang ditutupnya sudah tidak berlaku
untuk PHP-FPM (FPM mematikan worker saat startup gagal). Server ini tidak
memakai `mod_php`.

### Selama masih ada versi yang belum aman

- Aktifkan **BasicAuth panel** (Settings > Umum, atau `sudo yp basicauth`).
  Nginx menolak request tanpa kredensial **sebelum** PHP sempat mem-parse
  body. Security Entrance saja tidak cukup, karena endpoint PHP lain tetap
  menerima body.
- Pindahkan situs yang masih di 7.4/8.0/8.1 berstatus *vulnerable/unknown*
  ke 8.2+ (Website > Settings > Umum).
- Jalankan ulang `sudo yp php-security` beberapa jam sekali sampai PPA
  merilis versi perbaikan. Perintah ini aman diulang: kalau tidak ada yang
  berubah, tidak ada restart.

### Indikator eksploitasi (`yp php-security status`)

- `Allowed memory size of ... bytes exhausted` dengan `Unknown on line 0` di
  log error Nginx/panel, yang menandakan kehabisan memori **saat parsing request**.
- Worker PHP-FPM crash (`SIGSEGV`) di `/var/log/php*-fpm.log`. Bisa jadi
  tebakan alamat memori yang gagal.
- Shell/interpreter (`sh`, `bash`, `nc`, `python`, ...) yang induknya worker
  `php-fpm`. Ini bukti paling langsung. `sudo` dikecualikan karena panel
  sendiri memanggil `panel-exec.sh` lewat sudo.

Tidak satu pun indikator ini bukti pasti, dan tidak adanya indikator juga
tidak menjamin aman: eksploit yang berhasil bisa mengembalikan HTTP 200 tanpa
crash.
