<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('monitoring.view');

$user = Auth::user();
$canManage = Rbac::can($user['role'], 'server.manage_configuration');

$version = (string) ($_GET['v'] ?? $_POST['v'] ?? '');
if (!in_array($version, PhpService::ALL_VERSIONS, true)) {
    flash('error', 'Versi PHP tidak valid');
    redirect('/system');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    Rbac::require('server.manage_configuration');
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'ext') {
            $task = ($_POST['task'] ?? '') === 'remove' ? 'ext-remove' : 'ext-add';
            $ext = (string) ($_POST['ext'] ?? '');
            RuntimeService::startTask('php', $task, "{$version} {$ext}", $user['id']);
            flash('success', 'Tugas dimulai di background - pantau progresnya di "Log Tugas" di bawah.');
        } elseif ($action === 'ini') {
            $changed = 0;
            $current = RuntimeService::phpIni($version);
            foreach (array_keys(RuntimeService::PHP_INI) as $key) {
                $new = trim((string) ($_POST['ini'][$key] ?? ''));
                if ($new !== '' && $new !== ($current[$key] ?? '')) {
                    RuntimeService::setPhpIni($version, $key, $new, $user['id']);
                    $changed++;
                }
            }
            flash($changed > 0 ? 'success' : 'warning', $changed > 0
                ? "Pengaturan PHP {$version} disimpan ({$changed} perubahan) dan PHP-FPM dimuat ulang."
                : 'Tidak ada perubahan.');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/php_settings?v=' . urlencode($version));
}

$busy = RuntimeService::taskRunning();
$extensions = RuntimeService::phpExtensions($version);
$ini = RuntimeService::phpIni($version);

$pageTitle = "Pengaturan PHP {$version}";
include __DIR__ . '/partials/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <h4 class="fw-bold mb-0">Pengaturan PHP <?= e($version) ?></h4>
    <p class="text-muted mb-0">Ekstensi (paket) dan nilai <code>php.ini</code> untuk PHP-FPM <?= e($version) ?></p>
  </div>
  <a href="/system" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Kembali ke Sistem</a>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card stat-card">
      <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
        <span>Ekstensi / Paket</span>
        <?php if ($busy): ?><span class="badge text-bg-warning"><span class="spinner-border spinner-border-sm me-1" style="width:.7rem;height:.7rem;"></span>Tugas sedang berjalan</span><?php endif; ?>
      </div>
      <div class="list-group list-group-flush">
        <?php if (empty($extensions)): ?>
          <div class="list-group-item text-muted">Gagal membaca daftar ekstensi.</div>
        <?php endif; ?>
        <?php foreach ($extensions as $x): ?>
        <div class="list-group-item d-flex justify-content-between align-items-center">
          <span>
            <code>php<?= e($version) ?>-<?= e($x['name']) ?></code>
            <?php if ($x['kind'] === 'inti'): ?><span class="badge text-bg-light border ms-1">inti</span><?php endif; ?>
            <?php if ($x['state'] === 'terpasang'): ?><span class="badge text-bg-success ms-1">terpasang</span>
            <?php elseif ($x['state'] === 'tidak-tersedia'): ?><span class="badge text-bg-secondary ms-1">tidak tersedia untuk PHP ini</span><?php endif; ?>
          </span>
          <?php if ($canManage && $x['kind'] === 'tambahan'): ?>
          <form method="post" class="d-inline" data-confirm="<?= e($x['state'] === 'terpasang' ? "Hapus ekstensi {$x['name']} dari PHP {$version}? PHP-FPM di-restart." : "Pasang ekstensi {$x['name']} untuk PHP {$version}? PHP-FPM di-restart.") ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="ext">
            <input type="hidden" name="v" value="<?= e($version) ?>">
            <input type="hidden" name="ext" value="<?= e($x['name']) ?>">
            <?php if ($x['state'] === 'terpasang'): ?>
              <input type="hidden" name="task" value="remove">
              <button class="btn btn-sm btn-outline-danger" <?= $busy ? 'disabled' : '' ?>>Hapus</button>
            <?php elseif ($x['state'] === 'tersedia'): ?>
              <input type="hidden" name="task" value="add">
              <button class="btn btn-sm btn-outline-success" <?= $busy ? 'disabled' : '' ?>><i class="bi bi-plus-lg me-1"></i>Pasang</button>
            <?php endif; ?>
          </form>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <div class="card-footer bg-white small text-muted">Ekstensi inti dipakai panel dan situs sehingga tidak bisa dihapus dari sini.</div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card stat-card">
      <div class="card-header bg-white fw-semibold">Pengaturan php.ini</div>
      <form method="post" class="card-body">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="ini">
        <input type="hidden" name="v" value="<?= e($version) ?>">
        <?php foreach (RuntimeService::PHP_INI as $key => [$label, $example, $help]): ?>
        <div class="mb-3">
          <label class="form-label mb-0" for="ini_<?= e($key) ?>"><?= e($label) ?></label>
          <input type="text" class="form-control form-control-sm" id="ini_<?= e($key) ?>" name="ini[<?= e($key) ?>]"
                 value="<?= e($ini[$key] ?? '') ?>" placeholder="<?= e($example) ?>" <?= $canManage ? '' : 'disabled' ?>>
          <div class="form-text"><?= e($help) ?></div>
        </div>
        <?php endforeach; ?>
        <?php if ($canManage): ?>
          <button class="btn btn-primary btn-sm">Simpan &amp; muat ulang PHP-FPM</button>
        <?php endif; ?>
        <div class="form-text mt-2">Disimpan di <code>/etc/php/<?= e($version) ?>/fpm/conf.d/99-yuuka-panel.ini</code>. Berlaku untuk semua situs yang memakai PHP <?= e($version) ?>.</div>
      </form>
    </div>
  </div>

  <div class="col-12">
    <h6 class="mb-2">Log Tugas</h6>
    <pre class="log-viewer mb-0" id="runtimeLogBlock" data-refresh-url="/ajax_runtime_log" data-refresh-interval="4000" style="min-height:140px"><?= e(LogService::runtimeTaskLog(200)) ?></pre>
    <div class="small text-muted mt-1" id="runtimeStatusLine"><?= $busy ? 'Sedang berjalan...' : '' ?></div>
  </div>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
(function () {
  var block = document.getElementById('runtimeLogBlock');
  if (!block) return;
  var wasRunning = <?= $busy ? 'true' : 'false' ?>;
  block.addEventListener('panel:refresh', function (e) {
    var d = e.detail;
    if (!d || !d.ok) return;
    var atBottom = block.scrollHeight - block.scrollTop - block.clientHeight < 20;
    block.textContent = d.log;
    if (atBottom) { block.scrollTop = block.scrollHeight; }
    document.getElementById('runtimeStatusLine').textContent = d.running ? 'Sedang berjalan...' : '';
    if (wasRunning && !d.running) { window.location.reload(); }
    wasRunning = d.running;
  });
  block.scrollTop = block.scrollHeight;
})();
</script>
<?php include __DIR__ . '/partials/footer.php'; ?>
