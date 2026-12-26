<?php
declare(strict_types=1);

final class Auth
{
    /**
     * Rate limit login (jendela LOCKOUT_WINDOW_SECONDS):
     *  - MAX_ATTEMPTS gagal untuk pasangan username + IP -> pasangan itu dikunci;
     *  - MAX_ATTEMPTS_PER_IP gagal dari satu IP (username apa pun) -> IP itu
     *    dikunci (password spraying, walau Fail2ban tidak terpasang).
     * Sengaja TIDAK ada kunci per username lintas IP: kalau ada, siapa pun
     * bisa mengunci akun admin dari luar hanya dengan salah password 5x.
     * Serangan terdistribusi ke satu akun ditahan bcrypt + 2FA + Fail2ban.
     */
    private const MAX_ATTEMPTS = 5;
    private const MAX_ATTEMPTS_PER_IP = 20;
    private const LOCKOUT_WINDOW_SECONDS = 900; // 15 minutes
    private const REGEN_INTERVAL_SECONDS = 300;
    /** How long a regenerated-away session id still forwards to its replacement. */
    private const REGEN_GRACE_SECONDS = 60;
    /** Password benar, kode 2FA belum: berapa lama langkah kode boleh diisi. */
    private const TWO_FACTOR_PENDING_SECONDS = 300;
    /** Salah kode berapa kali sebelum harus mengulang dari password. */
    private const TWO_FACTOR_MAX_TRIES = 5;

    /** @return array{id:int,username:string,email:string,role:string}|null */
    public static function user(): ?array
    {
        return $_SESSION['user'] ?? null;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            self::denyUnauthenticated(self::loginRedirectSuffix());
        }
        self::enforceTwoFactorEnrollment();
    }

    /**
     * Builds the "?redirect=..." suffix for bouncing to /login, so the
     * admin lands back on whatever page they were actually on (instead of
     * always the dashboard) after logging back in - used both when
     * requireLogin() finds no session at all, and when
     * enforceSessionPolicy() below ends an idle/expired one mid-page.
     *
     * Only remembers a target for a plain top-level GET navigation - never
     * for a POST (the original request body would be lost anyway; landing
     * back on a form's own action URL via GET could render confusingly)
     * or an AJAX/fetch call (background polls like ajax_stats.php or File
     * Manager's fragment loader would otherwise silently clobber the
     * return target with a bare JSON/HTML-fragment endpoint instead of
     * whatever real page the admin is actually looking at).
     */
    private static function loginRedirectSuffix(): string
    {
        $isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
        $returnTo = $_SERVER['REQUEST_URI'] ?? '';
        if ($isAjax || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || !self::isSafeRedirectTarget($returnTo)) {
            return '';
        }
        return '?redirect=' . urlencode($returnTo);
    }

    /**
     * A same-origin relative path only - never an absolute URL, and never
     * a protocol-relative one either ("//evil.com" is parsed by browsers
     * as an absolute URL to a different host despite starting with a
     * single "looks-relative" slash) - this is the sole gate before a
     * user-influenced value is ever echoed into the login form or used as
     * a redirect Location, closing the open-redirect risk that always
     * comes with a "return to where you came from" feature.
     */
    public static function isSafeRedirectTarget(string $value): bool
    {
        return $value !== '' && $value[0] === '/' && !str_starts_with($value, '//') && !str_starts_with($value, '/\\');
    }

    public static function clientIp(): string
    {
        // Only trust CF-Connecting-IP when the request actually came through
        // Cloudflare's real_ip_module (nginx already rewrote REMOTE_ADDR by
        // then); never trust client-supplied X-Forwarded-For directly here.
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    public static function isRateLimited(string $username): bool
    {
        $ip = self::clientIp();
        $pdo = Database::app();

        $stmt = $pdo->prepare(
            'SELECT COUNT(*) AS per_ip, COALESCE(SUM(username = :u), 0) AS per_pair
             FROM login_attempts
             WHERE ip_address = :ip
               AND success = 0
               AND attempted_at > (NOW() - INTERVAL :window SECOND)'
        );
        $stmt->execute(['u' => $username, 'ip' => $ip, 'window' => self::LOCKOUT_WINDOW_SECONDS]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['per_ip' => 0, 'per_pair' => 0];
        return (int) $row['per_pair'] >= self::MAX_ATTEMPTS
            || (int) $row['per_ip'] >= self::MAX_ATTEMPTS_PER_IP;
    }

    /**
     * Satu baris per login / kode 2FA gagal untuk jail Fail2ban "yuuka-panel"
     * (Sistem > Keamanan Server). Hanya waktu + IP yang sudah divalidasi -
     * username tidak pernah ditulis, jadi isinya tidak bisa dipakai untuk
     * menyelipkan IP orang lain ke regex Fail2ban. Gagal menulis tidak boleh
     * menggagalkan login.
     */
    private static function logAuthFailure(): void
    {
        $ip = self::clientIp();
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return;
        }
        $line = date('Y-m-d\TH:i:sP') . ' yuuka-panel-auth-fail ip=' . $ip . "\n";
        @file_put_contents(LOG_PATH . '/auth-fail.log', $line, FILE_APPEND | LOCK_EX);
    }

    private static function recordAttempt(string $username, bool $success): void
    {
        if (!$success) {
            self::logAuthFailure();
        }
        $stmt = Database::app()->prepare(
            'INSERT INTO login_attempts (username, ip_address, success) VALUES (:u, :ip, :s)'
        );
        $stmt->execute(['u' => $username, 'ip' => self::clientIp(), 's' => $success ? 1 : 0]);
    }

    public static function attempt(string $username, string $password, bool $remember = false): bool
    {
        if (self::isRateLimited($username)) {
            // Tetap dihitung Fail2ban: bot yang terus mencoba selama terkunci
            // akhirnya diblokir di firewall/Nginx.
            self::logAuthFailure();
            flash('error', 'Terlalu banyak percobaan login gagal. Coba lagi dalam beberapa menit.');
            return false;
        }

        $stmt = Database::app()->prepare(
            'SELECT id, username, email, password_hash, role, is_active FROM panel_users WHERE username = :u LIMIT 1'
        );
        $stmt->execute(['u' => $username]);
        $row = $stmt->fetch();

        if (!$row || !$row['is_active'] || !password_verify($password, $row['password_hash'])) {
            self::recordAttempt($username, false);
            ActivityLog::record(null, 'login_failed', "Login gagal untuk username: {$username}");
            flash('error', 'Username atau password salah.');
            return false;
        }

        // Regenerate the session id on every successful login to prevent
        // session fixation. Hard delete (not the grace variant) is right
        // here: the pre-login id was never authenticated, so nothing
        // in-flight can legitimately still need it.
        session_regenerate_id(true);

        if (TotpService::isEnabled((int) $row['id'])) {
            // Password benar tapi BELUM login: sesi hanya menyimpan "menunggu
            // kode 2FA" (tanpa data user), Auth::check() tetap false sampai
            // completeTwoFactor() menerima kode yang benar.
            unset($_SESSION['user']);
            $_SESSION['2fa_pending'] = [
                'user_id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'remember' => $remember,
                'started_at' => time(),
                'tries' => 0,
            ];
            ActivityLog::record((int) $row['id'], 'login_password_ok', 'Password benar, menunggu kode 2FA');
            return true;
        }

        self::completeLogin($row, $remember, '');
        return true;
    }

    /** Password sudah benar dan login menunggu kode 2FA? */
    public static function twoFactorPending(): bool
    {
        $p = $_SESSION['2fa_pending'] ?? null;
        if (!is_array($p)) {
            return false;
        }
        if ((time() - (int) ($p['started_at'] ?? 0)) > self::TWO_FACTOR_PENDING_SECONDS) {
            unset($_SESSION['2fa_pending']);
            return false;
        }
        return true;
    }

    public static function twoFactorPendingUsername(): string
    {
        return (string) ($_SESSION['2fa_pending']['username'] ?? '');
    }

    public static function cancelTwoFactor(): void
    {
        unset($_SESSION['2fa_pending']);
    }

    /**
     * Langkah kedua login: kode TOTP (6 digit) atau kode cadangan.
     * Kegagalan dihitung ke login_attempts (rate limit yang sama dengan
     * password) dan ke batas percobaan per login.
     */
    public static function completeTwoFactor(string $code): bool
    {
        if (!self::twoFactorPending()) {
            flash('error', 'Langkah verifikasi 2FA sudah kedaluwarsa, silakan login ulang.');
            return false;
        }
        $pending = $_SESSION['2fa_pending'];
        $userId = (int) $pending['user_id'];
        $username = (string) $pending['username'];

        if (self::isRateLimited($username)) {
            unset($_SESSION['2fa_pending']);
            flash('error', 'Terlalu banyak percobaan login gagal. Coba lagi dalam beberapa menit.');
            return false;
        }

        $method = TotpService::verifyForUser($userId, $code);
        if ($method === null) {
            self::recordAttempt($username, false);
            ActivityLog::record($userId, 'login_2fa_failed', 'Kode 2FA salah');
            $_SESSION['2fa_pending']['tries'] = (int) $pending['tries'] + 1;
            if ($_SESSION['2fa_pending']['tries'] >= self::TWO_FACTOR_MAX_TRIES) {
                unset($_SESSION['2fa_pending']);
                flash('error', 'Kode 2FA salah terlalu sering, silakan login ulang.');
            } else {
                flash('error', 'Kode 2FA salah atau sudah dipakai.');
            }
            return false;
        }

        $stmt = Database::app()->prepare(
            'SELECT id, username, email, role, is_active FROM panel_users WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch();
        unset($_SESSION['2fa_pending']);
        if (!$row || !$row['is_active']) {
            flash('error', 'Akun tidak aktif.');
            return false;
        }

        session_regenerate_id(true);
        self::completeLogin($row, (bool) $pending['remember'], $method);

        if ($method === 'backup') {
            $left = TotpService::remainingBackupCodes($userId);
            flash('warning', "Login memakai kode cadangan. Sisa kode cadangan: {$left}."
                . ($left <= 3 ? ' Buat kode cadangan baru di Pengaturan.' : ''));
        }
        return true;
    }

    /**
     * @param array{id:int|string,username:string,email:string,role:string} $row
     * @param ''|'totp'|'backup' $twoFactorMethod
     */
    private static function completeLogin(array $row, bool $remember, string $twoFactorMethod): void
    {
        self::recordAttempt((string) $row['username'], true);

        self::establishSession($row);

        if ($remember) {
            $selector = RefreshTokenService::issue((int) $row['id']);
            self::bindRefreshToken($selector, null);
        } else {
            // "Ingat perangkat" tidak dicentang: pastikan token lama di
            // browser ini (dari login sebelumnya) ikut tidak berlaku.
            RefreshTokenService::revokeCurrent();
        }

        $update = Database::app()->prepare(
            'UPDATE panel_users SET last_login_at = NOW(), last_login_ip = :ip WHERE id = :id'
        );
        $update->execute(['ip' => self::clientIp(), 'id' => $row['id']]);

        $via = match ($twoFactorMethod) {
            'totp' => ' dengan 2FA',
            'backup' => ' dengan kode cadangan 2FA',
            default => '',
        };
        ActivityLog::record((int) $row['id'], 'login_success', 'Login berhasil' . $via . ($remember ? ' (ingat perangkat)' : ''));
    }

    /** @param array{id:int|string,username:string,email:string,role:string} $row */
    private static function establishSession(array $row): void
    {
        $now = time();
        $_SESSION['user'] = [
            'id' => (int) $row['id'],
            'username' => $row['username'],
            'email' => $row['email'],
            'role' => $row['role'],
        ];
        $_SESSION['last_activity'] = $now;
        $_SESSION['login_started_at'] = $now;
        $_SESSION['last_regen'] = $now;
        $_SESSION['login_ip'] = self::clientIp();
        $_SESSION['totp_enabled'] = TotpService::isEnabled((int) $row['id']);
        unset($_SESSION['2fa_pending']);
    }

    /** Dipanggil setelah user mengaktifkan/mematikan 2FA-nya sendiri. */
    public static function refreshTwoFactorFlag(): void
    {
        $user = self::user();
        if ($user !== null) {
            $_SESSION['totp_enabled'] = TotpService::isEnabled($user['id']);
        }
    }

    /** Pengaturan "Wajibkan 2FA": '' (tidak), 'admin', atau 'all'. */
    public static function twoFactorRequiredFor(string $role): bool
    {
        $policy = SettingsService::get('two_factor_required');
        return $policy === 'all' || ($policy === 'admin' && $role === 'admin');
    }

    /**
     * User yang wajib 2FA tapi belum mengaktifkannya hanya boleh membuka
     * halaman Pengaturan (untuk setup), logout, dan ganti bahasa.
     */
    public static function needsTwoFactorEnrollment(): bool
    {
        $user = self::user();
        return $user !== null && empty($_SESSION['totp_enabled']) && self::twoFactorRequiredFor($user['role']);
    }

    private static function enforceTwoFactorEnrollment(): void
    {
        if (!self::needsTwoFactorEnrollment()) {
            return;
        }
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        if (in_array($script, ['settings.php', 'logout.php', 'set_locale.php', 'ajax_session.php'], true)) {
            return;
        }
        if (self::isAjax() && !headers_sent()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
            echo json_encode(['ok' => false, 'error' => 'two_factor_required']);
            exit;
        }
        flash('warning', 'Administrator mewajibkan autentikasi dua faktor (2FA). Aktifkan 2FA dulu sebelum memakai panel.');
        redirect('/settings#two-factor');
    }

    /**
     * Mengaitkan sesi PHP dengan refresh token browser ini. Token CSRF ikut
     * diturunkan dari refresh token, jadi form yang sudah terbuka tetap
     * valid setelah sesi dipulihkan diam-diam (lihat RefreshTokenService::csrfTokenFor()).
     */
    private static function bindRefreshToken(?string $selector, ?string $pendingHash): void
    {
        unset($_SESSION['rt_selector'], $_SESSION['rt_pending_hash']);
        if ($selector === null) {
            return;
        }
        $_SESSION['rt_selector'] = $selector;
        if ($pendingHash !== null) {
            $_SESSION['rt_pending_hash'] = $pendingHash;
        }
        $csrf = RefreshTokenService::csrfTokenFor($selector);
        if ($csrf !== null) {
            $_SESSION['csrf_token'] = $csrf;
        }
    }

    public static function hasRefreshToken(): bool
    {
        return isset($_SESSION['rt_selector']) && RefreshTokenService::hasCookie();
    }

    public static function logout(): void
    {
        $user = self::user();
        if ($user !== null) {
            ActivityLog::record($user['id'], 'logout', 'Logout');
        }
        RefreshTokenService::revokeCurrent();
        self::destroySession();
    }

    /** Ends the PHP session only - the refresh token (if any) is left untouched. */
    private static function destroySession(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function idleTimeout(): int
    {
        // Settings > General (SettingsService) overrides the .env default
        // when an admin has set it via the UI - falls back to Config
        // (headless-install default) when unset or set to something
        // nonsensical like 0.
        $idle = (int) SettingsService::get('session_idle_timeout');
        return $idle > 0 ? $idle : Config::getInt('SESSION_IDLE_TIMEOUT', 3600);
    }

    public static function sessionLifetime(): int
    {
        $lifetime = (int) SettingsService::get('session_lifetime');
        return $lifetime > 0 ? $lifetime : Config::getInt('SESSION_LIFETIME', 43200);
    }

    private static function isAjax(): bool
    {
        return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
            || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    /**
     * "Passive" requests (Nginx auth_request subrequests such as
     * internal/terminal_auth.php) never get their Set-Cookie headers back to
     * the browser - Nginx discards the subrequest's response headers. Any
     * session-id regeneration or refresh-token rotation there would leave
     * the browser holding a cookie the server just invalidated, which used
     * to log the admin out a few minutes after opening the Terminal.
     */
    private static function isPassive(): bool
    {
        return defined('PANEL_SESSION_PASSIVE') && PANEL_SESSION_PASSIVE;
    }

    /**
     * AJAX/fetch calls get a 401 JSON answer instead of a 302 to /login -
     * fetch() follows redirects silently and would hand the caller the
     * login page's HTML where it expected JSON. assets/js/app.js
     * recognises the X-Panel-Session header and sends the admin to /login.
     */
    private static function denyUnauthenticated(string $suffix): never
    {
        if (self::isAjax() && !headers_sent()) {
            http_response_code(401);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
            header('X-Panel-Session: expired');
            echo json_encode(['ok' => false, 'error' => 'session_expired', 'login' => '/login']);
            exit;
        }
        redirect('/login' . $suffix);
    }

    /**
     * Session-id regeneration WITH a grace period (the approach the PHP
     * manual recommends for session_regenerate_id()). The old id isn't
     * deleted outright - it's marked obsolete and points at the new id for
     * REGEN_GRACE_SECONDS. A request that was already in flight with the
     * old cookie (parallel page + fetch()/EventSource/iframe loads, a
     * second tab, a response that never reached the browser) is then
     * transparently moved onto the new session instead of landing in an
     * empty one - which is exactly what looked like a random early logout.
     */
    private static function regenerateSessionId(): void
    {
        if (headers_sent() || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $newId = session_create_id();
        if ($newId === false) {
            session_regenerate_id(true);
            return;
        }
        $data = $_SESSION;
        $_SESSION['obsolete_at'] = time();
        $_SESSION['new_sid'] = $newId;
        session_write_close();

        self::allowPresetSessionId();
        session_id($newId);
        session_start();

        unset($data['obsolete_at'], $data['new_sid']);
        $_SESSION = $data;
    }

    /**
     * session.use_strict_mode (if a php.ini enables it) would reject the
     * server-generated id we deliberately switch to. Only changeable while
     * no session is active, and ini_set() is request-scoped anyway, so it
     * is simply left off for the rest of this request.
     */
    private static function allowPresetSessionId(): void
    {
        if (ini_get('session.use_strict_mode') && session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_strict_mode', '0');
        }
    }

    /** Handles a request that arrived carrying an id regenerateSessionId() already retired. */
    private static function handleObsoleteSession(): void
    {
        if (!isset($_SESSION['obsolete_at'])) {
            return;
        }
        $newId = (string) ($_SESSION['new_sid'] ?? '');
        $fresh = (time() - (int) $_SESSION['obsolete_at']) <= self::REGEN_GRACE_SECONDS;

        if ($fresh && $newId !== '' && !headers_sent()) {
            session_write_close();
            self::allowPresetSessionId();
            session_id($newId);
            session_start(); // re-sends the cookie for the new id
            if (!isset($_SESSION['obsolete_at'])) {
                return;
            }
            // Chained (new id was itself regenerated meanwhile): fall through.
        }

        // Stale id past its grace period - never trust it again. The
        // refresh-token path below can still restore a legitimate browser.
        $_SESSION = [];
        if (!headers_sent()) {
            session_regenerate_id(true);
        }
    }

    /**
     * Rebuilds the logged-in session from the panel_rt refresh-token cookie,
     * re-reading the user from the DB (deactivated users / changed roles
     * take effect here). Returns false when there's no usable token.
     */
    private static function restoreFromRefreshToken(): bool
    {
        if (self::isPassive() || headers_sent()) {
            return false;
        }
        $grant = RefreshTokenService::consume();
        if ($grant === null) {
            return false;
        }
        $stmt = Database::app()->prepare('SELECT id, username, email, role, is_active FROM panel_users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $grant['user_id']]);
        $row = $stmt->fetch();
        if (!$row || !$row['is_active']) {
            RefreshTokenService::revokeCurrent();
            return false;
        }

        $flash = $_SESSION['flash'] ?? null;
        self::establishSession($row);
        self::bindRefreshToken($grant['selector'], $grant['pending_hash']);
        if ($flash !== null) {
            $_SESSION['flash'] = $flash;
        }
        self::regenerateSessionId();
        $_SESSION['last_regen'] = time();
        return true;
    }

    /**
     * Called on every request (bootstrap.php): moves requests off retired
     * session ids, silently renews an expired/missing session from the
     * refresh token, enforces idle timeout + absolute lifetime, and
     * periodically regenerates the session id.
     */
    public static function enforceSessionPolicy(): void
    {
        self::handleObsoleteSession();

        if (!self::check()) {
            // No PHP session at all (GC'd, PHP-FPM restarted, browser
            // dropped the session cookie on close) - try the refresh token.
            self::restoreFromRefreshToken();
            return;
        }

        $now = time();
        $lastActivity = (int) ($_SESSION['last_activity'] ?? $now);
        $loginTime = (int) ($_SESSION['login_started_at'] ?? $now);

        if (($now - $lastActivity) > self::idleTimeout() || ($now - $loginTime) > self::sessionLifetime()) {
            if (self::restoreFromRefreshToken()) {
                return;
            }
            if (self::isPassive()) {
                // auth_request subrequest: just answer "not logged in";
                // the real page navigation handles the logout redirect.
                unset($_SESSION['user']);
                return;
            }
            $suffix = self::loginRedirectSuffix();
            self::logout();
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            flash('error', 'Sesi Anda telah berakhir, silakan login kembali.');
            self::denyUnauthenticated($suffix);
        }

        if (self::isPassive()) {
            return;
        }

        $_SESSION['login_started_at'] = $loginTime;
        $_SESSION['last_activity'] = $now;

        // Browser has now sent back the rotated refresh-token validator:
        // the encrypted copy kept for re-sending is no longer needed.
        if (isset($_SESSION['rt_pending_hash']) && RefreshTokenService::confirmIfPending((string) $_SESSION['rt_pending_hash'])) {
            unset($_SESSION['rt_pending_hash']);
        }

        // Periodic id regeneration only on real page navigations - with the
        // grace-period variant above a concurrent AJAX poll would survive
        // it too, but there's no point regenerating on every 5s poll.
        if (!self::isAjax()) {
            $lastRegen = (int) ($_SESSION['last_regen'] ?? 0);
            if (($now - $lastRegen) > self::REGEN_INTERVAL_SECONDS) {
                self::regenerateSessionId();
                $_SESSION['last_regen'] = $now;
                // 2FA bisa direset admin / yp reset-2fa saat sesi ini masih
                // hidup - status "Wajibkan 2FA" ikut diperbarui berkala.
                self::refreshTwoFactorFlag();
            }
        }
    }
}

final class ActivityLog
{
    public static function record(?int $userId, string $action, string $description = ''): void
    {
        try {
            $stmt = Database::app()->prepare(
                'INSERT INTO activity_log (user_id, action, description, ip_address) VALUES (:u, :a, :d, :ip)'
            );
            $stmt->execute([
                'u' => $userId,
                'a' => $action,
                'd' => mb_substr($description, 0, 500),
                'ip' => Auth::clientIp(),
            ]);
        } catch (Throwable) {
            // Never let audit logging failures break the request.
        }
    }
}
