<?php

declare(strict_types=1);

namespace Core\Seo;

use Core\Controllers\SeoController;
use Core\Router;

/**
 * Registers public 2026 SEO & GEO routes and the 301/410/404 Router fallback.
 */
final class SeoRoutes
{
    public static function register(Router $router, bool $ogImages = true): void
    {
        $router->get('/robots.txt', [SeoController::class, 'robots'], 'seo.robots');
        $router->get('/ads.txt', [SeoController::class, 'adsTxt'], 'seo.ads_txt');
        $router->get('/llms.txt', [SeoController::class, 'llmsTxt'], 'seo.llms');
        $router->get('/feed.json', [SeoController::class, 'feedJson'], 'seo.feed.json');
        $router->get('/feed.xml', [SeoController::class, 'feedRss'], 'seo.feed.rss');
        $router->get('/rss.xml', [SeoController::class, 'feedRss'], 'seo.feed.rss_alias');
        $router->get('/feed', [SeoController::class, 'feedAuto'], 'seo.feed.auto');
        $router->get('/{lang:[a-z]{2}}/feed.json', [SeoController::class, 'feedJson'], 'seo.feed.json.lang');
        $router->get('/{lang:[a-z]{2}}/feed.xml', [SeoController::class, 'feedRss'], 'seo.feed.rss.lang');
        $router->get('/sitemap.xml', [SeoController::class, 'sitemapIndex'], 'seo.sitemap.index');
        $router->get('/sitemap-posts-{page:\d+}.xml', [SeoController::class, 'sitemapPosts'], 'seo.sitemap.posts');
        $router->get('/sitemap-pages-{page:\d+}.xml', [SeoController::class, 'sitemapPages'], 'seo.sitemap.pages');
        $router->get('/sitemap-taxonomies.xml', [SeoController::class, 'sitemapTaxonomies'], 'seo.sitemap.taxonomies');

        // Clean AI-bot Markdown endpoints
        $router->get('/{lang:[a-z]{2}}/{slug:[a-z0-9\-]+}.md', [SeoController::class, 'postMarkdown'], 'seo.markdown.lang');
        $router->get('/{slug:[a-z0-9\-]+}.md', [SeoController::class, 'postMarkdownDefaultLang'], 'seo.markdown.default');

        // Dynamic 1200x630 OpenGraph social image endpoint
        if ($ogImages) {
            $router->get('/og/{lang:[a-z]{2}}/{slug:[a-z0-9\-]+}.png', [SeoController::class, 'ogImage'], 'seo.og_image');
        }

        // IndexNow virtual key verification file
        $router->get('/{key:[a-fA-F0-9]{16,64}}.txt', [SeoController::class, 'indexNowKey'], 'seo.indexnow.key');

        // Automatic 301/410 Redirects & 404 Hunter fallback
        $router->fallback([SeoController::class, 'fallback']);
    }
}
