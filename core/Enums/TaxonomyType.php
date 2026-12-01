<?php

declare(strict_types=1);

namespace Core\Enums;

enum TaxonomyType: string
{
    case CATEGORY = 'category';
    case TAG = 'tag';

    public static function fromString(string $type): self
    {
        return self::tryFrom(strtolower(trim($type))) ?? self::CATEGORY;
    }

    public function label(): string
    {
        return match ($this) {
            self::CATEGORY => 'Kategori',
            self::TAG => 'Etiket',
        };
    }

    public function pluralLabel(): string
    {
        return match ($this) {
            self::CATEGORY => 'Kategoriler',
            self::TAG => 'Etiketler',
        };
    }
}
