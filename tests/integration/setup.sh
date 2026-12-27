#!/usr/bin/env bash
# Menyiapkan panel untuk tes integrasi: database (skema + migrasi DUA KALI
# untuk menguji idempotensi), akun uji, salinan panel dengan .env tes,
# lalu server `php -S` dengan panel-exec.sh tiruan (tanpa root, tanpa
# menyentuh sistem).
#
# Variabel (semua opsional):
#   DB_HOST=127.0.0.1 DB_PORT=3306 DB_ROOT_PASSWORD=   (kosong = root lewat socket lokal)
#   YUUKA_IT_PORT=8199 YUUKA_IT_WORK=/tmp/yuuka-it
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
HERE="${ROOT}/tests/integration"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_ROOT_PASSWORD="${DB_ROOT_PASSWORD:-}"
PORT="${YUUKA_IT_PORT:-8199}"
WORK="${YUUKA_IT_WORK:-${RUNNER_TEMP:-/tmp}/yuuka-it}"
DB_NAME="yuuka_it"
APP_USER="yuuka_it_app"
APP_PASS="it-app-$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')"
PROV_USER="yuuka_it_prov"
PROV_PASS="it-prov-$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')"

if [[ -n "$DB_ROOT_PASSWORD" ]]; then
    MYSQL=(mysql --protocol=TCP -h "$DB_HOST" -P "$DB_PORT" -u root "-p${DB_ROOT_PASSWORD}")
else
    MYSQL=(mysql -u root)
fi

log() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }

# Tes ini membuat/menghapus database dan user MariaDB - jangan pernah di
# server produksi.
if [[ -f /opt/server-panel/.env && "${YUUKA_IT_FORCE:-}" != "1" ]]; then
    echo "Panel terpasang di server ini (/opt/server-panel). Tes integrasi hanya untuk mesin dev/CI." >&2
    exit 1
fi

"${ROOT}/tests/integration/teardown.sh" >/dev/null 2>&1 || true

log "Database ${DB_NAME}"
"${MYSQL[@]}" <<SQL
DROP DATABASE IF EXISTS \`${DB_NAME}\`;
CREATE DATABASE \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
DROP USER IF EXISTS '${APP_USER}'@'%';
DROP USER IF EXISTS '${PROV_USER}'@'%';
CREATE USER '${APP_USER}'@'%' IDENTIFIED BY '${APP_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${APP_USER}'@'%';
CREATE USER '${PROV_USER}'@'%' IDENTIFIED BY '${PROV_PASS}';
GRANT ALL PRIVILEGES ON *.* TO '${PROV_USER}'@'%' WITH GRANT OPTION;
-- Migrasi 2026072300 memberi grant ke akun yang dibuat installer; di mesin
-- tes akun itu dibuat terkunci (tidak bisa login) bila belum ada.
CREATE USER IF NOT EXISTS 'panel_provisioner'@'localhost' IDENTIFIED BY '${PROV_PASS}' ACCOUNT LOCK;
FLUSH PRIVILEGES;
SQL

log "Skema + migrasi (2x - setiap migrasi wajib idempoten)"
"${MYSQL[@]}" "$DB_NAME" < "${ROOT}/sql/schema.sql"
for round in 1 2; do
    for f in "${ROOT}"/sql/migrations/*.sql; do
        if ! out=$("${MYSQL[@]}" "$DB_NAME" < "$f" 2>&1); then
            echo "MIGRASI GAGAL (putaran ${round}): $(basename "$f")"
            echo "$out"
            exit 1
        fi
    done
done
echo "$(find "${ROOT}/sql/migrations" -name '*.sql' | wc -l) migrasi, 2 putaran OK"

log "Salinan panel di ${WORK}"
rm -rf "$WORK"
mkdir -p "$WORK"
cp -a "${ROOT}/panel-src" "${WORK}/panel"
mkdir -p "${WORK}/panel/storage/"{sessions,logs,backups,tmp,cache}
cat > "${WORK}/panel/.env" <<ENV
APP_NAME="Yuuka Server Panel"
APP_ENV=testing
APP_KEY=$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')
APP_URL=http://127.0.0.1:${PORT}
APP_DEPLOYMENT_MODE=direct
DB_HOST=${DB_HOST}
DB_PORT=${DB_PORT}
DB_DATABASE=${DB_NAME}
DB_USERNAME=${APP_USER}
DB_PASSWORD=${APP_PASS}
DB_PROVISIONER_USERNAME=${PROV_USER}
DB_PROVISIONER_PASSWORD=${PROV_PASS}
SESSION_LIFETIME=1800
SESSION_IDLE_TIMEOUT=900
SESSION_SECURE_COOKIE=0
CSP_MODE=enforce
PANEL_EXEC_SCRIPT=${HERE}/mock-exec.sh
NODEAPPS_HOME=${WORK}/nodeapps
LOG_PATH=${WORK}/panel/storage/logs
BACKUP_PATH=${WORK}/panel/storage/backups
ENV
chmod 600 "${WORK}/panel/.env"

log "Akun uji"
# Kata sandi dummy khusus tes - bukan rahasia.
php -r '
foreach ([["it_admin","admin"],["it_operator","operator"],["it_viewer","viewer"],["it_lockout","operator"]] as [$u,$r]) {
    printf("INSERT INTO panel_users (username,email,password_hash,role,is_active,created_at) VALUES (%s,%s,%s,%s,1,NOW());\n",
        var_export($u,true), var_export($u."@example.test",true), var_export(password_hash("Uji-".$u."-123!", PASSWORD_BCRYPT),true), var_export($r,true));
}' | "${MYSQL[@]}" "$DB_NAME"

log "Website & aplikasi uji untuk webhook"
# it-hook.test & it-hookapp = repo git tiruan (lihat mock-exec.sh),
# it-nogit.test = bukan repo.
"${MYSQL[@]}" "$DB_NAME" <<'SQL'
INSERT INTO websites (domain, php_version, document_root, nginx_conf_name) VALUES
    ('it-hook.test', '8.3', '/var/www/it-hook.test/public', 'it-hook.test'),
    ('it-nogit.test', '8.3', '/var/www/it-nogit.test/public', 'it-nogit.test');
INSERT INTO nodejs_apps (app_name, pm2_name, project_path, node_version, port)
    VALUES ('it-hookapp', 'it-hookapp', '/home/nodeapps/it-hookapp', '22', 3999);
INSERT INTO domains (domain, type, nodejs_app_id)
    VALUES ('it-hookapp.test', 'nodejs', (SELECT id FROM nodejs_apps WHERE app_name = 'it-hookapp'));
SQL
rm -rf "${WORK}/mock-git" && mkdir -p "${WORK}/mock-git"
echo 1 > "${WORK}/mock-git/it-hook.test"
echo 1 > "${WORK}/mock-git/it-hookapp"
"${MYSQL[@]}" -N "$DB_NAME" -e "SELECT JSON_OBJECT(
    'website_git', (SELECT id FROM websites WHERE domain = 'it-hook.test'),
    'website_nogit', (SELECT id FROM websites WHERE domain = 'it-nogit.test'),
    'nodejs_git', (SELECT id FROM nodejs_apps WHERE app_name = 'it-hookapp'))" > "${WORK}/fixtures.json"

log "Server http://127.0.0.1:${PORT}"
: > "${WORK}/mock-exec.log"
(
    cd "$WORK"
    export PATH="${ROOT}/tests/fixtures/bin:${PATH}"
    export YUUKA_PANEL_ROOT="${WORK}/panel" YUUKA_MOCK_LOG="${WORK}/mock-exec.log" YUUKA_MOCK_GIT="${WORK}/mock-git"
    # Beberapa worker: tes antrian webhook butuh dua request sekaligus.
    export PHP_CLI_SERVER_WORKERS=4
    setsid php -d variables_order=EGPCS -S "127.0.0.1:${PORT}" "${HERE}/router.php" > "${WORK}/php-server.log" 2>&1 &
    echo $! > "${WORK}/php-server.pid"
)
for _ in $(seq 1 50); do
    curl -fsS -o /dev/null "http://127.0.0.1:${PORT}/login" 2>/dev/null && break
    sleep 0.2
done
curl -fsS -o /dev/null "http://127.0.0.1:${PORT}/login" || { echo "Server tidak merespons:"; cat "${WORK}/php-server.log"; exit 1; }
echo "Siap. Jalankan: (cd tests && node --test --test-concurrency=1 integration/e2e.test.js)"
