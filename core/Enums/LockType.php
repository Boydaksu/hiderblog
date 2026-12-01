<?php

declare(strict_types=1);

namespace Core\Enums;

/**
 * Content locking modes matching the `posts.lock_type` schema enum.
 */
enum LockType: string
{
    case NONE = 'none';
    case EMAIL = 'email';
    case MEMBER = 'member';

    public static function fromString(string $value): self
    {
        return self::tryFrom(strtolower(trim($value))) ?? self::NONE;
    }

    public function isLocked(): bool
    {
        return $this !== self::NONE;
    }

    public function label(): string
    {
        return match ($this) {
            self::NONE => 'Herkese Açık (Kilit Yok)',
            self::EMAIL => 'E-Posta Kilidi (Lead Capture)',
            self::MEMBER => 'Üyelik Duvarı (Paywall)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::NONE => 'Açık',
            self::EMAIL => 'E-Posta Kilidi',
            self::MEMBER => 'Üyelik Duvarı',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::NONE => 'badge-neutral',
            self::EMAIL => 'badge-warn',
            self::MEMBER => 'badge-err',
        };
    }
}
