<?php

declare(strict_types=1);

namespace Core\Seo;

use Core\Database;
use Core\Enums\PostStatus;
use Core\Enums\TaxonomyType;
use Core\Event;
use Core\Support\UtcDate;
use Throwable;

/**
 * Chunked XML Sitemap generator with multilingual hreflang alternates and indexability filtering.
 */
final class SitemapGenerator
{
    private ?bool $noindexColumn = null;
    private ?bool $authorSlugColumn = null;

    public function __construct(
        private readonly Database $db,
        private readonly int $chunkSize = 1000,
        private readonly string $defaultLocale = 'tr',
    ) {}

    public function generateIndex(string $siteUrl): string
    {
        $base = rtrim($siteUrl, '/');
        $fallbackNow = gmdate('c');

        $postStats = $this->postStats('post');
        $pageStats = $this->postStats('page');
        $taxStats = $this->taxonomyStats();

        $postChunks = $postStats['count'] > 0 ? (int) ceil($postStats['count'] / $this->chunkSize) : 0;
        $pageChunks = $pageStats['count'] > 0 ? (int) ceil($pageStats['count'] / $this->chunkSize) : 0;
        $postLastmod = $postStats['last_mod'] !== null ? UtcDate::toIso8601($postStats['last_mod']) : $fallbackNow;
        $pageLastmod = $pageStats['last_mod'] !== null ? UtcDate::toIso8601($pageStats['last_mod']) : $fallbackNow;
        $taxLastmod = $taxStats['last_mod'] !== null ? UtcDate::toIso8601($taxStats['last_mod']) : $fallbackNow;

        $entries = [];
        for ($i = 1; $i <= $postChunks; $i++) {
            $entries[] = sprintf(
                '  <sitemap><loc>%s</loc><lastmod>%s</lastmod></sitemap>',
                $this->xmlEscape($base . '/sitemap-posts-' . $i . '.xml'),
                $this->xmlEscape($postLastmod),
            );
        }
        for ($i = 1; $i <= $pageChunks; $i++) {
            $entries[] = sprintf(
                '  <sitemap><loc>%s</loc><lastmod>%s</lastmod></sitemap>',
                $this->xmlEscape($base . '/sitemap-pages-' . $i . '.xml'),
                $this->xmlEscape($pageLastmod),
            );
        }
        if ($taxStats['count'] > 0 || $postChunks > 0) {
            $entries[] = sprintf(
                '  <sitemap><loc>%s</loc><lastmod>%s</lastmod></sitemap>',
                $this->xmlEscape($base . '/sitemap-taxonomies.xml'),
                $this->xmlEscape($taxLastmod),
            );
        }

        $filteredEntries = Event::apply('seo.sitemap_entries', $entries, $base);
        if (is_array($filteredEntries)) {
            $entries = array_values(array_filter(
                $filteredEntries,
                static fn(mixed $item): bool => is_string($item) && trim($item) !== '',
            ));
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . implode("\n", $entries) . ($entries !== [] ? "\n" : '')
            . "</sitemapindex>\n";
    }

    public function hasPage(string $type = 'post', int $page = 1): bool
    {
        if ($page < 1) {
            return false;
        }
        $safeType = $type === 'page' ? 'page' : 'post';
        $count = $this->sitemapPostQuery($safeType)->count();
        if ($count === 0) {
            return $page === 1;
        }

        return $page <= (int) ceil($count / $this->chunkSize);
    }

    public function generatePosts(string $siteUrl, string $type = 'post', int $page = 1): string
    {
        $base = rtrim($siteUrl, '/');
        $safeType = $type === 'page' ? 'page' : 'post';
        $safePage = max(1, $page);

        $policy = new IndexabilityPolicy($base);
        $rows = array_values(array_filter(
            $this->sitemapPostQuery($safeType)
                ->select('id', 'lang', 'slug', 'status', 'canonical_url', 'translation_group_id', 'updated_at', 'published_at')
                ->orderBy('id', 'ASC')
                ->forPage($safePage, $this->chunkSize)
                ->get(),
            static fn(array $r): bool => $policy->forPost($r)['in_sitemap'],
        ));

        $groupIds = array_values(array_unique(array_filter(
            array_map(static fn(array $r): int => (int) ($r['translation_group_id'] ?? 0), $rows),
            static fn(int $gid): bool => $gid > 0,
        )));

        $groupSiblings = [];
        if ($groupIds !== []) {
            foreach (array_chunk($groupIds, 450) as $chunkIds) {
                $sq = $this->db->table('posts')
                    ->select('lang', 'slug', 'status', 'canonical_url', 'translation_group_id')
                    ->where('status', PostStatus::PUBLISHED->value)
                    ->whereIn('translation_group_id', $chunkIds);
                if ($this->hasNoindexColumn()) {
                    $sq->where('robots_noindex', 0);
                }
                foreach ($sq->get() as $s) {
                    if ($policy->forPost($s)['in_sitemap']) {
                        $groupSiblings[(int) $s['translation_group_id']][(string) $s['lang']] = (string) $s['slug'];
                    }
                }
            }
        }

        $urlNodes = [];
        foreach ($rows as $row) {
            $lang = (string) $row['lang'];
            $slug = (string) $row['slug'];
            $loc = $base . '/' . rawurlencode($lang) . '/' . rawurlencode(ltrim($slug, '/'));
            $lastmod = UtcDate::toIso8601($row['updated_at'] ?? ($row['published_at'] ?? null));
            $gid = (int) ($row['translation_group_id'] ?? 0);

            $altLinks = '';
            $pairs = $gid > 0 ? ($groupSiblings[$gid] ?? []) : [];
            if (count($pairs) > 1) {
                foreach ($pairs as $altLang => $altSlug) {
                    $altLoc = $base . '/' . rawurlencode($altLang) . '/' . rawurlencode(ltrim($altSlug, '/'));
                    $altLinks .= sprintf(
                        "\n    <xhtml:link rel=\"alternate\" hreflang=\"%s\" href=\"%s\"/>",
                        $this->xmlEscape($altLang),
                        $this->xmlEscape($altLoc),
                    );
                }
                if (isset($pairs[$this->defaultLocale])) {
                    $defaultLoc = $base . '/' . rawurlencode($this->defaultLocale) . '/' . rawurlencode(ltrim($pairs[$this->defaultLocale], '/'));
                    $altLinks .= sprintf(
                        "\n    <xhtml:link rel=\"alternate\" hreflang=\"x-default\" href=\"%s\"/>",
                        $this->xmlEscape($defaultLoc),
                    );
                }
            }

            $urlNodes[] = sprintf(
                "  <url>\n    <loc>%s</loc>\n    <lastmod>%s</lastmod>%s\n  </url>",
                $this->xmlEscape($loc),
                $this->xmlEscape($lastmod),
                $altLinks,
            );
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\" xmlns:xhtml=\"http://www.w3.org/1999/xhtml\">\n"
            . implode("\n", $urlNodes) . ($urlNodes !== [] ? "\n" : '')
            . "</urlset>\n";
    }

    public function generateTaxonomies(string $siteUrl): string
    {
        $base = rtrim($siteUrl, '/');
        $urlNodes = [];

        foreach ($this->sitemapHomepages() as $hp) {
            $loc = $base . '/' . rawurlencode((string) $hp['lang']);
            $urlNodes[] = sprintf(
                "  <url>\n    <loc>%s</loc>\n    <lastmod>%s</lastmod>\n  </url>",
                $this->xmlEscape($loc),
                $this->xmlEscape(UtcDate::toIso8601($hp['last_mod'] ?? null)),
            );
        }

        foreach ($this->sitemapTaxonomies() as $row) {
            $segment = $row['type'] === TaxonomyType::TAG->value ? 'tag' : 'category';
            $loc = sprintf(
                '%s/%s/%s/%s',
                $base,
                rawurlencode((string) $row['lang']),
                $segment,
                rawurlencode((string) $row['slug']),
            );
            $urlNodes[] = sprintf(
                "  <url>\n    <loc>%s</loc>\n    <lastmod>%s</lastmod>\n  </url>",
                $this->xmlEscape($loc),
                $this->xmlEscape(UtcDate::toIso8601($row['last_mod'] ?? null)),
            );
        }

        foreach ($this->sitemapSeries() as $sr) {
            $loc = sprintf('%s/%s/series/%s', $base, rawurlencode((string) $sr['lang']), rawurlencode((string) $sr['slug']));
            $urlNodes[] = sprintf(
                "  <url>\n    <loc>%s</loc>\n    <lastmod>%s</lastmod>\n  </url>",
                $this->xmlEscape($loc),
                $this->xmlEscape(UtcDate::toIso8601($sr['last_mod'] ?? null)),
            );
        }

        foreach ($this->sitemapAuthors() as $au) {
            $loc = sprintf('%s/%s/author/%s', $base, rawurlencode((string) $au['lang']), rawurlencode((string) $au['author_slug']));
            $urlNodes[] = sprintf(
                "  <url>\n    <loc>%s</loc>\n    <lastmod>%s</lastmod>\n  </url>",
                $this->xmlEscape($loc),
                $this->xmlEscape(UtcDate::toIso8601($au['last_mod'] ?? null)),
            );
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n"
            . implode("\n", $urlNodes) . ($urlNodes !== [] ? "\n" : '')
            . "</urlset>\n";
    }

    private function sitemapPostQuery(string $type): Database\QueryBuilder
    {
        $q = $this->db->table('posts')->where('type', $type)->where('status', PostStatus::PUBLISHED->value);
        if ($this->hasNoindexColumn()) {
            $q->where('robots_noindex', 0);
        }

        return $q;
    }

    /**
     * @return array{count: int, last_mod: ?string}
     */
    private function postStats(string $type): array
    {
        $noindex = $this->hasNoindexColumn() ? ' AND robots_noindex = 0' : '';
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS cnt, MAX(COALESCE(updated_at, published_at)) AS last_mod FROM posts WHERE type = ? AND status = ?' . $noindex,
            [$type, PostStatus::PUBLISHED->value],
        );

        return [
            'count' => (int) ($row['cnt'] ?? 0),
            'last_mod' => isset($row['last_mod']) && is_string($row['last_mod']) && $row['last_mod'] !== '' ? $row['last_mod'] : null,
        ];
    }

    /**
     * @return array{count: int, last_mod: ?string}
     */
    private function taxonomyStats(): array
    {
        $noindex = $this->hasNoindexColumn() ? ' AND p.robots_noindex = 0' : '';
        $row = $this->db->fetchOne(
            'SELECT COUNT(DISTINCT t.id) AS cnt, MAX(COALESCE(p.updated_at, p.published_at)) AS last_mod
             FROM taxonomies t
             JOIN post_taxonomies pt ON pt.taxonomy_id = t.id
             JOIN posts p ON p.id = pt.post_id AND p.type = ? AND p.status = ? AND p.lang = t.lang' . $noindex,
            ['post', PostStatus::PUBLISHED->value],
        );

        return [
            'count' => (int) ($row['cnt'] ?? 0),
            'last_mod' => isset($row['last_mod']) && is_string($row['last_mod']) && $row['last_mod'] !== '' ? $row['last_mod'] : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sitemapHomepages(): array
    {
        $noindex = $this->hasNoindexColumn() ? ' AND robots_noindex = 0' : '';

        return $this->db->fetchAll(
            'SELECT lang, MAX(COALESCE(updated_at, published_at)) AS last_mod
             FROM posts
             WHERE type = ? AND status = ?' . $noindex . '
             GROUP BY lang
             ORDER BY lang ASC',
            ['post', PostStatus::PUBLISHED->value],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sitemapTaxonomies(): array
    {
        $noindex = $this->hasNoindexColumn() ? ' AND p.robots_noindex = 0' : '';

        return $this->db->fetchAll(
            'SELECT t.type, t.lang, t.slug, MAX(COALESCE(p.updated_at, p.published_at)) AS last_mod
             FROM taxonomies t
             JOIN post_taxonomies pt ON pt.taxonomy_id = t.id
             JOIN posts p ON p.id = pt.post_id AND p.type = ? AND p.status = ? AND p.lang = t.lang' . $noindex . '
             GROUP BY t.id, t.type, t.lang, t.slug
             ORDER BY t.type, t.lang, t.slug',
            ['post', PostStatus::PUBLISHED->value],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sitemapSeries(): array
    {
        $noindex = $this->hasNoindexColumn() ? ' AND p.robots_noindex = 0' : '';

        try {
            return $this->db->fetchAll(
                'SELECT s.slug, p.lang, MAX(COALESCE(p.updated_at, p.published_at)) AS last_mod
                 FROM series s
                 JOIN posts p ON p.series_id = s.id AND p.type = ? AND p.status = ?' . $noindex . '
                 GROUP BY s.id, s.slug, p.lang
                 ORDER BY p.lang, s.slug',
                ['post', PostStatus::PUBLISHED->value],
            );
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sitemapAuthors(): array
    {
        if (!$this->hasAuthorSlugColumn()) {
            return [];
        }

        $noindex = $this->hasNoindexColumn() ? ' AND p.robots_noindex = 0' : '';

        try {
            return $this->db->fetchAll(
                'SELECT u.author_slug, p.lang, MAX(COALESCE(p.updated_at, p.published_at)) AS last_mod
                 FROM users u
                 JOIN posts p ON p.author_id = u.id AND p.type = ? AND p.status = ?' . $noindex . "
                 WHERE u.author_slug IS NOT NULL AND u.author_slug <> ''
                 GROUP BY u.id, u.author_slug, p.lang
                 ORDER BY p.lang, u.author_slug",
                ['post', PostStatus::PUBLISHED->value],
            );
        } catch (Throwable) {
            return [];
        }
    }

    private function hasNoindexColumn(): bool
    {
        if ($this->noindexColumn === null) {
            try {
                $this->db->fetchAll('SELECT robots_noindex FROM posts WHERE 1 = 0');
                $this->noindexColumn = true;
            } catch (Throwable) {
                $this->noindexColumn = false;
            }
        }

        return $this->noindexColumn;
    }

    private function hasAuthorSlugColumn(): bool
    {
        if ($this->authorSlugColumn === null) {
            try {
                $this->db->fetchAll('SELECT author_slug FROM users WHERE 1 = 0');
                $this->authorSlugColumn = true;
            } catch (Throwable) {
                $this->authorSlugColumn = false;
            }
        }

        return $this->authorSlugColumn;
    }

    private function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
