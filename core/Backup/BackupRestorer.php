<?php

declare(strict_types=1);

namespace Core\Backup;

use Core\BackupManager;
use Core\Config;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\DatabaseDriver;
use Core\MaintenanceMode;
use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Verifies and restores backup archives produced by BackupManager.
 *
 * verify()  – archive structure, manifest, checksums, path safety, driver match, key fingerprint.
 * dryRun()  – verify + load the database into a scratch copy and run integrity checks (SQLite).
 * restore() – maintenance on → safety backup of the current site → replace database (SQLite: atomic
 *             file swap; MySQL: replay dump) → optional uploads → migrations → maintenance restored.
 *
 * Uploads are only added or overwritten, never deleted, so files newer than the backup survive.
 */
final class BackupRestorer
{
    private const int MAX_ENTRY_BYTES = 512 * 1024 * 1024;
    private const array BLOCKED_UPLOAD_EXTENSIONS = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phps', 'cgi', 'pl', 'py', 'sh', 'htaccess', 'ini'];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly BackupManager $backups,
        private readonly MaintenanceMode $maintenance,
        private readonly Migrator $migrator,
    ) {}

    /**
     * @return array{ok: bool, errors: list<string>, warnings: list<string>, manifest: array<string, mixed>, has_sqlite_snapshot: bool, upload_files: int}
     */
    public function verify(string $zipPath): array
    {
        $errors = [];
        $warnings = [];
        $manifest = [];
        $hasSnapshot = false;
        $uploadFiles = 0;

        $zip = new ZipArchive();
        if (!is_file($zipPath) || $zip->open($zipPath) !== true) {
            return ['ok' => false, 'errors' => ['Arşiv açılamadı ya da bozuk.'], 'warnings' => [], 'manifest' => [], 'has_sqlite_snapshot' => false, 'upload_files' => 0];
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                if (!self::isSafeEntryName($name)) {
                    $errors[] = 'Güvensiz dosya yolu: ' . $name;
                    continue;
                }
                if ((int) ($stat['size'] ?? 0) > self::MAX_ENTRY_BYTES) {
                    $errors[] = 'Dosya çok büyük: ' . $name;
                }
                if (str_starts_with($name, 'uploads/') && !str_ends_with($name, '/')) {
                    $uploadFiles++;
                } elseif (!in_array($name, ['database.sql', 'database.sqlite', 'manifest.json'], true) && !str_ends_with($name, '/')) {
                    $warnings[] = 'Bilinmeyen dosya yok sayılacak: ' . $name;
                }
            }

            $rawManifest = $zip->getFromName('manifest.json');
            $manifest = is_string($rawManifest) ? (json_decode($rawManifest, true) ?: []) : [];
            if ($manifest === []) {
                $errors[] = 'manifest.json eksik ya da okunamıyor.';
            }

            $sql = $zip->getFromName('database.sql');
            if (!is_string($sql) || $sql === '') {
                $errors[] = 'database.sql eksik.';
            } elseif (isset($manifest['database_sql_sha256']) && hash('sha256', $sql) !== $manifest['database_sql_sha256']) {
                $errors[] = 'database.sql checksum uyuşmuyor (arşiv bozulmuş ya da değiştirilmiş).';
            }

            $hasSnapshot = $zip->locateName('database.sqlite') !== false;
            if ($hasSnapshot && !empty($manifest['database_sqlite_sha256'])) {
                $stream = $zip->getStream('database.sqlite');
                $ctx = hash_init('sha256');
                if ($stream !== false) {
                    hash_update_stream($ctx, $stream);
                    fclose($stream);
                }
                if ($stream === false || hash_final($ctx) !== $manifest['database_sqlite_sha256']) {
                    $errors[] = 'database.sqlite checksum uyuşmuyor.';
                }
            }
        } finally {
            $zip->close();
        }

        $backupDriver = (string) ($manifest['db_driver'] ?? '');
        if ($backupDriver !== '' && $backupDriver !== $this->db->driver->value) {
            $errors[] = sprintf('Yedek %s sürücüsüyle alınmış, bu site %s kullanıyor. Sürücüler arası geri yükleme desteklenmiyor.', $backupDriver, $this->db->driver->value);
        }

        $fp = (string) ($manifest['key_fingerprint'] ?? '');
        if ($fp !== '' && $fp !== BackupManager::keyFingerprint($this->config)) {
            $warnings[] = 'Yedek farklı bir uygulama anahtarıyla (security.app_key) alınmış. İçerik geri gelir ama 2FA sırları ve şifreli ayarlar çözülemez; mümkünse eski config.php içindeki app_key değerini kullanın.';
        }

        $available = array_keys($this->migrator->available());
        $backupSchema = $manifest['schema_version'] ?? null;
        if (is_string($backupSchema) && !in_array($backupSchema, $available, true)) {
            $errors[] = sprintf('Yedek daha yeni bir şemadan (%s) geliyor; önce kodu güncelleyin.', $backupSchema);
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'warnings' => $warnings, 'manifest' => $manifest, 'has_sqlite_snapshot' => $hasSnapshot, 'upload_files' => $uploadFiles];
    }

    /**
     * Verifies the archive and loads its database into a throwaway copy (SQLite) to prove it restores.
     *
     * @return array{ok: bool, errors: list<string>, warnings: list<string>, tables: int, rows: int}
     */
    public function dryRun(string $zipPath): array
    {
        $v = $this->verify($zipPath);
        if (!$v['ok']) {
            return ['ok' => false, 'errors' => $v['errors'], 'warnings' => $v['warnings'], 'tables' => 0, 'rows' => 0];
        }

        if ($this->db->driver !== DatabaseDriver::SQLITE) {
            $statements = Database::splitSqlStatements($this->readEntry($zipPath, 'database.sql'), backslashEscapes: true);
            $ok = $statements !== [];

            return ['ok' => $ok, 'errors' => $ok ? [] : ['SQL dökümünde komut bulunamadı.'], 'warnings' => $v['warnings'], 'tables' => (int) ($v['manifest']['table_count'] ?? 0), 'rows' => (int) ($v['manifest']['row_count'] ?? 0)];
        }

        $scratch = $this->scratchPath('dryrun');
        try {
            $this->buildSqliteFile($zipPath, $v['has_sqlite_snapshot'], $scratch);
            [$tables, $rows] = $this->inspectSqlite($scratch);
            $errors = [];
            $expectedRows = (int) ($v['manifest']['row_count'] ?? -1);
            if ($expectedRows >= 0 && $rows !== $expectedRows) {
                $errors[] = sprintf('Satır sayısı uyuşmuyor: manifest %d, geri yüklenen %d.', $expectedRows, $rows);
            }

            return ['ok' => $errors === [], 'errors' => $errors, 'warnings' => $v['warnings'], 'tables' => $tables, 'rows' => $rows];
        } catch (Throwable $e) {
            return ['ok' => false, 'errors' => ['Deneme geri yüklemesi başarısız: ' . $e->getMessage()], 'warnings' => $v['warnings'], 'tables' => 0, 'rows' => 0];
        } finally {
            self::removeSqliteFiles($scratch);
        }
    }

    /**
     * @return array{ok: bool, errors: list<string>, warnings: list<string>, safety_backup: ?string, uploads_restored: int, migrations_applied: list<string>}
     */
    public function restore(string $zipPath, bool $withUploads = true): array
    {
        BackupManager::extendRuntime();
        $dry = $this->dryRun($zipPath);
        if (!$dry['ok']) {
            return ['ok' => false, 'errors' => $dry['errors'], 'warnings' => $dry['warnings'], 'safety_backup' => null, 'uploads_restored' => 0, 'migrations_applied' => []];
        }
        $v = $this->verify($zipPath);

        $wasInMaintenance = $this->maintenance->isEnabled;
        if (!$wasInMaintenance) {
            $this->maintenance->setEnabled(true);
        }

        $safety = null;
        try {
            try {
                $safety = $this->backups->createBackup(includeUploads: $withUploads)->filename;
            } catch (Throwable $e) {
                return ['ok' => false, 'errors' => ['Geri yükleme öncesi güvenlik yedeği alınamadı, işlem yapılmadı: ' . $e->getMessage()], 'warnings' => $v['warnings'], 'safety_backup' => null, 'uploads_restored' => 0, 'migrations_applied' => []];
            }

            try {
                if ($this->db->driver === DatabaseDriver::SQLITE) {
                    $this->restoreSqlite($zipPath, $v['has_sqlite_snapshot']);
                } else {
                    $this->restoreMysql($zipPath);
                }
            } catch (Throwable $e) {
                return ['ok' => false, 'errors' => ['Veritabanı geri yüklenemedi: ' . $e->getMessage() . ' Güvenlik yedeği: ' . $safety], 'warnings' => $v['warnings'], 'safety_backup' => $safety, 'uploads_restored' => 0, 'migrations_applied' => []];
            }

            $uploads = $withUploads ? $this->restoreUploads($zipPath) : 0;

            // The restored database may be older than the code: bring it up to date.
            $migration = $this->migrator->migrate();
            $errors = $migration['ok'] ? [] : ['Geri yükleme tamam, ancak şema güncellemesi başarısız: ' . (string) $migration['error']];

            return ['ok' => $migration['ok'], 'errors' => $errors, 'warnings' => $v['warnings'], 'safety_backup' => $safety, 'uploads_restored' => $uploads, 'migrations_applied' => $migration['applied']];
        } finally {
            // The maintenance flag lives in the (now replaced) database: set it to the pre-restore state.
            $this->maintenance->resetCache();
            if ($this->maintenance->isEnabled !== $wasInMaintenance) {
                $this->maintenance->setEnabled($wasInMaintenance);
            }
        }
    }

    public static function isSafeEntryName(string $name): bool
    {
        if ($name === '' || str_contains($name, '\\') || str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('/^[a-zA-Z]:/', $name) === 1) {
            return false;
        }
        foreach (explode('/', $name) as $seg) {
            if ($seg === '..' || $seg === '.') {
                return false;
            }
        }

        return true;
    }

    private function restoreSqlite(string $zipPath, bool $hasSnapshot): void
    {
        $target = $this->db->sqlitePath;
        if ($target === '' || $target === ':memory:') {
            throw new RuntimeException('SQLite dosya yolu bulunamadı.');
        }

        // Build and check the new database next to the live one, then swap atomically.
        $incoming = $target . '.restore-' . bin2hex(random_bytes(4));
        try {
            $this->buildSqliteFile($zipPath, $hasSnapshot, $incoming);
            $this->inspectSqlite($incoming);

            $this->db->disconnect();
            foreach (['-wal', '-shm'] as $suffix) {
                if (is_file($target . $suffix)) {
                    @unlink($target . $suffix);
                }
            }
            if (!@rename($incoming, $target)) {
                throw new RuntimeException('Yeni veritabanı dosyası yerine taşınamadı.');
            }
        } finally {
            self::removeSqliteFiles($incoming);
            $this->db->reconnect();
        }
    }

    private function restoreMysql(string $zipPath): void
    {
        $sql = $this->readEntry($zipPath, 'database.sql');
        $pdo = $this->db->connect();
        foreach (Database::splitSqlStatements($sql, backslashEscapes: true) as $statement) {
            $pdo->exec($statement);
        }
    }

    private function restoreUploads(string $zipPath): int
    {
        $uploadsDir = $this->backups->uploadsDir;
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return 0;
        }

        $count = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (!str_starts_with($name, 'uploads/') || str_ends_with($name, '/') || !self::isSafeEntryName($name)) {
                    continue;
                }
                $rel = substr($name, strlen('uploads/'));
                $base = basename($rel);
                $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
                if ($rel === '' || str_starts_with($base, '.') || in_array($ext, self::BLOCKED_UPLOAD_EXTENSIONS, true)) {
                    continue;
                }
                $dest = $uploadsDir . '/' . $rel;
                if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0755, true) && !is_dir(dirname($dest))) {
                    continue;
                }
                $in = $zip->getStream($name);
                if ($in === false) {
                    continue;
                }
                $out = @fopen($dest . '.part', 'wb');
                if ($out === false) {
                    fclose($in);
                    continue;
                }
                stream_copy_to_stream($in, $out);
                fclose($in);
                fclose($out);
                if (@rename($dest . '.part', $dest)) {
                    $count++;
                }
            }
        } finally {
            $zip->close();
        }

        return $count;
    }

    private function buildSqliteFile(string $zipPath, bool $useSnapshot, string $dest): void
    {
        self::removeSqliteFiles($dest);
        if ($useSnapshot) {
            $zip = new ZipArchive();
            if ($zip->open($zipPath) !== true) {
                throw new RuntimeException('Arşiv açılamadı.');
            }
            $in = $zip->getStream('database.sqlite');
            $out = fopen($dest, 'wb');
            if ($in === false || $out === false) {
                $zip->close();
                throw new RuntimeException('database.sqlite okunamadı.');
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            $zip->close();

            return;
        }

        $pdo = new PDO('sqlite:' . $dest, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        foreach (Database::splitSqlStatements($this->readEntry($zipPath, 'database.sql'), backslashEscapes: false) as $statement) {
            if (preg_match('/^PRAGMA\s+foreign_keys/i', $statement) === 1) {
                continue;
            }
            $pdo->exec($statement);
        }
        $pdo->commit();
        $pdo = null;
    }

    /**
     * @return array{0: int, 1: int} table count, total row count
     */
    private function inspectSqlite(string $path): array
    {
        $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $check = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
        if ($check !== 'ok') {
            throw new RuntimeException('integrity_check: ' . $check);
        }
        $fk = $pdo->query('PRAGMA foreign_key_check')->fetchAll();
        if ($fk !== []) {
            throw new RuntimeException('foreign_key_check: ' . count($fk) . ' ihlal');
        }
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('users', $tables, true) || !in_array('posts', $tables, true)) {
            throw new RuntimeException('Beklenen tablolar (users, posts) yok.');
        }
        $rows = 0;
        foreach ($tables as $t) {
            $rows += (int) $pdo->query('SELECT COUNT(*) FROM "' . str_replace('"', '""', (string) $t) . '"')->fetchColumn();
        }
        $pdo = null;

        return [count($tables), $rows];
    }

    private function readEntry(string $zipPath, string $entry): string
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Arşiv açılamadı.');
        }
        $data = $zip->getFromName($entry);
        $zip->close();
        if (!is_string($data)) {
            throw new RuntimeException($entry . ' okunamadı.');
        }

        return $data;
    }

    private function scratchPath(string $label): string
    {
        $dir = $this->backups->backupsDir;
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        return $dir . '/.' . $label . '-' . bin2hex(random_bytes(6)) . '.sqlite';
    }

    private static function removeSqliteFiles(string $path): void
    {
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($path . $suffix)) {
                @unlink($path . $suffix);
            }
        }
    }
}
