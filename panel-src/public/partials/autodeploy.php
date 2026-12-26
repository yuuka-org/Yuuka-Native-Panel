<?php
/**
 * Halaman tab "Auto Deploy" (webhook git) - dipakai bersama oleh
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
$hookUrl = $hook ? WebhookService::url($hook) : '';
$curlBranch = $hook['branch'] ?? ($git['branch'] ?? 'main');
$statusClass = static fn (?string $s): string => match ($s) {
    'success' => 'success', 'running', 'ping' => 'info', 'rejected', 'failed' => 'danger', 'queued' => 'warning', default => 'secondary',
};
$intro = $adType === 'nodejs'
    ? 'Setiap push ke branch yang dipantau menjalankan git pull, lalu build & restart aplikasi di background - sama seperti tombol Git Pull.'
    : 'Setiap push ke branch yang dipantau menjalankan git pull (fast-forward) di folder website - sama seperti tombol Git Pull.';

$pageTitle = 'Auto Deploy - ' . $autodeploy['label'];
include __DIR__ . ($embed ? '/embed_header.php' : '/header.php');
?>
<div class="d-flex">
<?php include __DIR__ . $autodeploy['nav']; ?>
<div class="flex-grow-1">

<?php if (!$embed): ?>
<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h4 class="fw-bold mb-0">Auto Deploy: <?= e($autodeploy['label']) ?></h4>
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
      <table class="table table-sm table-hover align-middle mb-0 small">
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
