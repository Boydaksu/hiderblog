<?php

declare(strict_types=1);

namespace Core\Seo;

use Core\Database;
use Core\Enums\PostStatus;
use Core\Enums\TaxonomyType;
use Core\Event;

/**
 * Chunked XML Sitemap generator with multilingual hreflang alternates and indexability filtering.
 */
final class SitemapGenerator
{
    private ?bool $noindexColumn = null;

    public function __construct(
        private readonly Database $db,
        private readonly int $chunkSize = 1000,
    ) {}

    public function generateIndex(string $siteUrl): string
    {
        $base = rtrim($siteUrl, '/');
        $now = gmdate('c');

        $postCount = $this->sitemapPostQuery('post')->count();
        $pageCount = $this->sitemapPostQuery('page')->count();
        $taxCount = count($this->sitemapTaxonomies());

        $postChunks = max(1, (int) ceil($postCount / $this->chunkSize));
        $pageChunks = $pageCount > 0 ? (int) ceil($pageCount / $this->chunkSize) : 0;

        $entries = [];
        for ($i = 1; $i <= $postChunks; $i++) {
            $entries[] = sprintf(
                '  <sitemap><loc>%s</loc><lastmod>%s</lastmod></sitemap>',
                $this->xmlEscape($base . '/sitemap-posts-' . $i . '.xml'),
                $this->xmlEscape($now),
            );
        }
        for ($i = 1; $i <= $pageChunks; $i++) {
            $entries[] = sprintf(
                '  <sitemap><loc>%s</loc><lastmod>%s</lastmod></sitemap>',
                $this->xmlEscape($base . '/sitemap-pages-' . $i . '.xml'),
                $this->xmlEscape($now),
            );
        }
        if ($taxCount > 0) {
            $entries[] = sprintf(
                '  <sitemap><loc>%s</loc><lastmod>%s</lastmod></sitemap>',
                $this->xmlEscape($base . '/sitemap-taxonomies.xml'),
                $this->xmlEscape($now),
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
            . implode("\n", $entries) . "\n"
            . "</sitemapindex>\n";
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
            $siblings = $this->db->table('posts')
                ->select('lang', 'slug', 'translation_group_id')
                ->where('status', PostStatus::PUBLISHED->value)
                ->whereIn('translation_group_id', $groupIds)
                ->get();
            foreach ($siblings as $s) {
                $groupSiblings[(int) $s['translation_group_id']][(string) $s['lang']] = (string) $s['slug'];
            }
        }

        $urlNodes = [];
        foreach ($rows as $row) {
            $lang = (string) $row['lang'];
            $slug = (string) $row['slug'];
            $loc = $base . '/' . rawurlencode($lang) . '/' . ltrim($slug, '/');
            $lastmod = $this->toIso8601($row['updated_at'] ?? ($row['published_at'] ?? null));
            $gid = (int) ($row['translation_group_id'] ?? 0);

            $altLinks = '';
            $pairs = $gid > 0 ? ($groupSiblings[$gid] ?? []) : [];
            if (count($pairs) > 1) {
                foreach ($pairs as $altLang => $altSlug) {
                    $altLoc = $base . '/' . rawurlencode($altLang) . '/' . ltrim($altSlug, '/');
                    $altLinks .= sprintf(
                        "\n    <xhtml:link rel=\"alternate\" hreflang=\"%s\" href=\"%s\"/>",
                        $this->xmlEscape($altLang),
                        $this->xmlEscape($altLoc),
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
        foreach ($this->sitemapTaxonomies() as $row) {
            $segment = $row['type'] === TaxonomyType::TAG->value ? 'tag' : 'category';
            $loc = sprintf('%s/%s/%s/%s', $base, (string) $row['lang'], $segment, (string) $row['slug']);
            $urlNodes[] = sprintf(
                "  <url>\n    <loc>%s</loc>\n    <lastmod>%s</lastmod>\n  </url>",
                $this->xmlEscape($loc),
                $this->xmlEscape($this->toIso8601($row['last_published'] ?? null)),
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
     * @return list<array<string, mixed>>
     */
    private function sitemapTaxonomies(): array
    {
        $noindex = $this->hasNoindexColumn() ? ' AND p.robots_noindex = 0' : '';

        return $this->db->fetchAll(
            'SELECT t.type, t.lang, t.slug, MAX(p.published_at) AS last_published
             FROM taxonomies t
             JOIN post_taxonomies pt ON pt.taxonomy_id = t.id
             JOIN posts p ON p.id = pt.post_id AND p.status = ? AND p.lang = t.lang' . $noindex . '
             GROUP BY t.id, t.type, t.lang, t.slug
             ORDER BY t.type, t.lang, t.slug',
            [PostStatus::PUBLISHED->value],
        );
    }

    private function hasNoindexColumn(): bool
    {
        if ($this->noindexColumn === null) {
            try {
                $this->db->fetchAll('SELECT robots_noindex FROM posts WHERE 1 = 0');
                $this->noindexColumn = true;
            } catch (\Throwable) {
                $this->noindexColumn = false;
            }
        }

        return $this->noindexColumn;
    }

    private function toIso8601(mixed $dateStr): string
    {
        if (is_string($dateStr) && trim($dateStr) !== '') {
            $ts = strtotime($dateStr);
            if ($ts !== false) {
                return gmdate('c', $ts);
            }
        }

        return gmdate('c');
    }

    private function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
