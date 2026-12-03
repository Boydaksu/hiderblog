<?php

declare(strict_types=1);

namespace Core;

use Core\Database\QueryBuilder;
use Core\Enums\DatabaseDriver;
use Core\Support\TurkishFold;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency PDO Database wrapper supporting MySQL 8+/MariaDB 10.6+ and SQLite 3 (WAL),
 * named connection pooling, strict prepared statements, nested savepoint transactions,
 * and portable DDL schema execution.
 */
final class Database
{
    /** @var array<string, self> */
    private static array $pool = [];

    /** @var array<string, array<string, mixed>> */
    private static array $poolConfigs = [];

    public private(set) DatabaseDriver $driver;

    public private(set) int $transactionDepth = 0;

    public private(set) int $queryCount = 0;

    public private(set) float $totalQueryTimeMs = 0.0;

    /** @var list<array{sql: string, params: array<int|string, mixed>, time_ms: float}> */
    public private(set) array $queryLog = [];

    public bool $isConnected {
        get => $this->connection !== null;
    }

    public bool $inTransaction {
        get => $this->transactionDepth > 0;
    }

    public PDO $pdo {
        get => $this->connect();
    }

    public string $sqlitePath {
        get => (string) ($this->config['sqlite_path'] ?? ':memory:');
    }

    private ?PDO $connection = null;

    /** @var array<string, mixed> */
    private array $config;

    private bool $logQueries;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config, bool $logQueries = false)
    {
        $driverName = is_string($config['driver'] ?? null) ? $config['driver'] : 'mysql';
        $this->driver = DatabaseDriver::fromString($driverName);
        $this->config = $config;
        $this->logQueries = $logQueries;
    }

    /**
     * Instantiates a Database instance directly from Core\Config.
     */
    public static function fromConfig(Config $config, string $poolName = 'default'): self
    {
        /** @var array<string, mixed> $dbConfig */
        $dbConfig = $config->array('db', []);
        $instance = new self($dbConfig, $config->isDebug);

        self::$poolConfigs[$poolName] = $dbConfig;
        self::$pool[$poolName] = $instance;

        return $instance;
    }

    /**
     * Registers a named connection configuration in the connection pool without connecting yet.
     *
     * @param array<string, mixed> $config
     */
    public static function addConnection(string $name, array $config, bool $logQueries = false): void
    {
        self::$poolConfigs[$name] = $config;
        self::$pool[$name] = new self($config, $logQueries);
    }

    /**
     * Retrieves a pooled Database connection by name.
     */
    public static function connection(string $name = 'default'): self
    {
        if (isset(self::$pool[$name])) {
            return self::$pool[$name];
        }

        if (isset(self::$poolConfigs[$name])) {
            self::$pool[$name] = new self(self::$poolConfigs[$name]);
            return self::$pool[$name];
        }

        throw new RuntimeException(sprintf('Database connection "%s" is not configured in the pool.', $name));
    }

    public static function hasConnection(string $name): bool
    {
        return isset(self::$pool[$name]) || isset(self::$poolConfigs[$name]);
    }

    /**
     * Closes and removes one or all pooled connections.
     */
    public static function closePool(?string $name = null): void
    {
        if ($name !== null) {
            if (isset(self::$pool[$name])) {
                self::$pool[$name]->disconnect();
                unset(self::$pool[$name]);
            }
            unset(self::$poolConfigs[$name]);
            return;
        }

        foreach (self::$pool as $conn) {
            $conn->disconnect();
        }

        self::$pool = [];
        self::$poolConfigs = [];
    }

    /**
     * Establishes the PDO connection lazily and returns it.
     */
    public function connect(): PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        $extension = $this->driver->pdoExtension();
        if (!extension_loaded('pdo') || !extension_loaded($extension)) {
            throw new RuntimeException(sprintf('Required PHP extension "%s" is not loaded.', $extension));
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];

        $this->connection = match ($this->driver) {
            DatabaseDriver::MYSQL => $this->connectMysql($options),
            DatabaseDriver::SQLITE => $this->connectSqlite($options),
        };

        return $this->connection;
    }

    /**
     * Closes the active PDO connection and resets transaction depth.
     */
    public function disconnect(): void
    {
        $this->connection = null;
        $this->transactionDepth = 0;
    }

    /**
     * Re-establishes the PDO connection cleanly.
     */
    public function reconnect(): PDO
    {
        $this->disconnect();

        return $this->connect();
    }

    /**
     * Verifies database connectivity with a lightweight SELECT 1 probe.
     */
    public function ping(): bool
    {
        try {
            return $this->fetchColumn('SELECT 1') !== false;
        } catch (Throwable) {
            return false;
        }
    }

    public function serverVersion(): string
    {
        $version = $this->connect()->getAttribute(PDO::ATTR_SERVER_VERSION);

        return is_scalar($version) ? (string) $version : 'unknown';
    }

    public function quoteIdentifier(string $identifier): string
    {
        return $this->driver->quoteIdentifier($identifier);
    }

    /**
     * Starts a fluent QueryBuilder for the given table.
     */
    public function table(string $table, ?string $alias = null): QueryBuilder
    {
        return new QueryBuilder($this, $table, $alias);
    }

    /**
     * Prepares and executes a parameterized SQL query using strict typed PDO bindings.
     *
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $pdo = $this->connect();
        $start = hrtime(true);

        $statement = $pdo->prepare($sql);
        $this->bindParameters($statement, $params);
        $statement->execute();

        $elapsedMs = round((hrtime(true) - $start) / 1_000_000, 3);
        $this->queryCount++;
        $this->totalQueryTimeMs = round($this->totalQueryTimeMs + $elapsedMs, 3);

        if ($this->logQueries) {
            $this->queryLog[] = [
                'sql' => $sql,
                'params' => $params,
                'time_ms' => $elapsedMs,
            ];
        }

        return $statement;
    }

    /**
     * Executes a SELECT query and returns all rows as associative arrays.
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * Executes a SELECT query and returns the first matching row or null.
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Executes a SELECT query and returns a single column from the first row.
     *
     * @param array<int|string, mixed> $params
     */
    public function fetchColumn(string $sql, array $params = [], int $column = 0): mixed
    {
        return $this->query($sql, $params)->fetchColumn($column);
    }

    /**
     * Executes a write statement (INSERT/UPDATE/DELETE) and returns affected row count.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * Returns the last inserted auto-increment ID as an integer.
     */
    public function lastInsertId(?string $name = null): int
    {
        $id = $this->connect()->lastInsertId($name);

        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * Shorthand prepared INSERT returning the new primary key.
     *
     * @param array<string, mixed> $data
     */
    public function insert(string $table, array $data): int
    {
        return $this->table($table)->insert($data);
    }

    /**
     * Shorthand prepared UPDATE with equality WHERE conditions.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $data, array $where): int
    {
        $builder = $this->table($table);
        foreach ($where as $column => $value) {
            $builder->where($column, $value);
        }

        return $builder->update($data);
    }

    /**
     * Shorthand prepared DELETE with equality WHERE conditions.
     *
     * @param array<string, mixed> $where
     */
    public function delete(string $table, array $where): int
    {
        $builder = $this->table($table);
        foreach ($where as $column => $value) {
            $builder->where($column, $value);
        }

        return $builder->delete();
    }

    /**
     * Begins a transaction, or creates a SQL SAVEPOINT if already inside a transaction.
     */
    public function beginTransaction(): void
    {
        $pdo = $this->connect();

        if ($this->transactionDepth === 0) {
            $pdo->beginTransaction();
        } else {
            $savepoint = 'sp_' . $this->transactionDepth;
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }

        $this->transactionDepth++;
    }

    /**
     * Commits the active transaction, or releases the active SAVEPOINT when nested.
     */
    public function commit(): void
    {
        if ($this->transactionDepth === 0) {
            throw new RuntimeException('Cannot commit: no active transaction.');
        }

        $this->transactionDepth--;
        $pdo = $this->connect();

        if ($this->transactionDepth === 0) {
            $pdo->commit();
        } else {
            $savepoint = 'sp_' . $this->transactionDepth;
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
    }

    /**
     * Rolls back the active transaction, or rolls back to the active SAVEPOINT when nested.
     */
    public function rollBack(): void
    {
        if ($this->transactionDepth === 0) {
            throw new RuntimeException('Cannot roll back: no active transaction.');
        }

        $this->transactionDepth--;
        $pdo = $this->connect();

        if ($this->transactionDepth === 0) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } else {
            $savepoint = 'sp_' . $this->transactionDepth;
            $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
        }
    }

    /**
     * Runs a callback inside an atomic transaction (with automatic savepoints when nested).
     *
     * @template T
     * @param callable(self): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();
            return $result;
        } catch (Throwable $e) {
            $this->rollBack();
            throw $e;
        }
    }

    /**
     * Checks whether a table exists in the active database (portable across MySQL & SQLite).
     */
    public function tableExists(string $table): bool
    {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid table name: "%s".', $table));
        }

        if ($this->driver === DatabaseDriver::SQLITE) {
            $found = $this->fetchColumn(
                "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1",
                [$table],
            );
            return $found !== false;
        }

        $found = $this->fetchColumn(
            'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
            [$table],
        );

        return $found !== false;
    }

    /**
     * Executes a multi-statement SQL schema/migration script safely.
     * Automatically adapts MySQL DDL statements when running on SQLite 3.
     *
     * @return int Number of executed SQL statements.
     */
    public function runSqlScript(string $sql): int
    {
        $statements = self::splitSqlStatements($sql);
        $pdo = $this->connect();
        $executed = 0;

        foreach ($statements as $statement) {
            $targets = $this->driver === DatabaseDriver::SQLITE
                ? self::translateMysqlDdlToSqlite($statement)
                : [$statement];

            foreach ($targets as $ddl) {
                $trimmed = trim($ddl);
                if ($trimmed === '') {
                    continue;
                }
                $pdo->exec($trimmed);
                $executed++;
            }
        }

        return $executed;
    }

    public function enableQueryLog(bool $enabled = true): void
    {
        $this->logQueries = $enabled;
    }

    public function clearQueryLog(): void
    {
        $this->queryLog = [];
    }

    /**
     * @param array<int, mixed> $options
     */
    private function connectMysql(array $options): PDO
    {
        $host = (string) ($this->config['host'] ?? '127.0.0.1');
        $port = (int) ($this->config['port'] ?? 3306);
        $database = (string) ($this->config['database'] ?? '');
        $username = (string) ($this->config['username'] ?? '');
        $password = (string) ($this->config['password'] ?? '');
        $charset = (string) ($this->config['charset'] ?? 'utf8mb4');
        $socket = (string) ($this->config['unix_socket'] ?? '');

        if ($socket !== '') {
            $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $socket, $database, $charset);
        } else {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);
        }

        // A database outage must fail fast instead of holding each PHP worker for the socket
        // default (~60 s); on shared hosting those workers are few.
        $options[PDO::ATTR_TIMEOUT] ??= max(1, (int) ($this->config['connect_timeout'] ?? 5));

        try {
            $pdo = new PDO($dsn, $username, $password, $options);
            $pdo->exec("SET sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
            return $pdo;
        } catch (PDOException $e) {
            throw new RuntimeException('MySQL database connection failed: ' . $e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Returns validated SQLite PRAGMA configuration with WAL & performance defaults.
     *
     * @return array{
     *     journal_mode: string,
     *     synchronous: string,
     *     busy_timeout: int,
     *     cache_size: int,
     *     temp_store: string,
     *     foreign_keys: bool,
     *     wal_autocheckpoint: int
     * }
     */
    public function sqliteOptions(): array
    {
        /** @var array<string, mixed> $raw */
        $raw = is_array($this->config['sqlite'] ?? null) ? $this->config['sqlite'] : [];

        $journalRaw = strtoupper(trim((string) ($raw['journal_mode'] ?? 'WAL')));
        $journalMode = in_array($journalRaw, ['WAL', 'DELETE', 'TRUNCATE', 'PERSIST', 'MEMORY'], true)
            ? $journalRaw
            : 'WAL';

        $syncRaw = strtoupper(trim((string) ($raw['synchronous'] ?? 'NORMAL')));
        $synchronous = in_array($syncRaw, ['OFF', 'NORMAL', 'FULL', 'EXTRA'], true)
            ? $syncRaw
            : 'NORMAL';

        $tempRaw = strtoupper(trim((string) ($raw['temp_store'] ?? 'MEMORY')));
        $tempStore = in_array($tempRaw, ['DEFAULT', 'FILE', 'MEMORY'], true)
            ? $tempRaw
            : 'MEMORY';

        $busyTimeout = max(500, min(60000, (int) ($raw['busy_timeout'] ?? 5000)));
        $cacheSize = (int) ($raw['cache_size'] ?? -16384);
        if ($cacheSize === 0) {
            $cacheSize = -16384;
        }
        $walAutoCheckpoint = max(0, min(100000, (int) ($raw['wal_autocheckpoint'] ?? 1000)));
        $foreignKeys = array_key_exists('foreign_keys', $raw) ? (bool) $raw['foreign_keys'] : true;

        return [
            'journal_mode' => $journalMode,
            'synchronous' => $synchronous,
            'busy_timeout' => $busyTimeout,
            'cache_size' => $cacheSize,
            'temp_store' => $tempStore,
            'foreign_keys' => $foreignKeys,
            'wal_autocheckpoint' => $walAutoCheckpoint,
        ];
    }

    /**
     * Applies WAL & performance PRAGMAs to the active SQLite PDO connection.
     */
    public function applySqlitePragmas(?PDO $pdo = null): void
    {
        if ($this->driver !== DatabaseDriver::SQLITE) {
            return;
        }

        $target = $pdo ?? $this->connect();
        $path = $this->sqlitePath;
        $opts = $this->sqliteOptions();

        $target->exec('PRAGMA foreign_keys = ' . ($opts['foreign_keys'] ? 'ON' : 'OFF'));
        $target->exec('PRAGMA busy_timeout = ' . $opts['busy_timeout']);
        $target->exec('PRAGMA temp_store = ' . $opts['temp_store']);
        $target->exec('PRAGMA cache_size = ' . $opts['cache_size']);

        if ($path !== ':memory:') {
            $target->exec('PRAGMA journal_mode = ' . $opts['journal_mode']);
            $target->exec('PRAGMA synchronous = ' . $opts['synchronous']);
            $target->exec('PRAGMA wal_autocheckpoint = ' . $opts['wal_autocheckpoint']);
        }
    }

    /**
     * SQLite's LIKE folds only ASCII letters; hb_fold() gives it Turkish case/accent folding.
     */
    private function registerSqliteFunctions(PDO $pdo): void
    {
        $fold = static fn(mixed $v): ?string => $v === null ? null : TurkishFold::fold((string) $v);
        if ($pdo instanceof \Pdo\Sqlite) {
            $pdo->createFunction('hb_fold', $fold, 1, \Pdo\Sqlite::DETERMINISTIC);
        } else {
            $pdo->sqliteCreateFunction('hb_fold', $fold, 1);
        }
    }

    /**
     * SQL that matches when any of the given expressions contains $term, ignoring Turkish
     * case and accents (İ/ı/i, Ş/ş/s…). Expressions are trusted SQL written in code.
     * MySQL/MariaDB relies on the utf8mb4_unicode_ci collation for the same effect.
     *
     * @param list<string> $expressions
     * @return array{0: string, 1: list<string>}
     */
    public function containsAnySql(array $expressions, string $term): array
    {
        $sqlite = $this->driver === DatabaseDriver::SQLITE;
        $pattern = TurkishFold::containsPattern($term, $sqlite);
        $parts = [];
        foreach ($expressions as $expr) {
            $parts[] = ($sqlite ? 'hb_fold(' . $expr . ')' : $expr) . " LIKE ? ESCAPE '!'";
        }

        return ['(' . implode(' OR ', $parts) . ')', array_fill(0, count($parts), $pattern)];
    }

    /**
     * @param array<int, mixed> $options
     */
    private function connectSqlite(array $options): PDO
    {
        $path = $this->sqlitePath;

        if ($path !== ':memory:' && !str_starts_with($path, 'file:')) {
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException(sprintf('Unable to create SQLite storage directory: "%s".', $dir));
            }
        }

        try {
            $pdo = new PDO('sqlite:' . $path, null, null, $options);
            $this->applySqlitePragmas($pdo);
            $this->registerSqliteFunctions($pdo);

            return $pdo;
        } catch (PDOException $e) {
            throw new RuntimeException('SQLite database connection failed: ' . $e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    /**
     * Binds positional or named parameters with accurate PDO::PARAM_* types.
     *
     * @param array<int|string, mixed> $params
     */
    private function bindParameters(PDOStatement $statement, array $params): void
    {
        if ($params === []) {
            return;
        }

        $isList = array_is_list($params);

        foreach ($params as $key => $value) {
            $paramKey = $isList ? ((int) $key + 1) : (str_starts_with((string) $key, ':') ? (string) $key : ':' . $key);

            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };

            $bindValue = match (true) {
                is_bool($value) => $value ? 1 : 0,
                is_float($value) => (string) $value,
                default => $value,
            };

            if ($type === PDO::PARAM_BOOL) {
                $statement->bindValue($paramKey, $bindValue, PDO::PARAM_INT);
            } else {
                $statement->bindValue($paramKey, $bindValue, $type);
            }
        }
    }

    /**
     * Splits a multi-statement SQL string into individual statements while respecting quotes and comments.
     *
     * @param bool $backslashEscapes MySQL/MariaDB treat "\\" inside quoted strings as an escape character;
     *                               SQLite does not (pass false for SQLite dumps).
     * @return list<string>
     */
    public static function splitSqlStatements(string $sql, bool $backslashEscapes = true): array
    {
        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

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
                }
                continue;
            }

            if (!$inSingle && !$inDouble && !$inBacktick) {
                if ($char === '-' && $next === '-') {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
                if ($char === '/' && $next === '*') {
                    $inBlockComment = true;
                    $i++;
                    continue;
                }
            }

            // Inside a quoted string a backslash escapes the next byte (MySQL only), so "\\'" never closes it
            // and "\\\\" is one literal backslash.
            if ($backslashEscapes && ($inSingle || $inDouble) && $char === '\\' && $next !== '') {
                $buffer .= $char . $next;
                $i++;
                continue;
            }

            if ($char === "'" && !$inDouble && !$inBacktick) {
                if ($inSingle && $next === "'") {
                    $buffer .= "''";
                    $i++;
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
                    $statements[] = $trimmed;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        $tail = trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    /**
     * Translates a MySQL CREATE TABLE DDL statement into valid SQLite 3 DDL + separate CREATE INDEX statements.
     *
     * @return list<string>
     */
    public static function translateMysqlDdlToSqlite(string $statement): array
    {
        $trimmed = trim($statement);
        if (!preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([a-zA-Z_][a-zA-Z0-9_]*)`?\s*\((.*)\)\s*([^)]*)$/is', $trimmed, $matches)) {
            return [$trimmed];
        }

        $tableName = $matches[1];
        $body = $matches[2];
        $extraIndexes = [];

        // Convert AUTO_INCREMENT primary keys to SQLite INTEGER PRIMARY KEY AUTOINCREMENT
        $body = preg_replace(
            '/\b(?:BIGINT|INT|MEDIUMINT|SMALLINT|TINYINT)\s+(?:UNSIGNED\s+)?AUTO_INCREMENT\s+PRIMARY\s+KEY\b/i',
            'INTEGER PRIMARY KEY AUTOINCREMENT',
            $body,
        ) ?? $body;

        // Remove ON UPDATE CURRENT_TIMESTAMP clauses unsupported by SQLite column DDL
        $body = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP\b/i', '', $body) ?? $body;

        // Replace ENUM(...) with TEXT
        $body = preg_replace('/\bENUM\s*\([^)]*\)/i', 'TEXT', $body) ?? $body;

        // Normalize MySQL integer & text types
        $body = preg_replace('/\b(?:BIGINT|MEDIUMINT|SMALLINT|TINYINT|INT)(?:\(\d+\))?\s+UNSIGNED\b/i', 'INTEGER', $body) ?? $body;
        $body = preg_replace('/\b(?:BIGINT|MEDIUMINT|SMALLINT|TINYINT)\(\d+\)/i', 'INTEGER', $body) ?? $body;
        $body = preg_replace('/\bLONGTEXT\b/i', 'TEXT', $body) ?? $body;

        // Split top-level comma-separated definitions inside CREATE TABLE(...)
        $definitions = self::splitTopLevelCommas($body);
        $keptDefinitions = [];

        foreach ($definitions as $def) {
            $cleanDef = trim($def);
            if ($cleanDef === '') {
                continue;
            }

            // Convert inline UNIQUE KEY name (cols) -> UNIQUE (cols)
            if (preg_match('/^UNIQUE\s+(?:KEY|INDEX)\s+`?[a-zA-Z0-9_]+`?\s*(\([^)]+\))$/i', $cleanDef, $uniqMatch) === 1) {
                $keptDefinitions[] = 'UNIQUE ' . $uniqMatch[1];
                continue;
            }

            // Extract inline INDEX / KEY name (cols) -> separate CREATE INDEX IF NOT EXISTS
            if (preg_match('/^(?:INDEX|KEY)\s+`?([a-zA-Z_][a-zA-Z0-9_]*)`?\s*(\([^)]+\))$/i', $cleanDef, $idxMatch) === 1) {
                $extraIndexes[] = sprintf(
                    'CREATE INDEX IF NOT EXISTS "%s_%s" ON "%s" %s',
                    $tableName,
                    $idxMatch[1],
                    $tableName,
                    $idxMatch[2],
                );
                continue;
            }

            $keptDefinitions[] = $cleanDef;
        }

        $createTable = sprintf(
            "CREATE TABLE IF NOT EXISTS \"%s\" (\n    %s\n)",
            $tableName,
            implode(",\n    ", $keptDefinitions),
        );

        return array_merge([$createTable], $extraIndexes);
    }

    /**
     * Splits a comma-separated DDL body only at parenthesis depth 0.
     *
     * @return list<string>
     */
    private static function splitTopLevelCommas(string $body): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $inSingle = false;
        $len = strlen($body);

        for ($i = 0; $i < $len; $i++) {
            $ch = $body[$i];

            if ($ch === "'") {
                $inSingle = !$inSingle;
                $current .= $ch;
                continue;
            }

            if (!$inSingle) {
                if ($ch === '(') {
                    $depth++;
                } elseif ($ch === ')') {
                    $depth = max(0, $depth - 1);
                } elseif ($ch === ',' && $depth === 0) {
                    $parts[] = $current;
                    $current = '';
                    continue;
                }
            }

            $current .= $ch;
        }

        if (trim($current) !== '') {
            $parts[] = $current;
        }

        return $parts;
    }
}
