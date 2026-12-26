<?php
declare(strict_types=1);

/**
 * Refresh token login panel ("Ingat perangkat ini").
 *
 * Sesi PHP (cookie panel_sid) tetap jadi "access token" berumur pendek -
 * idle timeout & session lifetime di Pengaturan > Umum masih berlaku untuk
 * sesi itu. Begitu sesi itu habis (idle, lifetime, file sesi terhapus GC,
 * PHP-FPM restart, browser menutup cookie sesi), Auth::enforceSessionPolicy()
 * memulihkannya diam-diam dari cookie panel_rt ini, tanpa admin harus login
 * ulang - selama refresh token belum kedaluwarsa (geser/sliding: dihitung
 * dari pemakaian terakhir) dan belum dicabut.
 *
 * Format cookie: "<selector 24 hex>:<validator 64 hex>". DB hanya menyimpan
 * SHA-256(validator). Lihat migrasi 2026121100_panel_refresh_tokens.sql untuk
 * alasan kolom pending_validator_enc/prev_token_hash.
 *
 * Semua akses DB dibungkus try/catch: tabel yang belum dimigrasi (kode sudah
 * di-deploy tapi `yp repair panel` belum jalan) hanya mematikan fitur ini,
 * tidak pernah membuat login/halaman panel error.
 */
final class RefreshTokenService
{
    public const COOKIE_NAME = 'panel_rt';
    private const DEFAULT_DAYS = 14;
    private const MAX_DAYS = 365;
    /** Berapa lama validator lama masih diterima setelah validator baru terbukti sampai ke browser (request paralel yang sudah terkirim). */
    private const PREV_GRACE_SECONDS = 120;

    /** Masa berlaku refresh token dalam hari (geser). 0 = fitur dimatikan. */
    public static function days(): int
    {
        $raw = '';
        try {
            $raw = SettingsService::get('session_refresh_days');
        } catch (Throwable) {
            // DB belum siap: pakai default .env
        }
        $days = $raw !== '' ? (int) $raw : Config::getInt('SESSION_REFRESH_DAYS', self::DEFAULT_DAYS);
        return max(0, min(self::MAX_DAYS, $days));
    }

    public static function enabled(): bool
    {
        return self::days() > 0 && self::appKey() !== null;
    }

    private static function appKey(): ?string
    {
        $hex = (string) Config::get('APP_KEY', '');
        return strlen($hex) === 64 && ctype_xdigit($hex) ? $hex : null;
    }

    private static function hash(string $validator): string
    {
        return hash('sha256', $validator);
    }

    /**
     * Token CSRF yang diturunkan dari refresh token (bukan acak per sesi),
     * supaya form yang sudah terbuka sebelum sesi PHP dipulihkan tetap
     * valid setelah pemulihan - tanpa ini, setiap pemulihan diam-diam akan
     * berujung "Sesi kedaluwarsa atau token keamanan tidak valid".
     */
    public static function csrfTokenFor(string $selector): ?string
    {
        $key = self::appKey();
        return $key === null ? null : hash_hmac('sha256', 'panel-csrf|' . $selector, $key);
    }

    /** @return array{0:string,1:string}|null [selector, validator] dari cookie */
    private static function readCookie(): ?array
    {
        $raw = $_COOKIE[self::COOKIE_NAME] ?? '';
        if (!is_string($raw) || !preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/D', $raw, $m)) {
            return null;
        }
        return [$m[1], $m[2]];
    }

    public static function hasCookie(): bool
    {
        return self::readCookie() !== null;
    }

    public static function currentSelector(): ?string
    {
        return self::readCookie()[0] ?? null;
    }

    private static function setCookie(string $value, int $expiresAt): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE_NAME, $value, [
            'expires' => $expiresAt,
            'path' => '/',
            'domain' => '',
            'secure' => Config::getBool('SESSION_SECURE_COOKIE', true),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::COOKIE_NAME] = $value;
    }

    public static function clearCookie(): void
    {
        if (!isset($_COOKIE[self::COOKIE_NAME])) {
            return;
        }
        self::setCookie('', time() - 42000);
        unset($_COOKIE[self::COOKIE_NAME]);
    }

    private static function expiresAtTimestamp(): int
    {
        return time() + self::days() * 86400;
    }

    /**
     * Membuat refresh token baru untuk login yang baru saja berhasil.
     * @return string|null selector, atau null kalau fitur mati/DB gagal
     */
    public static function issue(int $userId): ?string
    {
        if (!self::enabled()) {
            return null;
        }
        // Login ulang di browser yang sama: cabut token lama browser ini dulu
        // supaya tidak menumpuk baris yatim.
        self::revokeCurrent();

        $selector = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));
        $expires = self::expiresAtTimestamp();
        try {
            Database::app()->prepare(
                'INSERT INTO panel_refresh_tokens (user_id, selector, token_hash, user_agent, ip_address, last_used_at, expires_at)
                 VALUES (:u, :s, :h, :ua, :ip, NOW(), FROM_UNIXTIME(:exp))'
            )->execute([
                'u' => $userId,
                's' => $selector,
                'h' => self::hash($validator),
                'ua' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
                'ip' => Auth::clientIp(),
                'exp' => $expires,
            ]);
        } catch (Throwable $e) {
            error_log('[refresh-token] issue gagal: ' . $e->getMessage());
            return null;
        }
        self::setCookie($selector . ':' . $validator, $expires);
        self::maybePurgeExpired();
        return $selector;
    }

    /**
     * Memvalidasi cookie refresh token & memutar validatornya. Dipanggil
     * HANYA saat sesi PHP perlu dipulihkan (habis/hilang), bukan di setiap
     * request.
     *
     * @return array{user_id:int,selector:string,pending_hash:?string}|null
     */
    public static function consume(): ?array
    {
        if (!self::enabled()) {
            return null;
        }
        $cookie = self::readCookie();
        if ($cookie === null) {
            return null;
        }
        [$selector, $validator] = $cookie;
        $presented = self::hash($validator);

        try {
            $pdo = Database::app();
            $stmt = $pdo->prepare(
                'SELECT id, user_id, token_hash, pending_validator_enc, prev_token_hash,
                        UNIX_TIMESTAMP(rotated_at) AS rotated_ts, UNIX_TIMESTAMP(expires_at) AS expires_ts, revoked_at
                 FROM panel_refresh_tokens WHERE selector = :s LIMIT 1'
            );
            $stmt->execute(['s' => $selector]);
            $row = $stmt->fetch();

            if (!$row || $row['revoked_at'] !== null || (int) $row['expires_ts'] < time()) {
                self::clearCookie();
                return null;
            }

            if (hash_equals((string) $row['token_hash'], $presented)) {
                // Validator terkini: putar ke validator baru.
                $newValidator = bin2hex(random_bytes(32));
                $newHash = self::hash($newValidator);
                $expires = self::expiresAtTimestamp();
                $pdo->prepare(
                    'UPDATE panel_refresh_tokens
                        SET prev_token_hash = token_hash, token_hash = :h, pending_validator_enc = :enc,
                            rotated_at = NOW(), last_used_at = NOW(), expires_at = FROM_UNIXTIME(:exp),
                            ip_address = :ip
                      WHERE id = :id AND token_hash = :old'
                )->execute([
                    'h' => $newHash,
                    'enc' => EnvService::encrypt($newValidator),
                    'exp' => $expires,
                    'ip' => Auth::clientIp(),
                    'id' => $row['id'],
                    'old' => $row['token_hash'],
                ]);
                self::setCookie($selector . ':' . $newValidator, $expires);
                return ['user_id' => (int) $row['user_id'], 'selector' => $selector, 'pending_hash' => $newHash];
            }

            $prev = (string) ($row['prev_token_hash'] ?? '');
            if ($prev !== '' && hash_equals($prev, $presented)) {
                $pending = (string) ($row['pending_validator_enc'] ?? '');
                $withinGrace = (time() - (int) $row['rotated_ts']) <= self::PREV_GRACE_SECONDS;
                if ($pending !== '') {
                    // Validator baru belum pernah terlihat kembali dari browser
                    // (respons sebelumnya hilang, atau request paralel) - kirim
                    // ulang validator yang SAMA, jangan putar lagi.
                    $current = EnvService::decrypt($pending);
                    if ($current !== '') {
                        self::setCookie($selector . ':' . $current, (int) $row['expires_ts']);
                        $pdo->prepare('UPDATE panel_refresh_tokens SET last_used_at = NOW() WHERE id = :id')
                            ->execute(['id' => $row['id']]);
                        return ['user_id' => (int) $row['user_id'], 'selector' => $selector, 'pending_hash' => (string) $row['token_hash']];
                    }
                }
                if ($withinGrace) {
                    return ['user_id' => (int) $row['user_id'], 'selector' => $selector, 'pending_hash' => null];
                }
            }

            // Validator lama dipakai lagi setelah validator baru terbukti
            // diterima browser = cookie kemungkinan dicuri: cabut.
            $pdo->prepare('UPDATE panel_refresh_tokens SET revoked_at = NOW() WHERE id = :id')->execute(['id' => $row['id']]);
            ActivityLog::record((int) $row['user_id'], 'refresh_token_reuse', 'Refresh token lama dipakai ulang - token perangkat dicabut');
            self::clearCookie();
            return null;
        } catch (Throwable $e) {
            error_log('[refresh-token] consume gagal: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Dipanggil di setiap request selama ada validator yang "pending":
     * begitu browser mengirim balik validator baru, hapus salinan
     * terenkripsinya sehingga validator lama hanya berlaku sebentar lagi.
     */
    public static function confirmIfPending(string $pendingHash): bool
    {
        $cookie = self::readCookie();
        if ($cookie === null || !hash_equals($pendingHash, self::hash($cookie[1]))) {
            return false;
        }
        try {
            Database::app()->prepare(
                'UPDATE panel_refresh_tokens SET pending_validator_enc = NULL, rotated_at = NOW()
                  WHERE selector = :s AND token_hash = :h'
            )->execute(['s' => $cookie[0], 'h' => $pendingHash]);
        } catch (Throwable) {
            return false;
        }
        return true;
    }

    /** Dicabut saat logout dari browser ini. */
    public static function revokeCurrent(): void
    {
        $selector = self::currentSelector();
        if ($selector !== null) {
            try {
                Database::app()->prepare('UPDATE panel_refresh_tokens SET revoked_at = NOW() WHERE selector = :s AND revoked_at IS NULL')
                    ->execute(['s' => $selector]);
            } catch (Throwable) {
            }
        }
        self::clearCookie();
    }

    /** Ganti password / user dinonaktifkan / "Logout semua perangkat". */
    public static function revokeAllForUser(int $userId, ?string $exceptSelector = null): int
    {
        try {
            $sql = 'UPDATE panel_refresh_tokens SET revoked_at = NOW() WHERE user_id = :u AND revoked_at IS NULL';
            $params = ['u' => $userId];
            if ($exceptSelector !== null) {
                $sql .= ' AND selector != :s';
                $params['s'] = $exceptSelector;
            }
            $stmt = Database::app()->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }

    public static function revokeById(int $userId, int $id): void
    {
        try {
            Database::app()->prepare('UPDATE panel_refresh_tokens SET revoked_at = NOW() WHERE id = :id AND user_id = :u')
                ->execute(['id' => $id, 'u' => $userId]);
        } catch (Throwable) {
        }
    }

    /** @return array<int,array<string,mixed>> perangkat aktif milik user (untuk Pengaturan) */
    public static function listActiveForUser(int $userId): array
    {
        try {
            $stmt = Database::app()->prepare(
                'SELECT id, selector, user_agent, ip_address, created_at, last_used_at, expires_at
                   FROM panel_refresh_tokens
                  WHERE user_id = :u AND revoked_at IS NULL AND expires_at > NOW()
                  ORDER BY last_used_at DESC'
            );
            $stmt->execute(['u' => $userId]);
            return $stmt->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    private static function maybePurgeExpired(): void
    {
        if (random_int(1, 20) !== 1) {
            return;
        }
        try {
            Database::app()->exec(
                'DELETE FROM panel_refresh_tokens
                  WHERE expires_at < NOW() - INTERVAL 1 DAY
                     OR (revoked_at IS NOT NULL AND revoked_at < NOW() - INTERVAL 7 DAY)'
            );
        } catch (Throwable) {
        }
    }
}
