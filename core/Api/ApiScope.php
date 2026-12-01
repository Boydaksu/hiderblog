<?php

declare(strict_types=1);

namespace Core\Api;

/**
 * Authorization scopes for Headless REST API v1 Bearer Tokens.
 */
enum ApiScope: string
{
    case READ = 'read';
    case WRITE = 'write';
    case ADMIN = 'admin';

    public static function fromString(string $value): self
    {
        return self::tryFromString($value) ?? self::READ;
    }

    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }

    public function rank(): int
    {
        return match ($this) {
            self::READ => 1,
            self::WRITE => 2,
            self::ADMIN => 3,
        };
    }

    public function allows(self $required): bool
    {
        return $this->rank() >= $required->rank();
    }

    public function label(): string
    {
        return match ($this) {
            self::READ => 'Okuma (GET)',
            self::WRITE => 'Okuma + Yazma (GET/POST/PUT/DELETE)',
            self::ADMIN => 'Tam Yönetici (Admin + İstatistik)',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::READ => 'badge-neutral',
            self::WRITE => 'badge-ok',
            self::ADMIN => 'badge-warn',
        };
    }
}
