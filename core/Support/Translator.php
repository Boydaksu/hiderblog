<?php

declare(strict_types=1);

namespace Core\Support;

/**
 * Lightweight zero-dependency i18n dictionary loader for themes and public pages.
 */
final class Translator
{
    /** @var array<string, array<string, string>> */
    private static array $cache = [];

    /**
     * @param array<string, string> $messages
     */
    private function __construct(
        public readonly string $locale,
        private readonly array $messages,
    ) {
    }

    public static function forLocale(string $locale, ?string $themeDir = null): self
    {
        $clean = preg_replace('/[^a-z]/', '', strtolower(trim($locale))) ?: 'tr';
        $dir = $themeDir !== null ? rtrim(str_replace('\\', '/', $themeDir), '/') : '';
        $cacheKey = $dir . '|' . $clean;

        if (!isset(self::$cache[$cacheKey])) {
            $messages = [];
            if ($dir !== '') {
                foreach (['tr', $clean] as $loc) {
                    $file = $dir . '/lang/' . $loc . '.php';
                    if (is_file($file)) {
                        $loaded = require $file;
                        if (is_array($loaded)) {
                            foreach ($loaded as $k => $v) {
                                if (is_string($k) && is_string($v)) {
                                    $messages[$k] = $v;
                                }
                            }
                        }
                    }
                }
            }
            self::$cache[$cacheKey] = $messages;
        }

        return new self($clean, self::$cache[$cacheKey]);
    }

    /**
     * @param array<string, string|int|float> $params
     */
    public function get(string $key, array $params = [], ?string $fallback = null): string
    {
        $text = $this->messages[$key] ?? ($fallback ?? $key);
        foreach ($params as $name => $val) {
            $text = str_replace('{' . $name . '}', (string) $val, $text);
        }

        return $text;
    }

    public static function clearCache(): void
    {
        self::$cache = [];
    }
}
