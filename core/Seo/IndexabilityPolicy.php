<?php

declare(strict_types=1);

namespace Core\Seo;

use Core\Enums\PostStatus;

/**
 * One place that decides canonical URL, robots directive and sitemap eligibility, so the page
 * head, the sitemap and archives can never disagree.
 *
 * Rules:
 *  - Posts: indexable only when published and not marked noindex. A custom canonical that points
 *    elsewhere keeps the page crawlable but leaves it out of the sitemap (the other URL is the one
 *    that should be indexed).
 *  - Paginated archives: page N > 1 is canonical to itself (?page=N), never to page 1, so deep
 *    posts stay discoverable. Empty archives are noindex; pages past the end are 404.
 */
final class IndexabilityPolicy
{
    public const string INDEX = 'index, follow';
    public const string NOINDEX = 'noindex, follow';
    /** Whole site hidden before launch (SEO setting "Arama motorlarından gizle"). */
    public const string HIDDEN = 'noindex, nofollow';

    public function __construct(
        private readonly string $siteUrl,
        private readonly bool $siteHidden = false,
    ) {}

    /**
     * @param array<string, mixed> $post
     * @return array{canonical: string, robots: string, in_sitemap: bool}
     */
    public function forPost(array $post): array
    {
        $self = $this->postUrl((string) ($post['lang'] ?? ''), (string) ($post['slug'] ?? ''));
        $custom = trim((string) ($post['canonical_url'] ?? ''));
        $canonical = $custom !== '' ? $custom : $self;

        $published = ($post['status'] ?? '') === PostStatus::PUBLISHED->value;
        $noindex = !$published || (int) ($post['robots_noindex'] ?? 0) === 1;

        return [
            'canonical' => $canonical,
            'robots' => $this->siteHidden ? self::HIDDEN : ($noindex ? self::NOINDEX : self::INDEX),
            'in_sitemap' => !$this->siteHidden && !$noindex && self::sameUrl($canonical, $self),
        ];
    }

    /**
     * @param string $path site-relative archive path, e.g. "/tr/category/php"
     * @return array{canonical: string, robots: string, status: int, title_suffix: string}
     */
    public function forArchive(string $path, int $page, int $lastPage, int $total, string $lang = 'tr'): array
    {
        $page = max(1, $page);
        $outOfRange = $page > 1 && $page > max(1, $lastPage);

        return [
            'canonical' => $this->siteUrl . $path . ($page > 1 ? '?page=' . $page : ''),
            'robots' => $this->siteHidden ? self::HIDDEN : ($total === 0 ? self::NOINDEX : self::INDEX),
            'status' => $outOfRange ? 404 : 200,
            'title_suffix' => $page > 1 ? ($lang === 'en' ? ' – Page ' . $page : ' – Sayfa ' . $page) : '',
        ];
    }

    public function postUrl(string $lang, string $slug): string
    {
        return $this->siteUrl . '/' . $lang . '/' . $slug;
    }

    private static function sameUrl(string $a, string $b): bool
    {
        $norm = static fn(string $u): string => rtrim(strtolower(preg_replace('#^https?://#i', '', $u) ?? $u), '/');

        return $norm($a) === $norm($b);
    }
}
