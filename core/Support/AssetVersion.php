<?php

declare(strict_types=1);

namespace Core\Support;

/**
 * Cache-busting URLs for static files served with long "immutable" cache headers.
 *
 * Appends ?v=<content hash> so a changed file gets a new URL after an update, while unchanged
 * files keep their browser cache. Hashes are computed once per process.
 */
final class AssetVersion
{
    /** @var array<string, string> */
    private static array $cache = [];

    /**
     * @param string $file absolute path of the file on disk
     * @param string $url  the public URL of that file
     */
    public static function url(string $file, string $url): string
    {
        if (!isset(self::$cache[$file])) {
            $hash = is_file($file) ? hash_file('xxh128', $file) : false;
            self::$cache[$file] = $hash !== false ? substr($hash, 0, 10) : '';
        }

        return self::$cache[$file] === '' ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . self::$cache[$file];
    }

    /**
     * URL for a file under the public web root (e.g. "/assets/admin.css").
     */
    public static function publicUrl(string $publicRoot, string $webPath): string
    {
        return self::url(rtrim($publicRoot, '/') . '/' . ltrim($webPath, '/'), $webPath);
    }

    /** Resolves the public web root the way the front controller does. */
    public static function publicRoot(\Core\Config $config): string
    {
        $configured = $config->string('paths.public', '');
        if ($configured !== '') {
            return $configured;
        }

        return defined('APP_PUBLIC_ROOT') ? (string) APP_PUBLIC_ROOT : $config->basePath . '/public';
    }
}
