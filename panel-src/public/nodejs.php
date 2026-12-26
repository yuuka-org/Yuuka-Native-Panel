<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('nodejs.view');

$user = Auth::user();
// Same page for Node.js, Python, Go and Bun apps - public/python.php,
// golang.php and bun.php set the runtime.
$pageRuntime = defined('YP_APP_RUNTIME') ? (string) YP_APP_RUNTIME : 'node';
if (!isset(NodeService::RUNTIMES[$pageRuntime])) {
    $pageRuntime = 'node';
}
$isPyPage = $pageRuntime === 'python';
$isNodePage = $pageRuntime === 'node';
$runtimeName = NodeService::RUNTIMES[$pageRuntime];
$selfUrl = NodeService::RUNTIME_PAGES[$pageRuntime];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            Rbac::require('nodejs.create');

            $envRaw = trim((string) ($_POST['env'] ?? ''));
            $env = $envRaw !== '' ? EnvService::parseDotEnv($envRaw) : [];

            $port = (int) ($_POST['port'] ?? 0);
            if ($port === 0) {
                $port = NodeService::findFreePort() ?? throw new RuntimeException('Tidak ada port kosong tersedia di range 3000-3999');
            }

            // Spasi diganti "_" supaya nama folder deploy (/home/nodeapps/apps/<nama>)
            // tetap valid tanpa membuat user mengetik ulang - Validator::appName()
            // di NodeService masih tetap menolak karakter lain yang tidak diizinkan.
            $appNameInput = (string) preg_replace('/\s+/', '_', trim((string) ($_POST['app_name'] ?? '')));

            $app = NodeService::createApp(
                $appNameInput,
                trim((string) ($_POST['domain'] ?? '')),
                (string) ($_POST['node_version'] ?? ''),
                $port,
                trim((string) ($_POST['start_command'] ?? 'server.js')),
                trim((string) ($_POST['build_command'] ?? '')) ?: null,
                max(1, (int) ($_POST['instances'] ?? 1)),
                (string) ($_POST['exec_mode'] ?? 'fork'),
                isset($_POST['autorestart']),
                isset($_POST['watch']),
                trim((string) ($_POST['max_memory_restart'] ?? '512M')),
                (string) ($_POST['node_env'] ?? 'production'),
                $env,
                $user['id'],
                'default',
                trim((string) ($_POST['git_repo_url'] ?? '')) ?: null,
                trim((string) ($_POST['git_branch'] ?? '')) ?: null,
                $pageRuntime,
                (string) ($_POST['python_version'] ?? ''),
                true
            );
            $sslNote = '';
            if (isset($_POST['auto_ssl']) && !empty($app['domain'])) {
                $sslErr = SSLService::tryAutoIssue((string) $app['domain'], (string) $user['email'], $user['id']);
                $sslNote = $sslErr === null ? ' SSL berhasil diterbitkan.' : '';
                if ($sslErr !== null) {
                    flash('warning', "Aplikasi dibuat, tapi SSL otomatis gagal: {$sslErr}");
                }
            }
            flash('success', "Aplikasi {$app['app_name']} dibuat (port {$port}), deploy berjalan di background - lihat progresnya di bawah.{$sslNote}");
        } elseif ($action === 'git_pull') {
            Rbac::require('nodejs.control');
            $pull = NodeService::gitPull((int) $_POST['id'], $user['id'], true);
            if ($pull['restart'] === 'deploying') {
                flash('success', 'Berhasil git pull (' . ($pull['commit'] ?? '') . '). Build & restart berjalan di background - lihat progresnya di bawah.');
            } elseif ($pull['restart'] === 'restarted') {
                flash('success', 'Berhasil git pull (' . ($pull['commit'] ?? '') . '). Aplikasi sudah di-build ulang & di-restart.');
            } elseif ($pull['restart'] === 'stopped') {
                flash('success', 'Berhasil git pull (' . ($pull['commit'] ?? '') . '). Aplikasi sedang di-Stop, jadi tidak di-restart - Start untuk menjalankan versi baru.');
            } else {
                flash('success', 'Sudah versi terbaru, tidak ada perubahan dari remote.');
            }
        } elseif ($action === 'clone') {
            Rbac::require('nodejs.create');
            ProjectCloneService::clone((string) ($_POST['src'] ?? ''), (string) ($_POST['dest'] ?? ''), ($_POST['with_git'] ?? '') === '1', $user['id'], ProjectCloneService::pathsFromPost($_POST));
            flash('success', 'Proyek berhasil di-clone. Restart aplikasi Node.js tujuan agar perubahan aktif.');
        } elseif ($action === 'control') {
            Rbac::require('nodejs.control');
            NodeService::controlApp((int) $_POST['id'], (string) $_POST['control'], $user['id']);
            flash('success', 'Aksi berhasil dijalankan.');
        } elseif ($action === 'delete') {
            Rbac::require('nodejs.delete');
            NodeService::deleteApp((int) $_POST['id'], ($_POST['delete_files'] ?? '') === '1', $user['id']);
            flash('success', 'Aplikasi dihapus.');
        } elseif ($action === 'import') {
            Rbac::require('nodejs.create');
            NodeService::importUnmanaged((string) $_POST['pm2_name'], $user['id']);
            flash('success', 'Aplikasi berhasil diimpor ke panel.');
        } elseif ($action === 'save_pm2') {
            Rbac::require('nodejs.control');
            nodejs_pm2_save();
            flash('success', 'PM2 process list disimpan (akan otomatis start setelah reboot).');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect($selfUrl);
}

$status = NodeService::combinedStatus();
$status['managed'] = array_values(array_filter(
    $status['managed'],
    static fn (array $i): bool => NodeService::runtimeOf($i['meta']) === $pageRuntime
));
if (!$isNodePage) {
    $status['unmanaged'] = []; // listed (and imported) on the Node.js page
}
$nodeVersions = NodeService::allowedNodeVersions();
$pythonVersions = NodeService::allowedPythonVersions();
// Go / Bun: one system version (Sistem > Tools), '' = not installed yet.
$toolVersion = NodeService::toolVersion($pageRuntime);
$runtimeMissing = ($isPyPage && !$pythonVersions) || (!$isNodePage && !$isPyPage && $toolVersion === '');
$cloneTargets = ProjectCloneService::targets();

$pageTitle = "{$runtimeName} Applications";
include __DIR__ . '/partials/header.php';
?>

<?php if (Rbac::can($user['role'], 'website.view')): ?>
<?php $subnavActive = $pageRuntime; include __DIR__ . '/partials/app_subnav.php'; ?>
<?php endif; ?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <h4 class="fw-bold mb-0"><?= e($runtimeName) ?> Applications</h4>
    <p class="text-muted mb-0"><?= match ($pageRuntime) {
        'python' => 'Virtualenv per aplikasi (uv), dijalankan &amp; dipantau PM2 seperti aplikasi Node.js',
        'go' => 'Dibangun otomatis dengan <code>go build</code> tiap deploy, dijalankan &amp; dipantau PM2',
        'bun' => 'Dijalankan dengan Bun (<code>bun install</code> otomatis tiap deploy), dipantau PM2',
        default => 'Dikelola sepenuhnya melalui PM2 (sumber status: <code>pm2 jlist</code>)',
    } ?></p>
  </div>
  <div class="d-flex gap-2">
    <?php if (Rbac::can($user['role'], 'nodejs.control')): ?>
    <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="save_pm2">
      <button class="btn btn-outline-secondary"><i class="bi bi-save me-1"></i>Save PM2 List</button>
    </form>
    <?php endif; ?>
    <?php if (Rbac::can($user['role'], 'nodejs.create')): ?>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createAppModal">
      <i class="bi bi-plus-lg me-1"></i>Tambah Aplikasi
    </button>
    <?php endif; ?>
  </div>
</div>

<?php
// Deploy background yang dimulai dari browser ini (buat app / git pull).
$deployApps = [];
foreach (NodeService::watchedDeploys() as $watchedName) {
    $watchedApp = NodeService::findByPm2Name($watchedName);
    if ($watchedApp === null) {
        NodeService::unwatchDeploy($watchedName);
    } elseif (NodeService::runtimeOf($watchedApp) === $pageRuntime) {
        $deployApps[] = $watchedApp;
    }
}
$deployMode = 'watch';
$deployReloadOnSuccess = true;
include __DIR__ . '/partials/deploy_progress.php';
?>

<div class="card stat-card mb-4" id="nodejsManagedTable" data-refresh-url="/ajax_pm2" data-refresh-interval="3000">
  <div class="card-header bg-white fw-semibold">Managed by Panel</div>
  <div class="card-body p-0">
    <div class="table-responsive">
      <table class="table table-hover mb-0 align-middle">
        <thead class="table-light">
          <tr><th>App Name</th><th>Status</th><th>Uptime</th><th>Usage</th><th>Traffic</th><th class="text-end">Aksi</th></tr>
        </thead>
        <tbody>
        <?php if (empty($status['managed'])): ?>
          <tr><td colspan="6" class="text-center text-muted py-4">Belum ada aplikasi <?= e($runtimeName) ?> terdaftar</td></tr>
        <?php endif; ?>
        <?php foreach ($status['managed'] as $item): $m = $item['meta']; $rt = $item['runtime']; $domainCount = NodeService::countDomains((int) $m['id']); $gitStatus = NodeService::gitStatus((int) $m['id']); ?>
          <tr data-app-row="<?= (int) $m['id'] ?>">
            <td>
              <strong><?= e($m['app_name']) ?></strong> <span class="text-muted">[<?= e(NodeService::runtimeLabel($m)) ?>]</span>
              <?php if (NodeService::isDeploying($m)): ?><span class="badge text-bg-primary ms-1" title="Deploy berjalan di background"><span class="spinner-border spinner-border-sm me-1" style="width:.6rem;height:.6rem"></span>Deploying</span><?php endif; ?>
              <div class="small mt-1">
                <?php if ($m['domain']): ?>
                  <a href="http://<?= e($m['domain']) ?>" target="_blank"><?= e($m['domain']) ?></a>
                  <?php if ($domainCount > 1): ?><a href="/nodejs_domains?id=<?= (int) $m['id'] ?>" class="badge text-bg-light border text-decoration-none">+<?= $domainCount - 1 ?> lainnya</a><?php endif; ?>
                <?php else: ?>
                  <span class="text-muted">Tanpa domain</span>
                <?php endif; ?>
                <span class="text-muted">&middot; port <code><?= e((string) $m['port']) ?></code></span>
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
            <td>
              <?php if (Rbac::can($user['role'], 'nodejs.control')): ?>
              <button type="button" class="btn btn-sm btn-link p-0 text-decoration-none text-body" data-action="nodeStatusToggle" data-args="<?= e(json_encode([(int) $m['id']])) ?>">
                <span data-stat="status"><span class="status-dot <?= e($item['status']) ?>"></span><?= e($item['status']) ?></span> <i class="bi bi-caret-down-fill small text-muted"></i>
              </button>
              <?php else: ?>
              <span data-stat="status"><span class="status-dot <?= e($item['status']) ?>"></span><?= e($item['status']) ?></span>
              <?php endif; ?>
            </td>
            <td data-stat="uptime" data-with-restarts="1"><?= $rt && $rt['uptime_ms'] ? e(gmdate('H:i:s', intdiv((int) $rt['uptime_ms'], 1000))) . ' (' . e((string) $rt['restart_count']) . ')' : ($rt ? '- (' . e((string) $rt['restart_count']) . ')' : '-') ?></td>
            <td data-stat="usage"><?= $rt ? e((string) $rt['cpu_percent']) . '%<br>' . e((string) round($rt['memory_bytes'] / 1048576, 1)) . ' MB' : '-' ?></td>
            <td style="min-width:130px;">
              <a href="#" role="button" data-action="nodejsOpenSettings" data-args="<?= e(json_encode([(int) $m['id'], 'traffic'])) ?>" class="text-decoration-none d-block" title="Buka Traffic Analysis">
                <?= TrafficService::sparkline(NodeService::trafficDaily((int) $m['id'], 14)) ?>
              </a>
            </td>
            <td class="text-end text-nowrap">
              <div class="btn-group">
                <?php if ($gitStatus !== null && $gitStatus['is_git'] && Rbac::can($user['role'], 'nodejs.control')): ?>
                <button type="button" class="btn btn-sm btn-outline-success" title="Pull / Update dari Git" data-action="nodeGitPull" data-args="<?= e(json_encode([(int) $m['id'], $m['app_name']])) ?>"><i class="bi bi-cloud-download"></i></button>
                <?php endif; ?>
                <?php if (Rbac::can($user['role'], 'nodejs.create')): ?>
                <button type="button" class="btn btn-sm btn-outline-secondary" title="Clone proyek ke Website/aplikasi lain" data-action="cloneOpen" data-args="<?= e(json_encode(['nodeapp:' . (int) $m['id'], $m['app_name']])) ?>"><i class="bi bi-copy"></i></button>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-outline-secondary" title="Settings" data-action="nodejsOpenSettings" data-args="<?= e(json_encode([(int) $m['id']])) ?>"><i class="bi bi-gear"></i></button>
                <?php if (Rbac::can($user['role'], 'files.view')): ?>
                <a href="/file_manager?scope=nodeapp&name=<?= urlencode($m['app_name']) ?>" class="btn btn-sm btn-outline-secondary" title="File Manager"><i class="bi bi-folder2-open"></i></a>
                <?php endif; ?>
                <?php if (Rbac::can($user['role'], 'nodejs.delete')): ?>
                <button class="btn btn-sm btn-outline-danger" title="Hapus" data-bs-toggle="modal" data-bs-target="#delApp<?= (int) $m['id'] ?>"><i class="bi bi-trash"></i></button>
                <?php endif; ?>
              </div>
            </td>
          </tr>

          <div class="modal fade" id="delApp<?= (int) $m['id'] ?>" tabindex="-1">
            <div class="modal-dialog">
              <form method="post">
                <div class="modal-content">
                  <div class="modal-header"><h5 class="modal-title">Hapus Aplikasi</h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
                  <div class="modal-body">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int) $m['id'] ?>">
                    <p>Yakin ingin menghapus <strong><?= e($m['app_name']) ?></strong> dari PM2?</p>
                    <div class="form-check">
                      <input class="form-check-input" type="checkbox" name="delete_files" value="1" id="delF<?= (int) $m['id'] ?>">
                      <label class="form-check-label" for="delF<?= (int) $m['id'] ?>">Hapus juga folder aplikasi di server</label>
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

<?php if (!empty($status['unmanaged'])): ?>
<div class="card stat-card border-warning">
  <div class="card-header bg-warning-subtle fw-semibold">
    <i class="bi bi-exclamation-triangle me-1"></i>Unmanaged Applications (berjalan di PM2, belum terdaftar di panel)
  </div>
  <div class="card-body p-0">
    <table class="table mb-0 align-middle">
      <thead class="table-light"><tr><th>Process Name</th><th>Status</th><th>PID</th><th class="text-end">Aksi</th></tr></thead>
      <tbody>
        <?php foreach ($status['unmanaged'] as $proc): ?>
        <tr>
          <td><?= e($proc['name']) ?></td>
          <td><span class="status-dot <?= e($proc['status']) ?>"></span><?= e($proc['status']) ?></td>
          <td><?= e((string) ($proc['pid'] ?? '-')) ?></td>
          <td class="text-end">
            <?php if (Rbac::can($user['role'], 'nodejs.create')): ?>
            <form method="post" class="d-inline">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="import">
              <input type="hidden" name="pm2_name" value="<?= e($proc['name']) ?>">
              <button class="btn btn-sm btn-outline-primary">Import to Panel</button>
            </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<div class="modal fade" id="createAppModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <form method="post">
      <div class="modal-content">
        <div class="modal-header"><h5 class="modal-title">Tambah Aplikasi <?= e($runtimeName) ?></h5><button class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body">
          <?= Csrf::field() ?>
          <input type="hidden" name="action" value="create">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label">Nama Aplikasi (PM2 process name)</label>
              <input type="text" name="app_name" id="appNameInput" class="form-control" required pattern="^[a-zA-Z0-9_-]{1,64}$">
              <div class="form-text">Folder deploy: <code id="appNamePathPreview">/home/nodeapps/apps/&lt;nama&gt;</code></div>
            </div>
            <div class="col-md-6">
              <label class="form-label">Domain (opsional)</label>
              <input type="text" name="domain" class="form-control" placeholder="app.contoh.com">
            </div>
            <?php if ($isPyPage): ?>
            <?php if (!$pythonVersions): ?>
            <div class="col-12"><div class="alert alert-warning mb-0">Belum ada versi Python terpasang. Tambahkan dulu di <a href="/system#runtimeCard">Sistem &gt; Python</a> (atau jalankan <code>sudo bash update.sh</code>).</div></div>
            <?php endif; ?>
            <div class="col-md-4">
              <label class="form-label">Versi Python</label>
              <select name="python_version" class="form-select" required>
                <?php foreach (array_reverse($pythonVersions) as $v): ?><option value="<?= e($v) ?>"><?= e($v) ?></option><?php endforeach; ?>
              </select>
            </div>
            <?php elseif (!$isNodePage): ?>
            <?php if ($toolVersion === ''): ?>
            <div class="col-12"><div class="alert alert-warning mb-0"><?= e($runtimeName) ?> belum terpasang di server. Pasang dulu di <a href="/system#runtimeCard">Sistem &gt; Tools</a> (atau <code>sudo yp tool install <?= $pageRuntime === 'go' ? 'go' : 'bun' ?></code>).</div></div>
            <?php endif; ?>
            <div class="col-md-4">
              <label class="form-label">Versi <?= e($runtimeName) ?></label>
              <input type="text" class="form-control" value="<?= e($toolVersion !== '' ? $toolVersion : '-') ?>" disabled>
              <div class="form-text">Satu versi untuk server (Sistem &gt; Tools).</div>
            </div>
            <?php else: ?>
            <div class="col-md-4">
              <label class="form-label">Versi Node.js</label>
              <select name="node_version" class="form-select">
                <?php foreach ($nodeVersions as $v): ?><option value="<?= e($v) ?>"><?= e($v) ?></option><?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
            <div class="col-md-4">
              <label class="form-label">Port internal (kosongkan = otomatis)</label>
              <input type="number" name="port" class="form-control" min="1024" max="65535" placeholder="auto">
            </div>
            <?php if ($isPyPage): ?>
            <input type="hidden" name="node_env" value="production">
            <input type="hidden" name="instances" value="1">
            <input type="hidden" name="exec_mode" value="fork">
            <div class="col-md-4"></div>
            <div class="col-md-6">
              <label class="form-label">Start Command (argumen untuk <code>python</code> di <code>.venv</code>)</label>
              <input type="text" name="start_command" class="form-control font-monospace" value="app.py" required list="pyStartPresets">
              <datalist id="pyStartPresets">
                <option value="app.py">Script biasa</option>
                <option value="-m uvicorn main:app --host 127.0.0.1 --port $PORT">FastAPI / ASGI (uvicorn)</option>
                <option value="-m gunicorn -w 2 -b 127.0.0.1:$PORT app:app">Flask / WSGI (gunicorn)</option>
                <option value="-m gunicorn -w 2 -b 127.0.0.1:$PORT project.wsgi">Django (gunicorn)</option>
                <option value="-m streamlit run app.py --server.address 127.0.0.1 --server.port $PORT">Streamlit</option>
              </datalist>
              <div class="form-text"><code>$PORT</code> diganti port aplikasi. Script juga menerima env <code>PORT</code>. Pasang <code>uvicorn</code>/<code>gunicorn</code> lewat requirements.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label">Build Command (opsional, dijalankan di dalam .venv saat deploy)</label>
              <input type="text" name="build_command" class="form-control font-monospace" placeholder="python manage.py collectstatic --noinput">
              <div class="form-text">Dependency dipasang otomatis tiap deploy dari <code>uv.lock</code>, <code>requirements.txt</code>, atau <code>pyproject.toml</code>.</div>
            </div>
            <?php elseif ($pageRuntime === 'go'): ?>
            <input type="hidden" name="node_env" value="production">
            <input type="hidden" name="instances" value="1">
            <input type="hidden" name="exec_mode" value="fork">
            <div class="col-md-4"></div>
            <div class="col-md-6">
              <label class="form-label">Start Command (binary hasil build + argumen)</label>
              <input type="text" name="start_command" class="form-control font-monospace" value="bin/app" required list="goStartPresets">
              <datalist id="goStartPresets">
                <option value="bin/app">Binary, port dari env PORT</option>
                <option value="bin/app --port $PORT">Dengan flag port</option>
                <option value="bin/app serve --addr 127.0.0.1:$PORT">Subcommand + alamat</option>
              </datalist>
              <div class="form-text">Tiap deploy: <code>go build -o bin/app .</code> (path binary = kata pertama). <code>$PORT</code> diganti port aplikasi; env <code>PORT</code> juga tersedia.</div>
            </div>
            <div class="col-md-6">
              <label class="form-label">Build Command (opsional)</label>
              <input type="text" name="build_command" class="form-control font-monospace" placeholder="go build -o bin/app ./cmd/server">
              <div class="form-text">Dijalankan sebelum <code>go build</code> default (mis. <code>go mod tidy</code>). Kalau isinya <code>go build ...</code> sendiri, build default dilewati.</div>
            </div>
            <?php elseif ($pageRuntime === 'bun'): ?>
            <input type="hidden" name="instances" value="1">
            <input type="hidden" name="exec_mode" value="fork">
            <div class="col-md-4">
              <label class="form-label">NODE_ENV</label>
              <select name="node_env" class="form-select">
                <option value="production">production</option>
                <option value="development">development</option>
                <option value="staging">staging</option>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label">Start Command (argumen untuk <code>bun</code>)</label>
              <input type="text" name="start_command" class="form-control font-monospace" value="index.ts" required list="bunStartPresets">
              <datalist id="bunStartPresets">
                <option value="index.ts">Script TypeScript/JavaScript</option>
                <option value="src/index.ts">Script di src/</option>
                <option value="run start">Script "start" di package.json</option>
              </datalist>
              <div class="form-text">Port dari env <code>PORT</code> (atau <code>$PORT</code> di argumen). Dependency <code>package.json</code> dipasang otomatis tiap deploy (<code>bun install</code>).</div>
            </div>
            <div class="col-md-6">
              <label class="form-label">Build Command (opsional, dijalankan saat deploy)</label>
              <input type="text" name="build_command" class="form-control font-monospace" placeholder="bun run build">
            </div>
            <?php else: ?>
            <div class="col-md-4">
              <label class="form-label">NODE_ENV</label>
              <select name="node_env" class="form-select">
                <option value="production">production</option>
                <option value="development">development</option>
                <option value="staging">staging</option>
              </select>
            </div>
            <div class="col-md-6">
              <label class="form-label">Start Command (relatif terhadap folder app)</label>
              <input type="text" name="start_command" class="form-control" value="server.js" required>
            </div>
            <div class="col-md-6">
              <label class="form-label">Build Command (opsional, dijalankan manual sebelum deploy)</label>
              <input type="text" name="build_command" class="form-control" placeholder="npm run build">
            </div>
            <div class="col-md-3">
              <label class="form-label">Instances</label>
              <input type="number" name="instances" class="form-control" value="1" min="1" max="32">
            </div>
            <div class="col-md-3">
              <label class="form-label">Exec Mode</label>
              <select name="exec_mode" class="form-select">
                <option value="fork">fork</option>
                <option value="cluster">cluster</option>
              </select>
            </div>
            <?php endif; ?>
            <div class="col-md-3">
              <label class="form-label">Max Memory Restart</label>
              <input type="text" name="max_memory_restart" class="form-control" value="512M">
            </div>
            <div class="col-md-3 d-flex flex-column justify-content-end">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="autorestart" id="autorestart" checked>
                <label class="form-check-label" for="autorestart">Autorestart</label>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="watch" id="watch">
                <label class="form-check-label" for="watch">Watch files</label>
              </div>
            </div>
            <div class="col-md-8">
              <label class="form-label">Deploy dari Git (opsional)</label>
              <input type="url" name="git_repo_url" class="form-control" placeholder="https://github.com/user/repo.git">
              <div class="form-text">HTTPS saja. Repo privat: <code>https://user:TOKEN@github.com/...</code>. Repo di-clone langsung ke folder aplikasi.</div>
            </div>
            <div class="col-md-4">
              <label class="form-label">Branch (opsional)</label>
              <input type="text" name="git_branch" class="form-control" placeholder="main">
            </div>
            <div class="col-12">
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="auto_ssl" value="1" id="autoSslNode" checked>
            <label class="form-check-label" for="autoSslNode">Terbitkan SSL (Let's Encrypt) otomatis jika domain diisi</label>
            <div class="form-text">DNS domain harus sudah mengarah ke server ini (atau lewat Cloudflare Tunnel). Kalau gagal, aplikasi tetap dibuat dan SSL bisa diterbitkan ulang dari pengaturan Domain/SSL aplikasi.</div>
          </div>
            </div>
            <div class="col-12">
              <label class="form-label">Environment Variables (.env format, satu baris per variabel)</label>
              <textarea name="env" class="form-control" rows="4" placeholder="DATABASE_URL=mysql://...&#10;API_KEY=..."></textarea>
              <div class="form-text">Nilai akan dienkripsi (AES-256-GCM) sebelum disimpan di database.</div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
          <button type="submit" class="btn btn-primary" <?= $runtimeMissing ? 'disabled' : '' ?>>Deploy via PM2</button>
        </div>
      </div>
    </form>
  </div>
</div>

<form id="gitPullForm" method="post" class="d-none">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="git_pull">
  <input type="hidden" name="id" id="gitPullId">
</form>

<form id="ctlForm" method="post" class="d-none">
  <?= Csrf::field() ?>
  <input type="hidden" name="action" value="control">
  <input type="hidden" name="id" id="ctlId">
  <input type="hidden" name="control" id="ctlAction">
</form>

<?php if (Rbac::can($user['role'], 'nodejs.control')): ?>
<!--
  Shared icon-row popup for the Status column - ONE element, repositioned
  per click, same pattern as File Manager's #fmContextMenu (manually
  positioned with plain fixed CSS, no Bootstrap Dropdown/Popper). Tried
  Bootstrap's Dropdown component here first: even with a 'fixed' Popper
  strategy it still ended up positioned nowhere near the trigger button
  inside this table (confirmed on a real deployment) - Popper computing
  position for a toggle nested this deep, inside a scrolling
  .table-responsive, apparently isn't reliable here. Manual positioning
  sidesteps that entirely.
-->
<div id="nodeStatusPopup" class="bg-body border rounded shadow-sm p-1 d-none" style="position:fixed; z-index:1080;">
  <div class="d-flex gap-1">
    <button type="button" class="btn btn-sm btn-outline-success" title="Start" data-action="nodeStatusAction" data-args='["start"]'><i class="bi bi-play-fill"></i></button>
    <button type="button" class="btn btn-sm btn-outline-warning" title="Restart" data-action="nodeStatusAction" data-args='["restart"]'><i class="bi bi-arrow-clockwise"></i></button>
    <button type="button" class="btn btn-sm btn-outline-info" title="Reload" data-action="nodeStatusAction" data-args='["reload"]'><i class="bi bi-arrow-repeat"></i></button>
    <button type="button" class="btn btn-sm btn-outline-secondary" title="Stop" data-action="nodeStatusAction" data-args='["stop"]'><i class="bi bi-stop-fill"></i></button>
    <button type="button" class="btn btn-sm btn-outline-primary" title="Reset Restarts" data-action="nodeStatusAction" data-args='["reset"]'><i class="bi bi-arrow-counterclockwise"></i></button>
  </div>
</div>
<?php endif; ?>

<div class="modal fade" id="nodejsSettingsModal" tabindex="-1">
  <div class="modal-dialog modal-xl modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h5 class="modal-title"><i class="bi bi-gear me-1"></i>Settings</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-0">
        <iframe id="nodejsSettingsFrame" src="about:blank" style="width:100%; height:75vh; border:0;" title="Settings"></iframe>
      </div>
    </div>
  </div>
</div>

<script nonce="<?= e(csp_nonce()) ?>">
window.nodejsOpenSettings = function (id, tab) {
  var frame = document.getElementById('nodejsSettingsFrame');
  var page = tab === 'traffic' ? '/nodejs_traffic' : '/nodejs_settings';
  if (frame) { frame.src = page + '?id=' + id + '&embed=1'; }
  var modalEl = document.getElementById('nodejsSettingsModal');
  if (modalEl && typeof bootstrap !== 'undefined') { bootstrap.Modal.getOrCreateInstance(modalEl).show(); }
};
(function () {
  var modalEl = document.getElementById('nodejsSettingsModal');
  if (!modalEl) { return; }
  // Drops the iframe back to about:blank on close, same reasoning as
  // File Manager's Terminal modal - avoids leaving a stale settings page
  // (and its own polling/state, if any) alive in the background.
  modalEl.addEventListener('hidden.bs.modal', function () {
    var frame = document.getElementById('nodejsSettingsFrame');
    if (frame) { frame.src = 'about:blank'; }
  });
})();
</script>

<script nonce="<?= e(csp_nonce()) ?>">
(function () {
  var input = document.getElementById('appNameInput');
  var preview = document.getElementById('appNamePathPreview');
  if (!input || !preview) { return; }
  input.addEventListener('input', function () {
    var start = input.selectionStart;
    var sanitized = input.value.replace(/\s+/g, '_');
    if (sanitized !== input.value) {
      input.value = sanitized;
      if (start !== null) { input.setSelectionRange(start, start); }
    }
    preview.textContent = '/home/nodeapps/apps/' + (sanitized || '<nama>');
  });
})();

function nodeGitPull(id, name) {
  if (!confirm('Git pull untuk ' + name + '? (fast-forward only)\n\nKalau ada commit baru, aplikasi otomatis di-build ulang (build command) & di-restart.')) { return; }
  document.getElementById('gitPullId').value = id;
  document.getElementById('gitPullForm').submit();
}

function pctl(id, action) {
  document.getElementById('ctlId').value = id;
  document.getElementById('ctlAction').value = action;
  document.getElementById('ctlForm').submit();
}

// Status column's icon-row popup - manually positioned (fixed, computed
// from the trigger button's own bounding rect), same approach as File
// Manager's right-click context menu. Deliberately NOT a Bootstrap
// Dropdown: that was tried first, and even with popperConfig strategy
// 'fixed' it still rendered nowhere near the trigger button inside this
// table on a real deployment.
var nodeStatusCurrentId = null;
window.nodeStatusToggle = function (e, id, btn) {
  e.stopPropagation();
  var popup = document.getElementById('nodeStatusPopup');
  if (!popup) { return; }
  if (nodeStatusCurrentId === id && !popup.classList.contains('d-none')) {
    popup.classList.add('d-none');
    nodeStatusCurrentId = null;
    return;
  }
  nodeStatusCurrentId = id;
  var rect = (btn || e.currentTarget).getBoundingClientRect();
  popup.classList.remove('d-none');
  var popupWidth = popup.offsetWidth || 260;
  var left = Math.min(rect.left, window.innerWidth - popupWidth - 8);
  popup.style.left = Math.max(left, 8) + 'px';
  popup.style.top = (rect.bottom + 4) + 'px';
};
window.nodeStatusAction = function (action) {
  if (nodeStatusCurrentId === null) { return; }
  var popup = document.getElementById('nodeStatusPopup');
  if (popup) { popup.classList.add('d-none'); }
  pctl(nodeStatusCurrentId, action);
  nodeStatusCurrentId = null;
};
document.addEventListener('click', function (e) {
  var popup = document.getElementById('nodeStatusPopup');
  // Tombol pembuka ditangani nodeStatusToggle sendiri (buka/tutup/pindah).
  if (popup && !popup.classList.contains('d-none') && !e.target.closest('#nodeStatusPopup, [data-action="nodeStatusToggle"]')) {
    popup.classList.add('d-none');
    nodeStatusCurrentId = null;
  }
});
// Handler tombol (CSP: tanpa onclick=, lihat "Aksi deklaratif" di app.js).
window.PanelActions = window.PanelActions || {};
PanelActions.nodejsOpenSettings = function (id, tab) { return window.nodejsOpenSettings(id, typeof tab === 'string' ? tab : undefined); };
PanelActions.nodeGitPull = function (id, name) { return nodeGitPull(id, name); };
PanelActions.nodeStatusToggle = function (id, e, el) { return window.nodeStatusToggle(e, id, el); };
PanelActions.nodeStatusAction = function (action) { return window.nodeStatusAction(action); };
document.addEventListener('keydown', function (e) {
  if (e.key !== 'Escape') { return; }
  var popup = document.getElementById('nodeStatusPopup');
  if (popup) { popup.classList.add('d-none'); }
  nodeStatusCurrentId = null;
});

(function () {
  var block = document.getElementById('nodejsManagedTable');
  if (!block || !window.PanelNodeStats) { return; }
  block.addEventListener('panel:refresh', function (e) {
    window.PanelNodeStats.apply(block, (e.detail && e.detail.data && e.detail.data.managed) || []);
  });
})();
</script>

<?php if (Rbac::can($user['role'], 'nodejs.create')) { include __DIR__ . '/partials/clone_modal.php'; } ?>

<?php include __DIR__ . '/partials/footer.php'; ?>
