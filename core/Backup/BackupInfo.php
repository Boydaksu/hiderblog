<?php

declare(strict_types=1);

namespace Core\Backup;

/**
 * Immutable metadata describing a generated .zip backup archive in storage/backups/.
 */
final readonly class BackupInfo
{
    public function __construct(
        public string $filename,
        public string $path,
        public int $sizeBytes,
        public string $createdAt,
        public int $tableCount = 0,
        public int $uploadFilesCount = 0,
        public bool $encrypted = false,
    ) {}

    public function humanSize(): string
    {
        if ($this->sizeBytes < 1024) {
            return $this->sizeBytes . ' B';
        }
        if ($this->sizeBytes < 1024 * 1024) {
            return number_format($this->sizeBytes / 1024, 1) . ' KB';
        }

        return number_format($this->sizeBytes / (1024 * 1024), 2) . ' MB';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'filename' => $this->filename,
            'size_bytes' => $this->sizeBytes,
            'human_size' => $this->humanSize(),
            'created_at' => $this->createdAt,
            'table_count' => $this->tableCount,
            'upload_files_count' => $this->uploadFilesCount,
            'encrypted' => $this->encrypted,
        ];
    }
}
