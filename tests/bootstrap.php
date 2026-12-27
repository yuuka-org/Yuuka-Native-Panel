<?php
declare(strict_types=1);

/**
 * Bootstrap PHPUnit: memuat config + helper + autoloader service panel
 * TANPA session, database atau header (beda dengan panel-src/bootstrap.php).
 * Tes yang butuh DB ada di tests/integration.
 */

error_reporting(E_ALL);

define('APP_PATH', dirname(__DIR__) . '/panel-src');
define('TESTS_PATH', __DIR__);

$tmp = sys_get_temp_dir() . '/yuuka-tests-' . getmypid();
@mkdir($tmp . '/logs', 0700, true);
define('TEST_TMP', $tmp);
register_shutdown_function(static function () use ($tmp): void {
    exec('rm -rf ' . escapeshellarg($tmp));
});

// .env tiruan - nilai dummy, bukan rahasia.
$env = $tmp . '/.env';
file_put_contents($env, implode("\n", [
    'APP_KEY=' . str_repeat('ab', 32),
    'LOG_PATH=' . $tmp . '/logs',
    'PANEL_EXEC_SCRIPT=' . __DIR__ . '/fixtures/fake-exec.sh',
    'CSP_MODE=enforce',
]) . "\n");

require APP_PATH . '/app/config/config.php';
Config::load($env);
define('LOG_PATH', Config::get('LOG_PATH'));

spl_autoload_register(static function (string $class): void {
    foreach (['services', 'controllers'] as $dir) {
        $path = APP_PATH . "/app/{$dir}/{$class}.php";
        if (is_file($path)) {
            require $path;
            return;
        }
    }
});

require APP_PATH . '/app/config/database.php';
foreach (glob(APP_PATH . '/app/helpers/*.php') as $helperFile) {
    require $helperFile;
}
// Pembangun konfigurasi (ecosystem PM2, vhost Nginx, ...) - dimuat panel di bootstrap.php.
foreach (glob(APP_PATH . '/app/scripts/*.php') as $scriptFile) {
    require_once $scriptFile;
}

// Executor memanggil `sudo -n <script> ...`: sudo tiruan di PATH cukup
// membuang "-n" lalu exec script - logika Executor diuji tanpa root.
putenv('PATH=' . __DIR__ . '/fixtures/bin:' . getenv('PATH'));
