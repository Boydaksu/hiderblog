<?php

declare(strict_types=1);

namespace Core\Content;

/**
 * Access resolution levels for ContentAccessPolicy (SEC-03).
 */
enum ContentAccessLevel: string
{
    case FULL = 'full';
    case TEASER = 'teaser';
    case DENY = 'deny';

    public function isFull(): bool
    {
        return $this === self::FULL;
    }

    public function isTeaser(): bool
    {
        return $this === self::TEASER;
    }

    public function isDeny(): bool
    {
        return $this === self::DENY;
    }
}
