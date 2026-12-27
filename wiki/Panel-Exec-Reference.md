# Referensi `panel-exec.sh`

[← Kembali ke Home](Home.md)

`/opt/server-panel/scripts/panel-exec.sh` adalah **satu-satunya** jembatan
privilese antara panel (user `panel`, tanpa privilese) dan operasi
level-root. Lihat [Model Keamanan](Keamanan.md) untuk prinsip desainnya.
Dipanggil dari PHP lewat `Executor::run($subcommand, $args, $stdin,
$timeout)` → `sudo -n panel-exec.sh <subcommand> [args...]`.

Bila stdin bukan terminal, skrip menjalankan dirinya sendiri lagi di bawah
`timeout -k 10 3700` (variabel `YUUKA_EXEC_GUARDED=1`; sudo membuang env
pemanggil, jadi user `panel` tidak bisa melewatinya). Proses induknya
mematikan seluruh process group saat menerima `TERM`/`INT`/`HUP`, yang
dikirim `Executor::run` saat timeout. Exit code 124 = batas waktu habis. Detail:
[Keamanan § Batas waktu proses](Keamanan.md#batas-waktu-proses-executorrun--panel-execsh).

Setiap pemanggilan (sukses maupun ditolak) dicatat ke
`/opt/server-panel/storage/logs/panel-exec-audit.log`.

## Daftar Subcommand

| Subcommand | Argumen | STDIN | Fungsi |
|---|---|---|---|
| `nginx-test` | – | – | `nginx -t` |
| `nginx-reload` | – | – | `nginx -t` lalu `systemctl reload nginx` |
| `nginx-write-config` | `<site>` | isi config | Tulis `sites-available/<site>.conf`, validasi `nginx -t`, rollback otomatis ke backup kalau invalid. Memastikan sertifikat sementara `/etc/nginx/ssl/default.{crt,key}` + `snippets/yuuka-fallback-ssl.conf` ada (dipakai vhost yang SSL-nya belum terbit) |
| `nginx-enable` | `<site>` | – | Symlink ke `sites-enabled`, validasi, reload |
| `nginx-disable` | `<site>` | – | Hapus symlink `sites-enabled`, reload |
| `nginx-delete` | `<site>` | – | Hapus config available+enabled, reload |
| `nginx-read-config` | `<site>` | – | Cetak isi `sites-available/<site>.conf` (editor Konfigurasi Nginx) |
| `nginx-default-read` | – | – | Cetak `conf.d/00-yuuka-default-ssl.conf` (server default/catch-all) |
| `nginx-default-write` | – | isi config | Tulis server default, `nginx -t`, rollback otomatis bila invalid, lalu reload nginx |
| `nginx-write-ratelimit-zones` | – | isi config `limit_req_zone` gabungan | Tulis `/etc/nginx/conf.d/panel-rate-limits.conf` (full di-generate ulang dari semua situs yang Traffic Control-nya aktif tiap kali berubah), validasi `nginx -t`, reload |
| `pm2-deploy-start` | `<app>` `[node_version]` `[build_command]` `[hapus_ekstra]` `[runtime]` | isi `ecosystem.config.cjs` | Versi background dari `pm2-deploy`: argumen divalidasi sama persis, disimpan ke `storage/deploy-jobs/<app>.args` (NUL-separated, mode 600) + `.eco`, lalu `systemd-run --unit=yuuka-deploy-<app> -p KillMode=process -p RuntimeMaxSec=3600 -p ProtectSystem=full -- panel-exec.sh pm2-deploy-job <app>`. Argumen tidak pernah disisipkan ke string shell/command line unit. Nama unit tetap = kunci (plus `flock`): ditolak kalau deploy app itu masih berjalan. Log: `storage/logs/deploy/<app>.log` (yang lama → `<app>.prev.log`) |
| `pm2-deploy-job` | `<app>` | - | Hanya untuk unit di atas: ditolak bila dipanggil lewat sudo (`SUDO_USER` terisi). Membaca job, menjalankan `op_pm2_deploy` (errexit tetap aktif) dengan output ke log, diapit penanda `=== ... dimulai ===` / `=== ... selesai (exit=N) ===` |
| `pm2-deploy-status` | `<app>` `[baris]` | - | `state:running\|success\|failed\|none`, `exit:`, `started:`, `finished:`, lalu `---` + tail log (1-2000 baris, default 200). Log tanpa penanda selesai dan unit tidak aktif = `failed` (terhenti) |
| `pm2-deploy-list` | - | - | Nama app yang deploy background-nya sedang berjalan, satu per baris |
| `security-status` | - | - | Read-only (jalan di dalam sandbox PHP-FPM): `ssh_ports:` (dari `sshd -T`), `panel_ports:` (`listen` vhost panel), `protected:` (gabungan keduanya), `ufw:`/`ufw_active:`/`ufw_default:`, `rule:<baris ufw show added>` (urutan = nomor aturan), `f2b:`/`f2b_active:`, `conf:<KEY>=<nilai>` (dari `/etc/fail2ban/yuuka-panel.env`), `jail:<nama>\|gagal\|diblokir\|total\|<ip ...>` |
| `security-fw` | `enable` \| `disable` \| `allow\|deny <port[/tcp\|udp]\|any> [ip/cidr]` \| `delete <nomor> <baris-aturan>` | - | UFW. Port `RE_FW_PORT` (1-65535, rentang `a:b` wajib protokol), IP/CIDR divalidasi `ipaddress` Python. `enable` selalu membuka port terlindungi dulu. Menolak: `deny` tanpa sumber pada port SSH/panel atau rentang port, `any` tanpa sumber, hapus aturan `allow`/`limit` untuk port SSH/panel/`OpenSSH`. `delete` harus menyertakan baris aturan persis seperti di `security-status` - kalau daftar sudah bergeser, ditolak ("muat ulang halaman"). Tolak dari IP = `ufw prepend deny`. |
| `security-f2b` | `apply` \| `set <KEY> <nilai>` \| `ignore-add\|ignore-del <ip/cidr>` \| `ban\|unban <jail\|all> <ip>` | - | Fail2ban. `KEY`: `MAXRETRY` 1-100, `WP_MAXRETRY` 1-200, `FINDTIME` 60-604800, `BANTIME` 60-31536000, `JAIL_SSHD\|JAIL_PANEL\|JAIL_WORDPRESS\|JAIL_RECIDIVE` 0/1. Jail `RE_F2B_JAIL`. `apply` menulis filter `yuuka-panel`/`yuuka-wordpress`, action `yuuka-nginx-deny` + helper `/usr/local/sbin/yuuka-nginx-ban` (validasi IP sendiri, `flock`, rollback bila `nginx -t` gagal), `conf.d/yuuka-banned.conf`, lalu `jail.d/yuuka.local` - diuji `fail2ban-client -t`, dikembalikan bila gagal, lalu reload. |
| `security-inner` | `fw\|f2b ...` | - | Internal: dipanggil `security-fw`/`security-f2b` lewat `systemd-run --wait --pipe` bila `/etc` read-only (sandbox PHP-FPM `ProtectSystem=full`). Ditolak bila dipanggil lewat sudo (`SUDO_USER` terisi). Sintaks argumen sudah dicek `security_fw_precheck`/`security_f2b_precheck` sebelum `systemd-run` (port 1-65535, CIDR, jail, kunci & nilai Fail2ban), lalu divalidasi ulang di sini bersama pengecekan yang butuh kondisi sistem (port terlindungi, daftar aturan). |
| `pm2-deploy` | `<app>` `[node_version]` `[build_command]` `[hapus_ekstra]` `[runtime]` | isi `ecosystem.config.cjs` | `runtime` (`RE_DEPLOY_RUNTIME`): versi Python, `go`, atau `bun`; kosong = Node.js. **Go**: `go_prepare_app` mengecek path binary (`apps[0].script`, di dalam folder app, bukan `.go`/`go.mod`), placeholder untuk app kosong; setelah build command, `go_build_app` menjalankan `go build -o <binary> .` (dilewati bila build command berisi `go build`), sebagai `nodeapps` dengan `GOPATH`/`GOCACHE` di home-nya, `GOTOOLCHAIN=local`, `GOENV=off`. Dependency install, `go build` dan build command dibatasi `DEPLOY_STEP_TIMEOUT` (900 detik, `as_nodeapps_timed`). Dipanggil lewat sudo saat deploy background app yang sama masih berjalan → ditolak. **Bun**: `bun_prepare_app` membuat placeholder `Bun.serve` lalu `bun install` bila ada `package.json` (`--frozen-lockfile` bila ada lockfile). **Python** (versi Python): sebelum start, `python_prepare_app` (sebagai `nodeapps`) membuat/memperbarui `.venv` dengan `uv venv --python`, menulis placeholder kalau app masih kosong, memasang dependency (`uv sync --frozen` / `uv pip install -r requirements.txt` / `-r pyproject.toml`), dan build command berjalan dengan `.venv/bin` di PATH. **Node.js**: Semua proses di file baru (app + worker) plus nama di `hapus_ekstra` (dipisah koma, worker yang baru dihapus/dinonaktifkan; tiap nama divalidasi `RE_APPNAME`) di-`pm2 delete` lalu didaftarkan ulang. Tulis ecosystem file (selalu `.cjs`, bukan `.js`, supaya kebal dari `"type": "module"` di `package.json` app itu sendiri) di bawah `nodeapps`, scaffold placeholder HTTP server di path script kalau belum ada file sama sekali (deploy pertama sebelum kode diupload), `nvm use <node_version>` (kalau diisi) sebelum start supaya versi Node per-app benar-benar dipakai (bukan cuma metadata), jalankan `build_command` (kalau diisi, TIDAK dijalankan saat create pertama kali karena folder masih kosong) di folder app, `pm2 start --update-env`, `pm2 save` **Deploy tanpa jeda**: kalau ecosystem berisi `yuukaBridge` + upstream `yuuka-zd-<app>.conf` ada + app online: jalankan `yuukaBridge` sebagai `<app>__zd` (file `~nodeapps/.yuuka-zd/<app>.config.cjs`, `autorestart: false`), tunggu port cadangan, alihkan upstream + reload, tunggu koneksi lama habis, delete + start seperti biasa, tunggu port utama, kembalikan upstream, hapus cadangan (lihat [Fitur Panel](Fitur-Panel.md#deploy-tanpa-jeda-zero-downtime)) |
| `pm2-ecosystem-read` | `<app>` | – | JSON `{"apps":[...],"repaired":bool,"error":string\|null}` dari `ecosystem.config.cjs` app saat ini (dievaluasi sebagai `nodeapps`), dipakai untuk mengadopsi entri worker yang ditulis manual (`NodeWorkerService::adoptManualWorkers()`). File dengan kesalahan sintaks melaporkan `error` + nomor baris; koma hilang di antara dua entri `apps[]` diperbaiki untuk pembacaan saja (`repaired: true`, file tidak diubah) |
| `pm2-start` / `pm2-stop` / `pm2-restart` / `pm2-reload` | `<app>` | – | Kontrol proses PM2 (sebagai user `nodeapps`) |
| `pm2-reset` | `<app>` | – | `pm2 reset` — reset counter Restarts ke 0 |
| `pm2-delete` | `<app>` | – | `pm2 delete` + `pm2 save` |
| `pm2-jlist` | – | – | `pm2 jlist` — sumber kebenaran status runtime Node.js |
| `pm2-describe` | `<app>` | – | `pm2 describe` |
| `pm2-logs` | `<app>` `[lines]` | – | Baca langsung file log live (bukan `pm2 logs`, tidak ada prefix `N\|nama \|`), maks 1000 baris dipaksa server |
| `pm2-logs-size` | `<app>` | – | Ukuran file log live saat ini (byte) — titik mulai stream real-time |
| `pm2-logs-tail` | `<app>` `<offset>` | – | Baca isi BARU sejak `offset` (baris pertama output = offset baru) — dipakai `nodejs_logs_stream.php` (SSE) |
| `pm2-logs-list` | `<app>` | – | Daftar file log arsip (per run start/restart/reload/deploy), terbaru dulu |
| `pm2-logs-read-archive` | `<app>` `<file>` `[lines]` | – | Baca satu file log arsip tertentu milik app itu |
| `pm2-flush` | `<app>` | – | Bersihkan log PM2 aplikasi (file log live) |
| `pm2-save` | – | – | `pm2 save` |
| `hermes-install` | `<app>` `<prepare\|start\|update>` | – | App Installer Hermes Agent. `prepare`: buat `/home/nodeapps/apps/<app>/data` (menolak folder yang sudah berisi) + tulis launcher `yuuka-hermes.cjs`. `start`/`update`: tulis runner lalu jalankan installer resmi (`--non-interactive --hermes-home <app>/data --skip-browser --skip-computer-use --channel stable`) di unit `systemd-run` `yuuka-hermes-<app>` (ditolak kalau unit itu masih berjalan). `update` mewajibkan instalasi pertama sudah selesai dan me-restart app PM2-nya setelah selesai. Root hanya menjalankan string tetap (libatomic1 best-effort + `exec runuser -u nodeapps`); semua file di folder app ditulis lewat `runuser -u nodeapps -- tee` (root tidak pernah menulis ke folder milik nodeapps) |
| `hermes-config` | `<app>` `custom` `<base_url>` `<model>` `<key_env\|->` | – | App Installer > Hubungkan 9Router. Wajib instalasi Hermes dari panel yang sudah selesai (`yuuka-hermes.cjs` + `.install-ok`). `base_url` dikunci ke `http://127.0.0.1:<port>/v1`; `model` harus diawali huruf/angka (tidak bisa jadi opsi CLI); `key_env` hanya NAMA env var atau `-`. Menjalankan `hermes config set` sebagai `nodeapps` (`env -C <app>/data`, `HERMES_HOME=<app>/data`): `model.provider` lebih dulu (penggantian provider membuang route lama), lalu `base_url`, `default`, `unset` `api_key`/`api`/`api_mode`/`transport` (diabaikan kalau memang belum ada), lalu `key_env` di-set atau di-unset. API key tidak pernah lewat op ini |
| `ninerouter-install` | `<app>` `<node_version>` `<versi\|latest>` `<fresh\|update>` | – | App Installer 9Router: `npm install --save-exact --omit=dev --ignore-scripts 9router@<versi>` sebagai `nodeapps` (`nvm use <node_version>`, gagal keras kalau versi itu tidak ada) di `/home/nodeapps/apps/<app>`, lalu runtime SQLite ke `<app>/data/runtime` (best-effort). `fresh` menolak folder yang sudah ada & tidak kosong, dan menghapus folder yang baru dibuatnya sendiri kalau npm gagal; `update` menolak folder tanpa `node_modules/9router` dan tidak pernah menghapus apa pun. Output diakhiri baris `SQLITE_RUNTIME=...` dan `VERSION=<x.y.z>` |
| `certbot-issue` | `<domain>` `<email>` `<key_type: rsa\|ecdsa>` | – | `certbot certonly --webroot --key-type ...` - hanya menerbitkan berkas sertifikat, TIDAK menyentuh Nginx. `key_type` default `rsa` di `SSLService::issueForDomain()` (kompatibilitas lebih luas - trust store beberapa CDN/proxy kadang belum mengenali chain ECDSA terbaru Let's Encrypt). `SSLService::issueForDomain()` yang menerapkan blok 443-nya setelah ini sukses (lihat `applySslForDomain()` di `NginxService`/`NodeService`) |
| `certbot-remove` | `<domain>` | – | `certbot delete --cert-name`; kalau domain tidak dikenal certbot (mis. sertifikat manual upload), fallback ke `rm -rf` langsung berkas di `/etc/letsencrypt/live/<domain>/` supaya Remove SSL tetap berhasil apa pun asal sertifikatnya |
| `panel-ssl-issue` | `<email>` | – | SSL untuk domain PANEL sendiri (Settings > SSL Panel) - domain diambil dari vhost panel yang sudah ada di disk, BUKAN dari argumen caller. Setelah certbot sukses, otomatis jalankan `yp repair panel` supaya vhost dapat blok `listen 443` + `.env` ikut sinkron (`SESSION_SECURE_COOKIE`/`APP_URL`) - lihat `wiki/Troubleshooting.md` |
| `ssl-manual-upload` | `<domain>` | JSON `{"cert":"...","key":"..."}` | Upload sertifikat SSL manual (Domain Management) - divalidasi ganda: PHP (`openssl_x509_check_private_key` dkk, sebelum dikirim) DAN bash (`openssl x509`/`openssl pkey` + cocokkan modulus, sebelum ditulis). Ditulis ke path yang SAMA PERSIS dengan konvensi certbot (`/etc/letsencrypt/live/<domain>/{fullchain,privkey}.pem`) supaya Nginx tidak perlu tahu asal sertifikatnya |
| `service-status` | `<svc>` | – | `systemctl is-active` — whitelist: `nginx`, `mariadb`, `cloudflared`, `php{7.4-8.4}-fpm` |
| `service-restart` | `<svc>` | – | `systemctl restart` — whitelist sama dengan `service-status` |
| `installer-version-info` / `installer-check-update` / `installer-self-update` / `installer-self-update-status` | – | – | Info versi & update mandiri installer/CLI `yp` |
| `mysqldump-db` | `<db>` `<outfile>` | – | `mysqldump --single-transaction --routines --triggers -u root`, output dikunci di `storage/backups` |
| `mysql-restore-db` | `<db>` `<infile>` | – | `mysql -u root <db> < infile` |
| `cloudflared-status` | – | – | `systemctl is-active cloudflared` |
| `cloudflared-start` / `-stop` / `-restart` | – | – | Kontrol service cloudflared |
| `cloudflared-version` | – | – | `cloudflared --version` |
| `disk-usage` | – | – | `df` untuk `/` (panel tidak bisa panggil `disk_total_space()` sendiri karena `open_basedir` tidak termasuk `/`) |
| `fs-mkdir-website` | `<domain>` | – | Buat `/var/www/<domain>/public` (+ `index.html` halaman default kalau `public/` kosong total), chown `www-data` |
| `fs-default-index-backfill` | – | – | **Khusus root** (dipanggil `yp repair panel`, tidak ada di whitelist `Executor`): tulis halaman default ke setiap `/var/www/<domain>/public` yang kosong total. Output: domain yang diisi + `TOTAL=<n>` |
| `fs-remove-website` | `<domain>` | – | Hapus `/var/www/<domain>` (menolak menghapus base dir itu sendiri) |
| `fs-remove-nodeapp` | `<app>` | – | Hapus `/home/nodeapps/apps/<app>` |
| `git-clone-website` | `<domain>` `<repo_url>` `[branch]` | – | `git clone --depth 1` langsung ke `/var/www/<domain>` (bukan sub-folder) — repo harus punya folder `public/` sendiri di root-nya (konvensi Laravel/Symfony/dst), itu yang jadi document root. HTTPS saja, token repo privat disisipkan di URL |
| `git-pull-website` | `<domain>` | – | `git pull --ff-only` di folder website — gagal bersih (tidak pernah merge/rebase) kalau ada perubahan lokal yang konflik atau branch divergen |
| `git-log-website` | `<folder> [n]` | – | Daftar commit untuk tab Deploy: record NUL `head`, `upstream`, lalu `commit<TAB>hash<TAB>short<TAB>unix<TAB>author<TAB>subject` (`--first-parent`, HEAD + `@{upstream}`, n 1–100) |
| `git-rollback-website` | `<folder> <hash 40 hex>` | – | `git reset --keep` ke commit itu sebagai pemilik situs. Ditolak bila commit tidak ada, bukan leluhur HEAD/upstream (branch lain), HEAD detached, atau ada perubahan lokal yang akan tertimpa |
| `git-status-website` | `<domain>` | – | Branch + commit hash + pesan commit + tanggal terakhir, record NUL-delimited (`is_git`, `branch`, `commit`, `message`, `date`) |
| `git-clone-nodeapp`, `git-pull-nodeapp`, `git-status-nodeapp`, `git-log-nodeapp`, `git-rollback-nodeapp` | `<app> ...` | – | Sama seperti varian website, di `/home/nodeapps/apps/<app>` sebagai `nodeapps` |
| `nginx-zd-upstream` | `<app> <port\|delete>` | – | Tulis `/etc/nginx/conf.d/yuuka-zd-<app>.conf` (`upstream yuuka_zd_<app> { server 127.0.0.1:<port>; }`, port 1024–65535), `nginx -t` (gagal → isi lama kembali), reload. `delete` ditolak selama masih ada vhost yang memakai upstream itu |
| `port-check` | `<port>` | – | Cek port sedang listening atau bebas (`ss -ltn`) |
| `files-list` | `<scope>` `<name>` `[relpath]` | – | List isi direktori (NUL-delimited: `type`, `size`, `mtime`, `mode`, `name`) |
| `files-read` | `<scope>` `<name>` `<relpath>` | – | Baca isi file mentah (raw output, tidak di-`trim()`) |
| `files-write` | `<scope>` `<name>` `<relpath>` | isi file | Tulis file **sebagai pemilik scope** (`www-data`/`nodeapps`). File sementara di folder yang sama lalu `mv` atomik; mode file lama dipertahankan |
| `files-mkdir` | `<scope>` `<name>` `<relpath>` | – | `mkdir -p` sebagai pemilik scope |
| `files-delete` | `<scope>` `<name>` `<relpath>` `[orphan-confirmed]` | – | Soft-delete — dipindah ke `.trash/` di dalam scope, bukan `rm -rf` langsung |
| `files-rename` | `<scope>` `<name>` `<relpath>` `<newbasename>` `[orphan-confirmed]` | – | Rename dalam direktori yang sama saja |
| `files-extract-zip` | `<scope>` `<name>` `[relpath]` | isi ZIP | Ekstrak ZIP yang baru di-upload (belum pernah jadi file fisik) ke folder tujuan, dengan pengecekan zip-slip |
| `files-extract` | `<scope>` `<name>` `<relpath-zip>` | – | Ekstrak file `.zip` yang **sudah ada di disk** ke folder baru di sebelahnya (nama = nama ZIP tanpa ekstensi) |
| `files-compress` | `<scope>` `<name>` `<relpath-dir>` `<dest_name.zip>` `<item1>` `[item2...]` | – | Bikin ZIP baru dari beberapa file/folder terpilih (maks 100 item) di direktori yang sama |
| `files-copy` / `files-move` | `<src_scope>` `<src_name>` `<src_relpath>` `<dest_scope>` `<dest_name>` `<dest_relpath>` `[orphan-confirmed]` | – | Salin/pindah, termasuk lintas website↔website atau nodeapp↔nodeapp. Kalau `dest_relpath` sudah ada, item ditempel sebagai duplikat `nama_N.ext` (N terkecil yang kosong); `move` ke path yang sama = tidak berubah. Baris `FINAL=<relpath akhir>` selalu dicetak |
| `files-chmod` | `<scope>` `<name>` `<relpath>` `<mode>` `[orphan-confirmed]` | – | `chmod`, 3 digit oktal, digit terakhir (other) tidak boleh punya bit tulis |
| `files-search` | `<scope>` `<name>` `<query>` | – | `find -iname` dalam scope, maks 500 hasil, timeout 20 detik |
| `files-trash-list` | `<scope>` `<name>` | – | Isi Recycle Bin scope tsb |
| `files-trash-restore` | `<scope>` `<name>` `<trash_entry>` | – | Kembalikan ke lokasi asal (dicatat di file `.origpath` sidecar) |
| `files-trash-delete` | `<scope>` `<name>` `<trash_entry>` | – | Hapus permanen satu entri trash |
| `files-trash-empty` | `<scope>` `<name>` | – | Kosongkan seluruh Recycle Bin scope tsb |
| `backup-tar-website` | `<domain>` `<outfile>` | – | `tar czf` folder website ke `storage/backups` |
| `backup-tar-nodeapp` | `<app>` `<outfile>` | – | `tar czf` folder aplikasi Node.js |
| `restore-tar-website` | `<infile>` `<domain>` | – | Arsip dibaca sebagai `panel`, lalu diekstrak sebagai `www-data` (hanya anggota `<domain>/`, `--no-same-owner`) |
| `restore-tar-nodeapp` | `<infile>` `<app>` | – | Sama, diekstrak sebagai `nodeapps` |
| `backup-upload-s3` | `<filename>` | JSON `{"endpoint","region","bucket","prefix","access_key","secret_key"}` | Upload satu file backup (sudah ada di `storage/backups`) ke storage S3-compatible (AWS S3 atau Backblaze B2 via `--endpoint-url`) pakai `aws s3 cp`, dijalankan sebagai user `panel`. Kredensial hanya lewat stdin/env var proses `aws`, tidak pernah lewat argv/log. Endpoint B2 → region diambil dari endpoint; checksum default AWS CLI v2 dimatikan (`when_required`) |
| `backup-download-s3` | `<filename>` `<key>` | JSON config S3 | Ambil backup yang hanya ada di cloud ke `storage/backups/<filename>` (sebagai `panel`, tidak pernah menimpa file yang ada) |
| `backup-delete-s3` | `<key>` | JSON config S3 | `aws s3 rm` satu objek backup |
| `backup-download-gdrive` | `<filename>` `<remote_path>` | JSON config Drive | Sama, dari Google Drive (`rclone copyto`) |
| `backup-delete-gdrive` | `<remote_path>` | JSON config Drive | `rclone deletefile` |
| `backup-test-s3` | – | JSON sama seperti `backup-upload-s3` | Tes koneksi: tulis `<prefix>.yuuka-panel-test.txt` ke bucket (ditimpa tiap tes), error dari provider diteruskan apa adanya |
| `backup-upload-gdrive` | `<filename>` | JSON `{"token","client_id","client_secret","folder_id","prefix"}` | Upload satu file backup ke Google Drive pakai `rclone copyto`. `token` adalah hasil `rclone authorize "drive"` yang dijalankan admin sendiri (panel tidak melakukan alur OAuth). Config rclone dibuat di file sementara per-panggilan lalu langsung dihapus setelah upload. `rclone` berjalan sebagai user `panel` |
| `terminal-runtime-map` | – | baris `<path>\t<php>\t<node>` | Tulis `/etc/yuuka-panel/terminal/runtime.map` (644): versi PHP / Node.js per folder project untuk Terminal. Path wajib di bawah `/var/www/` atau `/home/nodeapps/apps/`, PHP `X.Y`, Node mayor saja; satu baris tidak valid = seluruh peta ditolak |
| `cron-write` | `<jobid>` (`panel-<id>`) | isi file cron | Tulis `/etc/cron.d/<jobid>` |
| `cron-delete` | `<jobid>` | – | Hapus file cron |
| `log-tail` | `<logkey>` `[lines]` | – | Tail log, whitelist logkey, maks 2000 baris |
| `log-clear` | `<logkey>` | – | Kosongkan log (hanya `nginx-access:*` / `nginx-error:*`) |
| `log-traffic-daily` | `<domain>` | – | Request per hari dari access log domain tsb (termasuk yang sudah dirotasi `.gz`), output `YYYY-MM-DD<TAB>count` |
| `panel-basicauth-set` | `enable <user> <bcrypt_hash>` atau `disable` | – | Tulis/hapus snippet `auth_basic` di vhost panel |
| `panel-security-entrance-set` | `enable <path>` atau `disable` | – | Pindahkan form login panel ke path rahasia — lihat [Model Keamanan](Keamanan.md) |
| `plugin-install-zip` | – | isi ZIP plugin | Ekstrak ke `PLUGIN_DIR/<slug>` — **slug dibaca dari `plugin.json` di dalam paket**, bukan argumen. Output berisi baris `SLUG:<slug>` untuk dibaca PHP |
| `plugin-install-git` | `<repo_url>` `[branch]` | – | `git clone --depth 1` ke lokasi sementara, baca slug dari `plugin.json`, pindah ke `PLUGIN_DIR/<slug>` |
| `plugin-remove` | `<slug>` | – | Hapus `PLUGIN_DIR/<slug>` sepenuhnya |
| `plugin-exec` | `<slug>` `<script>` `[args...]` | opsional, diteruskan ke script | **Trust model root penuh** — jalankan `PLUGIN_DIR/<slug>/bin/<script>.sh` sebagai root apa adanya. Lihat [Pengembangan Plugin](Plugin-Development.md) |

Subcommand di luar daftar ini **selalu** ditolak (`exit 2`), tidak peduli
argumen apa pun yang diberikan. Daftar putih ini ada **dua lapis** — sekali
di `panel-exec.sh` sendiri (blok `case` dispatch) dan sekali lagi di sisi
PHP (`Executor::WHITELIST`); keduanya harus sinkron atau subcommand yang
baru ditambahkan akan ditolak PHP sebelum sempat menyentuh
`panel-exec.sh` sama sekali.

## Pola Validasi Argumen

Semua argumen dicocokkan ke salah satu regex tetap sebelum dipakai
(`require_match`). Di bash, `$` pada `[[ =~ ]]` hanya cocok di akhir string.
Padanannya di PHP (`Validator`) memakai modifier `D` karena alasan yang sama
(tanpa `D`, PCRE juga cocok sebelum newline di akhir). Paritas keduanya
diuji di `tests/unit/ValidatorParityTest.php` (lihat [Tes & CI](Testing.md)):

| Nama | Regex | Dipakai untuk |
|---|---|---|
| `RE_SITENAME` | `^[a-zA-Z0-9_][a-zA-Z0-9._-]{0,199}$` | Nama file config Nginx (karakter pertama bukan `-`/`.`) |
| `RE_APPNAME` | `^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,63}$` | Nama aplikasi Node.js / PM2 (karakter pertama bukan `-`, supaya tidak terbaca sebagai opsi `pm2`) |
| `RE_DOMAIN` | `^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+$` | Nama domain |
| `RE_EMAIL` | `^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$` | Email (Certbot) |
| `RE_DBNAME` | `^[a-zA-Z0-9_]{1,64}$` | Nama database |
| `RE_LINES` | `^[0-9]{1,4}$` | Jumlah baris log |
| `RE_PORT` | `^[0-9]{1,5}$` | Nomor port |
| `RE_CRONID` | `^panel-[0-9]+$` | ID file cron |
| `RE_CHMOD_MODE` | `^[0-7][0-7][0-7]$` | Mode chmod File Manager — digit terakhir (other) tidak boleh 2/3/6/7 (bit tulis) |
| `RE_FM_SCOPE` | `^(website\|nodeapp\|www\|nodeapps)$` | Scope File Manager |
| `RE_NODE_VERSION` | `^[0-9]{1,3}$` | Versi Node.js untuk `nvm use` di `pm2-deploy` & `ninerouter-install` |
| `RE_PY_VERSION` | `^3\.1[0-9]$` | Versi Python (uv) aplikasi Python di `pm2-deploy` |
| `RE_DEPLOY_RUNTIME` | `^(3\.1[0-9]\|go\|bun)$` | Argumen ke-5 `pm2-deploy` (runtime aplikasi) |
| `RE_NINEROUTER_VERSION` | `^(latest\|[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,4})$` | Versi paket npm `9router` (`ninerouter-install`) - diinterpolasi ke `npm install '9router@<versi>'`, charset-nya tidak bisa keluar dari kutip tunggal |
| `RE_BUILD_COMMAND` | `^[a-zA-Z0-9_./ -]{1,255}$` | Build command Node.js app — charset sengaja tidak mengizinkan karakter shell sama sekali (titik koma, pipe, ampersand, backtick, `$()`, kurung kurawal, `<>`), walau tetap diinterpolasi ke dalam string `bash -lc "..."` di `as_nodeapps()` |
| `RE_GIT_URL` | `^https://[a-zA-Z0-9._~:/?#@!$&*+,;=%-]{1,200}$` | URL repo Git (HTTPS saja — tidak ada dukungan `git@host:path` SSH) |
| `RE_GIT_BRANCH` | `^[a-zA-Z0-9._/-]{1,200}$` | Nama branch Git |
| `RE_SECURITY_ENTRANCE_PATH` | `^[a-zA-Z0-9_-]{3,64}$` | Path rahasia Security Entrance |
| `RE_BASICAUTH_USERNAME` | `^[a-zA-Z0-9_.-]{3,64}$` | Username BasicAuth |
| `RE_BCRYPT_HASH` | `^\$2[abxy]\$[0-9]{2}\$[A-Za-z0-9./]{53}$` | Hash bcrypt password BasicAuth |
| `RE_RESTARTABLE_SERVICE` | `^(nginx\|mariadb\|cloudflared\|php{7.4-8.4}-fpm)$` | Whitelist `service-restart` |
| `RE_ENABLE_DISABLE` | `^(enable\|disable)$` | Mode `enable`/`disable` untuk BasicAuth & Security Entrance |

> **Catatan bounded repetition (`{n,m}`):** hindari batas atas yang terlalu
> besar tanpa alasan (misal `{1,500}`) — beberapa implementasi regex
> (`RE_DUP_MAX`) diam-diam gagal mencocokkan APAPUN begitu batas atasnya
> melewati ambang tertentu (dikonfirmasi langsung: `{1,256}` sudah gagal,
> `{1,200}` masih aman, di lingkungan yang dipakai untuk kerja pada
> codebase ini). Kalau menambah regex baru dengan batas besar, uji dulu
> `[[ "test" =~ $RE_VAR ]]` manual sebelum deploy.

Path file/direktori selalu ditambah pengecekan `require_path_within()`:
`realpath -m` hasilnya harus berada tepat di bawah base directory tetap
(`/var/www`, `/home/nodeapps/apps`, `storage/backups`, dst) — kalau tidak,
langsung ditolak, tidak peduli apakah regex nama-nya lolos.

## Menambah Subcommand Baru

Kalau perlu menambah operasi privileged baru:

1. Tulis fungsi `op_xxx()` baru mengikuti pola validasi di atas — **selalu**
   validasi argumen dulu sebelum dipakai, jangan pernah interpolasi
   variabel yang belum divalidasi ke command yang dieksekusi.
2. Tambahkan satu baris ke blok `case` dispatch di paling bawah file.
3. Pastikan pemanggil di PHP (`Executor::run()`) juga memvalidasi argumen
   yang sama di sisi PHP (`Validator` class) — validasi dua lapis adalah
   prinsip desain yang tidak boleh dilewati (lihat
   [Model Keamanan](Keamanan.md)).
