<?php

declare(strict_types=1);

namespace Core\Database;

use Core\Database;
use Core\Enums\DatabaseDriver;
use InvalidArgumentException;
use LogicException;

/**
 * Safe, zero-dependency fluent SQL Query Builder backed strictly by PDO Prepared Statements.
 * All identifiers and operators are strictly allowlist-validated; all values are bound via placeholders.
 */
final class QueryBuilder
{
    private const array ALLOWED_OPERATORS = [
        '=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE',
    ];

    private const array ALLOWED_JOINS = [
        'INNER', 'LEFT', 'RIGHT', 'CROSS',
    ];

    private string $table;

    private ?string $tableAlias = null;

    private bool $isDistinct = false;

    /** @var list<string> */
    private array $columns = ['*'];

    /** @var list<array{type: string, table: string, alias: ?string, first: string, operator: string, second: string}> */
    private array $joins = [];

    /** @var list<array{boolean: string, sql: string, bindings: list<mixed>}> */
    private array $wheres = [];

    /** @var list<string> */
    private array $groups = [];

    /** @var list<array{column: string, direction: 'ASC'|'DESC'}> */
    private array $orders = [];

    private ?int $limitValue = null;

    private ?int $offsetValue = null;

    public function __construct(
        private readonly Database $db,
        string $table,
        ?string $alias = null,
    ) {
        $this->table = $this->validateSingleIdentifier($table);
        $this->tableAlias = $alias !== null ? $this->validateSingleIdentifier($alias) : null;
    }

    public function distinct(bool $distinct = true): self
    {
        $this->isDistinct = $distinct;

        return $this;
    }

    /**
     * Specifies columns to select. Supports "col", "table.col", "col AS alias", and "*".
     */
    public function select(string ...$columns): self
    {
        if ($columns === []) {
            $this->columns = ['*'];
            return $this;
        }

        $validated = [];
        foreach ($columns as $col) {
            $validated[] = $this->quoteSelectable($col);
        }

        $this->columns = $validated;

        return $this;
    }

    public function join(
        string $table,
        string $first,
        string $operator,
        string $second,
        string $type = 'INNER',
        ?string $alias = null,
    ): self {
        $normalizedType = strtoupper(trim($type));
        if (!in_array($normalizedType, self::ALLOWED_JOINS, true)) {
            throw new InvalidArgumentException(sprintf('Invalid JOIN type: "%s".', $type));
        }

        $normalizedOp = $this->validateOperator($operator);

        $this->joins[] = [
            'type' => $normalizedType,
            'table' => $this->validateSingleIdentifier($table),
            'alias' => $alias !== null ? $this->validateSingleIdentifier($alias) : null,
            'first' => $this->quote($first),
            'operator' => $normalizedOp,
            'second' => $this->quote($second),
        ];

        return $this;
    }

    public function leftJoin(
        string $table,
        string $first,
        string $operator,
        string $second,
        ?string $alias = null,
    ): self {
        return $this->join($table, $first, $operator, $second, 'LEFT', $alias);
    }

    public function rightJoin(
        string $table,
        string $first,
        string $operator,
        string $second,
        ?string $alias = null,
    ): self {
        return $this->join($table, $first, $operator, $second, 'RIGHT', $alias);
    }

    /**
     * Adds an AND WHERE condition.
     * Supports 2-arg shorthand where('status', 'published') or 3-arg where('views', '>=', 100).
     */
    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            return $this->addBasicWhere($column, '=', $operatorOrValue, 'AND');
        }

        return $this->addBasicWhere($column, (string) $operatorOrValue, $value, 'AND');
    }

    /**
     * Adds an OR WHERE condition.
     */
    public function orWhere(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            return $this->addBasicWhere($column, '=', $operatorOrValue, 'OR');
        }

        return $this->addBasicWhere($column, (string) $operatorOrValue, $value, 'OR');
    }

    /**
     * Adds a grouped "any of these columns contains $term" condition that ignores Turkish
     * case and accents (searching "istanbul" finds "İstanbul"). See Database::containsAnySql().
     *
     * @param list<string> $columns
     */
    public function whereContainsAny(array $columns, string $term, string $boolean = 'AND'): self
    {
        [$sql, $bindings] = $this->db->containsAnySql(
            array_map(fn(string $c): string => $this->quote($c), $columns),
            $term,
        );
        $this->wheres[] = [
            'boolean' => $this->normalizeBoolean($boolean),
            'sql' => $sql,
            'bindings' => $bindings,
        ];

        return $this;
    }

    /**
     * Exact-text LIKE: the column contains ($mode 'contains') or starts with ($mode 'prefix') $text.
     * %, _ in $text are literal characters, not wildcards. Case rules are the database's own
     * (use whereContainsAny() for user search terms).
     */
    public function whereLiteralLike(string $column, string $text, string $mode = 'contains', string $boolean = 'AND'): self
    {
        $escaped = \Core\Support\TurkishFold::escapeLike($text);
        $this->wheres[] = [
            'boolean' => $this->normalizeBoolean($boolean),
            'sql' => $this->quote($column) . " LIKE ? ESCAPE '!'",
            'bindings' => [$mode === 'prefix' ? $escaped . '%' : '%' . $escaped . '%'],
        ];

        return $this;
    }

    /**
     * Adds a WHERE column IN (?, ?, ...) clause safely handling empty lists.
     *
     * @param array<int|string, mixed> $values
     */
    public function whereIn(string $column, array $values, bool $not = false, string $boolean = 'AND'): self
    {
        $bool = $this->normalizeBoolean($boolean);
        $list = array_values($values);

        if ($list === []) {
            $this->wheres[] = [
                'boolean' => $bool,
                'sql' => $not ? '1 = 1' : '1 = 0',
                'bindings' => [],
            ];
            return $this;
        }

        $placeholders = implode(', ', array_fill(0, count($list), '?'));
        $keyword = $not ? 'NOT IN' : 'IN';

        $this->wheres[] = [
            'boolean' => $bool,
            'sql' => sprintf('%s %s (%s)', $this->quote($column), $keyword, $placeholders),
            'bindings' => $list,
        ];

        return $this;
    }

    /**
     * @param array<int|string, mixed> $values
     */
    public function whereNotIn(string $column, array $values, string $boolean = 'AND'): self
    {
        return $this->whereIn($column, $values, true, $boolean);
    }

    public function whereNull(string $column, bool $not = false, string $boolean = 'AND'): self
    {
        $bool = $this->normalizeBoolean($boolean);
        $keyword = $not ? 'IS NOT NULL' : 'IS NULL';

        $this->wheres[] = [
            'boolean' => $bool,
            'sql' => sprintf('%s %s', $this->quote($column), $keyword),
            'bindings' => [],
        ];

        return $this;
    }

    public function whereNotNull(string $column, string $boolean = 'AND'): self
    {
        return $this->whereNull($column, true, $boolean);
    }

    public function whereBetween(
        string $column,
        mixed $min,
        mixed $max,
        bool $not = false,
        string $boolean = 'AND',
    ): self {
        $bool = $this->normalizeBoolean($boolean);
        $keyword = $not ? 'NOT BETWEEN' : 'BETWEEN';

        $this->wheres[] = [
            'boolean' => $bool,
            'sql' => sprintf('%s %s ? AND ?', $this->quote($column), $keyword),
            'bindings' => [$min, $max],
        ];

        return $this;
    }

    public function groupBy(string ...$columns): self
    {
        foreach ($columns as $col) {
            $this->groups[] = $this->quote($col);
        }

        return $this;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $normalizedDir = match (strtoupper(trim($direction))) {
            'ASC' => 'ASC',
            'DESC' => 'DESC',
            default => throw new InvalidArgumentException(sprintf('Invalid ORDER BY direction: "%s".', $direction)),
        };

        $this->orders[] = [
            'column' => $this->quote($column),
            'direction' => $normalizedDir,
        ];

        return $this;
    }

    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('LIMIT must be non-negative.');
        }

        $this->limitValue = $limit;

        return $this;
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new InvalidArgumentException('OFFSET must be non-negative.');
        }

        $this->offsetValue = $offset;

        return $this;
    }

    public function forPage(int $page, int $perPage = 15): self
    {
        $safePage = max(1, $page);
        $safePerPage = max(1, $perPage);

        return $this->limit($safePerPage)->offset(($safePage - 1) * $safePerPage);
    }

    /**
     * Compiles the SELECT SQL string and ordered parameter bindings.
     *
     * @return array{sql: string, bindings: list<mixed>}
     */
    public function toSelectSql(): array
    {
        $distinct = $this->isDistinct ? 'DISTINCT ' : '';
        $sql = sprintf('SELECT %s%s FROM %s', $distinct, implode(', ', $this->columns), $this->compileTable());

        foreach ($this->joins as $join) {
            $joinTable = $this->db->quoteIdentifier($join['table']);
            if ($join['alias'] !== null) {
                $joinTable .= ' AS ' . $this->db->quoteIdentifier($join['alias']);
            }
            $sql .= sprintf(
                ' %s JOIN %s ON %s %s %s',
                $join['type'],
                $joinTable,
                $join['first'],
                $join['operator'],
                $join['second'],
            );
        }

        [$whereSql, $bindings] = $this->compileWheres();
        $sql .= $whereSql;

        if ($this->groups !== []) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groups);
        }

        if ($this->orders !== []) {
            $orderParts = array_map(
                static fn(array $order): string => $order['column'] . ' ' . $order['direction'],
                $this->orders,
            );
            $sql .= ' ORDER BY ' . implode(', ', $orderParts);
        }

        if ($this->limitValue !== null) {
            $sql .= ' LIMIT ?';
            $bindings[] = $this->limitValue;
        }

        if ($this->offsetValue !== null) {
            if ($this->limitValue === null) {
                $sql .= ' LIMIT ?';
                $bindings[] = PHP_INT_MAX;
            }
            $sql .= ' OFFSET ?';
            $bindings[] = $this->offsetValue;
        }

        return ['sql' => $sql, 'bindings' => $bindings];
    }

    /**
     * Executes the SELECT query and returns all matching rows.
     *
     * @return list<array<string, mixed>>
     */
    public function get(): array
    {
        ['sql' => $sql, 'bindings' => $bindings] = $this->toSelectSql();

        return $this->db->fetchAll($sql, $bindings);
    }

    /**
     * Executes the SELECT query with LIMIT 1 and returns the first row or null.
     *
     * @return array<string, mixed>|null
     */
    public function first(): ?array
    {
        $clone = clone $this;
        $clone->limit(1);
        ['sql' => $sql, 'bindings' => $bindings] = $clone->toSelectSql();

        return $this->db->fetchOne($sql, $bindings);
    }

    /**
     * Returns a single column value from the first matching row.
     */
    public function value(string $column): mixed
    {
        $clone = clone $this;
        $clone->select($column)->limit(1);
        ['sql' => $sql, 'bindings' => $bindings] = $clone->toSelectSql();

        return $this->db->fetchColumn($sql, $bindings, 0);
    }

    /**
     * Extracts a list (or associative map if $keyColumn is provided) of column values.
     *
     * @return array<int|string, mixed>
     */
    public function pluck(string $column, ?string $keyColumn = null): array
    {
        $clone = clone $this;
        if ($keyColumn !== null) {
            $clone->select($keyColumn, $column);
        } else {
            $clone->select($column);
        }

        $rows = $clone->get();
        $result = [];

        $colKey = $this->extractColumnBasename($column);
        $indexKey = $keyColumn !== null ? $this->extractColumnBasename($keyColumn) : null;

        foreach ($rows as $row) {
            if ($indexKey !== null && array_key_exists($indexKey, $row)) {
                $k = $row[$indexKey];
                $result[is_int($k) || is_string($k) ? $k : (string) $k] = $row[$colKey] ?? null;
            } else {
                $result[] = $row[$colKey] ?? null;
            }
        }

        return $result;
    }

    /**
     * Counts matching rows using a prepared COUNT() query.
     */
    public function count(string $column = '*'): int
    {
        $target = $column === '*' ? '*' : $this->quote($column);
        $sql = sprintf('SELECT COUNT(%s) AS aggregate FROM %s', $target, $this->compileTable());

        foreach ($this->joins as $join) {
            $joinTable = $this->db->quoteIdentifier($join['table']);
            if ($join['alias'] !== null) {
                $joinTable .= ' AS ' . $this->db->quoteIdentifier($join['alias']);
            }
            $sql .= sprintf(
                ' %s JOIN %s ON %s %s %s',
                $join['type'],
                $joinTable,
                $join['first'],
                $join['operator'],
                $join['second'],
            );
        }

        [$whereSql, $bindings] = $this->compileWheres();
        $sql .= $whereSql;

        $count = $this->db->fetchColumn($sql, $bindings, 0);

        return is_numeric($count) ? (int) $count : 0;
    }

    public function exists(): bool
    {
        $clone = clone $this;
        $clone->limit(1);
        $sql = sprintf('SELECT 1 FROM %s', $clone->compileTable());

        foreach ($clone->joins as $join) {
            $joinTable = $this->db->quoteIdentifier($join['table']);
            if ($join['alias'] !== null) {
                $joinTable .= ' AS ' . $this->db->quoteIdentifier($join['alias']);
            }
            $sql .= sprintf(
                ' %s JOIN %s ON %s %s %s',
                $join['type'],
                $joinTable,
                $join['first'],
                $join['operator'],
                $join['second'],
            );
        }

        [$whereSql, $bindings] = $clone->compileWheres();
        $sql .= $whereSql . ' LIMIT 1';

        return $this->db->fetchColumn($sql, $bindings, 0) !== false;
    }

    /**
     * Executes a paginated query and returns items along with pagination metadata.
     *
     * @return array{items: list<array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function paginate(int $page = 1, int $perPage = 15): array
    {
        $safePage = max(1, $page);
        $safePerPage = max(1, $perPage);
        $total = $this->count();
        $lastPage = max(1, (int) ceil($total / $safePerPage));
        $items = (clone $this)->forPage($safePage, $safePerPage)->get();

        return [
            'items' => $items,
            'total' => $total,
            'per_page' => $safePerPage,
            'current_page' => $safePage,
            'last_page' => $lastPage,
        ];
    }

    /**
     * Inserts a single row and returns the auto-increment primary key (or 0 if none).
     *
     * @param array<string, mixed> $data
     */
    public function insert(array $data): int
    {
        if ($data === []) {
            throw new InvalidArgumentException('INSERT data cannot be empty.');
        }

        $columns = [];
        $bindings = [];

        foreach ($data as $column => $value) {
            $columns[] = $this->db->quoteIdentifier($this->validateSingleIdentifier($column));
            $bindings[] = $value;
        }

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->db->quoteIdentifier($this->table),
            implode(', ', $columns),
            $placeholders,
        );

        $this->db->execute($sql, $bindings);

        return $this->db->lastInsertId();
    }

    /**
     * Inserts multiple homogeneous rows in a single prepared INSERT statement.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function insertBatch(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $firstRow = $rows[0];
        if ($firstRow === []) {
            throw new InvalidArgumentException('Batch INSERT rows cannot be empty.');
        }

        $columnNames = array_keys($firstRow);
        $quotedColumns = array_map(
            fn(string $col): string => $this->db->quoteIdentifier($this->validateSingleIdentifier($col)),
            $columnNames,
        );

        $rowPlaceholder = '(' . implode(', ', array_fill(0, count($columnNames), '?')) . ')';
        $rowPlaceholders = [];
        $bindings = [];

        foreach ($rows as $row) {
            $rowPlaceholders[] = $rowPlaceholder;
            foreach ($columnNames as $col) {
                if (!array_key_exists($col, $row)) {
                    throw new InvalidArgumentException(sprintf('Batch INSERT row is missing column "%s".', $col));
                }
                $bindings[] = $row[$col];
            }
        }

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES %s',
            $this->db->quoteIdentifier($this->table),
            implode(', ', $quotedColumns),
            implode(', ', $rowPlaceholders),
        );

        return $this->db->execute($sql, $bindings);
    }

    /**
     * Inserts or updates a row on unique key conflict in a MySQL + SQLite portable way.
     *
     * @param array<string, mixed> $data
     * @param list<string> $uniqueBy
     * @param list<string> $updateColumns
     */
    public function upsert(array $data, array $uniqueBy, array $updateColumns): int
    {
        if ($data === [] || $uniqueBy === [] || $updateColumns === []) {
            throw new InvalidArgumentException('Upsert requires non-empty data, uniqueBy, and updateColumns.');
        }

        $columns = [];
        $bindings = [];

        foreach ($data as $column => $value) {
            $columns[] = $this->db->quoteIdentifier($this->validateSingleIdentifier($column));
            $bindings[] = $value;
        }

        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $tableName = $this->db->quoteIdentifier($this->table);

        $updateParts = [];
        foreach ($updateColumns as $col) {
            $validCol = $this->validateSingleIdentifier($col);
            $quotedCol = $this->db->quoteIdentifier($validCol);
            if (!array_key_exists($validCol, $data)) {
                throw new InvalidArgumentException(sprintf('Upsert update column "%s" must exist in data.', $col));
            }
            $updateParts[] = sprintf('%s = ?', $quotedCol);
            $bindings[] = $data[$validCol];
        }

        if ($this->db->driver === DatabaseDriver::MYSQL) {
            $sql = sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
                $tableName,
                implode(', ', $columns),
                $placeholders,
                implode(', ', $updateParts),
            );
        } else {
            $conflictCols = array_map(
                fn(string $col): string => $this->db->quoteIdentifier($this->validateSingleIdentifier($col)),
                $uniqueBy,
            );
            $sql = sprintf(
                'INSERT INTO %s (%s) VALUES (%s) ON CONFLICT (%s) DO UPDATE SET %s',
                $tableName,
                implode(', ', $columns),
                $placeholders,
                implode(', ', $conflictCols),
                implode(', ', $updateParts),
            );
        }

        return $this->db->execute($sql, $bindings);
    }

    /**
     * Updates matching rows and returns affected row count.
     * Refuses unconditional UPDATE unless $allowUnconditional is explicitly true.
     *
     * @param array<string, mixed> $data
     */
    public function update(array $data, bool $allowUnconditional = false): int
    {
        if ($data === []) {
            throw new InvalidArgumentException('UPDATE data cannot be empty.');
        }

        if ($this->wheres === [] && !$allowUnconditional) {
            throw new LogicException('Refusing unconditional UPDATE without WHERE clause.');
        }

        $setParts = [];
        $bindings = [];

        foreach ($data as $column => $value) {
            $setParts[] = sprintf('%s = ?', $this->db->quoteIdentifier($this->validateSingleIdentifier($column)));
            $bindings[] = $value;
        }

        [$whereSql, $whereBindings] = $this->compileWheres();
        $bindings = array_merge($bindings, $whereBindings);

        $sql = sprintf(
            'UPDATE %s SET %s%s',
            $this->db->quoteIdentifier($this->table),
            implode(', ', $setParts),
            $whereSql,
        );

        return $this->db->execute($sql, $bindings);
    }

    /**
     * Deletes matching rows and returns affected row count.
     * Refuses unconditional DELETE unless $allowUnconditional is explicitly true.
     */
    public function delete(bool $allowUnconditional = false): int
    {
        if ($this->wheres === [] && !$allowUnconditional) {
            throw new LogicException('Refusing unconditional DELETE without WHERE clause.');
        }

        [$whereSql, $whereBindings] = $this->compileWheres();
        $sql = sprintf('DELETE FROM %s%s', $this->db->quoteIdentifier($this->table), $whereSql);

        return $this->db->execute($sql, $whereBindings);
    }

    private function addBasicWhere(string $column, string $operator, mixed $value, string $boolean): self
    {
        $bool = $this->normalizeBoolean($boolean);
        $normalizedOp = $this->validateOperator($operator);

        if ($value === null && in_array($normalizedOp, ['=', '!=', '<>'], true)) {
            return $this->whereNull($column, $normalizedOp !== '=', $bool);
        }

        $this->wheres[] = [
            'boolean' => $bool,
            'sql' => sprintf('%s %s ?', $this->quote($column), $normalizedOp),
            'bindings' => [$value],
        ];

        return $this;
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function compileWheres(): array
    {
        if ($this->wheres === []) {
            return ['', []];
        }

        $parts = [];
        $bindings = [];

        foreach ($this->wheres as $index => $where) {
            $prefix = $index === 0 ? '' : $where['boolean'] . ' ';
            $parts[] = $prefix . $where['sql'];
            foreach ($where['bindings'] as $binding) {
                $bindings[] = $binding;
            }
        }

        return [' WHERE ' . implode(' ', $parts), $bindings];
    }

    private function compileTable(): string
    {
        $quoted = $this->db->quoteIdentifier($this->table);

        if ($this->tableAlias !== null) {
            return $quoted . ' AS ' . $this->db->quoteIdentifier($this->tableAlias);
        }

        return $quoted;
    }

    private function quote(string $identifier): string
    {
        return $this->db->quoteIdentifier($identifier);
    }

    private function quoteSelectable(string $expression): string
    {
        $trimmed = trim($expression);
        if ($trimmed === '*') {
            return '*';
        }

        if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_.]*)\s+[Aa][Ss]\s+([a-zA-Z_][a-zA-Z0-9_]*)$/', $trimmed, $matches) === 1) {
            return $this->quote($matches[1]) . ' AS ' . $this->db->quoteIdentifier($matches[2]);
        }

        return $this->quote($trimmed);
    }

    private function validateSingleIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $trimmed) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier: "%s".', $identifier));
        }

        return $trimmed;
    }

    private function validateOperator(string $operator): string
    {
        $normalized = strtoupper(preg_replace('/\s+/', ' ', trim($operator)) ?? '');
        if (!in_array($normalized, self::ALLOWED_OPERATORS, true)) {
            throw new InvalidArgumentException(sprintf('Unsupported SQL operator: "%s".', $operator));
        }

        return $normalized;
    }

    private function normalizeBoolean(string $boolean): string
    {
        return match (strtoupper(trim($boolean))) {
            'AND' => 'AND',
            'OR' => 'OR',
            default => throw new InvalidArgumentException(sprintf('Invalid boolean conjunction: "%s".', $boolean)),
        };
    }

    private function extractColumnBasename(string $column): string
    {
        $trimmed = trim($column);
        if (preg_match('/\s+[Aa][Ss]\s+([a-zA-Z_][a-zA-Z0-9_]*)$/', $trimmed, $matches) === 1) {
            return $matches[1];
        }

        $parts = explode('.', $trimmed);

        return end($parts);
    }
}
