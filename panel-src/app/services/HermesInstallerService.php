<?php
declare(strict_types=1);

/**
 * App Installer untuk Hermes Agent (Nous Research, AppCatalog slug 'hermes').
 * Seperti 9Router, hasilnya app biasa di menu Node.js Apps (PM2 + vhost
 * proxy 'streaming'), jadi Start/Stop/Logs/Env/Domain & SSL/Backup langsung
 * tersedia. Bedanya:
 *
 *  - Hermes itu Python - PM2 menjalankan launcher Node kecil
 *    (yuuka-hermes.cjs, ditulis panel-exec.sh hermes-install) yang
 *    menjalankan `hermes dashboard --host 127.0.0.1` + `hermes gateway run`.
 *  - Instalasinya (installer resmi: uv, Python terkelola, Node, ripgrep,
 *    ffmpeg, build UI) 3-10 menit - jauh di atas batas request panel - jadi
 *    berjalan di background lewat systemd-run. Selama itu launcher
 *    menyajikan halaman status di domainnya dan meneruskan install.log ke
 *    log PM2 (Node.js Apps > Logs).
 *  - Login memakai auth bawaan Hermes, bukan BasicAuth Nginx: pola reverse
 *    proxy resmi Hermes adalah bind 127.0.0.1 + HERMES_DASHBOARD_PUBLIC_URL
 *    (tanpa itu penjaga DNS-rebinding/CORS-nya menolak Host & Origin dari
 *    domain), dan public_url non-loopback otomatis menyalakan auth gate yang
 *    menolak start tanpa auth provider. BasicAuth Nginx di atasnya hanya
 *    akan membuat dua kali login.
 */
final class HermesInstallerService
{
    public const APP_SLUG = 'hermes';
    private const USERNAME_PATTERN = '/^[a-zA-Z0-9_.-]{3,64}$/';

    /**
     * Node.js Apps > Env variable (stored encrypted, injected by PM2) that
     * holds the 9Router API key - config.yaml only names it through
     * model.key_env, so the key itself never lands in Hermes' files.
     */
    public const NINEROUTER_KEY_ENV = 'NINEROUTER_API_KEY';
    // Same charset as RE_HERMES_MODEL in panel-exec.sh.
    private const MODEL_ID_PATTERN = '#^[A-Za-z0-9][A-Za-z0-9._:/@+-]{0,199}$#';
    // `hermes config set` turns these into bool/None/float instead of
    // keeping them as a model id string.
    private const COERCED_WORDS = ['true', 'false', 'yes', 'no', 'on', 'off', 'null', 'none', 'inf', 'infinity', 'nan'];

    /**
     * Hermes' OpenAI-compatible API server (gateway platform), configured
     * purely through these env vars of the app - see enableApi().
     */
    private const API_ENV_KEYS = ['API_SERVER_ENABLED', 'API_SERVER_KEY', 'API_SERVER_PORT', 'API_SERVER_HOST'];
    // Starts at Hermes' own default (8642); one port per Hermes app.
    private const API_PORT_FIRST = 8642;
    private const API_PORT_LAST = 8699;
    /** What /v1/models advertises for the default profile. */
    public const API_MODEL_NAME = 'hermes-agent';

    /**
     * @return array{app_id:int,app_name:string,domain:string,port:int,username:string,password:string}
     */
    public static function install(string $appName, string $domain, string $username, ?int $userId): array
    {
        $catalog = AppCatalog::get(self::APP_SLUG);
        if ($catalog === null) {
            throw new InvalidArgumentException('Aplikasi tidak dikenal');
        }

        $appName = trim($appName);
        $domain = strtolower(trim($domain));
        $username = trim($username);
        if (!Validator::appName($appName)) {
            throw new InvalidArgumentException('Nama aplikasi tidak valid (huruf, angka, - dan _ saja)');
        }
        if (!Validator::domain($domain)) {
            throw new InvalidArgumentException('Domain tidak valid');
        }
        if (!preg_match(self::USERNAME_PATTERN, $username)) {
            throw new InvalidArgumentException('Username dashboard tidak valid (3-64 karakter: huruf, angka, . _ -)');
        }

        AppInstallerService::assertNodeAppSlotFree($appName, $domain);
        $port = NodeService::findFreePort();
        if ($port === null) {
            throw new RuntimeException('Tidak ada port kosong di rentang 3000-3999 untuk aplikasi baru');
        }
        $password = self::randomPassword();

        /** @var callable[] $undo */
        $undo = [];

        try {
            $prep = Executor::run('hermes-install', [$appName, 'prepare'], null, 60);
            if (!$prep['ok']) {
                throw new RuntimeException('Gagal menyiapkan folder Hermes: ' . $prep['output']);
            }
            // Registered only after success - a failed prepare never
            // touched a folder that wasn't ours (it refuses non-empty ones).
            $undo[] = static function () use ($appName): void {
                try {
                    Executor::run('fs-remove-nodeapp', [$appName], null, 600);
                } catch (Throwable) {
                    // best-effort rollback only
                }
            };

            $cwd = "/home/nodeapps/apps/{$appName}";
            $env = [
                'HERMES_HOME' => "{$cwd}/data",
                // http, not https: the domain has no certificate yet, and a
                // https public URL served over plain http would break the
                // login cookie. Switched to https after SSL is enabled (see
                // the follow-up note shown after install).
                'HERMES_DASHBOARD_PUBLIC_URL' => "http://{$domain}",
                'HERMES_DASHBOARD_BASIC_AUTH_USERNAME' => $username,
                'HERMES_DASHBOARD_BASIC_AUTH_PASSWORD' => $password,
                // Stable signing secret - without it Hermes' login sessions
                // reset on every restart.
                'HERMES_DASHBOARD_BASIC_AUTH_SECRET' => bin2hex(random_bytes(32)),
            ];

            $nodeApp = NodeService::createApp(
                $appName,
                $domain,
                (string) $catalog['node_version'],
                $port,
                (string) $catalog['start_script'],
                null,
                1,
                'fork',
                true,
                false,
                // Only the Node launcher counts against this - the Hermes
                // processes are its children.
                '512M',
                'production',
                $env,
                $userId,
                'streaming'
            );
            $appId = (int) $nodeApp['id'];
            $undo[] = static function () use ($appId, $userId): void {
                try {
                    NodeService::deleteApp($appId, true, $userId);
                } catch (Throwable) {
                    // best-effort rollback only
                }
            };

            if (NodeService::countDomains($appId) === 0) {
                throw new RuntimeException("Gagal membuat konfigurasi Nginx untuk {$domain}");
            }

            Database::app()->prepare(
                'INSERT INTO installed_apps (website_id, nodejs_app_id, app_slug, app_version, created_by)
                 VALUES (NULL, :aid, :slug, :ver, :uid)'
            )->execute(['aid' => $appId, 'slug' => self::APP_SLUG, 'ver' => 'stable', 'uid' => $userId]);

            // Last on purpose: once the background job is running there is
            // no clean way to take it back, so everything that can still
            // fail synchronously has already succeeded.
            $start = Executor::run('hermes-install', [$appName, 'start'], null, 60);
            if (!$start['ok']) {
                throw new RuntimeException('Gagal memulai instalasi Hermes: ' . $start['output']);
            }

            ActivityLog::record(
                $userId,
                'app_installer.install',
                "Aplikasi {$catalog['name']} mulai diinstal ke {$domain} (app Node.js {$appName}, port {$port}, background)"
            );

            return [
                'app_id' => $appId,
                'app_name' => $appName,
                'domain' => $domain,
                'port' => $port,
                'username' => $username,
                'password' => $password,
            ];
        } catch (Throwable $e) {
            foreach (array_reverse($undo) as $undoStep) {
                $undoStep();
            }
            if ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) {
                throw $e;
            }
            throw new RuntimeException('Gagal menginstal Hermes: ' . $e->getMessage());
        }
    }

    /**
     * Re-runs the official installer in the background (it updates the
     * existing checkout to the latest stable release; config, sessions,
     * skills & memory under HERMES_HOME are kept), then the runner restarts
     * the PM2 app itself once done - this call returns immediately.
     */
    public static function update(int $nodeAppId, ?int $userId): void
    {
        $nodeApp = self::installedApp($nodeAppId);

        $result = Executor::run('hermes-install', [(string) $nodeApp['app_name'], 'update'], null, 60);
        if (!$result['ok']) {
            throw new RuntimeException('Gagal memulai update Hermes: ' . $result['output']);
        }
        ActivityLog::record($userId, 'app_installer.update', "Update Hermes ({$nodeApp['app_name']}) dimulai di background");
    }

    /**
     * Models from the given 9Router that Hermes can use as model.default,
     * fetched live with $apiKey (which also validates the key).
     *
     * @return list<string>
     */
    public static function nineRouterModels(int $nineRouterNodeAppId, string $apiKey): array
    {
        $router = NineRouterInstallerService::installedApp($nineRouterNodeAppId);
        $models = NineRouterInstallerService::listModels(NineRouterInstallerService::localBaseUrl($router), trim($apiKey));
        $usable = array_values(array_filter($models, static fn(string $id): bool =>
            preg_match(self::MODEL_ID_PATTERN, $id) === 1
            && preg_match('/[A-Za-z]/', $id) === 1
            && !is_numeric($id)
            && !in_array(strtolower($id), self::COERCED_WORDS, true)));
        if ($usable === []) {
            throw new RuntimeException('9Router belum menyediakan model yang bisa dipakai - hubungkan provider di dashboard 9Router dulu');
        }
        return $usable;
    }

    /**
     * Points Hermes' main model at a 9Router on this server: provider
     * `custom` with 9Router's loopback endpoint (written by Hermes' own CLI
     * through panel-exec.sh hermes-config), the key in the app's encrypted
     * env as NINEROUTER_KEY_ENV, then a PM2 redeploy so the dashboard and
     * gateway restart with both. An empty key is allowed for a 9Router that
     * doesn't require one.
     */
    public static function connectNineRouter(int $hermesNodeAppId, int $nineRouterNodeAppId, string $apiKey, string $model, ?int $userId): void
    {
        $hermes = self::installedApp($hermesNodeAppId);
        $router = NineRouterInstallerService::installedApp($nineRouterNodeAppId);
        $apiKey = trim($apiKey);
        $model = trim($model);

        // Re-fetched rather than trusting the list the form was built from:
        // proves the key still works and that the model really exists.
        if (!in_array($model, self::nineRouterModels($nineRouterNodeAppId, $apiKey), true)) {
            throw new InvalidArgumentException('Model tidak ada di daftar 9Router - muat ulang daftar model lalu pilih lagi');
        }
        $baseUrl = NineRouterInstallerService::localBaseUrl($router);

        // Config first: it's the step most likely to fail (install not
        // finished, CLI error) and nothing has changed yet if it does.
        $result = Executor::run(
            'hermes-config',
            [(string) $hermes['app_name'], 'custom', $baseUrl, $model, $apiKey !== '' ? self::NINEROUTER_KEY_ENV : '-'],
            null,
            120
        );
        if (!$result['ok']) {
            throw new RuntimeException('Gagal menulis config Hermes: ' . trim($result['output']));
        }

        if ($apiKey !== '') {
            EnvService::setVariable($hermesNodeAppId, self::NINEROUTER_KEY_ENV, $apiKey, true);
        } else {
            EnvService::deleteVariable($hermesNodeAppId, self::NINEROUTER_KEY_ENV);
        }
        try {
            NodeService::applyEnv($hermesNodeAppId);
        } catch (RuntimeException $e) {
            throw new RuntimeException(
                'Config Hermes sudah diarahkan ke 9Router, tapi app gagal dijalankan ulang: ' . $e->getMessage()
                . ' - terapkan ulang dari Node.js Apps > Env.'
            );
        }

        ActivityLog::record(
            $userId,
            'app_installer.hermes_9router',
            "Hermes ({$hermes['app_name']}) dihubungkan ke 9Router ({$router['app_name']}), model {$model}"
        );
    }

    /**
     * @return array{port:int,key:string,base_url:?string}|null null while the API is off;
     *         base_url null when the app has no domain to serve /v1/ on.
     */
    public static function apiStatus(int $hermesNodeAppId): ?array
    {
        $app = self::installedApp($hermesNodeAppId);
        $port = (int) ($app['api_proxy_port'] ?? 0);
        if (!Validator::port($port)) {
            return null;
        }
        $env = EnvService::listForApp($hermesNodeAppId);
        $baseUrl = null;
        foreach (NodeService::listDomains($hermesNodeAppId) as $row) {
            if ($row['domain'] === $app['domain'] || $baseUrl === null) {
                $baseUrl = ((int) $row['ssl_enabled'] === 1 ? 'https' : 'http') . '://' . $row['domain'] . '/v1';
            }
        }
        return ['port' => $port, 'key' => (string) ($env['API_SERVER_KEY']['value'] ?? ''), 'base_url' => $baseUrl];
    }

    /**
     * Turns on Hermes' OpenAI-compatible API server: a dedicated loopback
     * port (API_SERVER_HOST stays 127.0.0.1 - the only way in is Nginx),
     * a fresh key, /v1/ on every domain of the app proxied to that port,
     * then a PM2 redeploy so `hermes gateway run` starts the listener.
     * Clients (Cline, Open WebUI, ...) then use https://<domain>/v1.
     */
    public static function enableApi(int $hermesNodeAppId, ?int $userId): void
    {
        $app = self::installedApp($hermesNodeAppId);
        if (Validator::port((int) ($app['api_proxy_port'] ?? 0))) {
            throw new InvalidArgumentException('API Hermes ini sudah aktif');
        }
        if (NodeService::countDomains($hermesNodeAppId) === 0) {
            throw new InvalidArgumentException('App Hermes ini belum punya domain - tambahkan domain dulu di Node.js Apps > Domain');
        }
        $port = self::findFreeApiPort();

        EnvService::setVariable($hermesNodeAppId, 'API_SERVER_ENABLED', 'true', false);
        EnvService::setVariable($hermesNodeAppId, 'API_SERVER_KEY', self::randomApiKey(), true);
        EnvService::setVariable($hermesNodeAppId, 'API_SERVER_PORT', (string) $port, false);
        EnvService::setVariable($hermesNodeAppId, 'API_SERVER_HOST', '127.0.0.1', false);
        try {
            NodeService::setApiProxyPort($hermesNodeAppId, $port);
        } catch (RuntimeException $e) {
            self::deleteApiEnv($hermesNodeAppId);
            throw $e;
        }
        self::restartAfterApiChange($hermesNodeAppId);

        ActivityLog::record($userId, 'app_installer.hermes_api', "API Hermes ({$app['app_name']}) diaktifkan di /v1, port lokal {$port}");
    }

    /** New API_SERVER_KEY (the old one stops working once Hermes restarts). */
    public static function rotateApiKey(int $hermesNodeAppId, ?int $userId): void
    {
        $app = self::installedApp($hermesNodeAppId);
        if (!Validator::port((int) ($app['api_proxy_port'] ?? 0))) {
            throw new InvalidArgumentException('API Hermes ini belum aktif');
        }
        EnvService::setVariable($hermesNodeAppId, 'API_SERVER_KEY', self::randomApiKey(), true);
        self::restartAfterApiChange($hermesNodeAppId);

        ActivityLog::record($userId, 'app_installer.hermes_api', "API key Hermes ({$app['app_name']}) diganti");
    }

    /** Removes /v1/ from the vhosts first (nothing reaches the API anymore), then the env + restart. */
    public static function disableApi(int $hermesNodeAppId, ?int $userId): void
    {
        $app = self::installedApp($hermesNodeAppId);
        NodeService::setApiProxyPort($hermesNodeAppId, null);
        self::deleteApiEnv($hermesNodeAppId);
        self::restartAfterApiChange($hermesNodeAppId);

        ActivityLog::record($userId, 'app_installer.hermes_api', "API Hermes ({$app['app_name']}) dinonaktifkan");
    }

    /** First port in the API range no app uses (as its own port or API port) and nothing listens on. */
    private static function findFreeApiPort(): int
    {
        $used = [];
        foreach (Database::app()->query('SELECT port, api_proxy_port FROM nodejs_apps')->fetchAll() as $row) {
            $used[(int) $row['port']] = true;
            if ($row['api_proxy_port'] !== null) {
                $used[(int) $row['api_proxy_port']] = true;
            }
        }
        for ($port = self::API_PORT_FIRST; $port <= self::API_PORT_LAST; $port++) {
            if (isset($used[$port])) {
                continue;
            }
            $check = Executor::run('port-check', [(string) $port], null, 10);
            if ($check['ok'] && trim($check['output']) === 'free') {
                return $port;
            }
        }
        throw new RuntimeException('Tidak ada port kosong untuk API Hermes (' . self::API_PORT_FIRST . '-' . self::API_PORT_LAST . ')');
    }

    private static function deleteApiEnv(int $hermesNodeAppId): void
    {
        foreach (self::API_ENV_KEYS as $key) {
            EnvService::deleteVariable($hermesNodeAppId, $key);
        }
    }

    private static function restartAfterApiChange(int $hermesNodeAppId): void
    {
        try {
            NodeService::applyEnv($hermesNodeAppId);
        } catch (RuntimeException $e) {
            throw new RuntimeException(
                'Pengaturan API sudah disimpan, tapi Hermes gagal dijalankan ulang: ' . $e->getMessage()
                . ' - terapkan ulang dari Node.js Apps > Env.'
            );
        }
    }

    /** 48 hex chars behind a recognisable prefix - well above Hermes' 16-char minimum. */
    private static function randomApiKey(): string
    {
        return 'hk_' . bin2hex(random_bytes(24));
    }

    /** The Node.js app row of a Hermes installed through the App Installer. */
    private static function installedApp(int $nodeAppId): array
    {
        $stmt = Database::app()->prepare('SELECT id FROM installed_apps WHERE nodejs_app_id = :id AND app_slug = :slug');
        $stmt->execute(['id' => $nodeAppId, 'slug' => self::APP_SLUG]);
        if ($stmt->fetchColumn() === false) {
            throw new InvalidArgumentException('Instalasi Hermes tidak ditemukan');
        }
        $nodeApp = NodeService::find($nodeAppId);
        if ($nodeApp === null) {
            throw new InvalidArgumentException('Aplikasi Node.js tidak ditemukan');
        }
        return $nodeApp;
    }

    /** 20 chars, letters+digits only - easy to copy, no shell/URL-special characters. */
    private static function randomPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < 20; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }
}
