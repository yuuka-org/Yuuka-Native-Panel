<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validator adalah lapis pertama dari validasi dua lapis (PHP lalu bash di
 * panel-exec.sh). Beberapa nilai HANYA divalidasi di sini (nama env var,
 * nama database untuk DDL, path security entrance), jadi setiap celah di
 * sini adalah celah nyata.
 */
final class ValidatorTest extends TestCase
{
    /** Validator berbasis regex yang menerima string tunggal. */
    private const STRING_VALIDATORS = [
        'domain' => 'example.com', 'appName' => 'my-app_1', 'dbName' => 'db_1', 'dbUser' => 'user_1',
        'username' => 'admin.user', 'envVarName' => 'API_KEY', 'relativeScriptPath' => 'dist/server.js',
        'pythonStartCommand' => 'gunicorn app:app', 'goStartCommand' => './server --port=8080',
        'bunStartCommand' => 'bun run start', 'buildCommand' => 'npm run build',
        'gitUrl' => 'https://github.com/a/b.git', 'gitBranch' => 'feature/x', 'maxMemoryRestart' => '512M',
        'sitename' => 'example.com', 'wpSlug' => 'akismet', 'chmodMode' => '644',
        'documentRoot' => '/var/www/example.com/public', 'indexFileList' => 'index.php index.html',
        'targetUrl' => 'http://127.0.0.1:3000/', 'urlPathPrefix' => '/api', 'extensionCsvList' => 'jpg,png',
        'pluginSlug' => 'my-plugin', 'pluginScript' => 'sync', 'securityEntrancePath' => 'x7k2p9-masuk',
    ];

    public static function stringValidators(): array
    {
        $out = [];
        foreach (self::STRING_VALIDATORS as $method => $valid) {
            $out[$method] = [$method, $valid];
        }
        return $out;
    }

    #[DataProvider('stringValidators')]
    public function testContohValidDiterima(string $method, string $valid): void
    {
        self::assertTrue(Validator::$method($valid), "{$method}('{$valid}') harus valid");
    }

    /**
     * Regresi: PCRE `$` tanpa modifier D juga cocok SEBELUM newline di akhir,
     * jadi "app\n" dulu lolos. Newline di argumen bisa menyelipkan baris baru
     * ke file konfigurasi (php.ini, .env, nginx).
     */
    #[DataProvider('stringValidators')]
    public function testNewlineDiAkhirDitolak(string $method, string $valid): void
    {
        self::assertFalse(Validator::$method($valid . "\n"), "{$method} menerima newline di akhir");
        self::assertFalse(Validator::$method($valid . "\r\n"), "{$method} menerima CRLF di akhir");
        self::assertFalse(Validator::$method($valid . "\0"), "{$method} menerima NUL");
    }

    #[DataProvider('stringValidators')]
    public function testMetakarakterShellDitolak(string $method, string $valid): void
    {
        foreach (['; rm -rf /', '$(id)', '`id`', ' | nc x 1', "\nid", '&& id', '> /etc/x'] as $evil) {
            self::assertFalse(Validator::$method($valid . $evil), "{$method} menerima " . json_encode($valid . $evil));
        }
    }

    public static function invalidCases(): array
    {
        return [
            ['domain', 'localhost'], ['domain', '-a.com'], ['domain', 'a-.com'], ['domain', 'a..com'],
            ['domain', str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.com'],
            ['appName', ''], ['appName', 'a b'], ['appName', '-x'], ['appName', '--help'],
            ['sitename', '-x'], ['sitename', '.'], ['sitename', '..'], ['appName', '../x'], ['appName', str_repeat('a', 65)],
            ['dbName', 'db-name'], ['dbName', 'db`x'], ['dbUser', str_repeat('u', 33)],
            ['username', 'ab'], ['username', 'a b c'],
            ['envVarName', 'lower'], ['envVarName', '1ABC'], ['envVarName', 'A-B'],
            ['relativeScriptPath', '/etc/passwd'], ['relativeScriptPath', '../x.js'], ['relativeScriptPath', 'a/../../x'],
            ['pythonStartCommand', '/usr/bin/python x'], ['pythonStartCommand', 'python ../x.py'], ['pythonStartCommand', 'x --f=/etc/passwd'],
            ['pythonStartCommand', 'a  b'],
            ['goStartCommand', 'main.go'], ['goStartCommand', 'go.mod'], ['goStartCommand', 'bin/'],
            ['gitUrl', 'http://github.com/a/b'], ['gitUrl', 'git@github.com:a/b.git'], ['gitUrl', 'file:///etc'],
            ['gitUrl', 'https://a b'], ['gitBranch', 'a b'],
            ['maxMemoryRestart', '512MB'], ['maxMemoryRestart', '-1'],
            ['wpSlug', 'Akismet'], ['wpSlug', 'a--b'], ['wpSlug', '-a'],
            ['chmodMode', '777'], ['chmodMode', '666'], ['chmodMode', '0644'], ['chmodMode', '64'], ['chmodMode', '648'],
            ['documentRoot', '/var/www'], ['documentRoot', '/var/www/../etc'], ['documentRoot', '/etc/x'], ['documentRoot', '/var/www/a b'],
            ['indexFileList', 'a b c d e f g h i j k'],
            ['targetUrl', 'ftp://x'], ['targetUrl', 'javascript:alert(1)'], ['targetUrl', 'http://'],
            ['urlPathPrefix', 'api'], ['urlPathPrefix', '/a b'],
            ['extensionCsvList', 'jpg, png'], ['extensionCsvList', ''],
            ['pluginSlug', '-x'], ['pluginSlug', 'X'], ['pluginScript', 'a.sh'],
            ['securityEntrancePath', 'ab'], ['securityEntrancePath', 'a/b'],
        ];
    }

    #[DataProvider('invalidCases')]
    public function testContohInvalidDitolak(string $method, string $value): void
    {
        self::assertFalse(Validator::$method($value), "{$method}(" . json_encode($value) . ') harus ditolak');
    }

    public function testCronSchedule(): void
    {
        self::assertTrue(Validator::cronSchedule('*/5 * * * *'));
        self::assertTrue(Validator::cronSchedule('0 3 1,15 * 1-5'));
        self::assertFalse(Validator::cronSchedule('* * * *'));
        self::assertFalse(Validator::cronSchedule('* * * * * *'));
        self::assertFalse(Validator::cronSchedule('@reboot'));
        self::assertFalse(Validator::cronSchedule("* * * * *\n* * * * * root id"));
        self::assertFalse(Validator::cronSchedule('* * * * $(id)'));
    }

    public function testRelativeFilePathDanFileBaseName(): void
    {
        self::assertTrue(Validator::relativeFilePath(''));
        self::assertTrue(Validator::relativeFilePath('public/index.php'));
        foreach (['../x', 'a/../../x', '/etc/passwd', "a\0b", 'a/..'] as $bad) {
            self::assertFalse(Validator::relativeFilePath($bad), json_encode($bad));
        }
        self::assertTrue(Validator::fileBaseName('file name.txt'));
        foreach (['', '.', '..', 'a/b', "a\0"] as $bad) {
            self::assertFalse(Validator::fileBaseName($bad), json_encode($bad));
        }
    }

    public function testAbsolutePathWithin(): void
    {
        $base = TEST_TMP . '/base';
        @mkdir($base . '/sub', 0700, true);
        @mkdir(TEST_TMP . '/base-evil', 0700, true);
        self::assertTrue(Validator::absolutePathWithin($base . '/sub', $base));
        self::assertTrue(Validator::absolutePathWithin($base, $base));
        self::assertFalse(Validator::absolutePathWithin($base . '/../', $base));
        self::assertFalse(Validator::absolutePathWithin(TEST_TMP . '/base-evil', $base), 'prefix string bukan berarti di dalam folder');
        @symlink('/etc', $base . '/link');
        self::assertFalse(Validator::absolutePathWithin($base . '/link', $base), 'symlink keluar base harus ditolak');
    }

    public function testWhitelistDanPort(): void
    {
        self::assertTrue(Validator::serviceName('nginx'));
        self::assertFalse(Validator::serviceName('ssh'));
        self::assertFalse(Validator::serviceName('nginx '));
        self::assertTrue(Validator::phpVersion('8.3', ['8.2', '8.3']));
        self::assertFalse(Validator::phpVersion('8.3 ', ['8.2', '8.3']));
        self::assertTrue(Validator::port(3000));
        self::assertFalse(Validator::port(80));
        self::assertFalse(Validator::port(65536));
        self::assertTrue(Validator::fileManagerScope('website'));
        self::assertFalse(Validator::fileManagerScope('root'));
    }

    public function testUrlDanReferrer(): void
    {
        self::assertTrue(Validator::healthCheckUrl('https://example.com/health'));
        self::assertFalse(Validator::healthCheckUrl('file:///etc/passwd'));
        self::assertFalse(Validator::healthCheckUrl('gopher://x'));
        self::assertTrue(Validator::referrerList("example.com\n*.example.org\n"));
        self::assertFalse(Validator::referrerList("example.com\nbad domain"));
        self::assertFalse(Validator::referrerList('*.'));
    }

    public function testEnvVarValue(): void
    {
        self::assertTrue(Validator::envVarValue("multi\nline"));
        self::assertFalse(Validator::envVarValue("a\0b"));
        self::assertFalse(Validator::envVarValue(str_repeat('a', 8193)));
    }
}
