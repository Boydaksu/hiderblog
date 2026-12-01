<?php

declare(strict_types=1);

namespace Core\Content;

/**
 * Cache boundary scopes determined by ContentAccessPolicy (SEC-03).
 */
enum CacheScope: string
{
    case PUBLIC = 'public';
    case PRIVATE_NO_STORE = 'private_no_store';
    case NONE = 'none';

    public function isPublic(): bool
    {
        return $this === self::PUBLIC;
    }

    public function isPrivateNoStore(): bool
    {
        return $this === self::PRIVATE_NO_STORE;
    }

    public function isNone(): bool
    {
        return $this === self::NONE;
    }
}
