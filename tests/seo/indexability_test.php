<?php

declare(strict_types=1);

/**
 * SEO & performance: one indexability policy for head tags + sitemap, paginated archive canonicals,
 * empty / out-of-range archives, home card data, bounded query counts (no N+1) and cache-friendly ads.
 */

use Core\App;
use Core\Config;
use Core\Content\PostRepository;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Installer;
use Core\MediaEngine;
use Core\Request;
use Core\SeoEngine;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_seo_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);

$rmDir = static function (string $dir) use (&$rmDir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) {
        $item->isDir() || $item->isLink() && is_dir($item->getPathname()) ? @rmdir($item->getPathname()) || @unlink($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
};

try {
    $siteDir = $tmpRoot . '/site';
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'storage/backups', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    @symlink($repoRoot . '/themes', $siteDir . '/themes');
    $install = (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'SEO Testi', 'site_url' => 'http://127.0.0.1', 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => 'yonetim-seo',
        'admin_username' => 'seoadmin', 'admin_email' => 'admin@example.com', 'admin_display_name' => 'SEO Admin',
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('site_installed', ($install['ok'] ?? false) === true);
    $cfg = (array) require $siteDir . '/config.php';
    if (!is_dir($siteDir . '/themes')) {
        $cfg['paths']['themes'] = $repoRoot . '/themes';
    }

    Core\Event::clear();
    $app = new App($siteDir, new Config($siteDir, $cfg, true), registerErrorHandlers: false);
    $app->boot();
    /** @var Database $db */
    $db = $app->make(Database::class);
    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    /** @var SeoEngine $seo */
    $seo = $app->make(SeoEngine::class);
    /** @var MediaEngine $media */
    $media = $app->make(MediaEngine::class);
    /** @var TaxonomyRepository $tax */
    $tax = $app->make(TaxonomyRepository::class);
    $adminId = (int) $db->fetchColumn('SELECT id FROM users ORDER BY id LIMIT 1');
    $get = static fn(string $path, array $q = []): Core\Response => $app->handle(new Request(HttpMethod::GET, $path, query: $q, headers: []));

    // A real image for card pictures
    $png = $tmpRoot . '/kapak.png';
    $im = imagecreatetruecolor(800, 450);
    imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 160));
    imagepng($im, $png);
    $cover = $media->importFromFile($png, 'kapak.png', 'Kapak');

    $n = 0;
    $newPost = static function (array $over = []) use ($posts, $adminId, &$n): int {
        $n++;

        return $posts->create(array_merge([
            'type' => 'post', 'status' => 'published', 'lang' => 'tr', 'slug' => 'seo-yazi-' . $n, 'title' => 'SEO Yazı ' . $n,
            'excerpt' => 'Kart özeti ' . $n, 'content' => 'İçerik', 'content_format' => 'markdown',
            'published_at' => gmdate('Y-m-d H:i:s', time() - 3600 * $n),
        ], $over), $adminId);
    };

    $catId = $tax->create(['type' => 'category', 'lang' => 'tr', 'name' => 'Rehberler', 'slug' => 'rehberler', 'description' => 'Adım adım teknik rehberler.']);
    $emptyCat = $tax->create(['type' => 'category', 'lang' => 'tr', 'name' => 'Boş Kategori', 'slug' => 'bos-kategori']);
    for ($i = 0; $i < 3; $i++) {
        $newPost(['featured_image_id' => $cover->id, 'taxonomy_ids' => [$catId]]);
    }

    // ---------------------------------------------------------------- query counts (no N+1)
    $countQueries = static function (string $path) use ($db, $get, $app): int {
        $app->make(Core\Cache::class)->purgeAll(); // measure a full (uncached) render
        $before = $db->queryCount;
        $get($path);

        return $db->queryCount - $before;
    };
    $countQueries('/tr'); // warm-up: one-time settings/cron bookkeeping is not part of the page cost
    $homeSmall = $countQueries('/tr');
    $archSmall = $countQueries('/tr/category/rehberler');
    for ($i = 0; $i < 9; $i++) {
        $newPost(['featured_image_id' => $cover->id, 'taxonomy_ids' => [$catId]]);
    }
    $homeBig = $countQueries('/tr');
    $archBig = $countQueries('/tr/category/rehberler');
    $assert('home_query_count_independent_of_posts', $homeBig === $homeSmall && $homeBig <= 25, "3 posts={$homeSmall}, 12 posts={$homeBig}");
    $assert('archive_query_count_independent_of_posts', $archBig === $archSmall && $archBig <= 25, "3 posts={$archSmall}, 12 posts={$archBig}");

    // ---------------------------------------------------------------- home cards
    $home = $get('/tr');
    $assert('home_cards_have_summary_and_picture', str_contains($home->body, 'Kart özeti 1') && substr_count($home->body, '<picture') >= 12, 'pictures=' . substr_count($home->body, '<picture'));

    // ---------------------------------------------------------------- pagination canonicals
    for ($i = 0; $i < 2; $i++) {
        $newPost(['taxonomy_ids' => [$catId]]);
    }
    $home2 = $get('/tr', ['page' => '2']);
    $assert(
        'paginated_home_self_canonical',
        $home2->statusCode === 200 && str_contains($home2->body, '<link rel="canonical" href="http://127.0.0.1/tr?page=2">') && str_contains($home2->body, 'Sayfa 2'),
    );
    $assert('page_one_canonical_has_no_query', str_contains($home->body, '<link rel="canonical" href="http://127.0.0.1/tr">'));
    $assert('out_of_range_page_404', $get('/tr', ['page' => '99'])->statusCode === 404 && $get('/tr/category/rehberler', ['page' => '50'])->statusCode === 404);

    $arch = $get('/tr/category/rehberler');
    $arch2 = $get('/tr/category/rehberler', ['page' => '2']);
    $assert(
        'archive_head_tags',
        str_contains($arch->body, '<meta name="description" content="Adım adım teknik rehberler.">')
            && str_contains($arch->body, '<link rel="canonical" href="http://127.0.0.1/tr/category/rehberler">')
            && str_contains($arch2->body, '<link rel="canonical" href="http://127.0.0.1/tr/category/rehberler?page=2">'),
    );
    $empty = $get('/tr/category/bos-kategori');
    $assert('empty_archive_noindex', $empty->statusCode === 200 && str_contains($empty->body, '<meta name="robots" content="noindex, follow">'));

    // ---------------------------------------------------------------- per-post noindex + canonical vs sitemap
    $hidden = $newPost(['slug' => 'gizli-yazi', 'robots_noindex' => '1']);
    $foreign = $newPost(['slug' => 'kopya-yazi', 'canonical_url' => 'https://baska.example.test/orijinal']);
    $selfCanon = $newPost(['slug' => 'kendi-canonical', 'canonical_url' => 'http://127.0.0.1/tr/kendi-canonical']);
    $draft = $newPost(['slug' => 'taslak-yazi', 'status' => 'draft']);
    $assert('noindex_flag_saved', (int) $posts->findById($hidden)['robots_noindex'] === 1);

    $hiddenPage = $get('/tr/gizli-yazi');
    $foreignPage = $get('/tr/kopya-yazi');
    $assert('noindex_post_has_robots_meta', $hiddenPage->statusCode === 200 && str_contains($hiddenPage->body, '<meta name="robots" content="noindex, follow">'));
    $assert('normal_post_has_no_robots_meta', !str_contains($get('/tr/seo-yazi-1')->body, 'name="robots"'));
    $assert('foreign_canonical_in_head', str_contains($foreignPage->body, '<link rel="canonical" href="https://baska.example.test/orijinal">'));

    $sitemap = $seo->generatePostsSitemap('post', 1);
    $assert(
        'sitemap_follows_policy',
        !str_contains($sitemap, '/tr/gizli-yazi') && !str_contains($sitemap, '/tr/kopya-yazi') && !str_contains($sitemap, '/tr/taslak-yazi')
            && str_contains($sitemap, '/tr/kendi-canonical') && str_contains($sitemap, '/tr/seo-yazi-1<'),
    );
    $taxMap = $seo->generateTaxonomiesSitemap();
    $assert('taxonomy_sitemap_skips_empty_and_has_lastmod', str_contains($taxMap, '/tr/category/rehberler') && !str_contains($taxMap, 'bos-kategori') && str_contains($taxMap, '<lastmod>'));
    $index = $seo->generateSitemapIndex();
    $assert('sitemap_index_ok', str_contains($index, 'sitemap-posts-1.xml') && str_contains($index, 'sitemap-taxonomies.xml'));

    // noindex via the editor form (unchecked box sends the hidden 0)
    $posts->update($hidden, ['robots_noindex' => '0'], $adminId);
    $assert('partial_update_keeps_slug', $posts->findById($hidden)['slug'] === 'gizli-yazi', (string) $posts->findById($hidden)['slug']);
    $assert('noindex_can_be_cleared', (int) $posts->findById($hidden)['robots_noindex'] === 0 && str_contains($seo->generatePostsSitemap('post', 1), '/tr/gizli-yazi'));

    // ---------------------------------------------------------------- ads: cacheable by default
    $db->insert('ad_slots', ['name' => 'Mobil yan', 'position' => 'sidebar', 'device' => 'mobile', 'html_code' => '<div class="ad">MOBIL</div>', 'is_active' => 1]);
    $db->insert('ad_slots', ['name' => 'Masaüstü yan', 'position' => 'sidebar', 'device' => 'desktop', 'html_code' => '<div class="ad">MASAUSTU</div>', 'is_active' => 1]);
    $app->make(Core\Cache::class)->purgeAll(); // the admin ads screen purges the page cache on save
    $app->make(Modules\Ads\AdManager::class)->resetRuntimeCache(); // same request object: drop in-memory slots
    $withAds = $get('/tr/category/rehberler');
    $assert(
        'device_ads_keep_pages_cacheable',
        !str_contains(strtolower((string) $withAds->header('Vary')), 'user-agent') && str_contains($withAds->body, 'MOBIL') && str_contains($withAds->body, 'MASAUSTU'),
        'Vary=' . (string) $withAds->header('Vary'),
    );

    // ---------------------------------------------------------------- archive head tags (OG + JSON-LD)
    $app->make(Core\Cache::class)->purgeAll();
    $ld = static function (string $html): array {
        preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $j = json_decode($m[1] ?? '', true);

        return array_map(static fn(array $n): string => (string) $n['@type'], is_array($j['@graph'] ?? null) ? $j['@graph'] : []);
    };
    $homeHtml = $get('/tr')->body;
    $assert('home_og_tags', str_contains($homeHtml, '<meta property="og:type" content="website">') && str_contains($homeHtml, '<meta property="og:locale" content="tr_TR">') && str_contains($homeHtml, 'property="og:image"'));
    $assert('home_jsonld_website_search', in_array('WebSite', $ld($homeHtml), true) && str_contains($homeHtml, '"SearchAction"') && str_contains($homeHtml, '"ItemList"'));
    $catHtml = $get('/tr/category/rehberler')->body;
    $assert('category_jsonld_collection', array_intersect(['CollectionPage', 'BreadcrumbList'], $ld($catHtml)) === ['CollectionPage', 'BreadcrumbList'] || (in_array('CollectionPage', $ld($catHtml), true) && in_array('BreadcrumbList', $ld($catHtml), true)), implode(',', $ld($catHtml)));
    $assert('category_has_description', preg_match('#<meta name="description" content="[^"]{20,}">#', $catHtml) === 1, 'generated when the category has none');
    $authorSlug = (string) $db->fetchColumn('SELECT author_slug FROM users WHERE id = ?', [$adminId]);
    $authorHtml = $get('/tr/author/' . $authorSlug)->body;
    $assert('author_profile_page', str_contains($authorHtml, 'content="profile"') && in_array('ProfilePage', $ld($authorHtml), true));
    $searchHtml = $get('/tr/ara', ['q' => 'seo'])->body;
    $assert('search_noindex_without_jsonld', str_contains($searchHtml, 'noindex, follow') && !str_contains($searchHtml, 'application/ld+json') && !str_contains($searchHtml, 'rel="canonical"'));
    $bare = $posts->create(['type' => 'post', 'status' => 'published', 'lang' => 'tr', 'slug' => 'ozetsiz-yazi', 'title' => 'Özetsiz yazı', 'excerpt' => '', 'content' => "Bu yazının özeti yok ama ilk paragrafı arama sonucunda açıklama olarak kullanılmalı ve yaklaşık yüz elli beş karakterde kelime sınırında kesilmeli ki Google'da yarım kelime görünmesin, okur da ne okuyacağını anlasın.\n\n## Başlık", 'content_format' => 'markdown'], $adminId);
    $bareHtml = $get('/tr/ozetsiz-yazi')->body;
    $assert('post_description_from_content', preg_match('#<meta name="description" content="Bu yazının özeti yok[^"]{60,}…">#u', $bareHtml) === 1);
    $assert('post_article_meta', str_contains($bareHtml, 'property="article:published_time"') && str_contains($bareHtml, 'property="og:locale"'));

    // Pre-launch: hide the whole site from search engines, then switch back.
    $seo->updateSettings(['seo_hide_from_search' => '1']);
    $app->make(Core\Cache::class)->purgeAll();
    $hiddenRobots = $get('/robots.txt')->body;
    $hiddenPostRes = $get('/tr/seo-yazi-1');
    $hiddenPostHtml = $hiddenPostRes->body;
    $hiddenLlms = $get('/llms.txt');
    $hiddenFeed = $get('/tr/feed.xml');
    $assert('hidden_site_robots_disallow_all', str_contains($hiddenRobots, "Disallow: /\n") && !str_contains($hiddenRobots, 'Sitemap:'), $hiddenRobots);
    $assert('hidden_site_pages_noindex', str_contains($hiddenPostHtml, '<meta name="robots" content="noindex, nofollow">'));
    $assert('hidden_site_x_robots_header', strtolower((string) $hiddenPostRes->header('X-Robots-Tag')) === 'noindex, nofollow');
    $assert('hidden_site_llms_404', $hiddenLlms->statusCode === 404 && strtolower((string) $hiddenLlms->header('X-Robots-Tag')) === 'noindex, nofollow');
    $assert('hidden_site_feed_empty', !str_contains($hiddenFeed->body, '<item>') && strtolower((string) $hiddenFeed->header('X-Robots-Tag')) === 'noindex, nofollow');
    $assert('hidden_site_sitemap_empty', !str_contains($seo->generatePostsSitemap('post', 1), '<loc>'));
    $docHidden = (new Core\Support\HealthCheck($app))->run();
    $seoWarn = array_values(array_filter($docHidden['checks'], static fn(array $c): bool => $c['id'] === 'seo_hidden' && $c['level'] === 'warn'));
    $assert('health_check_warns_when_hidden', $seoWarn !== []);
    $seo->updateSettings(['seo_hide_from_search' => '0']);
    $app->make(Core\Cache::class)->purgeAll();
    $assert('visible_again_after_launch', !str_contains($get('/tr/seo-yazi-1')->body, 'name="robots"') && str_contains($get('/robots.txt')->body, 'Sitemap:'));

    // UTC date conversion stays UTC even under Europe/Istanbul timezone.
    $prevTz = date_default_timezone_get();
    date_default_timezone_set('Europe/Istanbul');
    $utcIso = Core\Support\UtcDate::toIso8601('2026-05-01 12:00:00');
    date_default_timezone_set($prevTz);
    $assert('utc_date_ignores_local_timezone', $utcIso === '2026-05-01T12:00:00+00:00', $utcIso);

    // Static page emits website og:type and WebPage JSON-LD (not Article).
    $posts->create(['type' => 'page', 'status' => 'published', 'lang' => 'tr', 'slug' => 'hakkimda-sayfa', 'title' => 'Hakkımda', 'excerpt' => 'Sayfa özeti', 'content' => '<p>İçerik</p>', 'content_format' => 'html'], $adminId);
    $pageHtml = $get('/tr/hakkimda-sayfa')->body;
    $assert('static_page_og_website_and_webpage_ld', str_contains($pageHtml, '<meta property="og:type" content="website">') && !str_contains($pageHtml, 'article:published_time') && in_array('WebPage', $ld($pageHtml), true) && !in_array('Article', $ld($pageHtml), true));

    // Out-of-range sitemap returns 404.
    $assert('out_of_range_sitemap_returns_404', $get('/sitemap-posts-99.xml')->statusCode === 404);

    // Speculation rules do not expose adminPath.
    $specPatterns = $app->make(Core\Performance\SpeculationRules::class)->excludedPathPatterns();
    $assert('speculation_does_not_leak_admin_path', !in_array('/' . trim($app->config->adminPath, '/'), $specPatterns, true));
} finally {
    Core\Event::clear();
    $rmDir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'seo/indexability',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
