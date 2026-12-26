<?php
declare(strict_types=1);

/**
 * Halaman "Konfigurasi Nginx": melihat/mengubah konfigurasi vhost per domain
 * dan server "default" (catch-all) langsung dari panel, tanpa terminal.
 *
 * - Per domain: isi file sites-available dibaca apa adanya. Perubahan disimpan sebagai
 *   OVERRIDE (tabel nginx_overrides) - ditulis lewat jalur aman yang sama (nginx -t,
 *   rollback otomatis bila tidak valid) dan dipakai ulang oleh nginx_write_config()
 *   setiap vhost ditulis ulang, jadi edit manual tidak tertimpa generator.
 * - Default: satu berkas conf.d/00-yuuka-default-ssl.conf (HTTP 80 + HTTPS 443) dengan
 *   preset (tutup 444 / alihkan ke domain) atau teks bebas.
 */
final class NginxConfigService
{
    private const MAX_BYTES = 200000;

    // ------------------------------------------------------------------ override (dipakai nginx_write_config)

    public static function override(string $siteName): ?string
    {
        try {
            $stmt = Database::app()->prepare('SELECT content FROM nginx_overrides WHERE site_name = :n');
            $stmt->execute(['n' => $siteName]);
            $row = $stmt->fetch();
            return $row ? (string) $row['content'] : null;
        } catch (Throwable $e) {
            return null; // tabel belum dimigrasi -> perilaku lama
        }
    }

    /** @return array<string,bool> nama => punya override */
    private static function overrideNames(): array
    {
        try {
            $names = Database::app()->query('SELECT site_name FROM nginx_overrides')->fetchAll(PDO::FETCH_COLUMN);
            return array_fill_keys(array_map('strval', $names ?: []), true);
        } catch (Throwable $e) {
            return [];
        }
    }

    // ------------------------------------------------------------------ daftar vhost

    /** @return array<int,array{name:string,domain:string,type:string,override:bool}> */
    public static function listConfigs(): array
    {
        $pdo = Database::app();
        $ov = self::overrideNames();
        $out = [];
        $add = function (string $name, string $domain, string $type) use (&$out, $ov): void {
            if (!isset($out[$name])) {
                $out[$name] = ['name' => $name, 'domain' => $domain, 'type' => $type, 'override' => isset($ov[$name])];
            }
        };
        foreach ($pdo->query('SELECT domain, nginx_conf_name, wildcard_enabled FROM websites ORDER BY domain')->fetchAll() as $w) {
            $add((string) $w['nginx_conf_name'], (string) $w['domain'], 'php');
            if (!empty($w['wildcard_enabled'])) {
                $add('wildcard-' . $w['nginx_conf_name'], (string) $w['domain'] . ' (wildcard)', 'wildcard');
            }
        }
        foreach ($pdo->query('SELECT domain, type FROM domains ORDER BY domain')->fetchAll() as $d) {
            $add(($d['type'] === 'nodejs' ? 'node-' : 'site-') . $d['domain'], (string) $d['domain'], $d['type'] === 'nodejs' ? 'nodejs' : 'php');
        }
        return array_values($out);
    }

    private static function assertKnown(string $name): array
    {
        foreach (self::listConfigs() as $c) {
            if ($c['name'] === $name) {
                return $c;
            }
        }
        throw new InvalidArgumentException('Konfigurasi tidak dikenal: ' . $name);
    }

    public static function read(string $name): string
    {
        self::assertKnown($name);
        $r = nginx_read_config($name);
        if (!$r['ok']) {
            throw new RuntimeException($r['output'] ?: 'Konfigurasi tidak bisa dibaca');
        }
        return $r['output'];
    }

    private static function validateContent(string $content): string
    {
        $content = str_replace("\r\n", "\n", $content);
        if (trim($content) === '') {
            throw new InvalidArgumentException('Konfigurasi tidak boleh kosong');
        }
        if (strlen($content) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Konfigurasi terlalu besar (maks 200 KB)');
        }
        if (str_contains($content, "\0")) {
            throw new InvalidArgumentException('Konfigurasi mengandung karakter tidak valid');
        }
        return rtrim($content) . "\n";
    }

    /** Simpan konfigurasi manual satu vhost: ditulis + nginx -t (rollback otomatis bila gagal) + diaktifkan, baru dicatat sebagai override. */
    public static function save(string $name, string $content, ?int $userId): void
    {
        self::assertKnown($name);
        $content = self::validateContent($content);
        $w = nginx_write_config($name, $content, true);
        if (!$w['ok']) {
            throw new RuntimeException('Konfigurasi tidak valid, tidak diubah: ' . $w['output']);
        }
        $e = nginx_enable_site($name);
        if (!$e['ok']) {
            throw new RuntimeException('Gagal mengaktifkan konfigurasi: ' . $e['output']);
        }
        Database::app()->prepare(
            'INSERT INTO nginx_overrides (site_name, content, updated_by) VALUES (:n, :c, :u)
             ON DUPLICATE KEY UPDATE content = VALUES(content), updated_by = VALUES(updated_by)'
        )->execute(['n' => $name, 'c' => $content, 'u' => $userId]);
        ActivityLog::record($userId, 'nginx_config_save', "Konfigurasi Nginx manual disimpan: {$name}");
    }

    /** Hapus override: kembali ke konfigurasi otomatis panel (dibangun ulang untuk website PHP). */
    public static function reset(string $name, ?int $userId): string
    {
        $c = self::assertKnown($name);
        Database::app()->prepare('DELETE FROM nginx_overrides WHERE site_name = :n')->execute(['n' => $name]);
        ActivityLog::record($userId, 'nginx_config_reset', "Konfigurasi Nginx dikembalikan ke otomatis: {$name}");

        if ($c['type'] === 'php') {
            $stmt = Database::app()->prepare('SELECT id FROM websites WHERE nginx_conf_name = :n OR domain = :d LIMIT 1');
            $stmt->execute(['n' => $name, 'd' => preg_replace('/^site-/', '', $name)]);
            $id = $stmt->fetchColumn();
            if ($id) {
                NginxService::regenerateSite((int) $id);
                return 'Dikembalikan ke konfigurasi otomatis dan dibangun ulang.';
            }
        }
        return 'Override dihapus. Konfigurasi otomatis dibuat ulang saat Anda menyimpan pengaturan situs/aplikasi ini.';
    }

    // ------------------------------------------------------------------ server default

    public const PRESETS = [
        'tutup_https' => 'Tutup HTTPS saja (bawaan instalasi): host tak dikenal di 443 ditolak (444)',
        'tutup'       => 'Tutup HTTP + HTTPS: host tak dikenal di 80 dan 443 ditolak (444)',
        'alihkan'     => 'Alihkan HTTP + HTTPS host tak dikenal ke domain utama',
    ];

    public static function presetConfig(string $preset, string $redirectDomain = ''): string
    {
        $ssl = "    ssl_certificate     /etc/nginx/ssl/default.crt;\n    ssl_certificate_key /etc/nginx/ssl/default.key;\n";
        $head = "# Dikelola Yuuka Panel (Konfigurasi Nginx > Default) - host tak dikenal tidak boleh jatuh ke vhost lain.\n";
        $acme = "    location ^~ /.well-known/acme-challenge/ {\n        root /var/www/html;\n        try_files \$uri =404;\n    }\n";
        $https = static fn (string $body): string => "server {\n    listen 443 ssl http2 default_server;\n    listen [::]:443 ssl http2 default_server;\n    server_name _;\n{$ssl}{$body}}\n";

        return match ($preset) {
            'tutup_https' => $head . $https("    return 444;\n"),
            'tutup' => $head . "server {\n    listen 80 default_server;\n    listen [::]:80 default_server;\n    server_name _;\n{$acme}    location / {\n        return 444;\n    }\n}\n\n" . $https("    return 444;\n"),
            'alihkan' => (function () use ($head, $acme, $https, $redirectDomain): string {
                if (!preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(\.[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)+$/D', $redirectDomain)) {
                    throw new InvalidArgumentException('Domain tujuan alihan tidak valid');
                }
                return $head . "server {\n    listen 80 default_server;\n    listen [::]:80 default_server;\n    server_name _;\n{$acme}    location / {\n        return 301 https://{$redirectDomain}\$request_uri;\n    }\n}\n\n" . $https("    return 301 https://{$redirectDomain}\$request_uri;\n");
            })(),
            default => throw new InvalidArgumentException('Preset tidak dikenal'),
        };
    }

    /**
     * Which preset a config is (comments and whitespace ignored), so the
     * Preset radio reflects what is in the editor instead of always
     * pointing at one preset. preset is null for a hand-edited config.
     *
     * @return array{preset:?string,domain:string}
     */
    public static function detectPreset(string $content): array
    {
        $norm = static fn (string $c): string => trim((string) preg_replace(
            '/\s+/', ' ', (string) preg_replace('/^\s*#.*$/m', '', $c)
        ));
        $domain = preg_match('#return 301 https://([A-Za-z0-9.-]+)\$request_uri#', $content, $m) ? $m[1] : '';
        foreach (array_keys(self::PRESETS) as $key) {
            try {
                if ($norm(self::presetConfig($key, $domain)) === $norm($content)) {
                    return ['preset' => $key, 'domain' => $key === 'alihkan' ? $domain : ''];
                }
            } catch (InvalidArgumentException) {
                // alihkan without a domain in the content - not that preset.
            }
        }
        return ['preset' => null, 'domain' => ''];
    }

    /** @return array{exists:bool,content:string} */
    public static function readDefault(): array
    {
        $r = nginx_default_read();
        if ($r['ok']) {
            return ['exists' => true, 'content' => $r['output']];
        }
        return ['exists' => false, 'content' => self::presetConfig('tutup_https')];
    }

    public static function saveDefault(string $content, ?int $userId): void
    {
        $content = self::validateContent($content);
        $w = nginx_default_write($content);
        if (!$w['ok']) {
            throw new RuntimeException('Konfigurasi default tidak valid, tidak diubah: ' . $w['output']);
        }
        ActivityLog::record($userId, 'nginx_default_save', 'Konfigurasi Nginx default (catch-all) disimpan');
    }
}
