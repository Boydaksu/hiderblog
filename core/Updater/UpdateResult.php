<?php

declare(strict_types=1);

namespace Core\Updater;

/**
 * Immutable summary of a one-click self-update execution.
 */
final readonly class UpdateResult
{
    public function __construct(
        public bool $success,
        public string $previousVersion,
        public string $targetVersion,
        public ?string $backupFilename,
        public int $filesUpdated,
        public bool $integrityRefreshed,
        public bool $cachePurged,
        public bool $rolledBack,
        public string $message,
        public string $completedAt,
    ) {}

    /**
     * @return array{
     *     success: bool,
     *     previous_version: string,
     *     target_version: string,
     *     backup_filename: ?string,
     *     files_updated: int,
     *     integrity_refreshed: bool,
     *     cache_purged: bool,
     *     rolled_back: bool,
     *     message: string,
     *     completed_at: string
     * }
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'previous_version' => $this->previousVersion,
            'target_version' => $this->targetVersion,
            'backup_filename' => $this->backupFilename,
            'files_updated' => $this->filesUpdated,
            'integrity_refreshed' => $this->integrityRefreshed,
            'cache_purged' => $this->cachePurged,
            'rolled_back' => $this->rolledBack,
            'message' => $this->message,
            'completed_at' => $this->completedAt,
        ];
    }
}
