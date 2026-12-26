<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('backup.view');

$user = Auth::user();

if (($_GET['download'] ?? '') !== '') {
    // Backups moved to the cloud are fetched back for the download.
    try {
        BackupService::streamDownload((int) $_GET['download'], $user['id']);
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
        redirect('/settings_backup');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'restore') {
            Rbac::require('backup.manage');
            BackupService::restore((int) $_POST['id'], $user['id']);
            flash('success', 'Restore berhasil. Backup kondisi sebelumnya otomatis dibuat.');
        } elseif ($action === 'delete') {
            Rbac::require('backup.manage');
            BackupService::delete((int) $_POST['id'], $user['id']);
            flash('success', 'Backup dihapus.');
        } elseif ($action === 'cloud_config_save') {
            Rbac::require('backup.manage');
            CloudBackupService::saveS3Config(
                ($_POST['cloud_enabled'] ?? '') === '1',
                trim((string) ($_POST['cloud_endpoint'] ?? '')),
                trim((string) ($_POST['cloud_region'] ?? '')),
                trim((string) ($_POST['cloud_bucket'] ?? '')),
                trim((string) ($_POST['cloud_access_key'] ?? '')),
                ($_POST['cloud_secret_key'] ?? '') !== '' ? (string) $_POST['cloud_secret_key'] : null,
                trim((string) ($_POST['cloud_path_prefix'] ?? '')),
                $user['id']
            );
            if (($_POST['cloud_enabled'] ?? '') === '1') {
                // Langsung dites supaya salah konfigurasi ketahuan sekarang,
                // bukan diam-diam saat backup berikutnya.
                try {
                    CloudBackupService::testS3();
                    flash('success', 'Konfigurasi Cloud Storage S3 disimpan. Tes koneksi berhasil - file tes .yuuka-panel-test.txt ditulis ke bucket.');
                } catch (RuntimeException $te) {
                    flash('warning', 'Konfigurasi disimpan, tapi ' . lcfirst($te->getMessage()));
                }
            } else {
                flash('success', 'Konfigurasi Cloud Storage S3 disimpan.');
            }
        } elseif ($action === 'storage_policy_save') {
            Rbac::require('backup.manage');
            CloudBackupService::saveStoragePolicy(($_POST['delete_local'] ?? '') === '1', $user['id']);
            flash('success', 'Kebijakan penyimpanan backup disimpan.');
        } elseif ($action === 'cloud_move_all') {
            Rbac::require('backup.manage');
            $res = CloudBackupService::moveAllToCloud($user['id']);
            $msg = "{$res['uploaded']} upload berhasil, {$res['moved']} salinan lokal dihapus (sudah aman di cloud).";
            if ($res['failed'] !== []) {
                flash('warning', $msg . ' Gagal: ' . implode(', ', $res['failed']) . ' - lihat status upload di kartu Cloud Storage.');
            } else {
                flash('success', $msg);
            }
        } elseif ($action === 'cloud_test') {
            Rbac::require('backup.manage');
            CloudBackupService::testS3();
            flash('success', 'Tes koneksi S3 berhasil - file tes .yuuka-panel-test.txt ditulis ke bucket.');
        } elseif ($action === 'cloud_upload') {
            Rbac::require('backup.manage');
            $done = CloudBackupService::uploadExisting((int) $_POST['id'], $user['id']);
            flash('success', 'Backup diunggah ke ' . implode(' & ', $done) . '.');
        } elseif ($action === 'gdrive_config_save') {
            Rbac::require('backup.manage');
            CloudBackupService::saveGdriveConfig(
                ($_POST['gdrive_enabled'] ?? '') === '1',
                ($_POST['gdrive_token'] ?? '') !== '' ? (string) $_POST['gdrive_token'] : null,
                trim((string) ($_POST['gdrive_client_id'] ?? '')),
                ($_POST['gdrive_client_secret'] ?? '') !== '' ? (string) $_POST['gdrive_client_secret'] : null,
                trim((string) ($_POST['gdrive_folder_id'] ?? '')),
                trim((string) ($_POST['gdrive_path_prefix'] ?? '')),
                $user['id']
            );
            flash('success', 'Konfigurasi Google Drive disimpan.');
        } elseif ($action === 'schedule_create') {
            Rbac::require('backup.manage');
            $type = (string) ($_POST['schedule_type'] ?? '');
            $target = (string) ($_POST[$type === 'database' ? 'schedule_db' : ($type === 'website' ? 'schedule_website' : 'schedule_nodejs')] ?? '');
            BackupScheduleService::create(
                $type,
                $target,
                (string) ($_POST['interval_unit'] ?? ''),
                (int) ($_POST['interval_value'] ?? 1),
                $user['id']
            );
            flash('success', 'Jadwal backup dibuat.');
        } elseif ($action === 'schedule_toggle') {
            Rbac::require('backup.manage');
            BackupScheduleService::toggle((int) $_POST['id'], $_POST['enable'] === '1', $user['id']);
            flash('success', 'Status jadwal backup diperbarui.');
        } elseif ($action === 'schedule_delete') {
            Rbac::require('backup.manage');
            BackupScheduleService::delete((int) $_POST['id'], $user['id']);
            flash('success', 'Jadwal backup dihapus.');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/settings_backup');
}

$backups = BackupService::listBackups();
$cloudConfig = CloudBackupService::s3Config();
$s3Last = CloudBackupService::lastStatus('s3');
$gdriveLast = CloudBackupService::lastStatus('gdrive');
$cloudAnyActive = CloudBackupService::isS3Configured() || CloudBackupService::isGdriveConfigured();
$deleteLocal = CloudBackupService::deleteLocalEnabled();
$localCount = 0;
$localBytes = 0;
foreach ($backups as $b) {
    if ($b['status'] === 'completed' && BackupService::hasLocalCopy($b)) {
        $localCount++;
        $localBytes += (int) $b['size_bytes'];
    }
}
// Backblaze B2: region yang dipakai untuk tanda tangan diambil dari endpoint.
$b2Region = preg_match('#^https?://s3\.([a-z0-9-]+)\.backblazeb2\.com/?$#D', $cloudConfig['endpoint'], $m) ? $m[1] : '';
$gdriveConfig = CloudBackupService::gdriveConfig();
$schedules = BackupScheduleService::listAll();
$scheduleWebsites = NginxService::listWebsites();
$scheduleNodeApps = NodeService::listRegisteredApps();
$scheduleDatabases = DatabaseService::listRegistry();
$activeSettingsTab = 'backup';

$pageTitle = 'Pengaturan - Backup & Restore';
include __DIR__ . '/partials/header.php';
include __DIR__ . '/partials/settings_nav.php';

function settings_backup_last_status(?array $st, string $label): void
{
    if ($st === null) {
        return;
    }
    $cls = $st['ok'] ? 'success' : 'danger';
    $what = $st['ok'] ? 'berhasil' : 'GAGAL';
    echo '<div class="alert alert-' . $cls . ' small py-2 mb-3"><strong>Upload ' . e($label) . ' terakhir ' . $what . '</strong> - '
        . e($st['file']) . ' (' . e($st['at']) . ')';
    if (!$st['ok'] && $st['message'] !== '') {
        echo '<div class="mt-1 font-monospace" style="white-space:pre-wrap;word-break:break-word;">' . e($st['message']) . '</div>';
    }
    echo '</div>';
}

function settings_backup_format_bytes(int $bytes): string
{
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = (int) floor(log($bytes, 1024));
    $i = min($i, count($units) - 1);
    return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
}
?>

<div class="mb-4">
  <h4 class="fw-bold mb-0">Backup &amp; Restore</h4>
  <p class="text-muted mb-0">
    Riwayat backup database, website, dan aplikasi Node.js. Restore otomatis membuat backup kondisi saat ini terlebih dahulu.
    Untuk membuat backup baru, gunakan tombol Backup di halaman Website PHP / Node.js Apps / Database masing-masing.
  </p>
</div>

<div class="card stat-card mb-4">
  <div class="card-header bg-white fw-semibold">Cloud Storage (S3 / Backblaze B2)</div>
  <div class="card-body">
    <p class="text-muted small">
      Setiap backup lokal yang berhasil dibuat (manual maupun terjadwal) otomatis diunggah ke sini kalau diaktifkan.
      Backblaze B2 memakai endpoint S3-compatible-nya sendiri (mis. <code>https://s3.us-west-002.backblazeb2.com</code>) - kosongkan Endpoint untuk AWS S3 asli.
      Backup yang dibuat <strong>sebelum</strong> ini diaktifkan tidak ikut terunggah otomatis - gunakan <strong>Pindahkan semua ke Cloud</strong> di kartu Penyimpanan Backup, atau tombol <i class="bi bi-cloud-upload"></i> per backup.
    </p>
    <?php settings_backup_last_status($s3Last, 'S3'); ?>
    <form method="post">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="cloud_config_save">
      <fieldset <?= Rbac::can($user['role'], 'backup.manage') ? '' : 'disabled' ?>>
      <div class="form-check form-switch mb-3">
        <input type="checkbox" class="form-check-input" id="cloudEnabled" name="cloud_enabled" value="1" <?= $cloudConfig['enabled'] ? 'checked' : '' ?>>
        <label class="form-check-label" for="cloudEnabled">Aktifkan upload otomatis ke Cloud Storage</label>
      </div>
      <div class="row g-3">
        <div class="col-md-6">
          <label class="form-label">Endpoint (kosongkan untuk AWS S3)</label>
          <input type="text" name="cloud_endpoint" class="form-control" value="<?= e($cloudConfig['endpoint']) ?>" placeholder="https://s3.us-west-002.backblazeb2.com">
        </div>
        <div class="col-md-3">
          <label class="form-label">Region</label>
          <input type="text" name="cloud_region" class="form-control" value="<?= e($cloudConfig['region']) ?>" placeholder="us-east-1">
          <?php if ($b2Region !== '' && $b2Region !== $cloudConfig['region']): ?>
          <div class="form-text text-warning">Backblaze B2: region yang dipakai otomatis <code><?= e($b2Region) ?></code> (dari endpoint).</div>
          <?php endif; ?>
        </div>
        <div class="col-md-3">
          <label class="form-label">Bucket</label>
          <input type="text" name="cloud_bucket" class="form-control" value="<?= e($cloudConfig['bucket']) ?>" required>
        </div>
        <div class="col-md-4">
          <label class="form-label">Access Key</label>
          <input type="text" name="cloud_access_key" class="form-control" value="<?= e($cloudConfig['access_key']) ?>" autocomplete="off" required>
        </div>
        <div class="col-md-4">
          <label class="form-label">Secret Key</label>
          <input type="password" name="cloud_secret_key" class="form-control" placeholder="<?= $cloudConfig['secret_key'] !== '' ? '•••••••• (kosongkan untuk tidak mengubah)' : '' ?>" autocomplete="new-password">
        </div>
        <div class="col-md-4">
          <label class="form-label">Path Prefix (folder dalam bucket)</label>
          <input type="text" name="cloud_path_prefix" class="form-control" value="<?= e(rtrim($cloudConfig['path_prefix'], '/')) ?>" placeholder="backups">
        </div>
      </div>
      <?php if (Rbac::can($user['role'], 'backup.manage')): ?>
      <button type="submit" class="btn btn-primary mt-3">Simpan Konfigurasi</button>
      <?php if ($cloudConfig['bucket'] !== '' && $cloudConfig['secret_key'] !== ''): ?>
      <button type="submit" form="cloudTestForm" class="btn btn-outline-secondary mt-3 ms-1"><i class="bi bi-plug me-1"></i>Tes Koneksi</button>
      <?php endif; ?>
      <?php endif; ?>
      </fieldset>
    </form>
    <form method="post" id="cloudTestForm" class="d-none">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="cloud_test">
    </form>
  </div>
</div>

<div class="card stat-card mb-4">
  <div class="card-header bg-white fw-semibold">Cloud Storage (Google Drive)</div>
  <div class="card-body">
    <p class="text-muted small">
      Independen dari S3 di atas - bisa diaktifkan salah satu atau keduanya sekaligus, tiap backup akan diunggah ke semua target yang aktif.
    </p>
    <?php settings_backup_last_status($gdriveLast, 'Google Drive'); ?>
    <div class="alert alert-info small mb-3">
      <strong>Cara mendapatkan Token:</strong> Google mengharuskan otorisasi lewat browser, jadi tidak bisa cukup API key seperti S3. Di komputer Anda sendiri (yang ada browser):
      <ol class="mb-0 mt-1">
        <li>Pasang <a href="https://rclone.org/downloads/" target="_blank" rel="noopener">rclone</a>, lalu jalankan: <code>rclone authorize "drive"</code></li>
        <li>Browser akan terbuka, login &amp; izinkan akses ke Google Drive Anda</li>
        <li>rclone akan menampilkan teks JSON (diawali <code>{"access_token":...</code>) di terminal - salin seluruh teks itu ke kolom Token di bawah</li>
      </ol>
    </div>
    <form method="post">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="gdrive_config_save">
      <fieldset <?= Rbac::can($user['role'], 'backup.manage') ? '' : 'disabled' ?>>
      <div class="form-check form-switch mb-3">
        <input type="checkbox" class="form-check-input" id="gdriveEnabled" name="gdrive_enabled" value="1" <?= $gdriveConfig['enabled'] ? 'checked' : '' ?>>
        <label class="form-check-label" for="gdriveEnabled">Aktifkan upload otomatis ke Google Drive</label>
      </div>
      <div class="row g-3">
        <div class="col-md-12">
          <label class="form-label">Token (hasil "rclone authorize drive")</label>
          <textarea name="gdrive_token" class="form-control" rows="3" autocomplete="off" placeholder="<?= $gdriveConfig['token'] !== '' ? '•••••••• (kosongkan untuk tidak mengubah)' : '{&quot;access_token&quot;:&quot;...&quot;,&quot;token_type&quot;:&quot;Bearer&quot;,&quot;refresh_token&quot;:&quot;...&quot;,&quot;expiry&quot;:&quot;...&quot;}' ?>"></textarea>
        </div>
        <div class="col-md-4">
          <label class="form-label">Client ID (opsional)</label>
          <input type="text" name="gdrive_client_id" class="form-control" value="<?= e($gdriveConfig['client_id']) ?>" autocomplete="off">
          <div class="form-text">Kosongkan untuk pakai kuota bersama rclone. Isi kalau punya OAuth client sendiri di Google Cloud Console (kuota lebih besar).</div>
        </div>
        <div class="col-md-4">
          <label class="form-label">Client Secret (opsional)</label>
          <input type="password" name="gdrive_client_secret" class="form-control" placeholder="<?= $gdriveConfig['client_secret'] !== '' ? '•••••••• (kosongkan untuk tidak mengubah)' : '' ?>" autocomplete="new-password">
        </div>
        <div class="col-md-4">
          <label class="form-label">Folder ID (opsional)</label>
          <input type="text" name="gdrive_folder_id" class="form-control" value="<?= e($gdriveConfig['folder_id']) ?>" placeholder="kosongkan untuk root Drive">
        </div>
        <div class="col-md-4">
          <label class="form-label">Path Prefix (subfolder virtual)</label>
          <input type="text" name="gdrive_path_prefix" class="form-control" value="<?= e(rtrim($gdriveConfig['path_prefix'], '/')) ?>" placeholder="backups">
        </div>
      </div>
      <?php if (Rbac::can($user['role'], 'backup.manage')): ?>
      <button type="submit" class="btn btn-primary mt-3">Simpan Konfigurasi</button>
      <?php endif; ?>
      </fieldset>
    </form>
  </div>
</div>

<div class="card stat-card mb-4">
  <div class="card-header bg-white fw-semibold">Penyimpanan Backup</div>
  <div class="card-body">
    <form method="post">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="storage_policy_save">
      <fieldset <?= Rbac::can($user['role'], 'backup.manage') ? '' : 'disabled' ?>>
      <div class="form-check form-switch">
        <input type="checkbox" class="form-check-input" id="deleteLocal" name="delete_local" value="1" <?= $deleteLocal ? 'checked' : '' ?> data-autosubmit>
        <label class="form-check-label" for="deleteLocal">Pindahkan ke cloud: hapus salinan lokal setelah backup berhasil diunggah ke <strong>semua</strong> Cloud Storage yang aktif</label>
      </div>
      <div class="form-text mb-3">
        Salinan lokal hanya dihapus setelah upload terkonfirmasi berhasil. Restore &amp; download tetap bisa - file diambil dulu dari cloud, lalu dihapus lagi setelah selesai.
        Menghapus backup di panel juga menghapus salinannya di cloud.
        <?php if (!$cloudAnyActive): ?><span class="text-warning">Belum ada Cloud Storage aktif - semua backup tetap disimpan lokal.</span><?php endif; ?>
      </div>
      </fieldset>
    </form>
    <div class="d-flex align-items-center gap-3 flex-wrap">
      <span class="small text-muted"><i class="bi bi-hdd me-1"></i><?= (int) $localCount ?> backup masih di server (<?= e(settings_backup_format_bytes($localBytes)) ?>)</span>
      <?php if ($cloudAnyActive && $localCount > 0 && Rbac::can($user['role'], 'backup.manage')): ?>
      <form method="post" class="d-inline" data-confirm="Unggah semua backup lokal yang belum ada di cloud<?= $deleteLocal ? ', lalu hapus salinan lokalnya' : '' ?>?">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="cloud_move_all">
        <button class="btn btn-sm btn-primary"><i class="bi bi-cloud-arrow-up me-1"></i><?= $deleteLocal ? 'Pindahkan semua ke Cloud' : 'Unggah semua ke Cloud' ?></button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="card stat-card mb-4">
  <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
    <span>Jadwal Backup Otomatis</span>
    <?php if (Rbac::can($user['role'], 'backup.manage')): ?>
    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#createScheduleModal"><i class="bi bi-plus-lg me-1"></i>Tambah Jadwal</button>
    <?php endif; ?>
  </div>
  <div class="card-body p-0">
    <table class="table table-hover mb-0 align-middle">
      <thead class="table-light"><tr><th>Tipe</th><th>Target</th><th>Interval</th><th>Terakhir Jalan</th><th>Status</th><th class="text-end">Aksi</th></tr></thead>
      <tbody>
      <?php if (empty($schedules)): ?>
        <tr><td colspan="6" class="text-center text-muted py-4">Belum ada jadwal backup otomatis</td></tr>
      <?php endif; ?>
      <?php foreach ($schedules as $s): ?>
        <tr>
          <td><span class="badge text-bg-light border"><?= e($s['type']) ?></span></td>
          <td><?= e($s['target_name']) ?></td>
          <td>Setiap <?= (int) $s['interval_value'] ?> <?= e($s['interval_unit']) ?></td>
          <td class="small text-muted"><?= e($s['last_run_at'] ?? 'belum pernah') ?><?= $s['last_run_status'] ? ' (' . e($s['last_run_status']) . ')' : '' ?></td>
          <td><?= $s['is_enabled'] ? '<span class="badge text-bg-success">Aktif</span>' : '<span class="badge text-bg-secondary">Nonaktif</span>' ?></td>
          <td class="text-end">
            <?php if (Rbac::can($user['role'], 'backup.manage')): ?>
            <form method="post" class="d-inline">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="schedule_toggle">
              <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
              <input type="hidden" name="enable" value="<?= $s['is_enabled'] ? '0' : '1' ?>">
              <button class="btn btn-sm btn-outline-secondary"><i class="bi <?= $s['is_enabled'] ? 'bi-pause-fill' : 'bi-play-fill' ?>"></i></button>
            </form>
            <form method="post" class="d-inline" data-confirm="Hapus jadwal backup untuk <?= e($s['target_name']) ?>?">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="schedule_delete">
              <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
              <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal fade" id="createScheduleModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title">Tambah Jadwal Backup</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="schedule_create">
          <div class="mb-3">
            <label class="form-label">Tipe</label>
            <select name="schedule_type" class="form-select" id="scheduleType" data-action-change="toggleScheduleTargetFields" required>
              <option value="database">Database</option>
              <option value="website">Website PHP</option>
              <option value="nodejs">Aplikasi Node.js</option>
            </select>
          </div>
          <div class="mb-3" id="scheduleDbField">
            <label class="form-label">Database</label>
            <select name="schedule_db" class="form-select">
              <?php foreach ($scheduleDatabases as $d): ?><option value="<?= e($d['db_name']) ?>"><?= e($d['db_name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3 d-none" id="scheduleWebsiteField">
            <label class="form-label">Website</label>
            <select name="schedule_website" class="form-select">
              <?php foreach ($scheduleWebsites as $w): ?><option value="<?= e($w['domain']) ?>"><?= e($w['domain']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3 d-none" id="scheduleNodejsField">
            <label class="form-label">Aplikasi Node.js</label>
            <select name="schedule_nodejs" class="form-select">
              <?php foreach ($scheduleNodeApps as $a): ?><option value="<?= e($a['app_name']) ?>"><?= e($a['app_name']) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="row g-3">
            <div class="col-6">
              <label class="form-label">Setiap</label>
              <input type="number" name="interval_value" class="form-control" value="1" min="1" max="1000" required>
            </div>
            <div class="col-6">
              <label class="form-label">Satuan</label>
              <select name="interval_unit" class="form-select" required>
                <option value="minute">Menit</option>
                <option value="hour">Jam</option>
                <option value="day" selected>Hari</option>
                <option value="month">Bulan</option>
                <option value="year">Tahun</option>
              </select>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
          <button type="submit" class="btn btn-primary">Simpan</button>
        </div>
      </div>
    </form>
  </div>
</div>
<script nonce="<?= e(csp_nonce()) ?>">
window.PanelActions = window.PanelActions || {};
PanelActions.toggleScheduleTargetFields = function () { return toggleScheduleTargetFields(); };
function toggleScheduleTargetFields() {
  var v = document.getElementById('scheduleType').value;
  document.getElementById('scheduleDbField').classList.toggle('d-none', v !== 'database');
  document.getElementById('scheduleWebsiteField').classList.toggle('d-none', v !== 'website');
  document.getElementById('scheduleNodejsField').classList.toggle('d-none', v !== 'nodejs');
}
</script>

<div class="card stat-card">
  <div class="card-body p-0">
    <table class="table table-hover mb-0 align-middle">
      <thead class="table-light"><tr><th>Tipe</th><th>Target</th><th>Ukuran</th><th>Status</th><th>Lokasi</th><th>Dibuat</th><th class="text-end">Aksi</th></tr></thead>
      <tbody>
      <?php if (empty($backups)): ?>
        <tr><td colspan="7" class="text-center text-muted py-4">Belum ada backup</td></tr>
      <?php endif; ?>
      <?php foreach ($backups as $b): ?>
        <tr>
          <td><span class="badge text-bg-light border"><?= e($b['type']) ?></span></td>
          <td><?= e($b['target_name']) ?></td>
          <td><?= e(settings_backup_format_bytes((int) $b['size_bytes'])) ?></td>
          <td>
            <?php $badgeClass = $b['status'] === 'completed' ? 'success' : ($b['status'] === 'failed' ? 'danger' : 'warning'); ?>
            <span class="badge text-bg-<?= $badgeClass ?>"><?= e($b['status']) ?></span>
          </td>
          <td>
            <?= BackupService::locationBadges($b) ?: '<span class="text-muted">-</span>' ?>
          </td>
          <td class="small text-muted"><?= e($b['created_at']) ?></td>
          <td class="text-end">
            <a href="/settings_backup?download=<?= (int) $b['id'] ?>" class="btn btn-sm btn-outline-secondary"><i class="bi bi-download"></i></a>
            <?php if (Rbac::can($user['role'], 'backup.manage')): ?>
            <?php if ($cloudAnyActive && $b['status'] === 'completed' && BackupService::hasLocalCopy($b)): ?>
            <form method="post" class="d-inline">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="cloud_upload">
              <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
              <button class="btn btn-sm btn-outline-info" title="<?= (empty($b['cloud_uploaded']) && empty($b['cloud_uploaded_gdrive'])) ? 'Upload ke Cloud Storage' : 'Upload ulang ke Cloud Storage' ?>"><i class="bi bi-cloud-upload"></i></button>
            </form>
            <?php endif; ?>
            <button class="btn btn-sm btn-outline-warning" data-bs-toggle="modal" data-bs-target="#restore<?= (int) $b['id'] ?>"><i class="bi bi-arrow-counterclockwise"></i></button>
            <form method="post" class="d-inline" data-confirm="Hapus file backup ini?">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
              <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <div class="modal fade" id="restore<?= (int) $b['id'] ?>" tabindex="-1">
          <div class="modal-dialog">
            <form method="post">
              <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Restore Backup</h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                  <?= Csrf::field() ?>
                  <input type="hidden" name="action" value="restore">
                  <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                  <div class="alert alert-warning">Restore akan menimpa data <?= e($b['target_name']) ?> saat ini. Kondisi sebelum restore akan dibackup otomatis.</div>
                </div>
                <div class="modal-footer">
                  <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                  <button type="submit" class="btn btn-warning">Ya, Restore</button>
                </div>
              </div>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php include __DIR__ . '/partials/footer.php'; ?>
