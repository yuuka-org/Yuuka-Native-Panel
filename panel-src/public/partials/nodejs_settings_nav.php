<?php
/**
 * Shared sub-tab nav for the per-app Node.js settings pages. Two render
 * modes:
 * - Normal (full page navigation): a horizontal btn-group, same
 *   "separate physical pages + toggle" convention as partials/settings_nav.php.
 * - Embedded ($embed true, see nodejs.php's Settings popup + partials/
 *   embed_header.php): a vertical sidebar instead, since this then lives
 *   inside a modal/iframe rather than a full page - carries &embed=1
 *   forward on every link so navigating tabs stays inside the popup.
 * Expects $app (nodejs_apps row) and $activeNodejsTab; $embed optional.
 */
$nodejsTabs = [
    'general' => ['/nodejs_settings', 'Umum', 'bi-sliders'],
    'domains' => ['/nodejs_domains', 'Domain', 'bi-globe2'],
    'ssl' => ['/nodejs_ssl', 'SSL', 'bi-shield-lock'],
    'env' => ['/nodejs_env', 'Environment', 'bi-key'],
    'workers' => ['/nodejs_workers', 'Worker', 'bi-diagram-3'],
    'logs' => ['/nodejs_logs', 'Logs', 'bi-file-text'],
    'response_log' => ['/nodejs_response_log', 'Response Log', 'bi-file-earmark-text'],
    'health' => ['/nodejs_health', 'Health Check', 'bi-heart-pulse'],
    'autodeploy' => ['/nodejs_autodeploy', 'Auto Deploy', 'bi-rocket-takeoff'],
    'traffic' => ['/nodejs_traffic', 'Traffic Analysis', 'bi-graph-up'],
    'backup' => ['/nodejs_backup', 'Backup', 'bi-cloud-arrow-down'],
];
$embed = $embed ?? false;
$idQuery = '?id=' . (int) $app['id'] . ($embed ? '&embed=1' : '');
?>
<?php if ($embed): ?>
<div class="nodejs-settings-sidebar flex-shrink-0 me-3" style="width:170px;">
  <div class="list-group">
    <?php foreach ($nodejsTabs as $key => [$href, $label, $icon]): ?>
      <a href="<?= e($href . $idQuery) ?>" class="list-group-item list-group-item-action <?= $activeNodejsTab === $key ? 'active' : '' ?>">
        <i class="bi <?= e($icon) ?> me-2"></i><?= e($label) ?>
      </a>
    <?php endforeach; ?>
  </div>
</div>
<?php else: ?>
<div class="btn-group mb-3 flex-wrap subnav">
  <?php foreach ($nodejsTabs as $key => [$href, $label, $icon]): ?>
    <a href="<?= e($href . $idQuery) ?>" class="btn btn-sm <?= $activeNodejsTab === $key ? 'btn-primary' : 'btn-outline-secondary' ?>"<?= $activeNodejsTab === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
  <?php endforeach; ?>
</div>
<?php endif; ?>
