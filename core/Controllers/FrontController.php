<?php

declare(strict_types=1);

namespace Core\Controllers;

use Core\App;
use Core\Config;
use Core\Content\AuthorRepository;
use Core\Content\CommentEngine;
use Core\Content\ContentAccessPolicy;
use Core\Content\ContentLocker;
use Core\Content\ContentRenderer;
use Core\Content\ContentRepresentation;
use Core\Content\PostRepository;
use Core\Content\RenderedContent;
use Core\Content\SeriesRepository;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Enums\TaxonomyType;
use Core\Media\OgImageGenerator;
use Core\MediaEngine;
use Core\Request;
use Core\Response;
use Core\Security\SafetyFlags;
use Core\Seo\IndexabilityPolicy;
use Core\SeoEngine;
use Core\ThemeManager;
use Core\Themes\SiteMenu;
use Modules\Ads\AdManager;
use Modules\Ads\AdPosition;
use Modules\Analytics\AnalyticsEngine;

/**
 * Public Frontend Controller delivering 100/100 Core Web Vitals HTML via ThemeManager,
 * automatic LiteSpeed cache tags, and Accept: text/markdown 2026 GEO negotiation.
 */
final class FrontController
{
    public function __construct(
        private readonly ThemeManager $themes,
        private readonly PostRepository $posts,
        private readonly TaxonomyRepository $taxonomies,
        private readonly ContentRenderer $renderer,
        private readonly MediaEngine $media,
        private readonly SeoEngine $seo,
        private readonly CommentEngine $comments,
        private readonly AnalyticsEngine $analytics,
        private readonly AdManager $ads,
        private readonly ContentLocker $locker,
        private readonly OgImageGenerator $og,
        private readonly Database $db,
        private readonly Config $config,
        private readonly App $app,
        private readonly SeriesRepository $series,
        private readonly ?ContentAccessPolicy $accessPolicy = null,
        private readonly ?AuthorRepository $authors = null,
        private readonly ?SiteMenu $menu = null,
    ) {}

    /**
     * Site search: /{lang}/ara?q=… (also /{lang}/search). Not indexed, not cached.
     */
    public function search(Request $request): Response
    {
        $lang = strtolower((string) $request->routeParam('lang', $this->config->defaultLocale));
        if (!in_array($lang, $this->configuredLocales(), true)) {
            return $this->seo->handleFallback($request);
        }

        $query = trim((string) ($request->queryParam('q') ?? ''));
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $listing = $this->posts->searchPublished($query, $lang, $page);
        $e = static fn(string $v): string => Response::escape($v);
        $title = $lang === 'en' ? 'Search' : 'Arama';
        $headTags = '<title>' . $e(($query !== '' ? $query . ' – ' : '') . $title . ' | ' . $this->seo->siteName) . '</title>' . "\n"
            . '<meta name="robots" content="noindex, follow">';

        $html = $this->themes->render('templates/search.php', [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'siteName' => $this->seo->siteName,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'query' => $query,
            'listing' => $listing,
            'cardPictures' => $this->renderCardPictures($listing['items']),
            'paginationBase' => '/' . $lang . '/ara?' . http_build_query(['q' => $query]) . '&',
            'analyticsBeacon' => $this->analytics->renderBeaconSnippet(null),
        ]);

        return Response::html($html, HttpStatus::OK)
            ->withHeader('X-Robots-Tag', 'noindex, follow')
            ->withNoCache();
    }

    /**
     * Author profile + their published posts: /{lang}/author/{slug}.
     */
    public function author(Request $request): Response
    {
        $lang = strtolower((string) $request->routeParam('lang', $this->config->defaultLocale));
        $author = $this->authors?->findBySlug(strtolower((string) $request->routeParam('slug', '')));
        if ($author === null || !in_array($lang, $this->configuredLocales(), true)) {
            return $this->seo->handleFallback($request);
        }

        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $listing = $this->authors->publishedPosts($author['id'], $lang, $page);
        $e = static fn(string $v): string => Response::escape($v);
        $index = $this->seo->indexability()->forArchive('/' . $lang . '/author/' . $author['slug'], $page, (int) $listing['last_page'], (int) $listing['total'], $lang);
        if ($index['status'] === 404) {
            return $this->seo->handleFallback($request);
        }
        $canonical = $index['canonical'];
        $bio = trim($author['bio']);
        $personLd = [
            '@context' => 'https://schema.org',
            '@type' => 'ProfilePage',
            'mainEntity' => array_filter([
                '@type' => 'Person',
                'name' => $author['display_name'],
                'description' => $bio !== '' ? mb_substr($bio, 0, 300) : null,
                'image' => $author['avatar_url'] !== '' ? $author['avatar_url'] : null,
                'sameAs' => $author['social_links'] !== [] ? array_values($author['social_links']) : null,
                'url' => $canonical,
            ]),
        ];
        $headTags = '<title>' . $e($author['display_name'] . ' | ' . $this->seo->siteName) . '</title>' . "\n"
            . ($bio !== '' ? '<meta name="description" content="' . $e(mb_substr($bio, 0, 300)) . '">' . "\n" : '')
            . '<link rel="canonical" href="' . $e($canonical) . '">' . "\n"
            // Only empty author archives are kept out of the index (thin content).
            . ($index['robots'] !== IndexabilityPolicy::INDEX ? '<meta name="robots" content="' . $e($index['robots']) . '">' . "\n" : '')
            . '<script type="application/ld+json">' . json_encode($personLd, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';

        $html = $this->themes->render('templates/author.php', [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'siteName' => $this->seo->siteName,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'author' => $author,
            'listing' => $listing,
            'cardPictures' => $this->renderCardPictures($listing['items']),
            'paginationBase' => '/' . $lang . '/author/' . $author['slug'] . '?',
            'analyticsBeacon' => $this->analytics->renderBeaconSnippet(null),
        ]);

        return Response::html($html, HttpStatus::OK)
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['author:' . $author['id'], 'lang:' . $lang]);
    }

    public function homeDefault(Request $request): Response
    {
        return $this->renderHome($request, $this->config->defaultLocale);
    }

    public function homeLang(Request $request): Response
    {
        $lang = strtolower((string) $request->routeParam('lang', $this->config->defaultLocale));
        if (!in_array($lang, $this->configuredLocales(), true)) {
            return $this->seo->handleFallback($request);
        }

        return $this->renderHome($request, $lang);
    }

    public function single(Request $request): Response
    {
        $lang = strtolower((string) $request->routeParam('lang', $this->config->defaultLocale));
        $slug = strtolower((string) $request->routeParam('slug', ''));

        $post = $this->posts->findBySlug($lang, $slug, PostStatus::PUBLISHED);
        if ($post === null) {
            return $this->seo->handleFallback($request);
        }

        $policy = $this->accessPolicy ?? ($this->app->has(ContentAccessPolicy::class) ? $this->app->make(ContentAccessPolicy::class) : null);
        $representation = $request->wantsMarkdown ? ContentRepresentation::MARKDOWN : ContentRepresentation::HTML;
        $decision = $policy?->resolve(null, $post, $representation, [
            'request' => $request,
            'app' => $this->app,
        ]);

        $isLockedPost = $this->locker->isPostLocked($post);
        $hasAccess = $decision !== null ? $decision->hasAccess : (!$isLockedPost || $this->locker->canAccess($post, $request, $this->app));

        // 2026 GEO: Serve clean Markdown when AI bots send Accept: text/markdown
        if ($request->wantsMarkdown && $this->seo->isMarkdownEndpointEnabled) {
            if ($decision !== null && $decision->level->isDeny()) {
                return SafetyFlags::fromConfig($this->config)->blockedResponse(
                    SafetyFlags::ALLOW_LOCKED_PRIVATE_EXPORTS,
                    false,
                    'Korumalı/kilitli içerik için Markdown çıktısı erişim yetkisi veya politika onayı olmadan sunulamaz.',
                );
            }
            if ($decision === null && $isLockedPost && (!$hasAccess || !SafetyFlags::fromConfig($this->config)->lockedPrivateExportsAllowed())) {
                return SafetyFlags::fromConfig($this->config)->blockedResponse(
                    SafetyFlags::ALLOW_LOCKED_PRIVATE_EXPORTS,
                    false,
                    'Korumalı/kilitli içerik için Markdown çıktısı erişim yetkisi veya politika onayı olmadan sunulamaz.',
                );
            }

            $mdRes = Response::markdown($this->seo->renderPostAsMarkdown($post, $decision))
                ->withHeader('Vary', 'Accept');

            if ($isLockedPost || ($decision !== null && $decision->cacheScope->isPrivateNoStore())) {
                return $mdRes->withNoCache();
            }

            return $mdRes
                ->withCacheControl(3600)
                ->withLiteSpeedCache(3600, ['post:' . (int) $post['id'], 'markdown']);
        }

        $postId = (int) $post['id'];
        $tocTitle = $lang === 'en' ? 'Table of Contents' : 'İçindekiler';
        $visitorDevice = $this->ads->detectDevice($request);
        $postType = (string) ($post['type'] ?? 'post');

        $rendered = $this->renderer->render(
            (string) ($post['content'] ?? ''),
            (string) ($post['content_format'] ?? 'markdown'),
            [
                'toc_title' => $tocTitle,
                'min_toc_headings' => 2,
                'context' => [
                    'surface' => 'frontend',
                    'inject_ads' => $hasAccess,
                    'post_id' => $postId,
                    'post_type' => $postType,
                    'lang' => $lang,
                    'device' => $visitorDevice,
                ],
            ],
        );

        if ($isLockedPost && !$hasAccess) {
            $gatedHtml = $this->locker->applyGateToHtml($rendered->html, $post, $request);
            $rendered = new RenderedContent(
                html: $gatedHtml,
                tocHtml: '',
                tocItems: [],
                wordCount: $rendered->wordCount,
                readingTimeMinutes: $rendered->readingTimeMinutes,
            );
        } else {
            $cleanedHtml = $this->locker->stripMarker($rendered->html);
            if ($cleanedHtml !== $rendered->html) {
                $rendered = new RenderedContent(
                    html: $cleanedHtml,
                    tocHtml: $rendered->tocHtml,
                    tocItems: $rendered->tocItems,
                    wordCount: $rendered->wordCount,
                    readingTimeMinutes: $rendered->readingTimeMinutes,
                );
            }
        }
        $sidebarAdsHtml = $this->ads->renderSidebar($visitorDevice);

        $featuredId = (int) ($post['featured_image_id'] ?? 0);
        $featuredMedia = $featuredId > 0 ? $this->media->findById($featuredId) : null;
        $heroPicture = $featuredMedia !== null
            ? $featuredMedia->renderPicture(isLcp: true, sizes: '(max-width: 768px) 100vw, 760px')
            : '';

        $primaryCat = null;
        foreach (($post['taxonomies'] ?? []) as $t) {
            if (($t['type'] ?? '') === TaxonomyType::CATEGORY->value) {
                $primaryCat = $t;
                break;
            }
        }

        $useDynamicOg = $this->og->shouldUseForPost($featuredMedia !== null);
        $headImageUrl = $useDynamicOg ? $this->og->urlForPost($post) : $featuredMedia?->path;

        $headOptions = [
            'category' => $primaryCat,
            'image_url' => $headImageUrl,
            'word_count' => $rendered->wordCount,
        ];
        if ($useDynamicOg) {
            $headOptions['og_image_width'] = OgImageGenerator::WIDTH;
            $headOptions['og_image_height'] = OgImageGenerator::HEIGHT;
        }
        $headTags = $this->seo->renderHeadTags($post, $headOptions);

        $approvedComments = ($post['type'] ?? 'post') === 'post'
            ? $this->comments->approvedForPost($postId)
            : [];
        $commentFormHtml = ($post['type'] ?? 'post') === 'post'
            ? $this->comments->renderCommentForm($postId, '/comments')
            : '';
        $seriesNav = $this->series->buildNavigationContext($post);

        $relatedPosts = [];
        $adjacent = ['previous' => null, 'next' => null];
        if ($postType === 'post') {
            $relatedPosts = $this->posts->relatedPublished($postId, $lang, 3);
            $adjacent = $this->posts->adjacentPublished($post);
        }

        $html = $this->themes->render('templates/single.php', [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'siteName' => $this->seo->siteName,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'post' => $post,
            'authorUrl' => ($authorSlug = $this->authors?->slugFor((int) ($post['author_id'] ?? 0))) !== null ? '/' . $lang . '/author/' . $authorSlug : '',
            'rendered' => $rendered,
            'heroPicture' => $heroPicture,
            'seriesNav' => $seriesNav,
            'canonicalUrl' => rtrim($this->seo->siteUrl, '/') . '/' . $lang . '/' . (string) $post['slug'],
            'relatedPosts' => $relatedPosts,
            'relatedPictures' => $this->renderCardPictures($relatedPosts, lazyAll: true),
            'relatedCategories' => $this->posts->primaryCategories(array_map(static fn(array $r): int => (int) $r['id'], $relatedPosts)),
            'adjacent' => $adjacent,
            'comments' => $approvedComments,
            'commentFormHtml' => $commentFormHtml,
            'commentSubmitted' => $request->queryParam('comment') === 'submitted',
            'paywallUnlocked' => $isLockedPost && $hasAccess && $request->queryParam('unlocked') === '1',
            'sidebarAdsHtml' => $sidebarAdsHtml,
            'analyticsBeacon' => $this->analytics->renderBeaconSnippet($postId),
        ]);

        $varyHeader = $this->ads->shouldVaryByDevice()
            ? 'Accept, User-Agent, Sec-CH-UA-Mobile'
            : 'Accept';

        $response = Response::html($html, HttpStatus::OK)
            ->withHeader('Vary', $varyHeader);

        // Never cache locked/paywalled posts in public static cache (protects custom paywall hooks, cookies & fresh unlock tokens)
        if ($isLockedPost) {
            return $response->withNoCache();
        }

        $tags = ['post:' . $postId, 'lang:' . $lang];
        if (!empty($post['series_id'])) {
            $tags[] = 'series:' . (int) $post['series_id'];
        }

        return $response
            ->withCacheControl(3600)
            ->withLiteSpeedCache(3600, $tags);
    }

    public function categoryArchive(Request $request): Response
    {
        return $this->renderTaxonomyArchive($request, TaxonomyType::CATEGORY);
    }

    public function tagArchive(Request $request): Response
    {
        return $this->renderTaxonomyArchive($request, TaxonomyType::TAG);
    }

    public function seriesArchive(Request $request): Response
    {
        $lang = strtolower((string) $request->routeParam('lang', $this->config->defaultLocale));
        if (!in_array($lang, $this->configuredLocales(), true)) {
            return $this->seo->handleFallback($request);
        }

        $slug = strtolower((string) $request->routeParam('slug', ''));
        $series = $this->series->findBySlug($slug);
        if ($series === null) {
            return $this->seo->handleFallback($request);
        }

        $seriesId = (int) $series['id'];
        $chapters = $this->series->postsInSeries($seriesId, publishedOnly: true, lang: $lang);
        if ($chapters === []) {
            $chapters = $this->series->postsInSeries($seriesId, publishedOnly: true, lang: null);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $siteName = $this->seo->siteName;
        $seriesTitle = (string) $series['title'];
        $seriesDesc = trim((string) ($series['description'] ?? ''));
        $canonical = $this->seo->siteUrl . '/' . $lang . '/series/' . (string) $series['slug'];

        $headTags = '<title>' . $e($seriesTitle . ' | ' . $siteName) . '</title>' . "\n"
            . ($seriesDesc !== '' ? '<meta name="description" content="' . $e(mb_substr($seriesDesc, 0, 320)) . '">' . "\n" : '')
            . '<link rel="canonical" href="' . $e($canonical) . '">';

        $visitorDevice = $this->ads->detectDevice($request);
        $sidebarAdsHtml = $this->ads->renderSidebar($visitorDevice);

        $html = $this->themes->render('templates/series.php', [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'siteName' => $siteName,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'series' => $series,
            'chapters' => $chapters,
            'cardPictures' => $this->renderCardPictures($chapters),
            'sidebarAdsHtml' => $sidebarAdsHtml,
            'analyticsBeacon' => $this->analytics->renderBeaconSnippet(null),
        ]);

        $response = Response::html($html, HttpStatus::OK)
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['series', 'series:' . $seriesId, 'lang:' . $lang]);

        if ($this->ads->shouldVaryByDevice(AdPosition::SIDEBAR)) {
            $response = $response->withHeader('Vary', 'User-Agent, Sec-CH-UA-Mobile');
        }

        return $response;
    }

    public function asset(Request $request): Response
    {
        $path = (string) $request->routeParam('path', '');
        $response = $this->themes->serveAsset($path);

        return $response ?? Response::error(HttpStatus::NOT_FOUND, 'Tema dosyası bulunamadı.');
    }

    private function renderHome(Request $request, string $lang): Response
    {
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $listing = $this->posts->publishedCards($lang, $page, 12);

        $index = $this->seo->indexability()->forArchive('/' . $lang, $page, (int) $listing['last_page'], (int) $listing['total'], $lang);
        if ($index['status'] === 404) {
            return $this->seo->handleFallback($request);
        }

        $isFirstPage = $page === 1;
        $cardPictures = $this->renderCardPictures($listing['items'], $isFirstPage);
        $cardCategories = $this->posts->primaryCategories(array_map(static fn(array $i): int => (int) $i['id'], $listing['items']));
        $topics = $isFirstPage
            ? array_slice(array_values(array_filter(
                $this->taxonomies->list(TaxonomyType::CATEGORY, $lang),
                static fn(array $t): bool => (int) ($t['post_count'] ?? 0) > 0,
            )), 0, 10)
            : [];
        $siteName = $this->seo->siteName;
        $siteDesc = $this->seo->setting('site_description', '');
        if ($siteDesc === '' || ($lang === 'en' && $lang !== $this->config->defaultLocale)) {
            // The description setting is written in the site's main language; other languages get a neutral line.
            $siteDesc = $lang === 'en' ? $siteName . ' — notes and articles.' : $siteName . ' — Modern yayın ve bilgi platformu.';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $siteUrl = $this->seo->siteUrl;
        $headTags = '<title>' . $e($siteName . $index['title_suffix']) . '</title>' . "\n"
            . '<meta name="description" content="' . $e($siteDesc) . '">' . "\n"
            . '<link rel="canonical" href="' . $e($index['canonical']) . '">' . "\n"
            . '<link rel="alternate" type="application/rss+xml" title="' . $e($siteName . ' RSS') . '" href="' . $e($siteUrl . '/' . $lang . '/feed.xml') . '">' . "\n"
            . '<link rel="alternate" type="application/feed+json" title="' . $e($siteName . ' JSON Feed') . '" href="' . $e($siteUrl . '/' . $lang . '/feed.json') . '">';

        $visitorDevice = $this->ads->detectDevice($request);
        $sidebarAdsHtml = $this->ads->renderSidebar($visitorDevice);

        $html = $this->themes->render('templates/home.php', [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'siteName' => $siteName,
            'siteDescription' => $siteDesc,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'listing' => $listing,
            'paginationBase' => '/' . $lang . '?',
            'cardPictures' => $cardPictures,
            'cardCategories' => $cardCategories,
            'isFirstPage' => $isFirstPage,
            'topics' => $topics,
            'sidebarAdsHtml' => $sidebarAdsHtml,
            'analyticsBeacon' => $this->analytics->renderBeaconSnippet(null),
        ]);

        $response = Response::html($html, HttpStatus::OK)
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['home', 'lang:' . $lang]);

        if ($this->ads->shouldVaryByDevice(AdPosition::SIDEBAR)) {
            $response = $response->withHeader('Vary', 'User-Agent, Sec-CH-UA-Mobile');
        }

        return $response;
    }

    private function renderTaxonomyArchive(Request $request, TaxonomyType $type): Response
    {
        $lang = strtolower((string) $request->routeParam('lang', $this->config->defaultLocale));
        $slug = strtolower((string) $request->routeParam('slug', ''));
        $taxonomy = $this->taxonomies->findBySlug($type, $lang, $slug);

        if ($taxonomy === null) {
            return $this->seo->handleFallback($request);
        }

        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $taxId = (int) $taxonomy['id'];

        $listing = $this->db->table('posts', 'p')
            ->select('p.id', 'p.lang', 'p.slug', 'p.title', 'p.excerpt', 'p.tldr_summary', 'p.featured_image_id', 'p.published_at')
            ->join('post_taxonomies', 'p.id', '=', 'pt.post_id', 'INNER', 'pt')
            ->where('pt.taxonomy_id', $taxId)
            ->where('p.status', PostStatus::PUBLISHED->value)
            ->where('p.type', 'post')
            ->orderBy('p.published_at', 'DESC')
            ->paginate($page, 12);

        $archivePath = '/' . $lang . '/' . $type->value . '/' . (string) $taxonomy['slug'];
        $index = $this->seo->indexability()->forArchive($archivePath, $page, (int) $listing['last_page'], (int) $listing['total'], $lang);
        if ($index['status'] === 404) {
            return $this->seo->handleFallback($request);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $siteName = $this->seo->siteName;
        $taxDesc = trim((string) ($taxonomy['description'] ?? ''));
        $headTags = '<title>' . $e((string) $taxonomy['name'] . $index['title_suffix'] . ' | ' . $siteName) . '</title>' . "\n"
            . ($taxDesc !== '' ? '<meta name="description" content="' . $e(mb_substr($taxDesc, 0, 320)) . '">' . "\n" : '')
            . '<link rel="canonical" href="' . $e($index['canonical']) . '">'
            . ($index['robots'] !== IndexabilityPolicy::INDEX ? "\n" . '<meta name="robots" content="' . $e($index['robots']) . '">' : '');

        $visitorDevice = $this->ads->detectDevice($request);
        $sidebarAdsHtml = $this->ads->renderSidebar($visitorDevice);

        $html = $this->themes->render('templates/taxonomy.php', [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'siteName' => $siteName,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'taxonomy' => $taxonomy,
            'listing' => $listing,
            'paginationBase' => '/' . $lang . '/' . $type->value . '/' . (string) $taxonomy['slug'] . '?',
            'cardPictures' => $this->renderCardPictures($listing['items']),
            'sidebarAdsHtml' => $sidebarAdsHtml,
            'analyticsBeacon' => $this->analytics->renderBeaconSnippet(null),
        ]);

        $response = Response::html($html, HttpStatus::OK)
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['taxonomies', 'lang:' . $lang]);

        if ($this->ads->shouldVaryByDevice(AdPosition::SIDEBAR)) {
            $response = $response->withHeader('Vary', 'User-Agent, Sec-CH-UA-Mobile');
        }

        return $response;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<int, string>
     */
    private function renderCardPictures(array $items, bool $withLead = false, bool $lazyAll = false): array
    {
        $media = $this->media->findByIds(array_map(static fn(array $i): int => (int) ($i['featured_image_id'] ?? 0), $items));
        $map = [];
        foreach (array_values($items) as $idx => $item) {
            $m = $media[(int) ($item['featured_image_id'] ?? 0)] ?? null;
            if ($m === null || !$m->isImage()) {
                continue;
            }
            // The home page lead card is shown large; every other card is a thumbnail.
            $sizes = $withLead && $idx === 0 ? '(max-width: 760px) 100vw, 640px' : '(max-width: 640px) 100vw, 360px';
            $map[(int) $item['id']] = $m->renderPicture(!$lazyAll && $idx === 0, $sizes);
        }

        return $map;
    }

    /**
     * Primary navigation: the menu from the admin panel, or the top categories when none is set.
     *
     * @return list<array{label: string, href: string}>
     */
    private function navItems(string $lang): array
    {
        $items = $this->menu?->forLang($lang) ?? [];
        if ($items !== []) {
            return $items;
        }

        return array_map(
            static fn(array $c): array => ['label' => (string) $c['name'], 'href' => '/' . (string) $c['lang'] . '/category/' . (string) $c['slug']],
            $this->navCategories($lang),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function navCategories(string $lang): array
    {
        return array_slice($this->taxonomies->list(TaxonomyType::CATEGORY, $lang), 0, 6);
    }

    /**
     * @return list<string>
     */
    private function configuredLocales(): array
    {
        $locales = array_values(array_filter(
            $this->config->array('app.locales', ['tr', 'en']),
            static fn(mixed $v): bool => is_string($v) && $v !== '',
        ));

        return $locales !== [] ? $locales : ['tr', 'en'];
    }
}
