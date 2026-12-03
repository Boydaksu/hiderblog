<?php

declare(strict_types=1);

/**
 * Dev-only: builds a throwaway site from the clean release ZIP, fills it with realistic demo
 * content, serves it with `php -S`, signs in to the admin, and captures every key screen at
 * desktop + real 360 px mobile emulation in light and dark (tools/ui/screenshots.mjs).
 *
 *   php tools/ui/capture.php [--only=front|admin] [--pages=admin-menus,admin-users] [--keep]
 *
 * Output: storage/test-output/ui/*.png and a JSON report (also printed). Nothing touches the
 * real site or its database.
 */

use Core\App;
use Core\Config;
use Core\Content\PostRepository;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\Installer;
use Core\MediaEngine;
use Core\Themes\SiteMenu;
use Tools\ReleaseSupport;

$root = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $root . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($root);
require_once $root . '/tools/lib/ReleaseSupport.php';

$args = array_slice($argv, 1);
$only = '';
foreach ($args as $a) {
    if (str_starts_with($a, '--only=')) {
        $only = substr($a, 7);
    }
}
$keep = in_array('--keep', $args, true);
$pageFilter = [];
foreach ($args as $a) {
    if (str_starts_with($a, '--pages=')) {
        $pageFilter = array_filter(explode(',', substr($a, 8)));
    }
}
$outDir = $root . '/storage/test-output/ui';
@mkdir($outDir, 0775, true);

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/build_clean_release.php') . ' --json > /dev/null', $buildCode);
if ($buildCode !== 0) {
    fwrite(STDERR, "Release build failed.\n");
    exit(1);
}
$site = ReleaseSupport::extractZipToTemp($root . '/dist/hiderblog-release-clean.zip');

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);
$base = 'http://127.0.0.1:' . $port;
$adminPath = 'yonetim-ui';

$install = (new Installer($site, $site . '/public'))->install([
    'site_name' => 'Hider Notları', 'site_url' => $base, 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
    'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => $adminPath,
    'admin_username' => 'uiadmin', 'admin_email' => 'ui@example.com', 'admin_display_name' => 'Ali Hider',
    'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
], selfDestruct: false);
if (($install['ok'] ?? false) !== true) {
    fwrite(STDERR, 'Install failed: ' . json_encode($install) . "\n");
    exit(1);
}

// ---------------------------------------------------------------- demo content
$app = new App($site, Config::fromFile($site), registerErrorHandlers: false);
$app->boot();
/** @var Database $db */
$db = $app->make(Database::class);
/** @var PostRepository $posts */
$posts = $app->make(PostRepository::class);
/** @var TaxonomyRepository $tax */
$tax = $app->make(TaxonomyRepository::class);
/** @var MediaEngine $media */
$media = $app->make(MediaEngine::class);
$adminId = (int) $db->fetchColumn('SELECT id FROM users ORDER BY id LIMIT 1');
$db->execute('UPDATE users SET bio = ? WHERE id = ?', ['Yazılım geliştirici. PHP, performans ve sade yayıncılık üzerine yazıyorum.', $adminId]);
// Follow the browser's scheme so the light and dark screenshots show both palettes.
$app->make(Core\ThemeManager::class)->setColorMode('auto');

$cats = [];
foreach (['PHP' => 'php', 'Performans' => 'performans', 'Yayıncılık' => 'yayincilik'] as $name => $slug) {
    $cats[] = $tax->create(['type' => 'category', 'lang' => 'tr', 'name' => $name, 'slug' => $slug, 'description' => $name . ' üzerine notlar ve rehberler.']);
}

$palette = [[37, 99, 235], [5, 150, 105], [217, 119, 6], [190, 24, 93], [79, 70, 229], [15, 118, 110]];
$covers = [];
foreach ($palette as $i => [$r, $g, $b]) {
    $png = $site . '/storage/cover-' . $i . '.png';
    $im = imagecreatetruecolor(1200, 675);
    imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
    imagefilledellipse($im, 900, 200, 500, 500, imagecolorallocatealpha($im, 255, 255, 255, 90));
    imagepng($im, $png);
    $covers[] = $media->importFromFile($png, 'kapak-' . $i . '.png', 'Kapak görseli ' . ($i + 1))->id;
}

$body = <<<'MD'
Bu yazı, küçük bir blogu paylaşımlı hostingte hızlı ve güvenli tutmanın pratik yollarını anlatıyor.

:::summary
- Sayfa önbelleği çoğu ziyareti PHP'ye hiç uğramadan karşılar.
- Yedek almak yetmez; geri yüklemeyi de denemek gerekir.
:::

## Neden önbellek?

Paylaşımlı sunucularda işlemci ve bellek sınırlıdır. **Önbellek**, aynı sayfanın tekrar tekrar üretilmesini önler.

:::tip Kısa yol
Yönetim panelinde *Önbelleği temizle* düğmesi her kaydetmeden sonra gerekmez; sistem ilgili sayfaları kendisi yeniler.
:::

## Kurulum adımları

:::steps
### Dosyaları yükleyin
ZIP içeriğini FTP ile sunucuya aktarın.
### Kurulum sihirbazını açın
Tarayıcıdan sitenize gidin ve adımları izleyin.
### Cron tanımlayın
`php cron.php` komutunu dakikada bir çalıştırın.
:::

```php
$cache->purgeTags(['post:42']);
```

:::pros
- Ek sunucu yazılımı gerekmez
- Yedekler tek dosya
:::

:::cons
- Çok yoğun trafikte CDN önerilir
:::

:::faq
### Önbellek yorumları geciktirir mi?
Hayır, onaylanan yorum ilgili sayfayı hemen yeniler.
### SQLite yeterli mi?
Tek yazarlı ve orta trafikli bir blog için fazlasıyla yeterli.
:::
MD;

$titles = [
    'Paylaşımlı hostingte hızlı blog: pratik rehber',
    'PHP 8.4 ile sade bir yayın motoru',
    'Yedekten geri yükleme neden test edilmeli?',
    'Markdown ile düzenli yazmanın 7 yolu',
    'Görselleri WebP ve AVIF ile küçültmek',
    'Arama motorları için sayfalama nasıl olmalı?',
    'Küçük bir site için güvenlik kontrol listesi',
    'Cron yoksa ne olur? Pseudo-cron gerçekleri',
];
$firstSlug = '';
$postIds = [];
foreach ($titles as $i => $t) {
    $id = $posts->create([
        'type' => 'post', 'status' => 'published', 'lang' => 'tr', 'title' => $t, 'slug' => '',
        'excerpt' => 'Kısa ve uygulanabilir notlar: ' . mb_strtolower($t) . '.',
        'content' => $body, 'content_format' => 'markdown',
        'featured_image_id' => $covers[$i % count($covers)],
        'taxonomy_ids' => [$cats[$i % count($cats)]],
        'published_at' => gmdate('Y-m-d H:i:s', time() - 86400 * ($i + 1)),
    ], $adminId);
    if ($i === 0) {
        $firstSlug = (string) $posts->findById($id)['slug'];
        $firstId = $id;
    }
    $postIds[] = $id;
}
// Home side column: two editor's picks and a week of views (trend list).
$db->execute('UPDATE posts SET is_featured = 1 WHERE id IN (?, ?)', [$postIds[2], $postIds[5]]);
foreach ($postIds as $i => $pid) {
    for ($d = 0; $d < 7; $d++) {
        $views = max(1, (8 - $i) * 15 + (($i * 7 + $d * 3) % 11) * 4);
        $db->insert('analytics_daily', ['post_id' => $pid, 'path' => '/tr/p' . $pid, 'stat_date' => gmdate('Y-m-d', time() - 86400 * $d), 'views' => $views, 'unique_visitors' => intdiv($views * 3, 4), 'avg_read_seconds' => 90 + $i * 10]);
    }
}
$posts->create(['type' => 'page', 'status' => 'published', 'lang' => 'tr', 'title' => 'Hakkımda', 'slug' => 'hakkimda', 'content' => 'Bu blog, sade ve hızlı yayıncılık üzerine notlar içerir.', 'content_format' => 'markdown'], $adminId);
$app->make(SiteMenu::class)->save([
    ['label' => 'Yazılar', 'url' => '/tr', 'lang' => 'tr'],
    ['label' => 'PHP', 'url' => '/tr/category/php', 'lang' => 'tr'],
    ['label' => 'Hakkımda', 'url' => '/tr/hakkimda', 'lang' => 'tr'],
], ['tr', 'en']);
// A few rows so list screens show real tables (not just empty states).
$now = gmdate('Y-m-d H:i:s');
$commenters = [['Elif Yılmaz', 'Çok faydalı bir yazı olmuş, özellikle yedek kısmı.', 'pending'], ['Mert Kaya', 'SQLite ile kaç ziyaretçiye kadar sorunsuz çalışır?', 'approved'], ['Spam Bot', 'Ucuz takipçi satın al!!!', 'spam']];
foreach ($commenters as $i => [$name, $text, $status]) {
    $db->insert('comments', ['post_id' => $firstId ?? 1, 'author_name' => $name, 'author_email' => 'okur' . $i . '@example.com', 'content' => $text, 'status' => $status, 'ip_hash' => hash('sha256', 'ip' . $i), 'created_at' => $now]);
}
$db->insert('redirects', ['source_path' => '/eski-yazi', 'target_url' => '/tr/' . $firstSlug, 'status_code' => 301, 'hits' => 12, 'created_at' => $now]);
$db->insert('redirects', ['source_path' => '/kaldirilan-sayfa', 'target_url' => null, 'status_code' => 410, 'hits' => 2, 'created_at' => $now]);
$db->insert('error_404_logs', ['path' => '/wp-login.php', 'referrer' => '', 'hits' => 41, 'last_seen_at' => $now]);
$db->insert('error_404_logs', ['path' => '/tr/eski-kategori/php-notlari', 'referrer' => 'https://www.google.com/', 'hits' => 3, 'last_seen_at' => $now]);
$db->insert('affiliate_links', ['slug' => 'hosting', 'target_url' => 'https://hosting.example.com/?ref=hider', 'clicks' => 27, 'created_at' => $now]);
foreach (['ayse@example.com' => 'active', 'can@example.com' => 'pending'] as $mail => $status) {
    $db->insert('newsletter_subscribers', ['email' => $mail, 'status' => $status, 'token' => bin2hex(random_bytes(16)), 'created_at' => $now]);
}
$app->make(Core\Cache::class)->purgeAll();
$app = null;

// ---------------------------------------------------------------- serve + sign in
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $site . '/public', $site . '/public/index.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $site . '/storage/phps.log', 'a'], 2 => ['file', $site . '/storage/phps.log', 'a']],
    $pipes,
    $site,
);
$deadline = microtime(true) + 6;
do {
    usleep(100_000);
    $ch = curl_init($base . '/robots.txt');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT_MS => 500]);
    curl_exec($ch);
    $up = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
} while (!$up && microtime(true) < $deadline);

$jar = $site . '/storage/cookies.txt';
$curl = static function (string $url, ?array $post = null) use ($jar): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOPROXY => '*', CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_FOLLOWLOCATION => false]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($ch);
    curl_close($ch);

    return $body;
};
$loginHtml = $curl($base . '/' . $adminPath . '/login');
preg_match('/name="_csrf"\s+value="([^"]+)"/', $loginHtml, $m);
$curl($base . '/' . $adminPath . '/login', ['_csrf' => $m[1] ?? '', 'identifier' => 'uiadmin', 'password' => 'StrongPassphrase!2026']);
$session = '';
foreach (file($jar) ?: [] as $line) {
    $cols = explode("\t", trim($line));
    if (count($cols) >= 7 && $cols[5] === 'hb_session') {
        $session = $cols[6];
    }
}

$run = static function (array $pages, string $cookie) use ($root, $base, $outDir, $pageFilter): array {
    if ($pageFilter !== []) {
        $pages = array_intersect_key($pages, array_flip($pageFilter));
        if ($pages === []) {
            return [];
        }
    }
    $cmd = ['node', $root . '/tools/ui/screenshots.mjs', '--base', $base, '--out', $outDir, '--full', 'front-single'];
    if ($cookie !== '') {
        array_push($cmd, '--cookie', 'hb_session=' . $cookie);
    }
    foreach ($pages as $name => $path) {
        array_push($cmd, '--page', $name . '=' . $path);
    }
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    $json = stream_get_contents($pp[1]);
    fclose($pp[1]);
    fclose($pp[2]);
    proc_close($p);

    return json_decode((string) $json, true)['shots'] ?? [];
};

$shots = [];
try {
    if ($only !== 'admin') {
        $shots = array_merge($shots, $run([
            'front-home' => '/tr',
            'front-single' => '/tr/' . $firstSlug,
            'front-category' => '/tr/category/php',
            'front-search' => '/tr/ara?q=blog',
            'front-author' => '/tr/author/ali-hider',
            'admin-login' => '/' . $adminPath . '/login',
        ], ''));
    }
    if ($only !== 'front') {
        $a = '/' . $adminPath;
        $shots = array_merge($shots, $run([
            'admin-dashboard' => $a,
            // Sidebar with the "Kitle" group open (mobile: drawer opened first).
            'admin-nav' => $a . '/posts|#mobile-menu-btn|[aria-controls="rail-kitle"]',
            'admin-posts' => $a . '/posts',
            'admin-editor' => $a . '/posts/' . ($firstId ?? 1) . '/edit',
            'admin-media' => $a . '/media',
            'admin-seo' => $a . '/seo',
            'admin-menus' => $a . '/menus',
            'admin-backups' => $a . '/backups',
            'admin-database' => $a . '/database',
            'admin-comments' => $a . '/comments',
            'admin-taxonomies' => $a . '/taxonomies',
            'admin-series' => $a . '/series',
            'admin-calendar' => $a . '/calendar',
            'admin-users' => $a . '/users',
            'admin-user-edit' => $a . '/users/' . $adminId . '/edit',
            'admin-settings' => $a . '/settings',
            'admin-profile' => $a . '/profile',
            'admin-security' => $a . '/security',
            'admin-contact' => $a . '/contact',
            'admin-ads' => $a . '/ads',
            'admin-affiliate' => $a . '/affiliate',
            'admin-analytics' => $a . '/analytics',
            'admin-newsletter' => $a . '/newsletter',
            'admin-import' => $a . '/import',
            'admin-cron' => $a . '/cron',
            'admin-audit' => $a . '/audit-logs',
            'admin-logs' => $a . '/logs',
            'admin-maintenance' => $a . '/maintenance',
            'admin-themes' => $a . '/themes',
            'admin-orphans' => $a . '/media/orphans',
        ], $session));
    }
} finally {
    proc_terminate($server);
    proc_close($server);
    if (!$keep) {
        ReleaseSupport::removeDirectoryRecursive($site);
    }
}

$report = ['ok' => $shots !== [], 'out' => $outDir, 'signed_in' => $session !== '', 'site' => $keep ? $site : null, 'shots' => $shots];
file_put_contents($outDir . '/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
