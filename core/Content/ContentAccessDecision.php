<?php

declare(strict_types=1);

namespace Core\Content;

/**
 * Encapsulates the resolved access level, cache scope, and decision rationale (SEC-03).
 */
final class ContentAccessDecision
{
    public bool $hasAccess {
        get => $this->level->isFull();
    }

    public function __construct(
        public readonly ContentAccessLevel $level,
        public readonly CacheScope $cacheScope,
        public readonly string $reason,
    ) {}

    public static function full(CacheScope $cacheScope, string $reason): self
    {
        return new self(ContentAccessLevel::FULL, $cacheScope, $reason);
    }

    public static function teaser(CacheScope $cacheScope, string $reason): self
    {
        return new self(ContentAccessLevel::TEASER, $cacheScope, $reason);
    }

    public static function deny(CacheScope $cacheScope, string $reason): self
    {
        return new self(ContentAccessLevel::DENY, $cacheScope, $reason);
    }
}
