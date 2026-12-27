<?php
declare(strict_types=1);

/**
 * Riwayat deploy dan rollback berbasis git untuk website & aplikasi
 * (halaman Deploy: website_autodeploy.php / nodejs_autodeploy.php).
 *
 * Rollback = `git reset --keep <commit>` di folder proyek (panel-exec.sh
 * git-rollback-*): hanya ke commit yang ada di riwayat HEAD / upstream
 * branch yang sama, perubahan lokal yang belum di-commit tidak pernah
 * dibuang, file untracked (.env, upload, node_modules) tidak disentuh.
 * Aplikasi lalu di-build & restart di background seperti Git Pull.
 * Branch-nya tetap - Git Pull / push berikutnya fast-forward lagi ke commit
 * terbaru di remote (bisa dicegah dengan menjeda webhook saat rollback).
 */
final class DeployService
{
    public const SOURCES = ['manual', 'webhook', 'rollback'];
    private const KEEP_HISTORY = 100;

    // ------------------------------------------------------------------
    // Riwayat
    // ------------------------------------------------------------------

    public static function record(string $type, int $targetId, string $source, string $branch, string $before, string $after, string $status, string $message, ?int $userId): int
    {
        self::assertType($type);
        if (!in_array($source, self::SOURCES, true)) {
            throw new InvalidArgumentException('Sumber deploy tidak dikenal');
        }
        if ($type === 'nodejs') {
            // Deploy background sebelumnya pasti sudah selesai (deploy baru
            // ditolak selama masih berjalan) - tutup statusnya sebelum
            // log deploy-nya ditimpa deploy ini.
            self::resolvePending($targetId);
        }
        $pdo = Database::app();
        $pdo->prepare(
            'INSERT INTO deploy_history (target_type, target_id, source, branch, commit_before, commit_after, status, message, user_id, finished_at)
             VALUES (:t, :id, :src, :b, :bf, :af, :st, :m, :u, IF(:st2 = \'deploying\', NULL, NOW()))'
        )->execute([
            't' => $type, 'id' => $targetId, 'src' => $source, 'b' => mb_substr($branch, 0, 200),
            'bf' => mb_substr($before, 0, 40), 'af' => mb_substr($after, 0, 40), 'st' => $status, 'st2' => $status,
            'm' => mb_substr(WebhookService::redact($message), 0, 500), 'u' => $userId,
        ]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('DELETE FROM deploy_history WHERE target_type = :t AND target_id = :tid AND id <= :cut')
            ->execute(['t' => $type, 'tid' => $targetId, 'cut' => $id - self::KEEP_HISTORY]);
        return $id;
    }

    /** @return array<int,array<string,mixed>> terbaru dulu, dengan username */
    public static function history(string $type, int $targetId, int $limit = 30): array
    {
        self::assertType($type);
        if ($type === 'nodejs') {
            self::resolvePending($targetId);
        }
        $stmt = Database::app()->prepare(
            'SELECT h.*, u.username FROM deploy_history h LEFT JOIN panel_users u ON u.id = h.user_id
             WHERE h.target_type = :t AND h.target_id = :id ORDER BY h.id DESC LIMIT ' . max(1, min($limit, self::KEEP_HISTORY))
        );
        $stmt->execute(['t' => $type, 'id' => $targetId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function deleteForTarget(string $type, int $targetId): void
    {
        self::assertType($type);
        Database::app()->prepare('DELETE FROM deploy_history WHERE target_type = :t AND target_id = :id')
            ->execute(['t' => $type, 'id' => $targetId]);
    }

    public static function statusForRestart(string $restart): string
    {
        return match ($restart) {
            'deploying' => 'deploying',
            'stopped' => 'stopped',
            default => 'success',
        };
    }

    /**
     * Baris "deploying" terakhir aplikasi ini diselesaikan dari status deploy
     * background (log root-only di panel-exec). Baris yang lebih lama dari
     * deploy terakhir tidak bisa lagi dicocokkan dengan log - ditandai unknown.
     */
    private static function resolvePending(int $appId): void
    {
        $pdo = Database::app();
        $stmt = $pdo->prepare("SELECT id FROM deploy_history WHERE target_type = 'nodejs' AND target_id = :id AND status = 'deploying' ORDER BY id DESC");
        $stmt->execute(['id' => $appId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($ids === []) {
            return;
        }
        $app = NodeService::find($appId);
        if ($app === null || NodeService::isDeploying($app)) {
            array_shift($ids); // yang terbaru memang masih berjalan
        } else {
            $state = NodeService::deployStatus($app, 5)['state'] ?? 'none';
            $latest = array_shift($ids);
            if ($state === 'success' || $state === 'failed') {
                $pdo->prepare('UPDATE deploy_history SET status = :s, message = :m, finished_at = NOW() WHERE id = :id')->execute([
                    's' => $state, 'm' => $state === 'success' ? 'Build & restart selesai' : 'Build/restart gagal - lihat log deploy di Settings > Umum', 'id' => $latest,
                ]);
            }
        }
        if ($ids !== []) {
            $pdo->prepare('UPDATE deploy_history SET status = \'unknown\', finished_at = NOW() WHERE id IN (' . implode(',', $ids) . ')')->execute();
        }
    }

    // ------------------------------------------------------------------
    // Commit & rollback
    // ------------------------------------------------------------------

    /**
     * @return array{head:string,upstream:string,commits:array<int,array{hash:string,short:string,time:int,author:string,subject:string}>}|null
     *   null bila bukan repo git
     */
    public static function commits(string $type, int $targetId, int $limit = 30): ?array
    {
        [$op, $dir] = self::gitTarget($type, $targetId, 'log');
        $result = Executor::run($op, [$dir, (string) max(1, min($limit, 100))], null, 20);
        if (!$result['ok']) {
            return null;
        }
        return self::parseLog($result['output']);
    }

    /** @return array{head:string,upstream:string,commits:array<int,array{hash:string,short:string,time:int,author:string,subject:string}>} */
    public static function parseLog(string $raw): array
    {
        $out = ['head' => '', 'upstream' => '', 'commits' => []];
        foreach (explode("\0", $raw) as $record) {
            $f = explode("\t", $record, 6);
            if ($f[0] === 'head' || $f[0] === 'upstream') {
                $hash = $f[1] ?? '';
                if (preg_match('/^[a-f0-9]{40}$/D', $hash)) {
                    $out[$f[0]] = $hash;
                }
            } elseif ($f[0] === 'commit' && count($f) === 6 && preg_match('/^[a-f0-9]{40}$/D', $f[1])) {
                $out['commits'][] = ['hash' => $f[1], 'short' => $f[2], 'time' => (int) $f[3], 'author' => $f[4], 'subject' => $f[5]];
            }
        }
        return $out;
    }

    /**
     * Pindahkan branch ke commit lain (mundur atau maju lagi), lalu untuk
     * aplikasi: build & restart di background.
     *
     * @return array{commit:string,restart:string} restart: none (website) | deploying | restarted | stopped
     */
    public static function rollback(string $type, int $targetId, string $commit, bool $pauseWebhook, ?int $userId): array
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $commit)) {
            throw new InvalidArgumentException('Commit tidak valid');
        }
        [$op, $dir, $target] = self::gitTarget($type, $targetId, 'rollback');
        if ($type === 'nodejs' && NodeService::isDeploying($target)) {
            throw new InvalidArgumentException('Deploy sebelumnya masih berjalan - tunggu sampai selesai');
        }
        $before = self::status($type, $targetId);
        if (!($before['is_git'] ?? false)) {
            throw new InvalidArgumentException('Folder belum berupa repo git');
        }
        $label = $type === 'nodejs' ? (string) $target['app_name'] : (string) $target['domain'];
        $branch = (string) ($before['branch'] ?? '');
        $result = Executor::run($op, [$dir, $commit], null, 120);
        if (!$result['ok']) {
            self::record($type, $targetId, 'rollback', $branch, (string) ($before['commit'] ?? ''), (string) ($before['commit'] ?? ''), 'failed', $result['output'], $userId);
            throw new RuntimeException($result['output']);
        }
        $after = self::status($type, $targetId);
        $short = (string) ($after['commit'] ?? substr($commit, 0, 7));

        if ($pauseWebhook) {
            $hook = WebhookService::forTarget($type, $targetId);
            if ($hook !== null && $hook['enabled']) {
                WebhookService::update($type, $targetId, false, $hook['branch'] ?? null, $userId);
            }
        }

        $restart = 'none';
        $changed = $short !== (string) ($before['commit'] ?? '');
        if ($type === 'nodejs' && $changed) {
            try {
                $restart = NodeService::redeployAfterGitChange($target, $userId, true);
            } catch (RuntimeException $e) {
                self::record($type, $targetId, 'rollback', $branch, (string) ($before['commit'] ?? ''), $short, 'failed', $e->getMessage(), $userId);
                throw new RuntimeException("Kode sudah di commit {$short}, tapi " . $e->getMessage());
            }
        }
        self::record($type, $targetId, 'rollback', $branch, (string) ($before['commit'] ?? ''), $short,
            $type === 'nodejs' ? self::statusForRestart($restart) : 'success', $changed ? '' : 'Sudah di commit ini', $userId);
        ActivityLog::record($userId, $type === 'nodejs' ? 'nodejs.rollback' : 'website.rollback', "Rollback {$label}: " . ($before['commit'] ?? '?') . " -> {$short}");
        return ['commit' => $short, 'restart' => $restart];
    }

    // ------------------------------------------------------------------

    /** @return array{0:string,1:string,2:array} subcommand, nama folder, baris target */
    private static function gitTarget(string $type, int $targetId, string $action): array
    {
        self::assertType($type);
        if ($type === 'nodejs') {
            $app = NodeService::find($targetId) ?? throw new InvalidArgumentException('Aplikasi tidak ditemukan');
            return ["git-{$action}-nodeapp", (string) $app['app_name'], $app];
        }
        $site = NginxService::find($targetId) ?? throw new InvalidArgumentException('Website tidak ditemukan');
        return ["git-{$action}-website", NginxService::siteDirName($site), $site];
    }

    private static function status(string $type, int $targetId): array
    {
        return ($type === 'nodejs' ? NodeService::gitStatus($targetId) : NginxService::gitStatus($targetId)) ?? ['is_git' => false];
    }

    private static function assertType(string $type): void
    {
        if (!in_array($type, WebhookService::TARGETS, true)) {
            throw new InvalidArgumentException('Target deploy tidak dikenal');
        }
    }
}
