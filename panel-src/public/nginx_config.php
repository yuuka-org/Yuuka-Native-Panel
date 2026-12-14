<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('server.manage_configuration');

$user = Auth::user();
$tab = ($_GET['tab'] ?? 'domain') === 'default' ? 'default' : 'domain';
$selected = (string) ($_GET['site'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    $action = (string) ($_POST['action'] ?? '');
    $site = (string) ($_POST['site'] ?? '');
    $back = '/nginx_config';

    try {
        switch ($action) {
            case 'save':
                NginxConfigService::save($site, (string) ($_POST['content'] ?? ''), $user['id']);
                flash('success', "Konfigurasi {$site} disimpan, nginx -t lolos, dan nginx di-reload.");
                $back .= '?site=' . urlencode($site);
                break;
            case 'reset':
                flash('success', NginxConfigService::reset($site, $user['id']));
                $back .= '?site=' . urlencode($site);
                break;
            case 'default_save':
                NginxConfigService::saveDefault((string) ($_POST['content'] ?? ''), $user['id']);
                flash('success', 'Konfigurasi default disimpan, nginx -t lolos, dan nginx di-reload.');
                $back .= '?tab=default';
                break;
            case 'default_preset':
                $_SESSION['nginx_default_draft'] = NginxConfigService::presetConfig((string) ($_POST['preset'] ?? ''), trim((string) ($_POST['redirect_domain'] ?? '')));
                flash('info', 'Preset dimuat ke editor. Periksa lalu klik Simpan & Terapkan.');
                $back .= '?tab=default';
                break;
            default:
                throw new InvalidArgumentException('Aksi tidak dikenal');
        }
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash('error', $e->getMessage());
        $back .= (str_contains($back, '?') ? '&' : '?') . ($action === 'save' || $action === 'reset' ? 'site=' . urlencode($site) : 'tab=default');
    }
    redirect($back);
}

$configs = NginxConfigService::listConfigs();
$content = '';
$current = null;
$loadError = null;
if ($tab === 'domain' && $selected !== '') {
    foreach ($configs as $c) {
        if ($c['name'] === $selected) {
            $current = $c;
        }
    }
    if ($current !== null) {
        try {
            $content = NginxConfigService::read($selected);
        } catch (RuntimeException $e) {
            $loadError = $e->getMessage();
        }
    }
}
$default = null;
if ($tab === 'default') {
    $default = NginxConfigService::readDefault();
    if (isset($_SESSION['nginx_default_draft'])) {
        $default['content'] = (string) $_SESSION['nginx_default_draft'];
        unset($_SESSION['nginx_default_draft']);
    }
}

$pageTitle = 'Konfigurasi Nginx';
include __DIR__ . '/partials/header.php';
?>

<div class="mb-3">
  <h4 class="fw-bold mb-0">Konfigurasi Nginx</h4>
  <p class="text-muted mb-0">Ubah konfigurasi per domain dan server default langsung dari panel. Setiap simpan divalidasi <code>nginx -t</code>; bila tidak valid otomatis dibatalkan.</p>
</div>

<ul class="nav nav-tabs mb-3">
  <li class="nav-item"><a class="nav-link <?= $tab === 'domain' ? 'active' : '' ?>" href="/nginx_config">Domain</a></li>
  <li class="nav-item"><a class="nav-link <?= $tab === 'default' ? 'active' : '' ?>" href="/nginx_config?tab=default">Default (catch-all)</a></li>
</ul>

<?php if ($tab === 'domain'): ?>
<div class="row g-3">
  <div class="col-lg-4">
    <div class="card stat-card">
      <div class="card-header bg-white fw-semibold">Vhost</div>
      <div class="list-group list-group-flush">
        <?php if (!$configs): ?><div class="list-group-item text-muted">Belum ada website/domain.</div><?php endif; ?>
        <?php foreach ($configs as $c): ?>
          <a class="list-group-item list-group-item-action d-flex justify-content-between align-items-center <?= $selected === $c['name'] ? 'active' : '' ?>"
             href="/nginx_config?site=<?= e(urlencode($c['name'])) ?>">
            <span><?= e($c['domain']) ?><br><small class="<?= $selected === $c['name'] ? '' : 'text-muted' ?>"><?= e($c['name']) ?>.conf</small></span>
            <span>
              <span class="badge text-bg-secondary"><?= e($c['type']) ?></span>
              <?php if ($c['override']): ?><span class="badge text-bg-warning">manual</span><?php endif; ?>
            </span>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <?php if ($current === null): ?>
      <div class="alert alert-info mb-0">Pilih vhost di kiri untuk melihat dan mengubah konfigurasinya.</div>
    <?php elseif ($loadError !== null): ?>
      <div class="alert alert-danger mb-0"><?= e($loadError) ?></div>
    <?php else: ?>
      <div class="card stat-card">
        <div class="card-header bg-white fw-semibold"><?= e($current['domain']) ?> <small class="text-muted"><?= e($current['name']) ?>.conf</small></div>
        <div class="card-body">
          <?php if ($current['override']): ?>
            <div class="alert alert-warning py-2">Konfigurasi ini <strong>manual</strong>: pengaturan situs (PHP, SSL, redirect, dll) tidak lagi mengubah file ini sampai Anda mengembalikannya ke otomatis.</div>
          <?php else: ?>
            <div class="alert alert-secondary py-2">Konfigurasi otomatis panel. Setelah Anda menyimpan perubahan di sini, vhost ini menjadi <strong>manual</strong> (tidak ditimpa generator).</div>
          <?php endif; ?>
          <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="site" value="<?= e($current['name']) ?>">
            <textarea name="content" class="form-control font-monospace" rows="26" spellcheck="false" style="font-size:.85rem;white-space:pre"><?= e($content) ?></textarea>
            <div class="d-flex gap-2 mt-3">
              <button class="btn btn-primary" name="action" value="save" onclick="return confirm('Simpan dan terapkan konfigurasi ini?')">Simpan &amp; Terapkan</button>
              <?php if ($current['override']): ?>
                <button class="btn btn-outline-secondary" name="action" value="reset" onclick="return confirm('Kembalikan ke konfigurasi otomatis panel?')">Kembalikan ke otomatis</button>
              <?php endif; ?>
            </div>
          </form>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php else: ?>
<div class="row g-3">
  <div class="col-lg-4">
    <div class="card stat-card">
      <div class="card-header bg-white fw-semibold">Preset</div>
      <div class="card-body">
        <form method="post">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="default_preset">
          <?php foreach (NginxConfigService::PRESETS as $key => $label): ?>
            <div class="form-check mb-2">
              <input class="form-check-input" type="radio" name="preset" id="p_<?= e($key) ?>" value="<?= e($key) ?>" <?= $key === 'tutup' ? 'checked' : '' ?>>
              <label class="form-check-label small" for="p_<?= e($key) ?>"><?= e($label) ?></label>
            </div>
          <?php endforeach; ?>
          <input type="text" name="redirect_domain" class="form-control form-control-sm mb-2" placeholder="domain tujuan (untuk preset alihkan)">
          <button class="btn btn-outline-primary btn-sm">Muat ke editor</button>
        </form>
        <hr>
        <p class="small text-muted mb-0">Server default menangkap host yang tidak cocok dengan vhost mana pun (akses lewat IP, domain asing, scanner). Berkas: <code>/etc/nginx/conf.d/00-yuuka-default-ssl.conf</code>. Bila port 80 sudah dipakai slot wildcard sebagai <code>default_server</code>, gunakan preset "HTTPS saja" - nginx -t akan menolak bentrok dan perubahan dibatalkan otomatis.</p>
      </div>
    </div>
  </div>
  <div class="col-lg-8">
    <div class="card stat-card">
      <div class="card-header bg-white fw-semibold">Server default <?php if (!$default['exists']): ?><span class="badge text-bg-warning">belum ada, ini preset bawaan</span><?php endif; ?></div>
      <div class="card-body">
        <form method="post">
          <?= Csrf::field() ?>
          <textarea name="content" class="form-control font-monospace" rows="22" spellcheck="false" style="font-size:.85rem;white-space:pre"><?= e($default['content']) ?></textarea>
          <button class="btn btn-primary mt-3" name="action" value="default_save" onclick="return confirm('Simpan dan terapkan konfigurasi default?')">Simpan &amp; Terapkan</button>
        </form>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/partials/footer.php'; ?>
