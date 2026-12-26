-- ==============================================================================
-- Migration: autentikasi dua faktor (TOTP, RFC 6238) untuk user panel.
--   panel_users.totp_secret_enc  - secret base32, dienkripsi AES-256-GCM
--                                   dengan APP_KEY (sama seperti env app)
--   panel_users.totp_enabled_at  - NULL = 2FA tidak aktif
--   panel_users.totp_last_step   - time-step 30 detik terakhir yang dipakai
--                                   (kode yang sama tidak bisa dipakai ulang)
--   panel_user_backup_codes       - kode cadangan sekali pakai, disimpan
--                                   sebagai HMAC-SHA256 (kunci dari APP_KEY)
--
-- Diterapkan di setiap install.sh / update.sh / yp repair panel - idempotent.
-- ==============================================================================

SET NAMES utf8mb4;

ALTER TABLE panel_users ADD COLUMN IF NOT EXISTS totp_secret_enc VARCHAR(255) NULL DEFAULT NULL AFTER password_hash;
ALTER TABLE panel_users ADD COLUMN IF NOT EXISTS totp_enabled_at DATETIME NULL DEFAULT NULL AFTER totp_secret_enc;
ALTER TABLE panel_users ADD COLUMN IF NOT EXISTS totp_last_step BIGINT UNSIGNED NULL DEFAULT NULL AFTER totp_enabled_at;

CREATE TABLE IF NOT EXISTS panel_user_backup_codes (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    code_hash   CHAR(64) NOT NULL,
    used_at     DATETIME NULL DEFAULT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_backup_code (user_id, code_hash),
    CONSTRAINT fk_backup_code_user FOREIGN KEY (user_id) REFERENCES panel_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
