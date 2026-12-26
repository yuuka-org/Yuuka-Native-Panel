<?php
declare(strict_types=1);

/**
 * Firewall (UFW) & Fail2ban - Sistem > Firewall & Fail2ban.
 *
 * Semua perubahan lewat panel-exec.sh (security-fw / security-f2b), yang
 * memvalidasi ulang setiap argumen dan menolak menutup port SSH/panel.
 * Validasi di sini hanya lapisan pertama + pesan yang lebih jelas, ditambah
 * satu hal yang hanya diketahui PHP: IP admin yang sedang login tidak bisa
 * diblokir dari panel (mencegah mengunci diri sendiri).
 */
final class SecurityService
{
    public const JAILS = ['sshd', 'yuuka-panel', 'yuuka-wordpress', 'recidive'];

    /** Kunci pengaturan Fail2ban yang bisa diubah dari panel => [min, max]. */
    public const F2B_NUMERIC = [
        'MAXRETRY' => [1, 100],
        'WP_MAXRETRY' => [1, 200],
        'FINDTIME' => [60, 604800],
        'BANTIME' => [60, 31536000],
    ];
    public const F2B_TOGGLES = ['JAIL_SSHD', 'JAIL_PANEL', 'JAIL_WORDPRESS', 'JAIL_RECIDIVE'];

    private const STATUS_TIMEOUT = 30;
    private const CHANGE_TIMEOUT = 90;

    /**
     * @return array{ssh_ports:string[],panel_ports:string[],protected:string[],ufw_installed:bool,ufw_active:bool,ufw_default:string,rules:list<array{index:int,spec:string,label:string,protected:bool}>,f2b_installed:bool,f2b_active:bool,conf:array<string,string>,jails:array<string,array{failed:int,banned:int,total:int,ips:string[]}>,error:?string}
     */
    public static function status(): array
    {
        $st = [
            'ssh_ports' => [], 'panel_ports' => [], 'protected' => [],
            'ufw_installed' => false, 'ufw_active' => false, 'ufw_default' => '', 'rules' => [],
            'f2b_installed' => false, 'f2b_active' => false, 'conf' => [], 'jails' => [], 'error' => null,
        ];
        $res = Executor::run('security-status', [], null, self::STATUS_TIMEOUT);
        if (!$res['ok']) {
            $st['error'] = trim($res['output']) ?: 'Gagal membaca status firewall';
            return $st;
        }
        $words = static fn (string $v): array => array_values(array_filter(explode(' ', trim($v)), 'strlen'));
        $ruleIndex = 0;
        foreach (preg_split('/\R/', $res['output']) as $line) {
            [$key, $val] = array_pad(explode(':', $line, 2), 2, '');
            switch ($key) {
                case 'ssh_ports': $st['ssh_ports'] = $words($val); break;
                case 'panel_ports': $st['panel_ports'] = $words($val); break;
                case 'protected': $st['protected'] = $words($val); break;
                case 'ufw': $st['ufw_installed'] = $val === '1'; break;
                case 'ufw_active': $st['ufw_active'] = $val === '1'; break;
                case 'ufw_default': $st['ufw_default'] = $val; break;
                case 'rule':
                    $st['rules'][] = ['index' => $ruleIndex++, 'spec' => $val, 'label' => preg_replace('/^ufw /', '', $val), 'protected' => false];
                    break;
                case 'f2b': $st['f2b_installed'] = $val === '1'; break;
                case 'f2b_active': $st['f2b_active'] = $val === '1'; break;
                case 'conf':
                    [$k, $v] = array_pad(explode('=', $val, 2), 2, '');
                    $st['conf'][$k] = $v;
                    break;
                case 'jail':
                    $p = explode('|', $val);
                    if (count($p) === 5 && preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $p[0])) {
                        $st['jails'][$p[0]] = [
                            'failed' => (int) $p[1], 'banned' => (int) $p[2], 'total' => (int) $p[3],
                            'ips' => array_values(array_filter($words($p[4]), static fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false)),
                        ];
                    }
                    break;
            }
        }
        foreach ($st['rules'] as &$rule) {
            $rule['protected'] = self::ruleIsProtected($rule['spec'], $st['protected']);
        }
        unset($rule);
        return $st;
    }

    /** Sama dengan cek di panel-exec.sh (hanya untuk menyembunyikan tombol hapus). */
    private static function ruleIsProtected(string $spec, array $protected): bool
    {
        if (!preg_match('/^ufw (allow|limit) /', $spec) || str_contains($spec, ' from ')) {
            return false;
        }
        if (str_contains($spec, 'OpenSSH')) {
            return true;
        }
        foreach ($protected as $port) {
            if (preg_match('/(^|[^0-9])' . preg_quote($port, '/') . '(\/|$| )/', $spec)) {
                return true;
            }
        }
        return false;
    }

    public static function validCidr(string $value): bool
    {
        if (!preg_match('#^([0-9a-fA-F:.]{2,45})(?:/([0-9]{1,3}))?$#D', $value, $m)) {
            return false;
        }
        $isV6 = filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        $isV4 = filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if (!$isV4 && !$isV6) {
            return false;
        }
        return !isset($m[2]) || (int) $m[2] <= ($isV6 ? 128 : 32);
    }

    /** Apakah $ip termasuk dalam $cidr (IPv4/IPv6). */
    public static function cidrContains(string $cidr, string $ip): bool
    {
        [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $a = @inet_pton($net);
        $b = @inet_pton($ip);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($a) * 8 : (int) $bits;
        $full = intdiv($bits, 8);
        if (substr($a, 0, $full) !== substr($b, 0, $full)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$full]) & $mask) === (ord($b[$full]) & $mask);
    }

    private static function guardOwnIp(string $cidr): void
    {
        $own = Auth::clientIp();
        if (filter_var($own, FILTER_VALIDATE_IP) !== false && self::cidrContains($cidr, $own)) {
            throw new InvalidArgumentException("IP Anda sendiri ({$own}) termasuk dalam {$cidr} - aturan ini akan memutus akses Anda ke panel.");
        }
    }

    private static function exec(string $op, array $args, ?int $userId, string $logAction, string $logDesc): string
    {
        $res = Executor::run($op, $args, null, self::CHANGE_TIMEOUT);
        $out = trim($res['output']);
        if (!$res['ok']) {
            $line = preg_replace('/^ERROR:\s*/', '', (string) (array_slice(preg_split('/\R/', $out), -1)[0] ?? ''));
            throw new RuntimeException($line !== '' ? $line : 'Perintah keamanan gagal');
        }
        ActivityLog::record($userId, $logAction, $logDesc);
        return $out;
    }

    public static function firewallToggle(bool $enable, ?int $userId): void
    {
        self::exec('security-fw', [$enable ? 'enable' : 'disable'], $userId, 'security.firewall', $enable ? 'Firewall diaktifkan' : 'Firewall dimatikan');
    }

    public static function addRule(string $action, string $port, string $proto, string $from, ?int $userId): void
    {
        if (!in_array($action, ['allow', 'deny'], true)) {
            throw new InvalidArgumentException('Aksi tidak valid');
        }
        $port = strtolower(trim($port));
        $from = trim($from);
        if ($port === '' || $port === 'any') {
            $port = 'any';
        } elseif (!preg_match('/^[0-9]{1,5}(:[0-9]{1,5})?$/D', $port)) {
            throw new InvalidArgumentException('Port harus angka (mis. 8080) atau rentang (mis. 3000:3100)');
        }
        if (!in_array($proto, ['', 'tcp', 'udp'], true)) {
            throw new InvalidArgumentException('Protokol tidak valid');
        }
        if ($from !== '' && !self::validCidr($from)) {
            throw new InvalidArgumentException('IP / CIDR sumber tidak valid');
        }
        if ($action === 'deny' && $from !== '') {
            self::guardOwnIp($from);
        }
        $spec = $port === 'any' ? 'any' : ($proto !== '' ? "{$port}/{$proto}" : $port);
        $args = [$action, $spec];
        if ($from !== '') {
            $args[] = $from;
        }
        self::exec('security-fw', $args, $userId, 'security.firewall', "{$action} {$spec}" . ($from !== '' ? " dari {$from}" : ''));
    }

    public static function deleteRule(int $index, string $spec, ?int $userId): void
    {
        if ($index < 0 || $index > 9999 || !preg_match("#^ufw [A-Za-z0-9 ./:'_-]{1,200}$#D", $spec)) {
            throw new InvalidArgumentException('Aturan tidak valid');
        }
        self::exec('security-fw', ['delete', (string) $index, $spec], $userId, 'security.firewall', 'Hapus aturan: ' . substr($spec, 4));
    }

    /** @param array<string,string> $values */
    public static function saveFail2banSettings(array $values, array $current, ?int $userId): int
    {
        $changes = [];
        foreach (self::F2B_NUMERIC as $key => [$min, $max]) {
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $v = trim((string) $values[$key]);
            if (!preg_match('/^[0-9]{1,8}$/D', $v) || (int) $v < $min || (int) $v > $max) {
                throw new InvalidArgumentException("Nilai {$key} harus {$min}-{$max}");
            }
            $v = (string) (int) $v;
            if (($current[$key] ?? '') !== $v) {
                $changes[$key] = $v;
            }
        }
        foreach (self::F2B_TOGGLES as $key) {
            $v = !empty($values[$key]) ? '1' : '0';
            if (($current[$key] ?? '') !== $v) {
                $changes[$key] = $v;
            }
        }
        foreach ($changes as $key => $v) {
            self::exec('security-f2b', ['set', $key, $v], $userId, 'security.fail2ban', "{$key}={$v}");
        }
        return count($changes);
    }

    public static function whitelist(bool $add, string $cidr, ?int $userId): void
    {
        $cidr = trim($cidr);
        if (!self::validCidr($cidr)) {
            throw new InvalidArgumentException('IP / CIDR tidak valid');
        }
        self::exec('security-f2b', [$add ? 'ignore-add' : 'ignore-del', $cidr], $userId, 'security.fail2ban', ($add ? 'Whitelist + ' : 'Whitelist - ') . $cidr);
    }

    public static function ban(string $jail, string $ip, ?int $userId): void
    {
        $ip = trim($ip);
        if (!in_array($jail, self::JAILS, true)) {
            throw new InvalidArgumentException('Jail tidak valid');
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('IP tidak valid');
        }
        self::guardOwnIp($ip);
        self::exec('security-f2b', ['ban', $jail, $ip], $userId, 'security.fail2ban', "Blokir {$ip} ({$jail})");
    }

    public static function unban(string $jail, string $ip, ?int $userId): void
    {
        if ($jail !== 'all' && !in_array($jail, self::JAILS, true)) {
            throw new InvalidArgumentException('Jail tidak valid');
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('IP tidak valid');
        }
        self::exec('security-f2b', ['unban', $jail, $ip], $userId, 'security.fail2ban', "Buka blokir {$ip} ({$jail})");
    }
}
