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
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Response;
use Core\Security\SafetyFlags;
use Core\SeoEngine;
use Core\ThemeManager;
use Core\Themes\SiteMenu;
use Modules\Ads\AdDevice;
use Modules\Ads\AdManager;
use Modules\Ads\AdPosition;
use Modules\Analytics\AnalyticsEngine;
use Modules\Newsletter\NewsletterManager;
use Modules\Reactions\ReactionManager;

/**
 * Public Frontend Controller delivering 100/100 Core Web Vitals HTML via ThemeManager,
 * automatic LiteSpeed cache tags, and Accept: text/markdown 2026 GEO negotiation.
 */
final class FrontController
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $categoriesCache = [];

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
        private readonly ?ModuleRegistry $modules = null,
        private readonly ?NewsletterManager $newsletter = null,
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
        if ($query !== '' && $this->app->has(\Core\Security::class)) {
            $rl = $this->app->make(\Core\Security::class)->consumeWindowLimit('front_search', $request->ip, 45, 60);
            if (!$rl['allowed']) {
                return (new Response(
                    $lang === 'en' ? 'Too many search requests. Please wait a moment.' : 'Çok fazla arama isteği gönderildi. Lütfen kısa süre sonra tekrar deneyin.',
                    HttpStatus::TOO_MANY_REQUESTS,
                    ['Content-Type' => 'text/plain; charset=UTF-8'],
                ))
                    ->withHeader('Retry-After', (string) max(1, (int) ($rl['retry_after'] ?? 60)))
                    ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                    ->withNoCache();
            }
        }
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $perPage = max(1, min(50, (int) $this->seo->setting('posts_per_page', '12')));
        $listing = $this->posts->searchPublished($query, $lang, $page, $perPage);
        $title = $lang === 'en' ? 'Search' : 'Arama';
        $headTags = $this->seo->renderArchiveHeadTags([
            'title' => ($query !== '' ? $query . ' – ' : '') . $title . ' | ' . $this->seo->siteName,
            'canonical' => $this->seo->siteUrl . '/' . $lang . '/ara',
            'robots' => 'noindex, follow',
            'lang' => $lang,
            'kind' => 'search',
        ]);

        $html = $this->renderTheme('templates/search.php', [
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
            'analyticsBeacon' => $this->analyticsSnippet(null),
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
        $index = $this->seo->indexability()->forArchive('/' . $lang . '/author/' . $author['slug'], $page, (int) $listing['last_page'], (int) $listing['total'], $lang);
        if ($index['status'] === 404) {
            return $this->seo->handleFallback($request);
        }
        $canonical = $index['canonical'];
        $bio = trim($author['bio']);
        $authorAvatarAbs = $author['avatar_url'] !== ''
            ? (str_starts_with($author['avatar_url'], '/') ? $this->seo->siteUrl . $author['avatar_url'] : $author['avatar_url'])
            : null;
        $authorSameAs = array_values(array_filter(
            $author['social_links'],
            static fn(mixed $v): bool => is_string($v) && $v !== '',
        ));
        $headTags = $this->seo->renderArchiveHeadTags([
            'title' => $author['display_name'] . $index['title_suffix'] . ' | ' . $this->seo->siteName,
            'description' => $bio !== '' ? $bio : ($lang === 'en'
                ? 'Articles by ' . $author['display_name'] . ' on ' . $this->seo->siteName . '.'
                : $author['display_name'] . ' tarafından ' . $this->seo->siteName . ' için yazılan yazılar.'),
            'canonical' => $canonical,
            // Only empty author archives are kept out of the index (thin content).
            'robots' => $index['robots'],
            'lang' => $lang,
            'kind' => 'profile',
            'image_url' => $author['avatar_url'] !== '' ? $author['avatar_url'] : null,
            'breadcrumbs' => [
                ['name' => $this->homeLabel($lang), 'url' => $this->seo->siteUrl . '/' . $lang],
                ['name' => $author['display_name'], 'url' => $canonical],
            ],
            'person' => array_filter([
                'name' => $author['display_name'],
                'description' => $bio !== '' ? mb_substr($bio, 0, 300) : null,
                'image' => $authorAvatarAbs,
                'sameAs' => $authorSameAs !== [] ? $authorSameAs : null,
                'url' => $canonical,
            ]),
        ]);

        $html = $this->renderTheme('templates/author.php', [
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
            'analyticsBeacon' => $this->analyticsSnippet(null),
        ]);

        return Response::html($html, HttpStatus::OK)
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['author:' . $author['id'], 'archive:' . $lang, 'lang:' . $lang]);
    }

    public function homeDefault(Request $request): Response
    {
        if (($legacy = $this->seo->legacyWordPressRedirect($request)) !== null) {
            return $legacy;
        }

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
        $postSlug = (string) ($post['slug'] ?? '');
        $categorySlugs = [];
        $primaryCat = null;
        foreach (($post['taxonomies'] ?? []) as $t) {
            if (($t['type'] ?? '') === TaxonomyType::CATEGORY->value) {
                $primaryCat ??= $t;
                if (!empty($t['slug'])) {
                    $categorySlugs[] = strtolower((string) $t['slug']);
                }
            }
        }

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
                    'post_slug' => $postSlug,
                    'category_slugs' => $categorySlugs,
                    'lang' => $lang,
                    'device' => $visitorDevice,
                    'page_url' => $request->path,
                    'contact_state' => (string) ($request->queryParam('contact') ?? ''),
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

        $enrichedHtml = $this->enrichLocalImages($rendered->html);
        if ($enrichedHtml !== $rendered->html) {
            $rendered = new RenderedContent(
                html: $enrichedHtml,
                tocHtml: $rendered->tocHtml,
                tocItems: $rendered->tocItems,
                wordCount: $rendered->wordCount,
                readingTimeMinutes: $rendered->readingTimeMinutes,
            );
        }
        $sidebarAdsHtml = $this->ads->isExcluded($postSlug, $categorySlugs)
            ? ''
            : $this->sidebarAds($visitorDevice);

        $featuredId = (int) ($post['featured_image_id'] ?? 0);
        $featuredMedia = $featuredId > 0 ? $this->media->findById($featuredId) : null;
        $heroPicture = $featuredMedia !== null
            ? $featuredMedia->renderPicture(isLcp: true, sizes: '(max-width: 768px) 100vw, 760px')
            : '';

        $useDynamicOg = $this->moduleEnabled('og_image') && $this->og->shouldUseForPost($featuredMedia !== null);
        $headImageUrl = $useDynamicOg ? $this->og->urlForPost($post) : $featuredMedia?->path;

        $headOptions = [
            'category' => $primaryCat,
            'image_url' => $headImageUrl,
            'word_count' => $rendered->wordCount,
            'description_fallback' => $this->plainSnippet($rendered->html),
        ];
        if ($useDynamicOg) {
            $headOptions['og_image_width'] = OgImageGenerator::WIDTH;
            $headOptions['og_image_height'] = OgImageGenerator::HEIGHT;
        } elseif ($featuredMedia !== null && $featuredMedia->width > 0 && $featuredMedia->height > 0) {
            $headOptions['og_image_width'] = $featuredMedia->width;
            $headOptions['og_image_height'] = $featuredMedia->height;
        }
        $headTags = $this->seo->renderHeadTags($post, $headOptions);

        $commentsEnabled = $this->seo->setting('comments_enabled', '1') !== '0';
        $approvedComments = ($post['type'] ?? 'post') === 'post'
            ? $this->comments->approvedForPost($postId)
            : [];
        $replyToId = max(0, (int) ($request->queryParam('reply_to') ?? 0));
        $replyToAuthor = ($replyToId > 0 && $commentsEnabled)
            ? $this->comments->findApprovedAuthorName($postId, $replyToId)
            : null;
        if ($replyToAuthor === null) {
            $replyToId = 0;
        }
        $commentFormHtml = (($post['type'] ?? 'post') === 'post' && $commentsEnabled)
            ? $this->comments->renderCommentForm($postId, '/comments', null, $lang, $replyToId, $replyToAuthor)
            : '';
        $seriesNav = $this->series->buildNavigationContext($post);

        $relatedPosts = [];
        $adjacent = ['previous' => null, 'next' => null];
        if ($postType === 'post') {
            $relatedPosts = $this->posts->relatedPublished($postId, $lang, 3);
            $adjacent = $this->posts->adjacentPublished($post);
        }

        $langSwitchUrls = [];
        $groupId = (int) ($post['translation_group_id'] ?? 0);
        if ($groupId > 0) {
            $translations = is_array($post['translations'] ?? null)
                ? $post['translations']
                : $this->posts->translations($groupId);
            foreach ($translations as $loc => $sib) {
                if (($sib['status'] ?? '') === PostStatus::PUBLISHED->value && !empty($sib['slug'])) {
                    $langSwitchUrls[(string) $loc] = '/' . (string) $loc . '/' . (string) $sib['slug'];
                }
            }
        }
        $langSwitchUrls[$lang] = '/' . $lang . '/' . (string) $post['slug'];

        $template = ($postType === 'page' && $this->themes->resolveFile('templates/page.php') !== null)
            ? 'templates/page.php'
            : 'templates/single.php';

        $canonicalUrl = rtrim($this->seo->siteUrl, '/') . '/' . $lang . '/' . (string) $post['slug'];
        $reactionsHtml = '';
        if ($postType === 'post' && $this->moduleEnabled('reactions') && $this->app->has(ReactionManager::class)) {
            /** @var ReactionManager $reactions */
            $reactions = $this->app->make(ReactionManager::class);
            $reactionsHtml = $reactions->renderWidget($postId, $lang, $canonicalUrl, (string) ($post['title'] ?? ''));
        }

        $html = $this->renderTheme($template, [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'langSwitchUrls' => $langSwitchUrls,
            'siteName' => $this->seo->siteName,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'post' => $post,
            'authorUrl' => ($authorSlug = $this->authors?->slugFor((int) ($post['author_id'] ?? 0))) !== null ? '/' . $lang . '/author/' . $authorSlug : '',
            'rendered' => $rendered,
            'heroPicture' => $heroPicture,
            'seriesNav' => $seriesNav,
            'canonicalUrl' => $canonicalUrl,
            'reactionsHtml' => $reactionsHtml,
            'relatedPosts' => $relatedPosts,
            'relatedPictures' => $this->renderCardPictures($relatedPosts, lazyAll: true),
            'relatedCategories' => $this->posts->primaryCategories(array_map(static fn(array $r): int => (int) $r['id'], $relatedPosts)),
            'adjacent' => $adjacent,
            'comments' => $approvedComments,
            'commentsEnabled' => $commentsEnabled,
            'commentFormHtml' => $commentFormHtml,
            'commentSubmitted' => $request->queryParam('comment') === 'submitted',
            'paywallUnlocked' => $isLockedPost && $hasAccess && $request->queryParam('unlocked') === '1',
            'sidebarAdsHtml' => $sidebarAdsHtml,
            'newsletterFormHtml' => $postType === 'post' ? $this->newsletterForm($lang, $request->path) : '',
            'analyticsBeacon' => $this->analyticsSnippet($postId),
        ]);

        $varyHeader = $this->moduleEnabled('ads') && $this->ads->shouldVaryByDevice()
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

        $siteName = $this->seo->siteName;
        $seriesTitle = (string) $series['title'];
        $seriesDesc = trim((string) ($series['description'] ?? ''));
        $index = $this->seo->indexability()->forArchive('/' . $lang . '/series/' . (string) $series['slug'], 1, 1, count($chapters), $lang);
        $canonical = $index['canonical'];

        $headTags = $this->seo->renderArchiveHeadTags([
            'title' => $seriesTitle . ' | ' . $siteName,
            'description' => $seriesDesc !== '' ? $seriesDesc : ($lang === 'en'
                ? sprintf('A %d-part series on %s: %s.', count($chapters), $siteName, $this->titleList($chapters))
                : sprintf('%s sitesinde %d bölümlük seri: %s.', $siteName, count($chapters), $this->titleList($chapters))),
            'canonical' => $canonical,
            'robots' => $index['robots'],
            'lang' => $lang,
            'kind' => 'collection',
            'breadcrumbs' => [
                ['name' => $this->homeLabel($lang), 'url' => $this->seo->siteUrl . '/' . $lang],
                ['name' => $seriesTitle, 'url' => $canonical],
            ],
            'items' => array_values(array_filter($chapters, static fn(mixed $c): bool => is_array($c) && isset($c['slug'], $c['lang']))),
        ]);

        $visitorDevice = $this->ads->detectDevice($request);
        $sidebarAdsHtml = $this->sidebarAds($visitorDevice);

        $html = $this->renderTheme('templates/series.php', [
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
            'analyticsBeacon' => $this->analyticsSnippet(null),
        ]);

        $response = Response::html($html, HttpStatus::OK)
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['series', 'series:' . $seriesId, 'archive:' . $lang, 'lang:' . $lang]);

        if ($this->moduleEnabled('ads') && $this->ads->shouldVaryByDevice(AdPosition::SIDEBAR)) {
            $response = $response->withHeader('Vary', 'User-Agent, Sec-CH-UA-Mobile');
        }

        return $response;
    }

    public function asset(Request $request): Response
    {
        $path = (string) $request->routeParam('path', '');
        $response = $this->themes->serveAsset($path, $request);

        return $response ?? Response::error(HttpStatus::NOT_FOUND, 'Tema dosyası bulunamadı.');
    }

    private function renderHome(Request $request, string $lang): Response
    {
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $perPage = max(1, min(50, (int) $this->seo->setting('posts_per_page', '12')));
        $listing = $this->posts->publishedCards($lang, $page, $perPage);

        $index = $this->seo->indexability()->forArchive('/' . $lang, $page, (int) $listing['last_page'], (int) $listing['total'], $lang);
        if ($index['status'] === 404) {
            return $this->seo->handleFallback($request);
        }

        $isFirstPage = $page === 1;
        $cardCategories = $this->posts->primaryCategories(array_map(static fn(array $i): int => (int) $i['id'], $listing['items']));
        $topics = $isFirstPage
            ? array_slice(array_values(array_filter(
                $this->allCategories($lang),
                static fn(array $t): bool => (int) ($t['post_count'] ?? 0) > 0,
            )), 0, 10)
            : [];
        // Right column (first page only): most read this week and the editor's picks.
        $trending = [];
        $editorPicks = [];
        if ($isFirstPage) {
            if ($this->moduleEnabled('analytics')) {
                try {
                    $topIds = array_values(array_filter(array_map(static fn(array $r): int => (int) ($r['post_id'] ?? 0), $this->analytics->topPages(7, 20))));
                    $trending = array_slice($this->posts->publishedCardsByIds($topIds, $lang), 0, 5);
                } catch (\Throwable) {
                    $trending = [];
                }
            }
            $editorPicks = $this->posts->editorPicks($lang, 4);
        }

        $neededMediaIds = array_merge(
            array_map(static fn(array $i): int => (int) ($i['featured_image_id'] ?? 0), $listing['items']),
            array_map(static fn(array $i): int => (int) ($i['featured_image_id'] ?? 0), $editorPicks),
        );
        $preloadedMedia = $this->media->findByIds($neededMediaIds);
        $cardPictures = $this->renderCardPictures($listing['items'], $isFirstPage, false, $preloadedMedia);
        $pickPictures = $this->renderCardPictures($editorPicks, false, true, $preloadedMedia);

        $siteName = $this->seo->siteName;
        $siteDesc = $this->seo->setting('site_description', '');
        if ($siteDesc === '' || ($lang === 'en' && $lang !== $this->config->defaultLocale)) {
            // The description setting is written in the site's main language; other languages get a neutral line.
            $siteDesc = $lang === 'en' ? $siteName . ' — notes and articles.' : $siteName . ' — Modern yayın ve bilgi platformu.';
        }

        $headTags = $this->seo->renderArchiveHeadTags([
            'title' => $siteName . $index['title_suffix'],
            'description' => $siteDesc,
            'canonical' => $index['canonical'],
            'robots' => $index['robots'],
            'lang' => $lang,
            'kind' => 'home',
            'image_url' => $this->firstImageUrl($listing['items'], $preloadedMedia),
            'alternates' => $isFirstPage ? $this->homeAlternates($lang, (int) $listing['total']) : [],
            'items' => $listing['items'],
        ]);

        $visitorDevice = $this->ads->detectDevice($request);
        $sidebarAdsHtml = $this->sidebarAds($visitorDevice);

        $html = $this->renderTheme('templates/home.php', [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'siteName' => $siteName,
            'siteDescription' => $siteDesc,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'listing' => $listing,
            'paginationBase' => '/' . $lang . '?',
            'activeNavPath' => '/' . $lang,
            'cardPictures' => $cardPictures,
            'cardCategories' => $cardCategories,
            'isFirstPage' => $isFirstPage,
            'topics' => $topics,
            'trending' => $trending,
            'editorPicks' => $editorPicks,
            'pickPictures' => $pickPictures,
            'sidebarAdsHtml' => $sidebarAdsHtml,
            'newsletterFormHtml' => $isFirstPage ? $this->newsletterForm($lang, $request->path) : '',
            'analyticsBeacon' => $this->analyticsSnippet(null),
        ]);

        $response = Response::html($html, HttpStatus::OK)
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['home', 'archive:' . $lang, 'lang:' . $lang]);

        if ($this->moduleEnabled('ads') && $this->ads->shouldVaryByDevice(AdPosition::SIDEBAR)) {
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
        $perPage = max(1, min(50, (int) $this->seo->setting('posts_per_page', '12')));
        $taxId = (int) $taxonomy['id'];

        $listing = $this->db->table('posts', 'p')
            ->select('p.id', 'p.lang', 'p.slug', 'p.title', 'p.excerpt', 'p.tldr_summary', 'p.featured_image_id', 'p.published_at')
            ->join('post_taxonomies', 'p.id', '=', 'pt.post_id', 'INNER', 'pt')
            ->where('pt.taxonomy_id', $taxId)
            ->where('p.status', PostStatus::PUBLISHED->value)
            ->where('p.type', 'post')
            ->orderBy('p.published_at', 'DESC')
            ->paginate($page, $perPage);

        $archivePath = '/' . $lang . '/' . $type->value . '/' . (string) $taxonomy['slug'];
        $index = $this->seo->indexability()->forArchive($archivePath, $page, (int) $listing['last_page'], (int) $listing['total'], $lang);
        if ($index['status'] === 404) {
            return $this->seo->handleFallback($request);
        }

        $siteName = $this->seo->siteName;
        $taxName = (string) $taxonomy['name'];
        $taxDesc = trim((string) ($taxonomy['description'] ?? ''));
        if ($taxDesc === '') {
            $isTag = $type === TaxonomyType::TAG;
            $taxDesc = $lang === 'en'
                ? sprintf('%d %s about %s on %s.', (int) $listing['total'], (int) $listing['total'] === 1 ? 'article' : 'articles', $taxName, $siteName)
                : sprintf('%s %s %d yazı: %s.', $siteName, $isTag ? 'sitesinde "' . $taxName . '" etiketli' : 'sitesinde ' . $taxName . ' kategorisindeki', (int) $listing['total'], $this->titleList($listing['items']));
        }
        $headTags = $this->seo->renderArchiveHeadTags([
            'title' => $taxName . $index['title_suffix'] . ' | ' . $siteName,
            'description' => $taxDesc,
            'canonical' => $index['canonical'],
            'robots' => $index['robots'],
            'lang' => $lang,
            'kind' => 'collection',
            'image_url' => $this->firstImageUrl($listing['items']),
            'breadcrumbs' => [
                ['name' => $this->homeLabel($lang), 'url' => $this->seo->siteUrl . '/' . $lang],
                ['name' => $taxName, 'url' => $this->seo->siteUrl . $archivePath],
            ],
            'items' => $listing['items'],
        ]);

        $visitorDevice = $this->ads->detectDevice($request);
        $sidebarAdsHtml = $this->sidebarAds($visitorDevice);

        $html = $this->renderTheme('templates/taxonomy.php', [
            'lang' => $lang,
            'locales' => $this->configuredLocales(),
            'siteName' => $siteName,
            'navCategories' => $this->navCategories($lang),
            'navItems' => $this->navItems($lang),
            'headTags' => $headTags,
            'taxonomy' => $taxonomy,
            'listing' => $listing,
            'activeNavPath' => $archivePath,
            'paginationBase' => '/' . $lang . '/' . $type->value . '/' . (string) $taxonomy['slug'] . '?',
            'cardPictures' => $this->renderCardPictures($listing['items']),
            'sidebarAdsHtml' => $sidebarAdsHtml,
            'analyticsBeacon' => $this->analyticsSnippet(null),
        ]);

        $response = Response::html($html, HttpStatus::OK)
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['taxonomies', 'archive:' . $lang, 'lang:' . $lang]);

        if ($this->moduleEnabled('ads') && $this->ads->shouldVaryByDevice(AdPosition::SIDEBAR)) {
            $response = $response->withHeader('Vary', 'User-Agent, Sec-CH-UA-Mobile');
        }

        return $response;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<int, \Core\Media\MediaItem>|null $preloadedMedia
     * @return array<int, string>
     */
    private function renderCardPictures(array $items, bool $withLead = false, bool $lazyAll = false, ?array $preloadedMedia = null): array
    {
        $media = $preloadedMedia ?? $this->media->findByIds(array_map(static fn(array $i): int => (int) ($i['featured_image_id'] ?? 0), $items));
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

    private function homeLabel(string $lang): string
    {
        return $lang === 'en' ? 'Home' : 'Ana Sayfa';
    }

    /**
     * Featured image of the first post that has one (archive og:image).
     *
     * @param list<array<string, mixed>> $items
     * @param array<int, \Core\Media\MediaItem>|null $preloadedMedia
     */
    private function firstImageUrl(array $items, ?array $preloadedMedia = null): ?string
    {
        $media = $preloadedMedia ?? $this->media->findByIds(array_map(static fn(array $i): int => (int) ($i['featured_image_id'] ?? 0), $items));
        foreach ($items as $item) {
            $m = $media[(int) ($item['featured_image_id'] ?? 0)] ?? null;
            if ($m !== null && $m->isImage()) {
                return $m->path;
            }
        }

        return null;
    }

    /**
     * hreflang alternates between the language home pages that have posts.
     *
     * @return array<string, string>
     */
    private function homeAlternates(?string $knownLang = null, ?int $knownTotal = null): array
    {
        $out = [];
        foreach ($this->configuredLocales() as $loc) {
            $hasPosts = ($knownLang !== null && $loc === $knownLang)
                ? ($knownTotal ?? 0) > 0
                : ((int) $this->posts->publishedCards($loc, 1, 1)['total'] > 0);
            if ($hasPosts) {
                $out[$loc] = $this->seo->siteUrl . '/' . $loc;
            }
        }

        return count($out) > 1 ? $out : [];
    }

    /**
     * First titles of a list, for generated descriptions ("A, B ve C").
     *
     * @param list<array<string, mixed>> $items
     */
    private function titleList(array $items, int $max = 3): string
    {
        $titles = array_slice(array_values(array_filter(array_map(static fn(mixed $i): string => is_array($i) ? trim((string) ($i['title'] ?? '')) : '', $items))), 0, $max);

        return implode(', ', $titles);
    }

    /** About 155 characters of plain text from rendered HTML, cut at a word boundary. */
    private function plainSnippet(string $html, int $max = 155): string
    {
        $html = preg_replace('#<(nav|aside|details|script|style|figure|pre)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > 80 ? mb_substr($cut, 0, $space) : $cut, " ,.;:–-") . '…';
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
    private function allCategories(string $lang): array
    {
        return $this->categoriesCache[$lang] ??= $this->taxonomies->list(TaxonomyType::CATEGORY, $lang);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function navCategories(string $lang): array
    {
        return array_slice($this->allCategories($lang), 0, 6);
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

    private function moduleEnabled(string $id): bool
    {
        return $this->modules === null || $this->modules->enabled($id);
    }

    private function sidebarAds(AdDevice $visitorDevice): string
    {
        return $this->moduleEnabled('ads') ? $this->ads->renderSidebar($visitorDevice) : '';
    }

    private function analyticsSnippet(?int $postId): string
    {
        return $this->moduleEnabled('analytics') ? $this->analytics->renderBeaconSnippet($postId) : '';
    }

    private function newsletterForm(string $lang, string $returnPath): string
    {
        if ($this->newsletter === null || !$this->moduleEnabled('newsletter') || !$this->newsletter->isEnabled) {
            return '';
        }

        return $this->newsletter->renderSubscribeForm($lang, $returnPath);
    }

    /**
     * Enriches inline `/uploads/...` <img> tags in article HTML with intrinsic
     * width/height and responsive WebP srcset in one batch query.
     */
    private function enrichLocalImages(string $html): string
    {
        if (!str_contains($html, '/uploads/') || preg_match_all('/<img\b[^>]*\bsrc=["\'](\/uploads\/[^"\'?#]+)["\'][^>]*>/i', $html, $matches) < 1) {
            return $html;
        }

        $mediaMap = $this->media->findByPaths($matches[1]);
        if ($mediaMap === []) {
            return $html;
        }

        return preg_replace_callback('/<img\b([^>]*)>/i', static function (array $m) use ($mediaMap): string {
            $attrs = $m[1];
            if (preg_match('/\bsrc=["\'](\/uploads\/[^"\'?#]+)["\']/i', $attrs, $srcM) !== 1) {
                return $m[0];
            }
            $item = $mediaMap[$srcM[1]] ?? null;
            if ($item === null || !$item->isImage()) {
                return $m[0];
            }
            $extra = '';
            if ($item->width !== null && $item->width > 0 && preg_match('/\bwidth\s*=/i', $attrs) !== 1) {
                $extra .= ' width="' . $item->width . '"';
            }
            if ($item->height !== null && $item->height > 0 && preg_match('/\bheight\s*=/i', $attrs) !== 1) {
                $extra .= ' height="' . $item->height . '"';
            }
            $srcset = $item->srcset('webp');
            if ($srcset !== '' && preg_match('/\bsrcset\s*=/i', $attrs) !== 1) {
                $extra .= ' srcset="' . Response::escape($srcset) . '" sizes="(max-width: 768px) 100vw, 760px"';
            }
            if ($extra === '') {
                return $m[0];
            }
            return '<img' . $attrs . $extra . '>';
        }, $html) ?? $html;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderTheme(string $template, array $data): string
    {
        $data['llmsEnabled'] ??= $this->seo->isLlmsTxtEnabled && !$this->seo->isHiddenFromSearch;

        return $this->themes->render($template, $data);
    }
}
