<?php
/**
 * Progres deploy background (NodeService::runDeploy(background: true)).
 *
 * Input:
 *   $deployApps          array<int,array> baris nodejs_apps yang ditampilkan
 *   $deployMode          'watch' = hanya deploy yang dimulai sesi ini (halaman
 *                        daftar); hasil akhir ditampilkan sekali lalu dilepas.
 *                        'app'   = halaman satu aplikasi: deploy terakhir
 *                        selalu tampil (log dilipat kalau sudah selesai).
 *   $deployReloadOnSuccess  muat ulang halaman setelah sukses (status PM2 baru)
 */
$deployApps = $deployApps ?? [];
$deployMode = $deployMode ?? 'watch';
$deployReloadOnSuccess = $deployReloadOnSuccess ?? false;
$deployCards = [];
foreach ($deployApps as $dApp) {
    $dStatus = NodeService::deployStatus($dApp, 400);
    if ($dStatus['state'] === 'none') {
        NodeService::unwatchDeploy((string) $dApp['pm2_name']);
        continue;
    }
    if ($dStatus['state'] !== 'running') {
        NodeService::unwatchDeploy((string) $dApp['pm2_name']);
    }
    $deployCards[] = [$dApp, $dStatus];
}
if ($deployCards === []) {
    return;
}
$deployBadge = static fn (string $state): string => match ($state) {
    'running' => '<span class="badge text-bg-primary" data-deploy-badge><span class="spinner-border spinner-border-sm me-1" style="width:.7rem;height:.7rem"></span>Berjalan</span>',
    'success' => '<span class="badge text-bg-success" data-deploy-badge><i class="bi bi-check-lg"></i> Sukses</span>',
    default => '<span class="badge text-bg-danger" data-deploy-badge><i class="bi bi-x-lg"></i> Gagal</span>',
};
?>
<?php foreach ($deployCards as [$dApp, $dStatus]): $dRunning = $dStatus['state'] === 'running'; ?>
<div class="card stat-card mb-3 deploy-progress" data-deploy-id="<?= (int) $dApp['id'] ?>" data-deploy-state="<?= e($dStatus['state']) ?>" data-reload-on-success="<?= $deployReloadOnSuccess ? '1' : '0' ?>">
  <div class="card-header bg-white d-flex justify-content-between align-items-center gap-2 flex-wrap">
    <span class="fw-semibold"><i class="bi bi-rocket-takeoff me-1"></i>Deploy <?= e($dApp['app_name']) ?> <?= $deployBadge($dStatus['state']) ?></span>
    <span class="small text-muted" data-deploy-time><?= e($dStatus['started'] !== '' ? 'mulai ' . $dStatus['started'] : '') ?><?= e($dStatus['finished'] !== '' ? ' · selesai ' . $dStatus['finished'] : '') ?></span>
  </div>
  <div class="card-body py-2">
    <div class="small mb-2" data-deploy-note>
      <?php if ($dRunning): ?>
        Build &amp; restart berjalan di server - halaman ini boleh ditutup, deploy tetap jalan.
      <?php elseif ($dStatus['state'] === 'success'): ?>
        <span class="text-success">Deploy selesai, aplikasi sudah berjalan dengan versi baru.</span>
      <?php else: ?>
        <span class="text-danger">Deploy gagal<?= $dStatus['exit'] === null ? ' (terhenti sebelum selesai)' : '' ?> - periksa log, perbaiki, lalu redeploy.</span>
      <?php endif; ?>
    </div>
    <details <?= $dRunning || $dStatus['state'] === 'failed' ? 'open' : '' ?>>
      <summary class="small text-muted">Log deploy</summary>
      <pre class="bg-dark text-light small p-2 rounded mt-2 mb-0" style="max-height:340px;overflow:auto;white-space:pre-wrap" data-deploy-log><?= e($dStatus['log']) ?></pre>
    </details>
  </div>
</div>
<?php endforeach; ?>
<?php if (!defined('YP_DEPLOY_PROGRESS_JS')): define('YP_DEPLOY_PROGRESS_JS', true); ?>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
  var badges = {
    running: '<span class="badge text-bg-primary" data-deploy-badge><span class="spinner-border spinner-border-sm me-1" style="width:.7rem;height:.7rem"></span>Berjalan</span>',
    success: '<span class="badge text-bg-success" data-deploy-badge><i class="bi bi-check-lg"></i> Sukses</span>',
    failed: '<span class="badge text-bg-danger" data-deploy-badge><i class="bi bi-x-lg"></i> Gagal</span>'
  };
  function scrollEnd(pre) { pre.scrollTop = pre.scrollHeight; }
  function watch(card) {
    var id = card.getAttribute('data-deploy-id');
    var pre = card.querySelector('[data-deploy-log]');
    scrollEnd(pre);
    var timer = setInterval(function () {
      fetch('/ajax_deploy_status?id=' + encodeURIComponent(id), { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
          if (!d || !d.ok) { return; }
          var atEnd = pre.scrollTop + pre.clientHeight >= pre.scrollHeight - 20;
          if (pre.textContent !== d.log) { pre.textContent = d.log; if (atEnd) { scrollEnd(pre); } }
          card.querySelector('[data-deploy-time]').textContent = (d.started ? 'mulai ' + d.started : '') + (d.finished ? ' · selesai ' + d.finished : '');
          if (d.state === 'running') { return; }
          clearInterval(timer);
          card.setAttribute('data-deploy-state', d.state);
          var badge = card.querySelector('[data-deploy-badge]');
          if (badge) { badge.outerHTML = badges[d.state] || badges.failed; }
          var note = card.querySelector('[data-deploy-note]');
          if (d.state === 'success') {
            note.innerHTML = '<span class="text-success">Deploy selesai, aplikasi sudah berjalan dengan versi baru.</span>';
            if (card.getAttribute('data-reload-on-success') === '1') { setTimeout(function () { location.reload(); }, 1500); }
          } else {
            note.innerHTML = '<span class="text-danger">Deploy gagal - periksa log, perbaiki, lalu redeploy.</span>';
          }
        })
        .catch(function () {});
    }, 2000);
  }
  document.querySelectorAll('.deploy-progress[data-deploy-state="running"]').forEach(watch);
})();
</script>
<?php endif; ?>
