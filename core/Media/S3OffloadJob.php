<?php

declare(strict_types=1);

namespace Core\Media;

use Core\Cache;
use Core\Jobs\JobContext;
use Core\Jobs\JobContinuation;
use Core\Jobs\JobQueue;
use Core\MediaEngine;

/**
 * Durable background JobQueue handler for incremental S3 / R2 local media offload (`s3_offload`).
 */
final class S3OffloadJob
{
    public const string TYPE = 's3_offload';

    public function __construct(
        private readonly MediaEngine $media,
        private readonly Cache $cache,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return JobContinuation|array<string, mixed>
     */
    public function __invoke(array $payload, JobContext $ctx): JobContinuation|array
    {
        $batchSize = max(1, min(25, (int) ($payload['batch_size'] ?? 10)));
        $report = $this->media->offloadLocalBatch($batchSize);

        if ($report['posts_updated'] > 0) {
            $this->cache->purgeAll();
        }

        $totalSucceeded = (int) ($payload['succeeded'] ?? 0) + (int) $report['succeeded'];
        $totalFailed = (int) ($payload['failed'] ?? 0) + (int) $report['failed'];
        $totalPostsUpdated = (int) ($payload['posts_updated'] ?? 0) + (int) $report['posts_updated'];
        $errors = array_values(array_slice(
            array_merge((array) ($payload['errors'] ?? []), (array) ($report['errors'] ?? [])),
            -25,
        ));
        $remaining = (int) ($report['remaining_local'] ?? 0);

        $progress = [
            'succeeded' => $totalSucceeded,
            'failed' => $totalFailed,
            'posts_updated' => $totalPostsUpdated,
            'remaining_local' => $remaining,
            'errors' => $errors,
        ];

        if ($remaining > 0 && $report['succeeded'] > 0) {
            return JobQueue::again([
                'batch_size' => $batchSize,
                ...$progress,
            ], $progress);
        }

        return $progress;
    }
}
