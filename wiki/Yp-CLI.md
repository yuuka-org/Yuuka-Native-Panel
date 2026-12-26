# CLI `yp`

[← Kembali ke Home](Home.md)

CLI administrasi server, dijalankan sebagai root lewat SSH — pelengkap panel web untuk operasi yang butuh akses langsung ke server (reset kredensial saat tidak bisa login, restart service, dsb) tanpa perlu SQL manual seperti yang selama ini dilakukan lewat [Pemulihan Akun Admin](Pemulihan-Akun-Admin.md).

## Instalasi

Terpasang otomatis ke `/usr/local/bin/yp` setiap kali `sudo bash install.sh` dijalankan (baik instalasi pertama maupun re-run), lewat `module_panel_setup_installer_copy()` di `modules/panel.sh`. Tidak ada langkah instalasi terpisah.

## Arsitektur: `/opt/yuuka-installer`

`yp` **tidak** bergantung pada folder tempat kamu menjalankan `install.sh` pertama kali (mis. `~/Yuuka-Native-Panel`) — folder itu boleh dipindah/dihapus kapan saja tanpa merusak `yp`. Sebagai gantinya, setiap `install.sh` jalan, ia memastikan `/opt/yuuka-installer` adalah **clone git independen** dari repo yang sama:

- Kalau `/opt/yuuka-installer/.git` sudah ada → `git pull` untuk sinkronisasi.
- Kalau belum ada → clone dari remote `origin` yang terdeteksi di folder kerja saat itu; kalau tidak terdeteksi git sama sekali (instalasi dari zip/tarball), disalin langsung tanpa histori git (`yp update` nanti akan bilang tidak bisa auto-update).

`yp` sendiri men-source `modules/lib.sh`, `modules/nginx.sh`, `modules/panel.sh` dari `/opt/yuuka-installer` — persis fungsi yang sama dipakai `install.sh`, bukan implementasi terpisah.

## Pemakaian

```
yp <aksi> <target> [args...]
```

| Command | Fungsi |
|---|---|
| `yp start\|stop\|restart\|status panel` | Kontrol vhost Nginx panel (enable/disable symlink) + pool PHP-FPM panel |
| `yp start\|stop\|restart\|status service <nama>` | Wrapper `systemctl`, dibatasi whitelist: `nginx`, `mariadb`, `cloudflared`, `php{7.4-8.4}-fpm` (sama seperti whitelist di [panel-exec.sh](Panel-Exec-Reference.md)) |
| `yp reset-password` | Tampilkan daftar `panel_users`, pilih username, set password baru (generate otomatis atau input manual) — hash bcrypt otomatis |
| `yp reset-username` | Sama, untuk ganti username (validasi keunikan) |
| `yp reset-2fa` | Tampilkan user + status 2FA, pilih username → 2FA dimatikan, kode cadangan dihapus, semua perangkat yang diingat dicabut (tercatat di log aktivitas). Untuk user yang kehilangan HP authenticator **dan** kode cadangannya |
| `yp change-port panel <port>` | Ubah `listen 80`/`listen [::]:80` di vhost panel ke port custom + `ufw allow` |
| `yp repair panel [--reset-env]` | Re-apply permission `/opt/server-panel`, pastikan `www-data` di grup `panel`, regenerate pool PHP-FPM & vhost Nginx dari kode saat ini, restart service terkait |
| `yp update` | `git pull` di `/opt/yuuka-installer` + redeploy `panel-src` ke `/opt/server-panel` (tanpa mengulang wizard) |
| `yp version` | Commit installer aktif + versi Nginx/MariaDB/PHP-FPM/cloudflared |
| `yp custom-build <modul>` | Rerun `module_<modul>_run_all` untuk satu komponen saja: `nginx`, `php`, `nodejs`, `mariadb`, `phpmyadmin`, `ssl`, `cloudflare`, `panel`, `terminal`, `openssl` |
| `yp php-security` | Mitigasi php2shell (CVE-2026-109618/109619): upgrade paket PHP terpasang, pasang `conf.d/99-yuuka-php2shell.ini` di semua versi, restart pool yang berubah, pasang penyaring Nginx di vhost panel, lalu pindai indikator eksploitasi. Lihat [Keamanan § php2shell](Keamanan.md#mitigasi-php2shell-cve-2026-109618--cve-2026-109619) |
| `yp php-security status` | Hanya membaca: status patch per versi PHP, status penyaring panel, indikator eksploitasi. Exit code = jumlah versi PHP yang belum aman |

## `yp security` — Firewall (UFW) & Fail2ban

Sama dengan halaman Sistem > Firewall & Fail2ban (memanggil `panel-exec.sh`
yang sama, jadi validasi & perlindungan port SSH/panel ikut berlaku).

| Perintah | Fungsi |
|---|---|
| `yp security` / `yp security status` | Status UFW + daftar aturan bernomor, port terlindungi, status tiap jail Fail2ban + IP yang diblokir, whitelist |
| `yp security install fail2ban` | Pasang paket `fail2ban` + `python3-systemd`, tulis konfigurasi jail Yuuka, jalankan |
| `yp security remove fail2ban` | Hapus paket + konfigurasi Yuuka, kosongkan daftar blokir Nginx |
| `yp security unban <ip> [jail]` | Buka blokir (default: semua jail). **Dipakai kalau IP sendiri terblokir** |
| `yp security ban <ip> [jail]` | Blokir manual (default jail `sshd`) |
| `yp security whitelist add\|del <ip/cidr>` | IP yang tidak pernah diblokir Fail2ban |
| `yp security firewall enable\|disable` | Aktifkan (port SSH & panel dibuka dulu) / matikan UFW |
| `yp security firewall allow\|deny <port[/tcp\|udp]\|any> [ip/cidr]` | Tambah aturan, mis. `yp security firewall allow 5432/tcp 10.0.0.0/8` |
| `yp security firewall delete <nomor>` | Hapus aturan sesuai nomor di `yp security status` |

`update.sh` menyegarkan file konfigurasi Fail2ban Yuuka bila Fail2ban sudah
dipakai (tidak memasangnya di server yang tidak memakainya).

## `yp php` / `yp node` / `yp python` / `yp tool` — Versi Runtime & Tool

Instalasi baru hanya memasang **satu** versi PHP dan **satu** versi Node.js
(ditanya saat `install.sh`, default PHP 8.3 / Node.js 22). Sisanya dikelola
dari panel (**Sistem > Versi PHP, Node.js & Tools**) atau lewat perintah ini
(panel sendiri menjalankan perintah yang sama di background lewat
`panel-exec.sh runtime-task`, log di `storage/logs/runtime-task.log`):

| Perintah | Fungsi |
|---|---|
| `yp php list` / `yp node list` / `yp tool list` | Tampilkan yang terpasang dan default |
| `yp php add <7.4\|8.0\|8.1\|8.2\|8.3\|8.4>` | Pasang versi PHP-FPM lain (+ ekstensi umum + mitigasi php2shell) |
| `yp php update [<versi>\|all]` | Upgrade paket PHP terpasang ke patch terbaru, restart PHP-FPM-nya |
| `yp php ext-add <versi> <ekstensi>` / `yp php ext-remove ...` | Pasang/hapus ekstensi PHP tambahan (mis. `yp php ext-add 8.3 redis`) |
| `yp php default <versi>` | Ganti PHP CLI default (`update-alternatives`) |
| `yp node add <18\|20\|22\|24>` | Pasang major Node.js lewat NVM |
| `yp node update [<major>\|all]` | Pasang patch terbaru satu major (paket global ikut dibawa) |
| `yp node default <major>` | Ganti Node.js default (alias nvm + pm2 + unit startup diperbarui) |
| `yp python list` | Versi uv + Python terpasang (per minor, patch terbaru) |
| `yp python add <3.10\|3.11\|3.12\|3.13\|3.14\|3.15>` | Pasang Python lewat uv (sebagai `nodeapps`), untuk aplikasi Python |
| `yp python update [<versi>\|all]` | Update uv ke rilis terbaru + Python ke patch terbaru (`uv python upgrade`); venv app tetap jalan |
| `yp tool install\|update\|remove <composer\|wp-cli\|go\|bun>` | Tool CLI di `/usr/local/bin` (otomatis tersedia di Terminal panel). `go` / `bun` juga runtime aplikasi Go/Bun (versinya disimpan ke settings `go_version` / `bun_version`); `update` memasang rilis stabil terbaru |
| `yp php sync` | Segarkan daftar versi terpasang + default ke tabel `settings` |

`update.sh` **tidak** memasang versi PHP/Node.js yang belum ada dan tidak
menimpa pilihan default operator (pengecualian: Python, kalau belum ada satu
pun, `update.sh` memasang uv + Python 3.13 sekali supaya tab Python langsung
bisa dipakai); hanya melengkapi ekstensi dan patch versi
yang sudah terpasang. Daftar versi + default disimpan di `settings`
(`php_installed_versions`, `php_default_version`, `node_installed_versions`,
`node_default_version`, `python_installed_versions`) karena pool PHP-FPM panel tidak boleh membaca
`/etc/php` atau nvm langsung.

## `yp repair panel --reset-env`

Kalau `.env` panel hilang/corrupt, opsi ini **regenerasi penuh** — tapi beda dengan sekadar menulis ulang `.env` baru secara naif (yang akan mengulang [bug password mismatch](Troubleshooting.md) yang pernah terjadi), langkah ini:

1. Generate password baru untuk `panel_app` & `panel_provisioner`.
2. **`ALTER USER`** langsung ke MariaDB dengan password baru itu.
3. Baru menulis `.env` baru dengan password yang **sama persis** dengan yang baru saja di-set di MariaDB.

Sehingga `.env` dan MariaDB dijamin selalu sinkron — tidak seperti kalau dilakukan manual satu-satu.

> **Peringatan**: regenerasi `.env` selalu membuat `APP_KEY` baru. Environment variable Node.js yang sudah terenkripsi dengan `APP_KEY` lama (lihat [Fitur Panel § Environment Variables](Fitur-Panel.md#environment-variables-nodejs_envphp)) tidak akan bisa didekripsi lagi — perlu di-input ulang manual lewat menu Environment tiap aplikasi setelah `--reset-env`.

## `yp custom-build` — Cakupan per Modul

Meniru filosofi `./build <komponen>` di DirectAdmin: membangun ulang satu komponen stack tanpa mengulang wizard penuh `install.sh`. Beberapa modul punya keterbatasan cakupan (dibanding kalau dijalankan lewat `install.sh` yang mengorkestrasi banyak langkah di `main()`):

| Modul | Yang dilakukan | Keterbatasan |
|---|---|---|
| `nginx` | Install + snippet + hardening | — |
| `php` | Install versi PHP + mitigasi php2shell (upgrade paket, `conf.d` hardening) + pilih default (interaktif) | Penyaring Nginx panel butuh `yp repair panel` (atau pakai `yp php-security` yang sudah mencakup semuanya) |
| `nodejs` | NVM + Node + PM2 | — |
| `mariadb` | Install + hardening + akun (aman di-re-run, lihat guard `state_has` di `module_mariadb_create_accounts`) | — |
| `phpmyadmin` | Install/reinstall binary + config PHP-FPM | **Tidak** regenerasi vhost Nginx phpMyAdmin — kalau belum pernah dikonfigurasi, lengkapi lewat `install.sh` tahap 8 |
| `ssl` | Pastikan Certbot terinstall + auto-renew aktif | **Tidak** menerbitkan sertifikat baru — pakai menu Domain di panel untuk itu |
| `cloudflare` | Prompt setup tunnel (interaktif) | — |
| `panel` | Redeploy `panel-src` saja | **Tidak** regenerasi pool PHP-FPM/vhost — pakai `yp repair panel` untuk itu |
| `openssl` | Build OpenSSL 3.5.x pribadi (`/opt/yuuka-openssl`) + Nginx dari source paket Ubuntu yang terpasang, tukar `/usr/sbin/nginx` lewat `dpkg-divert`. Selalu build ulang, termasuk kombinasi versi yang pernah gagal | OpenSSL sistem **tidak** disentuh — lihat [Troubleshooting](Troubleshooting.md#cloudflare-525-no-suitable-key-share-nginx-dengan-openssl-35) |

## Keamanan

`yp` dijalankan sebagai root langsung via SSH — operator yang menjalankannya sudah punya akses root penuh, jadi whitelist service (`RE_SERVICE`) di sini adalah **pencegah salah ketik**, bukan boundary keamanan seperti whitelist di [panel-exec.sh](Panel-Exec-Reference.md) (yang memang menjadi satu-satunya batas privilese antara user `panel` tanpa privilese dan root). Jangan bingungkan keduanya — `yp` dan `panel-exec.sh` melayani model ancaman yang berbeda.
