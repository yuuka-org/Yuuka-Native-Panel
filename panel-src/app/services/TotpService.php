<?php
declare(strict_types=1);

/**
 * Autentikasi dua faktor: TOTP (RFC 6238 - SHA1, 6 digit, 30 detik; cocok
 * dengan Google Authenticator, Authy, Microsoft Authenticator, 1Password,
 * Bitwarden, Aegis) + kode cadangan sekali pakai.
 *
 * - Secret 160-bit dari random_bytes(), disimpan terenkripsi AES-256-GCM
 *   dengan APP_KEY (EnvService) - dump database saja tidak cukup untuk
 *   membuat kode.
 * - Anti-replay: time-step terakhir yang berhasil disimpan; kode dari step
 *   yang sama atau lebih lama ditolak (UPDATE bersyarat, aman dari race).
 * - Kode cadangan: 10 x 10 karakter (~50 bit), disimpan sebagai
 *   HMAC-SHA256 berkunci turunan APP_KEY, ditandai terpakai secara atomik.
 */
final class TotpService
{
    private const DIGITS = 6;
    private const PERIOD = 30;
    /** Toleransi jam: 1 step sebelum/sesudah (±30 detik). */
    private const WINDOW = 1;
    private const BACKUP_CODE_COUNT = 10;
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    /** Tanpa 0/O/1/I/L supaya mudah dibaca & diketik. */
    private const BACKUP_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function isEnabled(int $userId): bool
    {
        $stmt = Database::app()->prepare('SELECT totp_enabled_at IS NOT NULL FROM panel_users WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    /** otpauth:// URI untuk QR code aplikasi authenticator. */
    public static function provisioningUri(string $secret, string $username): string
    {
        $issuer = trim(SettingsService::get('panel_login_title', 'Yuuka Server Panel')) ?: 'Yuuka Server Panel';
        $host = (string) (gethostname() ?: '');
        $label = $issuer . ':' . $username . ($host !== '' ? '@' . $host : '');
        return 'otpauth://totp/' . rawurlencode($label)
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    /** Kode 6 digit untuk secret pada time-step tertentu. */
    public static function codeAt(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);
        return str_pad((string) ($value % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function currentStep(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    /**
     * Time-step yang cocok dengan $code dalam jendela toleransi (lebih baru
     * dari $lastStep), atau null.
     */
    public static function matchStep(string $secret, string $code, ?int $lastStep = null, ?int $time = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{' . self::DIGITS . '}$/D', $code)) {
            return null;
        }
        $now = self::currentStep($time);
        for ($i = -self::WINDOW; $i <= self::WINDOW; $i++) {
            $step = $now + $i;
            if ($lastStep !== null && $step <= $lastStep) {
                continue;
            }
            if (hash_equals(self::codeAt($secret, $step), $code)) {
                return $step;
            }
        }
        return null;
    }

    /**
     * Verifikasi kode saat setup (secret belum tersimpan). Mengembalikan
     * time-step kode itu (disimpan sebagai totp_last_step supaya kode yang
     * sama tidak bisa dipakai lagi untuk login), atau null kalau salah.
     */
    public static function verifySetupCode(string $secret, string $code): ?int
    {
        return self::matchStep($secret, $code);
    }

    /**
     * Verifikasi kode TOTP ATAU kode cadangan untuk user dengan 2FA aktif.
     * @return 'totp'|'backup'|null
     */
    public static function verifyForUser(int $userId, string $input): ?string
    {
        $stmt = Database::app()->prepare(
            'SELECT totp_secret_enc, totp_last_step FROM panel_users WHERE id = :id AND totp_enabled_at IS NOT NULL'
        );
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $input = trim($input);
        if (preg_match('/^\d[\d\s]*$/D', $input)) {
            $secret = EnvService::decrypt((string) $row['totp_secret_enc']);
            if ($secret === '') {
                return null;
            }
            $lastStep = $row['totp_last_step'] !== null ? (int) $row['totp_last_step'] : null;
            $step = self::matchStep($secret, $input, $lastStep);
            if ($step === null) {
                return null;
            }
            // Atomic: only one request can claim this step (replay / race).
            $upd = Database::app()->prepare(
                'UPDATE panel_users SET totp_last_step = :s
                 WHERE id = :id AND (totp_last_step IS NULL OR totp_last_step < :s2)'
            );
            $upd->execute(['s' => $step, 's2' => $step, 'id' => $userId]);
            return $upd->rowCount() === 1 ? 'totp' : null;
        }
        return self::consumeBackupCode($userId, $input) ? 'backup' : null;
    }

    /**
     * Aktifkan 2FA (setelah kode setup terverifikasi). Mengembalikan kode
     * cadangan baru dalam bentuk teks (hanya ditampilkan sekali).
     * @return string[]
     */
    public static function enable(int $userId, string $secret, int $usedStep): array
    {
        if (!preg_match('/^[A-Z2-7]{32}$/D', $secret)) {
            throw new InvalidArgumentException('Secret 2FA tidak valid');
        }
        $pdo = Database::app();
        $pdo->prepare(
            'UPDATE panel_users SET totp_secret_enc = :s, totp_enabled_at = NOW(), totp_last_step = :step WHERE id = :id'
        )->execute(['s' => EnvService::encrypt($secret), 'step' => $usedStep, 'id' => $userId]);
        return self::regenerateBackupCodes($userId);
    }

    public static function disable(int $userId): void
    {
        $pdo = Database::app();
        $pdo->prepare('UPDATE panel_users SET totp_secret_enc = NULL, totp_enabled_at = NULL, totp_last_step = NULL WHERE id = :id')
            ->execute(['id' => $userId]);
        $pdo->prepare('DELETE FROM panel_user_backup_codes WHERE user_id = :id')->execute(['id' => $userId]);
    }

    /** @return string[] kode cadangan baru (yang lama tidak berlaku lagi) */
    public static function regenerateBackupCodes(int $userId): array
    {
        $pdo = Database::app();
        $codes = [];
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM panel_user_backup_codes WHERE user_id = :id')->execute(['id' => $userId]);
            $ins = $pdo->prepare('INSERT INTO panel_user_backup_codes (user_id, code_hash) VALUES (:u, :h)');
            while (count($codes) < self::BACKUP_CODE_COUNT) {
                $raw = '';
                for ($i = 0; $i < 10; $i++) {
                    $raw .= self::BACKUP_ALPHABET[random_int(0, strlen(self::BACKUP_ALPHABET) - 1)];
                }
                if (isset($codes[$raw])) {
                    continue;
                }
                $ins->execute(['u' => $userId, 'h' => self::backupHash($raw)]);
                $codes[$raw] = substr($raw, 0, 5) . '-' . substr($raw, 5);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return array_values($codes);
    }

    public static function remainingBackupCodes(int $userId): int
    {
        $stmt = Database::app()->prepare('SELECT COUNT(*) FROM panel_user_backup_codes WHERE user_id = :id AND used_at IS NULL');
        $stmt->execute(['id' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    private static function consumeBackupCode(int $userId, string $input): bool
    {
        $normalized = strtoupper(preg_replace('/[\s-]+/', '', $input) ?? '');
        if (!preg_match('/^[' . self::BACKUP_ALPHABET . ']{10}$/D', $normalized)) {
            return false;
        }
        $stmt = Database::app()->prepare(
            'UPDATE panel_user_backup_codes SET used_at = NOW()
             WHERE user_id = :u AND code_hash = :h AND used_at IS NULL'
        );
        $stmt->execute(['u' => $userId, 'h' => self::backupHash($normalized)]);
        return $stmt->rowCount() === 1;
    }

    private static function backupHash(string $normalized): string
    {
        $appKey = (string) Config::get('APP_KEY', '');
        if (strlen($appKey) !== 64) {
            throw new RuntimeException('APP_KEY tidak valid');
        }
        $key = hash_hmac('sha256', 'yuuka-2fa-backup-codes', hex2bin($appKey), true);
        return hash_hmac('sha256', $normalized, $key);
    }

    private static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    private static function base32Decode(string $text): string
    {
        $text = strtoupper(rtrim($text, '='));
        $bits = '';
        foreach (str_split($text) as $c) {
            $pos = strpos(self::BASE32, $c);
            if ($pos === false) {
                return '';
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
