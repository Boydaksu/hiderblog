<?php

declare(strict_types=1);

namespace Core;

use Core\Backup\BackupInfo;
use Core\Enums\DatabaseDriver;
use Core\Enums\HttpStatus;
use Core\Security\SecretVault;
use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Zero-dependency One-Click Backup Engine (.sql pure-PDO dump + public/uploads/ -> .zip).
 *
 * Shared-hosting friendly:
 *  - Never invokes exec() or mysqldump
 *  - Generates full portable SQL dumps for both MySQL 8+/MariaDB 10.6+ and SQLite 3 via pure PDO
 *  - Packages database.sql + manifest.json + uploads/ into a single protected archive in storage/backups/
 */
final class BackupManager
{
    private const string FILENAME_PATTERN = '/^hiderblog-backup-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\.zip(?:\.hbenc)?$/';

    public private(set) string $backupsDir;

    public private(set) string $uploadsDir;

    private readonly SecretVault $vault;

    public bool $isZipSupported {
        get => extension_loaded('zip') && class_exists(ZipArchive::class);
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?SecretVault $vault = null,
    ) {
        $this->backupsDir = rtrim(
            str_replace('\\', '/', $config->string('paths.backups', $config->basePath . '/storage/backups')),
            '/',
        );
        $this->uploadsDir = rtrim(
            str_replace('\\', '/', $config->string('paths.uploads', $config->basePath . '/public/uploads')),
            '/',
        );
        $this->vault = $vault ?? new SecretVault($this->config);
    }

    /**
     * Portable SQL dump as one string (small sites, tests). Backups stream it to a file instead.
     *
     * @return array{sql: string, table_count: int, row_count: int}
     */
    public function dumpDatabaseSql(): array
    {
        $lines = [];
        $stats = $this->writeDatabaseSql(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        return ['sql' => implode("\n", $lines)] + $stats;
    }

    /**
     * Streams the SQL dump to $path.
     *
     * @return array{table_count: int, row_count: int, sha256: string}
     */
    public function dumpDatabaseSqlToFile(string $path): array
    {
        $fp = @fopen($path, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Veritabanı dökümü için geçici dosya açılamadı.');
        }
        $hash = hash_init('sha256');
        $first = true;
        try {
            $stats = $this->writeDatabaseSql(static function (string $line) use ($fp, $hash, &$first): void {
                $chunk = ($first ? '' : "\n") . $line;
                $first = false;
                hash_update($hash, $chunk);
                if (fwrite($fp, $chunk) === false) {
                    throw new RuntimeException('Veritabanı dökümü yazılamadı (disk dolu olabilir).');
                }
            });
        } finally {
            fclose($fp);
        }

        return $stats + ['sha256' => hash_final($hash)];
    }

    /**
     * Writes the dump line by line through $emit; rows are never collected in memory.
     *
     * @param callable(string): void $emit
     * @return array{table_count: int, row_count: int}
     */
    private function writeDatabaseSql(callable $emit): array
    {
        $pdo = $this->db->connect();
        $driver = $this->db->driver;

        if ($driver === DatabaseDriver::SQLITE && !$this->db->inTransaction) {
            $pdo->exec('PRAGMA wal_checkpoint(PASSIVE)');
        }

        foreach ([
            '-- ============================================================================',
            '-- HiderBlog Pure-PDO Database Backup',
            '-- Engine Version: ' . App::VERSION,
            '-- Driver: ' . $driver->value . ' (' . $this->db->serverVersion() . ')',
            '-- Generated At (UTC): ' . gmdate('c'),
            '-- ============================================================================',
            '',
        ] as $headerLine) {
            $emit($headerLine);
        }

        $emit($driver === DatabaseDriver::MYSQL
            ? 'SET FOREIGN_KEY_CHECKS = 0;'
            : 'PRAGMA foreign_keys = OFF;');
        $emit('');

        $tables = $this->listTables();
        $totalRows = 0;

        foreach ($tables as $table) {
            $quotedTable = $this->db->quoteIdentifier($table);
            $createSql = $this->fetchCreateTableSql($table);

            $emit('-- ----------------------------------------------------------------------------');
            $emit('-- Table: ' . $table);
            $emit('-- ----------------------------------------------------------------------------');
            $emit('DROP TABLE IF EXISTS ' . $quotedTable . ';');
            if ($createSql !== '') {
                $emit(rtrim($createSql, ';') . ';');
            }
            $emit('');

            // MySQL buffers a whole result set in PHP memory by default; read big tables row by row.
            $unbuffered = $driver === DatabaseDriver::MYSQL;
            if ($unbuffered) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            }
            try {
                $stmt = $pdo->query('SELECT * FROM ' . $quotedTable);
            } catch (\Throwable $e) {
                if ($unbuffered) {
                    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                }
                throw $e;
            }
            if ($stmt === false) {
                if ($unbuffered) {
                    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                }
                continue;
            }

            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (!is_array($row) || $row === []) {
                    continue;
                }
                $cols = [];
                $vals = [];
                foreach ($row as $col => $val) {
                    $cols[] = $this->db->quoteIdentifier((string) $col);
                    $vals[] = $this->formatSqlLiteral($pdo, $val);
                }
                $emit(sprintf(
                    'INSERT INTO %s (%s) VALUES (%s);',
                    $quotedTable,
                    implode(', ', $cols),
                    implode(', ', $vals),
                ));
                $totalRows++;
            }
            if ($unbuffered) {
                $stmt->closeCursor();
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            }

            $emit('');
        }

        if ($driver === DatabaseDriver::SQLITE) {
            // DROP TABLE removes indexes/triggers, so recreate them after the data.
            $objects = $this->db->fetchAll(
                "SELECT sql FROM sqlite_master WHERE type IN ('index', 'trigger') AND sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY type, name",
            );
            if ($objects !== []) {
                $emit('-- Indexes & triggers');
                foreach ($objects as $obj) {
                    $emit(rtrim((string) $obj['sql'], ';') . ';');
                }
                $emit('');
            }
        }

        $emit($driver === DatabaseDriver::MYSQL
            ? 'SET FOREIGN_KEY_CHECKS = 1;'
            : 'PRAGMA foreign_keys = ON;');
        $emit('');

        return [
            'table_count' => count($tables),
            'row_count' => $totalRows,
        ];
    }

    /**
     * Builds a single .zip archive containing database.sql, manifest.json, and optionally public/uploads/.
     */
    /**
     * Backups, restores and migrations must not be cut off halfway by max_execution_time or by the
     * admin closing the tab: a half-written archive is useless and a half-applied migration on
     * MariaDB (no transactional DDL) blocks the next update. Best effort; some hosts disable both.
     */
    public static function extendRuntime(): void
    {
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
    }

    public function createBackup(bool $includeUploads = true): BackupInfo
    {
        if (!$this->isZipSupported) {
            throw new RuntimeException('Tek tık .zip yedekleme için PHP zip (ZipArchive) eklentisi gereklidir.');
        }

        if (!is_dir($this->backupsDir) && !@mkdir($this->backupsDir, 0750, true) && !is_dir($this->backupsDir)) {
            throw new RuntimeException('Yedekleme dizini (storage/backups) oluşturulamadı.');
        }

        self::extendRuntime();
        $createdAt = gmdate('c');
        $filename = sprintf('hiderblog-backup-%s-%s.zip', gmdate('Ymd-His'), substr(bin2hex(random_bytes(4)), 0, 6));
        $targetPath = $this->backupsDir . '/' . $filename;
        $tmpPath = $targetPath . '.tmp';

        $zip = new ZipArchive();
        $openResult = $zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($openResult !== true) {
            throw new RuntimeException(sprintf('ZIP arşivi oluşturulamadı (hata kodu: %d).', (int) $openResult));
        }

        $uploadFilesCount = 0;
        $snapshotPath = null;
        $dumpPath = $this->backupsDir . '/.dump-' . bin2hex(random_bytes(6)) . '.sql';

        try {
            $dump = $this->dumpDatabaseSqlToFile($dumpPath);
            $zip->addFile($dumpPath, 'database.sql');

            // SQLite: also ship a byte-exact, consistent copy of the database (restore uses this first).
            $snapshotSha = null;
            if ($this->db->driver === DatabaseDriver::SQLITE) {
                $snapshotPath = $this->backupsDir . '/.snapshot-' . bin2hex(random_bytes(6)) . '.sqlite';
                $this->db->execute('VACUUM INTO ' . $this->db->pdo->quote($snapshotPath));
                $snapshotSha = hash_file('sha256', $snapshotPath) ?: null;
                $zip->addFile($snapshotPath, 'database.sqlite');
            }

            if ($includeUploads && is_dir($this->uploadsDir)) {
                $uploadsReal = realpath($this->uploadsDir);
                if ($uploadsReal !== false) {
                    $it = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($uploadsReal, FilesystemIterator::SKIP_DOTS),
                    );
                    foreach ($it as $file) {
                        if (!$file->isFile()) {
                            continue;
                        }
                        $base = $file->getFilename();
                        if (str_starts_with($base, '.')) {
                            continue;
                        }
                        $abs = $file->getPathname();
                        $rel = ltrim(str_replace('\\', '/', substr($abs, strlen($uploadsReal))), '/');
                        if ($rel !== '' && $zip->addFile($abs, 'uploads/' . $rel)) {
                            $uploadFilesCount++;
                        }
                    }
                }
            }

            $manifest = [
                'format' => 2,
                'engine' => $this->config->appName,
                'version' => App::VERSION,
                'schema_version' => $this->latestSchemaVersion(),
                'key_fingerprint' => self::keyFingerprint($this->config),
                'database_sqlite_sha256' => $snapshotSha,
                'php_version' => PHP_VERSION,
                'db_driver' => $this->db->driver->value,
                'table_count' => $dump['table_count'],
                'row_count' => $dump['row_count'],
                'upload_files_count' => $uploadFilesCount,
                'database_sql_sha256' => $dump['sha256'],
                'created_at' => $createdAt,
            ];
            $zip->addFromString(
                'manifest.json',
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            );

            if (!$zip->close()) {
                throw new RuntimeException('ZIP arşivi kapatılırken hata oluştu.');
            }
        } catch (\Throwable $e) {
            @$zip->close();
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
            throw $e;
        } finally {
            // ZipArchive reads added files on close(), so temporary files go only after it.
            if ($snapshotPath !== null && is_file($snapshotPath)) {
                @unlink($snapshotPath);
            }
            if (is_file($dumpPath)) {
                @unlink($dumpPath);
            }
        }

        @chmod($tmpPath, 0640);
        if (!@rename($tmpPath, $targetPath)) {
            @unlink($tmpPath);
            throw new RuntimeException('Yedek arşivi hedef dizine taşınamadı.');
        }

        $info = new BackupInfo(
            filename: $filename,
            path: $targetPath,
            sizeBytes: (int) filesize($targetPath),
            createdAt: $createdAt,
            tableCount: $dump['table_count'],
            uploadFilesCount: $uploadFilesCount,
        );

        Event::dispatch('backup.created', $info);

        return $info;
    }

    /**
     * Creates an AEAD-encrypted backup envelope (.hbenc) protected by SecretVault.
     *
     * @return array{encrypted_path: string, bytes: int, source_info: BackupInfo}
     */
    public function createEncryptedBackup(bool $includeUploads = true): array
    {
        $info = $this->createBackup($includeUploads);
        $encPath = $info->path . '.hbenc';
        $tmpEnc = $encPath . '.tmp.' . bin2hex(random_bytes(4));

        try {
            $this->vault->encryptFile($info->path, $tmpEnc, 'backup_archive');
        } catch (\Throwable $e) {
            @unlink($tmpEnc);
            @unlink($info->path);
            throw new RuntimeException('Şifreli yedek dosyası yazılamadı: ' . $e->getMessage(), 0, $e);
        }
        @chmod($tmpEnc, 0600);
        if (!@rename($tmpEnc, $encPath)) {
            @unlink($tmpEnc);
            throw new RuntimeException('Şifreli yedek dosyası taşınamadı.');
        }

        // Remove unencrypted zip artifact once AEAD envelope succeeds
        @unlink($info->path);

        return [
            'encrypted_path' => $encPath,
            'bytes' => (int) filesize($encPath),
            'source_info' => $info,
        ];
    }

    public function decryptBackupArchive(string $encryptedPath, string $outputZipPath): bool
    {
        try {
            $this->vault->decryptFile($encryptedPath, $outputZipPath, 'backup_archive');
        } catch (\Throwable) {
            return false;
        }

        return is_file($outputZipPath);
    }

    /**
     * Lists existing backup archives in storage/backups/ ordered newest first.
     *
     * @return list<BackupInfo>
     */
    public function list(): array
    {
        if (!is_dir($this->backupsDir)) {
            return [];
        }

        $files = array_merge(
            glob($this->backupsDir . '/hiderblog-backup-*.zip') ?: [],
            glob($this->backupsDir . '/hiderblog-backup-*.zip.hbenc') ?: [],
        );
        rsort($files);

        $items = [];
        foreach ($files as $abs) {
            $name = basename($abs);
            if (preg_match(self::FILENAME_PATTERN, $name) !== 1 || !is_file($abs)) {
                continue;
            }

            $isEncrypted = str_ends_with($name, '.hbenc');
            $meta = $isEncrypted ? [] : $this->readManifestFromZip($abs);
            $items[] = new BackupInfo(
                filename: $name,
                path: $abs,
                sizeBytes: (int) filesize($abs),
                createdAt: is_string($meta['created_at'] ?? null)
                    ? $meta['created_at']
                    : gmdate('c', (int) filemtime($abs)),
                tableCount: (int) ($meta['table_count'] ?? 0),
                uploadFilesCount: (int) ($meta['upload_files_count'] ?? 0),
                encrypted: $isEncrypted,
            );
        }

        return $items;
    }

    /** Unix time of the newest backup file, or null when there is none (no archive is opened). */
    public function latestBackupTime(): ?int
    {
        $latest = null;
        foreach (glob($this->backupsDir . '/hiderblog-backup-*.zip*') ?: [] as $abs) {
            if (preg_match(self::FILENAME_PATTERN, basename($abs)) === 1 && is_file($abs)) {
                $latest = max($latest ?? 0, (int) filemtime($abs));
            }
        }

        return $latest;
    }

    /**
     * Resolves a backup filename safely inside storage/backups/, rejecting any traversal attempt.
     */
    public function resolveBackupPath(string $filename): ?string
    {
        if (preg_match(self::FILENAME_PATTERN, $filename) !== 1) {
            return null;
        }

        $baseReal = realpath($this->backupsDir);
        if ($baseReal === false) {
            return null;
        }

        $candidate = realpath($baseReal . '/' . $filename);
        if (
            $candidate === false
            || !str_starts_with($candidate, $baseReal . DIRECTORY_SEPARATOR)
            || !is_file($candidate)
        ) {
            return null;
        }

        return $candidate;
    }

    /**
     * Builds a streaming authenticated download Response for a validated .zip or .zip.hbenc backup file.
     */
    public function buildDownloadResponse(string $filename): ?Response
    {
        $path = $this->resolveBackupPath($filename);
        if ($path === null) {
            return null;
        }

        $contentType = str_ends_with($filename, '.hbenc')
            ? 'application/octet-stream'
            : 'application/zip';

        return Response::file($path, $contentType, $filename)->withNoCache();
    }

    /**
     * Applies backup retention policy: keeps the newest $keepCount archives and
     * optionally prunes older ones exceeding $maxAgeDays.
     *
     * @return array{deleted: list<string>, kept: int}
     */
    public function pruneOldBackups(int $keepCount = 7, int $maxAgeDays = 0, ?int $now = null): array
    {
        $items = $this->list();
        $keepCount = max(1, $keepCount);
        $maxAgeSeconds = $maxAgeDays > 0 ? $maxAgeDays * 86400 : 0;
        $ts = $now ?? time();

        $deleted = [];
        $kept = 0;

        foreach ($items as $idx => $item) {
            $overCount = $idx >= $keepCount;
            $mtime = @filemtime($item->path) ?: $ts;
            $overAge = $maxAgeSeconds > 0 && ($ts - $mtime) > $maxAgeSeconds;

            if ($overCount || ($maxAgeSeconds > 0 && $idx >= 1 && $overAge)) {
                if (@unlink($item->path)) {
                    $deleted[] = $item->filename;
                    Event::dispatch('backup.deleted', $item->filename);
                    continue;
                }
            }
            $kept++;
        }

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * @return array{enabled: bool, interval: int, include_uploads: bool, encrypt: bool, retention_count: int, retention_days: int}
     */
    public function scheduleSettings(): array
    {
        $defaults = [
            'backup_schedule_enabled' => '0',
            'backup_schedule_interval' => '86400',
            'backup_schedule_uploads' => '1',
            'backup_schedule_encrypt' => '0',
            'backup_retention_count' => '7',
            'backup_retention_days' => '30',
        ];
        $rows = [];
        try {
            $fetched = $this->db->fetchAll(
                "SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'backup_%'"
            );
            foreach ($fetched as $r) {
                $rows[(string) $r['setting_key']] = (string) ($r['setting_value'] ?? '');
            }
        } catch (\Throwable) {
            // Fresh DB before install
        }
        $cfg = array_merge($defaults, $rows);

        return [
            'enabled' => $cfg['backup_schedule_enabled'] === '1',
            'interval' => max(3600, min(2_592_000, (int) $cfg['backup_schedule_interval'])),
            'include_uploads' => $cfg['backup_schedule_uploads'] !== '0',
            'encrypt' => $cfg['backup_schedule_encrypt'] === '1',
            'retention_count' => max(1, min(100, (int) $cfg['backup_retention_count'])),
            'retention_days' => max(0, min(3650, (int) $cfg['backup_retention_days'])),
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveScheduleSettings(array $input): void
    {
        $interval = max(3600, min(2_592_000, (int) ($input['backup_schedule_interval'] ?? 86400)));
        $keepCount = max(1, min(100, (int) ($input['backup_retention_count'] ?? 7)));
        $keepDays = max(0, min(3650, (int) ($input['backup_retention_days'] ?? 30)));

        $pairs = [
            'backup_schedule_enabled' => !empty($input['backup_schedule_enabled']) ? '1' : '0',
            'backup_schedule_interval' => (string) $interval,
            'backup_schedule_uploads' => !empty($input['backup_schedule_uploads']) ? '1' : '0',
            'backup_schedule_encrypt' => !empty($input['backup_schedule_encrypt']) ? '1' : '0',
            'backup_retention_count' => (string) $keepCount,
            'backup_retention_days' => (string) $keepDays,
        ];

        foreach ($pairs as $k => $v) {
            $this->db->table('settings')->upsert(
                ['setting_key' => $k, 'setting_value' => $v, 'autoload' => 0],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }
    }

    public function delete(string $filename): bool
    {
        $path = $this->resolveBackupPath($filename);
        if ($path === null) {
            return false;
        }

        $ok = @unlink($path);
        if ($ok) {
            Event::dispatch('backup.deleted', $filename);
        }

        return $ok;
    }

    /**
     * Stores an archive brought from elsewhere (e.g. another server) under a standard backup name.
     * The file is not trusted: callers must run BackupRestorer::verify() before using it.
     */
    public function importArchive(string $sourcePath, bool $isHttpUpload = true): string
    {
        if (!is_dir($this->backupsDir) && !@mkdir($this->backupsDir, 0750, true) && !is_dir($this->backupsDir)) {
            throw new RuntimeException('Yedekleme dizini (storage/backups) oluşturulamadı.');
        }
        $zip = new ZipArchive();
        if ($zip->open($sourcePath) !== true) {
            throw new RuntimeException('Yüklenen dosya geçerli bir ZIP arşivi değil.');
        }
        $zip->close();

        $filename = sprintf('hiderblog-backup-%s-%s.zip', gmdate('Ymd-His'), substr(bin2hex(random_bytes(4)), 0, 6));
        $target = $this->backupsDir . '/' . $filename;
        $moved = $isHttpUpload ? @move_uploaded_file($sourcePath, $target) : @copy($sourcePath, $target);
        if (!$moved) {
            throw new RuntimeException('Arşiv yedek dizinine taşınamadı.');
        }
        @chmod($target, 0640);

        return $filename;
    }

    /**
     * Short, non-reversible fingerprint of the app key that encrypted secrets in the database
     * (2FA secrets, stored credentials). Restoring into a site with a different key keeps the data
     * but those secrets can no longer be decrypted.
     */
    public static function keyFingerprint(Config $config): string
    {
        $key = $config->string('security.app_key', '');

        return $key === '' ? '' : substr(hash('sha256', 'hiderblog-key-fingerprint|' . $key), 0, 16);
    }

    private function latestSchemaVersion(): ?string
    {
        if (!$this->db->tableExists('schema_migrations')) {
            return null;
        }
        $id = $this->db->fetchColumn("SELECT id FROM schema_migrations WHERE status = 'applied' ORDER BY id DESC LIMIT 1");

        return is_string($id) ? $id : null;
    }

    /**
     * @return list<string>
     */
    private function listTables(): array
    {
        if ($this->db->driver === DatabaseDriver::SQLITE) {
            $rows = $this->db->fetchAll(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name ASC",
            );
            return array_values(array_map(static fn(array $r): string => (string) $r['name'], $rows));
        }

        $stmt = $this->db->query('SHOW TABLES');
        $tables = [];
        while (($col = $stmt->fetchColumn(0)) !== false) {
            if (is_string($col) && $col !== '') {
                $tables[] = $col;
            }
        }
        sort($tables);

        return $tables;
    }

    private function fetchCreateTableSql(string $table): string
    {
        if ($this->db->driver === DatabaseDriver::SQLITE) {
            $sql = $this->db->fetchColumn(
                "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1",
                [$table],
            );
            return is_string($sql) ? $sql : '';
        }

        $row = $this->db->fetchOne('SHOW CREATE TABLE ' . $this->db->quoteIdentifier($table));
        if ($row === null) {
            return '';
        }

        foreach ($row as $k => $v) {
            if (stripos((string) $k, 'create table') !== false && is_string($v)) {
                return $v;
            }
        }

        return '';
    }

    private function formatSqlLiteral(PDO $pdo, mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return $pdo->quote((string) $value);
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifestFromZip(string $zipPath): array
    {
        if (!$this->isZipSupported) {
            return [];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return [];
        }

        $raw = $zip->getFromName('manifest.json');
        $zip->close();

        if (!is_string($raw)) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
