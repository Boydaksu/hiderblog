<?php

declare(strict_types=1);

namespace Core\Support;

/**
 * Human-readable file sizes ("512 B", "3.4 KB", "12.50 MB", "1.25 GB"), one format everywhere.
 */
final class Bytes
{
    public static function human(int $bytes): string
    {
        return match (true) {
            $bytes < 1024 => $bytes . ' B',
            $bytes < 1024 ** 2 => number_format($bytes / 1024, 1) . ' KB',
            $bytes < 1024 ** 3 => number_format($bytes / 1024 ** 2, 2) . ' MB',
            default => number_format($bytes / 1024 ** 3, 2) . ' GB',
        };
    }
}
