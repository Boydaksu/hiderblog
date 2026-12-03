<?php

declare(strict_types=1);

namespace Core\Backup;

use Core\Support\Bytes;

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
        return Bytes::human($this->sizeBytes);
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
