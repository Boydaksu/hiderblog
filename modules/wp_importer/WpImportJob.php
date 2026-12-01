<?php

declare(strict_types=1);

namespace Modules\WpImporter;

use Core\Jobs\JobContext;
use Core\Jobs\JobContinuation;
use Core\Jobs\JobQueue;

/**
 * Background job that imports a WXR file in bounded steps (see WpWxrImporter::importChunk()).
 *
 * Payload: file (absolute path of the stored XML), author_id, options, state.
 * The XML copy is deleted when the import finishes.
 */
final class WpImportJob
{
    public const string TYPE = 'wp_import';

    /** Items per step; a step also stops at the job's time budget. */
    private const int ITEMS_PER_STEP = 25;

    public function __construct(private readonly WpWxrImporter $importer) {}

    /**
     * @param array<string, mixed> $payload
     * @return JobContinuation|array<string, mixed>
     */
    public function __invoke(array $payload, JobContext $ctx): JobContinuation|array
    {
        $file = (string) ($payload['file'] ?? '');
        $state = is_array($payload['state'] ?? null) ? $payload['state'] : WpWxrImporter::newState();

        $step = $this->importer->importChunk(
            $file,
            (int) ($payload['author_id'] ?? 0),
            (array) ($payload['options'] ?? []),
            $state,
            $ctx->deadline,
            self::ITEMS_PER_STEP,
        );

        $progress = self::progress($step['state'], $step['done']);
        if (!$step['done']) {
            $payload['state'] = $step['state'];

            return JobQueue::again($payload, $progress);
        }

        if ($file !== '' && is_file($file)) {
            @unlink($file);
        }

        return $progress;
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function progress(array $state, bool $done): array
    {
        $report = WpWxrImporter::reportFromState($state)->toArray();
        $c = (array) ($state['counts'] ?? []);
        $handled = (int) ($c['posts'] ?? 0) + (int) ($c['pages'] ?? 0) + (int) ($c['skipped'] ?? 0) + (int) ($c['already_imported'] ?? 0) + count((array) ($state['errors'] ?? []));

        return [
            'done' => $done,
            'total' => (int) ($state['total'] ?? 0),
            'handled' => $handled,
            'already_imported' => (int) ($c['already_imported'] ?? 0),
            'report' => $report,
        ];
    }
}
