<?php

declare(strict_types=1);

namespace Core\Enums;

enum PostStatus: string
{
    case DRAFT = 'draft';
    case PENDING_REVIEW = 'pending_review';
    case PUBLISHED = 'published';
    case SCHEDULED = 'scheduled';
    case TRASH = 'trash';

    public static function tryFromString(string $status): ?self
    {
        $normalized = strtolower(trim($status));
        if ($normalized === 'pending' || $normalized === 'review') {
            return self::PENDING_REVIEW;
        }

        return self::tryFrom($normalized);
    }

    public static function fromString(string $status): self
    {
        return self::tryFromString($status) ?? self::DRAFT;
    }

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Taslak',
            self::PENDING_REVIEW => 'İnceleme Bekliyor',
            self::PUBLISHED => 'Yayında',
            self::SCHEDULED => 'Zamanlandı',
            self::TRASH => 'Çöp Kutusu',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::PUBLISHED => 'badge-ok',
            self::SCHEDULED => 'badge-warn',
            self::TRASH => 'badge-err',
            self::DRAFT => 'badge-neutral',
            self::PENDING_REVIEW => 'badge-warn',
        };
    }
}
