<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('nodejs.view');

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
    Rbac::require('nodejs.control');

    try {
        NodeService::updateApp(
            $id,
            (string) ($_POST['node_version'] ?? ''),
            trim((string) ($_POST['start_command'] ?? '')),
            trim((string) ($_POST['build_command'] ?? '')) ?: null,
            max(1, (int) ($_POST['instances'] ?? 1)),
            (string) ($_POST['exec_mode'] ?? 'fork'),
            isset($_POST['autorestart']),
            isset($_POST['watch']),
            trim((string) ($_POST['max_memory_restart'] ?? '512M')),
            (string) ($_POST['node_env'] ?? 'production'),
            $user['id'],
            (string) ($_POST['python_version'] ?? ''),
            true
        );
        flash('success', 'Konfigurasi disimpan - redeploy berjalan di background, progresnya tampil di bawah.');
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/nodejs_settings?id=' . $id . $embedSuffix);
}

$nodeVersions = NodeService::allowedNodeVersions();
$isPython = NodeService::isPython($app);
$appRuntime = NodeService::runtimeOf($app);
$isNative = in_array($appRuntime, ['go', 'bun'], true);
$toolVersion = NodeService::toolVersion($appRuntime);
$pythonVersions = NodeService::allowedPythonVersions();
$activeNodejsTab = 'general';
$canControl = Rbac::can($user['role'], 'nodejs.control');

// Semua proses yang ditulis ke ecosystem.config.cjs: app utama + worker.
// Entri apps[] tambahan yang masih ditulis manual di file langsung
// diimpor ke database di sini, supaya tampil dan tidak hilang saat file
// digenerate ulang (hanya mencatat - tidak me-redeploy apa pun).
$adoptedNow = [];
// GET yang menulis ke database: hanya untuk navigasi dari panel sendiri
// (atau buka langsung lewat address bar), bukan link/iframe dari situs lain.
$fetchSite = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'none';
if ($canControl && in_array($fetchSite, ['same-origin', 'none'], true)) {
    try {
        $adoptedNow = NodeWorkerService::adoptManualWorkers($app, $user['id']);
    } catch (Throwable $e) {
        $adoptedNow = [];
    }
}
$workers = NodeWorkerService::listForApp($id);
$pm2Map = nodejs_pm2_status_map();
$procStatus = static function (?array $rt): string {
    if ($rt === null) {
        return '<span class="text-muted">tidak berjalan</span>';
    }
    return '<span class="status-dot ' . e((string) $rt['status']) . '"></span>' . e((string) $rt['status'])
        . ' <span class="text-muted">&middot; ' . e((string) round(((int) $rt['memory_bytes']) / 1048576, 1)) . ' MB</span>';
};

$pageTitle = 'Pengaturan - ' . $app['app_name'];
include __DIR__ . ($embed ? '/partials/embed_header.php' : '/partials/header.php');
?>
<div class="d-flex">
<?php include __DIR__ . '/partials/nodejs_settings_nav.php'; ?>
<div class="flex-grow-1">

<?php if (!$embed): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h4 class="fw-bold mb-0">Pengaturan: <?= e($app['app_name']) ?></h4>
    <p class="text-muted mb-0">Port internal: <code><?= e((string) $app['port']) ?></code> - menyimpan perubahan di bawah langsung me-redeploy aplikasi via PM2.</p>
  </div>
  <a href="<?= NodeService::listUrl($app) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Kembali</a>
</div>
<?php else: ?>
<?php include __DIR__ . '/partials/flash.php'; ?>
<p class="text-muted small">Port internal: <code><?= e((string) $app['port']) ?></code> - menyimpan perubahan langsung me-redeploy aplikasi via PM2.</p>
<?php endif; ?>

<?php
// Deploy terakhir aplikasi ini (live kalau masih berjalan).
$deployApps = [$app];
$deployMode = 'app';
$deployReloadOnSuccess = false;
include __DIR__ . '/partials/deploy_progress.php';
?>

<div class="card stat-card">
  <div class="card-body">
    <form method="post">
      <?= Csrf::field() ?>
      <fieldset <?= Rbac::can($user['role'], 'nodejs.control') ? '' : 'disabled' ?>>
      <div class="row g-3">
        <?php if ($isPython): ?>
        <div class="col-md-3">
          <label class="form-label">Versi Python</label>
          <select name="python_version" class="form-select">
            <?php foreach (array_reverse($pythonVersions) as $v): ?>
              <option value="<?= e($v) ?>" <?= (string) $app['python_version'] === $v ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
            <?php if (!in_array((string) $app['python_version'], $pythonVersions, true)): ?>
              <option value="<?= e((string) $app['python_version']) ?>" selected disabled><?= e((string) $app['python_version']) ?> (belum terpasang)</option>
            <?php endif; ?>
          </select>
          <div class="form-text">Ganti versi = virtualenv dibuat ulang.</div>
        </div>
        <input type="hidden" name="node_env" value="<?= e($app['node_env']) ?>">
        <input type="hidden" name="exec_mode" value="fork">
        <input type="hidden" name="instances" value="1">
        <div class="col-md-9 d-flex align-items-end"><div class="form-text">Satu proses PM2 (fork). Untuk beberapa worker pakai opsi server-nya, mis. <code>gunicorn -w 4</code>.</div></div>
        <?php elseif ($isNative): ?>
        <div class="col-md-3">
          <label class="form-label">Versi <?= e(NodeService::RUNTIMES[$appRuntime]) ?></label>
          <input type="text" class="form-control" value="<?= e($toolVersion !== '' ? $toolVersion : 'belum terpasang') ?>" disabled>
          <div class="form-text">Versi sistem - ganti/update di <a href="/system#runtimeCard">Sistem &gt; Tools</a>.</div>
        </div>
        <?php if ($appRuntime === 'bun'): ?>
        <div class="col-md-3">
          <label class="form-label">NODE_ENV</label>
          <select name="node_env" class="form-select">
            <?php foreach (['production', 'development', 'staging'] as $ne): ?>
              <option value="<?= $ne ?>" <?= $app['node_env'] === $ne ? 'selected' : '' ?>><?= $ne ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php else: ?>
        <input type="hidden" name="node_env" value="<?= e($app['node_env']) ?>">
        <?php endif; ?>
        <input type="hidden" name="exec_mode" value="fork">
        <input type="hidden" name="instances" value="1">
        <div class="col-md-<?= $appRuntime === 'bun' ? '6' : '9' ?> d-flex align-items-end"><div class="form-text">Satu proses PM2 (fork).</div></div>
        <?php else: ?>
        <div class="col-md-3">
          <label class="form-label">Versi Node.js</label>
          <select name="node_version" class="form-select">
            <?php foreach ($nodeVersions as $v): ?>
              <option value="<?= e($v) ?>" <?= $app['node_version'] === $v ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label">NODE_ENV</label>
          <select name="node_env" class="form-select">
            <?php foreach (['production', 'development', 'staging'] as $ne): ?>
              <option value="<?= $ne ?>" <?= $app['node_env'] === $ne ? 'selected' : '' ?>><?= $ne ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label">Exec Mode</label>
          <select name="exec_mode" class="form-select">
            <option value="fork" <?= $app['exec_mode'] === 'fork' ? 'selected' : '' ?>>fork</option>
            <option value="cluster" <?= $app['exec_mode'] === 'cluster' ? 'selected' : '' ?>>cluster</option>
          </select>
        </div>
        <div class="col-md-3">
          <label class="form-label">Instances</label>
          <input type="number" name="instances" class="form-control" value="<?= (int) $app['instances'] ?>" min="1" max="32">
        </div>
        <?php endif; ?>
        <div class="col-md-6">
          <label class="form-label"><?= match ($appRuntime) {
              'python' => 'Start Command (argumen untuk <code>python</code> di <code>.venv</code>)',
              'go' => 'Start Command (binary hasil build + argumen)',
              'bun' => 'Start Command (argumen untuk <code>bun</code>)',
              default => 'Start Command (relatif terhadap folder app)',
          } ?></label>
          <input type="text" name="start_command" class="form-control<?= $appRuntime !== 'node' ? ' font-monospace' : '' ?>" value="<?= e($app['start_command']) ?>" required>
          <?php if ($isPython): ?><div class="form-text">Contoh: <code>app.py</code>, <code>-m uvicorn main:app --host 127.0.0.1 --port $PORT</code>, <code>-m gunicorn -w 2 -b 127.0.0.1:$PORT app:app</code>.</div>
          <?php elseif ($appRuntime === 'go'): ?><div class="form-text">Contoh: <code>bin/app</code>, <code>bin/app --port $PORT</code>. Tiap deploy: <code>go build -o &lt;binary&gt; .</code></div>
          <?php elseif ($appRuntime === 'bun'): ?><div class="form-text">Contoh: <code>index.ts</code>, <code>src/index.ts</code>, <code>run start</code>.</div><?php endif; ?>
        </div>
        <div class="col-md-6">
          <label class="form-label">Build Command (opsional, dijalankan sebelum redeploy<?= $isPython ? ', di dalam .venv' : '' ?>)</label>
          <input type="text" name="build_command" class="form-control<?= $appRuntime !== 'node' ? ' font-monospace' : '' ?>" value="<?= e($app['build_command'] ?? '') ?>" placeholder="<?= e(match ($appRuntime) {
              'python' => 'python manage.py migrate',
              'go' => 'go build -o bin/app ./cmd/server',
              'bun' => 'bun run build',
              default => 'npm run build',
          }) ?>">
          <?php if ($isPython): ?><div class="form-text">Dependency (<code>uv.lock</code> / <code>requirements.txt</code> / <code>pyproject.toml</code>) dipasang otomatis tiap deploy.</div>
          <?php elseif ($appRuntime === 'go'): ?><div class="form-text">Dijalankan sebelum <code>go build</code> default (mis. <code>go mod tidy</code>); berisi <code>go build ...</code> sendiri = build default dilewati.</div>
          <?php elseif ($appRuntime === 'bun'): ?><div class="form-text">Dependency <code>package.json</code> dipasang otomatis tiap deploy (<code>bun install</code>).</div><?php endif; ?>
        </div>
        <div class="col-md-3">
          <label class="form-label">Max Memory Restart</label>
          <input type="text" name="max_memory_restart" class="form-control" value="<?= e($app['max_memory_restart']) ?>" placeholder="512M">
        </div>
        <div class="col-md-3 d-flex flex-column justify-content-end">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="autorestart" id="autorestart" <?= $app['autorestart'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="autorestart">Autorestart</label>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="watch" id="watch" <?= $app['watch'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="watch">Watch files</label>
          </div>
        </div>
      </div>
      <?php if (Rbac::can($user['role'], 'nodejs.control')): ?>
      <div class="alert alert-info mt-3 mb-3 py-2 small mb-0"><i class="bi bi-info-circle me-1"></i>Build Command dijalankan (sebagai user <code>nodeapps</code>, di folder aplikasi) sebelum PM2 di-restart dengan konfigurasi baru.</div>
      <button type="submit" class="btn btn-primary mt-3">Simpan &amp; Redeploy</button>
      <?php endif; ?>
      </fieldset>
    </form>
  </div>
</div>

<div class="card stat-card mt-3">
  <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span class="fw-semibold">Proses di <code>ecosystem.config.cjs</code> <span class="badge text-bg-secondary"><?= 1 + count($workers) ?></span></span>
    <span class="d-flex gap-2">
      <?php if ($canControl): ?>
      <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="collapse" data-bs-target="#quickAddProc"><i class="bi bi-plus-lg me-1"></i>Tambah Proses</button>
      <?php endif; ?>
      <a class="btn btn-sm btn-outline-secondary" href="/nodejs_workers?id=<?= (int) $id ?><?= $embedSuffix ?>"><i class="bi bi-diagram-3 me-1"></i>Kelola di tab Worker</a>
    </span>
  </div>
  <div class="card-body p-0">
    <?php if (($ecoNote = NodeWorkerService::lastEcosystemNote()) !== null): ?>
    <div class="alert alert-warning small m-3 mb-0 py-2"><i class="bi bi-exclamation-triangle me-1"></i><?= e($ecoNote) ?></div>
    <?php endif; ?>
    <?php if ($adoptedNow !== []): ?>
    <div class="alert alert-success small m-3 mb-0 py-2"><i class="bi bi-check2-circle me-1"></i>Diimpor dari file: <?= e(implode(', ', $adoptedNow)) ?> - sekarang dikelola panel dan tidak akan hilang saat env diubah.</div>
    <?php endif; ?>
    <table class="table mb-0 align-middle small">
      <thead class="table-light"><tr><th>Proses PM2</th><th>Script</th><th>Mode</th><th>Status</th></tr></thead>
      <tbody>
        <tr>
          <td><code><?= e($app['pm2_name']) ?></code> <span class="badge text-bg-primary ms-1">Utama</span></td>
          <td><code><?= e($app['start_command']) ?></code></td>
          <td><?= e($app['exec_mode']) ?> &times; <?= (int) $app['instances'] ?></td>
          <td><?= $procStatus($pm2Map[$app['pm2_name']] ?? null) ?></td>
        </tr>
        <?php foreach ($workers as $w): ?>
        <tr>
          <td>
            <code><?= e($w['pm2_name']) ?></code> <span class="badge text-bg-light border ms-1">Worker</span>
            <?php if (!$w['is_enabled']): ?><span class="badge text-bg-secondary ms-1">Nonaktif</span><?php endif; ?>
          </td>
          <td><code><?= e($w['script']) ?></code><?= $w['args'] ? ' <span class="text-muted">' . e($w['args']) . '</span>' : '' ?></td>
          <td><?= e($w['exec_mode']) ?> &times; <?= (int) $w['instances'] ?></td>
          <td><?= $procStatus($w['is_enabled'] ? ($pm2Map[$w['pm2_name']] ?? null) : null) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($canControl): ?>
    <div class="collapse border-top" id="quickAddProc">
      <form method="post" action="/nodejs_workers?id=<?= (int) $id ?><?= $embedSuffix ?>" class="p-3">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="return" value="settings">
        <input type="hidden" name="inherit_env" value="1">
        <input type="hidden" name="autorestart" value="1">
        <input type="hidden" name="is_enabled" value="1">
        <div class="row g-2 align-items-end">
          <div class="col-md-4">
            <label class="form-label small mb-1">Nama proses PM2</label>
            <input type="text" name="pm2_name" class="form-control form-control-sm" pattern="^[a-zA-Z0-9_\-]{1,64}$" maxlength="64" required value="<?= e($app['pm2_name'] . '-worker') ?>">
          </div>
          <div class="col-md-4">
            <label class="form-label small mb-1">Script (relatif ke folder app)</label>
            <input type="text" name="script" class="form-control form-control-sm" placeholder="<?= e(match (NodeService::runtimeOf($app)) { 'python' => 'worker.py (atau -m, argumen: celery -A proj worker)', 'go' => 'bin/worker (binary dari build command)', 'bun' => 'worker.ts (atau run, argumen: worker)', default => 'src/worker.js' }) ?>" required>
          </div>
          <div class="col-md-2">
            <label class="form-label small mb-1">Exec mode</label>
            <select name="exec_mode" class="form-select form-select-sm"><option value="fork">fork</option><option value="cluster">cluster</option></select>
          </div>
          <div class="col-md-2">
            <label class="form-label small mb-1">Instances</label>
            <input type="number" name="instances" class="form-control form-control-sm" min="1" max="32" value="1">
          </div>
          <div class="col-md-3">
            <label class="form-label small mb-1">Max memory</label>
            <input type="text" name="max_memory_restart" class="form-control form-control-sm" value="512M">
          </div>
          <div class="col-md-9">
            <div class="form-text mb-1">Memakai semua env aplikasi ini (sama seperti app utama). Argumen, cron restart dan override env bisa diatur di tab Worker.</div>
          </div>
        </div>
        <button class="btn btn-sm btn-primary mt-2"><i class="bi bi-plus-lg me-1"></i>Tambah &amp; Terapkan</button>
      </form>
    </div>
    <?php endif; ?>
  </div>
</div>

</div>
</div>

<?php include __DIR__ . ($embed ? '/partials/embed_footer.php' : '/partials/footer.php'); ?>
