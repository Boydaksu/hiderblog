<?php

declare(strict_types=1);

namespace Core\Enums;

use InvalidArgumentException;

enum DatabaseDriver: string
{
    case MYSQL = 'mysql';
    case SQLITE = 'sqlite';

    public static function fromString(string $driver): self
    {
        return match (strtolower(trim($driver))) {
            'mysql', 'mariadb' => self::MYSQL,
            'sqlite', 'sqlite3' => self::SQLITE,
            default => throw new InvalidArgumentException(sprintf('Unsupported database driver: "%s".', $driver)),
        };
    }

    public function pdoExtension(): string
    {
        return match ($this) {
            self::MYSQL => 'pdo_mysql',
            self::SQLITE => 'pdo_sqlite',
        };
    }

    /**
     * Strictly validates and quotes a SQL identifier (table, column, or table.column).
     */
    public function quoteIdentifier(string $identifier): string
    {
        $trimmed = trim($identifier);
        if ($trimmed === '*') {
            return '*';
        }

        $segments = explode('.', $trimmed);
        $quoted = [];

        foreach ($segments as $index => $segment) {
            if ($segment === '*' && $index === count($segments) - 1 && count($segments) > 1) {
                $quoted[] = '*';
                continue;
            }

            if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $segment) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid SQL identifier: "%s".', $identifier));
            }

            $quoted[] = match ($this) {
                self::MYSQL => '`' . $segment . '`',
                self::SQLITE => '"' . $segment . '"',
            };
        }

        return implode('.', $quoted);
    }
}
