<?php

declare(strict_types=1);

namespace Core\Jobs;

/**
 * Returned by a handler to be called again later with an updated payload.
 */
final readonly class JobContinuation
{
    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $progress
     */
    public function __construct(
        public array $payload,
        public ?array $progress = null,
    ) {}
}
