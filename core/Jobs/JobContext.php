<?php

declare(strict_types=1);

namespace Core\Jobs;

/**
 * Passed to job handlers: which attempt this is and how much time the current step may use.
 */
final readonly class JobContext
{
    public function __construct(
        public int $jobId,
        public int $attempt,
        public float $deadline,
    ) {}

    /** True when the handler should save its progress and return JobQueue::again(). */
    public function shouldYield(): bool
    {
        return microtime(true) >= $this->deadline;
    }
}
