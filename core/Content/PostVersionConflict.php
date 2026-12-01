<?php

declare(strict_types=1);

namespace Core\Content;

use RuntimeException;

/**
 * Thrown when a post was saved by someone else after the editor loaded it (optimistic locking).
 * Carries the current stored row so the UI can show who changed it and when.
 */
final class PostVersionConflict extends RuntimeException
{
    /**
     * @param array<string, mixed> $current
     */
    public function __construct(public readonly array $current)
    {
        parent::__construct('Bu içerik siz düzenlerken başka biri tarafından kaydedildi.');
    }
}
