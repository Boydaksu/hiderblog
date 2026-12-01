<?php

declare(strict_types=1);

namespace Core\Enums;

enum PostType: string
{
    case POST = 'post';
    case PAGE = 'page';

    public static function fromString(string $type): self
    {
        return self::tryFrom(strtolower(trim($type))) ?? self::POST;
    }

    public function label(): string
    {
        return match ($this) {
            self::POST => 'Yazı',
            self::PAGE => 'Sayfa',
        };
    }

    public function pluralLabel(): string
    {
        return match ($this) {
            self::POST => 'Yazılar',
            self::PAGE => 'Sayfalar',
        };
    }

    public function routeSegment(): string
    {
        return match ($this) {
            self::POST => 'posts',
            self::PAGE => 'pages',
        };
    }
}
