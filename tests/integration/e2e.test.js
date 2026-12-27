'use strict';
// Tes end-to-end panel di browser sungguhan (Chromium/Playwright) terhadap
// server dari tests/integration/setup.sh. Jalankan:
//   node --test --test-concurrency=1 tests/integration/
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const BASE = `http://127.0.0.1:${process.env.YUUKA_IT_PORT || 8199}`;
const WORK = process.env.YUUKA_IT_WORK || path.join(process.env.RUNNER_TEMP || '/tmp', 'yuuka-it');
const ART = path.join(__dirname, '..', 'artifacts');
const pw = (u) => `Uji-${u}-123!`; // kata sandi dummy dari setup.sh

let browser;
before(async () => {
  fs.mkdirSync(ART, { recursive: true });
  browser = await chromium.launch();
});
after(async () => { if (browser) await browser.close(); });

/** Konteks baru + pengumpul pelanggaran CSP, error JS dan request ke host luar. */
async function session() {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
  const page = await ctx.newPage();
  const problems = [];
  page.on('console', (m) => {
    if (/Content Security Policy|Refused to/.test(m.text())) problems.push(`CSP ${page.url()} :: ${m.text().slice(0, 200)}`);
  });
  page.on('pageerror', (e) => problems.push(`JS ${page.url()} :: ${e.message}`));
  page.on('request', (r) => {
    const u = new URL(r.url());
    if (u.protocol.startsWith('http') && u.host !== new URL(BASE).host) problems.push(`EXTERNAL ${u.href}`);
  });
  return { ctx, page, problems };
}

async function login(page, user, password = pw(user)) {
  await page.goto(`${BASE}/login`);
  await page.fill('#loginUsername', user);
  await page.fill('#loginPassword', password);
  await Promise.all([page.waitForLoadState('load'), page.click('form button[type=submit]:not([name])')]);
}

async function flashText(page) {
  return (await page.locator('.alert').allInnerTexts()).join(' | ');
}

async function shot(page, name) {
  await page.screenshot({ path: path.join(ART, `${name}.png`), fullPage: false }).catch(() => {});
}

function totp(base32, step) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const c of base32.replace(/\s+/g, '')) bits += alphabet.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)));
  const msg = Buffer.alloc(8);
  msg.writeBigUInt64BE(BigInt(step));
  const h = crypto.createHmac('sha1', key).update(msg).digest();
  const o = h[19] & 0xf;
  const v = ((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3];
  return String(v % 1e6).padStart(6, '0');
}

test('header keamanan & nonce CSP di halaman login', async () => {
  const { ctx, page, problems } = await session();
  const res = await page.goto(`${BASE}/login`);
  const csp = res.headers()['content-security-policy'] || '';
  assert.match(csp, /script-src 'self' 'nonce-[A-Za-z0-9_-]{24}'/);
  assert.doesNotMatch(csp, /script-src[^;]*unsafe-inline/);
  assert.match(csp, /frame-ancestors 'self'/);
  assert.match(csp, /object-src 'none'/);
  const nonce = /nonce-([^']+)/.exec(csp)[1];
  const scriptNonces = await page.$$eval('script:not([src])', (s) => s.map((x) => x.nonce));
  assert.ok(scriptNonces.length > 0);
  assert.ok(scriptNonces.every((n) => n === nonce), 'setiap script inline memakai nonce dari header');
  const cookie = (await ctx.cookies()).find((c) => c.name === 'panel_sid');
  assert.ok(cookie, 'cookie sesi ada');
  assert.equal(cookie.httpOnly, true);
  assert.equal(cookie.sameSite, 'Lax');
  const res2 = await page.goto(`${BASE}/login`);
  assert.notEqual(/nonce-([^']+)/.exec(res2.headers()['content-security-policy'])[1], nonce, 'nonce baru tiap request');
  assert.deepEqual(problems, []);
  await ctx.close();
});

test('login: password salah ditolak, benar berhasil, ID sesi diganti', async () => {
  const { ctx, page, problems } = await session();
  await login(page, 'it_admin', 'salah-sekali');
  assert.ok(page.url().includes('/login'));
  assert.match(await flashText(page), /Username atau password salah/);
  const before = (await ctx.cookies()).find((c) => c.name === 'panel_sid').value;
  await login(page, 'it_admin');
  assert.ok(page.url().endsWith('/dashboard'), `harus ke dashboard, sekarang ${page.url()}`);
  const afterLogin = (await ctx.cookies()).find((c) => c.name === 'panel_sid').value;
  assert.notEqual(afterLogin, before, 'session fixation: ID sesi harus diganti setelah login');
  assert.deepEqual(problems, []);
  await ctx.close();
});

test('semua halaman di sidebar terbuka tanpa error, pelanggaran CSP, atau host luar', async () => {
  const { ctx, page, problems } = await session();
  await login(page, 'it_admin');
  const links = await page.$$eval('#appSidebar a[href^="/"]', (as) => [...new Set(as.map((a) => a.getAttribute('href')))]);
  const extra = ['/python', '/golang', '/bun', '/settings_page', '/settings_alarm', '/settings_backup', '/settings_migrate', '/plugins'];
  const pages = [...new Set([...links, ...extra])].filter((h) => !h.startsWith('/logout'));
  assert.ok(pages.length >= 15, `minimal 15 halaman, dapat ${pages.length}`);
  const failed = [];
  for (const p of pages) {
    const res = await page.goto(BASE + p, { waitUntil: 'networkidle' });
    const status = res ? res.status() : 0;
    const styled = await page.evaluate(() => getComputedStyle(document.body).margin === '0px');
    if (status !== 200 || !styled || page.url().includes('/login')) failed.push(`${p} -> ${status} ${page.url()}`);
  }
  await shot(page, 'last-page');
  assert.deepEqual(failed, [], 'halaman gagal dibuka / tidak ter-style');
  assert.deepEqual(problems, []);
  await ctx.close();
});

test('CSRF: POST tanpa token ditolak dan tidak mengubah apa pun', async () => {
  const { ctx, page } = await session();
  await login(page, 'it_admin');
  const res = await page.request.post(`${BASE}/users`, {
    form: { action: 'create', username: 'csrf_victim', email: 'v@example.test', password: 'Password-123!', role: 'admin' },
    maxRedirects: 0,
  });
  assert.equal(res.status(), 302);
  assert.notEqual(res.headers().location, '/users');
  await page.goto(`${BASE}/users`);
  assert.equal(await page.locator('text=csrf_victim').count(), 0, 'user tidak boleh terbuat');
  // Token salah juga ditolak.
  const res2 = await page.request.post(`${BASE}/users`, {
    form: { _csrf: 'a'.repeat(64), action: 'create', username: 'csrf_victim2', email: 'v2@example.test', password: 'Password-123!', role: 'admin' },
    maxRedirects: 0,
  });
  assert.equal(res2.status(), 302);
  await page.goto(`${BASE}/users`);
  assert.equal(await page.locator('text=csrf_victim2').count(), 0);
  await ctx.close();
});

test('RBAC: viewer tidak bisa membuka halaman admin', async () => {
  const { ctx, page, problems } = await session();
  await login(page, 'it_viewer');
  assert.ok(page.url().endsWith('/dashboard'));
  for (const p of ['/users', '/terminal', '/security', '/plugins', '/settings_page']) {
    await page.goto(BASE + p);
    assert.ok(!page.url().endsWith(p), `viewer tidak boleh tetap di ${p} (sekarang ${page.url()})`);
  }
  const sidebar = await page.$$eval('#appSidebar a[href^="/"]', (as) => as.map((a) => a.getAttribute('href')));
  for (const p of ['/users', '/terminal', '/security']) assert.ok(!sidebar.includes(p), `menu ${p} tidak tampil untuk viewer`);
  // Aksi admin lewat POST langsung (dengan token valid) tetap ditolak.
  await page.goto(`${BASE}/dashboard`);
  const token = await page.locator('input[name=_csrf]').first().inputValue();
  await page.request.post(`${BASE}/users`, { form: { _csrf: token, action: 'create', username: 'rbac_escalate', email: 'e@example.test', password: 'Password-123!', role: 'admin' } });
  assert.deepEqual(problems, []);
  await ctx.close();

  const admin = await session();
  await login(admin.page, 'it_admin');
  await admin.page.goto(`${BASE}/users`);
  assert.equal(await admin.page.locator('text=rbac_escalate').count(), 0, 'viewer tidak boleh membuat user');
  await admin.ctx.close();
});

test('2FA: aktifkan, login wajib kode, kode yang sudah dipakai ditolak', async () => {
  const { ctx, page, problems } = await session();
  await login(page, 'it_operator');
  await page.goto(`${BASE}/settings`);
  await Promise.all([page.waitForLoadState('load'), page.click('form:has(input[value=totp_begin]) button')]);
  const secret = (await page.locator('code.user-select-all').first().innerText()).replace(/\s+/g, '');
  assert.match(secret, /^[A-Z2-7]{32}$/);
  const qr = await page.locator('canvas, svg, img[src^="data:"]').count();
  assert.ok(qr > 0, 'QR dibuat lokal di browser');
  const step = Math.floor(Date.now() / 1000 / 30);
  await page.fill('form:has(input[value=totp_enable]) input[name=code]', totp(secret, step));
  await page.fill('form:has(input[value=totp_enable]) input[name=current_password]', pw('it_operator'));
  await Promise.all([page.waitForLoadState('load'), page.click('form:has(input[value=totp_enable]) button')]);
  const codes = await page.locator('text=/^[A-Z0-9]{5}-[A-Z0-9]{5}$/').count();
  assert.ok(codes >= 10 || /aktif/i.test(await flashText(page)), `2FA aktif: ${await flashText(page)}`);

  await page.click('#appTopbar .dropdown-toggle, .app-topbar .dropdown-toggle').catch(() => {});
  await page.request.post(`${BASE}/logout`, { form: { _csrf: await page.locator('input[name=_csrf]').first().inputValue() } });
  await ctx.clearCookies();

  await login(page, 'it_operator');
  assert.ok(await page.locator('#loginCode').isVisible(), 'langkah kode 2FA tampil');
  await page.fill('#loginCode', totp(secret, step)); // kode yang dipakai saat aktivasi
  await Promise.all([page.waitForLoadState('load'), page.click('form:has(input[name=two_factor_step]) button[type=submit]:not([name])')]);
  assert.ok(page.url().includes('/login'), 'kode yang sudah dipakai harus ditolak (anti-replay)');
  if (!(await page.locator('#loginCode').isVisible())) await login(page, 'it_operator');
  await page.fill('#loginCode', totp(secret, step + 1));
  await Promise.all([page.waitForLoadState('load'), page.click('form:has(input[name=two_factor_step]) button[type=submit]:not([name])')]);
  assert.ok(page.url().endsWith('/dashboard'), `kode berikutnya diterima, sekarang ${page.url()}`);
  assert.deepEqual(problems, []);
  await ctx.close();
});

test('webhook auto-deploy: hanya kiriman bertanda tangan yang men-deploy', async () => {
  const fx = JSON.parse(fs.readFileSync(path.join(WORK, 'fixtures.json'), 'utf8'));
  const commits = (name) => Number(fs.readFileSync(path.join(WORK, 'mock-git', name), 'utf8'));
  const { ctx, page, problems } = await session();
  page.on('dialog', (d) => d.accept());
  await login(page, 'it_admin');

  const enable = async (url) => {
    await page.goto(url);
    await Promise.all([page.waitForLoadState('load'), page.click('button:has-text("Aktifkan Webhook")')]);
    const secret = await page.inputValue('#webhookSecret');
    const u = new URL(await page.inputValue('#webhookUrl'));
    assert.match(secret, /^[a-f0-9]{48}$/);
    assert.equal(u.pathname, '/webhook');
    return { secret, hookUrl: `${BASE}${u.pathname}${u.search}` };
  };
  const sign = (body, secret) => 'sha256=' + crypto.createHmac('sha256', secret).update(body).digest('hex');
  // Badan respons dibaca sampai habis: di php -S (tanpa fastcgi_finish_request)
  // itu baru terjadi setelah git pull selesai, jadi penghitung commit sudah final.
  const send = async (hookUrl, body, headers) => {
    const res = await fetch(hookUrl, { method: 'POST', headers: { 'content-type': 'application/json', ...headers }, body });
    const text = await res.text();
    return { status: res.status, headers: res.headers, body: JSON.parse(text) };
  };
  const github = (hookUrl, secret, ref = 'refs/heads/main', event = 'push') => {
    const body = JSON.stringify({ ref, after: 'a1b2c3d4e5f6a7b8c9d0a1b2c3d4e5f6a7b8c9d0' });
    return send(hookUrl, body, { 'x-github-event': event, 'x-hub-signature-256': sign(body, secret) });
  };

  // --- Website dengan repo git
  const site = `${BASE}/website_autodeploy?id=${fx.website_git}`;
  let { secret, hookUrl } = await enable(site);
  await page.reload();
  assert.equal(await page.locator('#webhookSecret').count(), 0, 'secret hanya ditampilkan sekali');

  const start = commits('it-hook.test');
  let r = await github(hookUrl, secret, '', 'ping');
  assert.equal(r.status, 200);
  assert.equal(r.headers.get('set-cookie'), null, 'webhook tidak boleh membuat sesi');
  assert.equal((await github(hookUrl, 'secret-salah')).status, 401);
  assert.equal((await send(hookUrl, '{"ref":"refs/heads/main"}', { 'x-github-event': 'push' })).status, 401, 'tanpa tanda tangan');
  assert.equal((await send(`${hookUrl}&token=${secret}`, '{}', {})).status, 401, 'secret di query string tidak diterima');
  assert.equal((await send(hookUrl, '{}', { 'x-hub-signature': sign('{}', secret).replace('sha256=', 'sha1=') })).status, 401, 'SHA-1 tidak diterima');
  r = await github(hookUrl, secret, 'refs/heads/dev');
  assert.equal(r.status, 202);
  assert.equal(r.body.status, 'ignored');
  assert.equal((await github(hookUrl, secret, 'refs/tags/v1.0')).status, 202);
  assert.equal(commits('it-hook.test'), start, 'branch lain / tag tidak men-deploy');

  r = await github(hookUrl, secret);
  assert.equal(r.status, 202);
  assert.equal(r.body.status, 'accepted');
  assert.equal(commits('it-hook.test'), start + 1, 'push ke main menjalankan git pull');
  r = await send(hookUrl, JSON.stringify({ ref: 'refs/heads/main' }), { 'x-gitlab-event': 'Push Hook', 'x-gitlab-token': secret });
  assert.equal(r.status, 202);
  assert.equal(commits('it-hook.test'), start + 2, 'token GitLab');

  await page.reload();
  const history = await page.locator('#webhookDeliveries').innerText();
  for (const s of ['success', 'rejected', 'ignored', 'ping']) assert.match(history, new RegExp(s), `riwayat memuat ${s}`);
  await shot(page, 'webhook-website');

  // Secret baru: yang lama langsung ditolak.
  await Promise.all([page.waitForLoadState('load'), page.click('button:has-text("Buat Secret Baru")')]);
  const fresh = await page.inputValue('#webhookSecret');
  assert.notEqual(fresh, secret);
  assert.equal((await github(hookUrl, secret)).status, 401, 'secret lama ditolak');
  assert.equal((await github(hookUrl, fresh)).status, 202);

  // Dijeda: diterima tapi tidak men-deploy.
  await page.uncheck('#webhookEnabled');
  await Promise.all([page.waitForLoadState('load'), page.click('form:has(#webhookEnabled) button')]);
  const paused = commits('it-hook.test');
  assert.equal((await github(hookUrl, fresh)).body.status, 'ignored');
  assert.equal(commits('it-hook.test'), paused);

  // Viewer bisa melihat, tidak bisa mengelola.
  const viewer = await session();
  await login(viewer.page, 'it_viewer');
  await viewer.page.goto(site);
  assert.equal(await viewer.page.locator('button:has-text("Hapus Webhook")').count(), 0);
  await viewer.ctx.close();

  // Hapus: URL langsung 404.
  await Promise.all([page.waitForLoadState('load'), page.click('button:has-text("Hapus Webhook")')]);
  assert.equal((await github(hookUrl, fresh)).status, 404);

  // --- Website tanpa repo git: ditolak jelas, tidak ada pull.
  ({ secret, hookUrl } = await enable(`${BASE}/website_autodeploy?id=${fx.website_nogit}`));
  r = await github(hookUrl, secret);
  assert.equal(r.status, 409);

  // --- Aplikasi Node.js: pull + build/restart background lewat jalur yang sama dengan tombol Git Pull.
  ({ secret, hookUrl } = await enable(`${BASE}/nodejs_autodeploy?id=${fx.nodejs_git}`));
  const appStart = commits('it-hookapp');
  r = await github(hookUrl, secret);
  assert.equal(r.status, 202);
  assert.equal(commits('it-hookapp'), appStart + 1);
  await page.reload();
  assert.match(await page.locator('#webhookDeliveries').innerText(), /success/);
  await shot(page, 'webhook-nodejs');

  assert.deepEqual(problems, []);
  await ctx.close();
});

test('rollback: pindah ke commit lama dan maju lagi, riwayat deploy tercatat', async () => {
  const fx = JSON.parse(fs.readFileSync(path.join(WORK, 'fixtures.json'), 'utf8'));
  const head = (name) => Number(fs.readFileSync(path.join(WORK, 'mock-git', name), 'utf8'));
  const { ctx, page, problems } = await session();
  page.on('dialog', (d) => d.accept());
  await login(page, 'it_admin');
  const submit = (locator) => Promise.all([page.waitForLoadState('load'), locator.click()]);
  const row = (subject) => page.locator('#commitTable tr', { hasText: new RegExp(`${subject}(?![0-9])`) });

  const site = `${BASE}/website_autodeploy?id=${fx.website_git}`;
  await page.goto(site);
  const latest = head('it-hook.test');
  assert.ok(latest >= 3, `tes webhook sebelumnya sudah membuat beberapa commit (${latest})`);
  assert.match(await page.locator('#deployHistory').innerText(), /Webhook/, 'pull dari webhook tercatat di riwayat');
  assert.match(await row(`versi ${latest}`).innerText(), /Aktif/);

  // Webhook aktif -> rollback menjeda webhook (checkbox default tercentang).
  await submit(page.locator('button:has-text("Aktifkan Webhook")'));
  await submit(row('versi 1').locator('button'));
  assert.match(await flashText(page), /Kode sekarang di commit/);
  assert.equal(head('it-hook.test'), 1);
  assert.match(await page.locator('.card-header', { hasText: 'Webhook' }).innerText(), /Dijeda/, 'webhook dijeda saat rollback');
  assert.match(await row(`versi ${latest}`).innerText(), /Terbaru di remote/);
  assert.match(await row(`versi ${latest}`).locator('button').innerText(), /Maju ke sini/);
  const hist = await page.locator('#deployHistory tbody tr').first().innerText();
  assert.match(hist, /Rollback\s+it_admin/);
  assert.match(hist, /success/);
  await shot(page, 'rollback-website');

  // Commit di luar riwayat branch: ditolak panel-exec, dicatat gagal, HEAD tetap.
  await page.evaluate(() => { document.querySelector('#commitTable button[name=commit]').value = 'f'.repeat(40); });
  await submit(page.locator('#commitTable button[name=commit]').first());
  assert.match(await flashText(page), /bukan bagian dari riwayat/);
  assert.equal(head('it-hook.test'), 1);
  assert.match(await page.locator('#deployHistory tbody tr').first().innerText(), /failed/);
  // Format bukan 40 hex: ditolak sebelum sampai ke panel-exec.
  await page.evaluate(() => { document.querySelector('#commitTable button[name=commit]').value = '--hard'; });
  await submit(page.locator('#commitTable button[name=commit]').first());
  assert.match(await flashText(page), /Commit tidak valid/);

  // Maju lagi ke commit terbaru.
  await submit(row(`versi ${latest}`).locator('button'));
  assert.equal(head('it-hook.test'), latest);
  assert.match(await row(`versi ${latest}`).innerText(), /Aktif/);

  // Viewer: melihat riwayat & commit, tanpa tombol rollback.
  const viewer = await session();
  await login(viewer.page, 'it_viewer');
  await viewer.page.goto(site);
  assert.ok(await viewer.page.locator('#commitTable').count() === 1);
  assert.equal(await viewer.page.locator('#commitTable button').count(), 0);
  await viewer.ctx.close();

  // Aplikasi Node.js: rollback memicu build & restart di background.
  const marker = fs.readFileSync(path.join(WORK, 'mock-exec.log'), 'utf8').length;
  await page.goto(`${BASE}/nodejs_autodeploy?id=${fx.nodejs_git}`);
  await submit(row('versi 1').locator('button'));
  assert.match(await flashText(page), /Build & restart berjalan di background/);
  assert.equal(head('it-hookapp'), 1);
  const calls = fs.readFileSync(path.join(WORK, 'mock-exec.log'), 'utf8').slice(marker);
  assert.match(calls, /git-rollback-nodeapp it-hookapp [a-f0-9]{40}\n[\s\S]*pm2-deploy-start it-hookapp/, 'rollback lalu deploy, berurutan');
  assert.match(await page.locator('#deployHistory tbody tr').first().innerText(), /Rollback[\s\S]*deploying/);
  await shot(page, 'rollback-nodejs');

  assert.deepEqual(problems, []);
  await ctx.close();
});

test('deploy tanpa jeda: upstream Nginx dulu, vhost memakainya, deploy membawa entri cadangan', async () => {
  const fx = JSON.parse(fs.readFileSync(path.join(WORK, 'fixtures.json'), 'utf8'));
  const logFile = path.join(WORK, 'mock-exec.log');
  const stdin = (name) => fs.readFileSync(path.join(WORK, 'mock-stdin', name), 'utf8');
  const { ctx, page, problems } = await session();
  page.on('dialog', (d) => d.accept());
  await login(page, 'it_admin');
  const submit = (locator) => Promise.all([page.waitForLoadState('load'), locator.click()]);
  const url = `${BASE}/nodejs_autodeploy?id=${fx.nodejs_git}`;

  await page.goto(url);
  const card = page.locator('#zeroDowntime');
  assert.match(await card.innerText(), /Nonaktif/);
  let marker = fs.readFileSync(logFile, 'utf8').length;
  await submit(card.locator('button'));
  assert.match(await flashText(page), /Deploy tanpa jeda aktif/);
  assert.match(await card.innerText(), /Aktif[\s\S]*port cadangan 38000/);
  let calls = fs.readFileSync(logFile, 'utf8').slice(marker);
  assert.match(calls, /nginx-zd-upstream it-hookapp 3999\n[\s\S]*nginx-write-config node-it-hookapp\.test/, 'upstream dibuat sebelum vhost memakainya');
  assert.match(stdin('nginx-write-config-node-it-hookapp.test'), /proxy_pass http:\/\/yuuka_zd_it-hookapp;/);

  // Deploy berikutnya (di sini lewat rollback) membawa yuukaBridge di port cadangan.
  await submit(page.locator('#commitTable tr', { hasText: /versi 2(?![0-9])/ }).locator('button'));
  assert.match(await flashText(page), /Kode sekarang di commit/);
  const eco = stdin('pm2-deploy-start-it-hookapp');
  assert.match(eco, /"yuukaBridge":\s*\{[\s\S]*"PORT": "38000"/);
  assert.match(eco, /"apps": \[[\s\S]*"PORT": "3999"/);
  await shot(page, 'zero-downtime-aktif');

  // Viewer melihat status, tanpa tombol.
  const viewer = await session();
  await login(viewer.page, 'it_viewer');
  await viewer.page.goto(url);
  assert.match(await viewer.page.locator('#zeroDowntime').innerText(), /Aktif/);
  assert.equal(await viewer.page.locator('#zeroDowntime button').count(), 0);
  await viewer.ctx.close();

  marker = fs.readFileSync(logFile, 'utf8').length;
  await submit(card.locator('button'));
  assert.match(await flashText(page), /dinonaktifkan/);
  calls = fs.readFileSync(logFile, 'utf8').slice(marker);
  assert.match(calls, /nginx-write-config node-it-hookapp\.test[\s\S]*nginx-zd-upstream it-hookapp delete/, 'vhost dilepas dulu, baru upstream dihapus');
  assert.match(stdin('nginx-write-config-node-it-hookapp.test'), /proxy_pass http:\/\/127\.0\.0\.1:3999;/);
  assert.match(await card.innerText(), /Nonaktif/);

  assert.deepEqual(problems, []);
  await ctx.close();
});

test('logout mengakhiri sesi', async () => {
  const { ctx, page } = await session();
  await login(page, 'it_admin');
  const token = await page.locator('input[name=_csrf]').first().inputValue();
  await page.request.post(`${BASE}/logout`, { form: { _csrf: token } });
  await page.goto(`${BASE}/dashboard`);
  assert.ok(page.url().includes('/login'), `harus kembali ke login, sekarang ${page.url()}`);
  await ctx.close();
});

// Harus paling akhir: langkah terakhir mengunci IP 127.0.0.1 selama 15 menit.
test('rate limit: per username+IP (5x) dan per IP (20x), dicatat untuk Fail2ban', async () => {
  const { ctx, page } = await session();
  for (let i = 0; i < 5; i++) await login(page, 'it_lockout', `salah-${i}`);
  await login(page, 'it_lockout'); // password benar - pasangan username+IP terkunci
  assert.ok(page.url().includes('/login'));
  assert.match(await flashText(page), /Terlalu banyak percobaan/);

  // Akun lain dari IP yang sama TIDAK ikut terkunci (dulu: kunci per IP ATAU
  // per username, sehingga siapa pun bisa mengunci admin dari luar).
  await ctx.clearCookies();
  await login(page, 'it_admin');
  assert.ok(page.url().endsWith('/dashboard'), `akun lain tetap bisa login, sekarang ${page.url()}`);
  await ctx.clearCookies();

  // Password spraying: total 20 gagal dari satu IP (username acak) -> IP terkunci.
  // 5 gagal di atas + 1 percobaan saat terkunci juga tercatat.
  for (let i = 0; i < 14; i++) await login(page, `spray_${i}`, 'salah');
  await login(page, 'it_admin');
  assert.ok(page.url().includes('/login'), 'setelah 20 gagal dari IP ini, semua akun dari IP ini terkunci');
  assert.match(await flashText(page), /Terlalu banyak percobaan/);

  const log = fs.readFileSync(path.join(WORK, 'panel/storage/logs/auth-fail.log'), 'utf8').trim().split('\n');
  assert.ok(log.length >= 20, `log Fail2ban: ${log.length} baris`);
  for (const line of log) {
    assert.match(line, /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d yuuka-panel-auth-fail ip=[0-9a-f.:]+$/, `format log Fail2ban: ${line}`);
    assert.ok(!/it_lockout|spray_/.test(line), 'username tidak boleh ditulis ke log');
  }
  await ctx.close();
});

test('panel tidak pernah menjalankan subcommand di luar whitelist', async () => {
  const log = fs.existsSync(path.join(WORK, 'mock-exec.log')) ? fs.readFileSync(path.join(WORK, 'mock-exec.log'), 'utf8') : '';
  const src = fs.readFileSync(path.join(__dirname, '../../panel-src/app/services/Executor.php'), 'utf8');
  const block = src.slice(src.indexOf('WHITELIST = ['), src.indexOf('];', src.indexOf('WHITELIST = [')));
  const allowed = new Set([...block.matchAll(/'([a-z0-9-]+)'/g)].map((m) => m[1]));
  const used = new Set(log.split('\n').filter(Boolean).map((l) => l.split(' ')[1]));
  assert.ok(used.size > 0, 'panel memang memanggil panel-exec selama tes');
  assert.deepEqual([...used].filter((s) => !allowed.has(s)), []);
});
