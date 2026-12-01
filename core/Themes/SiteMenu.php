<?php

declare(strict_types=1);

namespace Core\Themes;

use Core\Database;
use InvalidArgumentException;

/**
 * The site's primary navigation menu, edited in the admin panel.
 *
 * Stored as one small settings value (single writer, a few dozen items at most).
 * When no menu is defined, the theme falls back to the top categories.
 */
final class SiteMenu
{
    public const string SETTING_KEY = 'menu_primary';
    public const int MAX_ITEMS = 20;

    public function __construct(private readonly Database $db) {}

    /**
     * All items as stored (for the admin editor).
     *
     * @return list<array{label: string, url: string, lang: string}>
     */
    public function items(): array
    {
        $raw = $this->db->fetchColumn('SELECT setting_value FROM settings WHERE setting_key = ?', [self::SETTING_KEY]);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $item) {
            if (is_array($item) && isset($item['label'], $item['url'])) {
                $out[] = ['label' => (string) $item['label'], 'url' => (string) $item['url'], 'lang' => (string) ($item['lang'] ?? '')];
            }
        }

        return $out;
    }

    /**
     * Items shown for one language ("" = all languages).
     *
     * @return list<array{label: string, href: string}>
     */
    public function forLang(string $lang): array
    {
        $out = [];
        foreach ($this->items() as $item) {
            if ($item['lang'] === '' || $item['lang'] === $lang) {
                $out[] = ['label' => $item['label'], 'href' => $item['url']];
            }
        }

        return $out;
    }

    /**
     * Validates and stores the full menu (rows with an empty label and URL are dropped).
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $locales
     */
    public function save(array $rows, array $locales): void
    {
        $clean = [];
        foreach ($rows as $row) {
            $label = trim((string) ($row['label'] ?? ''));
            $url = trim((string) ($row['url'] ?? ''));
            $lang = trim((string) ($row['lang'] ?? ''));
            if ($label === '' && $url === '') {
                continue;
            }
            if ($label === '' || mb_strlen($label) > 60) {
                throw new InvalidArgumentException('Menü öğesi adı 1–60 karakter olmalı.');
            }
            if (!self::isSafeUrl($url)) {
                throw new InvalidArgumentException(sprintf('"%s" için bağlantı "/" ile başlayan bir site yolu ya da http(s) adresi olmalı.', $label));
            }
            if ($lang !== '' && !in_array($lang, $locales, true)) {
                $lang = '';
            }
            $clean[] = ['label' => $label, 'url' => $url, 'lang' => $lang];
        }
        if (count($clean) > self::MAX_ITEMS) {
            throw new InvalidArgumentException('Menüde en fazla ' . self::MAX_ITEMS . ' öğe olabilir.');
        }

        $this->db->table('settings')->upsert(
            ['setting_key' => self::SETTING_KEY, 'setting_value' => (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'autoload' => 1],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    public static function isSafeUrl(string $url): bool
    {
        if (strlen($url) > 500 || preg_match('/[\s<>"\']/', $url) === 1) {
            return false;
        }

        return (str_starts_with($url, '/') && !str_starts_with($url, '//'))
            || preg_match('#^https?://[^/\s]+#i', $url) === 1;
    }
}
