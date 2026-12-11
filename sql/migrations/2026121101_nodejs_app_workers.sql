-- ==============================================================================
-- Migration: nodejs_app_workers - proses PM2 tambahan (worker, queue
-- consumer, scheduler, dst.) milik satu aplikasi Node.js.
--
-- ecosystem.config.cjs setiap app selalu DIGENERATE ULANG dari database
-- (Terapkan & Restart di Environment, Simpan di Pengaturan) - entri worker
-- yang dulu harus ditambahkan manual ke file itu hilang setiap kali env
-- berubah. Dengan tabel ini worker ikut digenerate sebagai entri apps[]
-- tambahan, mewarisi semua environment variable app (plus override
-- per-worker, terenkripsi seperti app_env_variables), dan ikut
-- start/stop/restart/hapus bersama app induknya.
--
-- Lihat NodeWorkerService dan nodejs_build_ecosystem_config().
-- Diterapkan di setiap install.sh / yp repair panel - CREATE TABLE IF NOT
-- EXISTS membuatnya idempotent.
-- ==============================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS nodejs_app_workers (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    app_id              INT UNSIGNED NOT NULL,
    pm2_name            VARCHAR(100) NOT NULL,
    script              VARCHAR(255) NOT NULL,
    args                VARCHAR(255) NULL,
    instances           INT UNSIGNED NOT NULL DEFAULT 1,
    exec_mode           ENUM('fork','cluster') NOT NULL DEFAULT 'fork',
    autorestart         TINYINT(1) NOT NULL DEFAULT 1,
    max_memory_restart  VARCHAR(16) NOT NULL DEFAULT '512M',
    cron_restart        VARCHAR(100) NULL,
    inherit_env         TINYINT(1) NOT NULL DEFAULT 1,
    env_overrides_enc   TEXT NULL,
    is_enabled          TINYINT(1) NOT NULL DEFAULT 1,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_worker_pm2_name (pm2_name),
    INDEX idx_worker_app (app_id),
    CONSTRAINT fk_worker_app FOREIGN KEY (app_id) REFERENCES nodejs_apps(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
