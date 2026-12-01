<?php

declare(strict_types=1);

namespace Core\Enums;

enum UserRole: string
{
    case ADMIN = 'admin';
    case EDITOR = 'editor';
    case AUTHOR = 'author';

    public static function fromString(string $role): self
    {
        return self::tryFrom(strtolower(trim($role))) ?? self::AUTHOR;
    }

    public function label(): string
    {
        return match ($this) {
            self::ADMIN => 'Yönetici',
            self::EDITOR => 'Editör',
            self::AUTHOR => 'Yazar',
        };
    }

    public function level(): int
    {
        return match ($this) {
            self::ADMIN => 3,
            self::EDITOR => 2,
            self::AUTHOR => 1,
        };
    }

    public function isAtLeast(self $minimum): bool
    {
        return $this->level() >= $minimum->level();
    }

    public function canManageSettings(): bool
    {
        return $this === self::ADMIN;
    }

    public function canManageUsers(): bool
    {
        return $this === self::ADMIN;
    }

    public function canPublish(): bool
    {
        return $this->isAtLeast(self::EDITOR);
    }
}
