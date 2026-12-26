<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('monitoring.view');

$user = Auth::user();
$canManage = Rbac::can($user['role'], 'server.manage_configuration');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'restart_service') {
        // Special-cased (not the usual flash()+redirect()) because
        // restarting a service can be the panel's own PHP-FPM pool - the
        // response must be fully flushed to the client via
        // fastcgi_finish_request() BEFORE the restart call is made, or the
        // pool could die mid-response. redirect() itself calls exit(),
        // which would happen before the restart call ever runs, so this
        // branch sends the redirect manually instead.
        Rbac::require('server.manage_configuration');
        try {
            $svc = (string) ($_POST['service'] ?? '');
            if (!Validator::serviceName($svc)) {
                throw new InvalidArgumentException('Service tidak dikenal');
            }
            flash('success', "Restart {$svc} dijadwalkan, tunggu beberapa detik lalu muat ulang halaman.");
            ActivityLog::record($user['id'], 'system.service_restart', "Restart service: {$svc}");
            header('Location: /system');
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            sys_service_restart($svc);
        } catch (InvalidArgumentException|RuntimeException $e) {
            flash('error', $e->getMessage());
            if (!headers_sent()) {
                header('Location: /system');
            }
        }
        exit;
    }

    try {
        if ($action === 'check_update') {
            $result = sys_installer_check_update();
            if (!$result['ok']) {
                flash('error', 'Gagal memeriksa update (cek koneksi/kredensial git di server).');
            } elseif ($result['behind'] > 0) {
                flash('success', "Ada update baru: {$result['behind']} commit di belakang.");
            } else {
                flash('success', 'Sudah menggunakan versi terbaru.');
            }
        } elseif ($action === 'self_update') {
            Rbac::require('server.manage_configuration');
            sys_installer_self_update();
            ActivityLog::record($user['id'], 'system.self_update', 'Update panel dimulai');
            flash('success', 'Update dimulai di background - pantau log di bawah.');
        } elseif ($action === 'runtime_task') {
            Rbac::require('server.manage_configuration');
            RuntimeService::startTask(
                (string) ($_POST['kind'] ?? ''),
                (string) ($_POST['task'] ?? ''),
                (string) ($_POST['arg'] ?? ''),
                $user['id']
            );
            flash('success', 'Tugas dimulai di background - pantau progresnya di "Log Tugas" di bawah.');
        } elseif ($action === 'restart_pm2_all') {
            Rbac::require('server.manage_configuration');
            sys_pm2_restart_all();
            ActivityLog::record($user['id'], 'system.pm2_restart_all', 'Restart semua aplikasi Node.js (PM2)');
            flash('success', 'Semua aplikasi Node.js sedang direstart.');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/system');
}

$versionInfo = sys_installer_version_info();
$services = SystemService::serviceStatuses();
$updateRunning = sys_installer_self_update_status() === 'active';
$panelPhpFpmService = 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-fpm';
$nodejsRunningCount = SystemService::nodejsRunningCount();
$runtime = RuntimeService::status();
RuntimeService::syncSettings($runtime);
$runtimeBusy = RuntimeService::taskRunning();

$pageTitle = 'Sistem';
include __DIR__ . '/partials/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <h4 class="fw-bold mb-0">Sistem</h4>
    <p class="text-muted mb-0">Versi panel, update, dan kontrol service</p>
  </div>
</div>

<div class="row g-3 mb-4">
  <div class="col-lg-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Versi</div>
      <div class="card-body">
        <table class="table table-sm mb-3">
          <tbody>
            <tr><th class="text-muted fw-normal" style="width:40%">Commit installer</th><td><code><?= e($versionInfo['commit'] ?: '-') ?></code> <span class="text-muted small"><?= e($versionInfo['commit_date']) ?></span></td></tr>
            <tr><th class="text-muted fw-normal">Nginx</th><td><?= e($versionInfo['nginx'] ?: '-') ?></td></tr>
            <tr><th class="text-muted fw-normal">MariaDB</th><td><?= e($versionInfo['mariadb'] ?: '-') ?></td></tr>
            <tr><th class="text-muted fw-normal">Cloudflared</th><td><?= e($versionInfo['cloudflared'] ?: '-') ?></td></tr>
          </tbody>
        </table>
        <form method="post" class="d-inline">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="check_update">
          <button class="btn btn-outline-secondary"><i class="bi bi-arrow-repeat me-1"></i>Cek Update</button>
        </form>
        <?php if ($canManage): ?>
        <button type="button" class="btn btn-primary ms-2" data-bs-toggle="modal" data-bs-target="#selfUpdateModal" <?= $updateRunning ? 'disabled' : '' ?>>
          <i class="bi bi-cloud-download me-1"></i><?= $updateRunning ? 'Sedang update...' : 'Jalankan Update' ?>
        </button>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-6">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Log Update</div>
      <div class="card-body">
        <pre class="log-viewer mb-0" id="updateLogBlock" data-refresh-url="/ajax_update_log" data-refresh-interval="4000" style="min-height:180px"><?= e(LogService::selfUpdateLog(300)) ?></pre>
        <div class="small text-muted mt-2" id="updateStatusLine"><?= $updateRunning ? 'Sedang berjalan...' : '' ?></div>
      </div>
    </div>
  </div>
</div>

<div class="card stat-card">
  <div class="card-header bg-white fw-semibold">Status &amp; Restart Layanan</div>
  <div class="card-body">
    <div class="row g-2">
      <?php foreach ($services as $name => $status): ?>
        <div class="col-md-6">
          <div class="d-flex justify-content-between align-items-center border rounded px-3 py-2">
            <span><span class="status-dot <?= e($status) ?>"></span><?= e($name) ?><?= $name === $panelPhpFpmService ? ' <span class="badge text-bg-info ms-1">pool panel</span>' : '' ?></span>
            <?php if ($canManage): ?>
            <form method="post" data-confirm="<?= e($name === $panelPhpFpmService
                ? 'Ini pool PHP-FPM yang sedang melayani panel ini sendiri. Restart tetap aman (dijadwalkan beberapa detik), tapi halaman mungkin perlu dimuat ulang manual. Lanjutkan?'
                : "Restart {$name} sekarang?") ?>">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="restart_service">
              <input type="hidden" name="service" value="<?= e($name) ?>">
              <button class="btn btn-sm btn-outline-secondary">Restart</button>
            </form>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      <div class="col-md-6">
        <div class="d-flex justify-content-between align-items-center border rounded px-3 py-2">
          <span><span class="status-dot <?= $nodejsRunningCount > 0 ? 'active' : 'inactive' ?>"></span>PM2 (Node.js Apps) <span class="text-muted small">- <?= e((string) $nodejsRunningCount) ?> online</span></span>
          <?php if ($canManage): ?>
          <form method="post" data-confirm="Restart SEMUA aplikasi Node.js sekarang?">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="restart_pm2_all">
            <button class="btn btn-sm btn-outline-secondary">Restart Semua</button>
          </form>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>


<?php
// Satu tombol tugas runtime: form kecil POST -> runtime_task (konfirmasi opsional lewat data-confirm).
$rtBtn = static function (string $kind, string $task, string $arg, string $label, string $class, string $confirm, bool $busy) {
    ob_start(); ?>
    <form method="post" class="d-inline" data-confirm="<?= e($confirm) ?>">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="runtime_task">
      <input type="hidden" name="kind" value="<?= e($kind) ?>">
      <input type="hidden" name="task" value="<?= e($task) ?>">
      <input type="hidden" name="arg" value="<?= e($arg) ?>">
      <button class="btn btn-sm <?= e($class) ?>" <?= $busy ? 'disabled' : '' ?>><?= $label ?></button>
    </form>
    <?php return (string) ob_get_clean();
};
?>
<div class="card stat-card mt-4" id="runtimeCard">
  <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
    <span>Versi PHP, Node.js, Python &amp; Tools</span>
    <?php if ($runtimeBusy): ?><span class="badge text-bg-warning"><span class="spinner-border spinner-border-sm me-1" style="width:.7rem;height:.7rem;"></span>Tugas sedang berjalan</span><?php endif; ?>
  </div>
  <div class="card-body">
    <p class="text-muted small mb-3">
      Instalasi awal hanya memasang <strong>satu</strong> versi PHP, Node.js, dan Python. Tambah versi lain, update ke patch terbaru,
      ganti versi default, atau pasang tool seperti Composer langsung dari sini. Proses berjalan di background (bisa beberapa menit).
    </p>
    <div class="row g-3">

      <div class="col-lg-6">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="mb-0"><i class="bi bi-filetype-php me-1"></i>PHP</h6>
          <?php if ($canManage && !empty($runtime['php_installed'])): ?>
            <?= $rtBtn('php', 'update', 'all', '<i class="bi bi-arrow-repeat me-1"></i>Update semua', 'btn-outline-primary', 'Update semua versi PHP terpasang ke patch terbaru? Setiap PHP-FPM akan di-restart (termasuk pool panel ini, beberapa detik).', $runtimeBusy) ?>
          <?php endif; ?>
        </div>
        <div class="list-group">
          <?php foreach (PhpService::ALL_VERSIONS as $v): $has = in_array($v, $runtime['php_installed'], true); $isDef = $runtime['php_default'] === $v; ?>
          <div class="list-group-item d-flex justify-content-between align-items-center">
            <span>
              PHP <?= e($v) ?>
              <?php if ($has): ?><span class="text-muted small">&middot; <?= e($runtime['php_versions'][$v] ?? '') ?></span><?php endif; ?>
              <?php if ($isDef): ?><span class="badge text-bg-primary ms-1">default</span><?php endif; ?>
              <?php if (!$has): ?><span class="badge text-bg-light border ms-1">belum terpasang</span><?php endif; ?>
            </span>
            <?php if ($canManage): ?>
            <span class="d-flex gap-1">
              <?php if (!$has): ?>
                <?= $rtBtn('php', 'add', $v, '<i class="bi bi-plus-lg me-1"></i>Tambah', 'btn-outline-success', "Pasang PHP {$v} (paket + ekstensi umum)? Memakan waktu beberapa menit.", $runtimeBusy) ?>
              <?php else: ?>
                <?php if (!$isDef): ?>
                  <?= $rtBtn('php', 'default', $v, 'Jadikan default', 'btn-outline-secondary', "Jadikan PHP {$v} sebagai default CLI (perintah php)? Situs tetap memakai versi masing-masing.", $runtimeBusy) ?>
                <?php endif; ?>
                <a href="/php_settings?v=<?= e($v) ?>" class="btn btn-sm btn-outline-dark"><i class="bi bi-sliders me-1"></i>Pengaturan</a>
                <?= $rtBtn('php', 'update', $v, 'Update', 'btn-outline-primary', "Update PHP {$v} ke patch terbaru? PHP-FPM {$v} akan di-restart.", $runtimeBusy) ?>
              <?php endif; ?>
            </span>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="form-text">PHP default dipakai perintah <code>php</code> di server &amp; Terminal. Versi PHP tiap situs diatur di Website &gt; Settings.</div>
      </div>

      <div class="col-lg-6">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="mb-0"><i class="bi bi-filetype-js me-1"></i>Node.js</h6>
          <?php if ($canManage && !empty($runtime['node_installed'])): ?>
            <?= $rtBtn('node', 'update', 'all', '<i class="bi bi-arrow-repeat me-1"></i>Update semua', 'btn-outline-primary', 'Update semua versi Node.js terpasang ke patch terbaru? Jika versi default ikut berubah, daemon PM2 dimulai ulang singkat.', $runtimeBusy) ?>
          <?php endif; ?>
        </div>
        <div class="list-group">
          <?php foreach (RuntimeService::NODE_CATALOG as $v): $has = in_array($v, $runtime['node_installed'], true); $isDef = $runtime['node_default'] === $v; ?>
          <div class="list-group-item d-flex justify-content-between align-items-center">
            <span>
              Node.js <?= e($v) ?>
              <?php if ($has): ?><span class="text-muted small">&middot; <?= e($runtime['node_versions'][$v] ?? '') ?></span><?php endif; ?>
              <?php if ($isDef): ?><span class="badge text-bg-primary ms-1">default</span><?php endif; ?>
              <?php if (!$has): ?><span class="badge text-bg-light border ms-1">belum terpasang</span><?php endif; ?>
            </span>
            <?php if ($canManage): ?>
            <span class="d-flex gap-1">
              <?php if (!$has): ?>
                <?= $rtBtn('node', 'add', $v, '<i class="bi bi-plus-lg me-1"></i>Tambah', 'btn-outline-success', "Pasang Node.js {$v} lewat NVM?", $runtimeBusy) ?>
              <?php else: ?>
                <?php if (!$isDef): ?>
                  <?= $rtBtn('node', 'default', $v, 'Jadikan default', 'btn-outline-secondary', "Jadikan Node.js {$v} sebagai default (dipakai daemon PM2 & app tanpa versi khusus)? Daemon PM2 dimulai ulang singkat.", $runtimeBusy) ?>
                <?php endif; ?>
                <?= $rtBtn('node', 'update', $v, 'Update', 'btn-outline-primary', "Update Node.js {$v} ke patch terbaru? Paket global (mis. pm2) dibawa ke versi baru.", $runtimeBusy) ?>
              <?php endif; ?>
            </span>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="form-text">Versi Node.js tiap aplikasi diatur di Node.js &gt; Settings &gt; Umum.</div>
      </div>

      <div class="col-lg-6">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h6 class="mb-0"><i class="bi bi-filetype-py me-1"></i>Python <span class="text-muted small fw-normal">&middot; uv <?= e($runtime['uv'] !== '' ? $runtime['uv'] : 'belum terpasang') ?></span></h6>
          <?php if ($canManage && !empty($runtime['python_installed'])): ?>
            <?= $rtBtn('python', 'update', 'all', '<i class="bi bi-arrow-repeat me-1"></i>Update semua', 'btn-outline-primary', 'Update uv dan semua versi Python terpasang ke patch terbaru? Aplikasi Python memakai patch baru setelah di-restart.', $runtimeBusy) ?>
          <?php endif; ?>
        </div>
        <div class="list-group">
          <?php foreach (RuntimeService::PYTHON_CATALOG as $v): $has = in_array($v, $runtime['python_installed'], true); ?>
          <div class="list-group-item d-flex justify-content-between align-items-center">
            <span>
              Python <?= e($v) ?>
              <?php if ($has): ?><span class="text-muted small">&middot; <?= e($runtime['python_versions'][$v] ?? '') ?></span><?php endif; ?>
              <?php if (!$has): ?><span class="badge text-bg-light border ms-1">belum terpasang</span><?php endif; ?>
            </span>
            <?php if ($canManage): ?>
            <span class="d-flex gap-1">
              <?php if (!$has): ?>
                <?= $rtBtn('python', 'add', $v, '<i class="bi bi-plus-lg me-1"></i>Tambah', 'btn-outline-success', "Pasang Python {$v} lewat uv?", $runtimeBusy) ?>
              <?php else: ?>
                <?= $rtBtn('python', 'update', $v, 'Update', 'btn-outline-primary', "Update Python {$v} ke patch terbaru? Virtualenv aplikasi tetap jalan; patch baru dipakai setelah restart.", $runtimeBusy) ?>
              <?php endif; ?>
            </span>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="form-text">Dipasang lewat <code>uv</code> untuk user <code>nodeapps</code>. Tiap aplikasi Python punya virtualenv sendiri (<code>.venv</code>); versinya diatur di aplikasi Python &gt; Settings &gt; Umum.</div>
      </div>

      <div class="col-12">
        <h6 class="mb-2 mt-2"><i class="bi bi-tools me-1"></i>Tools</h6>
        <div class="row g-2">
          <?php foreach (RuntimeService::TOOLS as $key => $label): $ver = $runtime['tools'][$key] ?? ''; ?>
          <div class="col-md-6">
            <div class="d-flex justify-content-between align-items-center border rounded px-3 py-2">
              <span>
                <?= e($label) ?>
                <?php if ($ver !== ''): ?><span class="text-muted small">&middot; <?= e($ver) ?></span>
                <?php else: ?><span class="badge text-bg-light border ms-1">belum terpasang</span><?php endif; ?>
              </span>
              <?php if ($canManage): ?>
              <span class="d-flex gap-1">
                <?php if ($ver === ''): ?>
                  <?= $rtBtn('tool', 'install', $key, '<i class="bi bi-download me-1"></i>Install', 'btn-outline-success', "Pasang {$label}?", $runtimeBusy) ?>
                <?php else: ?>
                  <?= $rtBtn('tool', 'update', $key, 'Update', 'btn-outline-primary', "Update {$label} ke versi terbaru?", $runtimeBusy) ?>
                  <?= $rtBtn('tool', 'remove', $key, 'Hapus', 'btn-outline-danger', in_array($key, ['go', 'bun'], true) ? "Hapus {$label} dari server? Aplikasi {$label} tidak bisa di-deploy ulang sampai dipasang lagi" . ($key === 'bun' ? ' (dan berhenti saat restart)' : '') . '.' : "Hapus {$label} dari server?", $runtimeBusy) ?>
                <?php endif; ?>
              </span>
              <?php endif; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="form-text">Tool terpasang di <code>/usr/local/bin</code>, jadi langsung bisa dipakai di Terminal panel (mis. <code>composer install</code>). Composer &amp; WP-CLI memakai PHP default di atas.</div>
      </div>

      <div class="col-12">
        <h6 class="mb-2 mt-2">Log Tugas</h6>
        <pre class="log-viewer mb-0" id="runtimeLogBlock" data-refresh-url="/ajax_runtime_log" data-refresh-interval="4000" style="min-height:140px"><?= e(LogService::runtimeTaskLog(200)) ?></pre>
        <div class="small text-muted mt-1" id="runtimeStatusLine"><?= $runtimeBusy ? 'Sedang berjalan...' : '' ?></div>
      </div>
    </div>
  </div>
</div>

<?php if ($canManage): ?>
<div class="modal fade" id="selfUpdateModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title">Jalankan Update Panel</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="self_update">
          <div class="alert alert-warning small mb-0">
            Ini akan menjalankan <code>update.sh</code> di server (git pull + redeploy + migrasi database + restart pool PHP-FPM panel). Prosesnya berjalan di background - jangan tutup tab ini, pantau progresnya lewat log di bawah. Panel sempat tidak bisa diakses sebentar saat pool-nya di-restart.
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
          <button type="submit" class="btn btn-primary">Ya, Jalankan Update</button>
        </div>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script nonce="<?= e(csp_nonce()) ?>">
document.getElementById('updateLogBlock').addEventListener('panel:refresh', function (e) {
  var d = e.detail;
  if (!d || !d.ok) return;
  var block = document.getElementById('updateLogBlock');
  // Only follow the tail if the user was already there before this
  // refresh - otherwise every 4s poll yanks them back to the bottom mid-
  // scroll, making it impossible to read earlier lines while an update is
  // running. 20px threshold so "basically at the bottom" still counts.
  var wasAtBottom = block.scrollHeight - block.scrollTop - block.clientHeight < 20;
  block.textContent = d.log;
  if (wasAtBottom) {
    block.scrollTop = block.scrollHeight;
  }
  document.getElementById('updateStatusLine').textContent = d.running ? 'Sedang berjalan...' : '';
});
</script>


<script nonce="<?= e(csp_nonce()) ?>">
(function () {
  var block = document.getElementById('runtimeLogBlock');
  if (!block) return;
  var wasRunning = <?= $runtimeBusy ? 'true' : 'false' ?>;
  block.addEventListener('panel:refresh', function (e) {
    var d = e.detail;
    if (!d || !d.ok) return;
    var atBottom = block.scrollHeight - block.scrollTop - block.clientHeight < 20;
    block.textContent = d.log;
    if (atBottom) { block.scrollTop = block.scrollHeight; }
    document.getElementById('runtimeStatusLine').textContent = d.running ? 'Sedang berjalan...' : '';
    // Tugas baru selesai: muat ulang supaya daftar versi/tombol mengikuti keadaan terbaru.
    if (wasRunning && !d.running) { window.location.reload(); }
    wasRunning = d.running;
  });
  block.scrollTop = block.scrollHeight;
})();
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
