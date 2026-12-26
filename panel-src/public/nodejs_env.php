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

// Handle .env export as a file download before any HTML is emitted.
if (($_GET['export'] ?? '') === '1') {
    $content = EnvService::toDotEnvExport($id);
    ActivityLog::record($user['id'], 'nodejs.env.export', "Export .env untuk {$app['app_name']}");
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $app['app_name'] . '.env"');
    header('Content-Length: ' . strlen($content));
    echo $content;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'set') {
            EnvService::setVariable($id, trim((string) $_POST['key']), (string) $_POST['value'], isset($_POST['is_secret']));
            flash('success', 'Environment variable disimpan. Restart aplikasi agar perubahan diterapkan.');
        } elseif ($action === 'delete') {
            EnvService::deleteVariable($id, (string) $_POST['key']);
            flash('success', 'Environment variable dihapus.');
        } elseif ($action === 'import') {
            $imported = EnvService::importDotEnv($id, (string) ($_POST['dotenv'] ?? ''));
            flash('success', $imported . ' variabel diimpor.');
        } elseif ($action === 'import_file') {
            // Dari file .env yang sudah ada di folder app (File Manager) ...
            $fileName = (string) ($_POST['env_file'] ?? '');
            if (!EnvService::isEnvFileName($fileName)) {
                throw new InvalidArgumentException('Pilih file environment yang valid');
            }
            $content = FileManagerService::readFile('nodeapp', $app['app_name'], $fileName);
            $imported = EnvService::importDotEnv($id, $content);
            if ($imported === 0) {
                throw new InvalidArgumentException("Tidak ada variabel valid (format KEY=value) di {$fileName}");
            }
            ActivityLog::record($user['id'] ?? null, 'nodejs.env_import_file', "Import {$imported} env dari {$fileName} ke {$app['app_name']}");
            flash('success', "{$imported} variabel diimpor dari {$fileName}. Klik Terapkan & Restart agar aktif.");
        } elseif ($action === 'import_upload') {
            // ... atau dari file .env yang diunggah langsung dari komputer (isinya hanya dibaca, tidak disimpan).
            $f = $_FILES['env_upload'] ?? null;
            if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                throw new InvalidArgumentException('Pilih file .env untuk diunggah');
            }
            if ((int) $f['size'] > 512 * 1024) {
                throw new InvalidArgumentException('File terlalu besar untuk file .env (maks 512 KB)');
            }
            $imported = EnvService::importDotEnv($id, (string) file_get_contents((string) $f['tmp_name']));
            if ($imported === 0) {
                throw new InvalidArgumentException('Tidak ada variabel valid (format KEY=value) di file itu');
            }
            flash('success', "{$imported} variabel diimpor dari file yang diunggah. Klik Terapkan & Restart agar aktif.");
        } elseif ($action === 'apply') {
            Rbac::require('nodejs.control');
            NodeService::applyEnv($id, [], true, true);
            flash('success', 'Environment variable diterapkan - redeploy berjalan di background.');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/nodejs_env?id=' . $id . $embedSuffix);
}

$variables = EnvService::listForApp($id);
$envFiles = EnvService::envFilesInAppDir($app['app_name']);
$activeNodejsTab = 'env';

$pageTitle = 'Environment - ' . $app['app_name'];
include __DIR__ . ($embed ? '/partials/embed_header.php' : '/partials/header.php');
?>
<div class="d-flex">
<?php include __DIR__ . '/partials/nodejs_settings_nav.php'; ?>
<div class="flex-grow-1">

<?php if (!$embed): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h4 class="fw-bold mb-0">Environment Variables: <?= e($app['app_name']) ?></h4>
    <p class="text-muted mb-0">Nilai secret disamarkan secara default. Tidak pernah dicatat ke log.</p>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= NodeService::listUrl($app) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Kembali</a>
    <a href="/nodejs_env?id=<?= (int) $id ?>&export=1" class="btn btn-outline-primary"><i class="bi bi-download me-1"></i>Export .env</a>
    <?php if (Rbac::can($user['role'], 'nodejs.control')): ?>
    <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="apply">
      <button class="btn btn-primary"><i class="bi bi-arrow-repeat me-1"></i>Terapkan &amp; Restart</button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php else: ?>
<?php include __DIR__ . '/partials/flash.php'; ?>
<div class="d-flex gap-2 mb-3">
  <a href="/nodejs_env?id=<?= (int) $id ?>&export=1" class="btn btn-sm btn-outline-primary"><i class="bi bi-download me-1"></i>Export .env</a>
  <?php if (Rbac::can($user['role'], 'nodejs.control')): ?>
  <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="apply">
    <button class="btn btn-sm btn-primary"><i class="bi bi-arrow-repeat me-1"></i>Terapkan &amp; Restart</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php
$deployApps = (in_array((string) $app['pm2_name'], NodeService::watchedDeploys(), true) || NodeService::isDeploying($app)) ? [$app] : [];
$deployMode = 'watch';
$deployReloadOnSuccess = false;
include __DIR__ . '/partials/deploy_progress.php';
?>

<div class="card stat-card mb-4">
  <div class="card-body p-0">
    <table class="table mb-0 align-middle">
      <thead class="table-light"><tr><th>Key</th><th>Value</th><th style="width:90px">Secret</th><th class="text-end">Aksi</th></tr></thead>
      <tbody>
        <?php if (empty($variables)): ?>
          <tr><td colspan="4" class="text-center text-muted py-4">Belum ada environment variable</td></tr>
        <?php endif; ?>
        <?php foreach ($variables as $key => $data): $elId = 'val_' . md5($key); ?>
        <tr>
          <td><code><?= e($key) ?></code></td>
          <td>
            <span class="secret-value" id="<?= $elId ?>" data-hidden="1" data-value="<?= e($data['value']) ?>">••••••••</span>
            <button type="button" class="btn btn-sm btn-link" data-toggle-secret="<?= $elId ?>"><i class="bi bi-eye"></i></button>
          </td>
          <td><?= $data['is_secret'] ? '<span class="badge text-bg-warning">Secret</span>' : '<span class="badge text-bg-light border">Plain</span>' ?></td>
          <td class="text-end">
            <form method="post" class="d-inline" data-confirm="Hapus variabel <?= e($key) ?>?">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="key" value="<?= e($key) ?>">
              <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
            </form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="row g-3">
  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Tambah / Ubah Variable</div>
      <div class="card-body">
        <form method="post">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="set">
          <div class="mb-2">
            <label class="form-label">Key</label>
            <input type="text" name="key" class="form-control" pattern="^[A-Z_][A-Z0-9_]{0,127}$" placeholder="DATABASE_URL" required>
          </div>
          <div class="mb-2">
            <label class="form-label">Value</label>
            <input type="text" name="value" class="form-control">
          </div>
          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="is_secret" id="isSecret">
            <label class="form-check-label" for="isSecret">Tandai sebagai secret</label>
          </div>
          <button class="btn btn-primary w-100">Simpan</button>
        </form>
      </div>
    </div>
  </div>
  <div class="col-md-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Import dari .env</div>
      <div class="card-body">
        <form method="post" class="mb-3">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="import_file">
          <label class="form-label small mb-1">Dari file di folder aplikasi (File Manager)</label>
          <div class="input-group">
            <select name="env_file" class="form-select" <?= empty($envFiles) ? 'disabled' : '' ?>>
              <?php if (empty($envFiles)): ?>
                <option>Tidak ada file .env di folder aplikasi</option>
              <?php endif; ?>
              <?php foreach ($envFiles as $f): ?><option value="<?= e($f) ?>"><?= e($f) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-outline-primary" <?= empty($envFiles) ? 'disabled' : '' ?>>Import file</button>
          </div>
        </form>
        <form method="post" enctype="multipart/form-data" class="mb-3">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="import_upload">
          <label class="form-label small mb-1">Atau unggah file .env dari komputer</label>
          <div class="input-group">
            <input type="file" name="env_upload" class="form-control" required>
            <button class="btn btn-outline-primary">Unggah &amp; Import</button>
          </div>
        </form>
        <hr>
        <form method="post">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="import">
          <label class="form-label small mb-1">Atau tempel isi .env</label>
          <textarea name="dotenv" class="form-control mb-3" rows="4" placeholder="KEY=value&#10;ANOTHER_KEY=value"></textarea>
          <button class="btn btn-outline-primary w-100">Import</button>
        </form>
      </div>
    </div>
  </div>
</div>

</div>
</div>

<?php include __DIR__ . ($embed ? '/partials/embed_footer.php' : '/partials/footer.php'); ?>
