<?php

declare(strict_types=1);

namespace Core\Enums;

use InvalidArgumentException;

enum StorageDriver: string
{
    case LOCAL = 'local';
    case R2 = 'r2';
    case S3 = 's3';

    public static function fromString(string $driver): self
    {
        return match (strtolower(trim($driver))) {
            'local', '' => self::LOCAL,
            'r2', 'cloudflare_r2', 'cloudflare-r2' => self::R2,
            's3', 'aws_s3', 'aws-s3' => self::S3,
            default => throw new InvalidArgumentException(sprintf('Unsupported storage driver: "%s".', $driver)),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::LOCAL => 'Yerel Disk (public/uploads)',
            self::R2 => 'Cloudflare R2',
            self::S3 => 'Amazon S3 / S3-Uyumlu',
        };
    }

    public function isRemote(): bool
    {
        return $this !== self::LOCAL;
    }
}
