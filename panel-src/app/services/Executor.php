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
        'git-log-website', 'git-rollback-website', 'git-log-nodeapp', 'git-rollback-nodeapp',
        'nginx-zd-upstream',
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
    private const RAW_OUTPUT_SUBCOMMANDS = ['files-read', 'files-list', 'files-search', 'files-trash-list', 'git-status-website', 'git-status-nodeapp', 'git-log-website', 'git-log-nodeapp', 'plugin-exec', 'pm2-logs-tail', 'nginx-read-config', 'nginx-default-read'];

    /** Batas atas timeout per panggilan (panel-exec.sh sendiri membatasi 3700 detik). */
    public const MAX_TIMEOUT_SECONDS = 3600;

    /** Exit code yang dikembalikan saat waktu habis (sama dengan `timeout`). */
    public const EXIT_TIMEOUT = 124;

    /**
     * Output stdout+stderr terbesar yang ditampung (File Manager membaca file
     * sampai 200 MB). Lebih dari ini = proses dihentikan, bukan memory_limit
     * PHP yang meledak.
     */
    private const MAX_OUTPUT_BYTES = 268435456;

    /** Jeda antara SIGTERM dan SIGKILL saat menghentikan proses. */
    private const KILL_GRACE_SECONDS = 6;

    /**
     * Menjalankan satu subcommand panel-exec.sh dengan batas waktu nyata:
     * stdin ditulis dan stdout/stderr dibaca bersamaan (stream_select), jadi
     * proses yang menulis banyak ke stderr tidak bisa macet saling menunggu,
     * dan saat $timeoutSeconds habis proses dihentikan - sudo meneruskan
     * SIGTERM ke panel-exec.sh, yang mematikan seluruh process group-nya
     * (git, tar, certbot, pm2, ...). Hasil timeout: ok=false, exitCode=124,
     * timedOut=true.
     *
     * @param string[] $args
     * @return array{ok: bool, exitCode: int, output: string, timedOut: bool}
     */
    public static function run(string $subcommand, array $args = [], ?string $stdin = null, int $timeoutSeconds = 30): array
    {
        if (!in_array($subcommand, self::WHITELIST, true)) {
            self::log($subcommand, false, 'rejected: not in whitelist');
            throw new InvalidArgumentException("Subcommand tidak diizinkan: {$subcommand}");
        }
        $timeoutSeconds = max(1, min($timeoutSeconds, self::MAX_TIMEOUT_SECONDS));

        $script = Config::get('PANEL_EXEC_SCRIPT', '/opt/server-panel/scripts/panel-exec.sh');
        $command = array_merge(['sudo', '-n', $script, $subcommand], $args);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $started = microtime(true);
        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            self::log($subcommand, false, 'proc_open failed');
            return ['ok' => false, 'exitCode' => -1, 'output' => 'Gagal menjalankan proses sistem', 'timedOut' => false];
        }

        $deadline = $started + $timeoutSeconds;
        $stdinBuf = (string) $stdin;
        $stdinPos = 0;
        $out = ['', ''];
        $outBytes = 0;
        $timedOut = false;
        $overflow = false;
        $exitCode = null;

        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        if ($stdinBuf === '') {
            fclose($pipes[0]);
            unset($pipes[0]);
        }

        while (isset($pipes[0]) || isset($pipes[1]) || isset($pipes[2])) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $timedOut = true;
                break;
            }
            // Proses sudah selesai tapi pipa masih terbuka (anak latar
            // belakang mewarisi stdout) - jangan menunggu sampai timeout.
            if ($exitCode === null) {
                $st = proc_get_status($process);
                if (!$st['running']) {
                    $exitCode = (int) $st['exitcode'];
                    $deadline = min($deadline, microtime(true) + 2);
                }
            }

            $read = [];
            foreach ([1, 2] as $i) {
                if (isset($pipes[$i])) {
                    $read[] = $pipes[$i];
                }
            }
            $write = isset($pipes[0]) ? [$pipes[0]] : [];
            $except = null;
            // Maksimal 1 detik per putaran supaya status proses & deadline
            // tetap diperiksa walau tidak ada output sama sekali.
            $wait = min($remaining, 1.0);
            $n = @stream_select($read, $write, $except, (int) $wait, (int) (($wait - (int) $wait) * 1000000));
            if ($n === false) {
                usleep(10000);
                continue;
            }

            foreach ($write as $w) {
                $chunk = substr($stdinBuf, $stdinPos, 65536);
                $written = @fwrite($w, $chunk);
                if ($written === false || ($written === 0 && feof($w))) {
                    // Proses menutup stdin lebih awal (tidak membaca semuanya).
                    fclose($pipes[0]);
                    unset($pipes[0]);
                    break;
                }
                $stdinPos += $written;
                if ($stdinPos >= strlen($stdinBuf)) {
                    fclose($pipes[0]);
                    unset($pipes[0]);
                    $stdinBuf = '';
                }
            }

            foreach ($read as $r) {
                $i = $r === ($pipes[1] ?? null) ? 1 : 2;
                $chunk = fread($r, 65536);
                if ($chunk === false || ($chunk === '' && feof($r))) {
                    fclose($pipes[$i]);
                    unset($pipes[$i]);
                    continue;
                }
                $out[$i - 1] .= $chunk;
                $outBytes += strlen($chunk);
                if ($outBytes > self::MAX_OUTPUT_BYTES) {
                    $overflow = true;
                    break 2;
                }
            }
        }

        foreach ($pipes as $pipe) {
            @fclose($pipe);
        }

        // Pipa sudah EOF tapi proses belum keluar (mis. menutup stdout lalu
        // tetap berjalan): tunggu sampai deadline, bukan tanpa batas.
        while (!$timedOut && !$overflow && $exitCode === null) {
            $st = proc_get_status($process);
            if (!$st['running']) {
                $exitCode = (int) $st['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                break;
            }
            usleep(20000);
        }

        if ($timedOut && $exitCode !== null) {
            // Hanya pipa yang tertahan anak latar belakang - proses utamanya
            // sendiri sudah selesai normal.
            $timedOut = false;
        }
        if ($timedOut || $overflow) {
            self::terminate($process);
            proc_close($process);
            $exitCode = $timedOut ? self::EXIT_TIMEOUT : -1;
        } else {
            // Exit code diambil dari proc_get_status: setelah status terbaca,
            // proc_close selalu mengembalikan -1 (perilaku PHP).
            proc_close($process);
        }

        $elapsed = round(microtime(true) - $started, 1);
        $ok = $exitCode === 0;
        $note = "exit={$exitCode} t={$elapsed}s";
        if ($timedOut) {
            $note .= " timeout={$timeoutSeconds}s";
        } elseif ($overflow) {
            $note .= ' output-limit';
        }
        self::log($subcommand, $ok, $note);

        if ($timedOut) {
            $tail = self::lastLine($out[1] !== '' ? $out[1] : $out[0]);
            return [
                'ok' => false,
                'exitCode' => self::EXIT_TIMEOUT,
                'output' => "Waktu habis: operasi {$subcommand} dihentikan setelah {$timeoutSeconds} detik." . ($tail !== '' ? " Terakhir: {$tail}" : ''),
                'timedOut' => true,
            ];
        }
        if ($overflow) {
            return ['ok' => false, 'exitCode' => -1, 'output' => "Output {$subcommand} terlalu besar - proses dihentikan.", 'timedOut' => false];
        }

        [$stdout, $stderr] = $out;
        $raw = in_array($subcommand, self::RAW_OUTPUT_SUBCOMMANDS, true);

        return [
            'ok' => $ok,
            'exitCode' => $exitCode,
            'output' => $ok
                ? ($raw ? $stdout : trim($stdout))
                : trim($stderr !== '' ? $stderr : $stdout),
            'timedOut' => false,
        ];
    }

    /**
     * SIGTERM ke sudo (diteruskan ke panel-exec.sh, yang menghentikan seluruh
     * process group-nya), lalu SIGKILL bila belum keluar setelah jeda.
     *
     * @param resource $process
     */
    private static function terminate($process): void
    {
        @proc_terminate($process, 15);
        $until = microtime(true) + self::KILL_GRACE_SECONDS;
        while (microtime(true) < $until) {
            $st = @proc_get_status($process);
            if (!$st || !$st['running']) {
                return;
            }
            usleep(100000);
        }
        @proc_terminate($process, 9);
    }

    private static function lastLine(string $text): string
    {
        $lines = preg_split('/\R/', trim($text)) ?: [];
        $line = trim((string) end($lines));
        return mb_strimwidth($line, 0, 200, '...');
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
