<?php
declare(strict_types=1);

/**
 * Low-level PM2 wrappers. Every app started through the panel goes through
 * an ecosystem.config.cjs file (never an ad-hoc `pm2 start server.js`), so
 * instances/exec_mode/env/max_memory_restart are always explicit and
 * reproducible. Always .cjs, not .js - panel-exec.sh's op_pm2_deploy()
 * writes it that way so it stays CommonJS regardless of whether the app's
 * own package.json declares "type": "module".
 */

/** Mirrors panel-exec.sh's PM2_LOG_DIR constant exactly - keep both in sync. */
const NODEJS_PM2_LOG_DIR = '/home/nodeapps/.pm2/logs';

/**
 * One apps[] entry of an ecosystem file - shared by the app's own main
 * process and its workers (NodeWorkerService), so every process the panel
 * starts gets the exact same logging conventions.
 *
 * @param array<string,string> $env Plain (already-decrypted) env vars, NODE_ENV included.
 * @return array<string,mixed>
 */
function nodejs_ecosystem_app_entry(
    string $pm2Name,
    string $cwd,
    string $script,
    int $instances,
    string $execMode,
    bool $autorestart,
    bool $watch,
    string $maxMemoryRestart,
    array $env,
    ?string $args = null,
    ?string $cronRestart = null
): array {
    $entry = [
        'name' => $pm2Name,
        'script' => $script,
        'cwd' => $cwd,
        'instances' => $instances,
        'exec_mode' => $execMode,
        'autorestart' => $autorestart,
        'watch' => $watch,
        'max_memory_restart' => $maxMemoryRestart,
        // Without this, cluster mode with >1 instances writes a
        // SEPARATE pair of log files per worker id (app-out-0.log,
        // app-out-1.log, ...) - `pm2 logs`/the panel's Logs tab
        // reasonably expect ONE combined stream per app, so whichever
        // worker happened to log last (or wasn't the one currently
        // being tailed) made logging look like it "sometimes doesn't
        // record" when it was actually landing in a different file
        // entirely. Irrelevant but harmless for fork mode/instances=1.
        'merge_logs' => true,
        // out_file AND error_file deliberately point at the SAME path
        // (not PM2's own default naming) - two things depend on this
        // exact convention matching panel-exec.sh's PM2_LOG_DIR/rotate_pm2_log():
        // (1) stdout+stderr end up interleaved in ONE file instead of
        // two, which is what the panel's single combined Logs view
        // shows; (2) the panel reads this file directly rather than
        // through `pm2 logs` (whose CLI output prefixes every line
        // with "<id>|<name> |", meant for watching several apps at
        // once in a real terminal - noise here since only one app is
        // ever shown at a time).
        'out_file' => NODEJS_PM2_LOG_DIR . "/{$pm2Name}.log",
        'error_file' => NODEJS_PM2_LOG_DIR . "/{$pm2Name}.log",
        'log_date_format' => 'YYYY-MM-DD HH:mm:ss Z',
    ];
    if ($args !== null && $args !== '') {
        $entry['args'] = $args;
    }
    if ($cronRestart !== null && $cronRestart !== '') {
        $entry['cron_restart'] = $cronRestart;
    }
    $entry['env'] = $env;
    return $entry;
}

/**
 * @param array<string,string> $env Plain (already-decrypted) env vars.
 *                                   Values are safely JSON-encoded, never
 *                                   interpolated into a shell command.
 * @param array<int,array<string,mixed>> $extraApps Additional apps[] entries
 *                                   (the app's workers, see
 *                                   NodeWorkerService::ecosystemEntries()),
 *                                   started/stopped together with the app.
 */
function nodejs_build_ecosystem_config(
    string $pm2Name,
    string $cwd,
    string $script,
    int $instances,
    string $execMode,
    bool $autorestart,
    bool $watch,
    string $maxMemoryRestart,
    string $nodeEnv,
    array $env,
    array $extraApps = [],
    string $runtime = 'node',
    ?int $bridgePort = null
): string {
    $envPayload = $env;
    $envPayload['NODE_ENV'] = $nodeEnv;

    $apps = [nodejs_ecosystem_app_entry(
        $pm2Name, $cwd, $script, $instances, $execMode, $autorestart, $watch, $maxMemoryRestart, $envPayload
    )];
    foreach ($extraApps as $extra) {
        $apps[] = $extra;
    }
    $toRuntime = static fn (array $a, string $port): array => match ($runtime) {
        'python' => nodejs_python_entry($a, $cwd, $port),
        'go' => nodejs_go_entry($a, $cwd, $port),
        'bun' => nodejs_bun_entry($a, $cwd, $port),
        default => $a,
    };
    $port = (string) ($env['PORT'] ?? '');
    $apps = array_map(static fn (array $a): array => $toRuntime($a, $port), $apps);

    // Deploy tanpa jeda: entri app utama yang sama persis, hanya PORT-nya
    // port cadangan. Bukan bagian dari `apps` (PM2 mengabaikan kunci lain);
    // panel-exec.sh menjalankannya sebagai "<app>__zd" selama deploy saja.
    // Log ke file yang sama dengan app utama (nama entri tetap $pm2Name).
    $bridge = null;
    if ($bridgePort !== null) {
        $bridgeEnv = $envPayload;
        $bridgeEnv['PORT'] = (string) $bridgePort;
        $bridge = $toRuntime(nodejs_ecosystem_app_entry(
            $pm2Name, $cwd, $script, $instances, $execMode, $autorestart, false, $maxMemoryRestart, $bridgeEnv
        ), (string) $bridgePort);
        $apps['bridge'] = $bridge;
    }

    // JSON_FORCE_OBJECT is NOT used (apps must stay an array) - an empty
    // env map is cast to an object explicitly so PM2 never sees "env": [].
    foreach ($apps as &$entry) {
        if (isset($entry['env']) && $entry['env'] === []) {
            $entry['env'] = new stdClass();
        }
    }
    unset($entry);
    $config = ['apps' => $apps];
    if (isset($apps['bridge'])) {
        $config['yuukaBridge'] = $apps['bridge'];
        unset($config['apps']['bridge']);
        $config['apps'] = array_values($config['apps']);
    }

    $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    return "// Digenerate oleh Yuuka Panel dari database - perubahan manual di file ini\n"
        . "// akan tertimpa. Kelola env di tab Environment dan worker di tab Worker.\n"
        . "module.exports = {$json};\n";
}

/**
 * @param string[] $extraDelete PM2 names (removed/disabled workers) to delete
 *                              alongside the redeploy - they're no longer in
 *                              the new ecosystem file.
 */
function nodejs_pm2_deploy(string $pm2Name, string $ecosystemContent, string $nodeVersion = '', ?string $buildCommand = null, array $extraDelete = [], string $runtimeArg = ''): array
{
    // Build commands (npm install/npm run build, etc.) can legitimately
    // take a while - a longer timeout here than other PM2 ops, matching
    // op_pm2_deploy's own build step running synchronously before `pm2
    // start`.
    $extraDelete = array_values(array_filter($extraDelete, static fn ($n): bool => is_string($n) && Validator::appName($n)));
    // Python / Go / Bun apps: $nodeVersion is '' (no nvm use) and the 5th
    // argument (Python version, "go" or "bun") makes op_pm2_deploy prepare
    // the app first - .venv + dependencies, `go build`, `bun install`.
    // Each step in op_pm2_deploy is capped at 900s itself; 3600s matches the
    // background deploy unit's RuntimeMaxSec.
    $args = [$pm2Name, $nodeVersion, (string) $buildCommand, implode(',', $extraDelete)];
    if ($runtimeArg !== '') {
        $args[] = $runtimeArg;
    }
    return Executor::run('pm2-deploy', $args, $ecosystemContent, 3600);
}

/**
 * Same deploy as nodejs_pm2_deploy(), but started as a background systemd
 * unit (panel-exec pm2-deploy-start) - returns as soon as it is scheduled.
 * Progress / result: nodejs_pm2_deploy_status().
 */
function nodejs_pm2_deploy_start(string $pm2Name, string $ecosystemContent, string $nodeVersion = '', ?string $buildCommand = null, array $extraDelete = [], string $runtimeArg = ''): array
{
    $extraDelete = array_values(array_filter($extraDelete, static fn ($n): bool => is_string($n) && Validator::appName($n)));
    $args = [$pm2Name, $nodeVersion, (string) $buildCommand, implode(',', $extraDelete)];
    if ($runtimeArg !== '') {
        $args[] = $runtimeArg;
    }
    return Executor::run('pm2-deploy-start', $args, $ecosystemContent, 30);
}

/**
 * Background deploy state of one app.
 * @return array{state:string,exit:?int,started:string,finished:string,log:string}
 *   state: running | success | failed | none (never deployed in background)
 */
function nodejs_pm2_deploy_status(string $pm2Name, int $lines = 200): array
{
    $out = ['state' => 'none', 'exit' => null, 'started' => '', 'finished' => '', 'log' => ''];
    if (!Validator::appName($pm2Name)) {
        return $out;
    }
    $result = Executor::run('pm2-deploy-status', [$pm2Name, (string) max(1, min(2000, $lines))], null, 15);
    if (!$result['ok']) {
        return $out;
    }
    $raw = (string) $result['output'];
    $pos = strpos($raw, "\n---\n");
    $head = $pos === false ? $raw : substr($raw, 0, $pos);
    $out['log'] = $pos === false ? '' : substr($raw, $pos + 5);
    foreach (explode("\n", $head) as $line) {
        [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
        $v = trim($v);
        if ($k === 'state' && in_array($v, ['running', 'success', 'failed', 'none'], true)) {
            $out['state'] = $v;
        } elseif ($k === 'exit' && $v !== '' && ctype_digit($v)) {
            $out['exit'] = (int) $v;
        } elseif ($k === 'started' || $k === 'finished') {
            $out[$k] = $v;
        }
    }
    return $out;
}

/** @return string[] pm2 names whose background deploy is running right now */
function nodejs_pm2_deploy_running(): array
{
    $result = Executor::run('pm2-deploy-list', [], null, 10);
    if (!$result['ok']) {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode("\n", (string) $result['output'])), static fn (string $n): bool => Validator::appName($n)));
}

/**
 * Turns an ecosystem entry built like a Node.js one (script = the start
 * command, args = extra arguments) into a Python one: PM2 runs the app's
 * own venv interpreter directly (interpreter "none"), with the start command
 * as its arguments - "app.py", "-m uvicorn main:app --port $PORT",
 * "-m gunicorn -b 127.0.0.1:$PORT app:app". $PORT is replaced by the app's
 * port (no shell runs here). Always fork mode: PM2's cluster mode only works
 * for Node.js; Python servers scale with their own workers (gunicorn -w).
 *
 * @param array<string,mixed> $entry
 * @return array<string,mixed>
 */
function nodejs_python_entry(array $entry, string $cwd, string $port): array
{
    $python = rtrim($cwd, '/') . '/.venv/bin/python';
    $script = (string) ($entry['script'] ?? '');
    $args = trim($script === $python ? (string) ($entry['args'] ?? '') : $script . ' ' . (string) ($entry['args'] ?? ''));
    $entry['script'] = $python;
    $entry['args'] = str_replace(['${PORT}', '$PORT'], $port, $args);
    $entry['interpreter'] = 'none';
    $entry['exec_mode'] = 'fork';
    $entry['instances'] = 1;
    $env = is_array($entry['env'] ?? null) ? $entry['env'] : [];
    unset($env['NODE_ENV']);
    $env['PYTHONUNBUFFERED'] = '1';
    $env['VIRTUAL_ENV'] = rtrim($cwd, '/') . '/.venv';
    $env['PATH'] = rtrim($cwd, '/') . '/.venv/bin:/usr/local/bin:/usr/bin:/bin';
    $entry['env'] = $env;
    return $entry;
}

/**
 * Splits an entry's script + args (the start command as the panel stores
 * it, e.g. "bin/app --port $PORT") into words, $PORT substituted.
 * @return string[]
 */
function nodejs_command_words(array $entry, string $port): array
{
    $line = trim((string) ($entry['script'] ?? '') . ' ' . (string) ($entry['args'] ?? ''));
    $line = str_replace(['${PORT}', '$PORT'], $port, $line);
    return $line === '' ? [] : preg_split('/ +/', $line);
}

/** Shared by Go/Bun entries: one fork process, no interpreter, plain PATH. */
function nodejs_native_entry(array $entry, string $script, array $args, string $path, bool $keepNodeEnv): array
{
    $entry['script'] = $script;
    $entry['args'] = implode(' ', $args);
    $entry['interpreter'] = 'none';
    $entry['exec_mode'] = 'fork';
    $entry['instances'] = 1;
    $env = is_array($entry['env'] ?? null) ? $entry['env'] : [];
    if (!$keepNodeEnv) {
        unset($env['NODE_ENV']);
    }
    $env['PATH'] = $path;
    $entry['env'] = $env;
    return $entry;
}

/**
 * Go app/worker: the start command is "<binary> [args]" with the binary
 * relative to the app folder (built by `go build` on deploy).
 */
function nodejs_go_entry(array $entry, string $cwd, string $port): array
{
    $cwd = rtrim($cwd, '/');
    $script = (string) ($entry['script'] ?? '');
    if (str_starts_with($script, $cwd . '/')) {
        $entry['script'] = substr($script, strlen($cwd) + 1);
    }
    $words = nodejs_command_words($entry, $port);
    $bin = (string) array_shift($words);
    if (str_starts_with($bin, './')) {
        $bin = substr($bin, 2);
    }
    return nodejs_native_entry($entry, $cwd . '/' . $bin, $words, '/usr/local/go/bin:/usr/local/bin:/usr/bin:/bin', false);
}

/** Bun app/worker: the start command is the arguments for `bun` (index.ts, run start). */
function nodejs_bun_entry(array $entry, string $cwd, string $port): array
{
    $bun = '/usr/local/bin/bun';
    if ((string) ($entry['script'] ?? '') === $bun) {
        $entry['script'] = '';
    }
    $words = nodejs_command_words($entry, $port);
    return nodejs_native_entry($entry, $bun, $words, rtrim($cwd, '/') . '/node_modules/.bin:/usr/local/bin:/usr/bin:/bin', true);
}

/** @return array<int,array<string,mixed>> apps[] entries of the app's current ecosystem file */
function nodejs_ecosystem_read(string $appName): array
{
    return nodejs_ecosystem_inspect($appName)['apps'];
}

/**
 * Reads ecosystem.config.cjs as it is on disk.
 *
 * @return array{apps: array<int, array<string, mixed>>, repaired: bool, error: ?string}
 *   error    - why the file does not load as-is (syntax error + line), or null
 *   repaired - true when apps[] could still be read after fixing a missing
 *              comma between two entries (read-only fix, file untouched)
 */
function nodejs_ecosystem_inspect(string $appName): array
{
    $result = Executor::run('pm2-ecosystem-read', [$appName], null, 20);
    if (!$result['ok']) {
        return ['apps' => [], 'repaired' => false, 'error' => trim((string) $result['output']) ?: 'ecosystem.config.cjs tidak bisa dibaca'];
    }
    $decoded = json_decode($result['output'], true);
    if (is_array($decoded) && array_is_list($decoded)) { // older panel-exec.sh output
        return ['apps' => array_values(array_filter($decoded, 'is_array')), 'repaired' => false, 'error' => null];
    }
    if (!is_array($decoded)) {
        return ['apps' => [], 'repaired' => false, 'error' => 'Output pembacaan ecosystem.config.cjs tidak valid'];
    }
    return [
        'apps' => array_values(array_filter((array) ($decoded['apps'] ?? []), 'is_array')),
        'repaired' => !empty($decoded['repaired']),
        'error' => is_string($decoded['error'] ?? null) ? $decoded['error'] : null,
    ];
}

function nodejs_pm2_start(string $pm2Name): array
{
    return Executor::run('pm2-start', [$pm2Name], null, 20);
}

function nodejs_pm2_stop(string $pm2Name): array
{
    return Executor::run('pm2-stop', [$pm2Name], null, 20);
}

function nodejs_pm2_restart(string $pm2Name): array
{
    return Executor::run('pm2-restart', [$pm2Name], null, 20);
}

function nodejs_pm2_reload(string $pm2Name): array
{
    return Executor::run('pm2-reload', [$pm2Name], null, 20);
}

function nodejs_pm2_delete(string $pm2Name): array
{
    return Executor::run('pm2-delete', [$pm2Name], null, 20);
}

function nodejs_pm2_describe(string $pm2Name): array
{
    return Executor::run('pm2-describe', [$pm2Name], null, 15);
}

function nodejs_pm2_logs(string $pm2Name, int $lines = 100): array
{
    $lines = max(1, min(1000, $lines));
    return Executor::run('pm2-logs', [$pm2Name, (string) $lines], null, 15);
}

function nodejs_pm2_logs_size(string $pm2Name): int
{
    $result = Executor::run('pm2-logs-size', [$pm2Name], null, 10);
    return $result['ok'] ? (int) trim($result['output']) : 0;
}

/**
 * Incremental read for the real-time log viewer - $sinceOffset is the
 * byte offset already shown to the client (0 on first call). Returns
 * ['offset' => int new offset to pass next time, 'content' => string new bytes].
 */
function nodejs_pm2_logs_tail(string $pm2Name, int $sinceOffset): array
{
    $result = Executor::run('pm2-logs-tail', [$pm2Name, (string) max(0, $sinceOffset)], null, 10);
    if (!$result['ok']) {
        return ['offset' => $sinceOffset, 'content' => ''];
    }
    $parts = explode("\n", $result['output'], 2);
    return [
        'offset' => (int) $parts[0],
        'content' => $parts[1] ?? '',
    ];
}

/** @return string[] archived run log filenames, newest first */
function nodejs_pm2_logs_list(string $pm2Name): array
{
    $result = Executor::run('pm2-logs-list', [$pm2Name], null, 10);
    if (!$result['ok'] || trim($result['output']) === '') {
        return [];
    }
    return array_values(array_filter(explode("\n", trim($result['output']))));
}

function nodejs_pm2_logs_read_archive(string $pm2Name, string $file, int $lines = 1000): array
{
    $lines = max(1, min(1000, $lines));
    return Executor::run('pm2-logs-read-archive', [$pm2Name, $file, (string) $lines], null, 15);
}

function nodejs_pm2_flush(string $pm2Name): array
{
    return Executor::run('pm2-flush', [$pm2Name], null, 15);
}

function nodejs_pm2_reset(string $pm2Name): array
{
    return Executor::run('pm2-reset', [$pm2Name], null, 15);
}

function nodejs_pm2_save(): array
{
    return Executor::run('pm2-save', [], null, 15);
}

/**
 * The single source of truth for Node.js application runtime state.
 * @return array<int, array<string,mixed>> normalized process list
 */
function nodejs_pm2_jlist(): array
{
    $result = Executor::run('pm2-jlist', [], null, 15);
    if (!$result['ok']) {
        return [];
    }

    $decoded = json_decode($result['output'], true);
    if (!is_array($decoded)) {
        return [];
    }

    $normalized = [];
    foreach ($decoded as $proc) {
        $env = $proc['pm2_env'] ?? [];
        $monit = $proc['monit'] ?? [];

        $normalized[] = [
            'pm2_id' => $proc['pm_id'] ?? null,
            'name' => $proc['name'] ?? 'unknown',
            'pid' => $proc['pid'] ?? null,
            'status' => $env['status'] ?? 'unknown',
            'cpu_percent' => $monit['cpu'] ?? 0,
            'memory_bytes' => $monit['memory'] ?? 0,
            'uptime_ms' => isset($env['pm_uptime']) ? (int) (microtime(true) * 1000) - (int) $env['pm_uptime'] : null,
            'restart_count' => $env['restart_time'] ?? 0,
            'unstable_restarts' => $env['unstable_restarts'] ?? 0,
            'exec_mode' => $env['exec_mode'] ?? null,
            'instances' => $env['instances'] ?? 1,
            'node_version' => $env['node_version'] ?? null,
            'pm2_version' => $env['version'] ?? null,
            'script_path' => $env['pm_exec_path'] ?? null,
            'cwd' => $env['pm_cwd'] ?? null,
            'out_log_path' => $env['pm_out_log_path'] ?? null,
            'error_log_path' => $env['pm_err_log_path'] ?? null,
            'created_at' => $env['created_at'] ?? null,
        ];
    }

    return $normalized;
}

function nodejs_pm2_status_map(): array
{
    $map = [];
    foreach (nodejs_pm2_jlist() as $proc) {
        $map[$proc['name']] = $proc;
    }
    return $map;
}
