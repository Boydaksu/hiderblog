<?php

declare(strict_types=1);

namespace Core\Controllers;

use Core\App;
use Core\Config;
use Core\Content\ContentAccessPolicy;
use Core\Content\ContentRepresentation;
use Core\Content\ContentLocker;
use Core\Content\PostRepository;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Enums\TaxonomyType;
use Core\Media\OgImageGenerator;
use Core\Request;
use Core\Response;
use Core\Security\SafetyFlags;
use Core\Seo\FeedGenerator;
use Core\SeoEngine;

/**
 * Public 2026 SEO & GEO endpoints: robots.txt, llms.txt, chunked XML sitemaps,
 * AI-bot clean Markdown endpoints (.md), dynamic 1200x630 OG PNGs, IndexNow key verification, and 301/410/404 fallback.
 */
final class SeoController
{
    public function __construct(
        private readonly SeoEngine $seo,
        private readonly PostRepository $posts,
        private readonly OgImageGenerator $og,
        private readonly Config $config,
        private readonly FeedGenerator $feeds,
        private readonly ContentLocker $locker,
        private readonly ?ContentAccessPolicy $accessPolicy = null,
        private readonly ?App $app = null,
    ) {}

    public function robots(Request $request): Response
    {
        return Response::text($this->seo->generateRobotsTxt())
            ->withCacheControl(3600)
            ->withLiteSpeedCache(3600, ['seo', 'robots']);
    }

    public function adsTxt(Request $request): Response
    {
        $content = $this->seo->generateAdsTxt();
        if ($content === '') {
            return Response::error(HttpStatus::NOT_FOUND, 'ads.txt yapılandırılmamış.');
        }

        return Response::text($content)
            ->withCacheControl(3600)
            ->withLiteSpeedCache(3600, ['seo', 'ads_txt']);
    }

    public function llmsTxt(Request $request): Response
    {
        if (!$this->seo->isLlmsTxtEnabled || $this->seo->isHiddenFromSearch) {
            return Response::error(HttpStatus::NOT_FOUND, 'llms.txt devre dışı.', $request->wantsJson)
                ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }

        return Response::markdown($this->seo->generateLlmsTxt())
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['seo', 'llms']);
    }

    public function feedJson(Request $request): Response
    {
        $lang = $request->routeParam('lang') ?? $request->queryParam('lang');
        $cleanLang = is_string($lang) && trim($lang) !== '' ? strtolower(trim($lang)) : null;

        if ($this->seo->isHiddenFromSearch) {
            return (new Response(
                $this->feeds->renderEmptyJsonFeed(),
                HttpStatus::OK,
                ['Content-Type' => 'application/feed+json; charset=UTF-8'],
            ))
                ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                ->withNoCache();
        }

        return (new Response(
            $this->feeds->renderJsonFeed($cleanLang),
            HttpStatus::OK,
            ['Content-Type' => 'application/feed+json; charset=UTF-8'],
        ))
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['feed', 'posts']);
    }

    public function feedRss(Request $request): Response
    {
        $lang = $request->routeParam('lang') ?? $request->queryParam('lang');
        $cleanLang = is_string($lang) && trim($lang) !== '' ? strtolower(trim($lang)) : null;

        if ($this->seo->isHiddenFromSearch) {
            return (new Response(
                $this->feeds->renderEmptyRssXml(),
                HttpStatus::OK,
                ['Content-Type' => 'application/rss+xml; charset=UTF-8'],
            ))
                ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                ->withNoCache();
        }

        return (new Response(
            $this->feeds->renderRssXml($cleanLang),
            HttpStatus::OK,
            ['Content-Type' => 'application/rss+xml; charset=UTF-8'],
        ))
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['feed', 'posts']);
    }

    public function feedAuto(Request $request): Response
    {
        $accept = strtolower($request->header('accept') ?? '');
        if (str_contains($accept, 'application/feed+json') || $request->wantsJson) {
            return $this->feedJson($request);
        }

        return $this->feedRss($request);
    }

    public function sitemapIndex(Request $request): Response
    {
        return Response::xml($this->seo->generateSitemapIndex())
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['seo', 'sitemap']);
    }

    public function sitemapPosts(Request $request): Response
    {
        $page = max(1, (int) $request->routeParam('page', 1));
        if (!$this->seo->hasPostsSitemapPage('post', $page)) {
            return Response::error(HttpStatus::NOT_FOUND, 'Site haritası sayfası bulunamadı.');
        }

        return Response::xml($this->seo->generatePostsSitemap('post', $page))
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['seo', 'sitemap', 'posts']);
    }

    public function sitemapPages(Request $request): Response
    {
        $page = max(1, (int) $request->routeParam('page', 1));
        if (!$this->seo->hasPostsSitemapPage('page', $page)) {
            return Response::error(HttpStatus::NOT_FOUND, 'Site haritası sayfası bulunamadı.');
        }

        return Response::xml($this->seo->generatePostsSitemap('page', $page))
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['seo', 'sitemap', 'pages']);
    }

    public function sitemapTaxonomies(Request $request): Response
    {
        return Response::xml($this->seo->generateTaxonomiesSitemap())
            ->withCacheControl(1800)
            ->withLiteSpeedCache(1800, ['seo', 'sitemap', 'taxonomies']);
    }

    public function postMarkdown(Request $request): Response
    {
        $lang = (string) $request->routeParam('lang', $this->config->defaultLocale);
        $slug = (string) $request->routeParam('slug', '');

        return $this->renderPostMarkdownResponse($request, $lang, $slug);
    }

    public function postMarkdownDefaultLang(Request $request): Response
    {
        $slug = (string) $request->routeParam('slug', '');

        return $this->renderPostMarkdownResponse($request, $this->config->defaultLocale, $slug);
    }

    private function renderPostMarkdownResponse(Request $request, string $lang, string $slug): Response
    {
        if (!$this->seo->isMarkdownEndpointEnabled) {
            return $this->seo->handleFallback($request);
        }

        $post = $this->posts->findBySlug($lang, $slug, PostStatus::PUBLISHED);
        if ($post === null) {
            return $this->seo->handleFallback($request);
        }

        // Unified ContentAccessPolicy evaluation across all Markdown endpoints
        $policy = $this->accessPolicy ?? ($this->app?->has(ContentAccessPolicy::class) ? $this->app->make(ContentAccessPolicy::class) : null);
        $decision = $policy?->resolve(null, $post, ContentRepresentation::MARKDOWN, [
            'request' => $request,
            'app' => $this->app,
        ]);

        if ($decision !== null && $decision->level->isDeny()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_LOCKED_PRIVATE_EXPORTS,
                false,
                'Kilitli/özel içerik için herkese açık Markdown çıktısı geçici olarak kapalıdır.',
            );
        }

        // Fallback safety check if policy was null
        if ($decision === null && $this->locker->isPostLocked($post) && !SafetyFlags::fromConfig($this->config)->lockedPrivateExportsAllowed()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_LOCKED_PRIVATE_EXPORTS,
                false,
                'Kilitli/özel içerik için herkese açık Markdown çıktısı geçici olarak kapalıdır.',
            );
        }

        $markdownContent = $this->seo->renderPostAsMarkdown($post, $decision);
        $mdRes = Response::markdown($markdownContent)
            ->withHeader('Vary', 'Accept');

        // Any locked or personalized markdown response MUST NOT be cached publicly or in LiteSpeed
        if ($this->locker->isPostLocked($post) || ($decision !== null && $decision->cacheScope->isPrivateNoStore())) {
            return $mdRes->withNoCache();
        }

        return $mdRes
            ->withCacheControl(3600)
            ->withLiteSpeedCache(3600, ['post:' . (int) $post['id'], 'markdown']);
    }

    public function indexNowKey(Request $request): Response
    {
        $candidate = (string) $request->routeParam('key', '');
        if (!$this->seo->verifyIndexNowKey($candidate)) {
            return $this->seo->handleFallback($request);
        }

        return Response::text($this->seo->indexNowKey)
            ->withCacheControl(86400);
    }

    public function ogImage(Request $request): Response
    {
        if (!$this->og->isEnabled) {
            return Response::error(HttpStatus::NOT_FOUND, 'Dinamik OG görsel üreticisi devre dışı.');
        }

        $lang = strtolower(trim((string) $request->routeParam('lang', $this->config->defaultLocale)));
        $slug = strtolower(trim((string) $request->routeParam('slug', '')));
        $post = $this->posts->findBySlug($lang, $slug, PostStatus::PUBLISHED);

        if ($post === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'Yazı bulunamadı.');
        }

        $categoryName = '';
        foreach (($post['taxonomies'] ?? []) as $tax) {
            if (($tax['type'] ?? '') === TaxonomyType::CATEGORY->value) {
                $categoryName = (string) ($tax['name'] ?? '');
                break;
            }
        }

        $generated = $this->og->generateForPost($post, $categoryName);
        $etag = $generated['etag'];
        $ifNoneMatch = trim($request->header('if-none-match') ?? '');

        if ($ifNoneMatch !== '' && trim($ifNoneMatch, '"W/ ') === trim($etag, '"W/ ')) {
            return (new Response('', HttpStatus::NOT_MODIFIED))
                ->withETag($etag)
                ->withCacheControl(86400)
                ->withHeader('X-OG-Cache', $generated['cached'] ? 'HIT' : 'MISS');
        }

        return (new Response($generated['bytes'], HttpStatus::OK, [
            'Content-Type' => 'image/png',
            'X-OG-Cache' => $generated['cached'] ? 'HIT' : 'MISS',
        ]))
            ->withETag($etag)
            ->withCacheControl(86400)
            ->withLiteSpeedCache(86400, ['og', 'post:' . (int) $post['id']]);
    }

    public function fallback(Request $request): Response
    {
        return $this->seo->handleFallback($request);
    }
}
