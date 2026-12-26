<?php
declare(strict_types=1);

/**
 * Indonesian strings - this panel's original/primary language (every
 * string here is what the UI already said before i18n existed). English
 * (en.php) is a translation OF this file, not the other way around.
 * See wiki/Internationalisasi.md for the key-naming convention and how
 * to add more languages later (Crowdin).
 */
return [
    'common' => [
        'save' => 'Simpan',
        'cancel' => 'Batal',
        'delete' => 'Hapus',
        'edit' => 'Ubah',
        'back' => 'Kembali',
        'yes' => 'Ya',
        'no' => 'Tidak',
        'active' => 'Aktif',
        'inactive' => 'Tidak aktif',
        'enabled' => 'Enabled',
        'disabled' => 'Disabled',
        'status' => 'Status',
        'action' => 'Aksi',
        'domain' => 'Domain',
        'loading' => 'Memuat...',
        'confirm' => 'Konfirmasi',
        'close' => 'Tutup',
    ],
    'topbar' => [
        'settings' => 'Pengaturan',
        'logout' => 'Logout',
        'toggle_theme' => 'Ganti mode gelap/terang',
        'toggle_sidebar' => 'Ciutkan/lebarkan sidebar',
        'language' => 'Bahasa',
        'menu' => 'Buka menu',
        'role' => 'Peran',
        'skip_to_content' => 'Lewati ke konten',
    ],
    'sidebar' => [
        'dashboard' => 'Dashboard',
        'website' => 'Website',
        'app_installer' => 'App Installer',
        'wp_manager' => 'WP Manager',
        'file_manager' => 'File Manager',
        'database' => 'Database',
        'domain' => 'Domain',
        'nginx_config' => 'Konfigurasi Nginx',
        'cron_jobs' => 'Cron Jobs',
        'log' => 'Log',
        'cloudflare_tunnel' => 'Cloudflare Tunnel',
        'system' => 'Sistem',
        'security' => 'Firewall & Fail2ban',
        'terminal' => 'Terminal',
        'user_management' => 'Manajemen User',
        'settings' => 'Pengaturan',
        'plugin' => 'Plugin',
        'nav_label' => 'Navigasi utama',
        'group_sites' => 'Situs & Aplikasi',
        'group_server' => 'Server',
        'group_panel' => 'Panel',
        'group_plugins' => 'Ekstensi',
    ],
    'login' => [
        'subtitle' => 'Masuk untuk mengelola server Anda',
        'username' => 'Username',
        'password' => 'Password',
        'submit' => 'Login',
        'error_required' => 'Username dan password wajib diisi.',
        'remember' => 'Ingat perangkat ini ({days} hari)',
        '2fa_title' => 'Verifikasi Dua Langkah',
        '2fa_hint' => 'Masukkan kode 6 digit dari aplikasi authenticator untuk {user}.',
        '2fa_code' => 'Kode autentikasi',
        '2fa_backup_hint' => 'Tidak bisa membuka aplikasinya? Masukkan salah satu kode cadangan (format XXXXX-XXXXX).',
        '2fa_submit' => 'Verifikasi',
        '2fa_cancel' => 'Batal, kembali ke login',
    ],
    'footer' => [
        'brand' => 'Yuuka Server Panel',
    ],
    'settings' => [
        'default_language' => 'Bahasa Default Panel',
        'default_language_help' => 'Berlaku untuk semua admin, kecuali admin tersebut memilih bahasa sendiri lewat tombol bahasa di topbar.',
    ],
];
