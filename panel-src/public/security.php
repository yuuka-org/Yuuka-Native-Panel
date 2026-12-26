<?php
declare(strict_types=1);
require __DIR__ . '/../bootstrap.php';
Auth::requireLogin();
Rbac::require('security.manage');

$user = Auth::user();
$myIp = Auth::clientIp();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::validateRequest();
    $action = (string) ($_POST['action'] ?? '');
    try {
        switch ($action) {
            case 'fw_enable':
            case 'fw_disable':
                SecurityService::firewallToggle($action === 'fw_enable', $user['id']);
                flash('success', $action === 'fw_enable' ? 'Firewall diaktifkan. Port SSH & panel tetap terbuka.' : 'Firewall dimatikan.');
                break;
            case 'fw_add':
                SecurityService::addRule(
                    (string) ($_POST['rule_action'] ?? ''),
                    (string) ($_POST['port'] ?? ''),
                    (string) ($_POST['proto'] ?? ''),
                    (string) ($_POST['from'] ?? ''),
                    $user['id']
                );
                flash('success', 'Aturan firewall ditambahkan.');
                break;
            case 'fw_delete':
                SecurityService::deleteRule((int) ($_POST['index'] ?? -1), (string) ($_POST['spec'] ?? ''), $user['id']);
                flash('success', 'Aturan firewall dihapus.');
                break;
            case 'f2b_install':
            case 'f2b_remove':
                RuntimeService::startTask('security', $action === 'f2b_install' ? 'install' : 'remove', 'fail2ban', $user['id']);
                flash('success', $action === 'f2b_install' ? 'Pemasangan Fail2ban dimulai - lihat log di bawah.' : 'Penghapusan Fail2ban dimulai - lihat log di bawah.');
                break;
            case 'f2b_settings':
                $current = SecurityService::status()['conf'];
                $values = [
                    'MAXRETRY' => (string) ($_POST['maxretry'] ?? ''),
                    'WP_MAXRETRY' => (string) ($_POST['wp_maxretry'] ?? ''),
                    'FINDTIME' => (string) ((int) ($_POST['findtime_min'] ?? 0) * 60),
                    'BANTIME' => (string) ((int) ($_POST['bantime_min'] ?? 0) * 60),
                ];
                foreach (SecurityService::F2B_TOGGLES as $key) {
                    $values[$key] = !empty($_POST[strtolower($key)]) ? '1' : '';
                }
                $n = SecurityService::saveFail2banSettings($values, $current, $user['id']);
                flash('success', $n > 0 ? 'Pengaturan Fail2ban disimpan & diterapkan.' : 'Tidak ada perubahan.');
                break;
            case 'f2b_whitelist_add':
            case 'f2b_whitelist_del':
                SecurityService::whitelist($action === 'f2b_whitelist_add', (string) ($_POST['cidr'] ?? ''), $user['id']);
                flash('success', $action === 'f2b_whitelist_add' ? 'Ditambahkan ke whitelist.' : 'Dihapus dari whitelist.');
                break;
            case 'f2b_ban':
                SecurityService::ban((string) ($_POST['jail'] ?? ''), (string) ($_POST['ip'] ?? ''), $user['id']);
                flash('success', 'IP diblokir.');
                break;
            case 'f2b_unban':
                SecurityService::unban((string) ($_POST['jail'] ?? ''), (string) ($_POST['ip'] ?? ''), $user['id']);
                flash('success', 'Blokir IP dibuka.');
                break;
            default:
                flash('error', 'Aksi tidak dikenal.');
        }
    } catch (InvalidArgumentException|RuntimeException $e) {
        flash('error', $e->getMessage());
    }
    redirect('/security');
}

$st = SecurityService::status();
$runtimeBusy = RuntimeService::taskRunning();
$conf = $st['conf'];
$whitelist = array_values(array_filter(explode(' ', $conf['IGNOREIP'] ?? ''), 'strlen'));
$myIpValid = filter_var($myIp, FILTER_VALIDATE_IP) !== false;
$myIpWhitelisted = false;
foreach ($whitelist as $cidr) {
    if ($myIpValid && SecurityService::cidrContains($cidr, $myIp)) {
        $myIpWhitelisted = true;
        break;
    }
}
$myIpBanned = [];
foreach ($st['jails'] as $jail => $info) {
    if (in_array($myIp, $info['ips'], true)) {
        $myIpBanned[] = $jail;
    }
}
$jailInfo = [
    'sshd' => ['SSH', 'Login SSH gagal (port ' . (implode(', ', $st['ssh_ports']) ?: '-') . ')'],
    'yuuka-panel' => ['Login Panel', 'Password / kode 2FA panel salah'],
    'yuuka-wordpress' => ['WordPress', 'Login wp-login.php / xmlrpc.php gagal di semua website'],
    'recidive' => ['Residivis', 'IP yang berulang kali diblokir: blokir semua port selama 7 hari'],
];
$jailToggle = ['sshd' => 'JAIL_SSHD', 'yuuka-panel' => 'JAIL_PANEL', 'yuuka-wordpress' => 'JAIL_WORDPRESS', 'recidive' => 'JAIL_RECIDIVE'];
$minutes = static fn (string $key, int $def): int => max(1, intdiv((int) ($conf[$key] ?? $def), 60));

$pageTitle = 'Firewall & Fail2ban';
include __DIR__ . '/partials/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <div>
    <h4 class="fw-bold mb-0"><i class="bi bi-shield-lock me-1"></i>Firewall &amp; Fail2ban</h4>
    <p class="text-muted mb-0">Aturan port (UFW) dan blokir otomatis brute force (Fail2ban)</p>
  </div>
</div>

<?php if ($st['error']): ?>
<div class="alert alert-danger"><?= e($st['error']) ?></div>
<?php endif; ?>

<div class="alert <?= $myIpBanned ? 'alert-danger' : 'alert-light border' ?> d-flex flex-wrap justify-content-between align-items-center gap-2">
  <div>
    <i class="bi bi-person-badge me-1"></i>IP Anda: <code><?= e($myIp) ?></code>
    <?php if ($myIpWhitelisted): ?>
      <span class="badge text-bg-success ms-1">di whitelist</span>
    <?php endif; ?>
    <?php if ($myIpBanned): ?>
      <span class="badge text-bg-danger ms-1">sedang diblokir: <?= e(implode(', ', $myIpBanned)) ?></span>
    <?php endif; ?>
    <div class="small text-muted">IP admin yang sedang login tidak bisa diblokir dari halaman ini. Kalau terkunci: <code>sudo yp security unban &lt;ip&gt;</code> lewat SSH.</div>
  </div>
  <?php if ($st['f2b_installed'] && $myIpValid && !$myIpWhitelisted): ?>
  <form method="post" class="m-0">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="f2b_whitelist_add">
    <input type="hidden" name="cidr" value="<?= e($myIp) ?>">
    <button class="btn btn-sm btn-outline-success"><i class="bi bi-check2-circle me-1"></i>Whitelist IP saya</button>
  </form>
  <?php endif; ?>
</div>

<div class="row g-4">
  <!-- ================= Firewall ================= -->
  <div class="col-xl-6">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-bricks me-1"></i>Firewall (UFW)</span>
        <?php if (!$st['ufw_installed']): ?>
          <span class="badge text-bg-secondary">tidak terpasang</span>
        <?php elseif ($st['ufw_active']): ?>
          <span class="badge text-bg-success">aktif</span>
        <?php else: ?>
          <span class="badge text-bg-warning">tidak aktif</span>
        <?php endif; ?>
      </div>
      <div class="card-body">
        <?php if (!$st['ufw_installed']): ?>
          <p class="text-muted mb-0">UFW tidak terpasang. Pasang lewat SSH: <code>sudo apt install ufw</code>.</p>
        <?php else: ?>
          <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div class="small">
              Port terlindungi (SSH &amp; panel, selalu dibuka): <?php foreach ($st['protected'] as $p): ?><span class="badge text-bg-light border me-1"><?= e($p) ?></span><?php endforeach; ?>
              <?php if ($st['ufw_default'] !== ''): ?><div class="text-muted">Default: <?= e($st['ufw_default']) ?></div><?php endif; ?>
            </div>
            <form method="post" class="m-0" data-confirm="<?= $st['ufw_active'] ? 'Matikan firewall? Semua port akan terbuka.' : 'Aktifkan firewall? Koneksi masuk selain aturan di bawah akan ditolak (port SSH & panel tetap dibuka otomatis).' ?>">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="<?= $st['ufw_active'] ? 'fw_disable' : 'fw_enable' ?>">
              <button class="btn btn-sm <?= $st['ufw_active'] ? 'btn-outline-danger' : 'btn-success' ?>"><?= $st['ufw_active'] ? 'Matikan' : 'Aktifkan' ?> firewall</button>
            </form>
          </div>

          <div class="table-responsive">
            <table class="table table-sm align-middle mb-3">
              <thead><tr><th>Aturan</th><th class="text-end" style="width:1%"></th></tr></thead>
              <tbody>
              <?php if (!$st['rules']): ?>
                <tr><td colspan="2" class="text-muted">Belum ada aturan.</td></tr>
              <?php endif; ?>
              <?php foreach ($st['rules'] as $rule): ?>
                <tr>
                  <td><code><?= e($rule['label']) ?></code></td>
                  <td class="text-end">
                    <?php if ($rule['protected']): ?>
                      <span class="text-muted small" title="Port SSH/panel tidak bisa ditutup dari panel"><i class="bi bi-lock"></i></span>
                    <?php else: ?>
                      <form method="post" class="m-0" data-confirm="Hapus aturan '<?= e($rule['label']) ?>'?">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="action" value="fw_delete">
                        <input type="hidden" name="index" value="<?= (int) $rule['index'] ?>">
                        <input type="hidden" name="spec" value="<?= e($rule['spec']) ?>">
                        <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <form method="post" class="row g-2 align-items-end">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="fw_add">
            <div class="col-sm-3">
              <label class="form-label small mb-1">Aksi</label>
              <select name="rule_action" class="form-select form-select-sm">
                <option value="allow">Izinkan</option>
                <option value="deny">Tolak</option>
              </select>
            </div>
            <div class="col-sm-3">
              <label class="form-label small mb-1">Port</label>
              <input name="port" class="form-control form-control-sm" placeholder="8080 / 3000:3100" maxlength="11" pattern="[0-9]{1,5}(:[0-9]{1,5})?|any">
            </div>
            <div class="col-sm-2">
              <label class="form-label small mb-1">Protokol</label>
              <select name="proto" class="form-select form-select-sm">
                <option value="tcp">TCP</option>
                <option value="udp">UDP</option>
                <option value="">Keduanya</option>
              </select>
            </div>
            <div class="col-sm-4">
              <label class="form-label small mb-1">Dari IP/CIDR (opsional)</label>
              <input name="from" class="form-control form-control-sm" placeholder="semua" maxlength="49">
            </div>
            <div class="col-12 d-flex justify-content-between align-items-center">
              <div class="form-text m-0">Kosongkan port + isi IP untuk aturan semua port (mis. tolak 1 IP). Port database (3306) sebaiknya tidak dibuka ke publik.</div>
              <button class="btn btn-sm btn-primary ms-2"><i class="bi bi-plus-lg me-1"></i>Tambah</button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- ================= Fail2ban ================= -->
  <div class="col-xl-6">
    <div class="card h-100">
      <div class="card-header d-flex justify-content-between align-items-center">
        <span class="fw-semibold"><i class="bi bi-shield-exclamation me-1"></i>Fail2ban</span>
        <?php if (!$st['f2b_installed']): ?>
          <span class="badge text-bg-secondary">belum terpasang</span>
        <?php elseif ($st['f2b_active']): ?>
          <span class="badge text-bg-success">berjalan</span>
        <?php else: ?>
          <span class="badge text-bg-danger">tidak berjalan</span>
        <?php endif; ?>
      </div>
      <div class="card-body">
        <?php if (!$st['f2b_installed']): ?>
          <p class="mb-2">Fail2ban memblokir otomatis IP yang berulang kali gagal login ke SSH, panel ini, atau <code>wp-login.php</code> WordPress.</p>
          <form method="post" class="m-0" data-confirm="Pasang Fail2ban sekarang?">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="f2b_install">
            <button class="btn btn-success" <?= $runtimeBusy ? 'disabled' : '' ?>><i class="bi bi-download me-1"></i>Pasang Fail2ban</button>
          </form>
        <?php else: ?>
          <?php if (!$st['f2b_active']): ?>
            <div class="alert alert-warning py-2 small">Fail2ban terpasang tapi tidak berjalan. Simpan pengaturan di bawah untuk menerapkan ulang konfigurasi, atau cek <code>journalctl -u fail2ban</code>.</div>
          <?php endif; ?>

          <div class="table-responsive">
            <table class="table table-sm align-middle">
              <thead><tr><th>Jail</th><th class="text-center">Gagal</th><th class="text-center">Diblokir</th><th class="text-center">Total</th></tr></thead>
              <tbody>
              <?php foreach ($jailInfo as $jail => [$label, $desc]): $info = $st['jails'][$jail] ?? null; ?>
                <tr>
                  <td>
                    <span class="fw-semibold"><?= e($label) ?></span>
                    <?php if ($info === null): ?><span class="badge text-bg-light border ms-1">nonaktif</span><?php endif; ?>
                    <div class="small text-muted"><?= e($desc) ?></div>
                  </td>
                  <td class="text-center"><?= $info ? (int) $info['failed'] : '-' ?></td>
                  <td class="text-center"><?= $info ? '<span class="badge ' . ($info['banned'] > 0 ? 'text-bg-danger' : 'text-bg-light border') . '">' . (int) $info['banned'] . '</span>' : '-' ?></td>
                  <td class="text-center"><?= $info ? (int) $info['total'] : '-' ?></td>
                </tr>
                <?php foreach (($info['ips'] ?? []) as $ip): ?>
                <tr class="table-light">
                  <td colspan="3" class="ps-4 small"><i class="bi bi-slash-circle text-danger me-1"></i><code><?= e($ip) ?></code></td>
                  <td class="text-end">
                    <form method="post" class="m-0">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="action" value="f2b_unban">
                      <input type="hidden" name="jail" value="<?= e($jail) ?>">
                      <input type="hidden" name="ip" value="<?= e($ip) ?>">
                      <button class="btn btn-sm btn-outline-secondary py-0">Buka</button>
                    </form>
                  </td>
                </tr>
                <?php endforeach; ?>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>

          <form method="post" class="row g-2 align-items-end mb-4">
            <?= Csrf::field() ?>
            <div class="col-sm-5">
              <label class="form-label small mb-1">IP</label>
              <input name="ip" class="form-control form-control-sm" placeholder="203.0.113.10" maxlength="45" required>
            </div>
            <div class="col-sm-4">
              <label class="form-label small mb-1">Jail</label>
              <select name="jail" class="form-select form-select-sm">
                <?php foreach ($jailInfo as $jail => [$label]): ?>
                  <option value="<?= e($jail) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-sm-3 d-flex gap-1">
              <button name="action" value="f2b_ban" class="btn btn-sm btn-outline-danger flex-fill">Blokir</button>
              <button name="action" value="f2b_unban" class="btn btn-sm btn-outline-secondary flex-fill">Buka</button>
            </div>
          </form>

          <h6 class="fw-semibold">Pengaturan</h6>
          <form method="post" class="row g-2 mb-4">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="f2b_settings">
            <div class="col-sm-6 col-lg-3">
              <label class="form-label small mb-1">Maks. gagal</label>
              <input type="number" name="maxretry" min="1" max="100" class="form-control form-control-sm" value="<?= e($conf['MAXRETRY'] ?? '5') ?>">
            </div>
            <div class="col-sm-6 col-lg-3">
              <label class="form-label small mb-1">Dalam (menit)</label>
              <input type="number" name="findtime_min" min="1" max="10080" class="form-control form-control-sm" value="<?= $minutes('FINDTIME', 600) ?>">
            </div>
            <div class="col-sm-6 col-lg-3">
              <label class="form-label small mb-1">Blokir (menit)</label>
              <input type="number" name="bantime_min" min="1" max="525600" class="form-control form-control-sm" value="<?= $minutes('BANTIME', 3600) ?>">
            </div>
            <div class="col-sm-6 col-lg-3">
              <label class="form-label small mb-1">Maks. gagal WP</label>
              <input type="number" name="wp_maxretry" min="1" max="200" class="form-control form-control-sm" value="<?= e($conf['WP_MAXRETRY'] ?? '10') ?>">
            </div>
            <div class="col-12 d-flex flex-wrap gap-3 mt-2">
              <?php foreach ($jailToggle as $jail => $key): ?>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="<?= strtolower($key) ?>" value="1" id="t_<?= e($key) ?>" <?= ($conf[$key] ?? '1') === '1' ? 'checked' : '' ?>>
                <label class="form-check-label small" for="t_<?= e($key) ?>"><?= e($jailInfo[$jail][0]) ?></label>
              </div>
              <?php endforeach; ?>
            </div>
            <div class="col-12 text-end">
              <button class="btn btn-sm btn-primary">Simpan &amp; terapkan</button>
            </div>
          </form>

          <h6 class="fw-semibold">Whitelist <span class="text-muted small fw-normal">(tidak pernah diblokir Fail2ban)</span></h6>
          <div class="d-flex flex-wrap gap-2 mb-2">
            <span class="badge text-bg-light border">127.0.0.1/8</span>
            <span class="badge text-bg-light border">::1</span>
            <?php foreach ($whitelist as $cidr): ?>
            <form method="post" class="m-0 d-inline">
              <?= Csrf::field() ?>
              <input type="hidden" name="action" value="f2b_whitelist_del">
              <input type="hidden" name="cidr" value="<?= e($cidr) ?>">
              <span class="badge text-bg-success"><?= e($cidr) ?> <button class="btn btn-link btn-sm p-0 ms-1 text-white" title="Hapus" style="line-height:1"><i class="bi bi-x"></i></button></span>
            </form>
            <?php endforeach; ?>
          </div>
          <form method="post" class="d-flex gap-2 mb-4">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="f2b_whitelist_add">
            <input name="cidr" class="form-control form-control-sm" placeholder="IP kantor / VPN, mis. 203.0.113.0/24" maxlength="49" required>
            <button class="btn btn-sm btn-outline-success text-nowrap">Tambah</button>
          </form>

          <div class="small text-muted mb-2">
            Pengunjung lewat Cloudflare / Cloudflare Tunnel diblokir di Nginx (IP asli dari <code>CF-Connecting-IP</code>), karena koneksinya datang dari IP Cloudflare.
          </div>
          <form method="post" class="m-0 text-end" data-confirm="Hapus Fail2ban dari server? Semua blokir & pengaturan dihapus.">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="f2b_remove">
            <button class="btn btn-sm btn-outline-danger" <?= $runtimeBusy ? 'disabled' : '' ?>>Hapus Fail2ban</button>
          </form>
        <?php endif; ?>

        <div class="mt-3 <?= $runtimeBusy || !$st['f2b_installed'] ? '' : 'd-none' ?>" id="secTaskWrap">
          <h6 class="mb-2">Log Tugas</h6>
          <pre class="log-viewer mb-0" id="runtimeLogBlock" data-refresh-url="/ajax_runtime_log" data-refresh-interval="4000" style="min-height:120px;max-height:260px"><?= e(LogService::runtimeTaskLog(60)) ?></pre>
          <div class="small text-muted mt-1" id="runtimeStatusLine"><?= $runtimeBusy ? 'Sedang berjalan...' : '' ?></div>
        </div>
      </div>
    </div>
  </div>
</div>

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
    if (wasRunning && !d.running) { window.location.reload(); }
    wasRunning = d.running;
  });
  block.scrollTop = block.scrollHeight;
})();
</script>

<?php include __DIR__ . '/partials/footer.php'; ?>
