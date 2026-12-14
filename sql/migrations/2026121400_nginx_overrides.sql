-- ==============================================================================
-- Migration: nginx_overrides - konfigurasi Nginx manual per vhost.
-- Dibuat lewat halaman "Konfigurasi Nginx". Selama baris ada, panel menulis ISI INI
-- (bukan hasil generator) setiap kali vhost itu ditulis ulang, sehingga edit manual
-- tidak tertimpa saat pengaturan situs diubah. Hapus baris = kembali otomatis.
-- Idempotent (CREATE TABLE IF NOT EXISTS).
-- ==============================================================================
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS nginx_overrides (
    site_name   VARCHAR(200) NOT NULL PRIMARY KEY,
    content     MEDIUMTEXT NOT NULL,
    updated_by  INT UNSIGNED NULL,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
