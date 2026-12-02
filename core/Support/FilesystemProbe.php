<?php

declare(strict_types=1);

namespace Core\Support;

/**
 * Portable filesystem readability probe.
 *
 * On Windows (AppContainer sandboxes, OneDrive, or restricted NTFS DACLs), PHP's
 * is_readable() can return false even when fopen(..., 'rb') / require succeeds.
 * On POSIX systems this delegates strictly to is_file() && is_readable().
 */
final class FilesystemProbe
{
    public static function isReadableFile(string $path): bool
    {
        if (!is_file($path)) {
            return false;
        }

        if (is_readable($path)) {
            return true;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            return false;
        }
        fclose($handle);

        return true;
    }

    public static function isWritableDir(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }

        if (is_writable($dir)) {
            return true;
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }

        $probe = rtrim(str_replace('\\', '/', $dir), '/') . '/.hb_write_probe_' . bin2hex(random_bytes(4));
        $handle = @fopen($probe, 'xb');
        if (!is_resource($handle)) {
            return false;
        }
        fclose($handle);
        @unlink($probe);

        return true;
    }
}
