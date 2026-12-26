-- ==============================================================================
-- Migration: webhook auto-deploy (git push -> git pull + build/restart).
--   git_webhooks            - satu webhook per website / aplikasi Node.js
--     public_id             - bagian URL (/webhook?id=...), bukan rahasia
--     secret_enc            - secret HMAC/token, dienkripsi AES-256-GCM
--                             dengan APP_KEY (perlu dibaca ulang untuk HMAC)
--     branch                - hanya push ke branch ini yang men-deploy;
--                             NULL = branch yang sedang di-checkout
--     rerun_requested       - push masuk saat deploy sebelumnya masih
--                             berjalan: dijalankan sekali lagi sesudahnya
--   git_webhook_deliveries  - riwayat 50 kiriman terakhir per webhook
--
-- Target (website / nodejs) polimorfik, jadi tanpa foreign key ke tabelnya:
-- WebhookService::deleteForTarget() dipanggil saat target dihapus.
--
-- Diterapkan di setiap install.sh / update.sh / yp repair panel - idempotent.
-- ==============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS git_webhooks (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    target_type         ENUM('website', 'nodejs') NOT NULL,
    target_id           INT UNSIGNED NOT NULL,
    public_id           CHAR(32) NOT NULL,
    secret_enc          VARCHAR(255) NOT NULL,
    branch              VARCHAR(200) NULL DEFAULT NULL,
    enabled             TINYINT(1) NOT NULL DEFAULT 1,
    rerun_requested     TINYINT(1) NOT NULL DEFAULT 0,
    last_delivery_at    DATETIME NULL DEFAULT NULL,
    last_status         VARCHAR(20) NULL DEFAULT NULL,
    created_by          INT UNSIGNED NULL DEFAULT NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_git_webhooks_public (public_id),
    UNIQUE KEY uq_git_webhooks_target (target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS git_webhook_deliveries (
    id                  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    webhook_id          INT UNSIGNED NOT NULL,
    received_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip_address          VARCHAR(45) NOT NULL,
    provider            VARCHAR(20) NOT NULL,
    event               VARCHAR(64) NOT NULL DEFAULT '',
    ref                 VARCHAR(255) NOT NULL DEFAULT '',
    commit_after        VARCHAR(64) NOT NULL DEFAULT '',
    status              VARCHAR(20) NOT NULL,
    message             VARCHAR(500) NOT NULL DEFAULT '',
    duration_ms         INT UNSIGNED NULL DEFAULT NULL,
    INDEX idx_git_webhook_deliveries_hook (webhook_id, id),
    CONSTRAINT fk_git_webhook_deliveries_hook FOREIGN KEY (webhook_id)
        REFERENCES git_webhooks (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
