<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();

$user = Auth::user();

/** Konfirmasi password akun yang sedang login (untuk aksi 2FA). */
function settings_check_own_password(int $userId, string $password): void
{
    $stmt = Database::app()->prepare('SELECT password_hash FROM panel_users WHERE id = :id');
    $stmt->execute(['id' => $userId]);
    $hash = $stmt->fetchColumn();
    if (!$hash || $password === '' || !password_verify($password, (string) $hash)) {
        ActivityLog::record($userId, 'user.2fa_password_failed', 'Konfirmasi password untuk aksi 2FA salah');
        throw new InvalidArgumentException('Password saat ini salah');
    }
}

/** Secret setup 2FA berlaku 15 menit sejak tombol "Aktifkan 2FA" diklik. */
const SETTINGS_TOTP_SETUP_TTL = 900;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'update_general') {
            Rbac::require('settings.manage');
            $pma = trim((string) ($_POST['phpmyadmin_url'] ?? ''));
            if ($pma !== '' && !filter_var($pma, FILTER_VALIDATE_URL)) {
                throw new InvalidArgumentException('URL phpMyAdmin tidak valid');
            }
            // Capped at 512 to match client_max_body_size on the panel's own
            // Nginx vhost (module_panel_nginx_vhost in modules/panel.sh) -
            // a higher value here would be silently unreachable, Nginx
            // would reject the upload with 413 before PHP ever saw it.
            $maxUploadMb = (int) ($_POST['filemanager_max_upload_mb'] ?? 0);
            if ($maxUploadMb < 1 || $maxUploadMb > 512) {
                throw new InvalidArgumentException('Batas upload File Manager harus 1-512 MB (mengikuti batas Nginx client_max_body_size)');
            }
            $defaultLocale = (string) ($_POST['default_locale'] ?? '');
            if (!in_array($defaultLocale, PanelLocale::AVAILABLE, true)) {
                throw new InvalidArgumentException('Bahasa default tidak valid');
            }
            SettingsService::set('phpmyadmin_url', $pma);
            SettingsService::set('filemanager_max_upload_mb', (string) $maxUploadMb);
            SettingsService::set('default_locale', $defaultLocale);
            flash('success', 'Pengaturan disimpan.');
        } elseif ($action === 'change_password') {
            $current = (string) ($_POST['current_password'] ?? '');
            $new = (string) ($_POST['new_password'] ?? '');

            $stmt = Database::app()->prepare('SELECT password_hash FROM panel_users WHERE id = :id');
            $stmt->execute(['id' => $user['id']]);
            $hash = $stmt->fetchColumn();

            if (!$hash || !password_verify($current, $hash)) {
                throw new InvalidArgumentException('Password saat ini salah');
            }
            UserService::changePassword($user['id'], $new, $user['id']);
            flash('success', 'Password berhasil diubah.');
        } elseif ($action === 'totp_begin') {
            if (TotpService::isEnabled($user['id'])) {
                throw new InvalidArgumentException('2FA sudah aktif');
            }
            $_SESSION['totp_setup'] = ['secret' => TotpService::generateSecret(), 'at' => time()];
            redirect('/settings#two-factor');
        } elseif ($action === 'totp_cancel') {
            unset($_SESSION['totp_setup']);
            redirect('/settings#two-factor');
        } elseif ($action === 'totp_enable') {
            $setup = $_SESSION['totp_setup'] ?? null;
            if (!is_array($setup) || (time() - (int) $setup['at']) > SETTINGS_TOTP_SETUP_TTL) {
                unset($_SESSION['totp_setup']);
                throw new InvalidArgumentException('Sesi setup 2FA kedaluwarsa, klik "Aktifkan 2FA" lagi');
            }
            settings_check_own_password($user['id'], (string) ($_POST['current_password'] ?? ''));
            $usedStep = TotpService::verifySetupCode((string) $setup['secret'], (string) ($_POST['code'] ?? ''));
            if ($usedStep === null) {
                flash('error', 'Kode dari aplikasi authenticator salah. Pastikan jam HP sudah otomatis (sinkron), lalu coba kode berikutnya.');
                redirect('/settings#two-factor');
            }
            $_SESSION['totp_new_codes'] = TotpService::enable($user['id'], (string) $setup['secret'], $usedStep);
            unset($_SESSION['totp_setup']);
            Auth::refreshTwoFactorFlag();
            // Perangkat lain yang "diingat" dibuat sebelum 2FA - wajib login ulang (dengan kode).
            $revoked = RefreshTokenService::revokeAllForUser($user['id'], RefreshTokenService::currentSelector());
            ActivityLog::record($user['id'], 'user.2fa_enable', "2FA diaktifkan ({$revoked} perangkat lain dicabut)");
            flash('success', '2FA aktif. Simpan kode cadangan di bawah sekarang - kode ini hanya ditampilkan sekali.');
            redirect('/settings#two-factor');
        } elseif ($action === 'totp_regen_codes') {
            if (!TotpService::isEnabled($user['id'])) {
                throw new InvalidArgumentException('2FA belum aktif');
            }
            settings_check_own_password($user['id'], (string) ($_POST['current_password'] ?? ''));
            $_SESSION['totp_new_codes'] = TotpService::regenerateBackupCodes($user['id']);
            ActivityLog::record($user['id'], 'user.2fa_backup_regen', 'Kode cadangan 2FA dibuat ulang');
            flash('success', 'Kode cadangan baru dibuat. Kode lama tidak berlaku lagi.');
            redirect('/settings#two-factor');
        } elseif ($action === 'totp_disable') {
            if (Auth::twoFactorRequiredFor($user['role'])) {
                throw new InvalidArgumentException('2FA diwajibkan administrator untuk role Anda, tidak bisa dimatikan');
            }
            settings_check_own_password($user['id'], (string) ($_POST['current_password'] ?? ''));
            if (TotpService::verifyForUser($user['id'], (string) ($_POST['code'] ?? '')) === null) {
                throw new InvalidArgumentException('Kode 2FA / kode cadangan salah');
            }
            TotpService::disable($user['id']);
            Auth::refreshTwoFactorFlag();
            ActivityLog::record($user['id'], 'user.2fa_disable', '2FA dimatikan');
            flash('success', '2FA dimatikan untuk akun Anda.');
            redirect('/settings#two-factor');
        } elseif ($action === 'update_two_factor_policy') {
            Rbac::require('settings.manage');
            $policy = (string) ($_POST['two_factor_required'] ?? '');
            if (!in_array($policy, ['', 'admin', 'all'], true)) {
                throw new InvalidArgumentException('Pilihan kebijakan 2FA tidak valid');
            }
            SettingsService::set('two_factor_required', $policy);
            ActivityLog::record($user['id'], 'settings.2fa_policy', 'Kebijakan wajib 2FA: ' . ($policy === '' ? 'tidak' : $policy));
            flash('success', 'Kebijakan 2FA disimpan.');
            redirect('/settings#two-factor');
        } elseif ($action === 'update_session') {
            Rbac::require('settings.manage');
            $idle = (int) ($_POST['session_idle_timeout'] ?? 0);
            $lifetime = (int) ($_POST['session_lifetime'] ?? 0);
            if ($idle < 60 || $idle > 86400) {
                throw new InvalidArgumentException('Idle timeout harus 60-86400 detik');
            }
            if ($lifetime < 300 || $lifetime > 604800) {
                throw new InvalidArgumentException('Session lifetime harus 300-604800 detik');
            }
            $refreshDays = (int) ($_POST['session_refresh_days'] ?? 0);
            if ($refreshDays < 0 || $refreshDays > 365) {
                throw new InvalidArgumentException('Masa berlaku refresh token harus 0-365 hari');
            }
            SettingsService::set('session_idle_timeout', (string) $idle);
            SettingsService::set('session_lifetime', (string) $lifetime);
            SettingsService::set('session_refresh_days', (string) $refreshDays);
            flash('success', 'Pengaturan sesi disimpan.');
        } elseif ($action === 'revoke_device') {
            RefreshTokenService::revokeById($user['id'], (int) ($_POST['device_id'] ?? 0));
            ActivityLog::record($user['id'], 'session.revoke_device', 'Mencabut refresh token perangkat #' . (int) ($_POST['device_id'] ?? 0));
            flash('success', 'Perangkat dicabut - perangkat itu harus login ulang setelah sesinya habis.');
        } elseif ($action === 'revoke_other_devices') {
            $count = RefreshTokenService::revokeAllForUser($user['id'], RefreshTokenService::currentSelector());
            ActivityLog::record($user['id'], 'session.revoke_others', "Mencabut {$count} refresh token perangkat lain");
            flash('success', "{$count} perangkat lain dicabut.");
        } elseif ($action === 'update_basicauth') {
            Rbac::require('settings.manage');
            $enable = ($_POST['basicauth_action'] ?? '') === 'enable';
            if ($enable) {
                $username = trim((string) ($_POST['basicauth_username'] ?? ''));
                $password = (string) ($_POST['basicauth_password'] ?? '');
                if (!Validator::username($username)) {
                    throw new InvalidArgumentException('Username BasicAuth tidak valid (huruf/angka/._- , 3-64 karakter)');
                }
                if (strlen($password) < 8) {
                    throw new InvalidArgumentException('Password BasicAuth minimal 8 karakter');
                }
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $result = Executor::run('panel-basicauth-set', ['enable', $username, $hash], null, 30);
                if (!$result['ok']) {
                    throw new RuntimeException('Gagal mengaktifkan BasicAuth: ' . $result['output']);
                }
                SettingsService::set('basicauth_enabled', '1');
                SettingsService::set('basicauth_username', $username);
                ActivityLog::record($user['id'], 'settings.basicauth_enable', "BasicAuth diaktifkan untuk user: {$username}");
                flash('success', 'BasicAuth diaktifkan. Coba buka panel di tab/browser baru untuk memastikan sebelum menutup sesi ini.');
            } else {
                $result = Executor::run('panel-basicauth-set', ['disable'], null, 30);
                if (!$result['ok']) {
                    throw new RuntimeException('Gagal menonaktifkan BasicAuth: ' . $result['output']);
                }
                SettingsService::set('basicauth_enabled', '0');
                ActivityLog::record($user['id'], 'settings.basicauth_disable', 'BasicAuth dinonaktifkan');
                flash('success', 'BasicAuth dinonaktifkan.');
            }
        } elseif ($action === 'update_security_entrance') {
            Rbac::require('settings.manage');
            $path = trim((string) ($_POST['security_entrance_path'] ?? ''));
            if ($path === '') {
                $result = Executor::run('panel-security-entrance-set', ['disable'], null, 30);
                if (!$result['ok']) {
                    throw new RuntimeException('Gagal menonaktifkan Security Entrance: ' . $result['output']);
                }
                SettingsService::set('security_entrance_path', '');
                ActivityLog::record($user['id'], 'settings.security_entrance_disable', 'Security Entrance dinonaktifkan');
                flash('success', 'Security Entrance dinonaktifkan - login kembali lewat /login.');
            } else {
                if (!Validator::securityEntrancePath($path)) {
                    throw new InvalidArgumentException('Path tidak valid (huruf/angka/-/_, 3-64 karakter)');
                }
                $result = Executor::run('panel-security-entrance-set', ['enable', $path], null, 30);
                if (!$result['ok']) {
                    throw new RuntimeException('Gagal mengaktifkan Security Entrance: ' . $result['output']);
                }
                SettingsService::set('security_entrance_path', $path);
                ActivityLog::record($user['id'], 'settings.security_entrance_enable', 'Security Entrance diaktifkan');
                flash('success', "Security Entrance aktif - CATAT path ini: /{$path}. Kalau lupa, jalankan 'yp security-entrance' via SSH.");
            }
        } elseif ($action === 'issue_panel_ssl') {
            Rbac::require('settings.manage');
            $email = trim((string) ($_POST['panel_ssl_email'] ?? ''));
            SSLService::issueForPanelDomain($email, $user['id']);
            flash('success', 'Sertifikat SSL berhasil diterbitkan. Konfigurasi sedang diterapkan di background (PHP-FPM panel akan restart sebentar) - tunggu sekitar 10-15 detik lalu refresh halaman ini untuk memastikan status berubah jadi Aktif (HTTPS).');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/settings');
}

$phpmyadminUrl = SettingsService::get('phpmyadmin_url');
$filemanagerMaxUploadMb = (int) SettingsService::get('filemanager_max_upload_mb') ?: Config::getInt('FILEMANAGER_MAX_UPLOAD_MB', 100);
$deploymentMode = Config::get('APP_DEPLOYMENT_MODE', 'direct');
$sessionIdleTimeout = Auth::idleTimeout();
$sessionLifetime = Auth::sessionLifetime();
$sessionRefreshDays = RefreshTokenService::days();
$rememberedDevices = RefreshTokenService::listActiveForUser($user['id']);
$currentDeviceSelector = RefreshTokenService::currentSelector();
$basicauthEnabled = SettingsService::get('basicauth_enabled') === '1';
$basicauthUsername = SettingsService::get('basicauth_username');
$securityEntrancePath = SettingsService::get('security_entrance_path');
$defaultLocale = SettingsService::get('default_locale') ?: 'id';
// SESSION_SECURE_COOKIE doubles as "does the panel's own domain actually
// have a working HTTPS listener right now" - module_panel_sync_ssl_env()
// (modules/panel.sh) keeps it truthful to the real cert status on every
// install/update/repair, so it's a safe status source here without PHP
// ever needing to check /etc/letsencrypt directly (outside open_basedir -
// see wiki/Plugin-Development.md's open_basedir warning for why that trap
// matters).
$panelSslActive = Config::getBool('SESSION_SECURE_COOKIE', false);
$panelUrl = Config::get('APP_URL', '');
$panelDomain = preg_replace('#^https?://#', '', $panelUrl) ?: ($_SERVER['HTTP_HOST'] ?? '');
$activeSettingsTab = 'general';

$totpEnabled = TotpService::isEnabled($user['id']);
$totpSetup = $_SESSION['totp_setup'] ?? null;
if (is_array($totpSetup) && (time() - (int) $totpSetup['at']) > SETTINGS_TOTP_SETUP_TTL) {
    unset($_SESSION['totp_setup']);
    $totpSetup = null;
}
$totpSetupSecret = (!$totpEnabled && is_array($totpSetup)) ? (string) $totpSetup['secret'] : '';
$totpSetupUri = $totpSetupSecret !== '' ? TotpService::provisioningUri($totpSetupSecret, $user['username']) : '';
// Kode cadangan baru hanya ditampilkan sekali (lalu dibuang dari sesi).
$totpNewCodes = $_SESSION['totp_new_codes'] ?? [];
unset($_SESSION['totp_new_codes']);
$totpBackupLeft = $totpEnabled ? TotpService::remainingBackupCodes($user['id']) : 0;
$twoFactorPolicy = SettingsService::get('two_factor_required');
$twoFactorRequiredForMe = Auth::twoFactorRequiredFor($user['role']);

$pageTitle = 'Pengaturan';
include __DIR__ . '/partials/header.php';
include __DIR__ . '/partials/settings_nav.php';
?>

<div class="mb-4">
  <h4 class="fw-bold mb-0">Pengaturan</h4>
  <p class="text-muted mb-0">Konfigurasi panel &amp; akun Anda</p>
</div>

<div class="row g-3">
  <?php if (Rbac::can($user['role'], 'settings.manage')): ?>
  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Pengaturan Umum</div>
      <div class="card-body">
        <form method="post">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="update_general">
          <div class="mb-3">
            <label class="form-label">Deployment Mode</label>
            <input type="text" class="form-control" value="<?= e($deploymentMode) ?>" disabled>
            <div class="form-text">Ubah via installer / .env untuk menghindari perubahan konfigurasi Nginx yang tidak sengaja.</div>
          </div>
          <div class="mb-3">
            <label class="form-label">URL phpMyAdmin</label>
            <input type="url" name="phpmyadmin_url" class="form-control" value="<?= e($phpmyadminUrl) ?>" placeholder="https://pma.domainanda.com">
          </div>
          <div class="mb-3">
            <label class="form-label">Batas Upload File Manager (MB)</label>
            <input type="number" name="filemanager_max_upload_mb" class="form-control" value="<?= e((string) $filemanagerMaxUploadMb) ?>" min="1" max="512" required>
            <div class="form-text">Berlaku untuk upload file & ZIP di File Manager. Maks 512 MB (batas Nginx).</div>
          </div>
          <div class="mb-3">
            <label class="form-label"><?= e(t('settings.default_language')) ?></label>
            <select name="default_locale" class="form-select">
              <?php foreach (PanelLocale::AVAILABLE as $loc): ?>
                <option value="<?= e($loc) ?>" <?= $defaultLocale === $loc ? 'selected' : '' ?>><?= e(strtoupper($loc)) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="form-text"><?= e(t('settings.default_language_help')) ?></div>
          </div>
          <button class="btn btn-primary">Simpan</button>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Ubah Password Saya</div>
      <div class="card-body">
        <form method="post">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="change_password">
          <div class="mb-3">
            <label class="form-label">Password Saat Ini</label>
            <input type="password" name="current_password" class="form-control" required>
          </div>
          <div class="mb-3">
            <label class="form-label">Password Baru</label>
            <input type="password" name="new_password" class="form-control" minlength="8" required>
          </div>
          <button class="btn btn-primary">Ubah Password</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-md-6" id="two-factor">
    <div class="card stat-card h-100<?= Auth::needsTwoFactorEnrollment() ? ' border-warning' : '' ?>">
      <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
        <span><i class="bi bi-shield-lock me-1"></i>Autentikasi Dua Faktor (2FA)</span>
        <?= $totpEnabled ? '<span class="badge text-bg-success">Aktif</span>' : '<span class="badge text-bg-secondary">Tidak aktif</span>' ?>
      </div>
      <div class="card-body">
        <?php if ($totpNewCodes !== []): ?>
        <div class="alert alert-warning small">
          <div class="fw-semibold mb-1">Kode cadangan (sekali pakai) - simpan sekarang!</div>
          Pakai salah satu kode ini untuk login kalau HP/aplikasi authenticator hilang. Halaman ini tidak akan menampilkannya lagi.
        </div>
        <pre class="bg-body-tertiary border rounded p-2 font-monospace text-center mb-2" id="totpBackupCodes"><?= e(implode("\n", $totpNewCodes)) ?></pre>
        <div class="d-flex gap-2 mb-3">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="totpCopyCodes"><i class="bi bi-clipboard me-1"></i>Salin</button>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="totpDownloadCodes"><i class="bi bi-download me-1"></i>Unduh .txt</button>
        </div>
        <?php endif; ?>

        <?php if ($totpEnabled): ?>
          <p class="small mb-2">Login akun <strong><?= e($user['username']) ?></strong> meminta kode dari aplikasi authenticator setelah password.</p>
          <p class="small text-muted">Sisa kode cadangan: <strong class="<?= $totpBackupLeft <= 3 ? 'text-danger' : '' ?>"><?= $totpBackupLeft ?></strong> dari 10.</p>
          <form method="post" class="mb-3">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="totp_regen_codes">
            <label class="form-label small mb-1">Buat ulang kode cadangan</label>
            <div class="input-group input-group-sm">
              <input type="password" name="current_password" class="form-control" placeholder="Password saat ini" required autocomplete="current-password">
              <button class="btn btn-outline-primary">Buat Ulang</button>
            </div>
          </form>
          <?php if ($twoFactorRequiredForMe): ?>
          <div class="small text-muted"><i class="bi bi-lock me-1"></i>2FA diwajibkan administrator untuk role Anda, tidak bisa dimatikan.</div>
          <?php else: ?>
          <form method="post" data-confirm="Matikan 2FA? Login hanya akan memakai password.">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="totp_disable">
            <label class="form-label small mb-1">Matikan 2FA</label>
            <div class="input-group input-group-sm">
              <input type="password" name="current_password" class="form-control" placeholder="Password" required autocomplete="current-password">
              <input type="text" name="code" class="form-control font-monospace" placeholder="Kode 2FA" required inputmode="numeric" autocomplete="one-time-code" maxlength="16">
              <button class="btn btn-outline-danger">Matikan</button>
            </div>
          </form>
          <?php endif; ?>
        <?php elseif ($totpSetupSecret !== ''): ?>
          <ol class="small ps-3 mb-2">
            <li>Buka aplikasi authenticator (Google Authenticator, Authy, Microsoft Authenticator, Aegis, 1Password, Bitwarden) lalu scan QR ini.</li>
            <li>Masukkan kode 6 digit yang muncul + password Anda untuk konfirmasi.</li>
          </ol>
          <div class="text-center mb-2">
            <div id="totpQr" class="d-inline-block bg-white rounded border" style="width:200px;height:200px" data-uri="<?= e($totpSetupUri) ?>"></div>
          </div>
          <div class="small text-center mb-3">
            <span class="text-muted">Tidak bisa scan? Masukkan kunci ini secara manual (tipe: berbasis waktu):</span><br>
            <code class="user-select-all fs-6"><?= e(trim(chunk_split($totpSetupSecret, 4, ' '))) ?></code>
          </div>
          <form method="post" autocomplete="off">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="totp_enable">
            <div class="row g-2 mb-2">
              <div class="col-6">
                <input type="text" name="code" class="form-control font-monospace text-center" placeholder="Kode 6 digit" required inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code">
              </div>
              <div class="col-6">
                <input type="password" name="current_password" class="form-control" placeholder="Password saat ini" required autocomplete="current-password">
              </div>
            </div>
            <button class="btn btn-primary">Verifikasi &amp; Aktifkan</button>
          </form>
          <form method="post" class="mt-2">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="totp_cancel">
            <button class="btn btn-sm btn-link text-muted px-0">Batal</button>
          </form>
        <?php else: ?>
          <?php if (Auth::needsTwoFactorEnrollment()): ?>
          <div class="alert alert-warning small">Administrator mewajibkan 2FA untuk role Anda. Aktifkan sekarang untuk bisa memakai panel.</div>
          <?php endif; ?>
          <p class="small">Lapisan keamanan kedua: walaupun password Anda bocor, login tetap butuh kode 6 digit yang berganti tiap 30 detik di HP Anda.</p>
          <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="totp_begin">
            <button class="btn btn-primary"><i class="bi bi-shield-plus me-1"></i>Aktifkan 2FA</button>
          </form>
        <?php endif; ?>

        <?php if (Rbac::can($user['role'], 'settings.manage')): ?>
        <hr>
        <form method="post">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="update_two_factor_policy">
          <label class="form-label small mb-1">Wajibkan 2FA untuk</label>
          <div class="input-group input-group-sm">
            <select name="two_factor_required" class="form-select">
              <option value="" <?= $twoFactorPolicy === '' ? 'selected' : '' ?>>Tidak diwajibkan</option>
              <option value="admin" <?= $twoFactorPolicy === 'admin' ? 'selected' : '' ?>>Role admin saja</option>
              <option value="all" <?= $twoFactorPolicy === 'all' ? 'selected' : '' ?>>Semua user panel</option>
            </select>
            <button class="btn btn-outline-primary">Simpan</button>
          </div>
          <div class="form-text">User yang wajib tapi belum setup hanya bisa membuka halaman Pengaturan sampai 2FA-nya aktif. Lupa HP &amp; kode cadangan? Admin lain bisa reset di Manajemen User, atau lewat SSH: <code>yp reset-2fa</code>.</div>
        </form>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <?php if (Rbac::can($user['role'], 'settings.manage')): ?>
  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Session Timeout</div>
      <div class="card-body">
        <form method="post">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="update_session">
          <div class="mb-3">
            <label class="form-label">Idle Timeout (detik)</label>
            <input type="number" name="session_idle_timeout" class="form-control" value="<?= e((string) $sessionIdleTimeout) ?>" min="60" max="86400" required>
            <div class="form-text">Otomatis logout kalau tidak ada aktivitas selama ini. Default 900 (15 menit).</div>
          </div>
          <div class="mb-3">
            <label class="form-label">Session Lifetime (detik)</label>
            <input type="number" name="session_lifetime" class="form-control" value="<?= e((string) $sessionLifetime) ?>" min="300" max="604800" required>
            <div class="form-text">Batas total sesi sejak login, walau tetap aktif.</div>
          </div>
          <div class="mb-3">
            <label class="form-label">Refresh Token / Ingat Perangkat (hari)</label>
            <input type="number" name="session_refresh_days" class="form-control" value="<?= e((string) $sessionRefreshDays) ?>" min="0" max="365" required>
            <div class="form-text">Saat login dengan "Ingat perangkat ini", sesi yang habis (idle/lifetime) diperpanjang otomatis tanpa login ulang selama perangkat dipakai dalam rentang hari ini. 0 = matikan.</div>
          </div>
          <button class="btn btn-primary">Simpan</button>
        </form>
      </div>
    </div>
  </div>
<?php endif; ?>

  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
        <span>Perangkat yang Diingat</span>
        <?php if (count($rememberedDevices) > 1): ?>
        <form method="post" data-confirm="Cabut refresh token semua perangkat lain?">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="revoke_other_devices">
          <button class="btn btn-sm btn-outline-danger">Cabut perangkat lain</button>
        </form>
        <?php endif; ?>
      </div>
      <div class="card-body p-0">
        <table class="table table-sm mb-0 align-middle small">
          <thead class="table-light"><tr><th>Perangkat</th><th>Terakhir dipakai</th><th class="text-end"></th></tr></thead>
          <tbody>
          <?php if (empty($rememberedDevices)): ?>
            <tr><td colspan="3" class="text-center text-muted py-3">Tidak ada perangkat yang diingat.</td></tr>
          <?php endif; ?>
          <?php foreach ($rememberedDevices as $dev): $isCurrent = $currentDeviceSelector !== null && hash_equals((string) $dev['selector'], $currentDeviceSelector); ?>
            <tr>
              <td>
                <div class="text-truncate" style="max-width:260px" title="<?= e((string) $dev['user_agent']) ?>"><?= e((string) ($dev['user_agent'] ?: '-')) ?></div>
                <span class="text-muted"><?= e((string) $dev['ip_address']) ?></span>
                <?php if ($isCurrent): ?><span class="badge text-bg-success ms-1">Perangkat ini</span><?php endif; ?>
              </td>
              <td><?= e((string) $dev['last_used_at']) ?><br><span class="text-muted">s/d <?= e((string) $dev['expires_at']) ?></span></td>
              <td class="text-end">
                <form method="post" data-confirm="Cabut perangkat ini?">
                  <?= Csrf::field() ?>
                  <input type="hidden" name="action" value="revoke_device">
                  <input type="hidden" name="device_id" value="<?= (int) $dev['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

<?php if (Rbac::can($user['role'], 'settings.manage')): ?>

  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">SSL Panel</div>
      <div class="card-body">
        <p class="text-muted small">
          Domain panel: <strong><?= e($panelDomain) ?></strong> &middot;
          Status: <?php if ($panelSslActive): ?><span class="badge text-bg-success">Aktif (HTTPS)</span><?php else: ?><span class="badge text-bg-secondary">Belum aktif (HTTP)</span><?php endif; ?>
        </p>
        <?php if ($deploymentMode === 'tunnel'): ?>
          <p class="text-muted small mb-0">Mode deployment <strong>tunnel</strong> - TLS ditangani Cloudflare di edge, tidak perlu diterbitkan manual di sini.</p>
        <?php elseif ($panelSslActive): ?>
          <p class="text-muted small mb-0">Sertifikat diperpanjang otomatis oleh certbot. Kalau perlu diterbitkan ulang (mis. domain panel berubah), gunakan form di bawah.</p>
          <form method="post" class="mt-2">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="issue_panel_ssl">
            <div class="input-group">
              <input type="email" name="panel_ssl_email" class="form-control" value="<?= e($user['email']) ?>" placeholder="email@domainanda.com" required>
              <button class="btn btn-outline-primary">Terbitkan Ulang</button>
            </div>
          </form>
        <?php else: ?>
          <p class="text-muted small">Syarat: A record domain di atas sudah mengarah ke IP server ini. Setelah SSL aktif, panel otomatis redirect HTTP ke HTTPS dan cookie sesi jadi lebih aman.</p>
          <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="issue_panel_ssl">
            <div class="mb-3">
              <label class="form-label">Email (untuk notifikasi Let's Encrypt)</label>
              <input type="email" name="panel_ssl_email" class="form-control" value="<?= e($user['email']) ?>" required>
            </div>
            <button class="btn btn-primary">Terbitkan SSL</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">BasicAuth (Lapisan Login Tambahan)</div>
      <div class="card-body">
        <p class="text-muted small">
          Menambah prompt login level-Nginx SEBELUM halaman login panel muncul - lapisan
          proteksi tambahan, bukan pengganti login panel.
          Status: <?php if ($basicauthEnabled): ?><span class="badge text-bg-success">Aktif (<?= e($basicauthUsername) ?>)</span><?php else: ?><span class="badge text-bg-secondary">Nonaktif</span><?php endif; ?>
        </p>
        <form method="post">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="update_basicauth">
          <div class="mb-3">
            <label class="form-label">Aksi</label>
            <select name="basicauth_action" class="form-select" required>
              <option value="enable">Aktifkan / Ubah</option>
              <option value="disable">Nonaktifkan</option>
            </select>
          </div>
          <div class="mb-3">
            <label class="form-label">Username</label>
            <input type="text" name="basicauth_username" class="form-control" value="<?= e($basicauthUsername) ?>" placeholder="admin">
          </div>
          <div class="mb-3">
            <label class="form-label">Password</label>
            <input type="password" name="basicauth_password" class="form-control" minlength="8" placeholder="Wajib diisi kalau Aktifkan/Ubah">
          </div>
          <button class="btn btn-primary">Simpan</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Security Entrance</div>
      <div class="card-body">
        <div class="alert alert-warning small">
          <strong>Hati-hati:</strong> ini mengganti alamat halaman login panel dari
          <code>/login</code> jadi path rahasia - salah/lupa path berarti TIDAK BISA login
          sama sekali lewat browser. Kalau itu terjadi, jalankan
          <code>yp security-entrance off</code> lewat SSH untuk mengembalikan seperti semula.
        </div>
        <p class="text-muted small">
          Status: <?php if ($securityEntrancePath !== ''): ?><span class="badge text-bg-success">Aktif: /<?= e($securityEntrancePath) ?></span><?php else: ?><span class="badge text-bg-secondary">Nonaktif (/login)</span><?php endif; ?>
        </p>
        <form method="post" data-confirm="Yakin? Kalau path ini salah/lupa, satu-satunya cara masuk lagi adalah lewat SSH ('yp security-entrance off').">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="update_security_entrance">
          <div class="mb-3">
            <label class="form-label">Path Rahasia (kosongkan untuk menonaktifkan)</label>
            <div class="input-group">
              <input type="text" name="security_entrance_path" id="securityEntrancePathInput" class="form-control" value="<?= e($securityEntrancePath) ?>" placeholder="mis. x7k2p9-masuk" maxlength="64">
              <button type="button" class="btn btn-outline-secondary" data-action="generateSecurityEntrancePath">Acak</button>
            </div>
            <div class="form-text">Huruf/angka/-/_, 3-64 karakter.</div>
          </div>
          <button class="btn btn-primary">Simpan</button>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>
</div>

<?php if ($totpSetupUri !== ''): ?>
<script src="<?= e(asset_url('/assets/vendor/qrcode-generator/qrcode.js')) ?>"></script>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
  var box = document.getElementById('totpQr');
  if (!box || typeof qrcode !== 'function') { return; }
  var qr = qrcode(0, 'M');
  qr.addData(box.getAttribute('data-uri'));
  qr.make();
  box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 16, scalable: true });
  var svg = box.querySelector('svg');
  if (svg) { svg.setAttribute('width', '100%'); svg.setAttribute('height', '100%'); svg.setAttribute('role', 'img'); svg.setAttribute('aria-label', 'QR code 2FA'); }
})();
</script>
<?php endif; ?>
<?php if ($totpNewCodes !== []): ?>
<script nonce="<?= e(csp_nonce()) ?>">
function totpCodesText() {
  return <?= json_encode('Kode cadangan 2FA - ' . $user['username'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + '\n' + document.getElementById('totpBackupCodes').textContent + '\n';
}
window.PanelActions = window.PanelActions || {};
PanelActions.totpCopyCodes = function () { return totpCopyCodes(); };
PanelActions.totpDownloadCodes = function () { return totpDownloadCodes(); };
function totpCopyCodes() {
  if (navigator.clipboard) { navigator.clipboard.writeText(totpCodesText()); }
}
function totpDownloadCodes() {
  var a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob([totpCodesText()], { type: 'text/plain' }));
  a.download = 'kode-cadangan-2fa.txt';
  document.body.appendChild(a); a.click(); a.remove();
}
</script>
<?php endif; ?>
<script nonce="<?= e(csp_nonce()) ?>">
window.PanelActions = window.PanelActions || {};
PanelActions.generateSecurityEntrancePath = function () { return generateSecurityEntrancePath(); };
function generateSecurityEntrancePath() {
  var chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
  var out = '';
  for (var i = 0; i < 16; i++) {
    out += chars.charAt(Math.floor(Math.random() * chars.length));
  }
  document.getElementById('securityEntrancePathInput').value = out;
}
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
