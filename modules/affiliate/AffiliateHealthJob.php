<?php

declare(strict_types=1);

namespace Modules\Affiliate;

use Core\Jobs\JobContext;
use Core\Jobs\JobContinuation;
use Core\Jobs\JobQueue;

/**
 * Broken-target scan for affiliate links (`affiliate_health`), run step by step from the queue
 * so a long list never hits PHP's time limit on shared hosting. Each step checks links until the
 * step deadline, then continues from the last checked id. The final report is stored in settings.
 */
final class AffiliateHealthJob
{
    public const string TYPE = 'affiliate_health';

    /** Links per step at most, even when the deadline would allow more. */
    private const int STEP_LINKS = 20;

    /**
     * @param ?callable(string): array{status?: int, error?: ?string} $transport test double for HTTP
     */
    public function __construct(
        private readonly AffiliateManager $affiliate,
        private readonly mixed $transport = null,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return JobContinuation|array<string, mixed>
     */
    public function __invoke(array $payload, JobContext $ctx): JobContinuation|array
    {
        $batch = $this->affiliate->checkHealthBatch(
            (int) ($payload['last_id'] ?? 0),
            self::STEP_LINKS,
            is_callable($this->transport) ? $this->transport : null,
            static fn(): bool => $ctx->shouldYield(),
        );

        /** @var list<array<string, mixed>> $broken */
        $broken = array_values(array_merge(
            is_array($payload['broken'] ?? null) ? $payload['broken'] : [],
            $batch['broken'],
        ));
        $progress = [
            'checked' => (int) ($payload['checked'] ?? 0) + $batch['checked'],
            'healthy' => (int) ($payload['healthy'] ?? 0) + $batch['healthy'],
            'total' => $batch['total'],
            'broken_count' => count($broken),
            'blocked' => $batch['blocked'],
        ];

        if (!$batch['done']) {
            return JobQueue::again(['last_id' => $batch['last_id'], 'broken' => $broken, ...$progress], $progress);
        }

        $this->affiliate->saveHealthReport([...$progress, 'broken' => $broken]);

        return $progress;
    }
}
