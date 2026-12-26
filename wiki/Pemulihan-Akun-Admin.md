# Pemulihan Akun Admin

[← Kembali ke Home](Home.md)

**Cara tercepat (SSH, root):**

| Masalah | Perintah |
|---|---|
| Lupa password | `yp reset-password` |
| Lupa username | `yp reset-username` |
| HP authenticator hilang **dan** kode cadangan 2FA habis/hilang | `yp reset-2fa` |
| Lupa path Security Entrance | `yp security-entrance` |
| IP sendiri diblokir Fail2ban (panel/SSH tidak bisa dibuka) | `yp security unban <ip>` (lihat di bawah) |

Ketiga perintah reset menampilkan daftar user lalu meminta username. Akun
admin pertama hanya dibuat sekali saat instalasi
(`module_panel_create_admin()` di `modules/panel.sh`). Langkah manual di
bawah ini adalah cara yang sama lewat database langsung — root MariaDB bisa
akses tanpa password lewat `unix_socket` secara lokal.

> Prosedur ini persis meniru apa yang dilakukan `module_panel_create_admin`
> saat instalasi pertama kali: `php -r 'password_hash(...)'` lalu `INSERT`/
> `UPDATE` lewat `mysql -u root`.

## 1. Cari Nama Database

```bash
sudo cat /opt/server-panel/.env | grep DB_DATABASE
```

## 2. Lihat Username yang Ada

```bash
sudo mysql -u root <nama_database> -e "SELECT id, username, email, role, is_active FROM panel_users;"
```

## 3. Buat Hash Bcrypt untuk Password Baru

```bash
php -r 'echo password_hash($argv[1], PASSWORD_BCRYPT), PHP_EOL;' 'PasswordBaruYangKuat!'
```
Hasilnya diawali `$2y$12$...` (60 karakter).

> **Perhatian**: hash ini mengandung tanda `$`. Jangan pernah bungkus
> dengan *double quotes* di langkah berikutnya — lihat penjelasan lengkap
> di [Troubleshooting](Troubleshooting.md#query-sql-yang-mengandung-hash-bcrypt-2y12-rusak-lewat-shell).

## 4. Update Password (Cara Aman)

Gunakan heredoc dengan delimiter **ber-quote** (`'SQL'`) — ini mencegah
bash meng-expand tanda `$` di dalam hash:

```bash
mysql -u root <nama_database> <<'SQL'
UPDATE panel_users SET password_hash='<hash_dari_langkah_3>' WHERE username='<username>';
SQL
```

Kalau akun ternyata `is_active = 0` (terlihat di langkah 2), aktifkan
sekalian:
```bash
mysql -u root <nama_database> <<'SQL'
UPDATE panel_users SET password_hash='<hash>', is_active=1 WHERE username='<username>';
SQL
```

## 5. Verifikasi

```bash
mysql -u root <nama_database> -e "SELECT username, password_hash, is_active FROM panel_users WHERE username='<username>';"
```
Pastikan `password_hash` persis 60 karakter, tidak terpotong, diawali
`$2y$12$`.

## 6. (Opsional) Bersihkan Rate Limit Login

Kalau sebelumnya sempat berkali-kali salah login sampai kena rate limit
(15 menit: 5x gagal per username + IP, atau 20x gagal dari satu IP, lihat
[Model Keamanan](Keamanan.md)), tunggu 15 menit atau hapus catatan gagalnya:
```bash
# Pasangan username + IP (paling umum)
mysql -u root <nama_database> -e "DELETE FROM login_attempts WHERE success = 0 AND username='<username>';"
# IP terkunci untuk semua akun (20x gagal lintas username)
mysql -u root <nama_database> -e "DELETE FROM login_attempts WHERE success = 0 AND ip_address='<ip-anda>';"
```

Rate limit panel terpisah dari Fail2ban. Kalau halaman panel sama sekali
tidak bisa dibuka dari IP Anda (timeout/403), lihat bagian "Terblokir
Firewall / Fail2ban" di bawah.

Setelah langkah 4 selesai, langsung bisa login — tidak perlu restart PHP-FPM
atau apa pun, panel membaca ulang dari database di setiap request.

## Kehilangan Akses 2FA

Selama masih punya kode cadangan, masukkan salah satunya di kolom kode
login (format `XXXXX-XXXXX`), lalu buat kode cadangan baru di Pengaturan.
Kalau HP dan kode cadangan sama-sama hilang:

- Admin lain yang masih bisa login: **Manajemen User** → ikon perisai
  (Reset 2FA) di baris user itu.
- Lewat SSH: `yp reset-2fa`, atau manual:

```bash
mysql -u root <nama_database> <<'SQL'
UPDATE panel_users SET totp_secret_enc=NULL, totp_enabled_at=NULL, totp_last_step=NULL WHERE username='<username>';
DELETE FROM panel_user_backup_codes WHERE user_id=(SELECT id FROM panel_users WHERE username='<username>');
SQL
```

Setelah itu login dengan password saja (kalau 2FA diwajibkan, panel langsung
meminta setup ulang).

## Terblokir Firewall / Fail2ban

Gejala: panel atau website tiba-tiba tidak bisa dibuka dari IP Anda (timeout
atau 403 Nginx) setelah beberapa kali salah password, sementara dari jaringan
lain normal. Masuk lewat SSH (dari jaringan lain, atau konsol VPS bila SSH
ikut terblokir) lalu:

```bash
sudo yp security status
```

```bash
sudo yp security unban 203.0.113.10
```

Supaya tidak terulang, masukkan IP kantor/VPN ke whitelist:

```bash
sudo yp security whitelist add 203.0.113.0/24
```

Firewall terlanjur menutup akses (mis. port panel custom yang belum dibuka):
`sudo yp security firewall allow <port>/tcp`, atau sementara
`sudo yp security firewall disable`. Panel sendiri tidak bisa menutup port
SSH maupun port panel.

## Kalau Tidak Ada Akun Admin Sama Sekali

Kalau tabel `panel_users` benar-benar kosong (bukan sekadar lupa
password), buat baris baru langsung:

```bash
HASH=$(php -r 'echo password_hash($argv[1], PASSWORD_BCRYPT), PHP_EOL;' 'PasswordKuat!')
mysql -u root <nama_database> <<SQL
INSERT INTO panel_users (username, email, password_hash, role, is_active, created_at)
VALUES ('admin', 'admin@example.com', '${HASH}', 'admin', 1, NOW());
SQL
```

Perhatikan di sini heredoc **tidak** di-quote (`SQL` tanpa kutip) supaya
`${HASH}` (variabel shell, bukan bagian dari hash) tetap di-expand — hash
bcrypt-nya sendiri sudah aman karena disimpan utuh di variabel `$HASH`
sebelum masuk heredoc, bukan diketik ulang manual.
