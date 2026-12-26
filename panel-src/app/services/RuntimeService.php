<?php
declare(strict_types=1);

/**
 * Kelola runtime server dari panel (Sistem > PHP, Node.js, Tools): tambah /
 * update versi PHP & Node.js, ganti versi default, pasang tool (Composer,
 * WP-CLI). Pekerjaan berat (apt / nvm / unduhan) berjalan di background lewat
 * panel-exec.sh 'runtime-task' -> 'yp php|node|tool ...'; kelas ini hanya
 * membaca status (cepat) dan memicu tugas.
 */
final class RuntimeService
{
    /** Katalog versi Node.js (major) yang didukung - cermin NODE_VERSIONS di modules/nodejs.sh. */
    public const NODE_CATALOG = ['18', '20', '22', '24'];

    /** Katalog versi Python (major.minor, lewat uv) - cermin PYTHON_VERSIONS di modules/python.sh. */
    public const PYTHON_CATALOG = ['3.10', '3.11', '3.12', '3.13', '3.14', '3.15'];

    /** Tool opsional: kunci => label. Cermin TOOLS_CATALOG di modules/tools.sh. */
    public const TOOLS = [
        'composer' => 'Composer',
        'wp-cli' => 'WP-CLI',
        'go' => 'Go',
        'bun' => 'Bun',
    ];

    /**
     * @return array{php_installed:string[],php_default:string,php_versions:array<string,string>,node_installed:string[],node_default:string,node_versions:array<string,string>,tools:array<string,string>}
     */
    public static function status(): array
    {
        $out = [
            'php_installed' => [], 'php_default' => '', 'php_versions' => [],
            'node_installed' => [], 'node_default' => '', 'node_versions' => [],
            'tools' => [],
            'python_installed' => [], 'python_versions' => [], 'uv' => '',
        ];
        $result = Executor::run('runtime-status', [], null, 20);
        if (!$result['ok']) {
            return $out;
        }
        foreach (explode("\n", $result['output']) as $line) {
            $parts = explode(':', trim($line), 3);
            $key = $parts[0];
            if ($key === 'php_installed' || $key === 'node_installed' || $key === 'python_installed') {
                $out[$key] = array_values(array_filter(explode(',', $parts[1] ?? '')));
            } elseif ($key === 'php_default' || $key === 'node_default') {
                $out[$key] = $parts[1] ?? '';
            } elseif ($key === 'php_v' && count($parts) === 3) {
                $out['php_versions'][$parts[1]] = $parts[2];
            } elseif ($key === 'node_v' && count($parts) === 3) {
                $out['node_versions'][$parts[1]] = $parts[2];
            } elseif ($key === 'python_v' && count($parts) === 3) {
                $out['python_versions'][$parts[1]] = $parts[2];
            } elseif ($key === 'uv') {
                $out['uv'] = $parts[1] ?? '';
            } elseif ($key === 'tool' && count($parts) === 3) {
                $out['tools'][$parts[1]] = $parts[2];
            }
        }
        return $out;
    }

    /**
     * Menyamakan tabel settings (dibaca PhpService/NodeService - pool panel tidak
     * boleh membaca /etc/php atau nvm langsung) dengan kondisi server sebenarnya.
     * Murah: hanya menulis bila ada yang berubah.
     */
    public static function syncSettings(array $status): void
    {
        if (empty($status['php_installed']) && empty($status['node_installed'])) {
            return; // pembacaan status gagal - jangan menimpa dengan kosong
        }
        $pairs = [
            'php_installed_versions' => implode(',', $status['php_installed']),
            'php_default_version' => $status['php_default'],
            'node_installed_versions' => implode(',', $status['node_installed']),
            'node_default_version' => $status['node_default'],
            'python_installed_versions' => implode(',', $status['python_installed'] ?? []),
        ];
        foreach ($pairs as $key => $value) {
            if ($value !== '' && SettingsService::get($key) !== $value) {
                SettingsService::set($key, $value);
            }
        }
        // Go/Bun (Sistem > Tools): kosong = sudah dihapus, ikut disimpan.
        foreach (['go' => 'go_version', 'bun' => 'bun_version'] as $tool => $key) {
            $value = (string) ($status['tools'][$tool] ?? '');
            if (preg_match('/^[0-9.]*$/D', $value) && SettingsService::get($key) !== $value) {
                SettingsService::set($key, $value);
            }
        }
    }

    /** Ekstensi PHP tambahan yang boleh dipasang/dihapus - cermin PHP_EXTRA_EXTENSIONS di modules/php.sh. */
    public const PHP_EXTRA_EXTENSIONS = ['apcu', 'bz2', 'gmp', 'imagick', 'imap', 'ldap', 'memcached', 'mongodb', 'pgsql', 'redis', 'snmp', 'ssh2', 'tidy', 'xdebug', 'yaml'];

    /** Pengaturan php.ini yang bisa diubah dari panel: kunci => [label, contoh, bantuan]. */
    public const PHP_INI = [
        'memory_limit' => ['Memory limit', '256M', 'Memori maksimum per request (mis. 256M, atau -1 = tanpa batas)'],
        'upload_max_filesize' => ['Upload max filesize', '64M', 'Ukuran maksimum satu file upload'],
        'post_max_size' => ['Post max size', '64M', 'Ukuran maksimum seluruh body POST (isi >= upload max filesize)'],
        'max_execution_time' => ['Max execution time', '60', 'Detik maksimum eksekusi satu script'],
        'max_input_time' => ['Max input time', '60', 'Detik maksimum untuk membaca input request'],
        'max_input_vars' => ['Max input vars', '3000', 'Jumlah variabel input maksimum per request'],
    ];

    /** @return array<int,array{name:string,state:string,kind:string}> */
    public static function phpExtensions(string $version): array
    {
        if (!in_array($version, PhpService::ALL_VERSIONS, true)) {
            return [];
        }
        $result = Executor::run('php-ext-status', [$version], null, 30);
        $list = [];
        if (!$result['ok']) {
            return $list;
        }
        foreach (explode("\n", $result['output']) as $line) {
            $p = explode(':', trim($line));
            if (count($p) === 4 && $p[0] === 'ext') {
                $list[] = ['name' => $p[1], 'state' => $p[2], 'kind' => $p[3]];
            }
        }
        return $list;
    }

    /** @return array<string,string> */
    public static function phpIni(string $version): array
    {
        if (!in_array($version, PhpService::ALL_VERSIONS, true)) {
            return [];
        }
        $result = Executor::run('php-ini-get', [$version], null, 15);
        $out = [];
        if ($result['ok']) {
            foreach (explode("\n", $result['output']) as $line) {
                $p = explode(':', trim($line), 3);
                if (count($p) === 3 && $p[0] === 'ini') {
                    $out[$p[1]] = $p[2];
                }
            }
        }
        return $out;
    }

    public static function setPhpIni(string $version, string $key, string $value, ?int $userId): void
    {
        $value = trim($value);
        $ok = in_array($version, PhpService::ALL_VERSIONS, true) && isset(self::PHP_INI[$key])
            && match ($key) {
                'memory_limit' => preg_match('/^(-1|[0-9]{1,6}[KMG]?)$/D', $value) === 1,
                'upload_max_filesize', 'post_max_size' => preg_match('/^[0-9]{1,5}[KMG]?$/D', $value) === 1,
                default => preg_match('/^[0-9]{1,7}$/D', $value) === 1,
            };
        if (!$ok) {
            throw new InvalidArgumentException('Nilai pengaturan PHP tidak valid');
        }
        $result = Executor::run('php-ini-set', [$version, $key, $value], null, 60);
        if (!$result['ok']) {
            throw new RuntimeException(trim($result['output']) ?: 'Gagal menyimpan pengaturan PHP');
        }
        ActivityLog::record($userId, 'system.php_ini', "PHP {$version}: {$key}={$value}");
    }

    public static function taskRunning(): bool
    {
        $result = Executor::run('runtime-task-status', [], null, 10);
        return trim($result['output']) === 'active';
    }

    /** Validasi sisi PHP (shell memvalidasi ulang): aksi apa yang boleh untuk kategori apa. */
    public static function startTask(string $kind, string $action, string $arg, ?int $userId): void
    {
        $valid = match ($kind) {
            'php' => in_array($action, ['ext-add', 'ext-remove'], true)
                ? self::validExtArg($arg)
                : (in_array($action, ['add', 'update', 'default'], true)
                    && ($arg === 'all' ? $action === 'update' : in_array($arg, PhpService::ALL_VERSIONS, true))),
            'node' => in_array($action, ['add', 'update', 'default'], true)
                && ($arg === 'all' ? $action === 'update' : in_array($arg, self::NODE_CATALOG, true)),
            'python' => in_array($action, ['add', 'update'], true)
                && ($arg === 'all' ? $action === 'update' : in_array($arg, self::PYTHON_CATALOG, true)),
            'tool' => in_array($action, ['install', 'update', 'remove'], true) && isset(self::TOOLS[$arg]),
            'security' => in_array($action, ['install', 'remove'], true) && $arg === 'fail2ban',
            default => false,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Aksi atau versi tidak valid');
        }
        $result = Executor::run('runtime-task', [$kind, $action, $arg], null, 30);
        if (!$result['ok']) {
            throw new RuntimeException(trim($result['output']) ?: 'Gagal memulai tugas');
        }
        ActivityLog::record($userId, 'system.runtime_task', "{$kind} {$action} {$arg}");
    }

    /** Argumen ekstensi: "<versi> <ekstensi>", mis. "8.3 redis". */
    private static function validExtArg(string $arg): bool
    {
        $parts = explode(' ', $arg);
        return count($parts) === 2
            && in_array($parts[0], PhpService::ALL_VERSIONS, true)
            && in_array($parts[1], self::PHP_EXTRA_EXTENSIONS, true);
    }
}
