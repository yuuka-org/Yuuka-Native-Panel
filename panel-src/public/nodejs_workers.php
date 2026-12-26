<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('nodejs.env.manage');

$user = Auth::user();
$id = (int) ($_GET['id'] ?? 0);
$embed = ($_GET['embed'] ?? '') === '1';
$embedSuffix = $embed ? '&embed=1' : '';
$app = NodeService::find($id);
if ($app === null) {
    flash('error', 'Aplikasi tidak ditemukan');
    redirect('/nodejs');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    Rbac::require('nodejs.control'); // every change here redeploys the app via PM2
    $action = (string) ($_POST['action'] ?? '');
    $workerId = (int) ($_POST['worker_id'] ?? 0);

    try {
        if ($action === 'create') {
            NodeWorkerService::create($id, $_POST, $user['id']);
            flash('success', 'Worker ditambahkan, ecosystem.config.cjs digenerate ulang dan aplikasi di-restart.');
        } elseif ($action === 'update') {
            NodeWorkerService::update($id, $workerId, $_POST, $user['id']);
            flash('success', 'Worker disimpan dan diterapkan.');
        } elseif ($action === 'delete') {
            NodeWorkerService::delete($id, $workerId, $user['id']);
            flash('success', 'Worker dihapus dan prosesnya dihentikan.');
        } elseif ($action === 'adopt') {
            $adopted = NodeWorkerService::adoptManualWorkers($app, $user['id']);
            $note = NodeWorkerService::lastEcosystemNote();
            if ($note !== null) {
                flash(($adopted === [] ? 'error' : 'warning'), $note);
            }
            if ($adopted === []) {
                if ($note === null) {
                    flash('info', 'Tidak ada entri tambahan di ecosystem.config.cjs yang belum dikelola panel.');
                }
            } else {
                NodeService::applyEnv($id, [], false);
                flash('success', 'Diimpor dari ecosystem.config.cjs: ' . implode(', ', $adopted) . '.');
            }
        } elseif ($action === 'apply') {
            NodeService::applyEnv($id, [], true, true);
            flash('success', 'ecosystem.config.cjs digenerate ulang - redeploy aplikasi & semua worker berjalan di background.');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    // Form cepat di tab Umum (nodejs_settings) kembali ke halaman asalnya.
    $back = ($_POST['return'] ?? '') === 'settings' ? '/nodejs_settings' : '/nodejs_workers';
    redirect($back . '?id=' . $id . $embedSuffix);
}

$workers = NodeWorkerService::listForApp($id);
$pm2Map = nodejs_pm2_status_map();
$canControl = Rbac::can($user['role'], 'nodejs.control');

$logWorker = null;
$logContent = '';
if (isset($_GET['log'])) {
    $logWorker = NodeWorkerService::find($id, (int) $_GET['log']);
    if ($logWorker !== null && Rbac::can($user['role'], 'nodejs.logs.view')) {
        $res = nodejs_pm2_logs((string) $logWorker['pm2_name'], 300);
        $logContent = $res['ok'] ? $res['output'] : ('Gagal membaca log: ' . $res['output']);
    }
}

$activeNodejsTab = 'workers';
$pageTitle = 'Worker - ' . $app['app_name'];
include __DIR__ . ($embed ? '/partials/embed_header.php' : '/partials/header.php');

/** Renders the shared add/edit form fields. */
$workerFields = static function (?array $w) use ($app): void {
    $v = static fn (string $k, string $default = ''): string => $w !== null && $w[$k] !== null ? (string) $w[$k] : $default;
    $suffix = $w !== null ? (string) $w['id'] : 'new';
    ?>
    <div class="row g-2">
      <div class="col-md-6">
        <label class="form-label small mb-1">Nama proses PM2</label>
        <input type="text" name="pm2_name" class="form-control form-control-sm" pattern="^[a-zA-Z0-9_\-]{1,64}$" maxlength="64" required
               value="<?= e($v('pm2_name', $app['pm2_name'] . '-worker')) ?>">
      </div>
      <div class="col-md-6">
        <label class="form-label small mb-1">Script (relatif ke folder app)</label>
        <input type="text" name="script" class="form-control form-control-sm" placeholder="<?= e(match (NodeService::runtimeOf($app)) { 'python' => 'worker.py (atau -m, argumen: celery -A proj worker)', 'go' => 'bin/worker (binary dari build command)', 'bun' => 'worker.ts (atau run, argumen: worker)', default => 'src/worker.js' }) ?>" required value="<?= e($v('script')) ?>">
      </div>
      <div class="col-md-6">
        <label class="form-label small mb-1">Argumen (opsional)</label>
        <input type="text" name="args" class="form-control form-control-sm" placeholder="--queue=default" value="<?= e($v('args')) ?>">
      </div>
      <div class="col-md-6">
        <label class="form-label small mb-1">Cron restart (opsional)</label>
        <input type="text" name="cron_restart" class="form-control form-control-sm" placeholder="0 3 * * *" value="<?= e($v('cron_restart')) ?>">
      </div>
      <div class="col-4">
        <label class="form-label small mb-1">Instances</label>
        <input type="number" name="instances" class="form-control form-control-sm" min="1" max="32" value="<?= e($v('instances', '1')) ?>">
      </div>
      <div class="col-4">
        <label class="form-label small mb-1">Exec mode</label>
        <select name="exec_mode" class="form-select form-select-sm">
          <?php foreach (['fork', 'cluster'] as $mode): ?>
          <option value="<?= $mode ?>" <?= $v('exec_mode', 'fork') === $mode ? 'selected' : '' ?>><?= $mode ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-4">
        <label class="form-label small mb-1">Max memory</label>
        <input type="text" name="max_memory_restart" class="form-control form-control-sm" value="<?= e($v('max_memory_restart', '512M')) ?>">
      </div>
      <div class="col-12">
        <label class="form-label small mb-1">Override environment (opsional, format .env)</label>
        <textarea name="env_overrides" class="form-control form-control-sm font-monospace" rows="3" placeholder="PORT=3002&#10;WORKER_CONCURRENCY=4"><?= e($w !== null ? NodeWorkerService::overridesAsDotEnv($w) : '') ?></textarea>
        <div class="form-text">Ditimpakan di atas environment app. Disimpan terenkripsi.</div>
      </div>
      <div class="col-12 d-flex flex-wrap gap-3">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="inherit_env" value="1" id="inh_<?= e($suffix) ?>" <?= $w === null || $w['inherit_env'] ? 'checked' : '' ?>>
          <label class="form-check-label small" for="inh_<?= e($suffix) ?>">Warisi semua env app</label>
        </div>
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="autorestart" value="1" id="ar_<?= e($suffix) ?>" <?= $w === null || $w['autorestart'] ? 'checked' : '' ?>>
          <label class="form-check-label small" for="ar_<?= e($suffix) ?>">Autorestart</label>
        </div>
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="is_enabled" value="1" id="en_<?= e($suffix) ?>" <?= $w === null || $w['is_enabled'] ? 'checked' : '' ?>>
          <label class="form-check-label small" for="en_<?= e($suffix) ?>">Aktif</label>
        </div>
      </div>
    </div>
    <?php
};
?>
<div class="d-flex">
<?php include __DIR__ . '/partials/nodejs_settings_nav.php'; ?>
<div class="flex-grow-1">

<?php if (!$embed): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h4 class="fw-bold mb-0">Worker: <?= e($app['app_name']) ?></h4>
    <p class="text-muted mb-0">Proses PM2 tambahan (queue worker, scheduler, dst.) yang ikut digenerate ke <code>ecosystem.config.cjs</code> dan ikut start/stop/restart bersama aplikasi.</p>
  </div>
  <a href="<?= NodeService::listUrl($app) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Kembali</a>
</div>
<?php else: ?>
<?php include __DIR__ . '/partials/flash.php'; ?>
<?php endif; ?>

<?php
$deployApps = (in_array((string) $app['pm2_name'], NodeService::watchedDeploys(), true) || NodeService::isDeploying($app)) ? [$app] : [];
$deployMode = 'watch';
$deployReloadOnSuccess = true;
include __DIR__ . '/partials/deploy_progress.php';
?>

<?php if ($canControl): ?>
<div class="d-flex flex-wrap gap-2 mb-3">
  <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="apply">
    <button class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat me-1"></i>Terapkan &amp; Restart</button>
  </form>
  <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="adopt">
    <button class="btn btn-sm btn-outline-secondary" title="Ambil entri apps[] tambahan yang ditulis manual di ecosystem.config.cjs"><i class="bi bi-box-arrow-in-down me-1"></i>Import dari ecosystem.config.cjs</button>
  </form>
</div>
<?php endif; ?>

<div class="alert alert-info small py-2">
  <i class="bi bi-info-circle me-1"></i>
  <code>ecosystem.config.cjs</code> selalu digenerate dari database setiap kali env/konfigurasi diterapkan. Tambahkan worker di sini
  (bukan di file) supaya tidak hilang. Entri tambahan yang masih ada di file lama otomatis diimpor sebelum file ditulis ulang.
</div>

<div class="card stat-card mb-4">
  <div class="card-body p-0">
    <table class="table mb-0 align-middle">
      <thead class="table-light"><tr><th>Proses</th><th>Script</th><th>Mode</th><th>Status</th><th class="text-end">Aksi</th></tr></thead>
      <tbody>
        <?php if (empty($workers)): ?>
          <tr><td colspan="5" class="text-center text-muted py-4">Belum ada worker</td></tr>
        <?php endif; ?>
        <?php foreach ($workers as $w): $rt = $pm2Map[$w['pm2_name']] ?? null; ?>
        <tr>
          <td>
            <code><?= e($w['pm2_name']) ?></code>
            <?php if (!$w['is_enabled']): ?><span class="badge text-bg-secondary ms-1">Nonaktif</span><?php endif; ?>
            <?php if (!$w['inherit_env']): ?><span class="badge text-bg-light border ms-1" title="Tidak mewarisi env app">env sendiri</span><?php endif; ?>
          </td>
          <td><code><?= e($w['script']) ?></code><?= $w['args'] ? ' <span class="text-muted small">' . e($w['args']) . '</span>' : '' ?></td>
          <td class="small"><?= e($w['exec_mode']) ?> &times; <?= (int) $w['instances'] ?><br><span class="text-muted"><?= e($w['max_memory_restart']) ?></span></td>
          <td class="small">
            <?php if ($rt): ?>
              <span class="status-dot <?= e((string) $rt['status']) ?>"></span><?= e((string) $rt['status']) ?>
              <br><span class="text-muted"><?= e((string) $rt['cpu_percent']) ?>% &middot; <?= e((string) round(((int) $rt['memory_bytes']) / 1048576, 1)) ?> MB &middot; restart <?= (int) $rt['restart_count'] ?></span>
            <?php else: ?>
              <span class="text-muted">tidak berjalan</span>
            <?php endif; ?>
          </td>
          <td class="text-end text-nowrap">
            <?php if (Rbac::can($user['role'], 'nodejs.logs.view')): ?>
            <a class="btn btn-sm btn-outline-secondary" href="/nodejs_workers?id=<?= (int) $id ?>&log=<?= (int) $w['id'] ?><?= $embedSuffix ?>#workerLog" title="Log"><i class="bi bi-file-text"></i></a>
            <?php endif; ?>
            <?php if ($canControl): ?>
            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#edit_<?= (int) $w['id'] ?>" title="Ubah"><i class="bi bi-pencil"></i></button>
            <form method="post" class="d-inline" data-confirm="Hapus worker <?= e($w['pm2_name']) ?>? Prosesnya akan dihentikan.">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="worker_id" value="<?= (int) $w['id'] ?>">
              <button class="btn btn-sm btn-outline-danger" title="Hapus"><i class="bi bi-trash"></i></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php if ($canControl): ?>
        <tr class="collapse" id="edit_<?= (int) $w['id'] ?>">
          <td colspan="5" class="bg-body-tertiary">
            <form method="post">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="update">
              <input type="hidden" name="worker_id" value="<?= (int) $w['id'] ?>">
              <?php $workerFields($w); ?>
              <button class="btn btn-sm btn-primary mt-2">Simpan &amp; Terapkan</button>
            </form>
          </td>
        </tr>
        <?php endif; ?>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($logWorker !== null): ?>
<div class="card stat-card mb-4" id="workerLog">
  <div class="card-header bg-white fw-semibold">Log: <code><?= e($logWorker['pm2_name']) ?></code> <span class="text-muted small">(300 baris terakhir)</span></div>
  <div class="card-body p-0">
    <pre class="mb-0 p-3 small" style="max-height:420px;overflow:auto;white-space:pre-wrap;"><?= e($logContent !== '' ? $logContent : 'Belum ada output log.') ?></pre>
  </div>
</div>
<?php endif; ?>

<?php if ($canControl): ?>
<div class="card stat-card">
  <div class="card-header bg-white fw-semibold">Tambah Worker</div>
  <div class="card-body">
    <form method="post">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="create">
      <?php $workerFields(null); ?>
      <button class="btn btn-primary mt-3"><i class="bi bi-plus-lg me-1"></i>Tambah &amp; Terapkan</button>
    </form>
  </div>
</div>
<?php endif; ?>

</div>
</div>

<?php include __DIR__ . ($embed ? '/partials/embed_footer.php' : '/partials/footer.php'); ?>
