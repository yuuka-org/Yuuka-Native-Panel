<?php
declare(strict_types=1);

final class NodeService
{
    private const ALLOWED_NODE_VERSIONS = ['18', '20', '22'];
    private const ALLOWED_EXEC_MODES = ['fork', 'cluster'];
    /** See nginx_build_nodejs_proxy_config() - 'streaming' is what App Installer's 9Router uses. */
    private const ALLOWED_PROXY_PROFILES = ['default', 'streaming'];

    /**
     * Versi Node.js yang BENAR-BENAR terpasang (settings `node_installed_versions`,
     * disinkronkan oleh yp/halaman Sistem). Server yang belum pernah menyinkronkan
     * (diinstal sebelum fitur kelola-versi) jatuh ke 18/20/22 - semuanya dulu
     * dipasang installer lama.
     * @return string[]
     */
    public static function allowedNodeVersions(): array
    {
        $csv = SettingsService::get('node_installed_versions');
        $installed = array_values(array_filter(
            array_map('trim', explode(',', $csv)),
            static fn (string $v): bool => in_array($v, RuntimeService::NODE_CATALOG, true)
        ));
        return $installed !== [] ? $installed : self::ALLOWED_NODE_VERSIONS;
    }

    /**
     * Versi Python (uv) yang terpasang - settings `python_installed_versions`
     * (disinkronkan yp/halaman Sistem). Kosong = Python belum bisa dipakai.
     * @return string[]
     */
    public static function allowedPythonVersions(): array
    {
        return array_values(array_filter(
            array_map('trim', explode(',', SettingsService::get('python_installed_versions'))),
            static fn (string $v): bool => in_array($v, RuntimeService::PYTHON_CATALOG, true)
        ));
    }

    /**
     * Runtime aplikasi (kolom nodejs_apps.runtime) => label. Semua memakai
     * mesin yang sama (PM2 di bawah nodeapps, proxy Nginx, domain/SSL, env,
     * worker, log, git); bedanya di cara proses dijalankan & disiapkan.
     */
    public const RUNTIMES = ['node' => 'Node.js', 'python' => 'Python', 'go' => 'Go', 'bun' => 'Bun'];

    /** Halaman daftar tiap runtime (tab di Website). */
    public const RUNTIME_PAGES = ['node' => '/nodejs', 'python' => '/python', 'go' => '/golang', 'bun' => '/bun'];

    public static function runtimeOf(array $app): string
    {
        $runtime = (string) ($app['runtime'] ?? 'node');
        return isset(self::RUNTIMES[$runtime]) ? $runtime : 'node';
    }

    /** Python app (runtime "python") - same PM2/Nginx machinery, own .venv. */
    public static function isPython(array $app): bool
    {
        return self::runtimeOf($app) === 'python';
    }

    public static function listUrl(array $app): string
    {
        return self::RUNTIME_PAGES[self::runtimeOf($app)];
    }

    /**
     * Versi Go / Bun sistem (Sistem > Tools) dari settings `go_version` /
     * `bun_version` (disinkronkan yp & halaman Sistem). '' = belum terpasang.
     */
    public static function toolVersion(string $runtime): string
    {
        if (!in_array($runtime, ['go', 'bun'], true)) {
            return '';
        }
        $v = trim(SettingsService::get("{$runtime}_version"));
        return preg_match('/^[0-9][0-9.]*$/D', $v) ? $v : '';
    }

    /** "Python 3.13" / "Go 1.27.5" / "Node.js 22" - label singkat untuk daftar & log. */
    public static function runtimeLabel(array $app): string
    {
        return match (self::runtimeOf($app)) {
            'python' => 'py' . (string) ($app['python_version'] ?? ''),
            'go' => 'go',
            'bun' => 'bun',
            default => 'v' . (string) ($app['node_version'] ?? ''),
        };
    }

    /** 5th pm2-deploy argument: Python version, "go" / "bun", '' for Node.js apps. */
    private static function runtimeArg(array $app): string
    {
        return match (self::runtimeOf($app)) {
            'python' => (string) ($app['python_version'] ?? ''),
            'go' => 'go',
            'bun' => 'bun',
            default => '',
        };
    }

    /**
     * Go apps are (re)built on every deploy, so the app's own build command
     * is always passed (else the default `go build -o <binary> .` runs).
     */
    private static function deployBuildCommand(array $app, ?string $buildCommand): ?string
    {
        if ($buildCommand === null && self::runtimeOf($app) === 'go') {
            return ($app['build_command'] ?? '') !== '' ? (string) $app['build_command'] : null;
        }
        return $buildCommand;
    }

    /**
     * Deploy sinkron (menunggu selesai) atau di background (unit systemd,
     * langsung kembali; hasil lewat deployStatus()). Background hanya dipakai
     * alur UI yang build-nya bisa lama - installer/worker tetap sinkron.
     *
     * @param string[] $extraDelete
     * @return array{ok:bool,output:string}
     */
    private static function runDeploy(bool $background, string $pm2Name, string $ecosystem, string $nodeVersion, ?string $buildCommand, array $extraDelete, string $runtimeArg): array
    {
        if ($background) {
            $result = nodejs_pm2_deploy_start($pm2Name, $ecosystem, $nodeVersion, $buildCommand, $extraDelete, $runtimeArg);
            if ($result['ok']) {
                self::$deployingCache = null;
                $_SESSION['deploy_watch'][$pm2Name] = time();
            }
            return $result;
        }
        return nodejs_pm2_deploy($pm2Name, $ecosystem, $nodeVersion, $buildCommand, $extraDelete, $runtimeArg);
    }

    /** @var string[]|null */
    private static ?array $deployingCache = null;

    /** @return string[] pm2 names with a background deploy running now (cached per request) */
    public static function deployingNames(): array
    {
        return self::$deployingCache ??= nodejs_pm2_deploy_running();
    }

    /** Lupakan cache deployingNames() - untuk loop yang menunggu deploy selesai. */
    public static function refreshDeploying(): void
    {
        self::$deployingCache = null;
    }

    public static function isDeploying(array $app): bool
    {
        return in_array((string) $app['pm2_name'], self::deployingNames(), true);
    }

    /** @return array{state:string,exit:?int,started:string,finished:string,log:string} */
    public static function deployStatus(array $app, int $lines = 200): array
    {
        return nodejs_pm2_deploy_status((string) $app['pm2_name'], $lines);
    }

    /**
     * Apps whose background deploy this browser session started and has not
     * seen the final result of yet (see partials/deploy_progress.php).
     * @return string[]
     */
    public static function watchedDeploys(): array
    {
        return array_keys($_SESSION['deploy_watch'] ?? []);
    }

    public static function unwatchDeploy(string $pm2Name): void
    {
        unset($_SESSION['deploy_watch'][$pm2Name]);
    }

    /** Validasi start command per runtime, pesan error bila tidak valid ('' = valid). */
    private static function startCommandError(string $runtime, string $startCommand): string
    {
        return match ($runtime) {
            'python' => Validator::pythonStartCommand($startCommand) ? ''
                : 'Start command Python tidak valid (contoh: app.py atau -m uvicorn main:app --port $PORT)',
            'go' => Validator::goStartCommand($startCommand) ? ''
                : 'Start command Go tidak valid (contoh: bin/app atau bin/app --port $PORT)',
            'bun' => Validator::bunStartCommand($startCommand) ? ''
                : 'Start command Bun tidak valid (contoh: index.ts atau run start)',
            default => Validator::relativeScriptPath($startCommand) ? '' : 'Start command tidak valid',
        };
    }

    /** Runtime belum bisa dipakai ('' = siap). */
    private static function runtimeMissingError(string $runtime, string $pythonVersion): string
    {
        return match ($runtime) {
            'python' => in_array($pythonVersion, self::allowedPythonVersions(), true) ? ''
                : 'Versi Python belum terpasang - tambahkan di Sistem > Python',
            'go', 'bun' => self::toolVersion($runtime) !== '' ? ''
                : self::RUNTIMES[$runtime] . ' belum terpasang - pasang di Sistem > Tools',
            default => '',
        };
    }

    /** @return array<int,array<string,mixed>> panel-registered apps */
    public static function listRegisteredApps(): array
    {
        return Database::app()->query('SELECT * FROM nodejs_apps ORDER BY app_name')->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::app()->prepare('SELECT * FROM nodejs_apps WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public static function findByPm2Name(string $pm2Name): ?array
    {
        $stmt = Database::app()->prepare('SELECT * FROM nodejs_apps WHERE pm2_name = :n');
        $stmt->execute(['n' => $pm2Name]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Merges the panel's registered apps (metadata) with the live PM2
     * process list (runtime truth). Apps present in PM2 but not in the
     * database are returned separately as "unmanaged".
     *
     * @return array{managed: array<int,array<string,mixed>>, unmanaged: array<int,array<string,mixed>>}
     */
    public static function combinedStatus(): array
    {
        $registered = self::listRegisteredApps();
        $pm2Map = nodejs_pm2_status_map();

        $managed = [];
        $seenPm2Names = [];
        foreach ($registered as $app) {
            $runtime = $pm2Map[$app['pm2_name']] ?? null;
            $seenPm2Names[] = $app['pm2_name'];
            $managed[] = [
                'meta' => $app,
                'runtime' => $runtime,
                'status' => $runtime['status'] ?? 'unknown',
            ];
        }

        // Workers belong to their app (Worker tab), never "unmanaged".
        $seenPm2Names = array_merge($seenPm2Names, NodeWorkerService::allPm2Names());

        $unmanaged = [];
        foreach ($pm2Map as $name => $proc) {
            // "<app>__zd" = proses cadangan deploy tanpa jeda yang sedang berjalan.
            if (!in_array($name, $seenPm2Names, true) && !self::isZdBridgeName((string) $name)) {
                $unmanaged[] = $proc;
            }
        }

        return ['managed' => $managed, 'unmanaged' => $unmanaged];
    }

    public static function isPortAvailable(int $port, ?int $excludeAppId = null): bool
    {
        if (!Validator::port($port)) {
            return false;
        }

        $pdo = Database::app();
        // Port cadangan zero-downtime dan port API juga milik app tertentu.
        $sql = 'SELECT COUNT(*) FROM nodejs_apps WHERE (port = :port OR zd_port = :port2 OR api_proxy_port = :port3)';
        $params = ['port' => $port, 'port2' => $port, 'port3' => $port];
        if ($excludeAppId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $excludeAppId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ((int) $stmt->fetchColumn() > 0) {
            return false;
        }

        $check = Executor::run('port-check', [(string) $port], null, 10);
        return $check['ok'] && trim($check['output']) === 'free';
    }

    public static function findFreePort(int $rangeStart = 3000, int $rangeEnd = 3999): ?int
    {
        for ($port = $rangeStart; $port <= $rangeEnd; $port++) {
            if (self::isPortAvailable($port)) {
                return $port;
            }
        }
        return null;
    }

    /**
     * @param array<string,string> $env
     */
    public static function createApp(
        string $appName,
        string $domain,
        string $nodeVersion,
        int $port,
        string $startCommand,
        ?string $buildCommand,
        int $instances,
        string $execMode,
        bool $autorestart,
        bool $watch,
        string $maxMemoryRestart,
        string $nodeEnv,
        array $env,
        ?int $userId,
        string $proxyProfile = 'default',
        ?string $gitRepoUrl = null,
        ?string $gitBranch = null,
        string $runtime = 'node',
        string $pythonVersion = '',
        bool $background = false
    ): array {
        if (!isset(self::RUNTIMES[$runtime])) {
            throw new InvalidArgumentException('Runtime tidak dikenal');
        }
        $isNode = $runtime === 'node';
        if ($runtime !== 'python') {
            $pythonVersion = '';
        }
        if (!$isNode) {
            // Python / Go / Bun: no Node.js version, one PM2 process (fork).
            // The start command is arguments for .venv/bin/python, the Go
            // binary + its arguments, or arguments for bun.
            $missing = self::runtimeMissingError($runtime, $pythonVersion);
            if ($missing !== '') {
                throw new InvalidArgumentException($missing);
            }
            $nodeVersion = '';
            $execMode = 'fork';
            $instances = 1;
        }
        $startError = self::startCommandError($runtime, $startCommand);
        if (!Validator::appName($appName)) {
            throw new InvalidArgumentException('Nama aplikasi tidak valid (huruf, angka, - dan _ saja)');
        }
        if (self::isZdBridgeName($appName)) {
            throw new InvalidArgumentException('Nama aplikasi tidak boleh berakhiran "' . self::ZD_SUFFIX . '" (dipakai proses cadangan deploy tanpa jeda)');
        }
        if ($domain !== '' && !Validator::domain($domain)) {
            throw new InvalidArgumentException('Domain tidak valid');
        }
        if ($isNode && !in_array($nodeVersion, self::allowedNodeVersions(), true)) {
            throw new InvalidArgumentException('Versi Node.js tidak didukung');
        }
        if (!in_array($execMode, self::ALLOWED_EXEC_MODES, true)) {
            throw new InvalidArgumentException('exec_mode tidak valid');
        }
        if (!Validator::port($port)) {
            throw new InvalidArgumentException('Port harus di antara 1024-65535');
        }
        if ($startError !== '') {
            throw new InvalidArgumentException($startError);
        }
        if ($buildCommand !== null && $buildCommand !== '' && !Validator::buildCommand($buildCommand)) {
            throw new InvalidArgumentException('Build command mengandung karakter tidak diizinkan');
        }
        if (!Validator::maxMemoryRestart($maxMemoryRestart)) {
            throw new InvalidArgumentException('Max Memory Restart tidak valid (contoh: 512M, 1G, 150K)');
        }
        if ($instances < 1 || $instances > 32) {
            throw new InvalidArgumentException('Instances harus 1-32');
        }
        if (!in_array($proxyProfile, self::ALLOWED_PROXY_PROFILES, true)) {
            throw new InvalidArgumentException('Profil proxy tidak valid');
        }
        if (!self::isPortAvailable($port)) {
            throw new InvalidArgumentException("Port {$port} sudah digunakan aplikasi lain");
        }
        if ($gitRepoUrl !== null && $gitRepoUrl !== '' && !Validator::gitUrl($gitRepoUrl)) {
            throw new InvalidArgumentException('URL repository Git tidak valid (harus https://...)');
        }
        if ($gitBranch !== null && $gitBranch !== '' && !Validator::gitBranch($gitBranch)) {
            throw new InvalidArgumentException('Nama branch tidak valid');
        }

        $pdo = Database::app();
        $pm2Name = $appName;

        $dup = $pdo->prepare('SELECT COUNT(*) FROM nodejs_apps WHERE pm2_name = :n');
        $dup->execute(['n' => $pm2Name]);
        if ((int) $dup->fetchColumn() > 0) {
            throw new InvalidArgumentException('Nama aplikasi (PM2 process name) sudah digunakan');
        }

        $cwd = "/home/nodeapps/apps/{$appName}";
        $env['PORT'] = (string) $port;

        $ecosystem = nodejs_build_ecosystem_config(
            $pm2Name, $cwd, $startCommand, $instances, $execMode,
            $autorestart, $watch, $maxMemoryRestart, $nodeEnv, $env, [], $runtime
        );

        // Build command is intentionally NOT run here, even though it's
        // already saved below - $cwd is a brand-new, empty directory at
        // this point (files are uploaded/deployed AFTER the app is
        // registered, via File Manager or git), so e.g. "npm run build"
        // would just fail on a missing package.json and abort the whole
        // app registration. It first actually runs on the next explicit
        // redeploy (see updateApp()), by which point real project files
        // are expected to exist.
        // Deploy dari Git (opsional): repo di-clone LEBIH DULU ke folder app
        // supaya PM2 langsung menjalankan kode asli, bukan placeholder.
        $cloned = false;
        if ($gitRepoUrl !== null && $gitRepoUrl !== '') {
            $clone = Executor::run('git-clone-nodeapp', [$appName, $gitRepoUrl, (string) $gitBranch], null, 900);
            if (!$clone['ok']) {
                throw new RuntimeException('Gagal clone repository Git: ' . $clone['output']);
            }
            $cloned = true;
        }

        // Python/Go/Bun: a freshly cloned repo already has its code, so its
        // build command runs right away (Go would otherwise try the default
        // `go build .`, which fails for e.g. ./cmd/server layouts).
        $runtimeArg = self::runtimeArg(['runtime' => $runtime, 'python_version' => $pythonVersion]);
        $firstBuild = $cloned && !$isNode && $buildCommand !== null && $buildCommand !== '' ? $buildCommand : null;
        // Background: only *scheduling* can fail here - a build that fails
        // later leaves the app registered with its deploy log, so it can be
        // fixed and redeployed instead of starting over.
        $deploy = self::runDeploy($background, $pm2Name, $ecosystem, $nodeVersion, $firstBuild, [], $runtimeArg);
        if (!$deploy['ok']) {
            if ($cloned) {
                Executor::run('fs-remove-nodeapp', [$appName], null, 600);
            }
            throw new RuntimeException(($background ? 'Gagal memulai deploy: ' : 'Gagal menjalankan aplikasi via PM2: ') . $deploy['output']);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO nodejs_apps
                (app_name, pm2_name, domain, project_path, runtime, node_version, python_version, port, start_command, build_command,
                 instances, exec_mode, autorestart, watch, max_memory_restart, node_env, proxy_profile, is_managed, created_by)
             VALUES
                (:app_name, :pm2_name, :domain, :project_path, :runtime, :node_version, :python_version, :port, :start_command, :build_command,
                 :instances, :exec_mode, :autorestart, :watch, :max_mem, :node_env, :proxy_profile, 1, :uid)'
        );
        $stmt->execute([
            'app_name' => $appName, 'pm2_name' => $pm2Name, 'domain' => $domain ?: null,
            'project_path' => $cwd, 'runtime' => $runtime, 'node_version' => $nodeVersion,
            'python_version' => $runtime === 'python' ? $pythonVersion : null, 'port' => $port,
            'start_command' => $startCommand, 'build_command' => $buildCommand ?: null,
            'instances' => $instances, 'exec_mode' => $execMode, 'autorestart' => $autorestart ? 1 : 0,
            'watch' => $watch ? 1 : 0, 'max_mem' => $maxMemoryRestart, 'node_env' => $nodeEnv,
            'proxy_profile' => $proxyProfile, 'uid' => $userId,
        ]);
        $id = (int) $pdo->lastInsertId();

        foreach ($env as $key => $value) {
            if ($key === 'PORT') {
                continue;
            }
            EnvService::setVariable($id, $key, $value, str_contains(strtolower($key), 'secret') || str_contains(strtolower($key), 'password') || str_contains(strtolower($key), 'key'));
        }

        if ($domain !== '') {
            $siteName = "node-{$domain}";
            $config = nginx_build_nodejs_proxy_config($domain, $port, false, $proxyProfile);
            $write = nginx_write_config($siteName, $config);
            if ($write['ok']) {
                nginx_enable_site($siteName);
                $pdo->prepare('INSERT INTO domains (domain, type, nodejs_app_id) VALUES (:d, "nodejs", :id)')
                    ->execute(['d' => $domain, 'id' => $id]);
            }
        }

        $label = $runtime === 'python' ? "Python {$pythonVersion}" : self::RUNTIMES[$runtime];
        ActivityLog::record($userId, 'nodejs.create', "Aplikasi {$label} dibuat: {$appName} (port {$port})" . ($background ? ', deploy di background' : ''));

        return self::find($id);
    }

    /**
     * Edits an existing app's runtime config (everything createApp() takes
     * except app_name/domain/port, which stay fixed for the app's
     * lifetime) and redeploys it via PM2 - the only way to change
     * start/build command, NODE_ENV, instances, exec_mode, autorestart,
     * watch, max_memory_restart, or node_version after creation. Existing
     * env vars are preserved (edited separately via EnvService).
     */
    public static function updateApp(
        int $id,
        string $nodeVersion,
        string $startCommand,
        ?string $buildCommand,
        int $instances,
        string $execMode,
        bool $autorestart,
        bool $watch,
        string $maxMemoryRestart,
        string $nodeEnv,
        ?int $userId,
        string $pythonVersion = '',
        bool $background = false
    ): array {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        if (self::isDeploying($app)) {
            throw new InvalidArgumentException('Deploy sebelumnya masih berjalan - tunggu sampai selesai');
        }
        $runtime = self::runtimeOf($app);
        $isPython = $runtime === 'python';
        if ($runtime !== 'node') {
            $missing = self::runtimeMissingError($runtime, $pythonVersion);
            if ($missing !== '') {
                throw new InvalidArgumentException($missing);
            }
            $nodeVersion = '';
            $execMode = 'fork';
            $instances = 1;
        } elseif (!in_array($nodeVersion, self::allowedNodeVersions(), true)) {
            throw new InvalidArgumentException('Versi Node.js tidak didukung');
        }
        if (!in_array($execMode, self::ALLOWED_EXEC_MODES, true)) {
            throw new InvalidArgumentException('exec_mode tidak valid');
        }
        $startError = self::startCommandError($runtime, $startCommand);
        if ($startError !== '') {
            throw new InvalidArgumentException($startError);
        }
        if ($buildCommand !== null && $buildCommand !== '' && !Validator::buildCommand($buildCommand)) {
            throw new InvalidArgumentException('Build command mengandung karakter tidak diizinkan');
        }
        if (!Validator::maxMemoryRestart($maxMemoryRestart)) {
            throw new InvalidArgumentException('Max Memory Restart tidak valid (contoh: 512M, 1G, 150K)');
        }
        if ($instances < 1 || $instances > 32) {
            throw new InvalidArgumentException('Instances harus 1-32');
        }

        $pdo = Database::app();
        $stmt = $pdo->prepare(
            'UPDATE nodejs_apps SET node_version = :nv, python_version = :pv, start_command = :sc, build_command = :bc,
                instances = :inst, exec_mode = :em, autorestart = :ar, watch = :w,
                max_memory_restart = :mmr, node_env = :ne, updated_at = NOW()
             WHERE id = :id'
        );
        $stmt->execute([
            'nv' => $nodeVersion, 'pv' => $isPython ? $pythonVersion : null, 'sc' => $startCommand, 'bc' => $buildCommand ?: null,
            'inst' => $instances, 'em' => $execMode, 'ar' => $autorestart ? 1 : 0,
            'w' => $watch ? 1 : 0, 'mmr' => $maxMemoryRestart, 'ne' => $nodeEnv, 'id' => $id,
        ]);

        NodeWorkerService::adoptManualWorkers($app, $userId);
        $updated = self::find($id) ?? $app;
        $deploy = self::runDeploy(
            $background, $app['pm2_name'], self::buildEcosystem($updated), $nodeVersion, $buildCommand,
            NodeWorkerService::disabledPm2Names($id), self::runtimeArg($updated)
        );
        if (!$deploy['ok']) {
            throw new RuntimeException(($background ? 'Konfigurasi tersimpan, tapi deploy gagal dimulai: ' : 'Gagal menerapkan konfigurasi: ') . $deploy['output']);
        }

        ActivityLog::record($userId, 'nodejs.update', "Konfigurasi aplikasi diubah & di-redeploy" . ($background ? ' (background)' : '') . ": {$app['app_name']}");

        return self::find($id);
    }

    /** @return array<int,array<string,mixed>> every domain (primary + extra) pointed at this app */
    public static function listDomains(int $appId): array
    {
        $stmt = Database::app()->prepare('SELECT * FROM domains WHERE nodejs_app_id = :id ORDER BY domain');
        $stmt->execute(['id' => $appId]);
        return $stmt->fetchAll();
    }

    public static function countDomains(int $appId): int
    {
        $stmt = Database::app()->prepare('SELECT COUNT(*) FROM domains WHERE nodejs_app_id = :id');
        $stmt->execute(['id' => $appId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Adds an additional domain pointing at the app's already-running port
     * - a separate Nginx site file per domain (mirrors how the app's
     * original/primary domain was wired in createApp()), all proxying to
     * the SAME PM2 process/port. The first domain ever added to a
     * domain-less app also becomes its "primary" domain (nodejs_apps.domain,
     * shown in the main table).
     */
    public static function addDomain(int $appId, string $domain, ?int $userId): void
    {
        $app = self::find($appId);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        if (!Validator::domain($domain)) {
            throw new InvalidArgumentException('Domain tidak valid');
        }

        $pdo = Database::app();
        $dup = $pdo->prepare('SELECT COUNT(*) FROM domains WHERE domain = :d');
        $dup->execute(['d' => $domain]);
        if ((int) $dup->fetchColumn() > 0) {
            throw new InvalidArgumentException("Domain {$domain} sudah dipakai website/aplikasi lain");
        }

        $siteName = "node-{$domain}";
        $config = nginx_build_nodejs_proxy_config($domain, (int) $app['port'], false, self::proxyProfileOf($app), self::apiProxyPortOf($app), self::zdUpstreamOf($app));
        $write = nginx_write_config($siteName, $config);
        if (!$write['ok']) {
            throw new RuntimeException('Gagal menulis konfigurasi Nginx: ' . $write['output']);
        }
        $enable = nginx_enable_site($siteName);
        if (!$enable['ok']) {
            throw new RuntimeException('Gagal mengaktifkan situs Nginx: ' . $enable['output']);
        }

        $pdo->prepare('INSERT INTO domains (domain, type, nodejs_app_id) VALUES (:d, "nodejs", :id)')
            ->execute(['d' => $domain, 'id' => $appId]);

        if ($app['domain'] === null || $app['domain'] === '') {
            $pdo->prepare('UPDATE nodejs_apps SET domain = :d WHERE id = :id')->execute(['d' => $domain, 'id' => $appId]);
        }

        ActivityLog::record($userId, 'nodejs.domain_add', "Domain ditambahkan ke {$app['app_name']}: {$domain}");
    }

    public static function removeDomain(int $appId, string $domain, ?int $userId): void
    {
        $app = self::find($appId);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }

        $pdo = Database::app();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM domains WHERE domain = :d AND nodejs_app_id = :id');
        $stmt->execute(['d' => $domain, 'id' => $appId]);
        if ((int) $stmt->fetchColumn() === 0) {
            throw new InvalidArgumentException('Domain ini bukan milik aplikasi ini');
        }

        nginx_delete_site("node-{$domain}");
        $pdo->prepare('DELETE FROM domains WHERE domain = :d AND nodejs_app_id = :id')->execute(['d' => $domain, 'id' => $appId]);

        if ($app['domain'] === $domain) {
            $remaining = $pdo->prepare('SELECT domain FROM domains WHERE nodejs_app_id = :id ORDER BY domain LIMIT 1');
            $remaining->execute(['id' => $appId]);
            $next = $remaining->fetchColumn();
            $pdo->prepare('UPDATE nodejs_apps SET domain = :d WHERE id = :id')
                ->execute(['d' => $next !== false ? $next : null, 'id' => $appId]);
        }

        ActivityLog::record($userId, 'nodejs.domain_remove', "Domain dihapus dari {$app['app_name']}: {$domain}");
    }

    /**
     * Applies (or removes) the 443 server block for ONE Node.js app
     * domain - called by SSLService AFTER certbot has already issued/
     * removed the cert files on disk, mirroring
     * NginxService::applySslForDomain() for PHP sites. Never touches
     * `domains.ssl_enabled` itself - SSLService only flips that after
     * this succeeds.
     */
    public static function applySslForDomain(string $domain, bool $sslEnabled): void
    {
        $stmt = Database::app()->prepare('SELECT * FROM domains WHERE domain = :d AND type = "nodejs"');
        $stmt->execute(['d' => $domain]);
        $domainRow = $stmt->fetch();
        if ($domainRow === null || empty($domainRow['nodejs_app_id'])) {
            throw new InvalidArgumentException('Domain aplikasi Node.js tidak ditemukan');
        }

        $app = self::find((int) $domainRow['nodejs_app_id']);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }

        $siteName = "node-{$domain}";
        $config = nginx_build_nodejs_proxy_config($domain, (int) $app['port'], $sslEnabled, self::proxyProfileOf($app), self::apiProxyPortOf($app), self::zdUpstreamOf($app));
        $write = nginx_write_config($siteName, $config);
        if (!$write['ok']) {
            throw new RuntimeException('Konfigurasi Nginx tidak valid: ' . $write['output']);
        }
        $enable = nginx_enable_site($siteName);
        if (!$enable['ok']) {
            throw new RuntimeException('Gagal mengaktifkan situs: ' . $enable['output']);
        }
    }

    /**
     * Falls back to 'default' for a row read before migration 2026101900
     * added the column (or any unexpected value) - never lets an unknown
     * string reach the Nginx config builder.
     *
     * @param array<string,mixed> $app
     */
    private static function proxyProfileOf(array $app): string
    {
        $profile = (string) ($app['proxy_profile'] ?? 'default');
        return in_array($profile, self::ALLOWED_PROXY_PROFILES, true) ? $profile : 'default';
    }

    /**
     * nodejs_apps.api_proxy_port (migration 2026102800), null when unset,
     * missing (row read before the migration) or not a valid port.
     *
     * @param array<string,mixed> $app
     */
    private static function apiProxyPortOf(array $app): ?int
    {
        $port = (int) ($app['api_proxy_port'] ?? 0);
        return Validator::port($port) ? $port : null;
    }

    /**
     * Sets (or clears, with null) the second local port Nginx proxies at
     * /v1/ on every domain of this app, then rewrites those vhosts. Each
     * write is nginx -t checked by panel-exec.sh; if one fails, the DB
     * value and the vhosts already rewritten are put back as they were.
     */
    public static function setApiProxyPort(int $appId, ?int $port): void
    {
        $app = self::find($appId);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        if ($port !== null && !Validator::port($port)) {
            throw new InvalidArgumentException('Port API tidak valid');
        }
        $previous = self::apiProxyPortOf($app);

        $pdo = Database::app();
        $pdo->prepare('UPDATE nodejs_apps SET api_proxy_port = :p WHERE id = :id')->execute(['p' => $port, 'id' => $appId]);
        try {
            self::rewriteDomainVhosts($appId);
        } catch (RuntimeException $e) {
            $pdo->prepare('UPDATE nodejs_apps SET api_proxy_port = :p WHERE id = :id')->execute(['p' => $previous, 'id' => $appId]);
            try {
                self::rewriteDomainVhosts($appId);
            } catch (RuntimeException) {
                // the original error below is the one worth showing
            }
            throw $e;
        }
    }

    /** Regenerates the vhost of every domain of the app from its current DB row (SSL state per domain). */
    private static function rewriteDomainVhosts(int $appId): void
    {
        $app = self::find($appId);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        foreach (self::listDomains($appId) as $domainRow) {
            $domain = (string) $domainRow['domain'];
            $siteName = "node-{$domain}";
            $config = nginx_build_nodejs_proxy_config(
                $domain, (int) $app['port'], (bool) $domainRow['ssl_enabled'], self::proxyProfileOf($app), self::apiProxyPortOf($app),
                self::zdUpstreamOf($app)
            );
            $write = nginx_write_config($siteName, $config);
            if (!$write['ok']) {
                throw new RuntimeException("Konfigurasi Nginx untuk {$domain} tidak valid: " . $write['output']);
            }
            $enable = nginx_enable_site($siteName);
            if (!$enable['ok']) {
                throw new RuntimeException("Gagal memuat ulang Nginx untuk {$domain}: " . $enable['output']);
            }
        }
    }

    /**
     * Redeploys the app via PM2 with its current env vars (EnvService) -
     * PM2 only reads env at start, so this is what makes an env change
     * take effect. Restarts the app. Uses the app's own Node.js version,
     * same as createApp()/updateApp().
     */
    /**
     * @param string[] $stalePm2Names worker names that just disappeared from
     *                                the DB (deleted/renamed) - removed from PM2 too.
     * @param bool $adoptManual adopt hand-added ecosystem entries first (see
     *                          NodeWorkerService::adoptManualWorkers()).
     */
    public static function applyEnv(int $id, array $stalePm2Names = [], bool $adoptManual = true, bool $background = false): void
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        if ($background && self::isDeploying($app)) {
            throw new InvalidArgumentException('Deploy sebelumnya masih berjalan - tunggu sampai selesai');
        }
        if ($adoptManual) {
            NodeWorkerService::adoptManualWorkers($app);
        }
        $result = self::runDeploy(
            $background, $app['pm2_name'], self::buildEcosystem($app), (string) $app['node_version'], self::deployBuildCommand($app, null),
            array_merge($stalePm2Names, NodeWorkerService::disabledPm2Names($id)), self::runtimeArg($app)
        );
        if (!$result['ok']) {
            throw new RuntimeException(($background ? 'Gagal memulai deploy: ' : 'Gagal menerapkan environment variable: ') . $result['output']);
        }
    }

    /**
     * The ONE place an existing app's ecosystem.config.cjs content is built:
     * the app's own process from its nodejs_apps row + env vars
     * (EnvService), followed by every enabled worker (NodeWorkerService),
     * each inheriting that same env. Always regenerated from the database.
     */
    public const ZD_SUFFIX = '__zd';
    private const ZD_PORT_FIRST = 38000;
    private const ZD_PORT_LAST = 38999;

    public static function isZdBridgeName(string $pm2Name): bool
    {
        return str_ends_with($pm2Name, self::ZD_SUFFIX);
    }

    /** Port cadangan deploy tanpa jeda, null kalau tidak aktif. */
    public static function zdPortOf(array $app): ?int
    {
        $port = (int) ($app['zd_port'] ?? 0);
        return !empty($app['zero_downtime']) && Validator::port($port) && $port !== (int) $app['port'] ? $port : null;
    }

    /** Nama upstream Nginx untuk vhost app ini, null = proxy langsung ke port app. */
    private static function zdUpstreamOf(array $app): ?string
    {
        return self::zdPortOf($app) !== null ? nginx_zd_upstream_name((string) $app['pm2_name']) : null;
    }

    private static function isZdBridgeRunning(array $app): bool
    {
        return array_key_exists($app['pm2_name'] . self::ZD_SUFFIX, nodejs_pm2_status_map());
    }

    /** Port pertama di rentang cadangan yang tidak dipakai app mana pun dan tidak sedang listen. */
    private static function findFreeZdPort(): int
    {
        for ($port = self::ZD_PORT_FIRST; $port <= self::ZD_PORT_LAST; $port++) {
            if (self::isPortAvailable($port)) {
                return $port;
            }
        }
        throw new RuntimeException('Tidak ada port cadangan kosong (' . self::ZD_PORT_FIRST . '-' . self::ZD_PORT_LAST . ')');
    }

    /**
     * Deploy tanpa jeda on/off. Aktif: upstream Nginx dibuat lebih dulu
     * (panel-exec nginx-zd-upstream, menunjuk port app), baru vhost semua
     * domain + wildcard ditulis ulang memakainya. Nonaktif: kebalikannya.
     * Tidak me-restart aplikasi; berlaku mulai deploy berikutnya.
     */
    public static function setZeroDowntime(int $id, bool $enabled, ?int $userId): void
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        if (self::isDeploying($app)) {
            throw new InvalidArgumentException('Deploy aplikasi ini masih berjalan - tunggu sampai selesai');
        }
        if ($enabled === (self::zdPortOf($app) !== null)) {
            return;
        }
        $pdo = Database::app();
        $pm2Name = (string) $app['pm2_name'];
        if ($enabled) {
            $zdPort = self::findFreeZdPort();
            $up = Executor::run('nginx-zd-upstream', [$pm2Name, (string) $app['port']], null, 60);
            if (!$up['ok']) {
                throw new RuntimeException('Gagal membuat upstream Nginx: ' . $up['output']);
            }
            $pdo->prepare('UPDATE nodejs_apps SET zero_downtime = 1, zd_port = :p WHERE id = :id')->execute(['p' => $zdPort, 'id' => $id]);
            try {
                self::rewriteAllVhosts($id);
            } catch (RuntimeException $e) {
                $pdo->prepare('UPDATE nodejs_apps SET zero_downtime = 0, zd_port = NULL WHERE id = :id')->execute(['id' => $id]);
                try {
                    self::rewriteAllVhosts($id);
                } catch (RuntimeException) {
                    // pesan error aslinya yang ditampilkan
                }
                Executor::run('nginx-zd-upstream', [$pm2Name, 'delete'], null, 60);
                throw $e;
            }
            ActivityLog::record($userId, 'nodejs.zero_downtime', "Deploy tanpa jeda diaktifkan untuk {$app['app_name']} (port cadangan {$zdPort})");
            return;
        }

        if (self::isZdBridgeRunning($app)) {
            throw new InvalidArgumentException('Proses cadangan dari deploy sebelumnya masih melayani - deploy ulang aplikasi dulu sampai berhasil');
        }
        $pdo->prepare('UPDATE nodejs_apps SET zero_downtime = 0, zd_port = NULL WHERE id = :id')->execute(['id' => $id]);
        try {
            self::rewriteAllVhosts($id);
        } catch (RuntimeException $e) {
            $pdo->prepare('UPDATE nodejs_apps SET zero_downtime = 1, zd_port = :p WHERE id = :id')->execute(['p' => $app['zd_port'], 'id' => $id]);
            throw $e;
        }
        $del = Executor::run('nginx-zd-upstream', [$pm2Name, 'delete'], null, 60);
        if (!$del['ok']) {
            throw new RuntimeException('Vhost sudah kembali ke port app, tapi upstream gagal dihapus: ' . $del['output']);
        }
        ActivityLog::record($userId, 'nodejs.zero_downtime', "Deploy tanpa jeda dinonaktifkan untuk {$app['app_name']}");
    }

    /** Semua vhost app: domain + slot wildcard (kalau aktif). */
    private static function rewriteAllVhosts(int $appId): void
    {
        self::rewriteDomainVhosts($appId);
        $app = self::find($appId);
        if ($app !== null && !empty($app['wildcard_enabled']) && Validator::port((int) $app['wildcard_port'])) {
            $siteName = "wildcard-node-{$app['app_name']}";
            $write = nginx_write_config($siteName, nginx_build_nodejs_wildcard_proxy_config((int) $app['port'], (int) $app['wildcard_port'], self::zdUpstreamOf($app)));
            if (!$write['ok']) {
                throw new RuntimeException('Konfigurasi Nginx wildcard tidak valid: ' . $write['output']);
            }
            $enable = nginx_enable_site($siteName);
            if (!$enable['ok']) {
                throw new RuntimeException('Gagal memuat ulang Nginx (wildcard): ' . $enable['output']);
            }
        }
    }

    public static function buildEcosystem(array $app): string
    {
        $env = EnvService::plainMapForApp((int) $app['id']);
        $env['PORT'] = (string) $app['port'];
        return nodejs_build_ecosystem_config(
            $app['pm2_name'], $app['project_path'], $app['start_command'],
            (int) $app['instances'], $app['exec_mode'], (bool) $app['autorestart'],
            (bool) $app['watch'], $app['max_memory_restart'], $app['node_env'], $env,
            NodeWorkerService::ecosystemEntries($app, $env, (string) $app['node_env']),
            self::runtimeOf($app),
            self::zdPortOf($app)
        );
    }

    public static function controlApp(int $id, string $action, ?int $userId): void
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }

        $run = static fn (string $name): array => match ($action) {
            'start' => nodejs_pm2_start($name),
            'stop' => nodejs_pm2_stop($name),
            'restart' => nodejs_pm2_restart($name),
            'reload' => nodejs_pm2_reload($name),
            'reset' => nodejs_pm2_reset($name),
            default => throw new InvalidArgumentException('Aksi tidak dikenal'),
        };

        // Not registered in PM2 at all (PM2 daemon restarted without a saved
        // list, a failed earlier deploy, ...): `pm2 start <name>` would
        // treat the name as a script path ("Script not found:
        // /home/nodeapps/<name>"). Deploy from the database instead - it
        // writes ecosystem.config.cjs and registers the app + its workers
        // with the app's own Node.js version.
        $registered = in_array($action, ['start', 'restart', 'reload', 'stop'], true) ? nodejs_pm2_status_map() : null;
        if ($action === 'stop' && $registered !== null && !isset($registered[$app['pm2_name']])) {
            // Nothing running under that name - already stopped.
            return;
        }
        if ($registered !== null && $action !== 'stop') {
            if (!isset($registered[$app['pm2_name']])) {
                try {
                    self::applyEnv($id);
                } catch (RuntimeException $e) {
                    throw new RuntimeException(
                        "Gagal {$action} aplikasi: proses belum terdaftar di PM2 dan deploy ulang gagal - "
                        . preg_replace('/^Gagal menerapkan environment variable: /', '', $e->getMessage())
                    );
                }
                ActivityLog::record($userId, "nodejs.{$action}", "Aplikasi {$app['app_name']}: {$action} (didaftarkan ulang ke PM2)");
                return;
            }
        }

        $result = $run($app['pm2_name']);
        if (!$result['ok']) {
            throw new RuntimeException("Gagal {$action} aplikasi: " . $result['output']);
        }

        // Workers follow their app. A worker that isn't registered in PM2
        // yet (added while the app was stopped) only appears after the next
        // Terapkan & Restart - its failure here must not fail the app's own action.
        $failed = [];
        foreach (NodeWorkerService::enabledPm2Names($id) as $workerName) {
            if (!$run($workerName)['ok']) {
                $failed[] = $workerName;
            }
        }
        if ($failed !== []) {
            flash('warning', "Aksi {$action} gagal untuk worker: " . implode(', ', $failed) . ' - klik Terapkan & Restart di tab Worker.');
        }

        ActivityLog::record($userId, "nodejs.{$action}", "Aplikasi {$app['app_name']}: {$action}");
    }

    /**
     * Cloudflare for SaaS "Custom Hostnames" - see
     * NginxService::wildcardSlots()/findFreeWildcardPort() for the
     * cross-table (websites + nodejs_apps) port allocation this shares.
     * More than one site total may hold a slot now, each on its own
     * dedicated port - see migration 2026072901.
     */
    public static function enableWildcard(int $id, ?int $userId): void
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        if ((bool) $app['wildcard_enabled']) {
            return;
        }

        $port = NginxService::findFreeWildcardPort();
        if ($port === null) {
            throw new RuntimeException('Tidak ada port kosong tersedia untuk slot wildcard baru.');
        }

        $siteName = "wildcard-node-{$app['app_name']}";
        $config = nginx_build_nodejs_wildcard_proxy_config((int) $app['port'], $port, self::zdUpstreamOf($app));
        $write = nginx_write_config($siteName, $config);
        if (!$write['ok']) {
            throw new RuntimeException('Konfigurasi Nginx tidak valid: ' . $write['output']);
        }
        $enable = nginx_enable_site($siteName);
        if (!$enable['ok']) {
            throw new RuntimeException('Gagal mengaktifkan situs wildcard: ' . $enable['output']);
        }

        Database::app()->prepare('UPDATE nodejs_apps SET wildcard_enabled = 1, wildcard_port = :p WHERE id = :id')
            ->execute(['p' => $port, 'id' => $id]);
        ActivityLog::record($userId, 'nodejs.wildcard_enable', "Wildcard hostname diaktifkan untuk {$app['app_name']} (port {$port})");
    }

    public static function disableWildcard(int $id, ?int $userId): void
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }

        nginx_delete_site("wildcard-node-{$app['app_name']}");
        Database::app()->prepare('UPDATE nodejs_apps SET wildcard_enabled = 0, wildcard_port = NULL WHERE id = :id')->execute(['id' => $id]);
        ActivityLog::record($userId, 'nodejs.wildcard_disable', "Wildcard hostname dinonaktifkan untuk {$app['app_name']}");
    }

    /** @return array{is_git:bool,branch?:string,commit?:string,message?:string,date?:string,remote?:string}|null */
    public static function gitStatus(int $id): ?array
    {
        $app = self::find($id);
        if ($app === null) {
            return null;
        }
        $result = Executor::run('git-status-nodeapp', [$app['app_name']], null, 15);
        if (!$result['ok']) {
            return ['is_git' => false];
        }
        $status = ['is_git' => false];
        foreach (explode("\0", $result['output']) as $record) {
            if ($record === '' || !str_contains($record, "\t")) {
                continue;
            }
            [$key, $value] = explode("\t", $record, 2);
            $status[$key] = $key === 'is_git' ? ($value === 'yes') : $value;
        }
        return $status;
    }

    /**
     * Fast-forward-only git pull in the app's folder. When the pull brought
     * in new commits, the app is redeployed the same way as "Terapkan &
     * Restart": its build command (npm install / npm run build, ...) runs
     * with the app's own Node.js version, then the app and its workers are
     * re-registered in PM2 - so the new code is live without a manual
     * Restart. An app the operator stopped stays stopped.
     *
     * @param string $source manual | webhook - dicatat di riwayat deploy
     * @return array{is_git:bool,changed:bool,restart:string,commit?:string,...}
     *   restart: 'restarted' | 'deploying' (background) | 'unchanged' (nothing new pulled) | 'stopped'
     */
    public static function gitPull(int $id, ?int $userId, bool $background = false, string $source = 'manual'): array
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        if (self::isDeploying($app)) {
            throw new InvalidArgumentException('Deploy sebelumnya masih berjalan - tunggu sampai selesai');
        }
        $beforeStatus = self::gitStatus($id) ?? [];
        $before = $beforeStatus['commit'] ?? null;
        $result = Executor::run('git-pull-nodeapp', [$app['app_name']], null, 600);
        if (!$result['ok']) {
            DeployService::record('nodejs', $id, $source, (string) ($beforeStatus['branch'] ?? ''), (string) $before, (string) $before, 'failed', 'Git pull gagal: ' . $result['output'], $userId);
            throw new RuntimeException('Gagal git pull: ' . $result['output']);
        }
        $status = self::gitStatus($id) ?? ['is_git' => false];
        $changed = ($status['commit'] ?? null) !== $before;

        $restart = 'unchanged';
        if ($changed) {
            try {
                $restart = self::redeployAfterGitChange($app, $userId, $background);
            } catch (RuntimeException $e) {
                DeployService::record('nodejs', $id, $source, (string) ($status['branch'] ?? ''), (string) $before, (string) ($status['commit'] ?? ''), 'failed', $e->getMessage(), $userId);
                ActivityLog::record($userId, 'nodejs.git_pull', "Git pull untuk {$app['app_name']} ({$before} -> " . ($status['commit'] ?? '?') . '), restart gagal');
                throw new RuntimeException('Git pull berhasil, tapi ' . $e->getMessage());
            }
            DeployService::record('nodejs', $id, $source, (string) ($status['branch'] ?? ''), (string) $before, (string) ($status['commit'] ?? ''), DeployService::statusForRestart($restart), '', $userId);
        }

        $detail = $changed ? "{$before} -> " . ($status['commit'] ?? '?') . ", {$restart}" : 'tidak ada perubahan';
        ActivityLog::record($userId, 'nodejs.git_pull', "Git pull untuk {$app['app_name']} ({$detail})");
        return $status + ['changed' => $changed, 'restart' => $restart];
    }

    /**
     * Setelah isi folder berubah karena git (pull / rollback): build ulang
     * dan daftarkan ulang app + worker di PM2, kecuali app sedang di-Stop.
     *
     * @return string 'restarted' | 'deploying' | 'stopped'
     * @throws RuntimeException build/restart gagal (dimulai)
     */
    public static function redeployAfterGitChange(array $app, ?int $userId, bool $background): string
    {
        $proc = nodejs_pm2_status_map()[$app['pm2_name']] ?? null;
        if ($proc !== null && ($proc['status'] ?? '') === 'stopped') {
            return 'stopped';
        }
        NodeWorkerService::adoptManualWorkers($app, $userId);
        $current = self::find((int) $app['id']) ?? $app;
        $deploy = self::runDeploy(
            $background, $current['pm2_name'], self::buildEcosystem($current), (string) $current['node_version'],
            $current['build_command'] ?: null, NodeWorkerService::disabledPm2Names((int) $app['id']),
            self::runtimeArg($current)
        );
        if (!$deploy['ok']) {
            throw new RuntimeException('build/restart gagal' . ($background ? ' dimulai' : '') . ': ' . $deploy['output']);
        }
        return $background ? 'deploying' : 'restarted';
    }

    /** @return array<int,array{date:string,count:int}> kosong-isi nol bila app belum punya domain */
    public static function trafficDaily(int $id, int $days = 30): array
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        if (empty($app['domain'])) {
            return TrafficService::zeros($days);
        }
        return TrafficService::daily((string) $app['domain'], $days);
    }

    public static function deleteApp(int $id, bool $deleteFiles, ?int $userId): void
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }

        if (self::isDeploying($app)) {
            throw new InvalidArgumentException('Deploy aplikasi ini masih berjalan - tunggu sampai selesai sebelum menghapus');
        }
        nodejs_pm2_delete($app['pm2_name']);
        if (self::isZdBridgeRunning($app)) {
            nodejs_pm2_delete($app['pm2_name'] . self::ZD_SUFFIX);
        }
        foreach (NodeWorkerService::listForApp($id) as $worker) {
            nodejs_pm2_delete((string) $worker['pm2_name']);
        }

        // Loop every domain, not just the "primary" one on nodejs_apps -
        // addDomain() lets an app own several, each as its own Nginx site.
        foreach (self::listDomains($id) as $d) {
            nginx_delete_site("node-{$d['domain']}");
        }
        if ($app['wildcard_enabled']) {
            nginx_delete_site("wildcard-node-{$app['app_name']}");
        }
        if (!empty($app['zero_downtime'])) {
            Executor::run('nginx-zd-upstream', [(string) $app['pm2_name'], 'delete'], null, 60);
        }

        if ($deleteFiles) {
            Executor::run('fs-remove-nodeapp', [$app['app_name']], null, 600);
        }

        $pdo = Database::app();
        $pdo->prepare('DELETE FROM domains WHERE nodejs_app_id = :id')->execute(['id' => $id]);
        $pdo->prepare('DELETE FROM nodejs_apps WHERE id = :id')->execute(['id' => $id]);
        WebhookService::deleteForTarget('nodejs', $id);
        DeployService::deleteForTarget('nodejs', $id);

        ActivityLog::record($userId, 'nodejs.delete', "Aplikasi dihapus: {$app['app_name']} (files_removed=" . ($deleteFiles ? 'yes' : 'no') . ')');
    }

    public static function clearLogs(int $id): void
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        nodejs_pm2_flush($app['pm2_name']);
    }

    public static function getLogs(int $id, int $lines = 150): string
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        $result = nodejs_pm2_logs($app['pm2_name'], $lines);
        return $result['output'];
    }

    /** Current live log file size - the SSE stream's starting offset. */
    public static function currentLogOffset(int $id): int
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        return nodejs_pm2_logs_size($app['pm2_name']);
    }

    /** @return array{offset:int, content:string} */
    public static function tailLogs(int $id, int $sinceOffset): array
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        return nodejs_pm2_logs_tail($app['pm2_name'], $sinceOffset);
    }

    /**
     * Previous runs' log files (each start/restart/reload/deploy gets its
     * own, see rotate_pm2_log() in panel-exec.sh) - newest first.
     * @return array<int, array{file:string, label:string}>
     */
    public static function listLogArchives(int $id): array
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        $files = nodejs_pm2_logs_list($app['pm2_name']);
        $prefixLen = strlen($app['pm2_name']);
        $out = [];
        foreach ($files as $file) {
            $ts = substr($file, $prefixLen, 17); // YYYYMMDDHHMMSSmmm
            $label = $file;
            if (strlen($ts) === 17) {
                $label = sprintf(
                    '%s-%s-%s %s:%s:%s.%s',
                    substr($ts, 0, 4), substr($ts, 4, 2), substr($ts, 6, 2),
                    substr($ts, 8, 2), substr($ts, 10, 2), substr($ts, 12, 2), substr($ts, 14, 3)
                );
            }
            $out[] = ['file' => $file, 'label' => $label];
        }
        return $out;
    }

    public static function getArchivedLog(int $id, string $file, int $lines = 1000): string
    {
        $app = self::find($id);
        if ($app === null) {
            throw new InvalidArgumentException('Aplikasi tidak ditemukan');
        }
        $result = nodejs_pm2_logs_read_archive($app['pm2_name'], $file, $lines);
        if (!$result['ok']) {
            throw new InvalidArgumentException('File log tidak ditemukan atau tidak valid');
        }
        return $result['output'];
    }

    /**
     * Registers a Node.js process that is already running in PM2 but not
     * yet tracked by the panel database ("Import to Panel"). Never
     * modifies the running PM2 process itself.
     */
    public static function importUnmanaged(string $pm2Name, ?int $userId): array
    {
        $proc = null;
        foreach (nodejs_pm2_jlist() as $p) {
            if ($p['name'] === $pm2Name) {
                $proc = $p;
                break;
            }
        }
        if ($proc === null || self::isZdBridgeName($pm2Name)) {
            throw new InvalidArgumentException('Proses PM2 tidak ditemukan');
        }

        $pdo = Database::app();
        $dup = $pdo->prepare('SELECT COUNT(*) FROM nodejs_apps WHERE pm2_name = :n');
        $dup->execute(['n' => $pm2Name]);
        if ((int) $dup->fetchColumn() > 0) {
            throw new InvalidArgumentException('Aplikasi ini sudah terdaftar di panel');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO nodejs_apps (app_name, pm2_name, project_path, node_version, port, start_command, instances, exec_mode, is_managed, created_by)
             VALUES (:app_name, :pm2_name, :cwd, :node_version, 0, :script, :instances, :exec_mode, 1, :uid)'
        );
        $stmt->execute([
            'app_name' => $pm2Name,
            'pm2_name' => $pm2Name,
            'cwd' => $proc['cwd'] ?? '/home/nodeapps/apps',
            'node_version' => 'unknown',
            'script' => basename((string) ($proc['script_path'] ?? 'server.js')),
            'instances' => $proc['instances'] ?? 1,
            'exec_mode' => in_array($proc['exec_mode'] ?? 'fork', self::ALLOWED_EXEC_MODES, true) ? $proc['exec_mode'] : 'fork',
            'uid' => $userId,
        ]);
        $id = (int) $pdo->lastInsertId();

        ActivityLog::record($userId, 'nodejs.import', "Aplikasi PM2 tidak dikelola diimpor ke panel: {$pm2Name}");

        return self::find($id);
    }
}
