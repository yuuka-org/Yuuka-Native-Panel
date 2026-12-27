<?php
declare(strict_types=1);

/**
 * Webhook auto-deploy: server git (GitHub, GitLab, Gitea/Forgejo, Bitbucket,
 * atau CI apa pun lewat curl) mengirim POST ke /webhook?id=<public_id>
 * setiap ada push; panel lalu menjalankan git pull yang sama dengan tombol
 * "Git Pull" (fast-forward saja; app Node.js/Python/Go/Bun ikut di-build &
 * di-restart di background).
 *
 * Keamanan:
 * - public_id hanya menunjuk webhook mana; yang membuktikan pengirimnya
 *   adalah secret per webhook: HMAC-SHA256 atas body mentah
 *   (X-Hub-Signature-256 / X-Gitea-Signature / ...) atau token
 *   (X-Gitlab-Token / X-Yuuka-Token), dibandingkan dengan hash_equals.
 *   Secret tidak pernah diterima lewat query string (akan tercatat di log
 *   akses Nginx).
 * - Isi payload TIDAK pernah dipakai sebagai perintah/argumen: hanya nama
 *   branch-nya dibandingkan dengan branch yang dipantau. Yang di-pull selalu
 *   remote & branch yang sudah ada di repo server - payload palsu dengan
 *   secret yang benar pun paling jauh hanya memicu git pull.
 * - Rate limit per webhook, riwayat dibatasi KEEP_DELIVERIES baris.
 * - Satu deploy per webhook pada satu waktu (GET_LOCK); push yang masuk
 *   selama deploy berjalan ditandai rerun_requested dan dijalankan sekali
 *   lagi sesudahnya, jadi commit terakhir selalu ikut ter-deploy.
 */
final class WebhookService
{
    public const TARGETS = ['website', 'nodejs'];
    public const MAX_BODY_BYTES = 5 * 1024 * 1024;
    private const KEEP_DELIVERIES = 50;
    private const MAX_PER_MINUTE = 30;
    /** Node.js: deploy background sebelumnya (tombol / webhook lain) ditunggu selama ini. */
    private const WAIT_DEPLOY_SECONDS = 900;
    private const MAX_RERUNS = 5;

    // ------------------------------------------------------------------
    // Pengelolaan (halaman Auto Deploy)
    // ------------------------------------------------------------------

    public static function forTarget(string $type, int $targetId): ?array
    {
        self::assertType($type);
        $stmt = Database::app()->prepare('SELECT * FROM git_webhooks WHERE target_type = :t AND target_id = :id');
        $stmt->execute(['t' => $type, 'id' => $targetId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function findByPublicId(string $publicId): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $publicId)) {
            return null;
        }
        $stmt = Database::app()->prepare('SELECT * FROM git_webhooks WHERE public_id = :p');
        $stmt->execute(['p' => $publicId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Aktifkan webhook (atau buat secret baru bila sudah ada - secret lama
     * langsung tidak berlaku). URL tetap sama saat secret diganti, supaya
     * cukup secret-nya yang diperbarui di server git.
     *
     * @return string secret plaintext - hanya ditampilkan sekali ke user
     */
    public static function enable(string $type, int $targetId, ?string $branch, ?int $userId): string
    {
        $label = self::requireTarget($type, $targetId);
        $branch = self::normalizeBranch($branch);
        $secret = bin2hex(random_bytes(24));
        $existing = self::forTarget($type, $targetId);

        if ($existing === null) {
            Database::app()->prepare(
                'INSERT INTO git_webhooks (target_type, target_id, public_id, secret_enc, branch, created_by)
                 VALUES (:t, :id, :p, :s, :b, :u)'
            )->execute([
                't' => $type, 'id' => $targetId, 'p' => bin2hex(random_bytes(16)),
                's' => EnvService::encrypt($secret), 'b' => $branch, 'u' => $userId,
            ]);
            ActivityLog::record($userId, 'webhook.enable', "Webhook auto-deploy diaktifkan untuk {$label}");
        } else {
            Database::app()->prepare('UPDATE git_webhooks SET secret_enc = :s, branch = :b, enabled = 1 WHERE id = :id')
                ->execute(['s' => EnvService::encrypt($secret), 'b' => $branch, 'id' => $existing['id']]);
            ActivityLog::record($userId, 'webhook.regenerate', "Secret webhook auto-deploy diganti untuk {$label}");
        }
        return $secret;
    }

    public static function update(string $type, int $targetId, bool $enabled, ?string $branch, ?int $userId): void
    {
        $label = self::requireTarget($type, $targetId);
        $hook = self::forTarget($type, $targetId);
        if ($hook === null) {
            throw new InvalidArgumentException('Webhook belum diaktifkan');
        }
        Database::app()->prepare('UPDATE git_webhooks SET enabled = :e, branch = :b WHERE id = :id')
            ->execute(['e' => $enabled ? 1 : 0, 'b' => self::normalizeBranch($branch), 'id' => $hook['id']]);
        ActivityLog::record($userId, 'webhook.update', "Webhook auto-deploy {$label}: " . ($enabled ? 'aktif' : 'dijeda'));
    }

    /** Hapus webhook: URL lama langsung 404. */
    public static function disable(string $type, int $targetId, ?int $userId): void
    {
        $label = self::requireTarget($type, $targetId);
        self::deleteForTarget($type, $targetId);
        ActivityLog::record($userId, 'webhook.delete', "Webhook auto-deploy dihapus untuk {$label}");
    }

    /** Dipanggil saat website / aplikasi dihapus (deliveries ikut lewat ON DELETE CASCADE). */
    public static function deleteForTarget(string $type, int $targetId): void
    {
        self::assertType($type);
        Database::app()->prepare('DELETE FROM git_webhooks WHERE target_type = :t AND target_id = :id')
            ->execute(['t' => $type, 'id' => $targetId]);
    }

    /** @return array<int,array<string,mixed>> terbaru dulu */
    public static function deliveries(int $webhookId, int $limit = self::KEEP_DELIVERIES): array
    {
        $stmt = Database::app()->prepare(
            'SELECT * FROM git_webhook_deliveries WHERE webhook_id = :id ORDER BY id DESC LIMIT ' . max(1, min($limit, 200))
        );
        $stmt->execute(['id' => $webhookId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function url(array $hook): string
    {
        $base = rtrim((string) Config::get('APP_URL', ''), '/');
        if ($base === '') {
            $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';
            $base = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }
        return $base . '/webhook?id=' . $hook['public_id'];
    }

    // ------------------------------------------------------------------
    // Menerima kiriman (public/webhook.php)
    // ------------------------------------------------------------------

    /**
     * @param array<string,string> $headers nama header huruf kecil
     * @return array{http:int,status:string,message:string,run:bool,hook?:array,delivery_id?:int}
     */
    public static function handle(string $publicId, array $headers, string $body, string $ip): array
    {
        $hook = self::findByPublicId($publicId);
        if ($hook === null || self::targetLabel((string) $hook['target_type'], (int) $hook['target_id']) === null) {
            return self::reply(404, 'not_found', 'Webhook tidak ditemukan');
        }
        if (self::recentCount((int) $hook['id']) >= self::MAX_PER_MINUTE) {
            return self::reply(429, 'rate_limited', 'Terlalu banyak kiriman - coba lagi sebentar lagi');
        }

        $provider = self::detectProvider($headers);
        $log = fn (string $status, string $message, array $event = []): int => self::logDelivery($hook, $ip, $provider, $event, $status, $message);

        $secret = EnvService::decrypt((string) $hook['secret_enc']);
        if ($secret === '' || !self::verifySignature($headers, $body, $secret)) {
            $log('rejected', 'Tanda tangan / token tidak cocok');
            return self::reply(401, 'rejected', 'Tanda tangan / token tidak valid');
        }

        $event = self::parseEvent($provider, $headers, $body);
        if ($event['kind'] === 'ping') {
            $log('ping', 'Tes koneksi berhasil', $event);
            return self::reply(200, 'ping', 'pong');
        }
        if (!$hook['enabled']) {
            $log('ignored', 'Webhook sedang dijeda', $event);
            return self::reply(202, 'ignored', 'Webhook sedang dijeda');
        }
        if ($event['kind'] !== 'push') {
            $log('ignored', "Event {$event['event']} bukan push", $event);
            return self::reply(202, 'ignored', 'Bukan event push - diabaikan');
        }
        if ($event['tag']) {
            $log('ignored', 'Push tag - diabaikan', $event);
            return self::reply(202, 'ignored', 'Push tag - diabaikan');
        }
        if ($event['deleted']) {
            $log('ignored', 'Branch dihapus - diabaikan', $event);
            return self::reply(202, 'ignored', 'Branch dihapus - diabaikan');
        }

        $watched = $hook['branch'] ?? null;
        if ($watched === null || $watched === '') {
            $status = self::gitStatus($hook);
            if (!($status['is_git'] ?? false)) {
                $log('failed', 'Folder belum berupa repo git', $event);
                return self::reply(409, 'failed', 'Folder belum berupa repo git - clone dulu');
            }
            $watched = (string) ($status['branch'] ?? '');
        }
        if ($event['branch'] !== null && $event['branch'] !== $watched) {
            $log('ignored', "Push ke branch {$event['branch']}, webhook memantau {$watched}", $event);
            return self::reply(202, 'ignored', "Push ke branch {$event['branch']} - webhook memantau {$watched}");
        }

        $pdo = Database::app();
        $got = $pdo->query('SELECT GET_LOCK(' . $pdo->quote(self::lockName($hook)) . ', 0)')->fetchColumn();
        if ((string) $got !== '1') {
            $pdo->prepare('UPDATE git_webhooks SET rerun_requested = 1 WHERE id = :id')->execute(['id' => $hook['id']]);
            $log('queued', 'Deploy lain sedang berjalan - dijalankan lagi setelah selesai', $event);
            return self::reply(202, 'queued', 'Deploy sedang berjalan - push ini ikut di-deploy setelahnya');
        }
        $deliveryId = $log('running', 'Deploy dimulai', $event);
        return ['run' => true, 'hook' => $hook, 'delivery_id' => $deliveryId] + self::reply(202, 'accepted', 'Deploy dimulai');
    }

    /**
     * Jalankan deploy untuk kiriman yang diterima handle() (lock-nya sudah
     * dipegang koneksi DB ini). Dipanggil SETELAH respons dikirim ke server
     * git (fastcgi_finish_request), jadi boleh lama.
     */
    public static function process(array $hook, int $deliveryId): void
    {
        ignore_user_abort(true);
        @set_time_limit(0);
        $pdo = Database::app();
        $lock = $pdo->quote(self::lockName($hook));
        $runs = 0;
        do {
            do {
                $pdo->prepare('UPDATE git_webhooks SET rerun_requested = 0 WHERE id = :id')->execute(['id' => $hook['id']]);
                if ($runs > 0) {
                    $deliveryId = self::logDelivery($hook, 'internal', 'panel', ['event' => 'rerun'], 'running', 'Push yang masuk saat deploy sebelumnya berjalan');
                }
                self::runOnce($hook, $deliveryId);
                $runs++;
            } while ($runs < self::MAX_RERUNS && self::rerunRequested($hook));
            $pdo->query("SELECT RELEASE_LOCK({$lock})");
            // Kiriman yang masuk di antara cek terakhir dan RELEASE_LOCK
            // tidak boleh hilang: ambil lock lagi dan ulangi.
        } while ($runs < self::MAX_RERUNS && self::rerunRequested($hook)
            && (string) $pdo->query("SELECT GET_LOCK({$lock}, 0)")->fetchColumn() === '1');
    }

    private static function runOnce(array $hook, int $deliveryId): void
    {
        $started = microtime(true);
        $id = (int) $hook['target_id'];
        $label = self::targetLabel((string) $hook['target_type'], $id) ?? '?';
        $commit = '';
        try {
            if ($hook['target_type'] === 'nodejs') {
                self::waitForNodeDeploy($id);
                $pull = NodeService::gitPull($id, null, true, 'webhook');
                $commit = (string) ($pull['commit'] ?? '');
                $status = 'success';
                $message = match ($pull['restart']) {
                    'unchanged' => 'Tidak ada commit baru',
                    'deploying' => "Commit {$commit} - build & restart berjalan di background",
                    'restarted' => "Commit {$commit} - sudah di-build & restart",
                    'stopped' => "Commit {$commit} - aplikasi sedang Stop, tidak di-restart",
                    default => "Commit {$commit}",
                };
            } else {
                $pull = NginxService::gitPull($id, null, 'webhook');
                $commit = (string) ($pull['commit'] ?? '');
                $status = 'success';
                $message = "Situs di commit {$commit}";
            }
        } catch (Throwable $e) {
            $status = 'failed';
            $message = $e->getMessage();
        }
        $message = self::redact($message);
        $ms = (int) round((microtime(true) - $started) * 1000);
        Database::app()->prepare(
            'UPDATE git_webhook_deliveries SET status = :s, message = :m, commit_after = :c, duration_ms = :d WHERE id = :id'
        )->execute(['s' => $status, 'm' => mb_substr($message, 0, 500), 'c' => mb_substr($commit, 0, 64), 'd' => $ms, 'id' => $deliveryId]);
        Database::app()->prepare('UPDATE git_webhooks SET last_status = :s WHERE id = :id')->execute(['s' => $status, 'id' => $hook['id']]);
        ActivityLog::record(null, 'webhook.deploy', "Auto-deploy {$label} lewat webhook: " . ($status === 'success' ? $message : 'gagal - ' . mb_substr($message, 0, 200)));
    }

    // ------------------------------------------------------------------
    // Bagian murni (tanpa DB) - diuji langsung di tests/unit/WebhookServiceTest.php
    // ------------------------------------------------------------------

    /** @param array<string,string> $headers */
    public static function detectProvider(array $headers): string
    {
        // Gitea/Forgejo juga mengirim X-GitHub-Event demi kompatibilitas,
        // jadi dicek lebih dulu.
        return match (true) {
            isset($headers['x-gitea-event']) || isset($headers['x-forgejo-event']) || isset($headers['x-gogs-event']) => 'gitea',
            isset($headers['x-github-event']) => 'github',
            isset($headers['x-gitlab-event']) => 'gitlab',
            isset($headers['x-event-key']) => 'bitbucket',
            default => 'generic',
        };
    }

    /**
     * Semua header tanda tangan/token yang dikenal dan ada di request harus
     * valid, minimal satu harus ada. SHA-1 (X-Hub-Signature: sha1=...)
     * diabaikan, bukan diterima.
     *
     * @param array<string,string> $headers
     */
    public static function verifySignature(array $headers, string $body, string $secret): bool
    {
        if ($secret === '') {
            return false;
        }
        $hmac = hash_hmac('sha256', $body, $secret);
        $checks = [];
        foreach (['x-hub-signature-256', 'x-hub-signature'] as $name) {
            if (isset($headers[$name]) && str_starts_with(strtolower($headers[$name]), 'sha256=')) {
                $checks[] = hash_equals($hmac, strtolower(substr($headers[$name], 7)));
            }
        }
        foreach (['x-gitea-signature', 'x-forgejo-signature', 'x-gogs-signature'] as $name) {
            if (isset($headers[$name])) {
                $checks[] = hash_equals($hmac, strtolower(trim($headers[$name])));
            }
        }
        foreach (['x-gitlab-token', 'x-yuuka-token'] as $name) {
            if (isset($headers[$name])) {
                $checks[] = hash_equals($secret, $headers[$name]);
            }
        }
        return $checks !== [] && !in_array(false, $checks, true);
    }

    /**
     * @param array<string,string> $headers
     * @return array{event:string,kind:string,ref:string,branch:?string,tag:bool,deleted:bool,after:string}
     *   kind: push | ping | other; branch null = payload tidak menyebut branch
     */
    public static function parseEvent(string $provider, array $headers, string $body): array
    {
        $data = self::decodeBody($headers, $body);
        $event = match ($provider) {
            'github' => (string) ($headers['x-github-event'] ?? ''),
            'gitea' => (string) ($headers['x-gitea-event'] ?? $headers['x-forgejo-event'] ?? $headers['x-gogs-event'] ?? ''),
            'gitlab' => (string) ($headers['x-gitlab-event'] ?? ''),
            'bitbucket' => (string) ($headers['x-event-key'] ?? ''),
            default => 'push',
        };
        $out = ['event' => mb_substr($event, 0, 64), 'kind' => 'other', 'ref' => '', 'branch' => null, 'tag' => false, 'deleted' => false, 'after' => ''];

        if ($event === 'ping' || ($provider === 'bitbucket' && $event === 'diagnostics:ping')) {
            $out['kind'] = 'ping';
            return $out;
        }
        $isPush = match ($provider) {
            'github', 'gitea' => $event === 'push',
            'gitlab' => $event === 'Push Hook' || $event === 'Tag Push Hook',
            'bitbucket' => $event === 'repo:push',
            default => true,
        };
        if (!$isPush) {
            return $out;
        }
        $out['kind'] = 'push';

        if ($provider === 'bitbucket') {
            $change = $data['push']['changes'][0] ?? [];
            $new = is_array($change) ? ($change['new'] ?? null) : null;
            if (!is_array($new)) {
                $out['deleted'] = true;
                return $out;
            }
            $name = is_string($new['name'] ?? null) ? $new['name'] : '';
            $out['tag'] = ($new['type'] ?? '') === 'tag';
            $out['ref'] = ($out['tag'] ? 'refs/tags/' : 'refs/heads/') . $name;
            $out['branch'] = $out['tag'] ? null : $name;
            $out['after'] = is_string($new['target']['hash'] ?? null) ? $new['target']['hash'] : '';
        } else {
            $ref = is_string($data['ref'] ?? null) ? $data['ref'] : '';
            $out['ref'] = $ref;
            $out['after'] = is_string($data['after'] ?? null) ? $data['after'] : '';
            if (str_starts_with($ref, 'refs/tags/')) {
                $out['tag'] = true;
            } elseif (str_starts_with($ref, 'refs/heads/')) {
                $out['branch'] = substr($ref, 11);
            } elseif ($ref !== '' && $provider === 'generic') {
                $out['branch'] = $ref; // curl -d '{"ref":"main"}'
            }
            $out['deleted'] = ($data['deleted'] ?? false) === true || ($out['after'] !== '' && trim($out['after'], '0') === '');
        }
        $out['ref'] = mb_substr($out['ref'], 0, 255);
        $out['after'] = preg_match('/^[a-f0-9]{7,64}$/D', $out['after']) ? $out['after'] : '';
        return $out;
    }

    public static function redact(string $message): string
    {
        // https://user:TOKEN@github.com/... di pesan error git
        return (string) preg_replace('#(https?://)[^/@\s\'"]+@#i', '$1***@', $message);
    }

    // ------------------------------------------------------------------

    /** @param array<string,string> $headers */
    private static function decodeBody(array $headers, string $body): array
    {
        // GitHub bisa diset content type application/x-www-form-urlencoded:
        // JSON-nya ada di field "payload". Tanda tangan tetap atas body mentah.
        if (str_starts_with(strtolower($headers['content-type'] ?? ''), 'application/x-www-form-urlencoded')) {
            parse_str($body, $form);
            $body = is_string($form['payload'] ?? null) ? $form['payload'] : '';
        }
        $data = json_decode($body, true, 64);
        return is_array($data) ? $data : [];
    }

    private static function reply(int $http, string $status, string $message): array
    {
        return ['http' => $http, 'status' => $status, 'message' => $message, 'run' => false];
    }

    private static function logDelivery(array $hook, string $ip, string $provider, array $event, string $status, string $message): int
    {
        $pdo = Database::app();
        $pdo->prepare(
            'INSERT INTO git_webhook_deliveries (webhook_id, ip_address, provider, event, ref, commit_after, status, message)
             VALUES (:w, :ip, :p, :e, :r, :c, :s, :m)'
        )->execute([
            'w' => $hook['id'], 'ip' => mb_substr($ip, 0, 45), 'p' => $provider,
            'e' => (string) ($event['event'] ?? ''), 'r' => (string) ($event['ref'] ?? ''), 'c' => (string) ($event['after'] ?? ''),
            's' => $status, 'm' => mb_substr($message, 0, 500),
        ]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE git_webhooks SET last_delivery_at = NOW(), last_status = :s WHERE id = :id')
            ->execute(['s' => $status, 'id' => $hook['id']]);
        $pdo->prepare(
            'DELETE FROM git_webhook_deliveries WHERE webhook_id = :w AND id <= :cut'
        )->execute(['w' => $hook['id'], 'cut' => $id - self::KEEP_DELIVERIES]);
        return $id;
    }

    private static function recentCount(int $webhookId): int
    {
        $stmt = Database::app()->prepare(
            'SELECT COUNT(*) FROM git_webhook_deliveries WHERE webhook_id = :w AND received_at > (NOW() - INTERVAL 60 SECOND)'
        );
        $stmt->execute(['w' => $webhookId]);
        return (int) $stmt->fetchColumn();
    }

    private static function rerunRequested(array $hook): bool
    {
        $stmt = Database::app()->prepare('SELECT rerun_requested FROM git_webhooks WHERE id = :id');
        $stmt->execute(['id' => $hook['id']]);
        return (int) $stmt->fetchColumn() === 1;
    }

    private static function waitForNodeDeploy(int $appId): void
    {
        $deadline = time() + self::WAIT_DEPLOY_SECONDS;
        while (($app = NodeService::find($appId)) !== null && NodeService::isDeploying($app)) {
            if (time() >= $deadline) {
                throw new RuntimeException('Deploy sebelumnya tidak selesai dalam ' . (self::WAIT_DEPLOY_SECONDS / 60) . ' menit');
            }
            sleep(5);
            NodeService::refreshDeploying(); // hasil isDeploying() di-cache per request
        }
    }

    private static function gitStatus(array $hook): array
    {
        $id = (int) $hook['target_id'];
        return ($hook['target_type'] === 'nodejs' ? NodeService::gitStatus($id) : NginxService::gitStatus($id)) ?? ['is_git' => false];
    }

    private static function lockName(array $hook): string
    {
        return 'yuuka_webhook_' . (int) $hook['id'];
    }

    private static function normalizeBranch(?string $branch): ?string
    {
        $branch = trim((string) $branch);
        if ($branch === '') {
            return null;
        }
        // Aturan nama ref git yang relevan (git check-ref-format), tanpa spasi.
        if (!preg_match('#^(?!/)(?!.*(?:\.\.|//|@\{|\.lock$|/$|\.$))[A-Za-z0-9._/-]{1,200}$#D', $branch) || str_starts_with($branch, '-')) {
            throw new InvalidArgumentException('Nama branch tidak valid');
        }
        return $branch;
    }

    private static function assertType(string $type): void
    {
        if (!in_array($type, self::TARGETS, true)) {
            throw new InvalidArgumentException('Target webhook tidak dikenal');
        }
    }

    /** @return string label untuk log, atau null bila target sudah tidak ada */
    public static function targetLabel(string $type, int $targetId): ?string
    {
        self::assertType($type);
        if ($type === 'nodejs') {
            $app = NodeService::find($targetId);
            return $app === null ? null : (string) $app['app_name'];
        }
        $site = NginxService::find($targetId);
        return $site === null ? null : (string) $site['domain'];
    }

    private static function requireTarget(string $type, int $targetId): string
    {
        return self::targetLabel($type, $targetId) ?? throw new InvalidArgumentException($type === 'nodejs' ? 'Aplikasi tidak ditemukan' : 'Website tidak ditemukan');
    }
}
