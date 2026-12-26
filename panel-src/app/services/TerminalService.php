<?php
declare(strict_types=1);

/**
 * Terminal di panel (ttyd + bwrap, lihat modules/terminal.sh).
 *
 * - url(): URL iframe ttyd. Tiga argumen ?arg= diteruskan ttyd ke shell di
 *   sandbox: folder awal, user panel, hostname - dipakai rcfile
 *   /etc/yuuka-panel/terminal/bashrc untuk prompt "<user>@<host>" (bukan
 *   panelterm@localhost). Nilainya disaring lagi di rcfile.
 * - syncRuntimeMap(): menulis peta folder project -> versi PHP / Node.js
 *   (/etc/yuuka-panel/terminal/runtime.map) supaya `php` dan `node` di
 *   Terminal mengikuti versi yang diset di website / aplikasi itu. Website
 *   dan aplikasi Node.js yang saling terkait (domain sama, atau folder yang
 *   satu berada di dalam yang lain) mendapat kedua versinya.
 */
final class TerminalService
{
    public const WWW_BASE = '/var/www';
    public const NODEAPPS_BASE = '/home/nodeapps/apps';

    private const PATH_RE = '#^/[A-Za-z0-9._@+/-]{1,255}$#';

    public static function url(string $cwd): string
    {
        $user = Auth::user();
        $args = [
            $cwd,
            self::clean((string) ($user['username'] ?? '')),
            self::hostname(),
        ];
        return '/terminal/?' . implode('&', array_map(
            static fn (string $v): string => 'arg=' . rawurlencode($v),
            $args
        ));
    }

    /** Hostname server; kalau masih "localhost", pakai domain panel. */
    public static function hostname(): string
    {
        $host = strtolower((string) gethostname());
        if (in_array($host, ['', 'localhost', 'localhost.localdomain'], true)) {
            $panelHost = (string) parse_url((string) Config::get('APP_URL', ''), PHP_URL_HOST);
            if ($panelHost === '') {
                $panelHost = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')) ?? '';
            }
            if ($panelHost !== '') {
                $host = strtolower($panelHost);
            }
        }
        return self::clean($host) ?: 'server';
    }

    private static function clean(string $v): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $v), 0, 64);
    }

    /**
     * @return array<string, array{php:string, node:string}> path => versi
     */
    public static function buildRuntimeMap(): array
    {
        $sites = [];
        foreach (NginxService::listWebsites() as $site) {
            $dir = self::WWW_BASE . '/' . NginxService::siteDirName($site);
            if (!self::validPath($dir)) {
                continue;
            }
            $sites[] = [
                'dir' => $dir,
                'domain' => strtolower((string) $site['domain']),
                'php' => self::phpVersion((string) $site['php_version']),
            ];
        }

        $apps = [];
        foreach (NodeService::listRegisteredApps() as $app) {
            $dir = rtrim((string) $app['project_path'], '/');
            if (!self::validPath($dir)) {
                continue;
            }
            $apps[] = [
                'dir' => $dir,
                'domain' => strtolower((string) ($app['domain'] ?? '')),
                'node' => self::nodeVersion((string) $app['node_version']),
            ];
        }

        $map = [];
        $put = static function (string $dir, string $php, string $node) use (&$map): void {
            $cur = $map[$dir] ?? ['php' => '', 'node' => ''];
            $map[$dir] = [
                'php' => $cur['php'] !== '' ? $cur['php'] : $php,
                'node' => $cur['node'] !== '' ? $cur['node'] : $node,
            ];
        };

        foreach ($sites as $s) {
            $node = '';
            foreach ($apps as $a) {
                if (self::linked($s['domain'], $s['dir'], $a['domain'], $a['dir']) && $a['node'] !== '') {
                    $node = $a['node'];
                    break;
                }
            }
            $put($s['dir'], $s['php'], $node);
        }
        foreach ($apps as $a) {
            $php = '';
            foreach ($sites as $s) {
                if (self::linked($s['domain'], $s['dir'], $a['domain'], $a['dir']) && $s['php'] !== '') {
                    $php = $s['php'];
                    break;
                }
            }
            $put($a['dir'], $php, $a['node']);
        }

        ksort($map);
        return array_filter($map, static fn (array $v): bool => $v['php'] !== '' || $v['node'] !== '');
    }

    /**
     * Tulis peta ke server hanya kalau isinya berubah sejak sinkron terakhir.
     * Gagal diam-diam: Terminal tetap jalan, hanya memakai versi default.
     */
    public static function syncRuntimeMap(): void
    {
        try {
            $lines = '';
            foreach (self::buildRuntimeMap() as $dir => $v) {
                $lines .= $dir . "\t" . $v['php'] . "\t" . $v['node'] . "\n";
            }
            $hash = hash('sha256', $lines);
            $cache = APP_PATH . '/storage/terminal-runtime.hash';
            if (is_file($cache) && trim((string) @file_get_contents($cache)) === $hash) {
                return;
            }
            $result = Executor::run('terminal-runtime-map', [], $lines, 15);
            if ($result['ok']) {
                @file_put_contents($cache, $hash, LOCK_EX);
            }
        } catch (Throwable $e) {
            // abaikan
        }
    }

    private static function linked(string $siteDomain, string $siteDir, string $appDomain, string $appDir): bool
    {
        if ($appDomain !== '' && $appDomain === $siteDomain) {
            return true;
        }
        return str_starts_with($appDir . '/', $siteDir . '/') || str_starts_with($siteDir . '/', $appDir . '/');
    }

    private static function validPath(string $dir): bool
    {
        if (!preg_match(self::PATH_RE, $dir) || preg_match('#/\.{1,2}(/|$)#', $dir)) {
            return false;
        }
        return str_starts_with($dir, self::WWW_BASE . '/') || str_starts_with($dir, self::NODEAPPS_BASE . '/');
    }

    private static function phpVersion(string $v): string
    {
        return preg_match('/^\d{1,2}\.\d{1,2}$/D', $v) ? $v : '';
    }

    private static function nodeVersion(string $v): string
    {
        $v = ltrim($v, 'vV');
        $v = explode('.', $v)[0];
        return preg_match('/^\d{1,3}$/D', $v) ? $v : '';
    }
}
