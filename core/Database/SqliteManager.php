<?php

declare(strict_types=1);

namespace Core\Database;

use Core\Config;
use Core\Database;
use Core\Enums\DatabaseDriver;
use PDO;
use RuntimeException;

/**
 * SQLite Zero-Configuration & WAL Maintenance Engine (`v3.0 Faz 8.1`).
 *
 * Provides:
 *  - Live PRAGMA diagnostics (journal_mode, synchronous, busy_timeout, cache_size, temp_store, foreign_keys)
 *  - File & WAL/SHM sidecar sizing + page fragmentation metrics
 *  - Safe WAL checkpointing (`PASSIVE`, `FULL`, `RESTART`, `TRUNCATE`)
 *  - `VACUUM` + `PRAGMA optimize` compaction and query-planner refresh
 *  - `PRAGMA integrity_check` / `quick_check` verification
 *  - Transactional single-file snapshot export via `VACUUM INTO`
 */
final class SqliteManager
{
    private const array CHECKPOINT_MODES = ['PASSIVE', 'FULL', 'RESTART', 'TRUNCATE'];

    public bool $isSqlite {
        get => $this->db->driver === DatabaseDriver::SQLITE;
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {}

    /**
     * Resolves the active database file path (or `:memory:`).
     */
    public function databasePath(): string
    {
        if (!$this->isSqlite) {
            return '';
        }

        $configured = $this->db->sqlitePath;
        if ($configured === ':memory:') {
            return ':memory:';
        }

        if (str_starts_with($configured, 'file:')) {
            $rows = $this->db->fetchAll('PRAGMA database_list');
            foreach ($rows as $row) {
                if ((string) ($row['name'] ?? '') === 'main' && is_string($row['file'] ?? null) && $row['file'] !== '') {
                    return $row['file'];
                }
            }
        }

        return $configured;
    }

    /**
     * Returns paths for the main `.sqlite` database and its WAL/SHM sidecar files.
     *
     * @return array{db: string, wal: string, shm: string}
     */
    public function sidecarPaths(): array
    {
        $path = $this->databasePath();
        if ($path === '' || $path === ':memory:') {
            return ['db' => $path, 'wal' => '', 'shm' => ''];
        }

        return [
            'db' => $path,
            'wal' => $path . '-wal',
            'shm' => $path . '-shm',
        ];
    }

    /**
     * Collects live SQLite PRAGMA configuration, storage sizing, fragmentation, and writability diagnostics.
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        if (!$this->isSqlite) {
            return [
                'is_sqlite' => false,
                'driver' => $this->db->driver->value,
                'server_version' => $this->db->serverVersion(),
                'query_count' => $this->db->queryCount,
                'total_query_time_ms' => $this->db->totalQueryTimeMs,
            ];
        }

        $path = $this->databasePath();
        $isMemory = $path === ':memory:';
        $paths = $this->sidecarPaths();

        $journalMode = strtolower((string) ($this->readPragma('journal_mode') ?? 'unknown'));
        $syncInt = (int) ($this->readPragma('synchronous') ?? 0);
        $synchronous = match ($syncInt) {
            0 => 'OFF',
            1 => 'NORMAL',
            2 => 'FULL',
            3 => 'EXTRA',
            default => (string) $syncInt,
        };
        $busyTimeout = (int) ($this->readPragma('busy_timeout') ?? 0);
        $cacheSize = (int) ($this->readPragma('cache_size') ?? 0);
        $tempStoreInt = (int) ($this->readPragma('temp_store') ?? 0);
        $tempStore = match ($tempStoreInt) {
            0 => 'DEFAULT',
            1 => 'FILE',
            2 => 'MEMORY',
            default => (string) $tempStoreInt,
        };
        $foreignKeys = ((int) ($this->readPragma('foreign_keys') ?? 0)) === 1;
        $walAutoCheckpoint = (int) ($this->readPragma('wal_autocheckpoint') ?? 0);
        $pageSize = (int) ($this->readPragma('page_size') ?? 0);
        $pageCount = (int) ($this->readPragma('page_count') ?? 0);
        $freelistCount = (int) ($this->readPragma('freelist_count') ?? 0);

        $fragmentationPercent = $pageCount > 0
            ? round(($freelistCount / $pageCount) * 100, 2)
            : 0.0;

        clearstatcache(true);
        $dbBytes = !$isMemory && $paths['db'] !== '' && is_file($paths['db']) ? (int) filesize($paths['db']) : 0;
        $walBytes = !$isMemory && $paths['wal'] !== '' && is_file($paths['wal']) ? (int) filesize($paths['wal']) : 0;
        $shmBytes = !$isMemory && $paths['shm'] !== '' && is_file($paths['shm']) ? (int) filesize($paths['shm']) : 0;
        $totalBytes = $dbBytes + $walBytes + $shmBytes;

        $dir = !$isMemory && $path !== '' ? dirname($path) : '';
        $dirWritable = !$isMemory && $dir !== '' && is_dir($dir) && is_writable($dir);
        $fileWritable = !$isMemory && $path !== '' && (is_file($path) ? is_writable($path) : $dirWritable);

        $tableCount = (int) $this->db->fetchColumn(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
        );

        return [
            'is_sqlite' => true,
            'driver' => 'sqlite',
            'sqlite_version' => $this->db->serverVersion(),
            'path' => $path,
            'relative_path' => $this->toRelativePath($path),
            'is_memory' => $isMemory,
            'journal_mode' => $journalMode,
            'is_wal' => $journalMode === 'wal',
            'synchronous' => $synchronous,
            'busy_timeout' => $busyTimeout,
            'cache_size' => $cacheSize,
            'cache_size_human' => $cacheSize < 0
                ? number_format(abs($cacheSize) / 1024, 1) . ' MB'
                : $cacheSize . ' sayfa',
            'temp_store' => $tempStore,
            'foreign_keys' => $foreignKeys,
            'wal_autocheckpoint' => $walAutoCheckpoint,
            'page_size' => $pageSize,
            'page_count' => $pageCount,
            'freelist_count' => $freelistCount,
            'fragmentation_percent' => $fragmentationPercent,
            'db_size_bytes' => $dbBytes,
            'wal_size_bytes' => $walBytes,
            'shm_size_bytes' => $shmBytes,
            'total_size_bytes' => $totalBytes,
            'db_size_human' => self::formatBytes($dbBytes),
            'wal_size_human' => self::formatBytes($walBytes),
            'shm_size_human' => self::formatBytes($shmBytes),
            'total_size_human' => self::formatBytes($totalBytes),
            'directory_writable' => $dirWritable,
            'file_writable' => $fileWritable,
            'table_count' => $tableCount,
            'query_count' => $this->db->queryCount,
            'total_query_time_ms' => $this->db->totalQueryTimeMs,
            'configured_options' => $this->db->sqliteOptions(),
        ];
    }

    /**
     * Ensures WAL mode and performance PRAGMAs are active on the SQLite connection.
     *
     * @return array{ok: bool, journal_mode: string, synchronous: string}
     */
    public function ensureWalMode(): array
    {
        $this->assertSqlite();
        $this->db->applySqlitePragmas();

        $journal = strtolower((string) ($this->readPragma('journal_mode') ?? 'unknown'));
        $syncInt = (int) ($this->readPragma('synchronous') ?? 0);
        $sync = match ($syncInt) {
            0 => 'OFF',
            1 => 'NORMAL',
            2 => 'FULL',
            3 => 'EXTRA',
            default => (string) $syncInt,
        };

        return [
            'ok' => $this->databasePath() === ':memory:' || $journal === 'wal',
            'journal_mode' => $journal,
            'synchronous' => $sync,
        ];
    }

    /**
     * Runs `PRAGMA wal_checkpoint(<mode>)` to flush WAL frames into the main database file.
     *
     * @return array{
     *     ok: bool,
     *     mode: string,
     *     busy: int,
     *     log_frames: int,
     *     checkpointed_frames: int,
     *     wal_size_before: int,
     *     wal_size_after: int
     * }
     */
    public function checkpoint(string $mode = 'TRUNCATE'): array
    {
        $this->assertSqlite();

        $normalized = strtoupper(trim($mode));
        if (!in_array($normalized, self::CHECKPOINT_MODES, true)) {
            $normalized = 'TRUNCATE';
        }

        $paths = $this->sidecarPaths();
        clearstatcache(true);
        $walBefore = $paths['wal'] !== '' && is_file($paths['wal']) ? (int) filesize($paths['wal']) : 0;

        $row = $this->db->fetchOne('PRAGMA wal_checkpoint(' . $normalized . ')');

        clearstatcache(true);
        $walAfter = $paths['wal'] !== '' && is_file($paths['wal']) ? (int) filesize($paths['wal']) : 0;

        $busy = (int) ($row['busy'] ?? 0);
        $logFrames = (int) ($row['log'] ?? 0);
        $checkpointedFrames = (int) ($row['checkpointed'] ?? 0);

        return [
            'ok' => $busy === 0,
            'mode' => $normalized,
            'busy' => $busy,
            'log_frames' => $logFrames,
            'checkpointed_frames' => $checkpointedFrames,
            'wal_size_before' => $walBefore,
            'wal_size_after' => $walAfter,
        ];
    }

    /**
     * Compacts the SQLite file via WAL checkpoint + `VACUUM` + `PRAGMA optimize`.
     *
     * @return array{
     *     ok: bool,
     *     size_before: int,
     *     size_after: int,
     *     reclaimed_bytes: int,
     *     duration_ms: float
     * }
     */
    public function vacuum(): array
    {
        $this->assertSqlite();

        if ($this->db->inTransaction) {
            throw new RuntimeException('VACUUM işlemi aktif bir veritabanı işlemi (transaction) içindeyken çalıştırılamaz.');
        }

        $startNs = hrtime(true);
        $paths = $this->sidecarPaths();

        $this->checkpoint('TRUNCATE');

        clearstatcache(true);
        $sizeBefore = $paths['db'] !== '' && is_file($paths['db']) ? (int) filesize($paths['db']) : 0;

        $pdo = $this->db->connect();
        $pdo->exec('VACUUM');
        $pdo->exec('PRAGMA optimize');

        clearstatcache(true);
        $sizeAfter = $paths['db'] !== '' && is_file($paths['db']) ? (int) filesize($paths['db']) : 0;
        $durationMs = round((hrtime(true) - $startNs) / 1_000_000, 2);

        return [
            'ok' => true,
            'size_before' => $sizeBefore,
            'size_after' => $sizeAfter,
            'reclaimed_bytes' => max(0, $sizeBefore - $sizeAfter),
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * Refreshes SQLite query planner statistics via `PRAGMA optimize` (and optionally `ANALYZE`).
     *
     * @return array{ok: bool, analyzed: bool, duration_ms: float}
     */
    public function optimize(bool $analyze = false): array
    {
        $this->assertSqlite();

        $startNs = hrtime(true);
        $pdo = $this->db->connect();
        if ($analyze) {
            $pdo->exec('ANALYZE');
        }
        $pdo->exec('PRAGMA optimize');

        return [
            'ok' => true,
            'analyzed' => $analyze,
            'duration_ms' => round((hrtime(true) - $startNs) / 1_000_000, 2),
        ];
    }

    /**
     * Runs `PRAGMA quick_check` or full `PRAGMA integrity_check`.
     *
     * @return array{ok: bool, mode: string, messages: list<string>}
     */
    public function integrityCheck(bool $full = false): array
    {
        $this->assertSqlite();

        $mode = $full ? 'integrity_check' : 'quick_check';
        $rows = $this->db->fetchAll('PRAGMA ' . $mode);

        $messages = [];
        foreach ($rows as $row) {
            $val = reset($row);
            if (is_scalar($val)) {
                $messages[] = (string) $val;
            }
        }

        $ok = count($messages) === 1 && strtolower(trim($messages[0])) === 'ok';

        return [
            'ok' => $ok,
            'mode' => $mode,
            'messages' => $messages,
        ];
    }

    /**
     * Creates a transactionally consistent, self-contained single-file SQLite snapshot using `VACUUM INTO`.
     *
     * @return array{ok: bool, path: string, size_bytes: int}
     */
    public function createConsistentSnapshot(string $targetPath): array
    {
        $this->assertSqlite();

        if ($this->db->inTransaction) {
            throw new RuntimeException('Snapshot oluşturma işlemi aktif bir veritabanı işlemi içindeyken çalıştırılamaz.');
        }

        $cleanTarget = str_replace('\\', '/', trim($targetPath));
        if ($cleanTarget === '' || str_contains($cleanTarget, "\0")) {
            throw new RuntimeException('Geçersiz snapshot hedef dosya yolu.');
        }

        $dir = dirname($cleanTarget);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Snapshot dizini oluşturulamadı: %s', $dir));
        }

        if (is_file($cleanTarget)) {
            @unlink($cleanTarget);
        }

        $pdo = $this->db->connect();
        $quotedPath = $pdo->quote($cleanTarget);
        $pdo->exec('VACUUM INTO ' . $quotedPath);

        clearstatcache(true, $cleanTarget);
        if (!is_file($cleanTarget)) {
            throw new RuntimeException('SQLite snapshot dosyası oluşturulamadı.');
        }

        return [
            'ok' => true,
            'path' => $cleanTarget,
            'size_bytes' => (int) filesize($cleanTarget),
        ];
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }

        return number_format($bytes / (1024 * 1024), 2) . ' MB';
    }

    private function readPragma(string $name): mixed
    {
        $row = $this->db->fetchOne('PRAGMA ' . $name);
        if ($row === null || $row === []) {
            return null;
        }

        return reset($row);
    }

    private function assertSqlite(): void
    {
        if (!$this->isSqlite) {
            throw new RuntimeException('Bu işlem yalnızca SQLite 3 sürücüsü aktifken kullanılabilir.');
        }
    }

    private function toRelativePath(string $path): string
    {
        if ($path === ':memory:' || $path === '') {
            return $path;
        }

        $base = rtrim(str_replace('\\', '/', $this->config->basePath), '/') . '/';
        $norm = str_replace('\\', '/', $path);

        return str_starts_with($norm, $base) ? substr($norm, strlen($base)) : $norm;
    }
}
