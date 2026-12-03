<?php

declare(strict_types=1);

namespace Core\Database;

use Core\Database;
use Core\Enums\DatabaseDriver;
use RuntimeException;
use Throwable;

/**
 * Versioned schema migrations with a ledger (`schema_migrations`).
 *
 * Migration files live next to the code in core/Database/migrations/ and are applied in
 * filename order. Supported forms for an id like "0003_add_jobs":
 *   - 0003_add_jobs.sql                  same SQL for every driver
 *   - 0003_add_jobs.sqlite.sql / .mysql.sql   driver-specific SQL (both must exist)
 *   - 0003_add_jobs.php                  returns fn(Database $db, Migrator $m): void
 *
 * Rules:
 *   - An applied migration's file must not change: its SHA-256 is stored and checked (drift = error).
 *   - SQLite runs each migration in a transaction. MySQL/MariaDB DDL commits implicitly, so a
 *     migration is first recorded as "running"; a crash leaves that row behind and further runs
 *     refuse until it is resolved (restore the backup taken before updating).
 *   - Databases created before the ledger existed are adopted: the baseline is recorded as
 *     applied without running, then later migrations bring the schema up to date.
 */
final class Migrator
{
    public const string LEDGER_TABLE = 'schema_migrations';
    public const string BASELINE_ID = '0001_baseline';

    private readonly string $dir;

    public function __construct(
        private readonly Database $db,
        ?string $migrationsDir = null,
        private readonly ?string $lockFile = null,
    ) {
        $this->dir = rtrim(str_replace('\\', '/', $migrationsDir ?? __DIR__ . '/migrations'), '/');
    }

    public function isSqlite(): bool
    {
        return $this->db->driver === DatabaseDriver::SQLITE;
    }

    /**
     * All known migrations in apply order.
     *
     * @return array<string, array{id: string, kind: string, path: string, checksum: string}>
     */
    public function available(): array
    {
        $driverSuffix = $this->isSqlite() ? 'sqlite' : 'mysql';
        $found = [];

        foreach (glob($this->dir . '/*') ?: [] as $path) {
            $base = basename($path);
            if (preg_match('/^(\d{4}_[a-z0-9_]+)\.(php|sql|sqlite\.sql|mysql\.sql)$/', $base, $m) !== 1) {
                continue;
            }
            [, $id, $ext] = $m;
            $found[$id][$ext] = $path;
        }

        ksort($found, SORT_STRING);
        $out = [];
        foreach ($found as $id => $variants) {
            if (isset($variants['php'])) {
                $kind = 'php';
                $path = $variants['php'];
            } elseif (isset($variants[$driverSuffix . '.sql'])) {
                $kind = 'sql';
                $path = $variants[$driverSuffix . '.sql'];
            } elseif (isset($variants['sql'])) {
                $kind = 'sql';
                $path = $variants['sql'];
            } else {
                throw new RuntimeException(sprintf('Migration "%s" has no file for the %s driver.', $id, $driverSuffix));
            }

            $out[$id] = [
                'id' => $id,
                'kind' => $kind,
                'path' => $path,
                'checksum' => hash_file('sha256', $path) ?: '',
            ];
        }

        return $out;
    }

    /**
     * Ledger rows keyed by id (empty when the ledger does not exist yet).
     *
     * @return array<string, array<string, mixed>>
     */
    public function ledger(): array
    {
        if (!$this->db->tableExists(self::LEDGER_TABLE)) {
            return [];
        }

        $rows = $this->db->fetchAll('SELECT * FROM ' . self::LEDGER_TABLE . ' ORDER BY id');
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['id']] = $row;
        }

        return $out;
    }

    /**
     * Read-only status: what is applied, what is pending, and anything that blocks migrating.
     *
     * @return array{driver: string, applied: list<string>, pending: list<string>, adopt_legacy: bool, problems: list<string>}
     */
    public function status(): array
    {
        $available = $this->available();
        $ledger = $this->ledger();
        $adopt = $ledger === [] && $this->db->tableExists('users');
        $problems = [];

        foreach ($ledger as $id => $row) {
            $status = (string) ($row['status'] ?? '');
            if ($status !== 'applied') {
                $problems[] = sprintf('Migration %s yarım kalmış (durum: %s). Güncelleme öncesi alınan yedekten geri dönün.', $id, $status);
                continue;
            }
            if (!isset($available[$id])) {
                $problems[] = sprintf('Migration %s veritabanında uygulanmış ama dosyası yok (kod daha eski bir sürüm olabilir).', $id);
                continue;
            }
            if ((string) ($row['checksum'] ?? '') !== $available[$id]['checksum'] && (string) ($row['checksum'] ?? '') !== 'adopted') {
                $problems[] = sprintf('Migration %s uygulandıktan sonra değiştirilmiş (checksum uyuşmuyor).', $id);
            }
        }

        $pending = [];
        foreach ($available as $id => $_) {
            if (isset($ledger[$id])) {
                continue;
            }
            if ($adopt && $id === self::BASELINE_ID) {
                continue;
            }
            $pending[] = $id;
        }

        return [
            'driver' => $this->isSqlite() ? 'sqlite' : 'mysql',
            'applied' => array_keys(array_filter($ledger, static fn(array $r): bool => ($r['status'] ?? '') === 'applied')),
            'pending' => $pending,
            'adopt_legacy' => $adopt,
            'problems' => $problems,
        ];
    }

    /**
     * Applies all pending migrations. With $dryRun only reports what would run.
     *
     * @return array{ok: bool, applied: list<string>, pending: list<string>, adopted: bool, error: ?string}
     */
    public function migrate(bool $dryRun = false): array
    {
        if (!$dryRun) {
            \Core\BackupManager::extendRuntime();
        }
        $lock = $this->acquireLock();

        try {
            $status = $this->status();
            if ($status['problems'] !== []) {
                return ['ok' => false, 'applied' => [], 'pending' => $status['pending'], 'adopted' => false, 'error' => implode(' ', $status['problems'])];
            }

            if ($dryRun) {
                return ['ok' => true, 'applied' => [], 'pending' => $status['pending'], 'adopted' => $status['adopt_legacy'], 'error' => null];
            }

            $this->ensureLedger();
            if ($status['adopt_legacy']) {
                $this->record(self::BASELINE_ID, 'adopted', 'applied');
            }

            $available = $this->available();
            $applied = [];
            foreach ($status['pending'] as $id) {
                try {
                    $this->apply($available[$id]);
                } catch (Throwable $e) {
                    return ['ok' => false, 'applied' => $applied, 'pending' => array_values(array_diff($status['pending'], $applied)), 'adopted' => $status['adopt_legacy'], 'error' => sprintf('%s: %s', $id, $e->getMessage())];
                }
                $applied[] = $id;
            }

            return ['ok' => true, 'applied' => $applied, 'pending' => [], 'adopted' => $status['adopt_legacy'], 'error' => null];
        } finally {
            $this->releaseLock($lock);
        }
    }

    public function tableExists(string $table): bool
    {
        $this->assertIdentifier($table);
        if ($this->isSqlite()) {
            return $this->db->fetchColumn(
                "SELECT 1 FROM sqlite_master WHERE type IN ('table', 'view') AND name = ? LIMIT 1",
                [$table],
            ) !== false;
        }

        return $this->db->fetchColumn(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
            [$table],
        ) !== false;
    }

    public function columnExists(string $table, string $column): bool
    {
        $this->assertIdentifier($table);
        if ($this->isSqlite()) {
            foreach ($this->db->fetchAll('PRAGMA table_info(' . $table . ')') as $col) {
                if ((string) $col['name'] === $column) {
                    return true;
                }
            }

            return false;
        }

        return $this->db->fetchColumn(
            'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1',
            [$table, $column],
        ) !== false;
    }

    public function indexExists(string $table, string $index): bool
    {
        $this->assertIdentifier($table);
        if ($this->isSqlite()) {
            return $this->db->fetchColumn(
                "SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ? LIMIT 1",
                [$table, $index],
            ) !== false;
        }

        return $this->db->fetchColumn(
            'SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
            [$table, $index],
        ) !== false;
    }

    /**
     * @param array{id: string, kind: string, path: string, checksum: string} $migration
     */
    private function apply(array $migration): void
    {
        $run = function () use ($migration): void {
            if ($migration['kind'] === 'php') {
                $fn = require $migration['path'];
                if (!is_callable($fn)) {
                    throw new RuntimeException('PHP migration must return a callable.');
                }
                $fn($this->db, $this);

                return;
            }

            $sql = (string) file_get_contents($migration['path']);
            foreach (Database::splitSqlStatements($sql) as $statement) {
                if (trim($statement) !== '') {
                    $this->db->pdo->exec($statement);
                }
            }
        };

        if ($this->isSqlite()) {
            $this->db->transaction(function () use ($run, $migration): void {
                $run();
                $this->record($migration['id'], $migration['checksum'], 'applied');
            });

            return;
        }

        // MySQL/MariaDB: DDL is not transactional. Mark as running first so a crash is visible.
        $this->record($migration['id'], $migration['checksum'], 'running');
        try {
            $run();
        } catch (Throwable $e) {
            $this->db->execute(
                'UPDATE ' . self::LEDGER_TABLE . ' SET status = ?, error = ? WHERE id = ?',
                ['failed', mb_substr($e->getMessage(), 0, 1000), $migration['id']],
            );
            throw $e;
        }
        $this->db->execute(
            'UPDATE ' . self::LEDGER_TABLE . ' SET status = ?, finished_at = ? WHERE id = ?',
            ['applied', gmdate('Y-m-d H:i:s'), $migration['id']],
        );
    }

    private function ensureLedger(): void
    {
        if ($this->db->tableExists(self::LEDGER_TABLE)) {
            return;
        }

        $this->db->execute(
            'CREATE TABLE ' . self::LEDGER_TABLE . ' (
                id VARCHAR(191) NOT NULL PRIMARY KEY,
                checksum VARCHAR(64) NOT NULL,
                status VARCHAR(16) NOT NULL,
                started_at DATETIME NOT NULL,
                finished_at DATETIME NULL,
                error TEXT NULL
            )' . ($this->isSqlite() ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'),
        );
    }

    private function record(string $id, string $checksum, string $status): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert(self::LEDGER_TABLE, [
            'id' => $id,
            'checksum' => $checksum,
            'status' => $status,
            'started_at' => $now,
            'finished_at' => $status === 'applied' ? $now : null,
        ]);
    }

    /**
     * @return resource|null
     */
    private function acquireLock(): mixed
    {
        if ($this->lockFile === null) {
            return null;
        }

        @mkdir(dirname($this->lockFile), 0775, true);
        $fp = @fopen($this->lockFile, 'c');
        if ($fp === false) {
            throw new RuntimeException('Migration kilit dosyası açılamadı: ' . $this->lockFile);
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            throw new RuntimeException('Başka bir migration işlemi zaten çalışıyor.');
        }

        return $fp;
    }

    /**
     * @param resource|null $lock
     */
    private function releaseLock(mixed $lock): void
    {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function assertIdentifier(string $name): void
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name) !== 1) {
            throw new RuntimeException(sprintf('Invalid identifier: "%s".', $name));
        }
    }
}
