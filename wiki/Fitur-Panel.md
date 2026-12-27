# Fitur Panel

[← Kembali ke Home](Home.md)

Menu sidebar (`panel-src/public/partials/sidebar.php`) dan permission RBAC
yang menjaganya (lihat [RBAC & Role](RBAC.md) untuk role mana yang punya
akses):

| Menu | File halaman | Permission view | Service utama |
|---|---|---|---|
| Dashboard | `dashboard.php` | `monitoring.view` | `SystemService` |
| Website PHP | `websites.php` | `website.view` | `NginxService` |
| Node.js Apps | `nodejs.php` | `nodejs.view` | `NodeService`, `EnvService`, `HealthCheckService` |
| App Installer | `app_installer.php` | `apps.view` (instal/update: `apps.install`) | `AppInstallerService`, `NineRouterInstallerService`, `AppCatalog` |
| File Manager | `file_manager.php` | `files.view` (tulis: `files.manage`) | `FileManagerService` |
| Database | `databases.php` | `database.view` | `DatabaseService` |
| Domain | `domains.php` | `domain.manage` | `DomainService`, `SSLService` |
| Cron Jobs | `cron.php` | `cron.view` | `CronService` |
| Backup | `backups.php` | `backup.view` | `BackupService` |
| Log | `logs.php` | `logs.view` | `LogService` |
| Cloudflare Tunnel | `cloudflare.php` | `monitoring.view` | `CloudflareService` |
| Manajemen User | `users.php` | `users.manage` | `UserService` |
| Pengaturan | `settings.php` | `settings.manage` | — (tabel `settings`) |

> Kolom "File halaman" di atas adalah nama file `.php` sesungguhnya di
> `panel-src/public/`, tapi URL yang dipakai admin **tidak** pakai
> ekstensi (`/dashboard`, bukan `/dashboard.php`) — Nginx men-`rewrite`
> URL tanpa ekstensi ke file `.php`-nya secara internal, dan me-301-kan
> link `.php` lama ke bentuk bersihnya (lihat `module_panel_nginx_vhost`
> di `modules/panel.sh`). Sesi yang habis (idle timeout atau belum login
> sama sekali) sekarang juga mengingat halaman yang sedang dibuka —
> setelah login ulang, otomatis kembali ke situ, bukan selalu ke
> Dashboard (`Auth::requireLogin()`/`enforceSessionPolicy()` di
> `auth.php`, param `?redirect=`).

## Dashboard

Ringkasan sistem real-time: status service inti (`SystemService::
serviceStatuses()` — nginx, mariadb, php-fpm, dst lewat `service-status`
subcommand di panel-exec.sh), jumlah aplikasi Node.js yang sedang running
(`nodejsRunningCount()` — dihitung dari `pm2 jlist` live, bukan tabel DB),
dan statistik umum (`summary()`). Data live disegarkan lewat polling AJAX
(`public/ajax_stats.php`, `public/ajax_pm2.php`) tanpa reload halaman.

## Website PHP

CRUD website statis/PHP native, ditangani `NginxService`:

- `createWebsite($domain, $phpVersion, $userId, $gitRepoUrl, $gitBranch)` —
  membuat direktori document root (lewat `fs-mkdir-website`) **atau**,
  kalau URL Git diisi, `git clone --depth 1` langsung ke situ (lewat
  `git-clone-website` — repo harus punya folder `public/` sendiri di
  root-nya, konvensi Laravel/Symfony/dst, karena document root vhost
  selalu `<domain>/public`), menulis vhost Nginx (lewat
  `nginx-write-config` — divalidasi `nginx -t` sebelum diaktifkan, otomatis
  rollback ke config lama kalau invalid), lalu `nginx-enable`.
- `gitPull($id, $userId)` / `gitStatus($id)` — tombol Pull/Update di tabel
  Website: Git **terdeteksi otomatis** dari folder `.git` di disk (termasuk repo
  yang di-clone manual lewat terminal, dan situs yang nama foldernya beda dari
  domain — folder dibaca dari `document_root` lewat `siteDirName()`).
  `git pull --ff-only`
  di tempat (gagal bersih, tidak pernah merge/rebase otomatis kalau ada
  konflik/divergen), dan info branch + commit hash + pesan commit terakhir
  yang ditampilkan di tabel.
- **Clone proyek** (`ProjectCloneService`, subcommand `project-clone`) —
  tombol Clone di Aksi setiap Website/Node.js App menyalin isi proyek ke
  Website/App lain (mis. satu repo Git berisi bagian PHP dan Node). Hanya
  menambah/menimpa file; `node_modules`, `.env`, `ecosystem.config.cjs` dan
  `.git` (kecuali dicentang) tidak ikut. Jalankan ulang untuk sinkronisasi.
- **Salin/pindah lintas Website <-> Node.js** di File Manager diizinkan;
  pemilik file otomatis disesuaikan (www-data / nodeapps).
- **Halaman default** — website baru (tanpa Git, atau repo Git tanpa folder
  `public/`) langsung berisi `public/index.html` "It works. Welcome!"
  (tema gelap, menampilkan domain, document root, status, protokol).
  Hanya ditulis ke folder `public/` yang **kosong total**, tidak pernah
  menimpa file apa pun. `yp repair panel` (juga dijalankan `update.sh`)
  mengisi website lama yang `public/`-nya masih kosong (sebelumnya 403).
  Saat ZIP aplikasi diekstrak ke folder itu (App Installer / Upload &
  Extract ZIP), `index.html` default dihapus **hanya kalau isinya masih
  persis sama** dengan aslinya; yang sudah diedit tetap disimpan.
- **Node.js: Deploy dari Git** (`git-clone/pull/status-nodeapp`) — isi URL
  repo + branch saat Tambah Aplikasi; repo yang sudah ada di folder app
  terdeteksi otomatis dan punya tombol Pull. Kalau Pull membawa commit
  baru, aplikasi langsung di-deploy ulang seperti **Terapkan & Restart**:
  build command (satu perintah, mis. `npm ci` atau `npm run build`; tanpa
  `&&`, `;` atau `|`) dijalankan dengan versi
  Node.js aplikasi, lalu app + worker didaftarkan ulang di PM2. Tidak ada
  commit baru → tidak di-restart. App yang sedang di-Stop tetap berhenti.
  Pull dari Terminal tidak memicu ini; jalankan `pm2 restart <nama>` di
  Terminal atau Restart di panel. **Traffic Analysis** Node.js
  (tab `Traffic Analysis` di Settings) memakai access log Nginx domain app,
  sama seperti Website (`TrafficService`, cache 5 menit; log `-ssl` ikut
  dibaca). Kolom **Traffic** di tabel Website/Node.js berisi sparkline 14 hari.
- `toggleWebsite($id, $enable, $userId)` — enable/disable vhost tanpa
  menghapus file (`nginx-enable`/`nginx-disable`).
- `deleteWebsite($id, $deleteFiles, $userId)` — hapus vhost
  (`nginx-delete`), opsional sekalian hapus folder document root
  (`fs-remove-website`).
- `enableWildcard($id, $userId)` / `disableWildcard($id, $userId)` —
  Cloudflare for SaaS "Custom Hostname": website ini jadi `default_server`
  Nginx, menerima domain apa pun yang diarahkan ke port wildcard-nya.
  **Lebih dari satu situs (website maupun aplikasi Node.js) boleh
  mengaktifkan ini sekaligus** (sejak migration `2026072901`) — tiap slot
  dapat **port lokal sendiri** (`wildcard_port`, dipilih otomatis lewat
  `NginxService::findFreeWildcardPort()`: coba port 80 dulu untuk slot
  pertama/lama, baru rentang 8880-8979 untuk slot berikutnya), bukan
  selalu berbagi port 80 — Nginx memang cuma boleh punya satu
  `default_server` per `listen`, tapi itu artinya per PORT, bukan per
  server, jadi banyak port berbeda masing-masing boleh punya
  `default_server` sendiri. Slot non-80 sengaja `listen 127.0.0.1:<port>`
  (bukan semua-interface) karena satu-satunya jalur masuk yang
  dimaksudkan untuk slot itu adalah Tunnel Cloudflare-nya sendiri yang
  jalan lokal — beda dari slot port-80 yang memang publik (perilaku lama,
  dipertahankan apa adanya). `NginxService::wildcardSlots()` daftar semua
  slot aktif lintas kedua tabel. Aplikasi/website customer sendiri yang
  harus baca header `Host` untuk tahu ini request tenant mana — panel
  tidak ikut campur di situ.

  **Wajib untuk deployment mode `tunnel`/`hybrid`**: kalau Fallback Origin
  Custom Hostname kamu adalah domain yang di-route lewat Cloudflare
  Tunnel (bukan IP publik langsung), Tunnel-nya sendiri **wajib** punya
  **Catch-All Rule** yang diarahkan ke `http://127.0.0.1:<port slot
  ini>` (untuk slot pertama, sama dengan route domain panel/app biasa:
  `http://127.0.0.1:80`) — bukan dibiarkan default (`http_status:404`).
  Ini gara-gara cloudflared mencocokkan request berdasarkan header `Host`
  yang benar-benar dikirim, dan trafik Custom Hostname SaaS diteruskan
  Cloudflare dengan `Host` = domain custom milik tenant (bukan domain
  Fallback Origin kamu) — jadi tidak akan pernah cocok dengan rule
  hostname eksplisit mana pun, selalu jatuh ke Catch-All. Tanpa ini,
  semua request Custom Hostname langsung dapat 404 instan dari Tunnel
  sendiri, sebelum sempat menyentuh Nginx/app sama sekali (tidak akan
  muncul di log Nginx maupun `journalctl -u cloudflared`, jadi gampang
  disangka masalah di panel padahal bukan). Dashboard Cloudflare versi
  baru tidak lagi expose Catch-All Rule lewat UI "Add route" — harus
  di-set lewat API `PUT
  /accounts/{account_id}/cfd_tunnel/{tunnel_id}/configurations`,
  menambahkan satu entri di akhir array `ingress` **tanpa** field
  `hostname`. Lihat [Troubleshooting](Troubleshooting.md) untuk contoh
  perintahnya.

  **Lebih dari satu SaaS/slot wildcard sekaligus** — riset ke dokumentasi
  resmi Cloudflare (bukan tebakan, lihat sumber di bawah) memastikan:
  Host header yang dilihat cloudflared untuk mencocokkan `ingress` rule
  **selalu** domain custom milik tenant, apa pun override "Custom Origin
  Server"/SNI yang di-set di Cloudflare for SaaS — jadi trafik dari SATU
  Tunnel yang sama, ke berapa pun banyak zone SaaS, akan selalu jatuh ke
  **Catch-All yang sama**. Satu-satunya cara memisahkan trafik dua "pool"
  SaaS yang berbeda adalah lewat **Tunnel Cloudflare yang benar-benar
  terpisah** (instance `cloudflared` kedua/ketiga/dst, bukan cuma ingress
  rule tambahan di Tunnel yang sama) — masing-masing Tunnel independen
  boleh punya Catch-All Rule sendiri, diarahkan ke port slot wildcard yang
  berbeda-beda di panel ini. Panel **belum** mengotomasi pembuatan Tunnel
  tambahan (modul `cloudflare.sh` cuma pasang satu service `cloudflared`
  via token) — untuk slot kedua dst, admin perlu manual:
  1. Zero Trust Dashboard > Networks > Tunnels > Create a tunnel (dapat
     token baru).
  2. Aktifkan wildcard di panel untuk situs yang diinginkan, catat port
     yang di-assign (ditampilkan di tab Domain & SSL/Domain).
  3. Install `cloudflared` instance kedua secara manual di server (unit
     systemd baru, token file terpisah dari
     `/etc/cloudflared/tunnel.env` yang sudah dipakai instance pertama)
     dijalankan dengan token dari Tunnel baru itu.
  4. Set Catch-All Rule Tunnel baru itu ke `http://127.0.0.1:<port slot>`
     lewat API (sama caranya seperti Tunnel pertama).
  5. Arahkan Fallback Origin zone SaaS kedua ke domain yang di-CNAME ke
     Tunnel baru itu (bukan Tunnel pertama).

Sumber riset: [Configuring Cloudflare for SaaS](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/start/getting-started/),
[Custom origin server](https://developers.cloudflare.com/cloudflare-for-platforms/cloudflare-for-saas/start/advanced-settings/custom-origin/)
(host header tetap domain custom tenant meski origin di-override),
[Tunnel ingress configuration](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/do-more-with-tunnels/local-management/configuration-file/)
(pencocokan ingress rule berdasarkan HTTP Host header, bukan SNI).

Setiap website terikat ke satu versi PHP-FPM tertentu (`php_version`,
kolom di tabel `websites`) — pool PHP-FPM per versi sudah disiapkan saat
instalasi ([Instalasi](Instalasi.md) tahap 6).

### Settings (popup, sama pola dengan Node.js Apps)

Klik ikon gear di baris website membuka modal berisi iframe, pola identik
dengan Settings Node.js Apps (`partials/embed_header.php`/`embed_footer.php`,
`partials/website_settings_nav.php` jadi sidebar vertikal di dalam modal /
btn-group horizontal di mode halaman penuh). Setiap kepentingan adalah
**halaman/tab tersendiri** (bukan digabung dalam satu form besar seperti
`website_advanced.php` sebelumnya) — masing-masing punya aksi simpan
sendiri:

- **Umum** (`website_settings.php`) — edit Domain/Versi PHP/Document Root.
  `NginxService::updateWebsite()` menulis config situs BARU dulu
  (tervalidasi `nginx -t`) sebelum config lama dihapus, jadi config yang
  ditolak tidak pernah meninggalkan situs tanpa apa pun yang melayaninya.
  Mengganti Domain **tidak** memindahkan file di server (Document Root
  diedit terpisah) dan otomatis menonaktifkan SSL untuk domain baru
  (sertifikat lama tidak valid untuknya) — aturan Redirect yang menempel
  ke domain lama ikut dipindahkan ke nama domain baru.
- **Domain** (`website_domains.php`) — `NginxService::addDomain()`/
  `removeDomain()`/`listDomains()`: tiap domain tambahan dapat situs
  Nginx sendiri, semuanya melayani Document Root & versi PHP yang sama
  dengan domain primary. Domain primary tidak bisa dihapus dari sini.
  Wildcard Hostname (Cloudflare for SaaS) juga di sini. Kolom SSL cuma
  status ringkas — kelola sertifikatnya di tab **SSL**.
- **SSL otomatis saat dibuat**: form Tambah Website / Aplikasi Node.js punya
  centang "Terbitkan SSL otomatis" (default aktif). Setelah dibuat, panel mencoba
  `certbot` untuk domain itu; kalau gagal (DNS belum mengarah, rate limit), website
  tetap jadi dan muncul peringatan, SSL bisa diulang dari halaman SSL.
- **Catch-all HTTPS**: installer/update menulis `/etc/nginx/conf.d/00-yuuka-default-ssl.conf`
  (`listen 443 ssl default_server`, sertifikat self-signed, `return 444`). Tanpa
  ini, domain yang belum punya blok 443 sendiri jatuh ke vhost panel dan menampilkan
  HTML panel.
- **SSL** (`website_ssl.php`) — Issue SSL (Let's Encrypt, pilih tipe
  sertifikat **RSA** default atau **ECDSA**, lihat bagian [Domain](#domain)
  di bawah untuk alasannya), Remove SSL, dan Upload SSL Manual, untuk tiap
  domain website ini. Node.js Apps punya halaman sejenis di
  `nodejs_ssl.php`.
- **Limit Access** (`website_limit_access.php`) — dua jenis rule
  independen per website:
  - *Limit Access*: HTTP Basic Auth (`auth_basic`) di-scope ke satu path
    prefix (`location <path> { auth_basic ...; auth_basic_user_file ...; }`).
    Password di-hash `PASSWORD_BCRYPT` (sama seperti `panel_users`) baik
    untuk baris DB maupun berkas htpasswd yang benar-benar dibaca Nginx
    (`/etc/nginx/htpasswd/la-<rule_id>.htpasswd`, ditulis lewat
    subcommand `nginx-write-htpasswd` — lihat
    [Referensi panel-exec.sh](Panel-Exec-Reference.md)) — satu berkas per
    rule, kredensial satu path tidak pernah otomatis berlaku di path lain.
  - *Deny Access*: blokir ekstensi file tertentu di path tertentu, lewat
    `location` regex (`^<path-escaped>.*\.(ext1|ext2)$ { deny all; }`).
    Path di-escape (`preg_quote`) sebelum disisipkan ke regex Nginx supaya
    karakter seperti `.` di path tidak berlaku sebagai wildcard.
- **Deploy** (`website_autodeploy.php`) — rollback ke commit sebelumnya,
  riwayat deploy, dan webhook git (setiap push menjalankan Git Pull
  otomatis). Lihat [Deploy: Rollback & Riwayat](#deploy-rollback--riwayat)
  dan [Auto Deploy (Webhook Git)](#auto-deploy-webhook-git).
- **Default Index**, **URL Rewrite**, **Redirect**, **Traffic Control**,
  **Hotlink Protection**, **Reverse Proxy** — lihat penjelasan masing-
  masing di bawah. Kecuali Redirect dan Reverse Proxy, semuanya kolom
  langsung di tabel `websites`, disimpan lewat satu method bersama
  `NginxService::updateAdvanced()` (tiap tab hanya mengubah kolom yang
  jadi tanggung jawabnya sendiri, kolom lain dikirim ulang apa adanya dari
  state saat ini) yang lalu memanggil `regenerateAllConfigs()` — menulis
  ulang config SETIAP domain terdaftar situs ini.

  **Redirect** (`website_redirect.php`, tabel `website_redirects`) — beda
  dari lima lainnya: **satu rule per domain**, bukan satu setting
  sitewide. Sebuah domain milik situs ini boleh redirect ke URL lain
  sementara domain lain di situs yang sama tetap melayani konten asli —
  cocok untuk skenario "domain alias lama redirect ke domain utama".
  Tiap rule punya Status Code (301/302/307/308) dan toggle *Include URI
  Parameters* (aktif: path+query yang diakses ditempel otomatis di
  belakang Target URL; nonaktif: selalu redirect persis ke Target URL).
  Mengganti nama domain primary (tab Umum) otomatis memindahkan rule-nya
  ke nama baru.

  **Traffic Control**: `limit_req_zone`/`limit_conn_zone` Nginx cuma
  valid di context `http{}`, tidak bisa per-`server{}` — tiap situs yang
  mengaktifkan salah satu dari Rate Limit/Maximum Connections
  (total)/Maximum Connections per IP dapat baris di satu file bersama
  `/etc/nginx/conf.d/panel-rate-limits.conf` (auto-include bawaan
  nginx.conf stok Debian/Ubuntu), full di-generate ulang dari SEMUA situs
  yang salah satu dari ketiganya aktif tiap kali ada perubahan
  (`nginx_build_rate_limit_zones_config()`). Nama zone di-hash dari
  domain (MD5 12 karakter, prefix beda per jenis zone: `zone_`/`connt_`/
  `connip_`) — sengaja bukan sekadar ganti karakter non-alnum jadi
  underscore, karena dua domain berbeda seperti `a.b.com` dan `a-b.com`
  bisa collide jadi nama zone yang sama dengan skema sederhana itu.
  **Maximum Bandwidth per Request** murni `limit_rate` per-lokasi, tidak
  butuh zone bersama.

  **Hotlink Protection**: `valid_referers` Nginx pada `location` khusus
  ekstensi file yang dilindungi (URL Suffix, input tag-chip pisah koma —
  lihat `assets/js/tag-chip-input.js`, widget vanilla JS tanpa dependency
  yang cuma menampilkan preview pill di atas input teks biasa, tidak
  mengubah format data yang dikirim). *Allow Empty HTTP_REFERER* (default
  aktif) mengontrol apakah akses tanpa header Referer sama sekali
  (curl/akses langsung) diizinkan — nonaktifkan untuk proteksi lebih
  ketat. *Response* menentukan kode HTTP yang dikembalikan saat hotlink
  terdeteksi (default 403, bisa diganti mis. 404).

  **Reverse Proxy** (tabel `website_reverse_proxies`) — path prefix →
  target URL, repeatable, ditambah: **WebSocket Support** (default aktif,
  pilih antara snippet `proxy-params.conf` dengan header Upgrade/
  Connection atau `proxy-params-basic.conf` tanpanya — WAJIB Nginx-nya
  sudah `sudo bash update.sh` sebelum snippet keduanya ada di server),
  **Enable Caching** (`proxy_cache panel_proxy_cache;` — satu cache pool
  BERSAMA lintas situs, dideklarasikan sekali oleh installer di
  `/etc/nginx/conf.d/panel-proxy-cache.conf`, bukan per-rule), **Send
  Domain** (header `Host` custom ke upstream, default `$host` meneruskan
  domain asli pengunjung), dan **Show Proxy Path** (aktif: path diteruskan
  apa adanya ke upstream; nonaktif: prefix path dipangkas sebelum
  diteruskan — dikendalikan murni lewat ada/tidaknya trailing slash pada
  `proxy_pass`, perilaku baku Nginx).

  **Keamanan validasi**: Document Root dan target URL (Redirect/Reverse
  Proxy) dibatasi charset ketat (`Validator::documentRoot()`/`targetUrl()`)
  karena diselipkan langsung ke directive Nginx (`root .../`,
  `proxy_pass .../`) — tanpa ini, sebuah nilai yang mengandung `;`/newline
  bisa menyuntik directive Nginx tambahan di luar yang dimaksud (beda dari
  `custom_rewrite_rules` yang MEMANG sengaja raw passthrough).
- **Response Log** (`website_response_log.php`) — Access Log & Error Log
  Nginx per domain (pilih domainnya lewat dropdown kalau situs ini punya
  lebih dari satu), pakai `LogService::nginxAccess()`/`nginxError()` yang
  sama dengan halaman Log global (`/logs`), cuma di-scope otomatis ke
  domain situs ini. Node.js Apps punya versi sejenis di
  `nodejs_response_log.php` — terpisah dari tab **Logs**-nya yang berisi
  output PM2 (stdout/stderr aplikasi), karena Access/Error Log adalah log
  Nginx sebagai reverse proxy-nya, bukan log aplikasinya sendiri.
- **Traffic Analysis** (`website_traffic.php`) — request/hari dari access
  log Nginx domain primary, termasuk log yang sudah dirotasi (`.1` +
  `.gz`, lewat operasi `log-traffic-daily`/`op_log_traffic_daily` yang
  parsing `awk` atas format `combined` bawaan Nginx). Bukan real-time/SSE
  (data harian, push tiap detik tidak ada gunanya) — grafik area SVG
  polos (garis + gradient, gridline, maksimal 8 label sumbu-X biar tidak
  padat), tanpa library chart eksternal.
- **Backup** (`website_backup.php`) — trigger `BackupService::backupWebsite()`
  + riwayat backup terfilter untuk domain ini saja (sebelumnya tombol
  "Backup Sekarang" langsung di tabel utama, riwayatnya cuma bisa dilihat
  gabung semua situs di Pengaturan > Backup & Restore).

## Node.js Apps

Bagian paling kompleks, ditangani `NodeService`. Prinsip inti: **status
runtime selalu dari `pm2 jlist` langsung**, tabel `nodejs_apps` cuma
metadata (lihat [Arsitektur](Arsitektur.md) pilar #2).

- `createApp(...)` — validasi port bebas (`isPortAvailable`/
  `findFreePort`, range default 3000-3999, dicek juga lewat `port-check`
  di server), menulis `ecosystem.config.cjs` PM2 (lewat `pm2-deploy`,
  dijalankan sebagai user `nodeapps`; ekstensi selalu `.cjs` supaya
  Node tidak salah mengira file ini ES module walau `package.json` app-nya
  sendiri punya `"type": "module"`), lalu `pm2 save` supaya bertahan
  setelah reboot. `build_command` **tidak** dijalankan saat create (folder
  proyek masih kosong, baru diisi lewat File Manager/git setelahnya) —
  baru benar-benar jalan di redeploy berikutnya. Kalau file script yang
  dikonfigurasi belum ada sama sekali (deploy pertama sebelum kode
  diupload), `pm2-deploy` men-scaffold placeholder HTTP server minimal
  (CommonJS atau ESM, dideteksi dari `package.json` app kalau sudah ada)
  supaya app tetap berhasil start alih-alih create gagal total dengan
  "Script not found". Placeholder ini menyajikan halaman default yang sama
  dengan website (baris "Entry Script" berisi path script-nya).
- `updateApp(...)` — edit konfigurasi (Start/Build Command, NODE_ENV,
  Instances, Exec Mode, Autorestart, Watch, Max Memory Restart, versi
  Node.js) lewat tab **Settings > Umum**, langsung redeploy PM2 dengan
  config baru. Versi Node.js dan Build Command sekarang **benar-benar
  dipakai saat deploy** (`nvm use <versi>` sebelum `pm2 start`; Build
  Command dijalankan di folder app sebagai user `nodeapps`) — sebelumnya
  cuma metadata tampilan.
- `controlApp($id, $action, $userId)` — start/stop/restart/reload/**reset
  restart counter** lewat subcommand `pm2-start`/`pm2-stop`/`pm2-restart`/
  `pm2-reload`/`pm2-reset`. Di UI, kelima aksi ini muncul lewat klik pada
  kolom Status (bukan tombol terpisah) — popup kecil berisi ikon, posisinya
  dihitung manual dari tombol yang diklik (bukan Bootstrap Dropdown, yang
  ternyata tidak reliable diposisikan di dalam tabel yang bisa di-scroll).
- `addDomain($id, $domain, $userId)` / `removeDomain(...)` /
  `listDomains($id)` — satu app boleh punya lebih dari satu domain, masing-
  masing situs Nginx sendiri (`node-<domain>.conf`) tapi proxy ke port yang
  sama. Domain pertama yang ditambahkan jadi "primary" (kolom `domain` di
  `nodejs_apps`, ditampilkan di tabel utama).
- `enableWildcard($id, $userId)` / `disableWildcard(...)` — sama seperti
  Website PHP di atas: Cloudflare for SaaS Custom Hostname, boleh lebih
  dari satu slot aktif lintas tabel `websites`+`nodejs_apps`, tiap slot
  dapat port lokal sendiri (lihat penjelasan lengkap + cara setup Tunnel
  tambahan di bagian Website PHP).
- `combinedStatus()` — gabungan data `pm2 jlist` (runtime) + tabel
  `nodejs_apps` (metadata) untuk ditampilkan di UI.
- `importUnmanaged($pm2Name, $userId)` — mengambil alih proses PM2 yang
  sudah berjalan tapi belum terdaftar di panel (misalnya dideploy manual
  sebelumnya) ke dalam pencatatan panel.
- `deleteApp($id, $deleteFiles, $userId)` — `pm2-delete` + hapus semua
  domain (bukan cuma primary) + opsional hapus folder aplikasi
  (`fs-remove-nodeapp`).
- `getLogs($id, $lines)` / `clearLogs($id)` — baca langsung dari file log
  live (bukan `pm2 logs`, lihat subbagian **Log per-run & real-time** di
  bawah) / `pm2-flush`. Ecosystem config selalu set `merge_logs: true`
  supaya log cluster mode (>1 instances) tidak tercecer ke file terpisah
  per-worker.

### Deploy di background

Build bisa jauh lebih lama dari batas request HTTP (`npm run build`,
`go build`, `bun install`, `uv sync` pertama kali), yang dulu berakhir 504
dari Nginx walau proses tetap jalan. Sekarang aksi UI berikut **langsung
kembali** dan deploy-nya berjalan sebagai unit systemd sementara
`yuuka-deploy-<app>` (`pm2-deploy-start`):

| Aksi | Halaman |
|---|---|
| Tambah Aplikasi (termasuk clone Git + build pertama) | daftar Node.js / Python / Go / Bun |
| Git Pull (kalau ada commit baru) | daftar aplikasi, atau otomatis lewat [webhook](#auto-deploy-webhook-git) |
| Rollback / Maju ke commit | Settings > [Deploy](#deploy-rollback--riwayat) |
| Simpan & Redeploy | Settings > Umum |
| Terapkan & Restart | Environment, Worker |

- **Kartu progres** dengan log live (polling `ajax_deploy_status` tiap 2
  detik), status Berjalan / Sukses / Gagal, waktu mulai/selesai. Halaman
  boleh ditutup — deploy tetap jalan di server. Di halaman daftar kartu
  muncul untuk deploy yang dimulai dari browser itu (hasil akhir tampil
  sekali, halaman dimuat ulang otomatis setelah sukses); **Settings** selalu
  menampilkan deploy terakhir aplikasi itu (log dilipat kalau sukses,
  terbuka kalau gagal). Baris aplikasi di daftar diberi badge **Deploying**.
- **Satu deploy per aplikasi**: redeploy kedua, deploy sinkron dari tempat
  lain (worker, installer), dan hapus aplikasi ditolak dengan pesan
  "masih berjalan" sampai deploy selesai.
- **Build gagal tidak mematikan versi lama**: PM2 baru disentuh setelah
  build sukses, jadi aplikasi tetap melayani dengan versi sebelumnya; app
  baru yang build-nya gagal tetap terdaftar (perbaiki lalu redeploy).
- Log disimpan di server: `/opt/server-panel/storage/logs/deploy/<app>.log`
  (+ `<app>.prev.log` deploy sebelumnya), root-only.
- Installer (9Router, Hermes) dan aksi worker tambah/ubah/hapus tetap
  deploy sinkron (butuh hasilnya langsung).

### Log per-run & real-time (`nodejs_logs.php`)

`out_file` dan `error_file` di ecosystem config **sengaja** diarahkan ke
path yang SAMA (`/home/nodeapps/.pm2/logs/<pm2_name>.log`) — bukan default
PM2 (`<name>-out.log`/`<name>-error.log` terpisah) — supaya stdout+stderr
bercampur di satu file sesuai urutan waktu, dan supaya panel bisa baca
langsung dari file itu alih-alih lewat `pm2 logs` (yang menambahkan prefix
`<id>|<nama> |` di tiap baris, berguna kalau memantau banyak app sekaligus
di satu terminal, cuma jadi noise di sini karena selalu cuma satu app yang
ditampilkan).

Setiap `start`/`restart`/`reload`/deploy ulang (`rotate_pm2_log()` di
`panel-exec.sh`) memindahkan isi file live yang sedang berjalan ke arsip
`<pm2_name><YYYYMMDDHHMMSSmmm 17-digit>.log`, lalu **mengosongkan** (bukan
menghapus/rename) file live-nya di tempat — PM2 tetap memegang file
descriptor yang sama sejak proses itu start, rename akan membuat PM2 terus
menulis ke file yang sudah dipindah namanya (descriptor mengikuti inode,
bukan path), sedangkan truncate di tempat langsung membuat tulisan
berikutnya otomatis mulai dari offset 0 lagi tanpa perlu `pm2 reloadLogs`
(yang efeknya ke SEMUA app di daemon PM2 yang sama, bukan cuma satu).
Dropdown "Run sebelumnya" di halaman Logs membaca daftar arsip ini
(`pm2-logs-list`) dan bisa membuka isinya (`pm2-logs-read-archive`) sebagai
tampilan statis (bukan live).

Log saat ini (bukan arsip) tampil **real-time** lewat Server-Sent Events
(`nodejs_logs_stream.php`, lihat `app/helpers/sse.php`) — baris baru
otomatis muncul tanpa refresh manual. Stream berbasis offset byte
(`pm2-logs-tail`), jadi cuma konten BARU yang dikirim tiap tick (bukan
tail ulang seluruh file), dan koneksi sengaja diputus paksa tiap ~55 detik
lalu disambung ulang otomatis dari sisi klien (bukan mengandalkan
auto-reconnect bawaan `EventSource`, yang akan meminta ulang URL awal apa
adanya dan menyebabkan baris lama terkirim dobel) — supaya satu worker
PHP-FPM tidak tertahan tanpa batas waktu.

**App yang sudah dideploy SEBELUM update ini** masih menulis ke path log
lama (default PM2) sampai di-redeploy ulang — buka **Settings > Umum**
app tersebut lalu **Simpan** (tanpa perlu ubah apa pun) untuk memicu
`pm2-deploy` ulang dan pindah ke path log baru.

Statistik CPU/RAM/Uptime/Restart di tabel Node.js Apps dan widget
Dashboard juga **real-time**, tapi lewat polling `/ajax_pm2` tiap 3 detik
(bukan SSE — cukup untuk angka yang berubah pelan, dan memakai ulang pola
`data-refresh-url`/`panel:refresh` yang sudah ada, lihat `app.js`'s
`PanelNodeStats.apply()`), bukan Server-Sent Events seperti log.

### Settings (popup, bukan halaman terpisah)

Klik ikon gear di baris aplikasi membuka **modal berisi iframe**, bukan
navigasi ke halaman baru — pola yang sama dengan "Open in Terminal" di
File Manager. Halaman aslinya (`nodejs_settings.php`, `nodejs_domains.php`,
`nodejs_env.php`, `nodejs_logs.php`, `nodejs_health.php`,
`nodejs_autodeploy.php`, `nodejs_backup.php`) tetap ada sebagai file terpisah dan tetap bisa diakses
langsung (mode non-popup, misal lewat bookmark) — saat dibuka dengan
`?embed=1` (dari dalam iframe), halaman merender versi ringkas: tanpa
sidebar/topbar panel (`partials/embed_header.php`/`embed_footer.php`), dan
navigasi antar-tab (`partials/nodejs_settings_nav.php`) jadi sidebar
vertikal di kiri, bukan baris tombol horizontal di atas.

### Environment Variables (`nodejs_env.php`)

Dikelola per-aplikasi lewat `EnvService`. Nilai disimpan **terenkripsi**
di tabel `app_env_variables` (`var_value_enc`, AES-256-GCM, kunci dari
`APP_KEY` di `.env` — lihat [Keamanan](Keamanan.md)). Nilai secret
disamarkan (`••••••••`) di UI dengan tombol show/hide, mendukung
import/export format `.env` (`parseDotEnv()`/`toDotEnvExport()`).
Perubahan baru berlaku setelah menekan **Terapkan & Restart** (menulis
ulang `ecosystem.config.cjs` lalu `pm2 start ... --update-env`).

`ecosystem.config.cjs` adalah **hasil generate** dari database
(`NodeService::buildEcosystem()`) — jangan diedit manual, perubahan di file
akan tertimpa pada penerapan berikutnya. Proses tambahan seperti worker
dikelola di tab **Worker**.

Tab **Settings > Umum** menampilkan semua proses yang ditulis ke
`ecosystem.config.cjs` (app utama + setiap worker, dengan status PM2) dan
tombol **Tambah Proses** (nama PM2, script, exec mode, instances, max
memory; otomatis mewarisi semua env app). Membuka tab ini juga langsung
mengimpor entri `apps[]` yang masih ditulis manual di file ke database,
tanpa redeploy.

Kalau file hasil edit manual punya kesalahan sintaks, panel menampilkan
pesannya beserta nomor baris (tidak lagi "tidak ada entri tambahan").
Koma yang hilang di antara dua entri `apps[]` (`} {`) diperbaiki otomatis
saat dibaca sehingga worker tetap terimpor. File yang benar-benar tidak
bisa dibaca disalin dulu ke `ecosystem.config.cjs.invalid-<waktu>` sebelum
panel menulis ulang file tersebut.

### Worker (`nodejs_workers.php`)

Proses PM2 tambahan milik satu aplikasi (queue worker, scheduler, dst.),
disimpan di tabel `nodejs_app_workers` (`NodeWorkerService`) dan ikut
digenerate sebagai entri `apps[]` tambahan di `ecosystem.config.cjs`:

- **Mewarisi semua environment variable app** (default; bisa dimatikan per
  worker) plus `NODE_ENV`, dengan **override env per-worker** (format
  `.env`, terenkripsi) — mis. `PORT` lain untuk worker yang juga listen.
- Nama proses PM2, script (relatif ke folder app), argumen, instances,
  exec mode, max memory, cron restart, autorestart, aktif/nonaktif.
- Ikut **start/stop/restart/reload/reset** bersama app induk, ikut dihapus
  saat app dihapus; log sendiri di `~/.pm2/logs/<nama-worker>.log`.
- **Adopsi otomatis**: entri `apps[]` tambahan yang dulu ditulis manual di
  `ecosystem.config.cjs` diimpor ke database sebelum file ditulis ulang
  (Terapkan & Restart / simpan Pengaturan), jadi tidak hilang lagi. Env
  yang sama persis dengan env app tidak disimpan sebagai override (sudah
  diwarisi). Bisa juga dipicu manual: **Import dari ecosystem.config.cjs**.

### Health Check (`nodejs_health.php`)

`HealthCheckService` — cek HTTP periodik per aplikasi (GET/HEAD/POST) lewat
cURL PHP langsung (**tidak** lewat shell, URL tidak pernah menyentuh
command line). Status: `healthy` / `unhealthy` / `timeout` /
`connection_refused` / `unknown`. Dijalankan oleh
`scripts/health_check_runner.php` lewat cron sistem `* * * * *`
(`runDueChecks()` — hanya menjalankan yang sudah lewat interval-nya).
Murni informasional; **PM2 tetap satu-satunya sumber kebenaran** untuk
apakah proses benar-benar hidup.

## Python Apps (`/python`)

Tab **Python** di samping PHP / Node.js. Halaman yang sama dengan Node.js
Apps (`public/python.php` meng-include `nodejs.php` dengan runtime
`python`). Mesinnya juga sama: proses PM2 di bawah user `nodeapps`, vhost
proxy, domain & SSL, Environment, Worker, Logs, Health Check, Traffic, Git
Pull (otomatis build & restart), Clone, Backup. Bedanya:

- **Versi Python lewat uv**, bukan Python sistem. `uv` adalah binary root di
  `/usr/local/bin/uv` (rilis resmi GitHub, dicek sha256). Build Python
  dipasang oleh `nodeapps` sendiri di `~nodeapps/.local/share/uv/python`
  (`modules/python.sh`). Katalog 3.10–3.15; instalasi baru / `update.sh`
  memasang 3.13 bila belum ada satu pun. Tambah/update dari **Sistem >
  Python** atau `sudo yp python add|update`.
- **Virtualenv per aplikasi** di `<app>/.venv`, dibuat ulang otomatis kalau
  hilang, rusak, atau versi Python diganti. uv menautkan venv lewat folder
  minor (`cpython-3.13-linux-...`), jadi update patch tidak merusak venv.
- **Dependency dipasang tiap deploy** (Simpan & Redeploy, Git Pull, Start
  untuk app yang belum terdaftar): `uv.lock` + `pyproject.toml` → `uv sync
  --frozen --no-dev`; else `requirements.txt` → `uv pip install -r`; else
  `pyproject.toml` → dependensinya saja (`uv pip install -r pyproject.toml`).
- **Start command = argumen untuk `.venv/bin/python`** (PM2 `interpreter:
  none`, tanpa shell). Contoh: `app.py`, `-m uvicorn main:app --host
  127.0.0.1 --port $PORT`, `-m gunicorn -w 2 -b 127.0.0.1:$PORT app:app`,
  `-m streamlit run app.py --server.port $PORT`. `$PORT` diganti port
  aplikasi; env `PORT` juga tersedia. `Validator::pythonStartCommand`:
  tanpa kutip/metakarakter shell, tanpa `..`, tanpa path absolut (juga
  `--opsi=/...` atau `unix:/...`) - berlaku juga untuk Go & Bun.
- **Selalu 1 proses fork** (cluster mode PM2 khusus Node.js). Skala lewat
  server-nya sendiri, mis. `gunicorn -w 4`.
- **Env otomatis**: `PYTHONUNBUFFERED=1` (log langsung tampil di Logs),
  `VIRTUAL_ENV`, dan `PATH` diawali `.venv/bin`. `NODE_ENV` tidak dikirim.
- **Build command** berjalan di dalam venv (mis. `python manage.py
  collectstatic --noinput`), aturan karakternya sama dengan Node.js.
- **Placeholder** untuk app baru yang masih kosong (tidak pernah menimpa
  file): `app.py` → server `http.server` kecil; `-m uvicorn|gunicorn
  modul:attr` → `modul.py` berisi app ASGI/WSGI `attr` + `requirements.txt`
  berisi server itu (hanya kalau belum ada file dependency).
- **Worker**: script `worker.py`, atau script `-m` dengan argumen `celery -A
  proj worker`. Dijalankan dengan Python venv yang sama.
- **Terminal**: di folder app Python, `.venv` aktif otomatis (prompt
  menampilkan `py 3.13`); `python`, `pip`/`uv pip`, `gunicorn`, dst. milik
  app itu. Build Python uv di-bind read-only ke sandbox.
- **Clone proyek** melewati `.venv` dan `__pycache__` (venv berisi path
  absolut app asalnya); tujuan membuat venv sendiri saat deploy.

Database: kolom `nodejs_apps.runtime` (`node`/`python`) dan
`python_version` (migrasi `2026122600_python_apps.sql`); `node_version` app
Python dikosongkan.

## Go & Bun Apps (`/golang`, `/bun`)

Tab **Go** dan **Bun** di samping Python, halaman dan mesin yang sama
(`public/golang.php` / `bun.php` meng-include `nodejs.php`; PM2 di bawah
`nodeapps`, domain/SSL, env, worker, log, git pull dengan build & restart
otomatis, clone, backup). Keduanya **satu versi untuk seluruh server**,
dipasang dari **Sistem > Tools** (atau `sudo yp tool install go|bun`):

- **Go**: toolchain resmi dari `proxy.golang.org` (modul
  `golang.org/toolchain`), dicek hash `h1:` terhadap `sum.golang.org`,
  dipasang di `/usr/local/go` (root), symlink `go`/`gofmt` di
  `/usr/local/bin`.
- **Bun**: binary rilis GitHub `oven-sh/bun`, dicek dengan
  `SHASUMS256.txt` rilis yang sama, di `/usr/local/bin/bun` (+ `bunx`).
  CPU tanpa AVX2 memakai build `baseline`.

Versi terpasang disimpan di settings `go_version` / `bun_version` (sinkron
dari `yp` dan halaman Sistem). Form Tambah Aplikasi menonaktifkan tombol
Deploy selama runtime-nya belum terpasang.

**Aplikasi Go**
- Start command = `<binary> [argumen]`, binary relatif ke folder app
  (default `bin/app`; bukan file `.go`/`go.mod`). PM2 menjalankan binary itu
  langsung (`interpreter: none`), `$PORT` diganti port aplikasi, env `PORT`
  juga ada.
- **Tiap deploy dibangun ulang** sebagai `nodeapps`: build command (kalau
  diisi, mis. `go mod tidy`) dulu, lalu `go build -o <binary> .`. Kalau build
  command sendiri berisi `go build` (mis. `go build -o bin/app
  ./cmd/server`), build default dilewati. Cache modul/build di
  `~nodeapps/go` dan `~nodeapps/.cache/go-build`; `GOFLAGS=-buildvcs=false`,
  `GOTOOLCHAIN=local` (go.mod yang butuh Go lebih baru → update Go di
  Sistem > Tools), `GOENV=off`, proxy + `sum.golang.org` dipatok (modul
  privat via `GOPRIVATE` tidak didukung).
- `go.sum` sebaiknya ikut di repo; kalau belum ada, deploy gagal dengan
  petunjuk (isi build command `go mod tidy`).
- App kosong mendapat placeholder `main.go` + `go.mod` (bertanda
  `yuuka-default-index`). `main.go` placeholder dihapus otomatis begitu ada
  `go.mod` sendiri atau file `.go` lain, jadi tidak bentrok dengan kode asli.
- Worker: binary lain, mis. `bin/worker` (dibangun lewat build command),
  atau binary yang sama dengan argumen berbeda.

**Aplikasi Bun**
- Start command = argumen untuk `bun`: `index.ts`, `src/index.ts`,
  `run start` (script di `package.json`). PM2 menjalankan
  `/usr/local/bin/bun` (`interpreter: none`). NODE_ENV tetap dipakai.
- Tiap deploy: `bun install` kalau ada `package.json` (`--frozen-lockfile`
  bila ada `bun.lock`/`bun.lockb` - lockfile yang tidak cocok ditolak), lalu build command
  (mis. `bun run build`) dengan `node_modules/.bin` di PATH.
- App kosong dengan start `*.ts`/`*.js` mendapat placeholder `Bun.serve`.

Keduanya selalu 1 proses fork. **Terminal** mengenali project Go
(`go.mod`) / Bun (`bun.lock`, `bunfig.toml`) di prompt; cache Go/Bun di
sandbox ada di `/tmp`.

## Deploy: Rollback & Riwayat

Tab **Deploy** di Settings Website (`website_autodeploy.php`) dan Settings
aplikasi Node.js / Python / Go / Bun (`nodejs_autodeploy.php`), untuk
proyek yang berupa repo git (di-clone panel atau lewat Terminal).

**Rollback** — tabel commit branch yang sedang di-checkout (30 terakhir,
`git log --first-parent` dari HEAD *dan* upstream-nya):

- Badge **Aktif** = commit yang sedang dilayani, **Terbaru di remote** =
  `origin/<branch>`, **pernah di-deploy** = ada di riwayat deploy.
- **Rollback ke sini** (commit lebih lama) / **Maju ke sini** (lebih baru,
  mis. setelah rollback) menjalankan `git reset --keep <commit>` sebagai
  user pemilik proyek (`www-data` / `nodeapps`). Website langsung melayani
  isi commit itu; aplikasi di-build & restart di background (seperti Git
  Pull, aplikasi yang di-Stop tetap Stop).
- Aman untuk data: perubahan lokal yang belum di-commit tidak pernah
  dibuang (git menolak kalau file yang berubah juga berbeda di commit
  tujuan), file di luar git (`.env`, upload, `node_modules`, `.venv`) tidak
  disentuh. Hanya commit dari riwayat branch ini yang bisa dipilih.
- Branch-nya tetap, jadi Git Pull / push berikutnya membawa kode kembali ke
  commit terbaru di remote. Centang **Jeda webhook** (default tercentang
  bila webhook aktif) supaya push berikutnya tidak langsung menimpa
  rollback; aktifkan lagi di bagian webhook setelah perbaikan di-push.
- Clone dari panel dangkal (`--depth 1`): riwayat dimulai dari commit saat
  clone, ditambah semua commit yang masuk lewat Git Pull sesudahnya —
  setiap versi yang pernah ter-deploy lewat panel selalu bisa dipilih.

**Riwayat deploy** — setiap perubahan commit (Git Pull dari tombol, dari
webhook, dan rollback; pull tanpa commit baru tidak dicatat): waktu, sumber
+ user, commit sebelum → sesudah, status (`success`, `failed`, `deploying`
→ diselesaikan dari status deploy background saat halaman dibuka,
`stopped`, `unknown`) dan keterangan. 100 baris terakhir per proyek.

RBAC sama dengan Git Pull: lihat = `website.view` / `nodejs.view`,
rollback = `website.create` / `nodejs.control`.

### Deploy tanpa jeda (zero-downtime)

Kartu **Deploy tanpa jeda** di tab Deploy aplikasi Node.js / Python / Go /
Bun (nonaktif secara default). Tanpa ini setiap deploy menjalankan
`pm2 delete` + `pm2 start`: pengunjung mendapat `502` selama aplikasi start
(uji dengan app yang butuh 3 detik untuk start: 95% request gagal).

Saat diaktifkan, panel memilih **port cadangan** (rentang 38000–38999, unik
terhadap port app, port API dan port cadangan lain), membuat upstream Nginx
`yuuka_zd_<app>` di `/etc/nginx/conf.d/yuuka-zd-<app>.conf` (menunjuk port
app), lalu menulis ulang vhost semua domain + slot wildcard app itu supaya
`proxy_pass http://yuuka_zd_<app>`. Tidak ada restart; berlaku mulai deploy
berikutnya. Setiap deploy aplikasi yang sedang **online**:

1. Build seperti biasa (versi lama tetap melayani).
2. Versi baru dijalankan sebagai proses PM2 `<app>__zd` di port cadangan
   (env `PORT` = port cadangan). Kalau gagal / crash / port tidak terbuka
   dalam 90 detik → deploy **gagal** dan versi lama tidak disentuh sama
   sekali (log 30 baris terakhir proses cadangan ada di log deploy).
3. Upstream dialihkan ke port cadangan + `nginx reload` (graceful). Panel
   menunggu koneksi ke proses lama habis (maks. 30 detik), jadi request
   yang sedang berjalan — termasuk POST — tidak diputus.
4. Proses utama (dan worker) di-delete + start seperti biasa, tunggu port
   utama terbuka.
5. Upstream kembali ke port utama, reload, tunggu koneksi ke cadangan habis,
   proses cadangan dihapus.

Kalau proses utama gagal start di langkah 4, Nginx tetap di versi baru
lewat proses cadangan (situs tetap hidup) dan deploy dilaporkan gagal;
deploy berikutnya yang berhasil membereskannya sendiri. App yang sedang
Stop, upstream yang belum ada, atau port cadangan yang dipakai proses lain
→ deploy biasa (dicatat di log deploy).

Syarat & batasan:

- Aplikasi harus listen di port dari env `PORT` (bukan angka di kode).
- Selama beberapa detik ada dua salinan app: RAM dua kali lipat, dan
  scheduler / bot / koneksi keluar di dalam proses utama ikut berjalan dua
  kali. Worker (tab Worker) tetap restart biasa.
- Berlaku untuk deploy (Git Pull, webhook, rollback, simpan pengaturan / env)
  dan trafik lewat Nginx. Tombol Restart tetap restart biasa; akses langsung
  ke `IP:port` tidak ikut dialihkan.
- Koneksi panjang (WebSocket, streaming > 30 detik) ke proses lama tetap
  terputus saat proses itu dihentikan; klien menyambung ulang.
- Nama aplikasi / worker berakhiran `__zd` dicadangkan.

## Auto Deploy (Webhook Git)

Bagian **Webhook auto-deploy** di tab **Deploy** (lihat di atas).
Setelah diaktifkan, server git memanggil `https://<panel>/webhook?id=<id>`
setiap ada push, dan panel menjalankan **Git Pull yang sama dengan
tombolnya**:

- Website: `git pull --ff-only` di folder situs.
- Aplikasi: git pull, lalu (kalau ada commit baru) build & restart di
  background seperti [Deploy di background](#deploy-di-background). Aplikasi
  yang sedang di-Stop tidak di-restart. Kalau deploy lain masih berjalan,
  webhook menunggu sampai selesai (maks. 15 menit).

| Server git | Pasang di | Isi |
|---|---|---|
| GitHub | Settings → Webhooks → Add webhook | Payload URL, Content type `application/json`, Secret, *Just the push event* |
| GitLab | Settings → Webhooks | URL, *Secret token*, *Push events* |
| Gitea / Forgejo | Settings → Webhooks → Add webhook (Gitea) | Target URL, POST, `application/json`, Secret, *Push events* |
| Bitbucket Cloud | Repository settings → Webhooks | URL, Secret, *Repository push* |
| CI / skrip | — | `curl -fsS -X POST -H "X-Yuuka-Token: <secret>" -d '{"ref":"refs/heads/main"}' '<url>'` |

- **Secret** dibuat panel (48 hex) dan **hanya ditampilkan sekali**. *Buat
  Secret Baru* mengganti secret (yang lama langsung ditolak), URL tetap.
- **Branch yang dipantau**: kosong = branch yang sedang di-checkout di
  server. Push ke branch lain, push tag, dan penghapusan branch diabaikan
  (tercatat sebagai `ignored`).
- **Dijeda** (switch Aktif dimatikan): kiriman tetap diverifikasi dan
  dicatat, tapi tidak men-deploy. **Hapus Webhook**: URL langsung 404.
  Webhook ikut terhapus saat website/aplikasinya dihapus.
- **Antrian**: satu deploy per webhook pada satu waktu. Push yang masuk saat
  deploy berjalan dicatat `queued` dan dijalankan **sekali** lagi setelah
  deploy itu selesai (beberapa push beruntun digabung), jadi commit terakhir
  selalu ter-deploy.
- Server git hanya menunggu ~10 detik: panel membalas `202` dulu
  (`fastcgi_finish_request`), git pull & build berjalan sesudahnya.
- **Riwayat kiriman** (50 terakhir): waktu, provider + IP, ref, commit,
  status (`success`, `failed`, `running`, `queued`, `ignored`, `rejected`,
  `ping`), keterangan, durasi. Kredensial di URL repo (`https://user:token@`)
  disamarkan dari pesan error.
- RBAC: lihat = `website.view` / `nodejs.view`; aktifkan, ubah, hapus =
  `website.create` / `nodejs.control` (sama dengan tombol Git Pull).

Kode respons: `200` ping, `202` diterima/diabaikan/antri, `401` tanda
tangan salah, `404` webhook tidak ada, `405` bukan POST, `409` folder belum
repo git, `413` payload > 5 MB, `429` lebih dari 30 kiriman/menit. Detail
keamanannya di [Model Keamanan](Keamanan.md#webhook-auto-deploy).

## App Installer

Katalog aplikasi siap pakai (`AppCatalog`, data saja) - satu form
membuat domain baru + memasang aplikasinya. Dua jenis runtime:

- **PHP** (WordPress, Joomla, Drupal, phpBB, Custom ZIP) -
  `AppInstallerService::installApp()`: website PHP baru + database
  (opsional) + ekstrak source ke `public/`.
- **Node.js** (`'runtime' => 'nodejs'` di katalog: **9Router** lewat
  `NineRouterInstallerService`, **Hermes Agent** lewat
  `HermesInstallerService`): hasilnya app biasa di menu Node.js Apps (PM2),
  jadi Start/Stop/Logs/Env/Domain & SSL/Backup langsung tersedia tanpa
  kode khusus. Hermes sebenarnya aplikasi Python, tapi PM2 menjalankannya
  lewat launcher Node kecil sehingga dikelola dengan cara yang sama.

Semua instalasi dicatat di tabel `installed_apps` (lihat
[Skema Database](Skema-Database.md)) dan memakai pola saga: kalau satu
langkah gagal, langkah yang sudah jalan di-undo terbalik sehingga tidak
ada website/app/folder yatim.

### 9Router (AI gateway)

[9Router](https://github.com/decolua/9router) (npm `9router`, Next.js)
menyediakan satu endpoint OpenAI-compatible (`/v1`) untuk Claude Code,
Codex, Cursor, Cline dkk dengan fallback otomatis antar provider/akun.

Alur instal (`NineRouterInstallerService::install()`):

1. `panel-exec.sh ninerouter-install <app> 22 <versi|latest> fresh` -
   `npm install 9router@<versi>` sebagai dependency **lokal** di
   `/home/nodeapps/apps/<app>` (user `nodeapps`, Node.js 22 via nvm,
   `--ignore-scripts`), lalu memasang runtime SQLite (better-sqlite3) ke
   `<app>/data/runtime` dengan `DATA_DIR` yang benar. Postinstall paket
   sengaja dilewati: ia memasang runtime ke `~/.9router` (salah tempat)
   dan systray2 (ikon tray desktop, tidak berguna di server). Kalau
   better-sqlite3 gagal terpasang, 9Router otomatis fallback ke
   `node:sqlite`/sql.js.
2. `NodeService::createApp()` - script PM2
   `node_modules/9router/app/custom-server.js` (port lokal otomatis
   3000-3999, `max_memory_restart` 1G) dan env:
   `HOSTNAME=127.0.0.1` (port tidak terbuka ke publik, satu-satunya
   jalan masuk lewat Nginx), `DATA_DIR=<app>/data`, `NODE_PATH`,
   `BASE_URL`, serta `INITIAL_PASSWORD`/`JWT_SECRET`/`API_KEY_SECRET`/
   `MACHINE_ID_SALT` acak (tersimpan terenkripsi di tab Env).
3. Vhost dengan `proxy_profile = 'streaming'`: `proxy_buffering off`,
   `proxy_request_buffering off`, timeout 900 detik,
   `client_max_body_size 100m` - respons AI di-stream token demi token
   selama bermenit-menit dan request membawa konteks percakapan besar
   (batas default Nginx 1 MB). Profil ini tersimpan di
   `nodejs_apps.proxy_profile` sehingga tetap dipakai saat SSL diaktifkan
   atau domain ditambah belakangan.

**CLI bawaan paket (`9router`) sengaja tidak dipakai**: CLI itu menu TUI
interaktif dan sebelum start membunuh (`kill -9`) semua proses di server
yang command line-nya mengandung `next-server` - termasuk app Next.js
pelanggan lain yang berjalan di bawah user `nodeapps` yang sama.

Setelah instal, flash menampilkan **password dashboard awal sekali**
(tetap bisa dilihat lagi di Node.js Apps > Env sebagai `INITIAL_PASSWORD`
sampai admin menggantinya dari dashboard 9Router). Langkah lanjutan yang
disarankan: aktifkan SSL untuk domainnya, lalu di dashboard 9Router
aktifkan **Require API key** dan buat API key - tanpa itu endpoint `/v1`
bisa dipakai siapa saja yang tahu domainnya. Cookie login otomatis
`Secure` begitu diakses via HTTPS (9Router membaca `X-Forwarded-Proto`
dari Nginx), jadi tidak perlu mengubah env apa pun setelah SSL aktif.

Tombol **Update** di tabel Aplikasi Terinstall: stop -> `npm install
9router@latest` (mode `update`, folder `data/` tidak disentuh) -> start.
App selalu dijalankan lagi walau update gagal. Hapus 9Router lewat
Node.js Apps > Hapus (catatan `installed_apps` ikut terhapus via FK
`ON DELETE CASCADE`).

Instalasi berjalan sinkron di dalam request (sama seperti build command
Node.js biasa) - normalnya 30-90 detik. Di VPS yang sangat lambat bisa
melewati `fastcgi_read_timeout` panel (120 detik): browser menampilkan
504, tapi proses di server tetap selesai - muat ulang App Installer
setelah 1-2 menit untuk melihat hasilnya.

### Hermes Agent (agent AI Nous Research)

[Hermes Agent](https://github.com/NousResearch/hermes-agent) (Python, MIT)
adalah agent AI dengan memori, skills, tools, jadwal, dan gateway
Telegram/Discord/Slack, plus dashboard web untuk konfigurasi dan chat.

Alur instal (`HermesInstallerService::install()`):

1. `panel-exec.sh hermes-install <app> prepare` - membuat
   `/home/nodeapps/apps/<app>/data` (dipakai sebagai `HERMES_HOME` per app)
   dan menulis launcher `yuuka-hermes.cjs`.
2. `NodeService::createApp()` - script PM2 `yuuka-hermes.cjs`, profil proxy
   `streaming` (chat dashboard memakai WebSocket `/api/pty`), env:
   `HERMES_HOME`, `HERMES_DASHBOARD_PUBLIC_URL=http://<domain>`,
   `HERMES_DASHBOARD_BASIC_AUTH_USERNAME`/`_PASSWORD` (acak, ditampilkan
   sekali) dan `_SECRET` (supaya sesi login tidak hilang setiap restart).
3. `panel-exec.sh hermes-install <app> start` - menjalankan **installer
   resmi** (`install.sh --non-interactive --hermes-home <app>/data
   --skip-browser --skip-computer-use --channel stable`) di unit
   `systemd-run` `yuuka-hermes-<app>`, karena prosesnya 3-10 menit (uv,
   Python terkelola, Node, ripgrep, ffmpeg, build UI) dan jauh melewati
   batas request panel. Root hanya menjalankan string tetap (libatomic1
   best-effort, lalu `exec runuser -u nodeapps`). Semua file di folder app
   ditulis lewat `runuser -u nodeapps -- tee`, sehingga root tidak pernah
   menulis ke folder milik nodeapps (mencegah serangan symlink).

Launcher (`yuuka-hermes.cjs`):

- Selama `.install-ok` belum ada, launcher menyajikan halaman status generik
  di domain (503, auto-refresh). Isi log sengaja tidak ditampilkan karena
  halaman ini publik sampai login Hermes aktif. `install.log` diteruskan ke
  log PM2, sehingga progres detailnya terlihat di **Node.js Apps > Logs**.
  Kalau `.install-failed` muncul, halamannya berubah jadi 500 tanpa
  auto-refresh.
- Setelah instalasi selesai, launcher otomatis menjalankan
  `hermes dashboard --host 127.0.0.1 --port <PORT> --no-open` (proses yang
  dilihat PM2/Nginx; kalau mati, launcher keluar dan PM2 me-restart) dan
  `hermes gateway run`. Gateway yang langsung mati, biasanya karena provider
  model belum diatur, dicoba ulang dengan jeda bertambah (10 detik sampai
  5 menit) tanpa mematikan dashboard.

**Kenapa login bawaan Hermes, bukan BasicAuth Nginx:** pola reverse proxy
resmi Hermes adalah *bind* ke `127.0.0.1` ditambah
`HERMES_DASHBOARD_PUBLIC_URL`. Tanpa `public_url`, penjaga
DNS-rebinding/CORS-nya menolak `Host`/`Origin` dari domain. `public_url`
non-loopback otomatis menyalakan *auth gate* yang menolak start tanpa auth
provider. Menambahkan BasicAuth Nginx di atasnya hanya akan membuat dua kali
login. Dokumentasi Hermes menyarankan login password untuk jaringan
tepercaya. Untuk internet publik, OAuth Nous Portal atau OIDC bisa diatur
belakangan lewat env `HERMES_DASHBOARD_OAUTH_*`/`HERMES_DASHBOARD_OIDC_*` di
tab Env.

Setelah instal: aktifkan SSL untuk domainnya, lalu ubah
`HERMES_DASHBOARD_PUBLIC_URL` di tab Env menjadi `https://<domain>` dan
simpan supaya app di-redeploy (sebelum ada sertifikat nilainya sengaja
`http://`, karena URL https yang disajikan lewat http merusak cookie login).
Password dashboard bisa dilihat lagi atau diganti di tab Env
(`HERMES_DASHBOARD_BASIC_AUTH_PASSWORD`).

Tombol **Update** menjalankan ulang installer resmi di background
(`hermes-install <app> update`, rilis stable terbaru; config, sesi, skills,
dan memori di `HERMES_HOME` tidak tersentuh). Runner-nya sendiri yang
menjalankan `pm2 restart <app>` setelah selesai. Hapus lewat Node.js Apps >
Hapus.

#### Hubungkan Hermes ke 9Router

Tombol **9Router** di baris Hermes (tabel Aplikasi Terinstall) menjadikan
9Router di server yang sama sebagai provider model Hermes
(`HermesInstallerService::connectNineRouter()`):

1. Admin memilih app 9Router, mengisi API key-nya, lalu menekan **Muat
   model**. Panel memanggil `http://127.0.0.1:<port-9router>/v1/models`
   langsung dari PHP (`NineRouterInstallerService::listModels()`), sekaligus
   memeriksa key-nya (9Router dengan *Require API key* membalas 401). ID
   model yang akan di-*coerce* oleh `hermes config set` menjadi bool atau
   angka (`true`, `123`, `1e5`, dst.) disaring.
2. Saat submit, daftar model diambil ulang (key masih berlaku dan modelnya
   memang ada), lalu `panel-exec.sh hermes-config` menjalankan CLI resmi
   `hermes config set` sebagai `nodeapps`: `model.provider=custom`,
   `model.base_url=http://127.0.0.1:<port>/v1`, `model.default=<model>`,
   `model.key_env=NINEROUTER_API_KEY`. Sisa route lama (`api_key` inline
   yang akan mengalahkan `key_env`, `api_mode`/`transport`) dihapus.
3. API key disimpan terenkripsi di Node.js Apps > Env app Hermes sebagai
   `NINEROUTER_API_KEY`, lalu app di-redeploy lewat PM2
   (`NodeService::applyEnv()`), sehingga dashboard dan gateway Hermes
   restart dengan env tersebut. Key tidak pernah ditulis ke `config.yaml`
   atau `.env` Hermes dan tidak muncul di argv.

Endpoint lokal dipakai karena 9Router hanya *listen* di `127.0.0.1`. Lalu
lintas Hermes ke 9Router tidak lewat Nginx, Cloudflare, atau internet, dan
tidak terkena batas timeout vhost. Key boleh dikosongkan untuk 9Router yang
tidak mewajibkan API key (`model.key_env` dan env-nya ikut dihapus). Model
bisa diganti kapan saja dari tombol yang sama atau dari dashboard Hermes.
Hermes menolak model dengan konteks di bawah 64K token saat start.

#### API Hermes (OpenAI-compatible) lewat domain

Tombol **API** di baris Hermes mengaktifkan API server bawaan Hermes
(platform `api_server` di gateway: `/v1/chat/completions`, `/v1/models`,
`/v1/responses`, dst.) supaya Cline, Open WebUI, dan klien lain bisa memakai
`https://<domain-hermes>/v1`, lewat jalur yang sama dengan dashboard
(Nginx, termasuk di belakang Cloudflare Tunnel). Tidak butuh domain baru
atau Public Hostname tambahan di Cloudflare.

`HermesInstallerService::enableApi()`:

1. Memilih port lokal pertama yang bebas di 8642-8699 (bukan port app lain,
   bukan port API app lain, dan tidak sedang dipakai menurut `port-check`).
2. Menulis env app: `API_SERVER_ENABLED=true`, `API_SERVER_KEY` acak
   (`hk_` + 48 hex, secret), `API_SERVER_PORT`, `API_SERVER_HOST=127.0.0.1`.
   API server hanya *listen* di loopback; satu-satunya jalan masuk adalah
   Nginx.
3. `NodeService::setApiProxyPort()` menyimpan port ke
   `nodejs_apps.api_proxy_port` lalu menulis ulang vhost SEMUA domain app
   dengan `location ^~ /v1/` (streaming, timeout 900 detik, body 100 MB)
   ke port itu. Setiap tulisan lewat `nginx -t`; kalau satu domain gagal,
   nilai DB dan vhost yang sudah ditulis dikembalikan, dan env API dihapus
   lagi.
4. PM2 redeploy (`NodeService::applyEnv()`), sehingga `hermes gateway run`
   menyalakan listener.

Modal menampilkan Base URL, Model ID (`hermes-agent`), dan API key dengan
tombol salin. **Ganti key** membuat key baru dan me-restart Hermes (vhost
tidak berubah). **Nonaktifkan** menghapus `/v1/` dari vhost lebih dulu, baru
env-nya, lalu restart. Rute `/v1/` tidak mengganggu dashboard: dashboard
Hermes tidak memakai path itu.

Siapa pun yang memegang key bisa menyuruh Hermes (yang punya akses
terminal di server) bekerja, jadi key diperlakukan seperti password.
Pengaturan `platforms.api_server` di `config.yaml` Hermes mengalahkan env;
kalau port diubah dari sana, `/v1/` di Nginx tidak lagi menunjuk ke port
yang benar.

## File Manager

`FileManagerService`, akses via sidebar (`/file_manager`) atau tombol
di baris Website PHP/Node.js Apps. Browse/upload/download/edit/rename/
copy/move/hapus/chmod/search, semua lewat `panel-exec.sh` (`files-*`
subcommand) karena `panel` tidak bisa baca file milik `www-data`/
`nodeapps` langsung. Editor teks inline pakai CodeMirror (vendor lokal,
bukan CDN), auto-pilih mode syntax dari ekstensi file.

**Extract & Compress** — klik-kanan file `.zip` yang sudah ada di disk
untuk **Ekstrak** (ke folder baru di sebelahnya, nama = nama ZIP tanpa
ekstensi, ada pengecekan zip-slip) — beda dari "Upload & Extract ZIP" yang
mengekstrak ZIP yang baru di-upload (`files-extract-zip`), ini
(`files-extract`) untuk ZIP yang **sudah ada di server**. Pilih beberapa
file/folder (maks 100 item) lalu **Kompres** di toolbar bulk-action untuk
bikin ZIP baru (`files-compress`) dari item-item tersebut.

**Tempel (copy/cut-paste) ke nama yang sudah ada** — tidak gagal lagi;
item ditempel sebagai duplikat `nama_1.ext`, `nama_2.ext`, dst. (nomor
pertama yang masih kosong). Ekstensi ganda tetap utuh (`arsip.tar.gz` →
`arsip_1.tar.gz`); folder dan dotfile tanpa ekstensi diberi akhiran di
belakang (`assets_1`, `.env_1`). Cut-paste ke folder yang sama tidak
mengubah apa pun. Setelah tempel muncul notifikasi info berisi daftar item
yang namanya diganti.

**Recycle Bin (soft-delete)** — hapus file/folder tidak langsung `rm -rf`,
tapi dipindah ke `.trash/` tersembunyi di dalam scope
(`files-trash-list`/`-restore`/`-delete`/`-empty`), bisa dipulihkan ke
lokasi asalnya.

Dua mode scope:

- **Per-site/app** (`scope=website|nodeapp`) — dikunci ke satu
  `document_root`/`project_path` spesifik, dipanggil dari baris
  Website PHP/Node.js Apps.
- **Jelajahi Semua** (`scope=www|nodeapps`, ala Explorer) — root langsung
  ke seluruh `/var/www` atau `/home/nodeapps/apps`, termasuk folder yang
  belum terdaftar sebagai website/app di panel. Dipilih dari sidebar tanpa
  perlu klik website/app tertentu dulu.

**Berjalan sebagai pemilik, bukan root**: semua aksi File Manager dijalankan
sebagai `www-data` (website) atau `nodeapps` (aplikasi Node.js). Salin atau
pindah antara website dan aplikasi Node.js tetap bisa; tiap sisi berjalan
sebagai pemiliknya sendiri. `/var/www` sendiri milik root, jadi di mode
Jelajahi Semua **membuat, menghapus, atau rename langsung di `/var/www`
ditolak**. Buat atau hapus situs lewat menu Website / Node.js.

**Terminal dari File Manager**: prompt tampil sebagai
`<user panel>@<hostname>` (bukan `panelterm@localhost`). Kalau hostname
server masih `localhost`, domain panel yang dipakai. `php` dan `node`
otomatis mengikuti versi project folder yang sedang dibuka:

- Website PHP 8.4 → `php` = 8.4.
- Aplikasi Node.js 20 → `node` = 20.
- Project PHP + Node.js → keduanya. Website dan aplikasi dianggap satu
  project kalau domainnya sama, atau salah satu foldernya berada di dalam
  yang lain.
- Tanpa pengaturan → `.php-version` / `.nvmrc` / `.node-version` di
  folder project, lalu default server.

Versi aktif tampil di prompt, misalnya `admin@server:/var/www/toko (php 8.4 · node 20)$`.
Kalau versi yang diset belum terpasang, prompt menyebutnya dan default
server yang dipakai. Peta versi ditulis ke
`/etc/yuuka-panel/terminal/runtime.map` setiap kali halaman Terminal / File
Manager dibuka dan ada yang berubah. Rcfile-nya ada di
`/etc/yuuka-panel/terminal/bashrc`, dikelola `modules/terminal.sh`.

**PM2 di Terminal**: `pm2 list`, `pm2 logs`, `pm2 restart <nama>`, dst. di
Terminal langsung memakai daemon PM2 milik `nodeapps` (yang dipakai menu
Node.js Apps), bukan daemon baru yang kosong. Sandbox Terminal mem-bind
`/home/nodeapps/.pm2` dan menyetel `PM2_HOME` ke sana. `panelterm` diberi
ACL `rwX` di folder itu, dan daemon PM2 berjalan dengan umask `002`
(drop-in `pm2-nodeapps.service.d/yuuka-umask.conf`), supaya socket
`rpc.sock`/`pub.sock` bisa disambungi dari Terminal. Kalau daemon nodeapps
sedang tidak berjalan, perintah `pm2` di Terminal menolak dengan pesan
jelas, alih-alih diam-diam menyalakan daemon kosong di `/var/www/.pm2`.
Konsekuensinya: siapa pun yang punya akses Terminal bisa mengontrol semua
proses PM2 (stop/restart/delete), sama seperti lewat menu Node.js Apps.
Proses tetap berjalan sebagai `nodeapps`, bukan root.

**Git di Terminal**: repo di `/var/www` dan `/home/nodeapps/apps` dimiliki
`www-data`/`nodeapps`, bukan `panelterm`, sehingga git menolaknya
(`dubious ownership`). Sandbox Terminal menyetel `safe.directory=*` lewat
environment (`GIT_CONFIG_COUNT/KEY_0/VALUE_0`) karena `~/.gitconfig` tidak
bisa ditulis (`HOME=/var/www` milik root). Cakupannya cuma folder yang
terlihat di sandbox. Identitas commit diset per repo:
`git config user.name "..."` dan `git config user.email "..."` (tersimpan di
`.git/config` repo itu).

**Proteksi khusus mode Jelajahi Semua**: hapus dan rename **ditolak** untuk
entri level-teratas (folder website/app itu sendiri) — mencegah situs
terhapus lewat File Manager tanpa lewat alur "Hapus Website"/"Hapus
Aplikasi" yang semestinya (yang juga membersihkan baris database & config
Nginx/PM2 terkait). File/folder **di dalam** situs tetap bebas dikelola di
kedalaman berapa pun.

## Database

`DatabaseService`, dua koneksi terpisah (lihat
[Arsitektur](Arsitektur.md#dua-koneksi-database-pdo)):

- `listLive()` — daftar database MariaDB sesungguhnya di server (lewat
  koneksi `panel_provisioner`).
- `createDatabase($dbName, $dbUser, $password, $note, $userId)` — membuat
  database + user MariaDB baru, `GRANT` scoped ke database itu saja,
  dicatat di tabel `databases_registry`.
- `dropDatabase($registryId, $userId)` — hapus database + user terkait.

## Konfigurasi Nginx (`nginx_config.php`, admin)

Edit konfigurasi Nginx dari panel tanpa terminal, ditangani `NginxConfigService`:

- **Tab Domain** - daftar semua vhost (website PHP, domain tambahan, Node.js, wildcard). Pilih
  satu untuk melihat isi file dan mengubahnya. Simpan = tulis lewat `nginx-write-config`
  (`nginx -t`, rollback otomatis bila invalid) + enable, lalu isinya dicatat sebagai
  **override** di tabel `nginx_overrides` (migration `2026121400`). Selama override ada,
  `nginx_write_config()` menulis isi manual itu setiap vhost ditulis ulang, jadi edit tidak
  tertimpa generator saat pengaturan situs diubah. "Kembalikan ke otomatis" menghapus override
  (website PHP langsung dibangun ulang; Node.js/wildcard dibangun ulang saat pengaturannya
  disimpan berikutnya).
- **Tab Default (catch-all)** - server yang menangkap host tak dikenal (akses lewat IP, domain
  asing, scanner), berkas `/etc/nginx/conf.d/00-yuuka-default-ssl.conf` (HTTP 80 + HTTPS 443).
  Ada preset: tutup HTTPS saja (bawaan instalasi), tutup HTTP+HTTPS (444), atau alihkan ke
  domain utama; atau edit teks bebas. Disimpan lewat `nginx-default-write` (`nginx -t` +
  rollback + reload). Bila port 80 sudah dipakai slot wildcard sebagai `default_server`,
  `nginx -t` menolak bentrok dan perubahan dibatalkan otomatis.
- Izin: `server.manage_configuration` (admin). Aktivitas dicatat di `activity_log`.

## Domain

`DomainService` — registry gabungan domain untuk website PHP maupun
aplikasi Node.js (tabel `domains`, kolom `type` ENUM `php`/`nodejs`,
`website_id` XOR `nodejs_app_id`):

- `syncCloudflareProxied($id, $domain)` — status Cloudflare Proxy
  **auto-detect**, bukan toggle manual lagi. `CloudflareService::isDomainProxied()`
  resolve A/AAAA record domain lewat `dns_get_record()` PHP native (tidak
  butuh shell/`allow_url_fopen`, keduanya memang dikunci di pool PHP-FPM
  panel — lihat modules/panel.sh) lalu cocokkan tiap IP hasil resolve ke
  daftar hardcoded rentang IP resmi Cloudflare (ipv4+ipv6, `CF_IPV4_RANGES`/
  `CF_IPV6_RANGES`, matching CIDR manual pakai `inet_pton()`, bukan fetch
  live — pool PHP-FPM panel tidak punya `allow_url_fopen`). Dipanggil tiap
  domains.php dimuat, hasilnya dipersist ke kolom `cloudflare_proxied`
  supaya kode lain yang baca kolom itu tetap sinkron. `null` (domain tidak
  resolve sama sekali saat itu) tidak menimpa nilai tersimpan sebelumnya,
  ditampilkan "Tidak diketahui" di UI.
- `toggle($id, $enable, $userId)` — enable/disable domain.
- Tombol **"Lihat Sertifikat"** di setiap baris domains.php redirect ke
  tab SSL situs/app pemiliknya (`/website_ssl?id=` atau `/nodejs_ssl?id=`,
  ditentukan dari `domains.type`+`website_id`/`nodejs_app_id`) — SSL
  issue/remove/upload manual tidak lagi ada tombolnya langsung di
  domains.php, semua dikelola dari satu tempat per-situs supaya tidak ada
  dua UI berbeda yang bisa saling tidak sinkron.
- SSL per-domain ditangani `SSLService::issueForDomain()` /
  `removeCertificate()` lewat Certbot mode webroot (`certbot-issue`/
  `certbot-remove` di panel-exec.sh) — tidak berlaku di mode deployment
  `tunnel` murni (lihat [Cloudflare Tunnel](Cloudflare-Tunnel.md)).
  `issueForDomain()` menerima parameter tipe sertifikat (`rsa` default
  atau `ecdsa`, dikirim ke `certbot --key-type`) — RSA dipilih sebagai
  default karena trust store beberapa CDN/proxy (termasuk kadang
  Cloudflare) bisa lebih lambat mengenali intermediate chain ECDSA
  terbaru Let's Encrypt, yang bisa bermanifestasi sebagai TLS handshake
  origin gagal DARI SISI proxy saja — walau sertifikatnya sendiri valid
  untuk klien langsung dengan trust store yang sudah update. Setelah
  certbot sukses, `SSLService` memanggil `NginxService::applySslForDomain()`
  (situs PHP) atau `NodeService::applySslForDomain()` (aplikasi Node.js)
  untuk benar-benar menulis+mengaktifkan blok `listen 443` domain
  tersebut — kolom `ssl_enabled` di DB baru diset SETELAH langkah ini
  berhasil, supaya status "SSL Aktif" di UI tidak pernah menyimpang dari
  yang benar-benar dilayani Nginx. `removeCertificate()` membalik
  urutannya (Nginx dikembalikan ke HTTP dulu, baru berkas sertifikat
  dihapus) dengan alasan yang sama.
- `SSLService::uploadManualCertificate($domain, $certPem, $keyPem, $userId)`
  — alternatif Let's Encrypt untuk sertifikat yang sudah dibeli di luar
  panel, atau domain yang tidak bisa dijangkau langsung oleh challenge
  HTTP-01 certbot (mis. traffic hanya lewat Cloudflare). Divalidasi ganda
  (PHP `openssl_x509_check_private_key` dkk sebelum dikirim, bash
  `openssl x509`/`openssl pkey` + cocokkan modulus sebelum ditulis),
  disimpan ke path konvensi certbot yang sama
  (`/etc/letsencrypt/live/<domain>/{fullchain,privkey}.pem`) sehingga
  Nginx tidak perlu tahu asal sertifikatnya. Tombol upload ada di
  `domains.php`, tampil di samping "Issue SSL" untuk domain yang belum
  aktif SSL-nya.

## Cron Jobs

`CronService` — jadwal terjadwal per website PHP atau aplikasi Node.js,
ditulis sebagai file diskrit `/etc/cron.d/panel-<id>` (**bukan** mengedit
crontab bersama di tempat), lewat subcommand `cron-write`/`cron-delete`.

Tiga `command_type` yang didukung, masing-masing dibangun dari template
tetap (bukan string bebas dari user):

| `command_type` | Command yang dibangun | User eksekusi |
|---|---|---|
| `php_artisan` | `php{version} {siteRoot}/artisan schedule:run` | `www-data` |
| `php_script` | `php{version} {siteRoot}/{command_arg}` | `www-data` |
| `node_script` | `node {command_arg}` (dengan NVM di-load) | `nodeapps` |

`command_arg` untuk `php_script`/`node_script` divalidasi
`Validator::relativeScriptPath()` (charset `[a-zA-Z0-9_./-]` saja, tanpa
`..`) sebelum disimpan — mencegah command injection maupun path traversal
lewat argumen ini.

## Backup

`BackupService` — tiga jenis backup, semuanya lewat `panel-exec.sh` karena
`panel` tidak punya akses baca langsung ke file `www-data`/`nodeapps`, dan
`mysqldump` perlu jalan sebagai `root` (unix_socket auth):

| Jenis | Method | Subcommand |
|---|---|---|
| Database | `backupDatabase($dbName, $userId)` | `mysqldump-db` |
| Website | `backupWebsite($domain, $userId)` | `backup-tar-website` |
| Aplikasi Node.js | `backupNodeApp($appName, $userId)` | `backup-tar-nodeapp` |

`restore($backupId, $userId)` — **sebelum** melakukan restore, panel
otomatis membuat backup baru dari kondisi saat itu terlebih dahulu,
sehingga restore selalu bisa dibatalkan/diulang. Semua file backup
tersimpan di `/opt/server-panel/storage/backups/`, path selalu divalidasi
`require_path_within()` di sisi bash agar tidak bisa keluar dari direktori
itu.

### Cloud Storage (S3 / Backblaze B2 / Google Drive)

`CloudBackupService` — tiap backup lokal yang **berhasil** dibuat (lewat
tombol manual DI MANA PUN, atau lewat Jadwal Backup di bawah) otomatis
diunggah ke SEMUA target cloud yang aktif di Settings > Backup (S3 dan
Google Drive independen, boleh diaktifkan salah satu atau keduanya
sekaligus). Satu choke point: `BackupService::finalize()` memanggil
`CloudBackupService::uploadIfConfigured()` setelah status backup jadi
`completed` — jadi tidak ada jalur backup yang "lupa" upload. Kegagalan
upload cloud TIDAK membatalkan backup lokal yang sudah sukses (dicatat ke
`storage/logs/backup-cloud-upload.log`, kolom `cloud_uploaded`/
`cloud_uploaded_gdrive` di tabel `backups` tetap 0 untuk target yang
gagal).

**S3-compatible** (AWS S3 / Backblaze B2): B2 dipakai lewat endpoint
S3-compatible-nya sendiri (`--endpoint-url`) — satu jalur kode (`aws s3
cp` via AWS CLI v2, subcommand `backup-upload-s3`) melayani AWS S3 asli
maupun B2, tidak ada percabangan per-provider. AWS CLI v2 dipasang
otomatis oleh installer/`update.sh`
(`modules/panel.sh::module_panel_install_awscli`). Kredensial (Access
Key/Secret Key) disimpan di tabel `settings` — Secret Key terenkripsi
AES-256-GCM lewat `EnvService::encrypt()`.

- **Backblaze B2**: region untuk tanda tangan request diambil otomatis
  dari endpoint (`s3.eu-central-003.backblazeb2.com` → `eu-central-003`).
  Region yang diketik lebih pendek, misalnya `eu-central`, dulu membuat
  setiap upload ditolak.
- Header checksum baru AWS CLI v2 dimatikan
  (`AWS_REQUEST_CHECKSUM_CALCULATION=when_required`). Layanan
  S3-compatible seperti B2 menolak header itu; AWS S3 asli tidak
  terpengaruh.
- `aws` dan `rclone` berjalan sebagai user `panel` (pemilik file backup),
  bukan root.
- **Tes Koneksi**: saat konfigurasi disimpan dalam keadaan aktif, dan
  lewat tombol Tes Koneksi, panel menulis objek kecil
  `<prefix>.yuuka-panel-test.txt` ke bucket. Cara ini membuktikan key bisa
  menulis, bukan sekadar membaca.
- **Status upload terakhir** (berhasil/gagal beserta pesan error dari
  provider) tampil di atas tiap kartu Cloud Storage. Sebelumnya kegagalan
  upload otomatis hanya tercatat di `storage/logs/backup-cloud-upload.log`.
- **Pindahkan ke cloud** (kartu *Penyimpanan Backup*, setting
  `backup_cloud_delete_local`, default aktif): setelah backup terkonfirmasi
  berhasil diunggah ke **semua** target cloud yang aktif, salinan lokal di
  `storage/backups` dihapus.
  - Restore dan download tetap bisa: file diambil dulu dari cloud
    (`backup-download-s3` / `backup-download-gdrive`), lalu dihapus lagi
    setelah selesai.
  - Menghapus backup di panel juga menghapus salinannya di cloud
    (`backup-delete-*`). Kalau penghapusan di cloud gagal, baris backup
    tetap ada supaya bisa dicoba lagi.
  - Tombol **Pindahkan semua ke Cloud** mengunggah backup lokal yang belum
    ada di cloud, lalu menghapus salinan lokalnya.
  - Kolom **Lokasi** di riwayat: `Lokal`, `S3`, `GDrive`, atau `Hilang`.
  - Backblaze B2 dengan lifecycle "Keep all versions": menghapus lewat API
    S3 hanya menyembunyikan file, versi lamanya tetap tersimpan dan
    ditagih. Pakai lifecycle "Keep only the last version" agar ruang
    benar-benar kosong.
- **Upload backup lama**: upload otomatis hanya berlaku untuk backup baru.
  Backup yang dibuat sebelum cloud diaktifkan, atau yang upload-nya gagal,
  bisa diunggah lewat tombol awan di tabel riwayat (`cloud_upload`).

**Google Drive**: berbeda dari S3, Google tidak punya skema API key
statis — hanya OAuth. Panel TIDAK melakukan alur OAuth-nya sendiri;
admin menjalankan `rclone authorize "drive"` di komputernya sendiri (yang
ada browser), menyelesaikan layar consent Google, lalu menempelkan token
JSON hasilnya ke Settings > Backup. Upload sesungguhnya lewat `rclone
copyto` (subcommand `backup-upload-gdrive`), dengan `scope = drive.file`
(rclone/panel hanya bisa akses file yang ia buat sendiri, bukan seluruh
Drive admin) dan config rclone dibuat ephemeral per-panggilan lalu
langsung dihapus — tidak ada file konfigurasi rclone permanen di disk.
`rclone` dipasang otomatis oleh installer/`update.sh`
(`modules/panel.sh::module_panel_install_rclone`). Token (dan Client
Secret OAuth kalau diisi) disimpan terenkripsi sama seperti Secret Key
S3, tidak pernah dikirim balik ke browser dalam bentuk plain (field
selalu kosong, mengisinya berarti mengganti, mengosongkannya berarti
tetap pakai yang lama).

### Jadwal Backup Otomatis

`BackupScheduleService` (tabel `backup_schedules`) — backup berulang per
target (database/website/aplikasi Node.js), interval bebas dalam
menit/jam/hari/bulan/tahun. Dieksekusi oleh SATU cron sistem tetap
(`/etc/cron.d/panel-backup-scheduler`, dipasang
`modules/panel.sh::module_panel_backup_scheduler_cron`, jalan tiap menit
sebagai user `panel`) yang memanggil `backup_scheduler_runner.php` — skrip
ini query semua jadwal yang aktif, jalankan hanya yang "jatuh tempo"
(`BackupScheduleService::isDue()`: `waktu sekarang - last_run_at >=
interval`, dihitung di PHP, bukan didekati lewat sintaks step cron —
standar cron tidak punya kolom tahun sama sekali dan step di
hari-dalam-bulan tidak rata di setiap bulan). Cron ini tetap jalan tiap
menit meski tidak ada jadwal aktif (query kosong, no-op murah), bukan
per-jadwal dinamis, supaya jumlah jadwal tidak menambah jumlah entri cron.

## Log

`LogService` — tail (bukan `tail -f`, snapshot statis, maks baris dipaksa
server-side) untuk beberapa sumber log lewat whitelist `logkey` di
`panel-exec.sh` (`log-tail`/`log-clear`):

- `nginxAccess($domain)` / `nginxError($domain)` — `/var/log/nginx/
  {domain}-access.log` / `-error.log`.
- `phpFpmError($phpVersion)` — `/var/log/php{version}-fpm.log` (versi
  dibatasi whitelist 7.4–8.4).
- `deploymentLog()` — `/var/log/yuuka-installer/deployment.log`.
- `panelAppLog()` — log aplikasi panel sendiri (`app-error.log` di
  `storage/logs/`, dibaca langsung karena berada dalam `open_basedir`
  panel, tidak perlu lewat `panel-exec.sh`).

## Cloudflare Tunnel

Lihat halaman khusus: [Cloudflare Tunnel](Cloudflare-Tunnel.md).

## Manajemen User

`UserService`, permission `users.manage` (admin only):

- `create($username, $email, $password, $role, $actingUserId)` — password
  di-hash `PASSWORD_BCRYPT`.
- `changeRole($userId, $role, $actingUserId)`, `setActive($userId, $active,
  $actingUserId)` (nonaktifkan tanpa hapus), `changePassword(...)`,
  `delete($userId, $actingUserId)`.
- `resetTwoFactor($userId, $actingUserId)` — kolom **2FA** di tabel user +
  tombol reset (ikon perisai) untuk user lain yang kehilangan HP dan kode
  cadangannya. Mencabut semua perangkat yang diingat milik user itu. Akun
  sendiri tidak bisa direset dari sini (pakai Pengaturan).

Semua aksi di atas dicatat ke `activity_log`. Untuk skenario "lupa
password saat tidak bisa login sama sekali", lihat
[Pemulihan Akun Admin](Pemulihan-Akun-Admin.md) (dilakukan langsung lewat
database, bukan lewat UI ini).

## Pengaturan

Key/value sederhana di tabel `settings` — daftar lengkap kunci di
[Skema Database § settings](Skema-Database.md#settings). Beberapa yang
sebelumnya cuma bisa diubah lewat `.env`/SSH sekarang bisa lewat
Pengaturan > Umum, jadi admin tidak wajib turun ke terminal untuk hal
non-krusial: `session_idle_timeout`/`session_lifetime`/`session_refresh_days`
(override `SESSION_IDLE_TIMEOUT`/`SESSION_LIFETIME`/`SESSION_REFRESH_DAYS`
di `.env`) dan
`filemanager_max_upload_mb` (override `FILEMANAGER_MAX_UPLOAD_MB`, maks
512 MB mengikuti `client_max_body_size` vhost panel) — pola yang sama
dipakai kalau mau menambah setting lain yang boleh diubah dari UI:
tambahkan kuncinya ke `SettingsService::KNOWN_KEYS`, baca dengan
`SettingsService::get($key) ?: Config::getInt(...)` (DB override
`.env` default).

### Sesi & Refresh Token

Sesi PHP (`panel_sid`) berperan sebagai *access token* berumur pendek
(idle timeout + session lifetime). Saat login dengan **Ingat perangkat
ini**, browser juga menerima cookie refresh token `panel_rt` (httpOnly,
SameSite=Lax; tabel `panel_refresh_tokens`, hanya hash SHA-256 yang
disimpan). Begitu sesi PHP habis — idle, lifetime, file sesi terhapus,
PHP-FPM restart, browser menutup cookie sesi — `Auth::enforceSessionPolicy()`
memulihkannya diam-diam dari refresh token (user dibaca ulang dari DB, jadi
user nonaktif/role berubah langsung berlaku):

- Validator refresh token diputar setiap pemulihan. Validator baru disimpan
  terenkripsi sampai browser terbukti menerimanya, sehingga respons yang
  hilang/request paralel tidak membuat logout; validator lama yang dipakai
  lagi setelahnya dianggap pencurian → token perangkat dicabut
  (`refresh_token_reuse` di log aktivitas).
- Token CSRF diturunkan dari refresh token, jadi form yang sudah terbuka
  tetap bisa disubmit setelah sesi dipulihkan.
- Masa berlaku geser (`session_refresh_days`, default 14 hari sejak
  pemakaian terakhir; `0` mematikan fitur). Logout mencabut token browser
  itu; ganti password / user dinonaktifkan mencabut token perangkat lain.
  Daftar perangkat + tombol cabut ada di Pengaturan > Umum.
- `assets/js/app.js` mem-ping `/ajax_session` selama admin aktif di halaman
  (mengetik form panjang, editor File Manager) agar sesi tidak idle, dan
  memperbarui semua `_csrf` di halaman. Request `fetch()` yang mendapat
  `401` + `X-Panel-Session: expired` diarahkan ke `/login`.
- Regenerasi session id memakai masa tenggang 60 detik (id lama diteruskan
  ke id baru) — request paralel dengan cookie lama tidak lagi jatuh ke sesi
  kosong. `internal/terminal_auth.php` (subrequest Nginx, Set-Cookie-nya
  dibuang) tidak pernah meregenerasi id/memutar token.
- `session.gc_maxlifetime` dipaksa 8 hari: GC PHP tidak lagi menghapus file
  sesi setelah 24 menit (default php.ini) sebelum batas yang diatur panel.

### Autentikasi Dua Faktor (2FA)

Kartu **Autentikasi Dua Faktor (2FA)** di Pengaturan > Umum, untuk setiap
user (bukan hanya admin). `TotpService` + `Auth::completeTwoFactor()`.

1. **Aktifkan 2FA** → QR code + kunci manual (secret disimpan di sesi 15
   menit, belum ke database). Scan dengan aplikasi authenticator.
2. Masukkan kode 6 digit + password saat ini → 2FA aktif, **10 kode
   cadangan** (format `XXXXX-XXXXX`) tampil **sekali** dengan tombol Salin /
   Unduh .txt. Perangkat lain yang "diingat" dicabut (harus login ulang
   dengan kode).
3. Login berikutnya: setelah password benar, halaman login meminta kode.
   Kolom yang sama menerima kode cadangan (huruf besar/kecil, dengan atau
   tanpa `-`). Login dengan kode cadangan menampilkan sisa kode.
4. **Buat Ulang** kode cadangan (password) membatalkan semua kode lama.
   **Matikan** butuh password + kode 2FA/kode cadangan.

Admin (`settings.manage`) bisa memilih **Wajibkan 2FA untuk**: tidak / role
admin saja / semua user. User yang wajib tapi belum setup tetap bisa login
dengan password, lalu dikunci di halaman Pengaturan sampai 2FA aktif
(halaman lain di-redirect, AJAX mendapat `403 two_factor_required`, terminal
ditolak); tombol Matikan disembunyikan untuk mereka.

Dengan "Ingat perangkat ini", kode hanya diminta saat login penuh —
pemulihan sesi dari refresh token tidak meminta kode lagi (perangkat itu
sudah lolos 2FA saat token dibuat).

Kehilangan HP dan kode cadangan: admin lain reset di **Manajemen User**,
atau lewat SSH `yp reset-2fa`. `yp repair panel --reset-env` (APP_KEY baru)
otomatis mematikan 2FA semua user, karena secret lama tidak bisa dibaca lagi.

### Tampilan panel (Pengaturan > Page)

Dua gaya, berlaku untuk semua admin dan halaman login (`panel_ui_style`):

- **Graphite** (default) - `assets/css/graphite.css` dimuat di atas
  `app.css`: sidebar grafit berkelompok, huruf IBM Plex Sans/Mono
  (fontsource via jsDelivr), tabel dan form lebih padat, hostname server
  di topbar.
- **Klasik** - `app.css` saja, tampilan indigo lama tanpa perubahan.

Pemilihan stylesheet ada di `partials/head_assets.php` (dipakai
`header.php`, `embed_header.php`, `login.php`); `ui_style()` di
`app/helpers/response.php` membaca setting-nya. `<html>` membawa
`data-ui="graphite|classic"` kalau halaman plugin perlu gaya berbeda per
tema. Mode gelap/terang tetap per browser (`localStorage`), terpisah
dari pilihan ini. Aturan untuk tampilan baru masuk ke `graphite.css`;
`app.css` sengaja dibiarkan sebagai tema klasik.

## Firewall & Fail2ban (`/security`, admin)

Satu halaman untuk dua lapis pertahanan jaringan. Hanya role `admin`
(permission `security.manage`).

**Firewall (UFW)**

- Status, kebijakan default, aktifkan/matikan.
- Daftar aturan (`ufw show added`) + hapus per aturan. Aturan yang membuka
  port SSH (dibaca dari `sshd -T`, jadi port custom ikut terdeteksi) dan port
  vhost panel ditandai gembok dan **tidak bisa dihapus/ditutup dari panel**,
  supaya admin tidak mengunci diri di luar server. Mengaktifkan firewall
  selalu membuka port-port itu lebih dulu.
- Tambah aturan: Izinkan/Tolak, port (`8080`) atau rentang (`3000:3100`,
  wajib pilih TCP/UDP), opsional dari IP/CIDR tertentu (mis. buka 5432 hanya
  untuk `10.0.0.0/8`, atau tolak satu IP di semua port). Aturan "tolak dari
  IP" disisipkan paling atas (`prepend`) supaya mengalahkan aturan izinkan.
- Aturan yang mencakup IP admin yang sedang login ditolak.

**Fail2ban**

Dipasang otomatis oleh `install.sh` (bisa ditolak), atau dari halaman ini /
`sudo yp security install fail2ban`. Empat jail, semuanya memakai
`maxretry`/`findtime`/`bantime` yang sama kecuali disebut lain:

| Jail | Sumber log | Yang dihitung |
|---|---|---|
| `sshd` (SSH) | journal (`backend = systemd`) | Login SSH gagal di port SSH yang terdeteksi |
| `yuuka-panel` (Login Panel) | `/opt/server-panel/storage/logs/auth-fail.log` | Password atau kode 2FA panel salah, termasuk percobaan selama akun sedang dikunci rate limit |
| `yuuka-wordpress` (WordPress) | `/var/log/nginx/*-access.log` | `POST` ke `wp-login.php` / `xmlrpc.php` yang dijawab `200` (login gagal menampilkan form lagi; berhasil = `302`), batas sendiri (default 10) |
| `recidive` (Residivis) | `/var/log/fail2ban.log` | IP yang diblokir 5x dalam sehari → semua port diblokir 7 hari |

- Jail panel & WordPress juga menulis `deny <ip>;` ke
  `/etc/nginx/yuuka-banned/<jail>.conf` (di-include di `http{}`). Ini penting
  di mode Cloudflare / Cloudflare Tunnel: koneksinya datang dari IP
  Cloudflare/127.0.0.1, jadi blokir iptables/nftables tidak mengenai
  penyerang, sedangkan Nginx sudah memakai IP asli (`CF-Connecting-IP`,
  `real_ip`). Vhost/location yang punya `allow`/`deny` sendiri (mis.
  Limit Access) memakai aturannya sendiri - begitulah pewarisan Nginx.
- Tabel jail: jumlah gagal, sedang diblokir, total; daftar IP diblokir dengan
  tombol **Buka**. Blokir/buka manual per IP.
- Pengaturan: maks. gagal, rentang deteksi (menit), lama blokir (menit),
  maks. gagal WordPress, aktif/nonaktif per jail. Disimpan di
  `/etc/fail2ban/yuuka-panel.env`, lalu `jail.d/yuuka.local` ditulis ulang,
  diuji `fail2ban-client -t` (gagal = dikembalikan ke versi sebelumnya) dan
  Fail2ban di-reload.
- Whitelist IP/CIDR (maks 50) - tidak pernah diblokir. Tombol **Whitelist IP
  saya** untuk IP yang sedang dipakai. IP admin yang sedang login tidak bisa
  diblokir manual.
- Terkunci? Lewat SSH: `sudo yp security unban <ip>`. Lihat
  [Pemulihan Akun Admin](Pemulihan-Akun-Admin.md#terblokir-firewall--fail2ban).

## Sistem > Versi PHP, Node.js, Python & Tools

Di bawah "Status & Restart Layanan": tambah versi PHP (7.4-8.4), Node.js
(18/20/22/24) atau Python (3.10–3.15, lewat uv) yang belum terpasang, update ke patch terbaru (satu versi atau
semua), jadikan versi tertentu default, dan pasang/update/hapus tool CLI
(Composer, WP-CLI, Go, Bun). Pekerjaan berjalan di background; progres tampil di
"Log Tugas" dan halaman memuat ulang sendiri saat selesai. Hanya satu tugas
berjalan sekali waktu. Setelah versi PHP ditambah, langsung muncul sebagai
pilihan di Website; versi Node.js baru di Tambah/Edit Aplikasi Node.js.
Perintah setara via SSH: lihat `Yp-CLI.md`.

Tombol **Pengaturan** di tiap versi PHP terpasang membuka `php_settings.php?v=<versi>`:
- **Ekstensi / Paket**: daftar paket `php<versi>-<nama>` (inti: bcmath, curl, gd,
  intl, mbstring, mysql, opcache, readline, soap, sqlite3, xml, zip — tidak bisa
  dihapus; tambahan: redis, imagick, memcached, mongodb, apcu, xdebug, pgsql,
  ldap, imap, gmp, bz2, tidy, snmp, ssh2, yaml). Pasang/hapus berjalan di
  background (`yp php ext-add|ext-remove`) lalu PHP-FPM versi itu di-restart.
- **Pengaturan php.ini**: memory_limit, upload_max_filesize, post_max_size,
  max_execution_time, max_input_time, max_input_vars. Disimpan di drop-in
  `/etc/php/<versi>/fpm/conf.d/99-yuuka-panel.ini` (php.ini bawaan tidak diubah),
  dites dengan `php-fpm<versi> -t` sebelum PHP-FPM di-reload.
