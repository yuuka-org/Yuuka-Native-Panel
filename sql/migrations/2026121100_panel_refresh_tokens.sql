-- ==============================================================================
-- Migration: panel_refresh_tokens - refresh token ("Ingat perangkat ini")
-- untuk login panel. Satu baris = satu perangkat/browser yang login.
--
-- Cookie `panel_rt` berisi "<selector>:<validator>". Yang disimpan di sini
-- hanya hash SHA-256 dari validator (token_hash) - cookie yang bocor dari
-- dump DB tidak bisa dipakai. Validator diputar (rotate) setiap kali sesi
-- PHP dipulihkan lewat refresh token; validator baru disimpan terenkripsi
-- (pending_validator_enc, AES-256-GCM dengan APP_KEY) SAMPAI browser
-- terbukti sudah menerimanya, supaya respons yang hilang/terputus (tab
-- ditutup saat request berjalan, dua request paralel) tidak membuat admin
-- ter-logout. Validator lama (prev_token_hash) masih diterima selama masa
-- itu; dipakai lagi setelahnya = indikasi pencurian -> baris dicabut.
--
-- Lihat app/services/RefreshTokenService.php dan Auth::enforceSessionPolicy().
-- Diterapkan di setiap install.sh / yp repair panel - CREATE TABLE IF NOT
-- EXISTS membuatnya idempotent.
-- ==============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS panel_refresh_tokens (
    id                      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id                 INT UNSIGNED NOT NULL,
    selector                CHAR(24) NOT NULL,
    token_hash              CHAR(64) NOT NULL,
    pending_validator_enc   TEXT NULL,
    prev_token_hash         CHAR(64) NULL,
    rotated_at              DATETIME NULL,
    user_agent              VARCHAR(255) NULL,
    ip_address              VARCHAR(45) NULL,
    created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at            DATETIME NULL,
    expires_at              DATETIME NOT NULL,
    revoked_at              DATETIME NULL,
    UNIQUE KEY uq_refresh_selector (selector),
    INDEX idx_refresh_user (user_id),
    INDEX idx_refresh_expires (expires_at),
    CONSTRAINT fk_refresh_user FOREIGN KEY (user_id) REFERENCES panel_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
