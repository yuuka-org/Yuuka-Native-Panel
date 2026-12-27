<?php
declare(strict_types=1);

/**
 * Worker / proses PM2 tambahan per aplikasi Node.js (tabel nodejs_app_workers).
 *
 * ecosystem.config.cjs adalah HASIL GENERATE dari database: setiap kali env
 * diterapkan atau konfigurasi app disimpan, file itu ditulis ulang. Dulu
 * worker (mis. `src/worker.js`) harus ditambahkan manual ke file tersebut
 * dan hilang lagi di generate berikutnya. Sekarang worker disimpan di DB dan
 * ikut digenerate sebagai entri apps[] tambahan:
 *  - mewarisi SEMUA environment variable app (opsional, default ya) + NODE_ENV,
 *  - bisa punya override env sendiri (terenkripsi, format .env),
 *  - ikut start/stop/restart/reload/hapus bersama app induknya.
 *
 * Entri tambahan yang masih ditulis manual di ecosystem.config.cjs lama
 * diadopsi otomatis ke DB sebelum file ditulis ulang (adoptManualWorkers()),
 * jadi upgrade ke versi ini tidak menghapus worker yang sudah ada.
 */
final class NodeWorkerService
{
    private const ALLOWED_EXEC_MODES = ['fork', 'cluster'];

    private static function tableReady(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try {
                Database::app()->query('SELECT 1 FROM nodejs_app_workers LIMIT 1');
                $ready = true;
            } catch (Throwable) {
                $ready = false; // migrasi belum dijalankan (yp repair panel)
            }
        }
        return $ready;
    }

    /** @return array<int,array<string,mixed>> */
    public static function listForApp(int $appId): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $stmt = Database::app()->prepare('SELECT * FROM nodejs_app_workers WHERE app_id = :id ORDER BY pm2_name');
        $stmt->execute(['id' => $appId]);
        return $stmt->fetchAll();
    }

    public static function find(int $appId, int $workerId): ?array
    {
        if (!self::tableReady()) {
            return null;
        }
        $stmt = Database::app()->prepare('SELECT * FROM nodejs_app_workers WHERE id = :id AND app_id = :app');
        $stmt->execute(['id' => $workerId, 'app' => $appId]);
        return $stmt->fetch() ?: null;
    }

    /** @return string[] PM2 names of every worker (enabled or not) of every app */
    public static function allPm2Names(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return array_map('strval', Database::app()->query('SELECT pm2_name FROM nodejs_app_workers')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return string[] */
    public static function enabledPm2Names(int $appId): array
    {
        return array_values(array_map(
            static fn (array $w): string => (string) $w['pm2_name'],
            array_filter(self::listForApp($appId), static fn (array $w): bool => (bool) $w['is_enabled'])
        ));
    }

    /** @return string[] */
    public static function disabledPm2Names(int $appId): array
    {
        return array_values(array_map(
            static fn (array $w): string => (string) $w['pm2_name'],
            array_filter(self::listForApp($appId), static fn (array $w): bool => !(bool) $w['is_enabled'])
        ));
    }

    /** @return array<string,string> decrypted per-worker env overrides */
    public static function overridesOf(array $worker): array
    {
        $enc = (string) ($worker['env_overrides_enc'] ?? '');
        if ($enc === '') {
            return [];
        }
        $decoded = json_decode(EnvService::decrypt($enc), true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $out[$k] = (string) $v;
            }
        }
        return $out;
    }

    /** Overrides rendered back as .env text for the edit form. */
    public static function overridesAsDotEnv(array $worker): string
    {
        $lines = [];
        foreach (self::overridesOf($worker) as $k => $v) {
            $lines[] = $k . '=' . $v;
        }
        return implode("\n", $lines);
    }

    /**
     * apps[] entries for every ENABLED worker of the app.
     * @param array<string,string> $appEnv the app's own env (PORT included, NODE_ENV not yet)
     * @return array<int,array<string,mixed>>
     */
    public static function ecosystemEntries(array $app, array $appEnv, string $nodeEnv): array
    {
        $entries = [];
        foreach (self::listForApp((int) $app['id']) as $w) {
            if (!(bool) $w['is_enabled']) {
                continue;
            }
            $env = (bool) $w['inherit_env'] ? $appEnv : [];
            $env['NODE_ENV'] = $nodeEnv;
            foreach (self::overridesOf($w) as $k => $v) {
                $env[$k] = $v;
            }
            $entries[] = nodejs_ecosystem_app_entry(
                (string) $w['pm2_name'],
                (string) $app['project_path'],
                (string) $w['script'],
                max(1, (int) $w['instances']),
                (string) $w['exec_mode'],
                (bool) $w['autorestart'],
                false,
                (string) $w['max_memory_restart'],
                $env,
                $w['args'] !== null ? (string) $w['args'] : null,
                $w['cron_restart'] !== null ? (string) $w['cron_restart'] : null
            );
        }
        return $entries;
    }

    /** Mirrors Validator::appName() (= panel-exec.sh RE_APPNAME). */
    private static function assertPm2NameFree(string $name, ?int $exceptWorkerId = null): void
    {
        if (!Validator::appName($name)) {
            throw new InvalidArgumentException('Nama proses PM2 tidak valid (huruf/angka/_/-, maks 64 karakter)');
        }
        if (NodeService::isZdBridgeName($name)) {
            throw new InvalidArgumentException('Nama proses tidak boleh berakhiran "' . NodeService::ZD_SUFFIX . '" (dipakai proses cadangan deploy tanpa jeda)');
        }
        $pdo = Database::app();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM nodejs_apps WHERE pm2_name = :n OR app_name = :n2');
        $stmt->execute(['n' => $name, 'n2' => $name]);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new InvalidArgumentException("Nama proses '{$name}' sudah dipakai aplikasi lain");
        }
        $sql = 'SELECT COUNT(*) FROM nodejs_app_workers WHERE pm2_name = :n';
        $params = ['n' => $name];
        if ($exceptWorkerId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $exceptWorkerId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new InvalidArgumentException("Nama proses '{$name}' sudah dipakai worker lain");
        }
    }

    /** Argumen CLI untuk script: tanpa metakarakter shell / baris baru (dikirim sebagai string JSON, tidak lewat shell). */
    public static function validArgs(string $value): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_.,:=@\/+ -]{1,255}$/D', $value);
    }

    /**
     * Normalises + validates form/adopted input.
     * @param array<string,mixed> $in
     * @return array<string,mixed> DB column values (env_overrides_enc included)
     */
    private static function normalize(array $in): array
    {
        $script = trim((string) ($in['script'] ?? ''));
        if (!Validator::relativeScriptPath($script)) {
            throw new InvalidArgumentException('Script tidak valid (path relatif di folder app, mis. src/worker.js)');
        }
        $args = trim((string) ($in['args'] ?? ''));
        if ($args !== '' && !self::validArgs($args)) {
            throw new InvalidArgumentException('Argumen script mengandung karakter tidak diizinkan');
        }
        $instances = (int) ($in['instances'] ?? 1);
        if ($instances < 1 || $instances > 32) {
            throw new InvalidArgumentException('Instances harus 1-32');
        }
        $execMode = (string) ($in['exec_mode'] ?? 'fork');
        if (!in_array($execMode, self::ALLOWED_EXEC_MODES, true)) {
            throw new InvalidArgumentException('exec_mode tidak valid');
        }
        $maxMem = strtoupper(trim((string) ($in['max_memory_restart'] ?? '512M')));
        if (!Validator::maxMemoryRestart($maxMem)) {
            throw new InvalidArgumentException('Max Memory Restart tidak valid (contoh: 512M, 1G)');
        }
        $cron = trim((string) ($in['cron_restart'] ?? ''));
        if ($cron !== '' && !Validator::cronSchedule($cron)) {
            throw new InvalidArgumentException('Cron restart tidak valid (5 field, mis. 0 3 * * *)');
        }

        $overrides = [];
        if (isset($in['env_overrides_map']) && is_array($in['env_overrides_map'])) {
            $overrides = $in['env_overrides_map'];
        } elseif (trim((string) ($in['env_overrides'] ?? '')) !== '') {
            $overrides = EnvService::parseDotEnv((string) $in['env_overrides']);
        }
        foreach ($overrides as $k => $v) {
            if (!Validator::envVarName((string) $k) || !Validator::envVarValue((string) $v)) {
                throw new InvalidArgumentException("Override env tidak valid: {$k}");
            }
        }

        return [
            'script' => $script,
            'args' => $args !== '' ? $args : null,
            'instances' => $instances,
            'exec_mode' => $execMode,
            'autorestart' => !empty($in['autorestart']) ? 1 : 0,
            'max_memory_restart' => $maxMem,
            'cron_restart' => $cron !== '' ? $cron : null,
            'inherit_env' => !empty($in['inherit_env']) ? 1 : 0,
            'env_overrides_enc' => $overrides !== [] ? EnvService::encrypt((string) json_encode($overrides)) : null,
            'is_enabled' => !empty($in['is_enabled']) ? 1 : 0,
        ];
    }

    /** @param array<string,mixed> $in */
    public static function create(int $appId, array $in, ?int $userId, bool $redeploy = true): int
    {
        if (!self::tableReady()) {
            throw new RuntimeException("Tabel worker belum ada - jalankan 'sudo yp repair panel' untuk menerapkan migrasi database.");
        }
        $app = NodeService::find($appId);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        $name = trim((string) ($in['pm2_name'] ?? ''));
        self::assertPm2NameFree($name);
        $row = self::normalize($in);

        $pdo = Database::app();
        $pdo->prepare(
            'INSERT INTO nodejs_app_workers
                (app_id, pm2_name, script, args, instances, exec_mode, autorestart, max_memory_restart,
                 cron_restart, inherit_env, env_overrides_enc, is_enabled)
             VALUES (:app, :name, :script, :args, :inst, :em, :ar, :mmr, :cron, :inh, :env, :en)'
        )->execute([
            'app' => $appId, 'name' => $name, 'script' => $row['script'], 'args' => $row['args'],
            'inst' => $row['instances'], 'em' => $row['exec_mode'], 'ar' => $row['autorestart'],
            'mmr' => $row['max_memory_restart'], 'cron' => $row['cron_restart'], 'inh' => $row['inherit_env'],
            'env' => $row['env_overrides_enc'], 'en' => $row['is_enabled'],
        ]);
        $id = (int) $pdo->lastInsertId();
        ActivityLog::record($userId, 'nodejs.worker.create', "Worker {$name} ditambahkan ke {$app['app_name']}");

        if ($redeploy) {
            NodeService::applyEnv($appId);
        }
        return $id;
    }

    /** @param array<string,mixed> $in */
    public static function update(int $appId, int $workerId, array $in, ?int $userId): void
    {
        $worker = self::find($appId, $workerId);
        if ($worker === null) {
            throw new InvalidArgumentException('Worker tidak ditemukan');
        }
        $name = trim((string) ($in['pm2_name'] ?? $worker['pm2_name']));
        if ($name !== $worker['pm2_name']) {
            self::assertPm2NameFree($name, $workerId);
        }
        $row = self::normalize($in);

        Database::app()->prepare(
            'UPDATE nodejs_app_workers
                SET pm2_name = :name, script = :script, args = :args, instances = :inst, exec_mode = :em,
                    autorestart = :ar, max_memory_restart = :mmr, cron_restart = :cron, inherit_env = :inh,
                    env_overrides_enc = :env, is_enabled = :en
              WHERE id = :id AND app_id = :app'
        )->execute([
            'name' => $name, 'script' => $row['script'], 'args' => $row['args'], 'inst' => $row['instances'],
            'em' => $row['exec_mode'], 'ar' => $row['autorestart'], 'mmr' => $row['max_memory_restart'],
            'cron' => $row['cron_restart'], 'inh' => $row['inherit_env'], 'env' => $row['env_overrides_enc'],
            'en' => $row['is_enabled'], 'id' => $workerId, 'app' => $appId,
        ]);
        ActivityLog::record($userId, 'nodejs.worker.update', "Worker {$name} diubah");

        // Renamed: the old PM2 process name is no longer in the file. No
        // adoption either - the old file still lists the old name, and
        // adopting it right before rewriting would resurrect it as a
        // second worker.
        $stale = $name !== $worker['pm2_name'] ? [(string) $worker['pm2_name']] : [];
        NodeService::applyEnv($appId, $stale, false);
    }

    public static function delete(int $appId, int $workerId, ?int $userId): void
    {
        $worker = self::find($appId, $workerId);
        if ($worker === null) {
            throw new InvalidArgumentException('Worker tidak ditemukan');
        }
        Database::app()->prepare('DELETE FROM nodejs_app_workers WHERE id = :id AND app_id = :app')
            ->execute(['id' => $workerId, 'app' => $appId]);
        ActivityLog::record($userId, 'nodejs.worker.delete', "Worker {$worker['pm2_name']} dihapus");

        // No adoption here: the old file still lists this worker, and
        // adopting it back right before rewriting would undo the delete.
        NodeService::applyEnv($appId, [(string) $worker['pm2_name']], false);
    }

    /**
     * Adopts apps[] entries that were added to ecosystem.config.cjs by hand
     * (anything that isn't the app itself or an already-known worker) into
     * nodejs_app_workers, so regenerating the file keeps them. Env values
     * identical to the app's own env are not stored as overrides - they're
     * inherited anyway.
     *
     * @return string[] names adopted
     */
    /**
     * Result of the last ecosystem.config.cjs read done by
     * adoptManualWorkers() - lets pages explain WHY nothing was imported
     * (syntax error in a hand-edited file) instead of "nothing to import".
     *
     * @var array{apps: array, repaired: bool, error: ?string}|null
     */
    public static ?array $lastEcosystemRead = null;

    /** Human-readable note about the last read, or null when the file was fine. */
    public static function lastEcosystemNote(): ?string
    {
        $r = self::$lastEcosystemRead;
        if ($r === null || $r['error'] === null) {
            return null;
        }
        if ($r['repaired']) {
            return "ecosystem.config.cjs berisi kesalahan sintaks ({$r['error']}) - kemungkinan koma hilang di antara entri apps[]. "
                . 'Isinya tetap terbaca dan entri tambahan diimpor; file akan ditulis ulang dengan benar oleh panel saat diterapkan.';
        }
        return "ecosystem.config.cjs tidak valid dan tidak bisa dibaca: {$r['error']}. Perbaiki file tersebut (atau tambahkan worker lewat form), "
            . 'lalu coba Import lagi. Saat panel menulis ulang file, salinan file lama disimpan sebagai ecosystem.config.cjs.invalid-<waktu>.';
    }

    public static function adoptManualWorkers(array $app, ?int $userId = null): array
    {
        if (!self::tableReady() || !Validator::appName((string) $app['app_name'])) {
            return [];
        }
        $read = nodejs_ecosystem_inspect((string) $app['app_name']);
        self::$lastEcosystemRead = $read;
        $entries = $read['apps'];
        if (count($entries) < 2) {
            return [];
        }

        $known = array_merge([(string) $app['pm2_name']], self::allPm2Names());
        $appEnv = EnvService::plainMapForApp((int) $app['id']);
        $appEnv['PORT'] = (string) $app['port'];
        $appEnv['NODE_ENV'] = (string) $app['node_env'];
        $projectPath = rtrim((string) $app['project_path'], '/');

        $adopted = [];
        foreach ($entries as $entry) {
            $name = is_string($entry['name'] ?? null) ? $entry['name'] : '';
            if ($name === '' || in_array($name, $known, true)) {
                continue;
            }
            $script = is_string($entry['script'] ?? null) ? $entry['script'] : '';
            if (str_starts_with($script, $projectPath . '/')) {
                $script = substr($script, strlen($projectPath) + 1);
            }
            $script = preg_replace('#^\./#', '', $script) ?? $script;

            $args = $entry['args'] ?? '';
            if (is_array($args)) {
                $args = implode(' ', array_map('strval', array_filter($args, 'is_scalar')));
            }
            // Python app: entries run .venv/bin/python with the real script
            // as the first argument - store them the way the panel builds
            // them (script = that first argument), see nodejs_python_entry().
            if (NodeService::isPython($app) && $script === '.venv/bin/python' && is_string($args) && trim($args) !== '') {
                $parts = explode(' ', trim($args), 2);
                $script = $parts[0];
                $args = $parts[1] ?? '';
            }
            // Bun app: entries run /usr/local/bin/bun with the arguments
            // (nodejs_bun_entry()) - stored as script = first argument.
            if (NodeService::runtimeOf($app) === 'bun' && $script === '/usr/local/bin/bun' && is_string($args) && trim($args) !== '') {
                $parts = explode(' ', trim($args), 2);
                $script = $parts[0];
                $args = $parts[1] ?? '';
            }
            $instances = $entry['instances'] ?? 1;
            $execMode = (string) ($entry['exec_mode'] ?? 'fork');
            $execMode = str_starts_with($execMode, 'cluster') ? 'cluster' : 'fork';
            $maxMem = is_scalar($entry['max_memory_restart'] ?? null) ? strtoupper((string) $entry['max_memory_restart']) : '';
            if (!Validator::maxMemoryRestart($maxMem)) {
                $maxMem = '512M';
            }
            $cron = is_string($entry['cron_restart'] ?? null) && Validator::cronSchedule($entry['cron_restart']) ? $entry['cron_restart'] : '';
            if (!is_string($args) || ($args !== '' && !self::validArgs($args))) {
                $args = '';
            }

            $env = is_array($entry['env'] ?? null) ? $entry['env'] : [];
            $overrides = [];
            foreach ($env as $k => $v) {
                if (!is_string($k) || !is_scalar($v) || ($k === 'NODE_ENV' && (string) $v === $appEnv['NODE_ENV'])) {
                    continue;
                }
                $v = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
                if (!array_key_exists($k, $appEnv) || $appEnv[$k] !== $v) {
                    $overrides[$k] = $v;
                }
            }

            try {
                self::create((int) $app['id'], [
                    'pm2_name' => $name,
                    'script' => $script,
                    'args' => $args,
                    'instances' => is_numeric($instances) && (int) $instances >= 1 ? min(32, (int) $instances) : 1,
                    'exec_mode' => $execMode,
                    'autorestart' => !array_key_exists('autorestart', $entry) || $entry['autorestart'] !== false,
                    'max_memory_restart' => $maxMem,
                    'cron_restart' => $cron,
                    'inherit_env' => true,
                    'env_overrides_map' => $overrides,
                    'is_enabled' => true,
                ], $userId, false);
                $adopted[] = $name;
                $known[] = $name;
            } catch (InvalidArgumentException|RuntimeException $e) {
                error_log("[nodejs-worker] entri ecosystem '{$name}' tidak bisa diadopsi: " . $e->getMessage());
            }
        }
        if ($adopted !== []) {
            ActivityLog::record($userId, 'nodejs.worker.adopt', 'Worker dari ecosystem.config.cjs diadopsi ke panel: ' . implode(', ', $adopted));
        }
        return $adopted;
    }
}
