<?php

declare(strict_types=1);

namespace Core\Support;

/**
 * Folds Turkish text for case- and accent-insensitive matching:
 * "İstanbul", "ISTANBUL" and "istanbul" all become "istanbul"; "Işık" becomes "isik".
 */
final class TurkishFold
{
    public const array MAP = [
        'İ' => 'i', 'I' => 'i', 'ı' => 'i',
        'Ç' => 'c', 'ç' => 'c',
        'Ğ' => 'g', 'ğ' => 'g',
        'Ö' => 'o', 'ö' => 'o',
        'Ş' => 's', 'ş' => 's',
        'Ü' => 'u', 'ü' => 'u',
        'Â' => 'a', 'â' => 'a',
        'Î' => 'i', 'î' => 'i',
        'Û' => 'u', 'û' => 'u',
    ];

    public static function fold(string $text): string
    {
        return mb_strtolower(strtr($text, self::MAP), 'UTF-8');
    }

    /**
     * A LIKE pattern for "contains $term", with %, _ and ! escaped (use ESCAPE '!').
     *
     * When $fold is false (MySQL/MariaDB utf8mb4_unicode_ci), Turkish I/İ/ı are turned
     * into LIKE single-character wildcards (_) after escaping literal wildcards so that
     * dotless ı matches dotted i/İ/I consistently.
     */
    public static function containsPattern(string $term, bool $fold = true): string
    {
        if ($fold) {
            return '%' . self::escapeLike(self::fold($term)) . '%';
        }

        $normalized = strtr($term, ['İ' => 'i', 'I' => 'i', 'ı' => 'i']);
        $escaped = self::escapeLike($normalized);

        return '%' . strtr($escaped, ['i' => '_']) . '%';
    }

    /** Escapes %, _ and ! so the text matches itself in a LIKE … ESCAPE '!' pattern. */
    public static function escapeLike(string $text): string
    {
        return strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }
}
