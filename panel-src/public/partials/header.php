<?php
/** @var string $pageTitle */
$pageTitle = $pageTitle ?? 'Dashboard';
$currentUser = Auth::user();
$uiClassic = ui_style() === 'classic';
?>
<!DOCTYPE html>
<html lang="<?= e(PanelLocale::current()) ?>" data-ui="<?= e(ui_style()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="referrer" content="same-origin">
<meta name="panel-session" content="<?= (int) Auth::idleTimeout() ?>" data-url="/ajax_session">
<title><?= e($pageTitle) ?> - Yuuka Server Panel</title>
<script nonce="<?= e(csp_nonce()) ?>">
// Applied synchronously, before any CSS loads, so the page never flashes
// the wrong theme on load - reads the admin's saved choice (set by the
// toggle button in the topbar, see app.js), falling back to the OS/browser
// preference on a first visit that hasn't chosen yet.
(function () {
  var theme = localStorage.getItem('yuuka-theme') || 'light';
  document.documentElement.setAttribute('data-bs-theme', theme);
  // Applied on <html> (exists before <body> is parsed) so the sidebar
  // never flashes wide-then-narrow on load - see app.css's
  // `html.sidebar-collapsed` rules and the toggle button in the topbar.
  if (localStorage.getItem('yuuka-sidebar-collapsed') === '1') {
    document.documentElement.classList.add('sidebar-collapsed');
  }
})();
</script>
<?php include __DIR__ . '/head_assets.php'; ?>
<?php if (!empty($extraHeadHtml)): ?>
<?= $extraHeadHtml ?>
<?php endif; ?>
</head>
<body>
<a class="visually-hidden-focusable skip-link" href="#mainContent"><?= e(t('topbar.skip_to_content')) ?></a>
<div class="panel-loading-bar" id="panelLoadingBar"></div>
<div class="app-shell">
  <nav class="app-sidebar" id="appSidebar" aria-label="<?= e(t('sidebar.nav_label')) ?>">
    <div class="sidebar-brand">
      <i class="bi bi-hdd-network-fill" aria-hidden="true"></i>
      <span>Yuuka Panel</span>
    </div>
    <?php include __DIR__ . '/sidebar.php'; ?>
  </nav>

  <div class="app-main">
    <header class="app-topbar">
      <button class="btn btn-sm btn-outline-secondary d-lg-none" id="sidebarToggle" type="button" aria-label="<?= e(t('topbar.menu')) ?>" aria-controls="appSidebar" aria-expanded="false">
        <i class="bi bi-list"></i>
      </button>
      <button class="btn btn-sm btn-outline-secondary d-none d-lg-inline-flex" id="sidebarCollapseToggle" type="button" title="<?= e(t('topbar.toggle_sidebar')) ?>" aria-label="<?= e(t('topbar.toggle_sidebar')) ?>">
        <i class="bi bi-chevron-bar-left" id="sidebarCollapseIconExpanded"></i>
        <i class="bi bi-chevron-bar-right d-none" id="sidebarCollapseIconCollapsed"></i>
      </button>
      <?php if (!$uiClassic): ?>
      <span class="topbar-host" title="Hostname"><i class="bi bi-hdd" aria-hidden="true"></i><span><?= e((string) gethostname()) ?></span></span>
      <?php endif; ?>
      <div class="ms-auto d-flex align-items-center gap-3">
        <button class="btn btn-sm btn-outline-secondary" id="themeToggle" type="button" title="<?= e(t('topbar.toggle_theme')) ?>" aria-label="<?= e(t('topbar.toggle_theme')) ?>">
          <i class="bi bi-moon-stars"></i>
        </button>
        <div class="dropdown">
          <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" title="<?= e(t('topbar.language')) ?>">
            <?= e(strtoupper(PanelLocale::current())) ?>
          </button>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php foreach (PanelLocale::AVAILABLE as $loc): ?>
            <li>
              <form method="post" action="/set_locale">
                <?= Csrf::field() ?>
                <input type="hidden" name="locale" value="<?= e($loc) ?>">
                <input type="hidden" name="back" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? '/dashboard')) ?>">
                <button type="submit" class="dropdown-item <?= PanelLocale::current() === $loc ? 'active' : '' ?>"><?= e(strtoupper($loc)) ?></button>
              </form>
            </li>
            <?php endforeach; ?>
          </ul>
        </div>
        <?php if ($uiClassic): ?>
        <span class="badge text-bg-light border"><i class="bi bi-person-badge me-1"></i><?= e($currentUser['role'] ?? '') ?></span>
        <?php endif; ?>
        <div class="dropdown">
          <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
            <i class="bi bi-person-circle me-1"></i><?= e($currentUser['username'] ?? 'guest') ?>
          </button>
          <ul class="dropdown-menu dropdown-menu-end">
            <?php if (!$uiClassic): ?>
            <li><span class="dropdown-header"><?= e(t('topbar.role')) ?>: <?= e($currentUser['role'] ?? '') ?></span></li>
            <?php endif; ?>
            <li><a class="dropdown-item" href="/settings"><i class="bi bi-gear me-2"></i><?= e(t('topbar.settings')) ?></a></li>
            <li><hr class="dropdown-divider"></li>
            <li>
              <form method="post" action="/logout">
                <?= Csrf::field() ?>
                <button type="submit" class="dropdown-item text-danger"><i class="bi bi-box-arrow-right me-2"></i><?= e(t('topbar.logout')) ?></button>
              </form>
            </li>
          </ul>
        </div>
      </div>
    </header>

    <main class="app-content" id="mainContent">
      <?php include __DIR__ . '/flash.php'; ?>
