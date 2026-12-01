<?php

declare(strict_types=1);

namespace Modules\Ads;

/**
 * Target device segmentation matching the `ad_slots.device` schema enum.
 */
enum AdDevice: string
{
    case ALL = 'all';
    case DESKTOP = 'desktop';
    case MOBILE = 'mobile';

    public static function fromString(string $value): self
    {
        return self::tryFromString($value) ?? self::ALL;
    }

    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }

    public function label(): string
    {
        return match ($this) {
            self::ALL => 'Tüm Cihazlar',
            self::DESKTOP => 'Masaüstü',
            self::MOBILE => 'Mobil',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::ALL => 'badge-neutral',
            self::DESKTOP => 'badge-ok',
            self::MOBILE => 'badge-warn',
        };
    }

    /**
     * Checks whether this slot's device target matches a visitor's detected device.
     */
    public function matches(self $visitorDevice): bool
    {
        if ($this === self::ALL || $visitorDevice === self::ALL) {
            return true;
        }

        return $this === $visitorDevice;
    }
}
