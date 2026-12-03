<?php

declare(strict_types=1);

/**
 * WordPress migration keeps every old address working: Turkish (percent-encoded) slugs, post and
 * archive redirects, old upload URLs, ?p= short links, links between imported posts rewritten to
 * the new addresses, and the old→new migration report (+ CSV).
 */

use Core\App;
use Core\Config;
use Core\Content\PostRepository;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Installer;
use Core\Request;
use Modules\WpImporter\MigrationReport;
use Modules\WpImporter\WpWxrImporter;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_wpmig_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);
$rmDir = static function (string $dir) use (&$rmDir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) {
        $item->isLink() || !$item->isDir() ? @unlink($item->getPathname()) : @rmdir($item->getPathname());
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
        'site_name' => 'Göç Testi', 'site_url' => 'http://127.0.0.1', 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => 'yonetim-goc',
        'admin_username' => 'gocadmin', 'admin_email' => 'admin@example.com', 'admin_display_name' => 'Göç Admin',
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('site_installed', ($install['ok'] ?? false) === true);

    Core\Event::clear();
    $cfg = (array) require $siteDir . '/config.php';
    if (!is_dir($siteDir . '/themes')) {
        $cfg['paths']['themes'] = $repoRoot . '/themes';
    }
    $app = new App($siteDir, new Config($siteDir, $cfg, true), registerErrorHandlers: false);
    $app->boot();
    /** @var Database $db */
    $db = $app->make(Database::class);
    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $adminId = (int) $db->fetchColumn('SELECT id FROM users ORDER BY id LIMIT 1');
    $get = static fn(string $uri, array $q = []): Core\Response => $app->handle(new Request(HttpMethod::GET, $uri, query: $q, headers: []));
    $location = static fn(Core\Response $r): string => (string) parse_url((string) $r->header('Location'), PHP_URL_PATH);

    $old = 'https://eski.example.invalid';
    $wxr = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">
<channel>
  <wp:base_site_url>{$old}</wp:base_site_url>
  <wp:category><wp:category_nicename>genel</wp:category_nicename><wp:cat_name><![CDATA[Genel]]></wp:cat_name></wp:category>
  <wp:category><wp:category_nicename>y%c3%b6netim</wp:category_nicename><wp:category_parent>genel</wp:category_parent><wp:cat_name><![CDATA[Yönetim]]></wp:cat_name></wp:category>
  <wp:tag><wp:tag_slug>%c3%a7ay</wp:tag_slug><wp:tag_name><![CDATA[Çay]]></wp:tag_name></wp:tag>
  <item>
    <title>Türkçe yazı</title>
    <link>{$old}/2024/05/t%c3%bcrk%c3%a7e-yaz%c4%b1/</link>
    <wp:post_id>11</wp:post_id>
    <wp:post_type>post</wp:post_type>
    <wp:status>publish</wp:status>
    <wp:post_name>t%c3%bcrk%c3%a7e-yaz%c4%b1</wp:post_name>
    <wp:post_date_gmt>2024-05-01 10:00:00</wp:post_date_gmt>
    <category domain="category" nicename="y%c3%b6netim"><![CDATA[Yönetim]]></category>
    <category domain="post_tag" nicename="%c3%a7ay"><![CDATA[Çay]]></category>
    <content:encoded><![CDATA[<p>Önce <a href="{$old}/ikinci-yazi/">ikinci yazıyı</a> ve <a href="/ikinci-yazi/#bolum">bölümünü</a> okuyun. <a href="https://baska.example.org/x/">Dış bağlantı</a>.</p><p><img src="{$old}/wp-content/uploads/2024/05/resim.jpg" alt="Resim"></p>]]></content:encoded>
  </item>
  <item>
    <title>İkinci yazı</title>
    <link>https://www.eski.example.invalid/ikinci-yazi/</link>
    <wp:post_id>12</wp:post_id>
    <wp:post_type>post</wp:post_type>
    <wp:status>publish</wp:status>
    <wp:post_name>ikinci-yazi</wp:post_name>
    <wp:post_date_gmt>2024-05-02 10:00:00</wp:post_date_gmt>
    <content:encoded><![CDATA[<p>Geri: <a href="{$old}/2024/05/t%c3%bcrk%c3%a7e-yaz%c4%b1/">ilk yazı</a>.</p>]]></content:encoded>
  </item>
  <item>
    <title>Taslak</title>
    <link>{$old}/?p=13</link>
    <wp:post_id>13</wp:post_id>
    <wp:post_type>post</wp:post_type>
    <wp:status>draft</wp:status>
    <wp:post_name></wp:post_name>
    <content:encoded><![CDATA[<p>Taslak</p>]]></content:encoded>
  </item>
</channel>
</rss>
XML;
    $xmlFile = $tmpRoot . '/export.xml';
    file_put_contents($xmlFile, $wxr);

    $png = $tmpRoot . '/resim.png';
    $im = imagecreatetruecolor(400, 250);
    imagefill($im, 0, 0, imagecolorallocate($im, 200, 80, 40));
    imagepng($im, $png);
    $downloader = static function (string $url) use ($png, $tmpRoot): string {
        $copy = $tmpRoot . '/dl_' . md5($url) . '.png';
        copy($png, $copy);

        return $copy;
    };

    /** @var WpWxrImporter $importer */
    $importer = $app->make(WpWxrImporter::class);
    $report = $importer->importFile($xmlFile, $adminId, ['lang' => 'tr'], $downloader)->toArray();
    $assert('imported_posts', $report['posts_imported'] === 3, json_encode($report['errors'], JSON_UNESCAPED_UNICODE) ?: '');

    // ---------------------------------------------------------------- Turkish slugs
    $first = $db->fetchAll("SELECT id, slug, content FROM posts WHERE title = 'Türkçe yazı'")[0] ?? [];
    $assert('turkish_post_slug_decoded', ($first['slug'] ?? '') === 'turkce-yazi', (string) ($first['slug'] ?? ''));
    $assert('turkish_category_slug', $db->fetchColumn("SELECT slug FROM taxonomies WHERE name = 'Yönetim'") === 'yonetim');
    $assert('turkish_tag_slug', $db->fetchColumn("SELECT slug FROM taxonomies WHERE name = 'Çay'") === 'cay');

    // ---------------------------------------------------------------- redirects
    $r = $get('/2024/05/t%C3%BCrk%C3%A7e-yaz%C4%B1/');
    $assert('old_turkish_url_redirects', $r->statusCode === 301 && $location($r) === '/tr/turkce-yazi', $r->statusCode . ' ' . $location($r));
    $r = $get('/ikinci-yazi/');
    $assert('old_plain_url_redirects', $r->statusCode === 301 && $location($r) === '/tr/ikinci-yazi');
    $r = $get('/category/genel/y%c3%b6netim/');
    $assert('nested_category_archive_redirects', $r->statusCode === 301 && $location($r) === '/tr/category/yonetim', $location($r));
    $r = $get('/category/y%C3%B6netim');
    $assert('category_archive_redirects', $r->statusCode === 301 && $location($r) === '/tr/category/yonetim');
    $r = $get('/tag/%c3%a7ay/');
    $assert('tag_archive_redirects', $r->statusCode === 301 && $location($r) === '/tr/tag/cay');
    $assert('old_feed_url_works', $get('/feed/')->statusCode === 200 && $get('/comments/feed/')->statusCode === 301);
    $r = $get('/wp-content/uploads/2024/05/resim.jpg');
    $assert('old_upload_url_redirects_to_media', $r->statusCode === 301 && str_starts_with($location($r), '/uploads/'), $location($r));
    $r = $get('/', ['p' => '11']);
    $assert('wp_short_link_redirects', $r->statusCode === 301 && $location($r) === '/tr/turkce-yazi');
    $r = $get('/', ['p' => '13']);
    $assert('short_link_to_draft_is_not_exposed', $r->statusCode === 200);
    $db->insert('redirects', ['source_path' => '/eski-%c3%a7orba', 'target_url' => '/tr/ikinci-yazi', 'status_code' => 301, 'hits' => 0, 'created_at' => gmdate('Y-m-d H:i:s')]);
    $r = $get('/eski-%C3%A7orba');
    $assert('legacy_encoded_rule_still_matches', $r->statusCode === 301 && $location($r) === '/tr/ikinci-yazi');

    // ---------------------------------------------------------------- links between posts
    $content = (string) $db->fetchColumn('SELECT content FROM posts WHERE id = ?', [(int) ($first['id'] ?? 0)]);
    $assert('internal_link_rewritten', str_contains($content, 'href="/tr/ikinci-yazi"') && str_contains($content, 'href="/tr/ikinci-yazi#bolum"'));
    $assert('external_link_untouched', str_contains($content, 'href="https://baska.example.org/x/"'));
    $second = (string) $db->fetchColumn("SELECT content FROM posts WHERE title = 'İkinci yazı'");
    $assert('backward_link_rewritten', str_contains($second, 'href="/tr/turkce-yazi"'), $second);
    $assert('rewrite_counted', (int) ($report['links_rewritten'] ?? 0) === 3, (string) ($report['links_rewritten'] ?? ''));

    // ---------------------------------------------------------------- report
    /** @var MigrationReport $mr */
    $mr = $app->make(MigrationReport::class);
    $built = $mr->build();
    $assert('report_rows', count($built['rows']) === 3 && $built['ok'] === 2 && $built['problems'] === 1, json_encode($built['summary']) ?: '');
    $assert('report_problems_first', ($built['rows'][0]['status'] ?? '') === 'not_published');
    $csv = MigrationReport::toCsv($built['rows']);
    $assert('report_csv', str_starts_with($csv, "\u{FEFF}\"Eski adres\",\"Yeni adres\",Durum") && str_contains($csv, 'http://127.0.0.1/tr/turkce-yazi'));

    // Importing the same file again creates nothing new.
    $again = $importer->importFile($xmlFile, $adminId, ['lang' => 'tr'], $downloader)->toArray();
    // A post with many images is imported across several short steps: the deadline is checked
    // before each download, finished images are kept, a broken image is tried only once.
    $imgs = '';
    for ($i = 1; $i <= 5; $i++) {
        $imgs .= "<p><img src=\"{$old}/wp-content/uploads/cok-{$i}.jpg\" alt=\"Görsel {$i}\"></p>";
    }
    $imgs .= "<p><img src=\"{$old}/wp-content/uploads/bozuk.jpg\" alt=\"Bozuk\"></p>";
    $manyXml = $tmpRoot . '/many.xml';
    file_put_contents($manyXml, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">
<channel>
  <wp:base_site_url>{$old}</wp:base_site_url>
  <item>
    <title>Görselli yazı</title>
    <link>{$old}/gorselli-yazi/</link>
    <wp:post_id>21</wp:post_id>
    <wp:post_type>post</wp:post_type>
    <wp:status>publish</wp:status>
    <wp:post_name>gorselli-yazi</wp:post_name>
    <wp:post_date_gmt>2024-05-03 10:00:00</wp:post_date_gmt>
    <content:encoded><![CDATA[{$imgs}]]></content:encoded>
  </item>
</channel>
</rss>
XML);
    $downloads = [];
    $slowDownloader = static function (string $url) use ($downloader, &$downloads): ?string {
        $downloads[] = $url;
        usleep(40_000);

        return str_contains($url, 'bozuk') ? null : $downloader($url);
    };
    $chunkState = WpWxrImporter::newState();
    $steps = 0;
    do {
        $steps++;
        $step = $importer->importChunk($manyXml, $adminId, ['lang' => 'tr'], $chunkState, microtime(true) + 0.05, 25, $slowDownloader);
        $chunkState = $step['state'];
    } while (!$step['done'] && $steps < 20);
    $manyBody = (string) $db->fetchColumn("SELECT content FROM posts WHERE slug = 'gorselli-yazi'");
    $assert(
        'many_images_imported_across_steps',
        $step['done'] && $steps > 1 && substr_count($manyBody, '/uploads/') >= 5 && !str_contains($manyBody, 'cok-1.jpg')
            && count(array_filter($downloads, static fn(string $u): bool => str_contains($u, 'bozuk'))) === 1
            && count(array_unique($downloads)) === count($downloads),
        'steps=' . $steps . ' downloads=' . count($downloads),
    );

    $assert('reimport_is_idempotent', $again['posts_imported'] === 0 && (int) $db->fetchColumn("SELECT COUNT(*) FROM posts WHERE title = 'Türkçe yazı'") === 1);
} finally {
    Core\Event::clear();
    $rmDir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'import/wordpress_migration',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
