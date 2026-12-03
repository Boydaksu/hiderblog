<?php

declare(strict_types=1);

namespace Core\Backup;

use Core\BackupManager;
use Core\Cache;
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
    private const int MAX_UPLOAD_ENTRY_BYTES = 25 * 1024 * 1024;
    private const int MAX_TOTAL_EXTRACT_BYTES = 512 * 1024 * 1024;
    private const array ALLOWED_UPLOAD_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'avif', 'gif', 'pdf'];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly BackupManager $backups,
        private readonly MaintenanceMode $maintenance,
        private readonly Migrator $migrator,
        private readonly ?Cache $cache = null,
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
            $totalSize = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                if (!self::isSafeEntryName($name)) {
                    $errors[] = 'Güvensiz dosya yolu: ' . $name;
                    continue;
                }
                $entrySize = max(0, (int) ($stat['size'] ?? 0));
                $totalSize += $entrySize;
                if ($entrySize > self::MAX_ENTRY_BYTES || $totalSize > self::MAX_TOTAL_EXTRACT_BYTES) {
                    $errors[] = 'Dosya veya arşiv boyutu sınırı aşıyor: ' . $name;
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

            $sqlStream = $zip->getStream('database.sql');
            if ($sqlStream === false) {
                $errors[] = 'database.sql eksik.';
            } else {
                $sqlCtx = hash_init('sha256');
                $sqlBytes = 0;
                while (!feof($sqlStream)) {
                    $buf = fread($sqlStream, 65536);
                    if (!is_string($buf) || $buf === '') {
                        break;
                    }
                    $sqlBytes += strlen($buf);
                    if ($sqlBytes > self::MAX_ENTRY_BYTES) {
                        $errors[] = 'database.sql boyut sınırını aşıyor.';
                        break;
                    }
                    hash_update($sqlCtx, $buf);
                }
                fclose($sqlStream);
                if ($sqlBytes === 0) {
                    $errors[] = 'database.sql eksik.';
                } elseif (isset($manifest['database_sql_sha256']) && hash_final($sqlCtx) !== $manifest['database_sql_sha256']) {
                    $errors[] = 'database.sql checksum uyuşmuyor (arşiv bozulmuş ya da değiştirilmiş).';
                }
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
        [$dry] = $this->runDryCheck($zipPath);

        return $dry;
    }

    /**
     * @return array{0: array{ok: bool, errors: list<string>, warnings: list<string>, tables: int, rows: int}, 1: array{ok: bool, errors: list<string>, warnings: list<string>, manifest: array<string, mixed>, has_sqlite_snapshot: bool, upload_files: int}}
     */
    private function runDryCheck(string $zipPath): array
    {
        $v = $this->verify($zipPath);
        if (!$v['ok']) {
            return [['ok' => false, 'errors' => $v['errors'], 'warnings' => $v['warnings'], 'tables' => 0, 'rows' => 0], $v];
        }

        if ($this->db->driver !== DatabaseDriver::SQLITE) {
            $count = 0;
            $this->streamSqlStatements($zipPath, 'database.sql', true, static function () use (&$count): void {
                $count++;
            });
            $ok = $count > 0;

            return [['ok' => $ok, 'errors' => $ok ? [] : ['SQL dökümünde komut bulunamadı.'], 'warnings' => $v['warnings'], 'tables' => (int) ($v['manifest']['table_count'] ?? 0), 'rows' => (int) ($v['manifest']['row_count'] ?? 0)], $v];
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

            return [['ok' => $errors === [], 'errors' => $errors, 'warnings' => $v['warnings'], 'tables' => $tables, 'rows' => $rows], $v];
        } catch (Throwable $e) {
            return [['ok' => false, 'errors' => ['Deneme geri yüklemesi başarısız: ' . $e->getMessage()], 'warnings' => $v['warnings'], 'tables' => 0, 'rows' => 0], $v];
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
        [$dry, $v] = $this->runDryCheck($zipPath);
        if (!$dry['ok']) {
            return ['ok' => false, 'errors' => $dry['errors'], 'warnings' => $dry['warnings'], 'safety_backup' => null, 'uploads_restored' => 0, 'migrations_applied' => []];
        }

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
            $this->cache?->purgeAll();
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
        $pdo = $this->db->connect();
        try {
            $this->streamSqlStatements($zipPath, 'database.sql', true, static function (string $statement) use ($pdo): void {
                $pdo->exec($statement);
            });
        } finally {
            try {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            } catch (Throwable) {
                // Ignore if connection was lost during restore.
            }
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
        $totalBytes = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (!str_starts_with($name, 'uploads/') || str_ends_with($name, '/') || !self::isSafeEntryName($name)) {
                    continue;
                }
                $rel = substr($name, strlen('uploads/'));
                if ($rel === '' || self::hasDotSegment($rel)) {
                    continue;
                }
                $base = basename($rel);
                $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
                if (!in_array($ext, self::ALLOWED_UPLOAD_EXTENSIONS, true)) {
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
                $written = 0;
                $aborted = false;
                while (!feof($in)) {
                    $chunk = fread($in, 65536);
                    if (!is_string($chunk) || $chunk === '') {
                        break;
                    }
                    $len = strlen($chunk);
                    $written += $len;
                    $totalBytes += $len;
                    if ($written > self::MAX_UPLOAD_ENTRY_BYTES || $totalBytes > self::MAX_TOTAL_EXTRACT_BYTES) {
                        $aborted = true;
                        break;
                    }
                    fwrite($out, $chunk);
                }
                fclose($in);
                fclose($out);
                if ($aborted) {
                    @unlink($dest . '.part');
                    break;
                }
                if (@rename($dest . '.part', $dest)) {
                    $count++;
                }
            }
        } finally {
            $zip->close();
        }

        return $count;
    }

    private static function hasDotSegment(string $relPath): bool
    {
        foreach (explode('/', $relPath) as $seg) {
            if ($seg === '' || str_starts_with($seg, '.')) {
                return true;
            }
        }

        return false;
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
            $copied = 0;
            while (!feof($in)) {
                $buf = fread($in, 65536);
                if (!is_string($buf) || $buf === '') {
                    break;
                }
                $copied += strlen($buf);
                if ($copied > self::MAX_ENTRY_BYTES) {
                    fclose($in);
                    fclose($out);
                    $zip->close();
                    @unlink($dest);
                    throw new RuntimeException('database.sqlite boyut sınırını aşıyor.');
                }
                fwrite($out, $buf);
            }
            fclose($in);
            fclose($out);
            $zip->close();

            return;
        }

        $pdo = new PDO('sqlite:' . $dest, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->beginTransaction();
        $this->streamSqlStatements($zipPath, 'database.sql', false, static function (string $statement) use ($pdo): void {
            if (preg_match('/^PRAGMA\s+foreign_keys/i', $statement) === 1) {
                return;
            }
            $pdo->exec($statement);
        });
        $pdo->commit();
        $pdo = null;
    }

    /**
     * Streams SQL statements from a ZIP entry in bounded memory using the same quoting/escape rules as Database::splitSqlStatements().
     *
     * @param callable(string): void $onStatement
     */
    private function streamSqlStatements(string $zipPath, string $entry, bool $backslashEscapes, callable $onStatement): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Arşiv açılamadı.');
        }

        $stream = $zip->getStream($entry);
        if ($stream === false) {
            $zip->close();
            throw new RuntimeException($entry . ' okunamadı.');
        }

        $buffer = '';
        $carry = '';
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $bytesRead = 0;

        try {
            while (true) {
                $raw = fread($stream, 65536);
                $eof = feof($stream);
                $chunk = $carry . (is_string($raw) ? $raw : '');
                $carry = '';
                $bytesRead += is_string($raw) ? strlen($raw) : 0;
                if ($bytesRead > self::MAX_ENTRY_BYTES) {
                    throw new RuntimeException($entry . ' boyut sınırını aşıyor.');
                }

                if ($chunk === '') {
                    break;
                }

                $limit = strlen($chunk);
                if (!$eof && $limit > 1) {
                    $carry = $chunk[$limit - 1];
                    $limit--;
                }

                for ($i = 0; $i < $limit; $i++) {
                    $char = $chunk[$i];
                    $next = $i + 1 < strlen($chunk) ? $chunk[$i + 1] : '';

                    if ($inLineComment) {
                        if ($char === "\n") {
                            $inLineComment = false;
                            $buffer .= $char;
                        }
                        continue;
                    }

                    if ($inBlockComment) {
                        if ($char === '*' && $next === '/') {
                            $inBlockComment = false;
                            $i++;
                            if ($i === $limit) {
                                $carry = '';
                            }
                        }
                        continue;
                    }

                    if (!$inSingle && !$inDouble && !$inBacktick) {
                        if ($char === '-' && $next === '-') {
                            $inLineComment = true;
                            $i++;
                            if ($i === $limit) {
                                $carry = '';
                            }
                            continue;
                        }
                        if ($char === '/' && $next === '*') {
                            $inBlockComment = true;
                            $i++;
                            if ($i === $limit) {
                                $carry = '';
                            }
                            continue;
                        }
                    }

                    if ($backslashEscapes && ($inSingle || $inDouble) && $char === '\\' && $next !== '') {
                        $buffer .= $char . $next;
                        $i++;
                        if ($i === $limit) {
                            $carry = '';
                        }
                        continue;
                    }

                    if ($char === "'" && !$inDouble && !$inBacktick) {
                        if ($inSingle && $next === "'") {
                            $buffer .= "''";
                            $i++;
                            if ($i === $limit) {
                                $carry = '';
                            }
                            continue;
                        }
                        $inSingle = !$inSingle;
                        $buffer .= $char;
                        continue;
                    }

                    if ($char === '"' && !$inSingle && !$inBacktick) {
                        $inDouble = !$inDouble;
                        $buffer .= $char;
                        continue;
                    }

                    if ($char === '`' && !$inSingle && !$inDouble) {
                        $inBacktick = !$inBacktick;
                        $buffer .= $char;
                        continue;
                    }

                    if ($char === ';' && !$inSingle && !$inDouble && !$inBacktick) {
                        $trimmed = trim($buffer);
                        if ($trimmed !== '') {
                            $onStatement($trimmed);
                        }
                        $buffer = '';
                        continue;
                    }

                    $buffer .= $char;
                }

                if ($eof) {
                    break;
                }
            }

            $tail = trim($buffer);
            if ($tail !== '') {
                $onStatement($tail);
            }
        } finally {
            fclose($stream);
            $zip->close();
        }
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
