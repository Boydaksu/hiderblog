<?php

declare(strict_types=1);

namespace Core;

use Core\Support\FilesystemProbe;

/**
 * Zero-dependency application configuration container with dot-notation access.
 */
final class Config
{
    /** @var array<string, mixed> */
    public private(set) array $items = [];

    public private(set) bool $loadedFromFile = false;

    public private(set) string $basePath;

    public string $appName {
        get => $this->string('app.name', 'HiderBlog');
    }

    public string $environment {
        get => $this->string('app.env', 'production');
    }

    public bool $isDebug {
        get => $this->bool('app.debug', false);
    }

    public string $timezone {
        get => $this->string('app.timezone', 'Europe/Istanbul');
    }

    public string $baseUrl {
        get => rtrim($this->string('app.url', ''), '/');
    }

    public string $defaultLocale {
        get => $this->string('app.locale', 'tr');
    }

    public string $adminPath {
        get => '/' . trim($this->string('security.admin_path', 'admin'), '/');
    }

    /**
     * @param array<string, mixed> $items
     */
    public function __construct(string $basePath, array $items = [], bool $loadedFromFile = false)
    {
        $this->basePath = rtrim(str_replace('\\', '/', $basePath), '/');
        $this->items = self::mergeRecursiveDistinct(self::defaultConfig($this->basePath), $items);
        $this->loadedFromFile = $loadedFromFile;
    }

    /**
     * Loads configuration from config.php merged onto secure defaults.
     */
    public static function fromFile(string $basePath, ?string $configFile = null): self
    {
        $root = rtrim(str_replace('\\', '/', $basePath), '/');
        $path = $configFile ?? ($root . '/config.php');

        if (!FilesystemProbe::isReadableFile($path)) {
            return new self($root, [], false);
        }

        $loaded = require $path;

        if (!is_array($loaded)) {
            return new self($root, [], false);
        }

        /** @var array<string, mixed> $loaded */
        return new self($root, $loaded, true);
    }

    /**
     * Returns the complete baseline configuration structure for the engine.
     *
     * @return array<string, mixed>
     */
    public static function defaultConfig(string $basePath): array
    {
        $root = rtrim(str_replace('\\', '/', $basePath), '/');

        return [
            'app' => [
                'name' => 'HiderBlog',
                'version' => '1.0.0-dev',
                'env' => 'production',
                'debug' => false,
                'url' => '',
                'timezone' => 'Europe/Istanbul',
                'locale' => 'tr',
                'locales' => ['tr', 'en'],
            ],
            'db' => [
                'driver' => 'sqlite',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => '',
                'username' => '',
                'password' => '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'sqlite_path' => $root . '/storage/database.sqlite',
                'sqlite' => [
                    'journal_mode' => 'WAL',
                    'synchronous' => 'NORMAL',
                    'busy_timeout' => 5000,
                    'cache_size' => -16384,
                    'temp_store' => 'MEMORY',
                    'foreign_keys' => true,
                    'wal_autocheckpoint' => 1000,
                ],
            ],
            'cache' => [
                'enabled' => true,
                'page_ttl' => 3600,
                'litespeed_enabled' => true,
                'litespeed_ttl' => 3600,
                'public_mirror' => false,
            ],
            'safety' => [
                'allow_unsigned_updates' => false,
                'allow_locked_private_exports' => false,
                'allow_raw_html_preview' => false,
                'allow_outbound_http' => false,
                'allow_unverified_plugins' => false,
                'allow_outbound_dispatches' => false,
            ],
            'security' => [
                'admin_path' => 'admin',
                'app_key' => '',
                'app_key_id' => 'k1',
                'previous_app_keys' => [],
                'trusted_proxies' => [],
                'allowed_hosts' => [],
                'force_https' => false,
                'force_https_admin' => null,
                'csp_mode' => 'enforce',
                'csp_report_uri' => '',
                'csp' => null,
                'x_frame_options' => 'SAMEORIGIN',
                'hsts_enabled' => null,
                'hsts_max_age' => 31536000,
                'hsts_include_subdomains' => false,
                'allow_private_outbound' => false,
                'plugin_boot_timeout_ms' => 2000,
                'audit_sink_path' => '',
            ],
            'session' => [
                'name' => 'hb_session',
                'lifetime' => 7200,
                'same_site' => 'Strict',
                'http_only' => true,
            ],
            'seo' => [
                'markdown_endpoint' => true,
                'llms_txt' => true,
                'indexnow_key' => '',
            ],
            'paths' => [
                'root' => $root,
                'core' => $root . '/core',
                'public' => $root . '/public',
                'storage' => $root . '/storage',
                'cache' => $root . '/storage/cache',
                'logs' => $root . '/storage/logs',
                'backups' => $root . '/storage/backups',
                'modules' => $root . '/modules',
                'plugins' => $root . '/plugins',
                'themes' => $root . '/themes',
                'uploads' => $root . '/public/uploads',
            ],
        ];
    }

    /**
     * Retrieves a configuration value using dot notation (e.g. "db.host").
     */
    public function get(string $key, mixed $default = null): mixed
    {
        if ($key === '') {
            return $this->items;
        }

        if (array_key_exists($key, $this->items)) {
            return $this->items[$key];
        }

        $cursor = $this->items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /**
     * Checks whether a dot-notation configuration key exists.
     */
    public function has(string $key): bool
    {
        if ($key === '') {
            return false;
        }

        $cursor = $this->items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return false;
            }
            $cursor = $cursor[$segment];
        }

        return true;
    }

    /**
     * Sets a runtime configuration value using dot notation.
     */
    public function set(string $key, mixed $value): void
    {
        if ($key === '') {
            return;
        }

        $segments = explode('.', $key);
        $cursor = &$this->items;

        foreach ($segments as $index => $segment) {
            if ($index === count($segments) - 1) {
                $cursor[$segment] = $value;
                return;
            }

            if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }

            $cursor = &$cursor[$segment];
        }
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->get($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->get($key, $default);

        return is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (bool) $value;
        }

        if (is_string($value)) {
            return match (strtolower(trim($value))) {
                '1', 'true', 'yes', 'on' => true,
                '0', 'false', 'no', 'off', '' => false,
                default => $default,
            };
        }

        return $default;
    }

    /**
     * @param array<mixed> $default
     * @return array<mixed>
     */
    public function array(string $key, array $default = []): array
    {
        $value = $this->get($key, $default);

        return is_array($value) ? $value : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->items;
    }

    /**
     * Recursively merges two arrays, overwriting scalar and list values cleanly.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function mergeRecursiveDistinct(array $base, array $override): array
    {
        $merged = $base;

        foreach ($override as $key => $value) {
            if (
                is_array($value)
                && isset($merged[$key])
                && is_array($merged[$key])
                && !array_is_list($value)
                && !array_is_list($merged[$key])
            ) {
                /** @var array<string, mixed> $baseChild */
                $baseChild = $merged[$key];
                /** @var array<string, mixed> $overrideChild */
                $overrideChild = $value;
                $merged[$key] = self::mergeRecursiveDistinct($baseChild, $overrideChild);
            } else {
                $merged[$key] = $value;
            }
        }

        return $merged;
    }
}
