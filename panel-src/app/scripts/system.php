<?php
declare(strict_types=1);

/**
 * Low-level, read-only system statistics. These read directly from /proc
 * and PHP's own runtime (no shell invocation, no privilege needed) - the
 * one exception is service status, which is routed through Executor for
 * a consistent, audited privilege boundary even though the underlying
 * `systemctl is-active` query itself does not require root.
 */

function sys_cpu_usage_percent(): float
{
    $read = static function (): ?array {
        $line = @file('/proc/stat')[0] ?? null;
        if ($line === null) {
            return null;
        }
        $parts = preg_split('/\s+/', trim($line));
        array_shift($parts); // remove "cpu"
        return array_map('intval', $parts);
    };

    $first = $read();
    if ($first === null) {
        return 0.0;
    }
    usleep(150000);
    $second = $read();
    if ($second === null) {
        return 0.0;
    }

    $idle1 = $first[3] + ($first[4] ?? 0);
    $idle2 = $second[3] + ($second[4] ?? 0);
    $total1 = array_sum($first);
    $total2 = array_sum($second);

    $totalDelta = $total2 - $total1;
    $idleDelta = $idle2 - $idle1;

    if ($totalDelta <= 0) {
        return 0.0;
    }
    return round((1 - $idleDelta / $totalDelta) * 100, 1);
}

/** @return array{total_mb:int, used_mb:int, free_mb:int, percent:float} */
function sys_ram_usage(): array
{
    $meminfo = @file('/proc/meminfo');
    if ($meminfo === false) {
        return ['total_mb' => 0, 'used_mb' => 0, 'free_mb' => 0, 'percent' => 0.0];
    }

    $values = [];
    foreach ($meminfo as $line) {
        if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
            $values[$m[1]] = (int) $m[2];
        }
    }

    $totalKb = $values['MemTotal'] ?? 0;
    $availableKb = $values['MemAvailable'] ?? ($values['MemFree'] ?? 0);
    $usedKb = max(0, $totalKb - $availableKb);

    return [
        'total_mb' => intdiv($totalKb, 1024),
        'used_mb' => intdiv($usedKb, 1024),
        'free_mb' => intdiv($availableKb, 1024),
        'percent' => $totalKb > 0 ? round($usedKb / $totalKb * 100, 1) : 0.0,
    ];
}

/**
 * Reads root filesystem usage via Executor (`df`) rather than PHP's
 * disk_total_space()/disk_free_space(), because the panel PHP-FPM pool's
 * open_basedir does not include '/' (see modules/panel.sh).
 *
 * @return array{total_gb:float, used_gb:float, free_gb:float, percent:float}
 */
function sys_disk_usage(): array
{
    $result = Executor::run('disk-usage', [], null, 10);
    if (!$result['ok']) {
        return ['total_gb' => 0.0, 'used_gb' => 0.0, 'free_gb' => 0.0, 'percent' => 0.0];
    }

    $parts = preg_split('/\s+/', trim($result['output']));
    $total = (float) ($parts[0] ?? 0);
    $used = (float) ($parts[1] ?? 0);
    $avail = (float) ($parts[2] ?? 0);

    return [
        'total_gb' => round($total / 1073741824, 1),
        'used_gb' => round($used / 1073741824, 1),
        'free_gb' => round($avail / 1073741824, 1),
        'percent' => $total > 0 ? round($used / $total * 100, 1) : 0.0,
    ];
}

/** @return array{0:float,1:float,2:float} 1/5/15 minute load average */
function sys_load_average(): array
{
    $load = sys_getloadavg();
    return $load !== false ? $load : [0.0, 0.0, 0.0];
}

function sys_uptime_seconds(): int
{
    $content = @file_get_contents('/proc/uptime');
    if ($content === false) {
        return 0;
    }
    return (int) explode(' ', trim($content))[0];
}

function sys_uptime_human(): string
{
    $seconds = sys_uptime_seconds();
    $days = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $minutes = intdiv($seconds % 3600, 60);
    return "{$days}h {$hours}j {$minutes}m";
}

/** Distro name (e.g. "Ubuntu 22.04.4 LTS") - read once per page load, not part of the 5s AJAX refresh. */
function sys_os_pretty_name(): string
{
    $lines = @file('/etc/os-release');
    if ($lines !== false) {
        foreach ($lines as $line) {
            if (preg_match('/^PRETTY_NAME="?([^"\n]+)"?/', $line, $m)) {
                return trim($m[1]);
            }
        }
    }
    return php_uname('s');
}

function sys_kernel_version(): string
{
    return php_uname('r');
}

function sys_service_status(string $serviceName): string
{
    if (!Validator::serviceName($serviceName)) {
        return 'unknown';
    }
    $result = Executor::run('service-status', [$serviceName], null, 10);
    $status = strtolower(trim($result['output']));
    return in_array($status, ['active', 'inactive', 'failed', 'activating'], true) ? $status : 'unknown';
}

/**
 * Restarts a whitelisted system service. Deferred (~1s) and run in its own
 * systemd unit server-side (panel-exec.sh's op_service_restart) rather than
 * synchronously in this request - restarting the panel's OWN PHP-FPM pool
 * is one of the services this can target, so this call may return
 * successfully for a request whose own worker process is about to be
 * killed. Callers that trigger this from a POST handler should send their
 * response and call fastcgi_finish_request() BEFORE calling this, not
 * after, so the client is guaranteed to have the full response already.
 */
function sys_service_restart(string $serviceName): bool
{
    if (!Validator::serviceName($serviceName)) {
        throw new InvalidArgumentException('Service tidak dikenal');
    }
    $result = Executor::run('service-restart', [$serviceName], null, 90);
    if (!$result['ok']) {
        throw new RuntimeException('Gagal menjadwalkan restart: ' . $result['output']);
    }
    return true;
}

/**
 * Restarts EVERY PM2-managed Node.js app at once - PM2 isn't a systemd
 * service, so this is deliberately separate from sys_service_restart()
 * above (which only ever targets systemctl-managed units). Runs
 * synchronously (unlike a systemd service restart, this never touches the
 * panel's own PHP-FPM pool, so there's no self-kill risk requiring
 * fastcgi_finish_request()/backgrounding).
 */
function sys_pm2_restart_all(): bool
{
    $result = Executor::run('pm2-restart-all', [], null, 180);
    if (!$result['ok']) {
        throw new RuntimeException('Gagal restart semua aplikasi Node.js: ' . $result['output']);
    }
    return true;
}

/** Parses the `key:value` per-line output panel-exec.sh's installer-* ops emit. */
function sys_parse_kv_lines(string $output): array
{
    $data = [];
    foreach (explode("\n", $output) as $line) {
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $data[substr($line, 0, $pos)] = trim(substr($line, $pos + 1));
    }
    return $data;
}

/** @return array{commit:string,commit_date:string,nginx:string,mariadb:string,cloudflared:string} */
function sys_installer_version_info(): array
{
    $result = Executor::run('installer-version-info', [], null, 15);
    $data = $result['ok'] ? sys_parse_kv_lines($result['output']) : [];
    return [
        'commit' => $data['commit'] ?? '',
        'commit_date' => $data['commit_date'] ?? '',
        'nginx' => $data['nginx'] ?? '',
        'mariadb' => $data['mariadb'] ?? '',
        'cloudflared' => $data['cloudflared'] ?? '',
    ];
}

/** @return array{ok:bool,behind:int} ok=false means the check itself failed (network/git), not "0 behind". */
function sys_installer_check_update(): array
{
    $result = Executor::run('installer-check-update', [], null, 90);
    if (!$result['ok']) {
        return ['ok' => false, 'behind' => 0];
    }
    $data = sys_parse_kv_lines($result['output']);
    return ['ok' => true, 'behind' => (int) ($data['behind'] ?? 0)];
}

/** "active" while an update is currently running, "inactive"/"" otherwise. */
function sys_installer_self_update_status(): string
{
    $result = Executor::run('installer-self-update-status', [], null, 10);
    return trim($result['output']);
}

/**
 * Triggers the background self-update (runs update.sh - see panel-exec.sh's
 * op_installer_self_update for why this calls update.sh itself rather than
 * reimplementing its steps). Returns immediately; the caller polls
 * sys_installer_self_update_status() / LogService::selfUpdateLog() for
 * progress, it does not wait for completion.
 */
function sys_installer_self_update(): void
{
    $result = Executor::run('installer-self-update', [], null, 120);
    if (!$result['ok']) {
        throw new RuntimeException('Gagal memulai update: ' . $result['output']);
    }
}
