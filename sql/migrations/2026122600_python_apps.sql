-- ==============================================================================
-- Migration: aplikasi Python di menu Node.js Apps (tab Python).
--   runtime        - 'node' (default, semua app lama) atau 'python'
--   python_version - major.minor (3.12, 3.13, ...) untuk runtime 'python';
--                    NULL untuk app Node.js. Versi dipasang lewat uv
--                    (modules/python.sh), virtualenv per app di <app>/.venv.
-- App Python memakai mesin yang sama dengan Node.js (PM2 user nodeapps,
-- vhost proxy, domain/SSL, env, worker, log, git, backup); node_version-nya
-- dikosongkan.
--
-- Diterapkan di setiap install.sh / yp repair panel - ADD COLUMN IF NOT
-- EXISTS membuatnya idempotent.
-- ==============================================================================

SET NAMES utf8mb4;

ALTER TABLE nodejs_apps ADD COLUMN IF NOT EXISTS runtime VARCHAR(16) NOT NULL DEFAULT 'node' AFTER project_path;
ALTER TABLE nodejs_apps ADD COLUMN IF NOT EXISTS python_version VARCHAR(8) NULL DEFAULT NULL AFTER node_version;
