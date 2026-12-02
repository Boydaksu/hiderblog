<?php

declare(strict_types=1);

/**
 * Faz 3 (v1.3.0) Tasarım, Tema ve Arama Modernizasyonu doğrulama testleri:
 *  1. Translator (TR/EN + parametre ikamesi) & Tema Özelleştirici (logo, favicon, accent, footer)
 *  2. templates/page.php, templates/404.php (HTTP 404), templates/maintenance.php (HTTP 503) & çeviri yönlendirme
 *  3. Migration 0008_fts_search + SearchEngine (Türkçe katlama, çok kelimeli FTS5 + <mark>, kilitli gövde sızıntı engeli)
 *  4. WpWxrImporter (wpautop, [paywall] & [1] koruması, kategori & yorum hiyerarşisi + comment_date_gmt)
 *  5. Admin UX: toplu işlem (POST /posts/bulk), revizyon diff (GET /posts/{id}/revisions/{revId}/diff), sekmeli /seo
 */

use Core\App;
use Core\Config;
use Core\Content\PostRepository;
use Core\Content\SearchEngine;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Session;
use Core\Support\Translator;
use Modules\WpImporter\WpWxrImporter;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$rmDir = static function (string $dir) use (&$rmDir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            $rmDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};

$extractCookie = static function (Core\Response $res, string $name = 'hb_session'): string {
    foreach ($res->cookies as $c) {
        if ($c->name === $name) {
            return $c->value;
        }
    }
    return '';
};

$extractCsrf = static function (string $html): string {
    return preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
};

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_phase3_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    $adminPath = '/yonetim-p3';
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Faz3Test',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => ltrim($adminPath, '/'),
        'admin_username' => 'p3admin',
        'admin_email' => 'p3@example.test',
        'admin_display_name' => 'Faz 3 Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);

    $cfg = (array) require $siteDir . '/config.php';
    $cfg['paths']['themes'] = $repoRoot . '/themes';
    $cfg['app']['env'] = 'testing';
    $cfg['app']['debug'] = true;

    $bootApp = static function (array $override = []) use ($siteDir, $cfg): App {
        Event::clear();
        $merged = array_replace_recursive($cfg, $override);
        $app = new App($siteDir, new Config($siteDir, $merged, loadedFromFile: true), registerErrorHandlers: false);
        $app->boot();
        return $app;
    };

    $app = $bootApp();
    /** @var Database $db */
    $db = $app->make(Database::class);
    $migrator = new Migrator($db, $repoRoot . '/core/Database/migrations');
    $migrator->migrate();

    $srv = ['HTTP_HOST' => '127.0.0.1'];

    // 1. Translator (TR/EN + interpolation)
    Translator::clearCache();
    $tr = Translator::forLocale('tr', $repoRoot . '/themes/default');
    $en = Translator::forLocale('en', $repoRoot . '/themes/default');
    $assert('translator_tr_and_en_interpolation', $tr->get('results_for', ['query' => 'php', 'total' => 4]) === '“php” için 4 sonuç' && $en->get('results_for', ['query' => 'php', 'total' => 4]) === '4 result(s) for “php”');

    // Login as admin
    $loginGet = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $csrf = $extractCsrf($loginGet->body);
    $loginPost = $app->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $csrf, 'identifier' => 'p3admin', 'password' => 'StrongPassphrase!2026'],
        server: $srv,
    ));
    $sid = $extractCookie($loginPost) ?: $sid;
    $assert('admin_login_ok', $loginPost->statusCode === 303);

    $themesGet = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/themes', cookies: ['hb_session' => $sid], server: $srv));
    $csrf = $extractCsrf($themesGet->body);

    // 2. Theme Customizer save + frontend rendering
    $appSaveTheme = $app->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/themes/appearance',
        cookies: ['hb_session' => $sid],
        post: [
            '_csrf' => $csrf,
            'color_mode' => 'light',
            'logo_url' => '/uploads/brand-logo.webp',
            'favicon_url' => '/uploads/favicon.png',
            'accent_color' => '#1e40af',
            'footer_text' => '© 2026 Özel Telif',
            'footer_links' => "Hakkında | /tr/hakkimizda\nİletişim | https://example.test/contact",
        ],
        server: $srv,
    ));
    $assert('theme_customizer_saved', $appSaveTheme->statusCode === 303);

    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $pageId = $posts->create([
        'type' => 'page',
        'status' => 'published',
        'lang' => 'tr',
        'slug' => 'hakkimizda',
        'title' => 'Hakkımızda Sayfası',
        'excerpt' => 'Kurumsal sayfa',
        'content' => "## Biz Kimiz\n\nSade sayfa içeriği.",
        'content_format' => 'markdown',
    ], 1);

    $postTrId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'slug' => 'turkce-arama-rehberi',
        'title' => 'Şişli ve İstanbul Rehberi',
        'excerpt' => 'İstanbul içi özel notlar',
        'content' => "## Başlangıç\n\nİstanbul Şişli bölgesindeki ağaçlar ve güneşli sokaklar hakkında detaylı gezi yazısı.",
        'content_format' => 'markdown',
    ], 1);
    $postEnId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'en',
        'slug' => 'istanbul-travel-guide',
        'title' => 'Istanbul Travel Guide',
        'excerpt' => 'Travel guide summary',
        'content' => 'Detailed English travel notes.',
        'content_format' => 'markdown',
    ], 1);
    $posts->linkTranslation($postTrId, $postEnId);

    $lockedPostId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'slug' => 'kilitli-yazi',
        'title' => 'Açık Başlık',
        'excerpt' => 'Herkese açık özet',
        'content' => "## Kısım\n\n[paywall]\n\nGIZLI_KELIME_X99 arama sonucunda kesinlikle görünmemeli.",
        'content_format' => 'markdown',
        'is_locked' => 1,
        'lock_type' => 'email',
    ], 1);

    $appFront = $bootApp();
    $pageRes = $appFront->handle(Request::create(HttpMethod::GET, '/tr/hakkimizda', server: $srv));
    $assert(
        'static_page_renders_clean_template_and_customizer',
        $pageRes->statusCode === 200
            && str_contains($pageRes->body, 'page-article')
            && !str_contains($pageRes->body, 'id="comments"')
            && str_contains($pageRes->body, '/uploads/brand-logo.webp')
            && str_contains($pageRes->body, 'rel="icon" href="/uploads/favicon.png"')
            && str_contains($pageRes->body, '--accent:#1e40af')
            && str_contains($pageRes->body, 'Özel Telif'),
    );

    $singleRes = $appFront->handle(Request::create(HttpMethod::GET, '/tr/turkce-arama-rehberi', server: $srv));
    $assert('lang_switcher_points_to_translated_slug', $singleRes->statusCode === 200 && str_contains($singleRes->body, 'href="/en/istanbul-travel-guide"'));

    // 404 theme template
    $notFoundRes = $appFront->handle(Request::create(HttpMethod::GET, '/tr/olmayan-bir-sayfa-xyz', server: $srv));
    $assert('theme_404_renders_with_http_404', $notFoundRes->statusCode === 404 && str_contains($notFoundRes->body, 'error-404') && str_contains($notFoundRes->body, 'Şişli ve İstanbul Rehberi'));

    // Maintenance theme template (HTTP 503 without active admin session)
    $appFront->make(Core\MaintenanceMode::class)->saveSettings([
        'maintenance_enabled' => '1',
        'maintenance_title' => 'Bakım Testi',
        'maintenance_message' => 'Az sonra döneceğiz.',
        'maintenance_retry_after' => 1800,
        'maintenance_allow_admins' => '1',
    ]);
    $appMaint = $bootApp();
    $maintRes = $appMaint->handle(Request::create(HttpMethod::GET, '/tr', server: $srv));
    $assert('theme_maintenance_renders_503', $maintRes->statusCode === 503 && str_contains($maintRes->body, 'maintenance-card') && str_contains($maintRes->body, 'Bakım Testi'));
    $appMaint->make(Core\MaintenanceMode::class)->saveSettings([
        'maintenance_enabled' => '0',
        'maintenance_title' => 'Bakım Testi',
        'maintenance_message' => 'Bitti.',
        'maintenance_retry_after' => 1800,
        'maintenance_allow_admins' => '1',
    ]);

    // 3. Turkish FTS5 Search + snippet highlight + locked body protection
    /** @var SearchEngine $searchEngine */
    $searchEngine = $appFront->make(SearchEngine::class);
    $assert('fts5_virtual_table_active', $searchEngine->isFtsAvailable());

    // Turkish diacritic-insensitive query ("sisli agaclar") finds "Şişli ... ağaçlar"
    $searchHits = $searchEngine->search('sisli agaclar', 'tr');
    $assert(
        'search_turkish_folding_and_snippet_mark',
        $searchHits['total'] === 1
            && ($searchHits['items'][0]['slug'] ?? '') === 'turkce-arama-rehberi'
            && str_contains((string) ($searchHits['items'][0]['search_snippet'] ?? ''), '<mark>'),
    );

    // Locked body must NOT match or leak
    $lockedSearch = $searchEngine->search('GIZLI_KELIME_X99', 'tr');
    $assert('search_never_leaks_locked_body', $lockedSearch['total'] === 0);

    $searchPageRes = $appFront->handle(Request::create(HttpMethod::GET, '/tr/ara?q=sisli', server: $srv));
    $assert('search_http_renders_highlighted_snippet', $searchPageRes->statusCode === 200 && str_contains($searchPageRes->body, '<mark>Şişli</mark>'));

    // 4. WpWxrImporter: wpautop, [paywall], [1], category hierarchy & comment hierarchy + date
    /** @var WpWxrImporter $importer */
    $importer = $app->make(WpWxrImporter::class);
    $cleanedWp = $importer->cleanContent("İlk paragraf.\n\n[paywall]\n\nDipnot [1] ve gizli [vc_row]Kısım[/vc_row].");
    $assert(
        'wp_importer_wpautop_preserves_paywall_and_footnotes',
        str_contains($cleanedWp, '<p>İlk paragraf.</p>')
            && str_contains($cleanedWp, '[paywall]')
            && str_contains($cleanedWp, '[1]')
            && !str_contains($cleanedWp, '[vc_row]'),
        $cleanedWp,
    );

    $wxrXml = $siteDir . '/test-export.xml';
    file_put_contents($wxrXml, <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0"
  xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"
  xmlns:content="http://purl.org/rss/1.0/modules/content/"
  xmlns:wp="http://wordpress.org/export/1.2/">
  <channel>
    <link>https://old.example.test</link>
    <wp:category>
      <wp:term_id>10</wp:term_id>
      <wp:category_nicename>yazilim</wp:category_nicename>
      <wp:category_parent></wp:category_parent>
      <wp:cat_name><![CDATA[Yazılım]]></wp:cat_name>
    </wp:category>
    <wp:category>
      <wp:term_id>11</wp:term_id>
      <wp:category_nicename>php-dersleri</wp:category_nicename>
      <wp:category_parent>yazilim</wp:category_parent>
      <wp:cat_name><![CDATA[PHP Dersleri]]></wp:cat_name>
    </wp:category>
    <item>
      <title>Göç Test Yazısı</title>
      <link>https://old.example.test/goc-test/</link>
      <wp:post_id>501</wp:post_id>
      <wp:post_date_gmt>2025-04-01 10:00:00</wp:post_date_gmt>
      <wp:post_type>post</wp:post_type>
      <wp:status>publish</wp:status>
      <wp:post_name>goc-test</wp:post_name>
      <content:encoded><![CDATA[Birinci paragraf.

İkinci paragraf.]]></content:encoded>
      <excerpt:encoded><![CDATA[]]></excerpt:encoded>
      <category domain="category" nicename="php-dersleri"><![CDATA[PHP Dersleri]]></category>
      <wp:comment>
        <wp:comment_id>9001</wp:comment_id>
        <wp:comment_author>Ana Yorumcu</wp:comment_author>
        <wp:comment_author_email>ana@example.test</wp:comment_author_email>
        <wp:comment_date_gmt>2025-04-02 12:30:00</wp:comment_date_gmt>
        <wp:comment_content>Harika yazı.</wp:comment_content>
        <wp:comment_approved>1</wp:comment_approved>
        <wp:comment_parent>0</wp:comment_parent>
      </wp:comment>
      <wp:comment>
        <wp:comment_id>9002</wp:comment_id>
        <wp:comment_author>Yanıt Yazan</wp:comment_author>
        <wp:comment_author_email>yanit@example.test</wp:comment_author_email>
        <wp:comment_date_gmt>2025-04-03 14:15:00</wp:comment_date_gmt>
        <wp:comment_content>Kesinlikle katılıyorum.</wp:comment_content>
        <wp:comment_approved>1</wp:comment_approved>
        <wp:comment_parent>9001</wp:comment_parent>
      </wp:comment>
    </item>
  </channel>
</rss>
XML);
    $importer->importFile($wxrXml, 1, [
        'lang' => 'tr',
        'download_images' => false,
        'create_redirects' => false,
        'import_comments' => true,
    ]);
    $childCat = $db->fetchOne("SELECT id, parent_id FROM taxonomies WHERE slug = 'php-dersleri' LIMIT 1");
    $parentCatId = (int) $db->fetchColumn("SELECT id FROM taxonomies WHERE slug = 'yazilim' LIMIT 1");
    $importedReply = $db->fetchOne("SELECT parent_id, created_at FROM comments WHERE author_name = 'Yanıt Yazan' LIMIT 1");
    $importedParentId = (int) $db->fetchColumn("SELECT id FROM comments WHERE author_name = 'Ana Yorumcu' LIMIT 1");
    $assert(
        'wp_importer_links_category_and_comment_hierarchy_and_date',
        $childCat !== null
            && (int) ($childCat['parent_id'] ?? 0) === $parentCatId
            && $importedReply !== null
            && (int) ($importedReply['parent_id'] ?? 0) === $importedParentId
            && ($importedReply['created_at'] ?? '') === '2025-04-03 14:15:00',
    );

    // 5. Admin UX: bulk posts action, revision diff, tabbed /seo
    $posts->update($postTrId, ['content' => "## Başlangıç\n\nYeni satır eklendi."], 1);
    $revs = $posts->revisions($postTrId, 10);
    $revId = (int) ($revs[0]['id'] ?? 0);
    $diffRes = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/posts/' . $postTrId . '/revisions/' . $revId . '/diff', cookies: ['hb_session' => $sid], server: $srv));
    $diffJson = json_decode($diffRes->body, true);
    $assert('revision_diff_endpoint_works', $diffRes->statusCode === 200 && is_array($diffJson) && !empty($diffJson['ok']) && is_array($diffJson['lines']));

    $bulkRes = $app->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/posts/bulk',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $csrf, 'bulk_action' => 'draft', 'ids' => [(string) $postTrId]],
        server: $srv,
    ));
    $statusAfterBulk = (string) $db->fetchColumn('SELECT status FROM posts WHERE id = ?', [$postTrId]);
    $assert('admin_bulk_action_updates_status', $bulkRes->statusCode === 303 && $statusAfterBulk === 'draft');

    $seoRes = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/seo', cookies: ['hb_session' => $sid], server: $srv));
    $assert('admin_seo_uses_tabs', $seoRes->statusCode === 200 && str_contains($seoRes->body, 'data-tab-group="seo"') && str_contains($seoRes->body, 'data-tab-btn="seo-redirects"'));

    $editRes = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/posts/' . $postTrId . '/edit', cookies: ['hb_session' => $sid], server: $srv));
    $assert('editor_has_split_tab_and_diff_dialog', str_contains($editRes->body, 'data-editor-tab="split"') && str_contains($editRes->body, 'id="revision-diff-dialog"'));
} finally {
    Event::clear();
    $rmDir($siteDir);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
$passed = count($checks) - $failed;
$total = count($checks);

echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'core/phase3_ux_theme_search',
    'passed' => $passed,
    'failed' => $failed,
    'total' => $total,
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
