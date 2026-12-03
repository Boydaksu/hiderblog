<?php

declare(strict_types=1);

namespace Core;

use Core\Content\ContentAccessDecision;
use Core\Content\ContentLocker;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Enums\TaxonomyType;
use Core\Security\SafeHttpClient;
use Core\Security\SafetyFlags;
use Core\Seo\IndexabilityPolicy;
use Core\Seo\JsonLdBuilder;
use Core\Seo\SitemapGenerator;
use Core\Support\UtcDate;
use InvalidArgumentException;
use Throwable;

/**
 * 2026 SEO & GEO (Generative Engine Optimization) Engine.
 *
 * Features:
 *  - Unified JSON-LD @graph (Organization, WebSite, BreadcrumbList, E-E-A-T Person, Article/FAQPage/HowTo/NewsArticle)
 *  - Dynamic /llms.txt and clean AI-bot Markdown endpoints (Accept: text/markdown or .md)
 *  - Chunked XML Sitemaps with multilingual hreflang alternates
 *  - IndexNow virtual /{key}.txt verification & non-blocking publish/update ping
 *  - Automatic 301/410 Redirect Manager & 404 Hunter
 *  - Smart Internal Linking Assistant for editors
 */
final class SeoEngine
{
    public const int SITEMAP_CHUNK_SIZE = 1000;

    private const array STOPWORDS = [
        // Turkish
        've', 'veya', 'ile', 'icin', 'için', 'bir', 'bu', 'şu', 'su', 'da', 'de', 'ki', 'mi', 'mu', 'mı',
        'mü', 'ne', 'nasıl', 'nasil', 'neden', 'gibi', 'daha', 'çok', 'cok', 'en', 'her', 'ama', 'fakat',
        'ancak', 'olarak', 'olan', 'olanlar', 'üzerine', 'uzerine', 'hakkında', 'hakkinda', 'sonra', 'önce',
        'once', 'kadar', 'göre', 'gore', 'tüm', 'tum', 'böyle', 'boyle', 'ya', 'hem', 'ise', 'var', 'yok',
        // English
        'the', 'and', 'for', 'with', 'that', 'this', 'from', 'your', 'have', 'are', 'was', 'were', 'will',
        'into', 'about', 'what', 'when', 'where', 'which', 'how', 'why', 'not', 'but', 'all', 'can', 'you',
        'our', 'their', 'has', 'had', 'been', 'more', 'most', 'use', 'using', 'guide',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    private bool $suspendIndexNow = false;

    public string $siteUrl {
        get => rtrim($this->setting('site_url', $this->config->baseUrl ?: 'http://localhost'), '/');
    }

    public string $siteName {
        get => $this->setting('site_name', $this->config->appName);
    }

    public string $indexNowKey {
        get => trim($this->setting('indexnow_key', $this->config->string('seo.indexnow_key', '')));
    }

    public bool $isLlmsTxtEnabled {
        get => $this->setting('llms_txt_enabled', $this->config->bool('seo.llms_txt', true) ? '1' : '0') === '1';
    }

    /** Pre-launch switch: robots.txt closes the site and every page carries noindex. */
    public bool $isHiddenFromSearch {
        get => $this->setting('seo_hide_from_search', '0') === '1';
    }

    public bool $isMarkdownEndpointEnabled {
        get => $this->setting('markdown_endpoint', $this->config->bool('seo.markdown_endpoint', true) ? '1' : '0') === '1';
    }

    private readonly SafeHttpClient $safeHttp;

    private readonly SitemapGenerator $sitemapGenerator;

    private readonly JsonLdBuilder $jsonLdBuilder;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly ContentRenderer $renderer,
        private readonly ?ContentLocker $locker = null,
        ?SafeHttpClient $safeHttp = null,
        private readonly ?ThemeManager $themes = null,
    ) {
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
        $this->sitemapGenerator = new SitemapGenerator($this->db, self::SITEMAP_CHUNK_SIZE);
        $this->jsonLdBuilder = new JsonLdBuilder($this->db, $this->renderer, $this->config->defaultLocale);
    }

    // ========================================================================
    // 1. Unified JSON-LD @graph & Meta / hreflang Head Tags
    // ========================================================================

    /**
     * Builds a unified Schema.org @graph array for a post/page.
     *
     * @param array<string, mixed> $post
     * @param array{category?: array<string, mixed>|null, image_url?: ?string, word_count?: int} $options
     * @return array<string, mixed>
     */
    public function buildJsonLdGraph(array $post, array $options = []): array
    {
        return $this->jsonLdBuilder->buildGraph($post, $this->siteUrl, $this->siteName, $this->enrichJsonLdOptions($options));
    }

    /**
     * Renders an XSS-safe <script type="application/ld+json"> tag.
     *
     * @param array<string, mixed> $post
     * @param array{category?: array<string, mixed>|null, image_url?: ?string, word_count?: int} $options
     */
    public function renderJsonLdScript(array $post, array $options = []): string
    {
        return $this->jsonLdBuilder->renderScript($post, $this->siteUrl, $this->siteName, $this->enrichJsonLdOptions($options));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function enrichJsonLdOptions(array $options): array
    {
        $defaultOg = trim($this->setting('default_og_image', ''));
        $logo = trim($this->setting('theme_logo_url', ''));
        if ($logo === '') {
            $logo = $defaultOg;
        }
        if ($logo !== '' && empty($options['logo_url'])) {
            $options['logo_url'] = $this->absoluteUrl($logo);
        }
        if ($defaultOg !== '' && empty($options['default_image_url'])) {
            $options['default_image_url'] = $this->absoluteUrl($defaultOg);
        }

        return $options;
    }

    /**
     * Renders complete SEO head tags: <title>, meta description, canonical, hreflang alternates, OG/Twitter, and JSON-LD.
     *
     * @param array<string, mixed> $post
     * @param array{category?: array<string, mixed>|null, image_url?: ?string, word_count?: int} $options
     */
    public function renderHeadTags(array $post, array $options = []): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $lang = (string) ($post['lang'] ?? $this->config->defaultLocale);
        $slug = (string) ($post['slug'] ?? '');
        $title = !empty($post['seo_title']) ? (string) $post['seo_title'] : ((string) ($post['title'] ?? '') . ' | ' . $this->siteName);
        $description = !empty($post['seo_description'])
            ? (string) $post['seo_description']
            : (!empty($post['tldr_summary']) ? (string) $post['tldr_summary'] : (string) ($post['excerpt'] ?? ''));
        if (trim($description) === '' && !empty($options['description_fallback'])) {
            $description = (string) $options['description_fallback'];
        }
        $decision = $this->indexability()->forPost($post);
        $canonical = $decision['canonical'];
        $robots = $this->isHiddenFromSearch ? IndexabilityPolicy::HIDDEN : $decision['robots'];

        $tags = [
            '<title>' . $e($title) . '</title>',
            '<link rel="canonical" href="' . $e($canonical) . '">',
        ];
        if ($robots !== IndexabilityPolicy::INDEX) {
            $tags[] = '<meta name="robots" content="' . $e($robots) . '">';
        }

        if ($description !== '') {
            $tags[] = '<meta name="description" content="' . $e(mb_substr($description, 0, 320)) . '">';
        }

        // Multilingual hreflang alternates from translation_group_id
        /** @var array<string, array<string, mixed>> $translations */
        $translations = is_array($post['translations'] ?? null) ? $post['translations'] : [];
        if (count($translations) > 1) {
            foreach ($translations as $tLang => $tRow) {
                if (($tRow['status'] ?? 'published') !== PostStatus::PUBLISHED->value) {
                    continue;
                }
                $href = $this->postUrl((string) $tLang, (string) ($tRow['slug'] ?? ''));
                $tags[] = sprintf('<link rel="alternate" hreflang="%s" href="%s">', $e((string) $tLang), $e($href));
            }
            $defaultLoc = $this->config->defaultLocale;
            if (isset($translations[$defaultLoc])) {
                $defaultHref = $this->postUrl($defaultLoc, (string) ($translations[$defaultLoc]['slug'] ?? ''));
                $tags[] = sprintf('<link rel="alternate" hreflang="x-default" href="%s">', $e($defaultHref));
            }
        }

        // OpenGraph & Twitter cards
        $isPage = ($post['type'] ?? 'post') === 'page';
        $tags[] = '<meta property="og:type" content="' . ($isPage ? 'website' : 'article') . '">';
        $tags[] = '<meta property="og:site_name" content="' . $e($this->siteName) . '">';
        $tags[] = '<meta property="og:locale" content="' . $e(self::ogLocale($lang)) . '">';
        if (!$isPage) {
            if (!empty($post['published_at'])) {
                $tags[] = '<meta property="article:published_time" content="' . $e($this->toIso8601($post['published_at'])) . '">';
            }
            if (!empty($post['updated_at'])) {
                $tags[] = '<meta property="article:modified_time" content="' . $e($this->toIso8601($post['updated_at'])) . '">';
            }
            foreach ((is_array($post['taxonomies'] ?? null) ? $post['taxonomies'] : []) as $tax) {
                $prop = ($tax['type'] ?? '') === 'tag' ? 'article:tag' : 'article:section';
                $tags[] = '<meta property="' . $prop . '" content="' . $e((string) ($tax['name'] ?? '')) . '">';
            }
        }
        $tags[] = '<meta property="og:title" content="' . $e($title) . '">';
        $tags[] = '<meta property="og:url" content="' . $e($canonical) . '">';
        if ($description !== '') {
            $tags[] = '<meta property="og:description" content="' . $e(mb_substr($description, 0, 300)) . '">';
        }
        $imageCandidate = !empty($options['image_url'])
            ? (string) $options['image_url']
            : trim($this->setting('default_og_image', ''));
        if ($imageCandidate !== '') {
            $imgAbs = $this->absoluteUrl($imageCandidate);
            $tags[] = '<meta property="og:image" content="' . $e($imgAbs) . '">';
            if (!empty($options['image_url']) && !empty($options['og_image_width'])) {
                $tags[] = '<meta property="og:image:width" content="' . (int) $options['og_image_width'] . '">';
            }
            if (!empty($options['image_url']) && !empty($options['og_image_height'])) {
                $tags[] = '<meta property="og:image:height" content="' . (int) $options['og_image_height'] . '">';
            }
            $tags[] = '<meta name="twitter:card" content="summary_large_image">';
            $tags[] = '<meta name="twitter:image" content="' . $e($imgAbs) . '">';
        } else {
            $tags[] = '<meta name="twitter:card" content="summary">';
        }

        // Advertise clean Markdown alternate for AI crawlers when enabled
        if ($this->isMarkdownEndpointEnabled) {
            $tags[] = '<link rel="alternate" type="text/markdown" href="' . $e($this->postUrl($lang, $slug) . '.md') . '">';
        }

        $tags[] = '<link rel="alternate" type="application/rss+xml" title="' . $e($this->siteName) . ' RSS" href="' . $e($this->siteUrl . '/' . $lang . '/feed.xml') . '">';
        $tags[] = '<link rel="alternate" type="application/feed+json" title="' . $e($this->siteName) . ' JSON Feed" href="' . $e($this->siteUrl . '/' . $lang . '/feed.json') . '">';

        $tags[] = $this->renderJsonLdScript($post, $options);

        return implode("\n", $tags);
    }

    /**
     * Head tags for list pages (home, category, tag, author, series, search): title, description,
     * canonical, robots, hreflang, Open Graph/Twitter and a JSON-LD @graph. The one place archive
     * SEO is decided, like renderHeadTags() for posts.
     *
     * @param array{
     *   title: string, description?: string, canonical: string, robots?: string, lang: string,
     *   kind: 'home'|'collection'|'profile'|'search', name?: string, image_url?: ?string,
     *   breadcrumbs?: list<array{name: string, url: string}>, alternates?: array<string, string>,
     *   items?: list<array<string, mixed>>, person?: array<string, mixed>
     * } $page
     */
    public function renderArchiveHeadTags(array $page): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $lang = $page['lang'];
        $title = $page['title'];
        $canonical = $page['canonical'];
        $description = trim((string) ($page['description'] ?? ''));
        $robots = $this->isHiddenFromSearch
            ? IndexabilityPolicy::HIDDEN
            : (string) ($page['robots'] ?? IndexabilityPolicy::INDEX);
        $kind = $page['kind'];

        $tags = ['<title>' . $e($title) . '</title>'];
        if ($description !== '') {
            $tags[] = '<meta name="description" content="' . $e(mb_substr($description, 0, 320)) . '">';
        }
        if ($kind !== 'search') {
            $tags[] = '<link rel="canonical" href="' . $e($canonical) . '">';
        }
        if ($robots !== IndexabilityPolicy::INDEX) {
            $tags[] = '<meta name="robots" content="' . $e($robots) . '">';
        }
        foreach (($page['alternates'] ?? []) as $altLang => $href) {
            $tags[] = sprintf('<link rel="alternate" hreflang="%s" href="%s">', $e((string) $altLang), $e($href));
        }
        if (($page['alternates'] ?? []) !== [] && isset($page['alternates'][$this->config->defaultLocale])) {
            $tags[] = sprintf('<link rel="alternate" hreflang="x-default" href="%s">', $e($page['alternates'][$this->config->defaultLocale]));
        }

        $tags[] = '<meta property="og:type" content="' . ($kind === 'profile' ? 'profile' : 'website') . '">';
        $tags[] = '<meta property="og:site_name" content="' . $e($this->siteName) . '">';
        $tags[] = '<meta property="og:locale" content="' . $e(self::ogLocale($lang)) . '">';
        $tags[] = '<meta property="og:title" content="' . $e($title) . '">';
        $tags[] = '<meta property="og:url" content="' . $e($canonical) . '">';
        if ($description !== '') {
            $tags[] = '<meta property="og:description" content="' . $e(mb_substr($description, 0, 300)) . '">';
        }
        $imageCandidate = !empty($page['image_url'])
            ? (string) $page['image_url']
            : trim($this->setting('default_og_image', ''));
        $image = $imageCandidate !== '' ? $this->absoluteUrl($imageCandidate) : '';
        if ($image !== '') {
            $tags[] = '<meta property="og:image" content="' . $e($image) . '">';
            $tags[] = '<meta name="twitter:card" content="summary_large_image">';
            $tags[] = '<meta name="twitter:image" content="' . $e($image) . '">';
        } else {
            $tags[] = '<meta name="twitter:card" content="summary">';
        }

        if ($kind === 'home') {
            $tags[] = '<link rel="alternate" type="application/rss+xml" title="' . $e($this->siteName . ' RSS') . '" href="' . $e($this->siteUrl . '/' . $lang . '/feed.xml') . '">';
            $tags[] = '<link rel="alternate" type="application/feed+json" title="' . $e($this->siteName . ' JSON Feed') . '" href="' . $e($this->siteUrl . '/' . $lang . '/feed.json') . '">';
        }

        if ($kind === 'search') {
            return implode("\n", $tags);
        }

        // JSON-LD: the same Organization/WebSite ids as post pages, plus the page itself.
        $orgId = $this->siteUrl . '/#organization';
        $webSiteId = $this->siteUrl . '/#website';
        $webSite = [
            '@type' => 'WebSite',
            '@id' => $webSiteId,
            'url' => $this->siteUrl . '/',
            'name' => $this->siteName,
            'inLanguage' => $lang,
            'publisher' => ['@id' => $orgId],
        ];
        if ($kind === 'home') {
            $webSite['potentialAction'] = [
                '@type' => 'SearchAction',
                'target' => ['@type' => 'EntryPoint', 'urlTemplate' => $this->siteUrl . '/' . $lang . '/ara?q={search_term_string}'],
                'query-input' => 'required name=search_term_string',
            ];
        }
        $orgNode = ['@type' => 'Organization', '@id' => $orgId, 'name' => $this->siteName, 'url' => $this->siteUrl . '/'];
        $logoUrl = trim($this->setting('theme_logo_url', ''));
        if ($logoUrl === '') {
            $logoUrl = trim($this->setting('default_og_image', ''));
        }
        if ($logoUrl !== '') {
            $orgNode['logo'] = ['@type' => 'ImageObject', 'url' => $this->absoluteUrl($logoUrl)];
        }
        $graph = [
            $orgNode,
            $webSite,
        ];

        $pageNode = array_filter([
            '@type' => match ($kind) {
                'profile' => 'ProfilePage',
                'collection' => 'CollectionPage',
                default => 'WebPage',
            },
            '@id' => $canonical . '#webpage',
            'url' => $canonical,
            'name' => $title,
            'description' => $description !== '' ? $description : null,
            'inLanguage' => $lang,
            'isPartOf' => ['@id' => $webSiteId],
            'primaryImageOfPage' => $image !== '' ? ['@type' => 'ImageObject', 'url' => $image] : null,
        ], static fn(mixed $v): bool => $v !== null);

        $items = array_values($page['items'] ?? []);
        if ($items !== []) {
            $pageNode['mainEntity'] = [
                '@type' => 'ItemList',
                'itemListElement' => array_map(fn(array $item, int $i): array => [
                    '@type' => 'ListItem',
                    'position' => $i + 1,
                    'url' => $this->postUrl((string) $item['lang'], (string) $item['slug']),
                    'name' => (string) ($item['title'] ?? ''),
                ], $items, array_keys($items)),
            ];
        }
        if (is_array($page['person'] ?? null)) {
            $pageNode['mainEntity'] = ['@type' => 'Person'] + $page['person'];
        }

        $crumbs = $page['breadcrumbs'] ?? [];
        if ($crumbs !== []) {
            $pageNode['breadcrumb'] = ['@id' => $canonical . '#breadcrumb'];
            $graph[] = [
                '@type' => 'BreadcrumbList',
                '@id' => $canonical . '#breadcrumb',
                'itemListElement' => array_map(static fn(array $c, int $i): array => [
                    '@type' => 'ListItem',
                    'position' => $i + 1,
                    'name' => $c['name'],
                    'item' => $c['url'],
                ], $crumbs, array_keys($crumbs)),
            ];
        }
        $graph[] = $pageNode;

        $json = json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP,
        );
        $tags[] = '<script type="application/ld+json">' . ($json ?: '{}') . '</script>';

        return implode("\n", $tags);
    }

    /** Open Graph locale for a site language code. */
    public static function ogLocale(string $lang): string
    {
        return match ($lang) {
            'tr' => 'tr_TR',
            'en' => 'en_US',
            'de' => 'de_DE',
            'fr' => 'fr_FR',
            'es' => 'es_ES',
            default => $lang,
        };
    }

    // ========================================================================
    // 2. Dynamic /llms.txt & Clean AI-Bot Markdown Output
    // ========================================================================

    /**
     * Generates a crisp llmstxt.org-compliant /llms.txt document for AI search engines.
     */
    public function generateLlmsTxt(int $maxPosts = 50): string
    {
        if ($this->isHiddenFromSearch) {
            return '';
        }

        $siteUrl = $this->siteUrl;
        $siteName = $this->siteName;
        $siteDesc = $this->setting('site_description', $siteName . ' — Yayın ve bilgi platformu.');

        $lines = [
            '# ' . $siteName,
            '',
            '> ' . $siteDesc,
            '',
            '## Site Bilgileri',
            '- Ana Sayfa: ' . $siteUrl . '/',
            '- XML Sitemap: ' . $siteUrl . '/sitemap.xml',
            '- RSS 2.0 Feed: ' . $siteUrl . '/feed.xml',
            '- JSON Feed 1.1: ' . $siteUrl . '/feed.json',
        ];

        if ($this->isMarkdownEndpointEnabled) {
            $lines[] = '- AI Bot Markdown Modu: Herhangi bir yazının sonuna `.md` ekleyebilir veya `Accept: text/markdown` başlığı gönderebilirsiniz.';
        }

        // Main Categories
        $categories = $this->db->table('taxonomies')
            ->select('lang', 'slug', 'name', 'description')
            ->where('type', TaxonomyType::CATEGORY->value)
            ->orderBy('lang', 'ASC')
            ->orderBy('name', 'ASC')
            ->limit(30)
            ->get();

        if ($categories !== []) {
            $lines[] = '';
            $lines[] = '## Ana Kategoriler';
            foreach ($categories as $cat) {
                $url = sprintf('%s/%s/category/%s', $siteUrl, (string) $cat['lang'], (string) $cat['slug']);
                $desc = trim((string) ($cat['description'] ?? ''));
                $lines[] = sprintf('- [%s](%s)%s', (string) $cat['name'], $url, $desc !== '' ? ': ' . $desc : '');
            }
        }

        // Latest Published Posts
        $postsQuery = $this->db->table('posts')
            ->select('lang', 'slug', 'title', 'tldr_summary', 'excerpt', 'published_at')
            ->where('type', 'post')
            ->where('status', PostStatus::PUBLISHED->value);
        if ($this->hasNoindexColumn()) {
            $postsQuery->where('robots_noindex', 0);
        }
        $posts = $postsQuery
            ->orderBy('published_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(max(1, $maxPosts))
            ->get();

        if ($posts !== []) {
            $lines[] = '';
            $lines[] = '## Güncel ve Önemli Yazılar';
            foreach ($posts as $post) {
                $lang = (string) $post['lang'];
                $slug = (string) $post['slug'];
                $url = $this->postUrl($lang, $slug);
                $targetUrl = $this->isMarkdownEndpointEnabled ? $url . '.md' : $url;
                $summary = trim((string) ($post['tldr_summary'] ?? ($post['excerpt'] ?? '')));
                $lines[] = sprintf(
                    '- [%s](%s) (%s)%s',
                    (string) $post['title'],
                    $targetUrl,
                    strtoupper($lang),
                    $summary !== '' ? ': ' . preg_replace('/\s+/', ' ', $summary) : '',
                );
            }
        }

        // Published Pages
        $pagesQuery = $this->db->table('posts')
            ->select('lang', 'slug', 'title')
            ->where('type', 'page')
            ->where('status', PostStatus::PUBLISHED->value);
        if ($this->hasNoindexColumn()) {
            $pagesQuery->where('robots_noindex', 0);
        }
        $pages = $pagesQuery
            ->orderBy('title', 'ASC')
            ->limit(20)
            ->get();

        if ($pages !== []) {
            $lines[] = '';
            $lines[] = '## Sayfalar';
            foreach ($pages as $page) {
                $url = $this->postUrl((string) $page['lang'], (string) $page['slug']);
                $lines[] = sprintf('- [%s](%s)', (string) $page['title'], $url);
            }
        }

        $content = implode("\n", $lines) . "\n";
        $filtered = Event::apply('seo.llms_txt', $content);

        return is_string($filtered) ? $filtered : $content;
    }

    /**
     * Formats a post/page as pure, noise-free Markdown for AI crawlers and LLM consumers.
     *
     * @param array<string, mixed> $post
     */
    public function renderPostAsMarkdown(array $post, ?ContentAccessDecision $decision = null): string
    {
        $lang = (string) ($post['lang'] ?? $this->config->defaultLocale);
        $slug = (string) ($post['slug'] ?? '');
        $title = (string) ($post['title'] ?? '');
        $url = $this->postUrl($lang, $slug);
        $published = (string) ($post['published_at'] ?? ($post['created_at'] ?? ''));
        $updated = (string) ($post['updated_at'] ?? $published);
        $author = (string) ($post['author_name'] ?? $this->siteName);
        $format = (string) ($post['content_format'] ?? 'markdown');
        $bodyMd = $this->renderer->toMarkdown((string) ($post['content'] ?? ''), $format);
        $filteredBody = Event::apply('seo.markdown_body', $bodyMd, $post);
        if (is_string($filteredBody)) {
            $bodyMd = $filteredBody;
        }

        // Determine whether full content and TL;DR are accessible
        $isLocked = ((int) ($post['is_locked'] ?? 0)) === 1;
        $canViewFull = $decision !== null ? $decision->hasAccess : !$isLocked;

        // If not accessible, ensure paywall teaser notice is attached and markers stripped
        if (!$canViewFull) {
            $bodyMd = $this->extractMarkdownTeaserFallback($bodyMd, $post);
        } else {
            $bodyMd = trim(preg_replace('/^\s*(?:\[paywall\]|<!--\s*(?:paywall|more)\s*-->)\s*$/mi', '', $bodyMd) ?? $bodyMd);
        }

        $lines = [
            '---',
            'title: "' . str_replace('"', '\"', $title) . '"',
            'url: "' . $url . '"',
            'lang: "' . $lang . '"',
            'author: "' . str_replace('"', '\"', $author) . '"',
            'published_at: "' . $published . '"',
            'updated_at: "' . $updated . '"',
            '---',
            '',
            '# ' . $title,
        ];

        // TL;DR summary is strictly withheld for unauthorized locked representations
        $tldr = trim((string) ($post['tldr_summary'] ?? ''));
        if ($tldr !== '' && $canViewFull) {
            $lines[] = '';
            $lines[] = '> **TL;DR:** ' . preg_replace('/\s+/', ' ', $tldr);
        }

        $lines[] = '';
        $lines[] = $bodyMd;

        return implode("\n", $lines) . "\n";
    }

    private function extractMarkdownTeaserFallback(string $bodyMd, array $post): string
    {
        if ($this->locker !== null) {
            return $this->locker->extractMarkdownTeaser($bodyMd, $post);
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", trim($bodyMd));
        if (preg_match('/^\s*(?:\[paywall\]|<!--\s*(?:paywall|more)\s*-->)\s*$/mi', $normalized, $m, PREG_OFFSET_CAPTURE) === 1) {
            $teaser = trim(substr($normalized, 0, (int) $m[0][1]));
        } else {
            $blocks = preg_split("/\n{2,}/", $normalized) ?: [];
            $kept = array_slice($blocks, 0, 2);
            $teaser = trim(implode("\n\n", $kept));
        }

        $notice = '> **Kilitli İçerik:** Bu yazının devamını okumak için sayfa üzerinden e-posta adresinizle kilidi açabilirsiniz.';

        return ($teaser !== '' ? $teaser . "\n\n" : '') . $notice;
    }

    // ========================================================================
    // 3. Chunked XML Sitemaps & robots.txt
    // ========================================================================

    private const string EMPTY_URLSET = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"></urlset>\n";
    private const string EMPTY_SITEMAP_INDEX = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<sitemapindex xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"></sitemapindex>\n";

    public function generateSitemapIndex(): string
    {
        return $this->isHiddenFromSearch ? self::EMPTY_SITEMAP_INDEX : $this->sitemapGenerator->generateIndex($this->siteUrl);
    }

    public function generatePostsSitemap(string $type = 'post', int $page = 1): string
    {
        return $this->isHiddenFromSearch ? self::EMPTY_URLSET : $this->sitemapGenerator->generatePosts($this->siteUrl, $type, $page);
    }

    public function hasPostsSitemapPage(string $type = 'post', int $page = 1): bool
    {
        if ($this->isHiddenFromSearch) {
            return $page === 1;
        }

        return $this->sitemapGenerator->hasPage($type, $page);
    }

    public function generateTaxonomiesSitemap(): string
    {
        return $this->isHiddenFromSearch ? self::EMPTY_URLSET : $this->sitemapGenerator->generateTaxonomies($this->siteUrl);
    }

    public function indexability(): IndexabilityPolicy
    {
        return new IndexabilityPolicy($this->siteUrl, $this->isHiddenFromSearch);
    }

    /**
     * Generates robots.txt without ever leaking the secret admin URL path.
     */
    public function generateRobotsTxt(): string
    {
        if ($this->isHiddenFromSearch) {
            return "User-agent: *\nDisallow: /\n";
        }

        $siteUrl = $this->siteUrl;
        $lines = [
            'User-agent: *',
            'Allow: /',
            'Disallow: /storage/',
            'Disallow: /core/',
            'Disallow: /_hb/',
            'Disallow: /newsletter/',
            'Disallow: /comments',
            'Disallow: /*/ara',
            'Disallow: /*/search',
            '',
            'Sitemap: ' . $siteUrl . '/sitemap.xml',
        ];

        if ($this->isLlmsTxtEnabled) {
            $lines[] = 'Llms-Txt: ' . $siteUrl . '/llms.txt';
        }

        $extra = trim($this->setting('robots_txt_extra', ''));
        if ($extra !== '') {
            $lines[] = '';
            $lines[] = $extra;
        }

        return implode("\n", $lines) . "\n";
    }

    public function generateAdsTxt(): string
    {
        $raw = trim($this->setting('ads_txt', ''));

        return $raw === '' ? '' : ($raw . "\n");
    }

    // ========================================================================
    // 4. IndexNow Protocol (Verification + Automatic Publish Ping)
    // ========================================================================

    public function verifyIndexNowKey(string $candidate): bool
    {
        $key = $this->indexNowKey;
        if ($key === '' || $candidate === '') {
            return false;
        }

        return hash_equals($key, $candidate);
    }

    /**
     * Submits published/updated URLs to api.indexnow.org.
     *
     * @param list<string> $urls
     * @param (callable(string, array<string, mixed>): array{status: int, body?: string})|null $httpClient
     * @return array{ok: bool, status?: int, skipped?: bool, error?: string, urls?: list<string>}
     */
    public function pingIndexNow(array $urls, ?callable $httpClient = null): array
    {
        if ($httpClient === null && !SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            return [
                'ok' => false,
                'skipped' => true,
                'blocked' => true,
                'error' => SafetyFlags::fromConfig($this->config)
                    ->exceptionFor(SafetyFlags::ALLOW_OUTBOUND_DISPATCHES, 'IndexNow otomatik dış bildirimi duraklatıldı.')
                    ->getMessage(),
            ];
        }

        $key = $this->indexNowKey;
        $cleanUrls = array_values(array_unique(array_filter(
            array_map('trim', $urls),
            static fn(string $u): bool => str_starts_with($u, 'http://') || str_starts_with($u, 'https://'),
        )));

        if ($key === '' || $cleanUrls === []) {
            return ['ok' => false, 'skipped' => true, 'error' => 'IndexNow anahtarı veya geçerli URL yok.'];
        }

        $host = (string) (parse_url($this->siteUrl, PHP_URL_HOST) ?? '');
        if ($host === '' || in_array(strtolower($host), ['localhost', '127.0.0.1'], true)) {
            if ($httpClient === null) {
                return ['ok' => false, 'skipped' => true, 'error' => 'Localhost ortamında IndexNow pingi atlandı.'];
            }
        }

        $payload = [
            'host' => $host !== '' ? $host : 'localhost',
            'key' => $key,
            'keyLocation' => $this->siteUrl . '/' . $key . '.txt',
            'urlList' => $cleanUrls,
        ];

        try {
            if ($httpClient !== null) {
                $resp = $httpClient('https://api.indexnow.org/indexnow', $payload);
                $status = (int) ($resp['status'] ?? 0);
                return [
                    'ok' => $status >= 200 && $status < 300,
                    'status' => $status,
                    'urls' => $cleanUrls,
                ];
            }

            $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $resp = $this->safeHttp->request([
                'url' => 'https://api.indexnow.org/indexnow',
                'method' => 'POST',
                'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
                'body' => $body,
                'timeout' => 3,
                'connect_timeout' => 3,
                'max_redirects' => 0,
                'max_bytes' => 65_536,
                'allowed_schemes' => ['https'],
                'allowed_ports' => [443],
                'allowed_hosts' => ['api.indexnow.org'],
                'safety_flag' => SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                'user_agent' => 'HiderBlog-IndexNow/1.0',
            ]);

            return [
                'ok' => $resp->status >= 200 && $resp->status < 300,
                'status' => $resp->status,
                'urls' => $cleanUrls,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ========================================================================
    // 5. Automatic 301 / 410 Redirect Manager & 404 Hunter
    // ========================================================================

    /**
     * Looks up a matching redirect rule for the normalized path and increments hit count.
     *
     * @return array<string, mixed>|null
     */
    public function matchRedirect(string $path): ?array
    {
        $rule = $this->findRedirect($path);
        if ($rule === null) {
            return null;
        }

        $this->db->execute(
            'UPDATE ' . $this->db->quoteIdentifier('redirects') . ' SET hits = hits + 1 WHERE id = ?',
            [(int) $rule['id']],
        );

        return $rule;
    }

    /**
     * The redirect rule for a path, without counting a hit (reports, checks).
     *
     * @return array<string, mixed>|null
     */
    public function findRedirect(string $path): ?array
    {
        $normalized = self::normalizePath($path);
        $rule = $this->db->table('redirects')->where('source_path', $normalized)->first();
        if ($rule === null && preg_match('/[^\x20-\x7e]/', $normalized) === 1) {
            // Rules saved before paths were stored decoded keep their percent-encoding (WordPress uses lowercase hex).
            $encoded = implode('/', array_map('rawurlencode', explode('/', $normalized)));
            $lowerHex = preg_replace_callback('/%[0-9A-F]{2}/', static fn(array $m): string => strtolower($m[0]), $encoded) ?? $encoded;
            $rule = $this->db->table('redirects')->where('source_path', $lowerHex)->first()
                ?? $this->db->table('redirects')->where('source_path', $encoded)->first();
        }

        return $rule;
    }

    /**
     * WordPress short links (/?p=123, /?page_id=123) of imported posts: 301 to the new address.
     */
    public function legacyWordPressRedirect(Request $request): ?Response
    {
        $wpId = (int) ($request->queryParam('p') ?? $request->queryParam('page_id') ?? 0);
        if ($wpId <= 0 || !$this->db->tableExists('import_items')) {
            return null;
        }

        try {
            $row = $this->db->fetchAll(
                'SELECT p.lang, p.slug FROM import_items i INNER JOIN posts p ON p.id = i.local_id '
                . 'WHERE i.source_id = ? AND p.status = ? ORDER BY i.id DESC LIMIT 1',
                [$wpId, PostStatus::PUBLISHED->value],
            )[0] ?? null;
        } catch (Throwable) {
            return null;
        }

        return $row !== null ? Response::redirect($this->postUrl((string) $row['lang'], (string) $row['slug']), HttpStatus::MOVED_PERMANENTLY) : null;
    }

    /**
     * Handles an unmatched HTTP Request: applies 301/410 redirect rules or logs into 404 Hunter.
     */
    public function handleFallback(Request $request): Response
    {
        $rule = null;
        try {
            $rule = $this->matchRedirect($request->path);
        } catch (Throwable) {
            $rule = null;
        }

        if ($rule !== null) {
            $code = (int) ($rule['status_code'] ?? 301);
            if ($code === 410) {
                return Response::error(
                    HttpStatus::GONE,
                    'Bu içerik kalıcı olarak kaldırılmıştır (410 Gone).',
                    $request->wantsJson,
                );
            }

            $target = trim((string) ($rule['target_url'] ?? ''));
            if ($target !== '') {
                $status = in_array($code, [301, 302, 307, 308], true) ? $code : 301;
                return Response::redirect($target, $status);
            }
        }

        try {
            $this->log404($request->path, $request->referer);
        } catch (Throwable) {
            // Never crash 404 response if schema isn't initialized yet.
        }

        Event::dispatch('seo.not_found_logged', $request->path, $request->referer);

        if (!$request->wantsJson && $this->themes !== null && $this->themes->resolveFile('templates/404.php') !== null) {
            try {
                $locales = array_values(array_filter(
                    $this->config->array('app.locales', ['tr', 'en']),
                    static fn(mixed $v): bool => is_string($v) && $v !== '',
                )) ?: ['tr', 'en'];
                $pathLang = '';
                if (preg_match('#^/([a-z]{2})(?:/|$)#', $request->path, $lm) === 1 && in_array($lm[1], $locales, true)) {
                    $pathLang = $lm[1];
                }
                $lang = $pathLang !== '' ? $pathLang : $this->config->defaultLocale;

                $recentPosts = [];
                try {
                    $recentPosts = $this->db->table('posts')
                        ->select('id', 'lang', 'slug', 'title', 'excerpt', 'published_at')
                        ->where('status', PostStatus::PUBLISHED->value)
                        ->where('type', 'post')
                        ->where('lang', $lang)
                        ->orderBy('published_at', 'DESC')
                        ->limit(5)
                        ->get();
                } catch (Throwable) {
                    $recentPosts = [];
                }

                $headTags = '<title>' . Response::escape(($lang === 'en' ? 'Page Not Found (404)' : 'Sayfa Bulunamadı (404)') . ' | ' . $this->siteName) . '</title>'
                    . "\n" . '<meta name="robots" content="noindex, nofollow">';

                $html = $this->themes->render('templates/404.php', [
                    'lang' => $lang,
                    'locales' => $locales,
                    'siteName' => $this->siteName,
                    'headTags' => $headTags,
                    'navCategories' => [],
                    'requestPath' => $request->path,
                    'recentPosts' => $recentPosts,
                    'analyticsBeacon' => '',
                    'llmsEnabled' => $this->isLlmsTxtEnabled && !$this->isHiddenFromSearch,
                ]);

                return Response::html($html, HttpStatus::NOT_FOUND)->withNoCache();
            } catch (Throwable) {
                // Fall back to safe core 404 page if theme rendering fails.
            }
        }

        return Response::error(
            HttpStatus::NOT_FOUND,
            'Aradığınız sayfa bulunamadı.',
            $request->wantsJson,
        );
    }

    /** Rows kept in error_404_logs; bot scans of random paths would otherwise grow it forever. */
    public const MAX_404_ROWS = 5000;

    /**
     * Keeps the 404 log under MAX_404_ROWS: when full, drops entries not seen for 30 days (then
     * single-hit ones not seen for a day). Returns false when there is still no room for a new path.
     */
    private function make404Room(string $now): bool
    {
        $table = $this->db->quoteIdentifier('error_404_logs');
        $count = fn(): int => (int) ($this->db->fetchOne('SELECT COUNT(*) AS c FROM ' . $table)['c'] ?? 0);
        if ($count() < self::MAX_404_ROWS) {
            return true;
        }

        $ts = strtotime($now . ' UTC') ?: time();
        $this->db->execute('DELETE FROM ' . $table . ' WHERE last_seen_at < ?', [gmdate('Y-m-d H:i:s', $ts - 30 * 86400)]);
        if ($count() < self::MAX_404_ROWS) {
            return true;
        }
        $this->db->execute('DELETE FROM ' . $table . ' WHERE hits <= 1 AND last_seen_at < ?', [gmdate('Y-m-d H:i:s', $ts - 86400)]);

        return $count() < self::MAX_404_ROWS;
    }

    /**
     * Records or increments a 404 hit in error_404_logs (portable across MySQL & SQLite).
     */
    public function log404(string $path, string $referrer = ''): void
    {
        $normalized = mb_substr(self::normalizePath($path), 0, 255);
        $lower = strtolower($normalized);
        foreach (['/wp-login.php', '/xmlrpc.php', '/wp-admin', '/wp-content', '/wp-includes', '/.env', '/.git', '/phpmyadmin', '/pma/', '/adminer', '/vendor/phpunit', '/cgi-bin/'] as $probe) {
            if (str_contains($lower, $probe)) {
                return;
            }
        }
        $cleanRef = trim($referrer) !== '' ? mb_substr(trim($referrer), 0, 255) : null;
        $now = gmdate('Y-m-d H:i:s');

        $existing = $this->db->table('error_404_logs')->where('path', $normalized)->first();
        if ($existing !== null) {
            $this->db->execute(
                'UPDATE ' . $this->db->quoteIdentifier('error_404_logs')
                . ' SET hits = hits + 1, referrer = COALESCE(?, referrer), last_seen_at = ? WHERE id = ?',
                [$cleanRef, $now, (int) $existing['id']],
            );
            return;
        }

        if (!$this->make404Room($now)) {
            return;
        }

        $this->db->insert('error_404_logs', [
            'path' => $normalized,
            'referrer' => $cleanRef,
            'hits' => 1,
            'last_seen_at' => $now,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRedirects(int $limit = 100): array
    {
        return $this->db->table('redirects')
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get();
    }

    public function createRedirect(string $sourcePath, ?string $targetUrl, int $statusCode = 301): int
    {
        $normalizedSource = self::normalizePath($sourcePath);
        if ($normalizedSource === '/' || strlen($normalizedSource) > 255) {
            throw new InvalidArgumentException('Geçerli bir kaynak yolu girin (örn. /eski-yazi).');
        }

        if (!in_array($statusCode, [301, 302, 307, 308, 410], true)) {
            throw new InvalidArgumentException('Durum kodu 301, 302, 307, 308 veya 410 olmalıdır.');
        }

        $cleanTarget = $statusCode === 410 ? null : trim((string) $targetUrl);
        if ($statusCode !== 410) {
            if ($cleanTarget === null || $cleanTarget === '' || strlen($cleanTarget) > 255 || preg_match('/[\x00-\x1F\x7F]/', $cleanTarget) === 1) {
                throw new InvalidArgumentException('Yönlendirme için geçerli ve 255 karakteri aşmayan bir hedef URL zorunludur.');
            }
            if (str_starts_with($cleanTarget, '/')) {
                if (Request::sanitizeLocalPath($cleanTarget, '') === '') {
                    throw new InvalidArgumentException('Hedef yol geçersiz karakterler içeriyor.');
                }
            } else {
                $scheme = strtolower((string) (parse_url($cleanTarget, PHP_URL_SCHEME) ?? ''));
                if (!in_array($scheme, ['http', 'https'], true) || filter_var($cleanTarget, FILTER_VALIDATE_URL) === false) {
                    throw new InvalidArgumentException('Hedef URL "/" ile başlamalı ya da geçerli bir http/https adresi olmalıdır.');
                }
            }
            if ($this->wouldCreateRedirectCycle($normalizedSource, $cleanTarget)) {
                throw new InvalidArgumentException('Bu yönlendirme mevcut kurallarla döngü oluşturuyor.');
            }
        }

        $existing = $this->db->table('redirects')->where('source_path', $normalizedSource)->first();
        if ($existing !== null) {
            $this->db->table('redirects')
                ->where('id', (int) $existing['id'])
                ->update([
                    'target_url' => $cleanTarget,
                    'status_code' => $statusCode,
                ]);
            return (int) $existing['id'];
        }

        return $this->db->insert('redirects', [
            'source_path' => $normalizedSource,
            'target_url' => $cleanTarget,
            'status_code' => $statusCode,
            'hits' => 0,
        ]);
    }

    public function deleteRedirect(int $id): bool
    {
        return $this->db->table('redirects')->where('id', $id)->delete() > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list404Logs(int $limit = 100): array
    {
        return $this->db->table('error_404_logs')
            ->orderBy('hits', 'DESC')
            ->orderBy('last_seen_at', 'DESC')
            ->limit($limit)
            ->get();
    }

    /**
     * Converts a 404 Hunter entry into a live 301/410 redirect and removes it from the 404 log.
     */
    public function convert404ToRedirect(int $logId, ?string $targetUrl, int $statusCode = 301): int
    {
        $log = $this->db->table('error_404_logs')->where('id', $logId)->first();
        if ($log === null) {
            throw new InvalidArgumentException('404 kaydı bulunamadı.');
        }

        $redirectId = $this->createRedirect((string) $log['path'], $targetUrl, $statusCode);
        $this->db->table('error_404_logs')->where('id', $logId)->delete();

        return $redirectId;
    }

    public function delete404Log(int $id): bool
    {
        return $this->db->table('error_404_logs')->where('id', $id)->delete() > 0;
    }

    // ========================================================================
    // 6. Smart Internal Linking Assistant
    // ========================================================================

    /**
     * Suggests relevant existing published posts for internal linking based on keyword overlap.
     *
     * @return list<array{id: int, title: string, slug: string, url: string, score: int, matched_keywords: list<string>, markdown_link: string}>
     */
    public function suggestInternalLinks(
        string $draftText,
        string $lang = 'tr',
        ?int $excludePostId = null,
        int $limit = 6,
    ): array {
        $keywords = $this->extractKeywords($draftText, 25);
        if ($keywords === []) {
            return [];
        }

        $qb = $this->db->table('posts')
            ->select('id', 'lang', 'slug', 'title', 'excerpt', 'tldr_summary')
            ->where('type', 'post')
            ->where('status', PostStatus::PUBLISHED->value)
            ->where('lang', strtolower(trim($lang)) ?: 'tr')
            ->orderBy('published_at', 'DESC')
            ->limit(200);

        if ($excludePostId !== null && $excludePostId > 0) {
            $qb->where('id', '!=', $excludePostId);
        }

        $candidates = $qb->get();
        $scored = [];

        foreach ($candidates as $post) {
            $titleTokens = $this->extractKeywords((string) ($post['title'] ?? ''), 20);
            $slugTokens = explode('-', strtolower((string) ($post['slug'] ?? '')));
            $metaTokens = $this->extractKeywords((string) ($post['excerpt'] ?? '') . ' ' . (string) ($post['tldr_summary'] ?? ''), 30);

            $score = 0;
            $matched = [];

            foreach ($keywords as $kw) {
                if (in_array($kw, $titleTokens, true)) {
                    $score += 5;
                    $matched[] = $kw;
                } elseif (in_array($kw, $slugTokens, true)) {
                    $score += 3;
                    $matched[] = $kw;
                } elseif (in_array($kw, $metaTokens, true)) {
                    $score += 2;
                    $matched[] = $kw;
                }
            }

            if ($score > 0) {
                $url = '/' . (string) $post['lang'] . '/' . (string) $post['slug'];
                $title = (string) $post['title'];
                $scored[] = [
                    'id' => (int) $post['id'],
                    'title' => $title,
                    'slug' => (string) $post['slug'],
                    'url' => $url,
                    'score' => $score,
                    'matched_keywords' => array_values(array_unique($matched)),
                    'markdown_link' => sprintf('[%s](%s)', $title, $url),
                ];
            }
        }

        usort($scored, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_slice($scored, 0, max(1, $limit));
    }

    // ========================================================================
    // 7. Settings Management & Event Hooks
    // ========================================================================

    /**
     * Updates SEO & GEO settings in the settings table and clears local cache.
     *
     * @param array<string, string> $pairs
     */
    public function updateSettings(array $pairs): void
    {
        foreach ($pairs as $key => $value) {
            $this->db->table('settings')->upsert(
                ['setting_key' => $key, 'setting_value' => $value, 'autoload' => 1],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }
        $this->settingsCache = null;
    }

    public function withoutIndexNow(callable $work): mixed
    {
        $prev = $this->suspendIndexNow;
        $this->suspendIndexNow = true;
        try {
            return $work();
        } finally {
            $this->suspendIndexNow = $prev;
        }
    }

    /**
     * Registers post.after_save (non-blocking IndexNow ping) and post.slug_changed (auto 301 redirect) hooks.
     */
    public function registerHooks(App $app): void
    {
        Event::listen('post.after_save', function (array $post) use ($app): void {
            if ($this->suspendIndexNow || ($post['status'] ?? '') !== PostStatus::PUBLISHED->value) {
                return;
            }
            if ($this->isHiddenFromSearch || !$this->indexability()->forPost($post)['in_sitemap']) {
                return;
            }
            $lang = (string) ($post['lang'] ?? $this->config->defaultLocale);
            $slug = (string) ($post['slug'] ?? '');
            if ($slug === '') {
                return;
            }
            $url = $this->postUrl($lang, $slug);

            $app->onTerminate(function () use ($url): void {
                $this->pingIndexNow([$url]);
            });
        }, priority: 20);

        Event::listen('post.slug_changed', function (string $oldPath, string $newPath): void {
            try {
                $this->createRedirect($oldPath, $newPath, 301);
            } catch (Throwable) {
                // Never interrupt post updates if a conflicting redirect rule exists.
            }
        }, priority: 10);
    }

    public function postUrl(string $lang, string $slug): string
    {
        return sprintf('%s/%s/%s', $this->siteUrl, trim($lang, '/'), ltrim($slug, '/'));
    }

    public function setting(string $key, string $default = ''): string
    {
        if ($this->settingsCache === null) {
            $this->settingsCache = [];
            try {
                $rows = $this->db->table('settings')
                    ->select('setting_key', 'setting_value')
                    ->where('autoload', 1)
                    ->get();
                foreach ($rows as $row) {
                    $this->settingsCache[(string) $row['setting_key']] = (string) ($row['setting_value'] ?? '');
                }
            } catch (Throwable) {
                return $default;
            }
        }

        if (!array_key_exists($key, $this->settingsCache)) {
            try {
                $val = $this->db->table('settings')
                    ->where('setting_key', $key)
                    ->value('setting_value');
                $this->settingsCache[$key] = is_string($val) ? $val : null;
            } catch (Throwable) {
                return $default;
            }
        }

        $cached = $this->settingsCache[$key];

        return $cached !== null ? $cached : $default;
    }

    /**
     * @return list<string>
     */
    private function extractKeywords(string $text, int $limit): array
    {
        $plain = strip_tags($text);
        $lower = mb_strtolower($plain, 'UTF-8');
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $lower, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $counts = [];
        foreach ($tokens as $tok) {
            if (mb_strlen($tok) < 3 || in_array($tok, self::STOPWORDS, true) || ctype_digit($tok)) {
                continue;
            }
            $counts[$tok] = ($counts[$tok] ?? 0) + 1;
        }

        arsort($counts);

        return array_slice(array_keys($counts), 0, $limit);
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

    private function absoluteUrl(string $pathOrUrl): string
    {
        if (str_starts_with($pathOrUrl, 'http://') || str_starts_with($pathOrUrl, 'https://')) {
            return $pathOrUrl;
        }

        return $this->siteUrl . '/' . ltrim($pathOrUrl, '/');
    }

    private ?bool $noindexColumn = null;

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

    private function toIso8601(mixed $dateStr): string
    {
        return UtcDate::toIso8601($dateStr);
    }

    private function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function wouldCreateRedirectCycle(string $sourcePath, string $targetUrl): bool
    {
        $nextPath = $this->extractLocalRedirectPath($targetUrl);
        if ($nextPath === null) {
            return false;
        }
        if ($nextPath === $sourcePath) {
            return true;
        }

        $visited = [$sourcePath => true];
        for ($depth = 0; $depth < 10 && $nextPath !== null; $depth++) {
            if (isset($visited[$nextPath])) {
                return true;
            }
            $visited[$nextPath] = true;
            $hop = $this->db->table('redirects')
                ->select('target_url', 'status_code')
                ->where('source_path', $nextPath)
                ->first();
            if ($hop === null || (int) ($hop['status_code'] ?? 0) === 410) {
                return false;
            }
            $hopTarget = (string) ($hop['target_url'] ?? '');
            $nextPath = $this->extractLocalRedirectPath($hopTarget);
        }

        return false;
    }

    private function extractLocalRedirectPath(string $url): ?string
    {
        if (str_starts_with($url, '/')) {
            return self::normalizePath($url);
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $siteHost = strtolower((string) (parse_url($this->siteUrl, PHP_URL_HOST) ?? ''));
        if ($siteHost !== '' && strcasecmp((string) $parts['host'], $siteHost) !== 0) {
            return null;
        }

        return self::normalizePath((string) ($parts['path'] ?? '/'));
    }

    private static function normalizePath(string $path): string
    {
        $parsed = parse_url(trim($path), PHP_URL_PATH);
        // Stored and matched decoded: requests arrive decoded ("/türkçe"), WordPress links encoded ("/t%c3%bcrk%c3%a7e").
        $clean = is_string($parsed) ? rawurldecode($parsed) : '/';
        $clean = preg_replace('#/+#', '/', '/' . ltrim($clean, '/')) ?? '/';

        return $clean !== '/' ? rtrim($clean, '/') : '/';
    }
}
