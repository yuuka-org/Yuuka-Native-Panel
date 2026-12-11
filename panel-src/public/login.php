<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';

// Carries a return-to target (set by Auth::requireLogin() when an expired/
// missing session bounced the admin here from some other page) through
// both the redisplay-after-GET and the actual POST login - always
// re-validated with the exact same check on every hop, never trusted
// just because it was already present once.
$redirectTo = (string) ($_POST['redirect'] ?? $_GET['redirect'] ?? '');
if (!Auth::isSafeRedirectTarget($redirectTo)) {
    $redirectTo = '';
}

if (Auth::check()) {
    redirect($redirectTo !== '' ? $redirectTo : '/dashboard');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();

    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        flash('error', t('login.error_required'));
    } elseif (Auth::attempt($username, $password, RefreshTokenService::enabled() && isset($_POST['remember']))) {
        redirect($redirectTo !== '' ? $redirectTo : '/dashboard');
    }
    redirect('/login' . ($redirectTo !== '' ? '?redirect=' . urlencode($redirectTo) : ''));
}

$loginTitle = SettingsService::get('panel_login_title', 'Yuuka Server Panel');
$loginLogo = SettingsService::get('panel_login_logo');

// Settings > General > Security Entrance: when set, /login itself is
// nginx-blocked for direct external requests (see security-entrance.conf,
// written by panel-exec.sh's op_panel_security_entrance_set) - only
// reachable via an internal rewrite from the secret path. The form MUST
// submit back to that same secret path, not /login directly, or the
// POST would 404 exactly like a direct GET would.
$securityEntrancePath = SettingsService::get('security_entrance_path');
$loginFormAction = $securityEntrancePath !== '' ? '/' . $securityEntrancePath : '/login';
?>
<!DOCTYPE html>
<html lang="<?= e(PanelLocale::current()) ?>" data-ui="<?= e(ui_style()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login - <?= e($loginTitle) ?></title>
<script>
(function () {
  var theme = localStorage.getItem('yuuka-theme') || 'light';
  document.documentElement.setAttribute('data-bs-theme', theme);
})();
</script>
<?php include __DIR__ . '/partials/head_assets.php'; ?>
<?php if (ui_style() === 'classic'): ?>
<style>
  body { min-height: 100vh; display: flex; align-items: center; justify-content: center; background: linear-gradient(135deg,#1e1b4b,#4f46e5); }
  .login-card { width: 100%; max-width: 400px; border: none; border-radius: 1rem; }
</style>
<?php endif; ?>
</head>
<body class="login-page">
<div class="card login-card shadow-lg">
  <div class="card-body p-4 p-md-5">
    <div class="text-center mb-4">
      <?php if ($loginLogo !== ''): ?>
        <img src="/<?= e($loginLogo) ?>" alt="Logo" style="max-height:56px;max-width:160px;object-fit:contain;">
      <?php else: ?>
        <i class="bi bi-hdd-network-fill fs-1 text-primary login-mark" aria-hidden="true"></i>
      <?php endif; ?>
      <h4 class="mt-2 mb-0 fw-bold"><?= e($loginTitle) ?></h4>
      <p class="text-muted small"><?= e(t('login.subtitle')) ?></p>
    </div>
    <?php include __DIR__ . '/partials/flash.php'; ?>
    <form method="post" action="<?= e($loginFormAction) ?>">
      <?= Csrf::field() ?>
      <?php if ($redirectTo !== ''): ?>
      <input type="hidden" name="redirect" value="<?= e($redirectTo) ?>">
      <?php endif; ?>
      <div class="mb-3">
        <label class="form-label" for="loginUsername"><?= e(t('login.username')) ?></label>
        <input type="text" name="username" id="loginUsername" class="form-control" required autofocus autocomplete="username">
      </div>
      <div class="mb-3">
        <label class="form-label" for="loginPassword"><?= e(t('login.password')) ?></label>
        <input type="password" name="password" id="loginPassword" class="form-control" required autocomplete="current-password">
      </div>
      <?php if (RefreshTokenService::enabled()): ?>
      <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" name="remember" value="1" id="loginRemember" checked>
        <label class="form-check-label" for="loginRemember"><?= e(t('login.remember', ['days' => (string) RefreshTokenService::days()])) ?></label>
      </div>
      <?php endif; ?>
      <button type="submit" class="btn btn-primary w-100"><?= e(t('login.submit')) ?></button>
    </form>
    <div class="text-center mt-3">
      <?php foreach (PanelLocale::AVAILABLE as $loc): ?>
      <form method="post" action="/set_locale" class="d-inline">
        <?= Csrf::field() ?>
        <input type="hidden" name="locale" value="<?= e($loc) ?>">
        <button type="submit" class="btn btn-sm btn-link text-decoration-none <?= PanelLocale::current() === $loc ? 'fw-bold' : 'text-muted' ?>"><?= e(strtoupper($loc)) ?></button>
      </form>
      <?php endforeach; ?>
    </div>
  </div>
</div>
</body>
</html>
