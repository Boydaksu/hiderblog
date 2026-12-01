<?php

declare(strict_types=1);

namespace Modules\Ads;

/**
 * Supported ad placement positions matching the `ad_slots.position` schema enum.
 */
enum AdPosition: string
{
    case AFTER_PARAGRAPH = 'after_paragraph';
    case BEFORE_CONTENT = 'before_content';
    case AFTER_CONTENT = 'after_content';
    case SIDEBAR = 'sidebar';

    public static function fromString(string $value): self
    {
        return self::tryFromString($value) ?? self::AFTER_PARAGRAPH;
    }

    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }

    public function label(): string
    {
        return match ($this) {
            self::AFTER_PARAGRAPH => 'Paragraf Sonrası',
            self::BEFORE_CONTENT => 'İçerik Öncesi',
            self::AFTER_CONTENT => 'İçerik Sonrası',
            self::SIDEBAR => 'Kenar Çubuğu (Sidebar)',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::AFTER_PARAGRAPH => 'badge-ok',
            self::BEFORE_CONTENT => 'badge-warn',
            self::AFTER_CONTENT => 'badge-neutral',
            self::SIDEBAR => 'badge-neutral',
        };
    }

    public function requiresParagraphIndex(): bool
    {
        return $this === self::AFTER_PARAGRAPH;
    }
}
