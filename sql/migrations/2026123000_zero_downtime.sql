-- ==============================================================================
-- Migration: deploy tanpa jeda (zero-downtime) per aplikasi Node.js/Python/
-- Go/Bun, diaktifkan di tab Deploy.
--   zero_downtime - 1 = vhost memakai upstream yuuka_zd_<pm2_name>
--                   (/etc/nginx/conf.d/yuuka-zd-<pm2_name>.conf) dan deploy
--                   menjalankan versi baru di zd_port dulu.
--   zd_port       - port cadangan tempat versi baru dijalankan selama deploy
--                   (unik di antara port app, port API dan port cadangan lain).
--
-- Diterapkan di setiap install.sh / yp repair panel - ADD COLUMN IF NOT
-- EXISTS membuatnya idempotent.
-- ==============================================================================

SET NAMES utf8mb4;

ALTER TABLE nodejs_apps ADD COLUMN IF NOT EXISTS zero_downtime TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE nodejs_apps ADD COLUMN IF NOT EXISTS zd_port INT NULL DEFAULT NULL;
