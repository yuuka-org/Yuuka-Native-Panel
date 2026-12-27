# Yuuka Server Panel — Wiki

Installer otomatis + panel manajemen web untuk Ubuntu Server: MariaDB, Nginx,
multi-versi PHP-FPM, phpMyAdmin, Node.js (NVM + PM2), dan panel administrasi
berbasis PHP native + Bootstrap 5 — tanpa Docker, tanpa Apache.

## Daftar Isi

1. [Arsitektur](Arsitektur.md) — tiga pilar desain, struktur direktori, alasan `app/controllers/` kosong
2. [Instalasi](Instalasi.md) — cara pakai, urutan tahap `install.sh`, kompatibilitas Ubuntu, idempotency
3. [Mode Deployment & Cloudflare Tunnel](Cloudflare-Tunnel.md) — direct/tunnel/hybrid, cara kerja token, systemd unit
4. [Model Keamanan](Keamanan.md) — isolasi proses, privilege bridge, whitelist command, proteksi injeksi
5. [RBAC & Role](RBAC.md) — 4 role, matriks permission lengkap
6. [Fitur Panel](Fitur-Panel.md) — penjelasan tiap menu (Website, Node.js, Deploy: rollback & webhook git, Database, Domain, Cron, Backup, Log, Firewall & Fail2ban, dst)
7. [Skema Database](Skema-Database.md) — seluruh tabel `server_panel` beserta relasinya
8. [Referensi `panel-exec.sh`](Panel-Exec-Reference.md) — daftar lengkap subcommand privilege bridge
9. [Konfigurasi (`.env` & State)](Konfigurasi.md) — semua environment variable dan file state installer
10. [Troubleshooting](Troubleshooting.md) — masalah umum & cara diagnosa
11. [Pemulihan Akun Admin](Pemulihan-Akun-Admin.md) — reset password, username & 2FA (`yp reset-*`), buka blokir Fail2ban, atau lewat database
12. [CLI `yp`](Yp-CLI.md) — CLI administrasi server via SSH (start/stop/restart, reset kredensial, firewall & Fail2ban, repair, update, custom-build)
13. [Pengembangan Plugin](Plugin-Development.md) — format manifest, hook menu/routes/cron, dispatch root-exec, model trust (root penuh, tanpa sandbox)
14. [Internasionalisasi](Internasionalisasi.md) — cara kerja `t()`, resolusi bahasa aktif, cara menambah string/bahasa baru
15. [Tes & CI](Testing.md) — menjalankan tes lokal, isi tiap suite, workflow GitHub Actions

## Ringkasan Cepat

| | |
|---|---|
| **Web server** | Nginx saja (satu-satunya reverse proxy, tidak ada Apache) |
| **Process manager Node.js, Python, Go & Bun** | PM2 saja, dikelola user sistem `nodeapps` (Python: uv + virtualenv per aplikasi; Go: `go build` tiap deploy; Bun: `bun install` tiap deploy) |
| **Bahasa panel** | PHP native (tanpa framework/ORM), Bootstrap 5 |
| **Database panel** | MariaDB, database `server_panel` |
| **Privilege bridge** | `/opt/server-panel/scripts/panel-exec.sh` (root-owned, whitelist command) |
| **Direktori deploy panel** | `/opt/server-panel` |
| **User sistem panel** | `panel` (PHP-FPM pool sendiri, tanpa privilese) |
| **Instalasi** | `sudo bash install.sh`, aman dijalankan ulang |

## Sumber Kebenaran

Wiki ini disusun dari pembacaan langsung source code di repo (`README.md`,
`modules/*.sh`, `panel-src/**`, `sql/schema.sql`) per commit terakhir yang
tersedia saat wiki ini ditulis. Kalau ada perbedaan antara wiki dan kode
aktual (misalnya setelah fitur baru ditambahkan), **kode adalah sumber
kebenaran** — anggap bagian wiki yang bersangkutan sudah usang dan perlu
diperbarui.
