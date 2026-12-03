<?php

declare(strict_types=1);

namespace Core\Seo;

use Core\Content\ContentRenderer;
use Core\Database;
use Core\Event;
use Core\Support\UtcDate;

/**
 * Schema.org JSON-LD @graph builder extracted from SeoEngine.
 */
final class JsonLdBuilder
{
    public function __construct(
        private readonly Database $db,
        private readonly ContentRenderer $renderer,
        private readonly string $defaultLocale = 'tr',
    ) {}

    /**
     * @param array<string, mixed> $post
     * @param array{category?: array<string, mixed>|null, image_url?: ?string, word_count?: int, description_fallback?: string} $options
     * @return array<string, mixed>
     */
    public function buildGraph(
        array $post,
        string $siteUrl,
        string $siteName,
        array $options = [],
    ): array {
        $base = rtrim($siteUrl, '/');
        $lang = (string) ($post['lang'] ?? $this->defaultLocale);
        $slug = (string) ($post['slug'] ?? '');
        $postUrl = $base . '/' . rawurlencode($lang) . '/' . ltrim($slug, '/');
        $canonical = !empty($post['canonical_url']) ? (string) $post['canonical_url'] : $postUrl;

        $orgId = $base . '/#organization';
        $webSiteId = $base . '/#website';
        $authorId = $base . '/#author-' . (int) ($post['author_id'] ?? 1);
        $breadcrumbId = $canonical . '#breadcrumb';

        $graph = [];

        // 1. Organization
        $orgNode = [
            '@type' => 'Organization',
            '@id' => $orgId,
            'name' => $siteName,
            'url' => $base . '/',
        ];
        if (!empty($options['logo_url'])) {
            $orgNode['logo'] = [
                '@type' => 'ImageObject',
                'url' => $this->absoluteUrl($base, (string) $options['logo_url']),
            ];
        }
        $graph[] = $orgNode;

        // 2. WebSite
        $graph[] = [
            '@type' => 'WebSite',
            '@id' => $webSiteId,
            'url' => $base . '/',
            'name' => $siteName,
            'inLanguage' => $lang,
            'publisher' => ['@id' => $orgId],
        ];

        // 3. BreadcrumbList
        $breadcrumbs = [
            [
                '@type' => 'ListItem',
                'position' => 1,
                'name' => $siteName,
                'item' => $base . '/' . $lang,
            ],
        ];
        $position = 2;
        if (isset($options['category']) && is_array($options['category'])) {
            $cat = $options['category'];
            $breadcrumbs[] = [
                '@type' => 'ListItem',
                'position' => $position++,
                'name' => (string) ($cat['name'] ?? ''),
                'item' => $base . '/' . $lang . '/category/' . (string) ($cat['slug'] ?? ''),
            ];
        }
        $breadcrumbs[] = [
            '@type' => 'ListItem',
            'position' => $position,
            'name' => (string) ($post['title'] ?? ''),
            'item' => $canonical,
        ];
        $graph[] = [
            '@type' => 'BreadcrumbList',
            '@id' => $breadcrumbId,
            'itemListElement' => $breadcrumbs,
        ];

        // 4. Author Person (E-E-A-T)
        $authorRow = $this->loadAuthor((int) ($post['author_id'] ?? 0));
        $personNode = [
            '@type' => 'Person',
            '@id' => $authorId,
            'name' => (string) ($authorRow['display_name'] ?? ($post['author_name'] ?? $siteName)),
        ];
        if (!empty($authorRow['author_slug'])) {
            $personNode['url'] = $base . '/' . rawurlencode($lang) . '/author/' . rawurlencode((string) $authorRow['author_slug']);
        }
        if (!empty($authorRow['bio'])) {
            $personNode['description'] = (string) $authorRow['bio'];
        }
        if (!empty($authorRow['avatar_url'])) {
            $personNode['image'] = $this->absoluteUrl($base, (string) $authorRow['avatar_url']);
        }
        $sameAs = $this->extractSocialSameAs($authorRow['social_links'] ?? null);
        if ($sameAs !== []) {
            $personNode['sameAs'] = $sameAs;
        }
        $graph[] = $personNode;

        // 5. WebPage + Primary Content Node (WebPage for static pages; WebPage + Article/NewsArticle/FAQPage/HowTo for posts)
        $isPage = ($post['type'] ?? 'post') === 'page';
        $schemaType = (string) ($post['schema_type'] ?? 'Article');
        $headline = !empty($post['seo_title']) ? (string) $post['seo_title'] : (string) ($post['title'] ?? '');
        $description = !empty($post['seo_description'])
            ? (string) $post['seo_description']
            : (!empty($post['tldr_summary']) ? (string) $post['tldr_summary'] : (string) ($post['excerpt'] ?? ''));
        if (trim($description) === '' && !empty($options['description_fallback'])) {
            $description = (string) $options['description_fallback'];
        }

        $publishedIso = $this->toIso8601($post['published_at'] ?? ($post['created_at'] ?? null));
        $modifiedIso = $this->toIso8601($post['updated_at'] ?? ($post['published_at'] ?? null));
        $effectiveImage = !empty($options['image_url'])
            ? $this->absoluteUrl($base, (string) $options['image_url'])
            : (!empty($options['default_image_url']) ? $this->absoluteUrl($base, (string) $options['default_image_url']) : null);

        $webPageNode = [
            '@type' => 'WebPage',
            '@id' => $canonical,
            'url' => $canonical,
            'name' => $headline,
            'inLanguage' => $lang,
            'isPartOf' => ['@id' => $webSiteId],
            'breadcrumb' => ['@id' => $breadcrumbId],
            'datePublished' => $publishedIso,
            'dateModified' => $modifiedIso,
        ];
        if ($description !== '') {
            $webPageNode['description'] = $description;
        }
        if ($effectiveImage !== null) {
            $webPageNode['primaryImageOfPage'] = ['@type' => 'ImageObject', 'url' => $effectiveImage];
        }
        $graph[] = $webPageNode;

        if (!$isPage) {
            $articleType = in_array($schemaType, ['Article', 'NewsArticle'], true) ? $schemaType : 'Article';
            $articleNode = [
                '@type' => $articleType,
                '@id' => $canonical . '#article',
                'isPartOf' => ['@id' => $webSiteId],
                'mainEntityOfPage' => ['@id' => $canonical],
                'headline' => $headline,
                'inLanguage' => $lang,
                'author' => ['@id' => $authorId],
                'publisher' => ['@id' => $orgId],
                'datePublished' => $publishedIso,
                'dateModified' => $modifiedIso,
            ];

            if ($description !== '') {
                $articleNode['description'] = $description;
            }
            if (!empty($post['tldr_summary'])) {
                $articleNode['abstract'] = (string) $post['tldr_summary'];
            }
            if (isset($options['word_count']) && $options['word_count'] > 0) {
                $articleNode['wordCount'] = $options['word_count'];
            }
            if ($effectiveImage !== null) {
                $articleNode['image'] = $effectiveImage;
            }
            $graph[] = $articleNode;
        }

        // Add specialized FAQPage or HowTo node when selected (or when FAQ blocks exist)
        $faqEntities = $this->extractFaqEntities($post);
        if (($schemaType === 'FAQPage' || $faqEntities !== []) && $faqEntities !== []) {
            $graph[] = [
                '@type' => 'FAQPage',
                '@id' => $canonical . '#faq',
                'mainEntity' => $faqEntities,
            ];
        }

        if ($schemaType === 'HowTo') {
            $steps = $this->extractHowToSteps($post);
            $howToNode = [
                '@type' => 'HowTo',
                '@id' => $canonical . '#howto',
                'name' => $headline,
                'inLanguage' => $lang,
            ];
            if ($description !== '') {
                $howToNode['description'] = $description;
            }
            if ($steps !== []) {
                $howToNode['step'] = $steps;
            }
            $graph[] = $howToNode;
        }

        $payload = [
            '@context' => 'https://schema.org',
            '@graph' => $graph,
        ];

        $filtered = Event::apply('seo.json_ld', $payload, $post);

        return is_array($filtered) ? $filtered : $payload;
    }

    /**
     * @param array<string, mixed> $post
     * @param array{category?: array<string, mixed>|null, image_url?: ?string, word_count?: int, description_fallback?: string} $options
     */
    public function renderScript(
        array $post,
        string $siteUrl,
        string $siteName,
        array $options = [],
    ): string {
        $graph = $this->buildGraph($post, $siteUrl, $siteName, $options);
        $json = json_encode(
            $graph,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP,
        );

        return '<script type="application/ld+json">' . ($json ?: '{}') . '</script>';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadAuthor(int $authorId): ?array
    {
        if ($authorId <= 0) {
            return null;
        }

        try {
            return $this->db->table('users')
                ->select('id', 'display_name', 'author_slug', 'bio', 'avatar_url', 'social_links')
                ->where('id', $authorId)
                ->first();
        } catch (\Throwable) {
            return $this->db->table('users')
                ->select('id', 'display_name', 'bio', 'avatar_url', 'social_links')
                ->where('id', $authorId)
                ->first();
        }
    }

    /**
     * @return list<string>
     */
    private function extractSocialSameAs(mixed $rawSocial): array
    {
        if (is_string($rawSocial) && trim($rawSocial) !== '') {
            $decoded = json_decode($rawSocial, true);
            $rawSocial = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($rawSocial)) {
            return [];
        }

        $urls = [];
        foreach ($rawSocial as $val) {
            if (is_string($val) && filter_var($val, FILTER_VALIDATE_URL) !== false) {
                $urls[] = $val;
            } elseif (is_array($val) && isset($val['url']) && is_string($val['url']) && filter_var($val['url'], FILTER_VALIDATE_URL) !== false) {
                $urls[] = $val['url'];
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array<string, mixed>>
     */
    private function extractFaqEntities(array $post): array
    {
        $pairs = [];

        $schemaData = $this->decodeJsonField($post['schema_data'] ?? null);
        if (isset($schemaData['faq']) && is_array($schemaData['faq'])) {
            foreach ($schemaData['faq'] as $item) {
                if (is_array($item) && !empty($item['question']) && !empty($item['answer'])) {
                    $pairs[] = ['q' => trim((string) $item['question']), 'a' => trim((string) $item['answer'])];
                }
            }
        }

        if (($post['content_format'] ?? '') === 'blocks') {
            $blocks = $this->decodeJsonField($post['content'] ?? null);
            foreach ($blocks as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'faq' && is_array($block['data'] ?? null)) {
                    $q = trim((string) ($block['data']['question'] ?? ''));
                    $a = trim((string) ($block['data']['answer'] ?? ''));
                    if ($q !== '' && $a !== '') {
                        $pairs[] = ['q' => $q, 'a' => $a];
                    }
                }
            }
        }

        $entities = [];
        foreach ($pairs as $pair) {
            $entities[] = [
                '@type' => 'Question',
                'name' => $pair['q'],
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => $pair['a'],
                ],
            ];
        }

        return $entities;
    }

    /**
     * @param array<string, mixed> $post
     * @return list<array<string, mixed>>
     */
    private function extractHowToSteps(array $post): array
    {
        $steps = [];
        $schemaData = $this->decodeJsonField($post['schema_data'] ?? null);

        if (isset($schemaData['steps']) && is_array($schemaData['steps'])) {
            $pos = 1;
            foreach ($schemaData['steps'] as $step) {
                if (is_string($step) && trim($step) !== '') {
                    $steps[] = ['@type' => 'HowToStep', 'position' => $pos++, 'text' => trim($step)];
                } elseif (is_array($step) && !empty($step['text'])) {
                    $steps[] = [
                        '@type' => 'HowToStep',
                        'position' => $pos++,
                        'name' => trim((string) ($step['name'] ?? '')),
                        'text' => trim((string) $step['text']),
                    ];
                }
            }
            return $steps;
        }

        $rendered = $this->renderer->render(
            (string) ($post['content'] ?? ''),
            (string) ($post['content_format'] ?? 'markdown'),
            ['apply_filters' => false, 'min_toc_headings' => 1],
        );

        $pos = 1;
        foreach ($rendered->tocItems as $item) {
            $steps[] = [
                '@type' => 'HowToStep',
                'position' => $pos++,
                'name' => $item->text,
                'text' => $item->text,
            ];
        }

        return $steps;
    }

    /**
     * @return array<mixed>
     */
    private function decodeJsonField(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function absoluteUrl(string $siteUrl, string $pathOrUrl): string
    {
        if (str_starts_with($pathOrUrl, 'http://') || str_starts_with($pathOrUrl, 'https://')) {
            return $pathOrUrl;
        }

        return $siteUrl . '/' . ltrim($pathOrUrl, '/');
    }

    private function toIso8601(mixed $dateStr): string
    {
        return UtcDate::toIso8601($dateStr);
    }
}
