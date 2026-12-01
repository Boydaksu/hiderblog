<?php

declare(strict_types=1);

namespace Core\Enums;

/**
 * Severity levels for Content Decay Radar findings.
 */
enum DecaySeverity: string
{
    case CRITICAL = 'critical';
    case HIGH = 'high';
    case MEDIUM = 'medium';
    case HEALTHY = 'healthy';

    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }

    public function label(): string
    {
        return match ($this) {
            self::CRITICAL => 'Kritik (Acil Güncelle)',
            self::HIGH => 'Yüksek Risk',
            self::MEDIUM => 'Gözden Geçir',
            self::HEALTHY => 'Taze',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::CRITICAL => 'badge-err',
            self::HIGH => 'badge-warn',
            self::MEDIUM => 'badge-neutral',
            self::HEALTHY => 'badge-ok',
        };
    }
}
