<?php

declare(strict_types=1);

namespace Modules\Newsletter;

/**
 * Subscriber statuses matching `newsletter_subscribers.status` schema enum.
 */
enum SubscriberStatus: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case UNSUBSCRIBED = 'unsubscribed';

    public static function fromString(string $value): self
    {
        return self::tryFromString($value) ?? self::PENDING;
    }

    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Onay Bekliyor',
            self::ACTIVE => 'Aktif Abone',
            self::UNSUBSCRIBED => 'Çıkmış',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::PENDING => 'badge-warn',
            self::ACTIVE => 'badge-ok',
            self::UNSUBSCRIBED => 'badge-neutral',
        };
    }
}
