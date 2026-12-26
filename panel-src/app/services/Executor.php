<?php
declare(strict_types=1);

/**
 * The ONLY class in the panel allowed to invoke an external process for
 * privileged operations. It always calls the fixed, root-owned
 * panel-exec.sh through sudo, using proc_open's array-form command (no
 * shell interpolation is ever involved - argv is passed directly to
 * execve()), so arbitrary bytes in an argument can never be interpreted
 * as shell syntax.
 *
 * Callers (Service classes) are still responsible for validating input
 * with Validator BEFORE calling here - this class enforces a subcommand
 * whitelist as a second line of defense, but does not re-validate the
 * shape of every argument (that is Validator's job).
 */
final class Executor
{
    private const WHITELIST = [
        'nginx-test', 'nginx-reload', 'nginx-write-config', 'nginx-enable',
        'nginx-read-config', 'nginx-default-read', 'nginx-default-write',
        'nginx-disable', 'nginx-delete', 'nginx-write-ratelimit-zones',
        'pm2-deploy', 'pm2-deploy-start', 'pm2-deploy-status', 'pm2-deploy-list', 'pm2-ecosystem-read', 'pm2-start', 'pm2-stop', 'pm2-restart', 'pm2-reload', 'pm2-delete',
        'pm2-jlist', 'pm2-restart-all', 'pm2-describe', 'pm2-logs', 'pm2-logs-size', 'pm2-logs-tail',
        'pm2-logs-list', 'pm2-logs-read-archive', 'pm2-flush', 'pm2-reset', 'pm2-save',
        'ninerouter-install', 'hermes-install', 'hermes-config',
        'certbot-issue', 'certbot-remove', 'panel-ssl-issue', 'ssl-manual-upload',
        'service-status', 'service-restart',
        'runtime-status', 'runtime-task', 'runtime-task-status',
        'security-status', 'security-fw', 'security-f2b',
        'php-ext-status', 'php-ini-get', 'php-ini-set',
        'installer-version-info', 'installer-check-update',
        'installer-self-update', 'installer-self-update-status',
        'mysqldump-db', 'mysql-restore-db',
        'cloudflared-status', 'cloudflared-restart', 'cloudflared-stop', 'cloudflared-start', 'cloudflared-version',
        'disk-usage',
        'fs-mkdir-website', 'fs-remove-website', 'fs-remove-nodeapp',
        'git-clone-website', 'git-pull-website', 'git-status-website',
        'git-clone-nodeapp', 'git-pull-nodeapp', 'git-status-nodeapp', 'project-clone',
        'port-check',
        'plugin-install-zip', 'plugin-install-git', 'plugin-remove', 'plugin-exec',
        'files-list', 'files-read', 'files-write', 'files-mkdir', 'files-delete',
        'files-rename', 'files-extract-zip', 'files-extract', 'files-compress',
        'files-copy', 'files-move', 'files-chmod', 'files-search',
        'files-trash-list', 'files-trash-restore', 'files-trash-delete', 'files-trash-empty',
        'backup-tar-website', 'backup-tar-nodeapp', 'restore-tar-website', 'restore-tar-nodeapp',
        'backup-upload-s3', 'backup-upload-gdrive', 'backup-test-s3',
        'backup-download-s3', 'backup-delete-s3', 'backup-download-gdrive', 'backup-delete-gdrive',
        'cron-write', 'cron-delete', 'terminal-runtime-map',
        'log-tail', 'log-clear', 'log-traffic-daily',
        'panel-basicauth-set', 'panel-security-entrance-set',
        'nginx-write-htpasswd', 'nginx-delete-htpasswd',
    ];

    /**
     * Subcommands whose successful stdout must be returned byte-for-byte
     * (no trim()) because it can be arbitrary binary content (file
     * downloads / file content for in-browser editing) OR NUL-terminated
     * listing records (files-list/files-search/files-trash-list - see
     * panel-exec.sh's op_files_list comment on why NUL, not newline, is
     * the record separator there). trim()'s default charlist includes
     * "\0", so without this exemption it would silently strip the FINAL
     * record's trailing NUL terminator (and, in the rarer case, a
     * legitimate trailing whitespace byte in the last field), corrupting
     * exactly one entry per call in a way that's easy to miss in testing.
     */
    /**
     * pm2-logs-tail additionally needs this because its output is
     * offset-prefixed content read incrementally and concatenated
     * client-side (nodejs_logs_stream.php) - a generic trim() strips the
     * final trailing newline of whatever new content just arrived, which
     * silently merges that batch's last log line with the FIRST line of
     * the next poll's batch once appended together in the browser.
     */
    private const RAW_OUTPUT_SUBCOMMANDS = ['files-read', 'files-list', 'files-search', 'files-trash-list', 'git-status-website', 'git-status-nodeapp', 'plugin-exec', 'pm2-logs-tail', 'nginx-read-config', 'nginx-default-read'];

    /**
     * @param string[] $args
     * @return array{ok: bool, exitCode: int, output: string}
     */
    public static function run(string $subcommand, array $args = [], ?string $stdin = null, int $timeoutSeconds = 30): array
    {
        if (!in_array($subcommand, self::WHITELIST, true)) {
            self::log($subcommand, false, 'rejected: not in whitelist');
            throw new InvalidArgumentException("Subcommand tidak diizinkan: {$subcommand}");
        }

        $script = Config::get('PANEL_EXEC_SCRIPT', '/opt/server-panel/scripts/panel-exec.sh');
        $command = array_merge(['sudo', '-n', $script, $subcommand], $args);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            self::log($subcommand, false, 'proc_open failed');
            return ['ok' => false, 'exitCode' => -1, 'output' => 'Gagal menjalankan proses sistem'];
        }

        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);

        stream_set_timeout($pipes[1], $timeoutSeconds);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        $ok = $exitCode === 0;

        self::log($subcommand, $ok, "exit={$exitCode}");

        $raw = in_array($subcommand, self::RAW_OUTPUT_SUBCOMMANDS, true);

        return [
            'ok' => $ok,
            'exitCode' => $exitCode,
            'output' => $ok
                ? ($raw ? $stdout : trim($stdout))
                : trim($stderr !== '' ? $stderr : $stdout),
        ];
    }

    private static function log(string $subcommand, bool $ok, string $note): void
    {
        $line = sprintf(
            "[%s] subcommand=%s status=%s note=%s\n",
            date('c'),
            $subcommand,
            $ok ? 'ok' : 'fail',
            $note
        );
        @file_put_contents(LOG_PATH . '/executor.log', $line, FILE_APPEND);
    }
}
