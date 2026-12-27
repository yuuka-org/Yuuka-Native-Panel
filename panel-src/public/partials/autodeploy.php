<?php
/**
 * Halaman tab "Deploy" (webhook git, riwayat deploy, rollback) - dipakai bersama oleh
 * website_autodeploy.php dan nodejs_autodeploy.php. Menangani POST-nya
 * sendiri lalu merender halaman.
 *
 * @var array{type:string,id:int,label:string,manage:string,self:string,nav:string,back:string} $autodeploy
 * @var array $user
 * @var bool $embed
 * @var string $embedSuffix
 */
$adType = $autodeploy['type'];
$adId = $autodeploy['id'];
$adSelf = $autodeploy['self'] . '?id=' . $adId . $embedSuffix;
$canManage = Rbac::can($user['role'], $autodeploy['manage']);
$onceKey = "{$adType}:{$adId}";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    Rbac::require($autodeploy['manage']);
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'enable' || $action === 'regenerate') {
            $branch = $action === 'enable' ? (string) ($_POST['branch'] ?? '') : (WebhookService::forTarget($adType, $adId)['branch'] ?? null);
            $_SESSION['webhook_secret_once'][$onceKey] = WebhookService::enable($adType, $adId, $branch, $user['id']);
            flash('success', $action === 'enable' ? 'Webhook diaktifkan. Pasang URL & secret di bawah ke server git Anda.' : 'Secret baru dibuat - secret lama tidak berlaku lagi.');
        } elseif ($action === 'update') {
            WebhookService::update($adType, $adId, ($_POST['enabled'] ?? '') === '1', (string) ($_POST['branch'] ?? ''), $user['id']);
            flash('success', 'Pengaturan webhook disimpan.');
        } elseif ($action === 'delete') {
            WebhookService::disable($adType, $adId, $user['id']);
            flash('success', 'Webhook dihapus - URL lama tidak bisa dipakai lagi.');
        } elseif ($action === 'zero_downtime' && $adType === 'nodejs') {
            $on = ($_POST['enabled'] ?? '') === '1';
            NodeService::setZeroDowntime($adId, $on, $user['id']);
            flash('success', $on
                ? 'Deploy tanpa jeda aktif - berlaku mulai deploy berikutnya (Git Pull, webhook, rollback, simpan pengaturan / env).'
                : 'Deploy tanpa jeda dinonaktifkan - deploy berikutnya kembali stop lalu start.');
        } elseif ($action === 'rollback') {
            $rb = DeployService::rollback($adType, $adId, (string) ($_POST['commit'] ?? ''), ($_POST['pause_webhook'] ?? '') === '1', $user['id']);
            flash('success', match ($rb['restart']) {
                'deploying' => "Kode sekarang di commit {$rb['commit']}. Build & restart berjalan di background - progres di Settings > Umum.",
                'stopped' => "Kode sekarang di commit {$rb['commit']}. Aplikasi sedang Stop, jadi tidak di-restart.",
                default => "Kode sekarang di commit {$rb['commit']}.",
            });
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect($adSelf);
}

$hook = WebhookService::forTarget($adType, $adId);
$secretOnce = $_SESSION['webhook_secret_once'][$onceKey] ?? null;
unset($_SESSION['webhook_secret_once'][$onceKey]);
$git = ($adType === 'nodejs' ? NodeService::gitStatus($adId) : NginxService::gitStatus($adId)) ?? ['is_git' => false];
$deliveries = $hook ? WebhookService::deliveries((int) $hook['id']) : [];
$history = DeployService::history($adType, $adId);
$zdApp = $adType === 'nodejs' ? NodeService::find($adId) : null;
$zdPort = $zdApp !== null ? NodeService::zdPortOf($zdApp) : null;
$log = $git['is_git'] ? DeployService::commits($adType, $adId) : null;
$deployedShorts = [];
foreach ($history as $h) {
    if ($h['status'] !== 'failed' && $h['commit_after'] !== '') {
        $deployedShorts[] = (string) $h['commit_after'];
    }
}
$wasDeployed = static function (string $hash) use ($deployedShorts): bool {
    foreach ($deployedShorts as $short) {
        if (str_starts_with($hash, $short)) {
            return true;
        }
    }
    return false;
};
$sourceLabel = static fn (string $s): string => match ($s) { 'webhook' => 'Webhook', 'rollback' => 'Rollback', default => 'Git Pull' };
$historyClass = static fn (string $s): string => match ($s) {
    'success' => 'success', 'deploying' => 'info', 'failed' => 'danger', 'stopped' => 'warning', default => 'secondary',
};
$hookUrl = $hook ? WebhookService::url($hook) : '';
$curlBranch = $hook['branch'] ?? ($git['branch'] ?? 'main');
$statusClass = static fn (?string $s): string => match ($s) {
    'success' => 'success', 'running', 'ping' => 'info', 'rejected', 'failed' => 'danger', 'queued' => 'warning', default => 'secondary',
};
$intro = $adType === 'nodejs'
    ? 'Rollback ke commit sebelumnya, riwayat deploy, dan webhook yang menjalankan Git Pull + build & restart setiap ada push.'
    : 'Rollback ke commit sebelumnya, riwayat deploy, dan webhook yang menjalankan Git Pull setiap ada push.';

$pageTitle = 'Deploy - ' . $autodeploy['label'];
include __DIR__ . ($embed ? '/embed_header.php' : '/header.php');
?>
<div class="d-flex">
<?php include __DIR__ . $autodeploy['nav']; ?>
<div class="flex-grow-1">

<?php if (!$embed): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h4 class="fw-bold mb-0">Deploy: <?= e($autodeploy['label']) ?></h4>
    <p class="text-muted mb-0"><?= e($intro) ?></p>
  </div>
  <a href="<?= e($autodeploy['back']) ?>" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Kembali</a>
</div>
<?php else: ?>
<?php include __DIR__ . '/flash.php'; ?>
<p class="text-muted small"><?= e($intro) ?></p>
<?php endif; ?>

<?php if (!$git['is_git']): ?>
<div class="alert alert-warning small">
  <i class="bi bi-exclamation-triangle me-1"></i>Folder ini belum berupa repo git. Clone repo dulu (isi URL Git saat membuat, atau <code>git clone</code> lewat Terminal) - sebelum itu webhook akan menolak setiap push.
</div>
<?php endif; ?>

<?php if ($log !== null): ?>
<div class="card stat-card mb-3" id="rollback">
  <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-clock-history me-1"></i>Rollback</span>
    <span class="small text-muted fw-normal">Branch <code><?= e((string) ($git['branch'] ?? '?')) ?></code></span>
  </div>
  <div class="card-body pb-2">
    <p class="small text-muted mb-2">
      Pindahkan kode ke commit lain di branch ini (mundur, atau maju lagi ke commit yang lebih baru).
      <?= $adType === 'nodejs' ? 'Aplikasi lalu di-build & restart di background.' : 'Website langsung melayani isi commit itu.' ?>
      Perubahan lokal yang belum di-commit tidak dibuang, file di luar git (<code>.env</code>, upload<?= $adType === 'nodejs' ? ', <code>node_modules</code>' : '' ?>) tidak disentuh.
      Git Pull / push berikutnya membawa kode kembali ke commit terbaru di remote.
    </p>
    <?php if ($canManage): ?>
    <form method="post" data-confirm="Pindahkan kode ke commit yang dipilih?">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="rollback">
      <?php if ($hook !== null && $hook['enabled']): ?>
      <div class="form-check mb-2 small">
        <input class="form-check-input" type="checkbox" name="pause_webhook" value="1" id="pauseWebhook" checked>
        <label class="form-check-label" for="pauseWebhook">Jeda webhook auto-deploy (supaya push berikutnya tidak langsung menimpa rollback ini)</label>
      </div>
      <?php endif; ?>
    <?php endif; ?>
      <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small" id="commitTable">
          <thead><tr><th>Commit</th><th>Pesan</th><th>Penulis</th><th>Waktu</th><th></th></tr></thead>
          <tbody>
          <?php $headSeen = false; foreach ($log['commits'] as $c): $isHead = $c['hash'] === $log['head']; ?>
            <tr class="<?= $isHead ? 'table-active' : '' ?>">
              <td class="text-nowrap"><code><?= e($c['short']) ?></code></td>
              <td class="text-break">
                <?= e($c['subject']) ?>
                <?php if ($isHead): ?><span class="badge text-bg-success ms-1">Aktif</span><?php endif; ?>
                <?php if ($c['hash'] === $log['upstream'] && !$isHead): ?><span class="badge text-bg-info ms-1">Terbaru di remote</span><?php endif; ?>
                <?php if (!$isHead && $wasDeployed($c['hash'])): ?><span class="badge text-bg-light border ms-1">pernah di-deploy</span><?php endif; ?>
              </td>
              <td class="text-nowrap"><?= e($c['author']) ?></td>
              <td class="text-nowrap" title="<?= e(gmdate('Y-m-d H:i', $c['time'])) ?> UTC"><?= e(gmdate('Y-m-d H:i', $c['time'])) ?></td>
              <td class="text-end text-nowrap">
                <?php if (!$isHead && $canManage): ?>
                  <button class="btn btn-sm <?= $headSeen ? 'btn-outline-warning' : 'btn-outline-primary' ?>" name="commit" value="<?= e($c['hash']) ?>">
                    <?= $headSeen ? '<i class="bi bi-arrow-counterclockwise me-1"></i>Rollback ke sini' : '<i class="bi bi-arrow-up me-1"></i>Maju ke sini' ?>
                  </button>
                <?php endif; ?>
              </td>
            </tr>
          <?php if ($isHead) { $headSeen = true; } endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php if ($canManage): ?>
    </form>
    <?php endif; ?>
    <div class="form-text">Ditampilkan <?= count($log['commits']) ?> commit terakhir yang ada di server (repo yang di-clone panel bersifat dangkal: riwayatnya mulai dari commit saat clone).</div>
  </div>
</div>
<?php endif; ?>

<div class="card stat-card mb-3">
  <div class="card-header bg-white fw-semibold"><i class="bi bi-list-check me-1"></i>Riwayat deploy</div>
  <div class="card-body p-0">
    <?php if ($history === []): ?>
      <p class="text-muted text-center py-4 mb-0">Belum ada deploy yang tercatat. Git Pull, webhook, dan rollback yang mengubah commit akan muncul di sini.</p>
    <?php else: ?>
    <div class="table-responsive">
      <table class="table table-sm table-hover align-middle mb-0 small" id="deployHistory">
        <thead><tr><th>Waktu</th><th>Sumber</th><th>Commit</th><th>Status</th><th>Keterangan</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
          <tr>
            <td class="text-nowrap"><?= e((string) $h['created_at']) ?></td>
            <td class="text-nowrap"><?= e($sourceLabel((string) $h['source'])) ?><?= $h['username'] ? ' <span class="text-muted">' . e((string) $h['username']) . '</span>' : '' ?></td>
            <td class="text-nowrap"><code><?= e((string) ($h['commit_before'] ?: '-')) ?></code> <i class="bi bi-arrow-right"></i> <code><?= e((string) ($h['commit_after'] ?: '-')) ?></code></td>
            <td><span class="badge text-bg-<?= $historyClass((string) $h['status']) ?>"><?= e((string) $h['status']) ?></span></td>
            <td class="text-break"><?= e((string) $h['message']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<?php if ($zdApp !== null): ?>
<div class="card stat-card mb-3" id="zeroDowntime">
  <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
    <span><i class="bi bi-arrow-repeat me-1"></i>Deploy tanpa jeda</span>
    <span class="badge text-bg-<?= $zdPort !== null ? 'success' : 'secondary' ?>"><?= $zdPort !== null ? 'Aktif' : 'Nonaktif' ?></span>
  </div>
  <div class="card-body">
    <p class="small text-muted mb-2">
      Tanpa ini, setiap deploy menghentikan aplikasi lalu menjalankannya lagi: pengunjung mendapat
      <code>502</code> selama aplikasi start. Dengan ini, versi baru dijalankan dulu di port cadangan
      <?= $zdPort !== null ? '<code>' . (int) $zdPort . '</code>' : '' ?>, Nginx dialihkan ke sana
      (request yang sedang berjalan di versi lama dibiarkan selesai), baru proses utama di-restart dan
      Nginx dikembalikan. Kalau versi baru gagal start, deploy dibatalkan dan versi lama tetap melayani.
    </p>
    <ul class="small text-muted mb-3">
      <li>Aplikasi harus mendengarkan port dari env <code>PORT</code> (bukan port yang ditulis di kode).</li>
      <li>Selama deploy ada dua salinan aplikasi berjalan beberapa detik: RAM dua kali lipat, dan job terjadwal / koneksi bot di dalam proses utama ikut berjalan dua kali. Worker (tab Worker) tetap di-restart biasa.</li>
      <li>Berlaku untuk trafik lewat domain (Nginx) dan untuk deploy: Git Pull, webhook, rollback, simpan pengaturan / env. Tombol Restart tetap restart biasa.</li>
    </ul>
    <?php if ($canManage): ?>
    <form method="post" action="<?= e($adSelf) ?>" class="d-flex gap-2"<?= $zdPort !== null ? ' data-confirm="Nonaktifkan deploy tanpa jeda? Vhost Nginx kembali langsung ke port aplikasi."' : '' ?>>
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="zero_downtime">
      <input type="hidden" name="enabled" value="<?= $zdPort !== null ? '0' : '1' ?>">
      <button type="submit" class="btn btn-sm <?= $zdPort !== null ? 'btn-outline-secondary' : 'btn-primary' ?>">
        <?= $zdPort !== null ? 'Nonaktifkan' : '<i class="bi bi-lightning-charge me-1"></i>Aktifkan deploy tanpa jeda' ?>
      </button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<h5 class="fw-semibold mt-4 mb-3"><i class="bi bi-rocket-takeoff me-1"></i>Webhook auto-deploy</h5>

<?php if ($secretOnce !== null): ?>
<div class="alert alert-success">
  <div class="fw-semibold mb-1"><i class="bi bi-key me-1"></i>Secret webhook</div>
  <div class="input-group input-group-sm mb-1">
    <input type="text" class="form-control font-monospace" value="<?= e($secretOnce) ?>" readonly id="webhookSecret">
    <button type="button" class="btn btn-outline-secondary" data-copy="<?= e($secretOnce) ?>" title="Salin"><i class="bi bi-clipboard"></i></button>
  </div>
  <div class="small">Simpan sekarang - secret hanya ditampilkan sekali. Kalau hilang, buat secret baru.</div>
</div>
<?php endif; ?>

<?php if ($hook === null): ?>
<div class="card stat-card mb-3">
  <div class="card-header bg-white fw-semibold">Webhook belum aktif</div>
  <div class="card-body">
    <?php if ($canManage): ?>
    <form method="post" class="row g-2 align-items-end">
      <?= Csrf::field() ?>
      <input type="hidden" name="action" value="enable">
      <div class="col-sm-6">
        <label class="form-label">Branch yang dipantau</label>
        <input type="text" name="branch" class="form-control" maxlength="200" placeholder="<?= e(($git['branch'] ?? '') !== '' ? $git['branch'] . ' (branch saat ini)' : 'kosong = branch saat ini') ?>">
        <div class="form-text">Kosong = branch yang sedang di-checkout di server. Push ke branch lain diabaikan.</div>
      </div>
      <div class="col-sm-6">
        <button class="btn btn-primary"><i class="bi bi-rocket-takeoff me-1"></i>Aktifkan Webhook</button>
      </div>
    </form>
    <?php else: ?>
    <p class="text-muted mb-0">Webhook belum diaktifkan.</p>
    <?php endif; ?>
  </div>
</div>
<?php else: ?>
<div class="row g-3 mb-3">
  <div class="col-lg-7">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold d-flex justify-content-between align-items-center">
        <span>Webhook</span>
        <span class="badge text-bg-<?= $hook['enabled'] ? 'success' : 'secondary' ?>"><?= $hook['enabled'] ? 'Aktif' : 'Dijeda' ?></span>
      </div>
      <div class="card-body">
        <label class="form-label">Payload URL</label>
        <div class="input-group mb-1">
          <input type="text" class="form-control font-monospace small" value="<?= e($hookUrl) ?>" readonly id="webhookUrl">
          <button type="button" class="btn btn-outline-secondary" data-copy="<?= e($hookUrl) ?>" title="Salin"><i class="bi bi-clipboard"></i></button>
        </div>
        <?php if (str_starts_with($hookUrl, 'http://')): ?>
        <div class="form-text text-warning mb-2"><i class="bi bi-exclamation-triangle me-1"></i>Panel belum memakai HTTPS: token GitLab / X-Yuuka-Token terkirim tanpa enkripsi. Tanda tangan HMAC (GitHub, Gitea, Bitbucket) tetap aman, tapi aktifkan SSL panel bila bisa.</div>
        <?php endif; ?>
        <div class="small text-muted mb-3">Secret: <em>tersimpan terenkripsi, hanya ditampilkan sekali saat dibuat.</em></div>

        <?php if ($canManage): ?>
        <form method="post" class="row g-2 align-items-end mb-3">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="update">
          <div class="col-sm-6">
            <label class="form-label">Branch yang dipantau</label>
            <input type="text" name="branch" class="form-control" maxlength="200" value="<?= e((string) ($hook['branch'] ?? '')) ?>" placeholder="<?= e(($git['branch'] ?? '') !== '' ? $git['branch'] . ' (branch saat ini)' : 'kosong = branch saat ini') ?>">
          </div>
          <div class="col-sm-3">
            <div class="form-check form-switch mb-2">
              <input class="form-check-input" type="checkbox" role="switch" name="enabled" value="1" id="webhookEnabled" <?= $hook['enabled'] ? 'checked' : '' ?>>
              <label class="form-check-label" for="webhookEnabled">Aktif</label>
            </div>
          </div>
          <div class="col-sm-3"><button class="btn btn-primary w-100">Simpan</button></div>
        </form>
        <div class="d-flex flex-wrap gap-2">
          <form method="post" data-confirm="Buat secret baru? Secret lama langsung tidak berlaku - perbarui juga di server git.">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="regenerate">
            <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-repeat me-1"></i>Buat Secret Baru</button>
          </form>
          <form method="post" data-confirm="Hapus webhook? URL ini langsung tidak bisa dipakai lagi.">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="delete">
            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1"></i>Hapus Webhook</button>
          </form>
        </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <div class="col-lg-5">
    <div class="card stat-card h-100">
      <div class="card-header bg-white fw-semibold">Cara memasang</div>
      <div class="card-body small">
        <p class="mb-2"><strong>GitHub</strong>: Settings &rarr; Webhooks &rarr; Add webhook. Payload URL di atas, Content type <code>application/json</code>, Secret, event <em>Just the push event</em>.</p>
        <p class="mb-2"><strong>GitLab</strong>: Settings &rarr; Webhooks. URL di atas, <em>Secret token</em> = secret, centang <em>Push events</em>.</p>
        <p class="mb-2"><strong>Gitea / Forgejo</strong>: Settings &rarr; Webhooks &rarr; Add webhook (Gitea). Target URL, POST, <code>application/json</code>, Secret, trigger <em>Push events</em>.</p>
        <p class="mb-2"><strong>Bitbucket Cloud</strong>: Repository settings &rarr; Webhooks. URL, Secret, trigger <em>Repository push</em>.</p>
        <p class="mb-1"><strong>CI / curl</strong>:</p>
        <pre class="bg-body-tertiary p-2 rounded mb-0 text-wrap"><code>curl -fsS -X POST -H "X-Yuuka-Token: SECRET" -d '{"ref":"refs/heads/<?= e((string) $curlBranch) ?>"}' '<?= e($hookUrl) ?>'</code></pre>
      </div>
    </div>
  </div>
</div>

<div class="card stat-card">
  <div class="card-header bg-white fw-semibold">Riwayat kiriman (<?= count($deliveries) ?> terakhir)</div>
  <div class="card-body p-0">
    <?php if ($deliveries === []): ?>
      <p class="text-muted text-center py-4 mb-0">Belum ada kiriman. Gunakan tombol <em>Test</em> / <em>Redeliver</em> di server git untuk mencoba.</p>
    <?php else: ?>
    <div class="table-responsive">
      <table class="table table-sm table-hover align-middle mb-0 small" id="webhookDeliveries">
        <thead><tr><th>Waktu</th><th>Sumber</th><th>Ref</th><th>Commit</th><th>Status</th><th>Keterangan</th><th class="text-end">Durasi</th></tr></thead>
        <tbody>
        <?php foreach ($deliveries as $d): ?>
          <tr>
            <td class="text-nowrap"><?= e((string) $d['received_at']) ?></td>
            <td class="text-nowrap"><?= e((string) $d['provider']) ?> <span class="text-muted"><?= e((string) $d['ip_address']) ?></span></td>
            <td><?= $d['ref'] !== '' ? '<code>' . e((string) $d['ref']) . '</code>' : '<span class="text-muted">-</span>' ?></td>
            <td><?= $d['commit_after'] !== '' ? '<code>' . e(substr((string) $d['commit_after'], 0, 10)) . '</code>' : '<span class="text-muted">-</span>' ?></td>
            <td><span class="badge text-bg-<?= $statusClass((string) $d['status']) ?>"><?= e((string) $d['status']) ?></span></td>
            <td class="text-break"><?= e((string) $d['message']) ?></td>
            <td class="text-end text-nowrap"><?= $d['duration_ms'] !== null ? e(number_format((int) $d['duration_ms'] / 1000, 1)) . ' s' : '-' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>


</div>
</div>

<?php include __DIR__ . ($embed ? '/embed_footer.php' : '/footer.php'); ?>
