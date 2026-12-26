<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('website.view');

$user = Auth::user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            Rbac::require('website.create');
            $site = NginxService::createWebsite(
                trim((string) ($_POST['domain'] ?? '')),
                (string) ($_POST['php_version'] ?? ''),
                $user['id'],
                trim((string) ($_POST['git_repo_url'] ?? '')) ?: null,
                trim((string) ($_POST['git_branch'] ?? '')) ?: null
            );
            $sslNote = '';
            if (isset($_POST['auto_ssl'])) {
                $sslErr = SSLService::tryAutoIssue($site['domain'], (string) $user['email'], $user['id']);
                $sslNote = $sslErr === null ? ' SSL berhasil diterbitkan.' : '';
                if ($sslErr !== null) {
                    flash('warning', "Website dibuat, tapi SSL otomatis gagal: {$sslErr}");
                }
            }
            flash('success', "Website {$site['domain']} berhasil dibuat.{$sslNote}");
        } elseif ($action === 'git_pull') {
            Rbac::require('website.create');
            NginxService::gitPull((int) $_POST['id'], $user['id']);
            flash('success', 'Berhasil git pull - situs diperbarui ke commit terbaru.');
        } elseif ($action === 'clone') {
            Rbac::require('website.create');
            ProjectCloneService::clone((string) ($_POST['src'] ?? ''), (string) ($_POST['dest'] ?? ''), ($_POST['with_git'] ?? '') === '1', $user['id'], ProjectCloneService::pathsFromPost($_POST));
            flash('success', 'Proyek berhasil di-clone.');
        } elseif ($action === 'toggle') {
            Rbac::require('website.toggle');
            NginxService::toggleWebsite((int) $_POST['id'], $_POST['enable'] === '1', $user['id']);
            flash('success', 'Status website diperbarui.');
        } elseif ($action === 'delete') {
            Rbac::require('website.delete');
            NginxService::deleteWebsite((int) $_POST['id'], ($_POST['delete_files'] ?? '') === '1', $user['id']);
            flash('success', 'Website dihapus.');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/websites');
}

$websites = NginxService::listWebsites();
$phpVersions = PhpService::installedVersions();
$cloneTargets = ProjectCloneService::targets();

$pageTitle = 'Website PHP';
include __DIR__ . '/partials/header.php';
?>

<?php if (Rbac::can($user['role'], 'nodejs.view')): ?>
<div class="btn-group mb-3 subnav">
  <a href="/websites" class="btn btn-sm btn-primary" aria-current="page"><img src="https://cdn.jsdelivr.net/npm/simple-icons@v13/icons/php.svg" alt="" style="width:1em;height:1em;vertical-align:-0.125em;" class="me-1">PHP</a>
  <a href="/nodejs" class="btn btn-sm btn-outline-secondary"><img src="https://cdn.jsdelivr.net/npm/simple-icons@v13/icons/nodedotjs.svg" alt="" style="width:1em;height:1em;vertical-align:-0.125em;" class="me-1">Node.js</a>
  <a href="/python" class="btn btn-sm btn-outline-secondary"><img src="https://cdn.jsdelivr.net/npm/simple-icons@v13/icons/python.svg" alt="" style="width:1em;height:1em;vertical-align:-0.125em;" class="me-1">Python</a>
</div>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <h4 class="fw-bold mb-0">Website PHP</h4>
    <p class="text-muted mb-0">Kelola website PHP native / multi-versi</p>
  </div>
  <?php if (Rbac::can($user['role'], 'website.create')): ?>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createSiteModal">
    <i class="bi bi-plus-lg me-1"></i>Tambah Website
  </button>
  <?php endif; ?>
</div>

<div class="card stat-card">
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0 align-middle">
        <thead class="table-light">
          <tr><th>Domain</th><th>Document Root</th><th>Traffic</th><th>Status</th><th class="text-end">Aksi</th></tr>
        </thead>
        <tbody>
        <?php if (empty($websites)): ?>
          <tr><td colspan="5" class="text-center text-muted py-4">Belum ada website</td></tr>
        <?php endif; ?>
        <?php foreach ($websites as $site): ?>
          <?php $gitStatus = NginxService::gitStatus((int) $site['id']); /* auto-detect .git on disk, incl. repos cloned via terminal */ ?>
          <tr>
            <td>
              <a href="http://<?= e($site['domain']) ?>" target="_blank" rel="noopener"><?= e($site['domain']) ?></a>
              <div class="d-flex flex-wrap align-items-center gap-1 mt-1">
                <span class="badge text-bg-light border">PHP <?= e($site['php_version']) ?></span>
                <?= $site['ssl_enabled'] ? '<span class="badge text-bg-success">SSL aktif</span>' : '<span class="badge text-bg-secondary">SSL tidak aktif</span>' ?>
              </div>
              <?php if ($gitStatus !== null && $gitStatus['is_git']): ?>
                <div class="small mt-1" <?= !empty($gitStatus['remote']) ? 'title="' . e($gitStatus['remote']) . '"' : '' ?>>
                  <i class="bi bi-git me-1"></i><code><?= e($gitStatus['branch'] ?? '?') ?></code> @ <code><?= e($gitStatus['commit'] ?? '?') ?></code>
                  <span class="text-muted" title="<?= e($gitStatus['message'] ?? '') ?>">&middot; <?= e($gitStatus['date'] ?? '') ?></span>
                </div>
              <?php else: ?>
                <div class="small text-muted mt-1"><i class="bi bi-git me-1"></i>Git: -</div>
              <?php endif; ?>
            </td>
            <td class="text-muted small"><?= e($site['document_root']) ?></td>
            <td style="min-width:130px;">
              <a href="javascript:void(0)" onclick="websiteOpenSettings(<?= (int) $site['id'] ?>, 'traffic')" class="text-decoration-none d-block" title="Buka Traffic Analysis">
                <?= TrafficService::sparkline(NginxService::trafficDaily((int) $site['id'], 14)) ?>
              </a>
            </td>
            <td><?= $site['is_enabled'] ? '<span class="badge text-bg-success">Enabled</span>' : '<span class="badge text-bg-secondary">Disabled</span>' ?></td>
            <td class="text-end">
              <?php if (Rbac::can($user['role'], 'website.toggle')): ?>
              <form method="post" class="d-inline">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="id" value="<?= e((string) $site['id']) ?>">
                <input type="hidden" name="enable" value="<?= $site['is_enabled'] ? '0' : '1' ?>">
                <button class="btn btn-sm btn-outline-secondary" title="<?= $site['is_enabled'] ? 'Disable' : 'Enable' ?>">
                  <i class="bi <?= $site['is_enabled'] ? 'bi-pause-fill' : 'bi-play-fill' ?>"></i>
                </button>
              </form>
              <?php endif; ?>
              <?php if ($gitStatus !== null && $gitStatus['is_git'] && Rbac::can($user['role'], 'website.create')): ?>
              <form method="post" class="d-inline" data-confirm="Git pull untuk <?= e($site['domain']) ?>? (fast-forward only)">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="git_pull">
                <input type="hidden" name="id" value="<?= e((string) $site['id']) ?>">
                <button class="btn btn-sm btn-outline-success" title="Pull / Update dari Git"><i class="bi bi-cloud-download"></i></button>
              </form>
              <?php endif; ?>
              <?php if (Rbac::can($user['role'], 'website.create')): ?>
              <button type="button" class="btn btn-sm btn-outline-secondary" title="Clone proyek ke Website/Node.js lain" onclick="cloneOpen('website:<?= (int) $site['id'] ?>', <?= e(json_encode($site['domain'])) ?>)"><i class="bi bi-copy"></i></button>
              <?php endif; ?>
              <button type="button" class="btn btn-sm btn-outline-secondary" title="Settings" onclick="websiteOpenSettings(<?= (int) $site['id'] ?>)"><i class="bi bi-gear"></i></button>
              <?php if (Rbac::can($user['role'], 'files.view')): ?>
              <a href="/file_manager?scope=website&name=<?= urlencode(NginxService::siteDirName($site)) ?>" class="btn btn-sm btn-outline-secondary" title="File Manager"><i class="bi bi-folder2-open"></i></a>
              <?php endif; ?>
              <?php if (Rbac::can($user['role'], 'website.delete')): ?>
              <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#deleteModal<?= e((string) $site['id']) ?>" title="Hapus"><i class="bi bi-trash"></i></button>
              <?php endif; ?>
            </td>
          </tr>

          <div class="modal fade" id="deleteModal<?= e((string) $site['id']) ?>" tabindex="-1">
            <div class="modal-dialog">
              <form method="post">
                <div class="modal-content">
                  <div class="modal-header">
                    <h5 class="modal-title">Hapus Website</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                  </div>
                  <div class="modal-body">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= e((string) $site['id']) ?>">
                    <p>Yakin ingin menghapus website <strong><?= e($site['domain']) ?></strong>?</p>
                    <div class="form-check">
                      <input class="form-check-input" type="checkbox" name="delete_files" value="1" id="delFiles<?= e((string) $site['id']) ?>">
                      <label class="form-check-label" for="delFiles<?= e((string) $site['id']) ?>">
                        Hapus juga seluruh file di server (tidak dapat dibatalkan)
                      </label>
                    </div>
                  </div>
                  <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-danger">Hapus</button>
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
</div>

<div class="modal fade" id="createSiteModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title">Tambah Website PHP</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="create">
          <div class="mb-3">
            <label class="form-label">Domain</label>
            <input type="text" name="domain" class="form-control" placeholder="contoh.com" required pattern="^[a-zA-Z0-9.\-]+$">
          </div>
          <div class="mb-3">
            <label class="form-label">Versi PHP</label>
            <select name="php_version" class="form-select" required>
              <?php foreach ($phpVersions as $v): ?>
                <option value="<?= e($v) ?>">PHP <?= e($v) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <hr>
          <div class="mb-3">
            <label class="form-label">Deploy dari Git (opsional)</label>
            <input type="url" name="git_repo_url" class="form-control" placeholder="https://github.com/user/repo.git">
            <div class="form-text">HTTPS saja. Untuk repo privat, sertakan token di URL: <code>https://user:TOKEN@github.com/...</code>. Repo harus punya folder <code>public/</code> di root-nya (seperti Laravel/Symfony) - itu yang jadi document root.</div>
          </div>
          <div class="mb-3">
            <label class="form-label">Branch (opsional, kosongkan = default repo)</label>
            <input type="text" name="git_branch" class="form-control" placeholder="main">
          </div>
          <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="auto_ssl" value="1" id="autoSslSite" checked>
            <label class="form-check-label" for="autoSslSite">Terbitkan SSL (Let's Encrypt) otomatis setelah website dibuat</label>
            <div class="form-text">DNS domain harus sudah mengarah ke server ini (atau lewat Cloudflare Tunnel). Kalau gagal, website tetap dibuat dan SSL bisa diterbitkan ulang dari Settings &gt; SSL.</div>
          </div>
          <p class="text-muted small mb-0">Kalau URL Git dikosongkan, document root kosong akan dibuat otomatis di <code>/var/www/&lt;domain&gt;/public</code>.</p>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
          <button type="submit" class="btn btn-primary">Buat Website</button>
        </div>
      </div>
    </form>
  </div>
</div>

<div class="modal fade" id="websiteSettingsModal" tabindex="-1">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title"><i class="bi bi-gear me-1"></i>Settings</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-0">
        <iframe id="websiteSettingsFrame" src="about:blank" style="width:100%; height:75vh; border:0;" title="Settings"></iframe>
      </div>
    </div>
  </div>
</div>

<script>
window.websiteOpenSettings = function (id, tab) {
  var frame = document.getElementById('websiteSettingsFrame');
  var page = tab === 'traffic' ? '/website_traffic' : '/website_settings';
  if (frame) { frame.src = page + '?id=' + id + '&embed=1'; }
  var modalEl = document.getElementById('websiteSettingsModal');
  if (modalEl && typeof bootstrap !== 'undefined') { bootstrap.Modal.getOrCreateInstance(modalEl).show(); }
};
(function () {
  var modalEl = document.getElementById('websiteSettingsModal');
  if (!modalEl) { return; }
  modalEl.addEventListener('hidden.bs.modal', function () {
    var frame = document.getElementById('websiteSettingsFrame');
    if (frame) { frame.src = 'about:blank'; }
  });
})();
</script>

<?php if (Rbac::can($user['role'], 'website.create')) { include __DIR__ . '/partials/clone_modal.php'; } ?>

<?php include __DIR__ . '/partials/footer.php'; ?>
