<?php

declare(strict_types=1);

namespace Core\Support;

/**
 * Turkish- and multilingual-aware URL slug generator with uniqueness resolver.
 */
final class Slugger
{
    private const array CHAR_MAP = [
        'Ç' => 'c', 'ç' => 'c',
        'Ğ' => 'g', 'ğ' => 'g',
        'İ' => 'i', 'I' => 'i', 'ı' => 'i',
        'Ö' => 'o', 'ö' => 'o',
        'Ş' => 's', 'ş' => 's',
        'Ü' => 'u', 'ü' => 'u',
        'Â' => 'a', 'â' => 'a', 'Ä' => 'a', 'ä' => 'a', 'Á' => 'a', 'á' => 'a', 'À' => 'a', 'à' => 'a',
        'É' => 'e', 'é' => 'e', 'È' => 'e', 'è' => 'e', 'Ê' => 'e', 'ê' => 'e', 'Ë' => 'e', 'ë' => 'e',
        'Î' => 'i', 'î' => 'i', 'Ï' => 'i', 'ï' => 'i', 'Í' => 'i', 'í' => 'i',
        'Ó' => 'o', 'ó' => 'o', 'Ò' => 'o', 'ò' => 'o', 'Ô' => 'o', 'ô' => 'o',
        'Û' => 'u', 'û' => 'u', 'Ú' => 'u', 'ú' => 'u', 'Ù' => 'u', 'ù' => 'u',
        'Ñ' => 'n', 'ñ' => 'n', 'ß' => 'ss',
    ];

    /**
     * Converts any UTF-8 string into a clean URL-safe ASCII slug.
     */
    public static function slugify(string $text, string $fallback = 'icerik', int $maxLength = 180): string
    {
        $transliterated = strtr(trim($text), self::CHAR_MAP);
        $lower = strtolower($transliterated);
        $cleaned = preg_replace('/[^a-z0-9]+/', '-', $lower) ?? '';
        $trimmed = trim($cleaned, '-');

        if ($trimmed === '') {
            return $fallback;
        }

        if (strlen($trimmed) > $maxLength) {
            $trimmed = rtrim(substr($trimmed, 0, $maxLength), '-');
        }

        return $trimmed !== '' ? $trimmed : $fallback;
    }

    /**
     * Appends an incrementing suffix (-2, -3, ...) until $exists($candidate) returns false.
     *
     * @param callable(string): bool $exists
     */
    public static function unique(string $raw, callable $exists, string $fallback = 'icerik', int $maxLength = 180): string
    {
        $base = self::slugify($raw, $fallback, $maxLength);
        if (!$exists($base)) {
            return $base;
        }

        $counter = 2;
        while ($counter <= 500) {
            $suffix = '-' . $counter;
            $candidate = rtrim(substr($base, 0, max(1, $maxLength - strlen($suffix))), '-') . $suffix;
            if (!$exists($candidate)) {
                return $candidate;
            }
            $counter++;
        }

        return substr($base, 0, max(1, $maxLength - 9)) . '-' . bin2hex(random_bytes(4));
    }
}
