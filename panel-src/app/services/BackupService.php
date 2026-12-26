<?php
declare(strict_types=1);

final class BackupService
{
    private static function backupRoot(): string
    {
        return rtrim(Config::get('BACKUP_PATH', '/opt/server-panel/storage/backups'), '/');
    }

    /** @return array<int,array<string,mixed>> */
    public static function listBackups(): array
    {
        return Database::app()->query('SELECT * FROM backups ORDER BY created_at DESC')->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::app()->prepare('SELECT * FROM backups WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public static function backupDatabase(string $dbName, ?int $userId): array
    {
        if (!Validator::dbName($dbName)) {
            throw new InvalidArgumentException('Nama database tidak valid');
        }

        $filename = sprintf('db-%s-%s.sql', $dbName, date('Ymd-His'));
        $path = self::backupRoot() . '/' . $filename;

        $id = self::recordStart('database', $dbName, $path, $userId);

        $result = db_dump($dbName, $path);
        self::finalize($id, $result['ok'], $path);

        if (!$result['ok']) {
            throw new RuntimeException('Backup database gagal: ' . $result['output']);
        }

        ActivityLog::record($userId, 'backup.database', "Backup database dibuat: {$dbName}");
        return self::find($id);
    }

    public static function backupWebsite(string $domain, ?int $userId): array
    {
        if (!Validator::domain($domain)) {
            throw new InvalidArgumentException('Domain tidak valid');
        }

        $filename = sprintf('website-%s-%s.tar.gz', $domain, date('Ymd-His'));
        $path = self::backupRoot() . '/' . $filename;

        $id = self::recordStart('website', $domain, $path, $userId);
        $result = Executor::run('backup-tar-website', [$domain, $path], null, 3600);
        self::finalize($id, $result['ok'], $path);

        if (!$result['ok']) {
            throw new RuntimeException('Backup website gagal: ' . $result['output']);
        }

        ActivityLog::record($userId, 'backup.website', "Backup website dibuat: {$domain}");
        return self::find($id);
    }

    public static function backupNodeApp(string $appName, ?int $userId): array
    {
        if (!Validator::appName($appName)) {
            throw new InvalidArgumentException('Nama aplikasi tidak valid');
        }

        $filename = sprintf('nodeapp-%s-%s.tar.gz', $appName, date('Ymd-His'));
        $path = self::backupRoot() . '/' . $filename;

        $id = self::recordStart('nodejs', $appName, $path, $userId);
        $result = Executor::run('backup-tar-nodeapp', [$appName, $path], null, 3600);
        self::finalize($id, $result['ok'], $path);

        if (!$result['ok']) {
            throw new RuntimeException('Backup aplikasi Node.js gagal: ' . $result['output']);
        }

        ActivityLog::record($userId, 'backup.nodejs', "Backup aplikasi Node.js dibuat: {$appName}");
        return self::find($id);
    }

    public static function restore(int $backupId, ?int $userId): void
    {
        $backup = self::find($backupId);
        if ($backup === null) {
            throw new InvalidArgumentException('Backup tidak ditemukan');
        }
        // Backups moved to the cloud are fetched back first (and removed
        // again afterwards when the "hapus salinan lokal" policy is on).
        $fetched = self::ensureLocal($backup);
        try {
            self::restoreFromLocal($backup);
        } finally {
            if ($fetched) {
                self::dropFetchedCopy($backup);
            }
        }

        ActivityLog::record($userId, 'backup.restore', "Restore dari backup #{$backupId} ({$backup['type']}: {$backup['target_name']})");
    }

    private static function restoreFromLocal(array $backup): void
    {
        // Safety net: snapshot current state before overwriting it.
        $result = match ($backup['type']) {
            'database' => (function () use ($backup) {
                self::backupDatabase($backup['target_name'], null);
                return db_restore($backup['target_name'], $backup['file_path']);
            })(),
            'website' => (function () use ($backup) {
                self::backupWebsite($backup['target_name'], null);
                return Executor::run('restore-tar-website', [$backup['file_path'], $backup['target_name']], null, 3600);
            })(),
            'nodejs' => (function () use ($backup) {
                self::backupNodeApp($backup['target_name'], null);
                return Executor::run('restore-tar-nodeapp', [$backup['file_path'], $backup['target_name']], null, 3600);
            })(),
            default => throw new InvalidArgumentException('Tipe backup tidak dikenal'),
        };

        if (!$result['ok']) {
            throw new RuntimeException('Restore gagal: ' . $result['output']);
        }
    }

    /** HTML badges: where the backup file currently is (Lokal / S3 / GDrive). */
    public static function locationBadges(array $b): string
    {
        if ($b['status'] !== 'completed') {
            return '';
        }
        $out = [];
        if (self::hasLocalCopy($b)) {
            $out[] = '<span class="badge text-bg-secondary" title="Ada di server">Lokal</span>';
        }
        if (!empty($b['cloud_uploaded'])) {
            $out[] = '<span class="badge text-bg-info" title="S3 - ' . e((string) $b['cloud_uploaded_at']) . '">S3</span>';
        }
        if (!empty($b['cloud_uploaded_gdrive'])) {
            $out[] = '<span class="badge text-bg-info" title="Google Drive - ' . e((string) $b['cloud_uploaded_gdrive_at']) . '">GDrive</span>';
        }
        return $out === [] ? '<span class="badge text-bg-danger" title="File tidak ada di server maupun di cloud">Hilang</span>' : implode(' ', $out);
    }

    public static function hasLocalCopy(array $backup): bool
    {
        return is_file((string) $backup['file_path'])
            && Validator::absolutePathWithin((string) $backup['file_path'], self::backupRoot());
    }

    /**
     * Makes sure the backup file is on local disk; downloads it from the
     * cloud when it only lives there. Returns true when it had to be fetched.
     */
    public static function ensureLocal(array $backup): bool
    {
        if (!Validator::absolutePathWithin((string) $backup['file_path'], self::backupRoot())) {
            throw new RuntimeException('Path file backup tidak valid');
        }
        if (is_file($backup['file_path'])) {
            return false;
        }
        if (!CloudBackupService::isInCloud($backup)) {
            throw new RuntimeException('File backup tidak ada di server maupun di Cloud Storage');
        }
        CloudBackupService::fetchToLocal($backup);
        clearstatcache(true, $backup['file_path']);
        if (!is_file($backup['file_path'])) {
            throw new RuntimeException('File backup gagal diambil dari Cloud Storage');
        }
        return true;
    }

    /** A copy fetched from the cloud for one restore/download is removed again. */
    private static function dropFetchedCopy(array $backup): void
    {
        if (CloudBackupService::deleteLocalEnabled() && self::hasLocalCopy($backup)) {
            @unlink($backup['file_path']);
        }
    }

    /** Streams the backup to the browser (fetching it from the cloud if needed) and exits. */
    public static function streamDownload(int $backupId, ?int $userId): never
    {
        $backup = self::find($backupId);
        if ($backup === null) {
            throw new RuntimeException('Backup tidak ditemukan');
        }
        $fetched = self::ensureLocal($backup);
        $path = (string) $backup['file_path'];
        ActivityLog::record($userId, 'backup.download', 'Download backup: ' . basename($path) . ($fetched ? ' (dari cloud)' : ''));
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        ignore_user_abort(true);
        readfile($path);
        if ($fetched) {
            self::dropFetchedCopy($backup);
        }
        exit;
    }

    public static function delete(int $backupId, ?int $userId): void
    {
        $backup = self::find($backupId);
        if ($backup === null) {
            return;
        }
        // Cloud copies first: if that fails the row stays, so it can be
        // retried instead of leaving an object nobody can see anymore.
        CloudBackupService::deleteFromCloud($backup);
        if (is_file($backup['file_path']) && Validator::absolutePathWithin($backup['file_path'], self::backupRoot())) {
            @unlink($backup['file_path']);
        }
        Database::app()->prepare('DELETE FROM backups WHERE id = :id')->execute(['id' => $backupId]);
        ActivityLog::record($userId, 'backup.delete', "Backup dihapus: {$backup['target_name']} ({$backup['type']})");
    }

    private static function recordStart(string $type, string $target, string $path, ?int $userId): int
    {
        $stmt = Database::app()->prepare(
            'INSERT INTO backups (type, target_name, file_path, status, created_by) VALUES (:t, :n, :p, "running", :uid)'
        );
        $stmt->execute(['t' => $type, 'n' => $target, 'p' => $path, 'uid' => $userId]);
        return (int) Database::app()->lastInsertId();
    }

    private static function finalize(int $id, bool $success, string $path): void
    {
        $size = ($success && is_file($path)) ? filesize($path) : 0;
        $stmt = Database::app()->prepare(
            'UPDATE backups SET status = :s, size_bytes = :sz WHERE id = :id'
        );
        $stmt->execute(['s' => $success ? 'completed' : 'failed', 'sz' => $size ?: 0, 'id' => $id]);

        // Single choke point for every backup path (manual button clicks
        // AND scheduled runs via backup_scheduler_runner.php both call
        // backupDatabase()/backupWebsite()/backupNodeApp(), which all end
        // up here) - cloud upload is a no-op when nothing's configured
        // (CloudBackupService::isConfigured()), and never throws back into
        // the caller on failure, since the local copy already succeeded
        // regardless of whether the off-site mirror did.
        if ($success) {
            CloudBackupService::uploadIfConfigured($id);
        }
    }
}
