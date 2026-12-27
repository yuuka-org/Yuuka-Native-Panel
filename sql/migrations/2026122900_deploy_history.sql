-- ==============================================================================
-- Migration: riwayat deploy per website / aplikasi (halaman Deploy).
--   Satu baris setiap kali commit yang aktif berubah atau gagal diubah:
--   Git Pull dari tombol (source=manual), dari webhook (webhook), dan
--   rollback/maju ke commit tertentu (rollback). Pull tanpa commit baru
--   tidak dicatat.
--   status: success | failed | deploying (build & restart aplikasi masih
--   berjalan di background, diselesaikan saat halaman Deploy dibuka) |
--   stopped (aplikasi sedang Stop, tidak di-restart)
--
-- Target polimorfik seperti git_webhooks - dihapus oleh
-- DeployService::deleteForTarget() saat website/aplikasinya dihapus.
--
-- Diterapkan di setiap install.sh / update.sh / yp repair panel - idempotent.
-- ==============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS deploy_history (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    target_type     ENUM('website', 'nodejs') NOT NULL,
    target_id       INT UNSIGNED NOT NULL,
    source          VARCHAR(20) NOT NULL,
    branch          VARCHAR(200) NOT NULL DEFAULT '',
    commit_before   VARCHAR(40) NOT NULL DEFAULT '',
    commit_after    VARCHAR(40) NOT NULL DEFAULT '',
    status          VARCHAR(20) NOT NULL,
    message         VARCHAR(500) NOT NULL DEFAULT '',
    user_id         INT UNSIGNED NULL DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at     DATETIME NULL DEFAULT NULL,
    INDEX idx_deploy_history_target (target_type, target_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
