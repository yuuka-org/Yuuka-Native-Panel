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

    /** Tool opsional: kunci => label. Cermin TOOLS_CATALOG di modules/tools.sh. */
    public const TOOLS = [
        'composer' => 'Composer',
        'wp-cli' => 'WP-CLI',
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
        ];
        $result = Executor::run('runtime-status', [], null, 20);
        if (!$result['ok']) {
            return $out;
        }
        foreach (explode("\n", $result['output']) as $line) {
            $parts = explode(':', trim($line), 3);
            $key = $parts[0];
            if ($key === 'php_installed' || $key === 'node_installed') {
                $out[$key] = array_values(array_filter(explode(',', $parts[1] ?? '')));
            } elseif ($key === 'php_default' || $key === 'node_default') {
                $out[$key] = $parts[1] ?? '';
            } elseif ($key === 'php_v' && count($parts) === 3) {
                $out['php_versions'][$parts[1]] = $parts[2];
            } elseif ($key === 'node_v' && count($parts) === 3) {
                $out['node_versions'][$parts[1]] = $parts[2];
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
        ];
        foreach ($pairs as $key => $value) {
            if ($value !== '' && SettingsService::get($key) !== $value) {
                SettingsService::set($key, $value);
            }
        }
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
            'php' => in_array($action, ['add', 'update', 'default'], true)
                && ($arg === 'all' ? $action === 'update' : in_array($arg, PhpService::ALL_VERSIONS, true)),
            'node' => in_array($action, ['add', 'update', 'default'], true)
                && ($arg === 'all' ? $action === 'update' : in_array($arg, self::NODE_CATALOG, true)),
            'tool' => in_array($action, ['install', 'update', 'remove'], true) && isset(self::TOOLS[$arg]),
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
}
