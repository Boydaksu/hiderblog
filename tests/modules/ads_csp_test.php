<?php

declare(strict_types=1);

/**
 * Reklam kodu ↔ ön yüz CSP uyumu:
 *  - AdSense head kodu ve slot script'leri için script-src / frame-src / connect-src kaynakları eklenir
 *  - satır içi script'ler sayfada göründüğü haliyle SHA-256 özetiyle izinlenir
 *  - önbellekten gelen sayfa da aynı başlığı taşır
 *  - modül kapalıysa veya reklam kapalıysa CSP sıkı kalır
 *  - kötü niyetli kaynak (yönerge ayırıcı, http, joker) başlığa giremez
 */

use Core\App;
use Core\Config;
use Core\Content\PostRepository;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Security\SecurityHeadersPolicy;
use Modules\Ads\AdManager;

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

$directive = static function (string $csp, string $name): string {
    foreach (explode(';', $csp) as $part) {
        $part = trim($part);
        if (str_starts_with($part, $name . ' ')) {
            return $part;
        }
    }

    return '';
};

// --- source validator ----------------------------------------------------
$assert(
    'safe_source_validator',
    SecurityHeadersPolicy::isSafeCspSource('https://pagead2.googlesyndication.com')
        && SecurityHeadersPolicy::isSafeCspSource('https://*.doubleclick.net')
        && SecurityHeadersPolicy::isSafeCspSource('https://ads.example.test:8443')
        && SecurityHeadersPolicy::isSafeCspSource("'sha256-" . base64_encode(hash('sha256', 'x', true)) . "'")
        && !SecurityHeadersPolicy::isSafeCspSource("'unsafe-inline'")
        && !SecurityHeadersPolicy::isSafeCspSource('*')
        && !SecurityHeadersPolicy::isSafeCspSource('https:')
        && !SecurityHeadersPolicy::isSafeCspSource('http://ads.example.test')
        && !SecurityHeadersPolicy::isSafeCspSource('https://evil.test; script-src *')
        && !SecurityHeadersPolicy::isSafeCspSource("https://evil.test\n"),
);

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_adscsp_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'AdsCsp',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-csp',
        'admin_username' => 'cspadmin',
        'admin_email' => 'csp@example.test',
        'admin_display_name' => 'CSP Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);

    $cfg = (array) require $siteDir . '/config.php';
    $cfg['paths']['themes'] = $repoRoot . '/themes';
    $cfg['app']['env'] = 'testing';
    $cfg['app']['debug'] = true;

    $bootApp = static function (array $override = []) use ($siteDir, $cfg): App {
        Event::clear();
        $app = new App($siteDir, new Config($siteDir, array_replace_recursive($cfg, $override), loadedFromFile: true), registerErrorHandlers: false);
        $app->boot();

        return $app;
    };

    $app = $bootApp();
    /** @var Database $db */
    $db = $app->make(Database::class);
    (new Migrator($db, $repoRoot . '/core/Database/migrations'))->migrate();

    $inlinePush = '(adsbygoogle = window.adsbygoogle || []).push({});';

    /** @var AdManager $ads */
    $ads = $app->make(AdManager::class);
    $ads->create([
        'name' => 'AdSense içerik',
        'position' => 'after_paragraph',
        'paragraph_index' => 1,
        'device' => 'all',
        'html_code' => '<ins class="adsbygoogle" data-ad-client="ca-pub-0000000000000000"></ins><script>' . $inlinePush . '</script>',
        'is_active' => 1,
    ]);
    $ads->create([
        'name' => 'Kenar iframe',
        'position' => 'sidebar',
        'device' => 'all',
        'html_code' => '<iframe src="//banners.partner.example.test/300x250" width="300" height="250"></iframe>'
            . '<script src="https://cdn.ads.example.test/x.js;script-src *;"></script>'
            . '<script src="http://plain.example.test/a.js"></script>',
        'is_active' => 1,
    ]);
    $ads->saveSettings([
        'ads_enabled' => '1',
        'ads_label' => 'Reklam',
        'ads_delivery_mode' => AdManager::DELIVERY_RESPONSIVE,
        'ads_head_code' => '<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-0000000000000000" crossorigin="anonymous"></script>',
    ]);

    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Reklamlı Yazı',
        'slug' => 'reklamli-yazi',
        'excerpt' => 'Özet.',
        'content' => "Birinci paragraf.\n\nİkinci paragraf.\n\nÜçüncü paragraf.",
        'content_format' => 'markdown',
    ], 1);

    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $front = $bootApp();
    $res = $front->handle(Request::create(HttpMethod::GET, '/tr/reklamli-yazi', server: $srv));
    $csp = (string) $res->header('Content-Security-Policy');
    $scriptSrc = $directive($csp, 'script-src');
    $frameSrc = $directive($csp, 'frame-src');
    $connectSrc = $directive($csp, 'connect-src');

    // Hash the inline script exactly as it ended up in the page (after paragraph injection).
    $pageInline = preg_match('~<script>(\(adsbygoogle[^<]*)</script>~', $res->body, $m) === 1 ? $m[1] : '';
    $pageHash = "'sha256-" . base64_encode(hash('sha256', $pageInline, true)) . "'";

    $assert('ad_page_renders', $res->statusCode === 200 && $pageInline !== '', 'status=' . $res->statusCode);
    $assert(
        'adsense_script_origin_allowed',
        str_contains($scriptSrc, 'https://pagead2.googlesyndication.com')
            && str_contains($scriptSrc, 'https://*.doubleclick.net')
            && str_contains($scriptSrc, "'self'"),
        $scriptSrc,
    );
    $assert('inline_ad_script_hash_allowed', $pageInline !== '' && str_contains($scriptSrc, $pageHash), $pageHash . ' in ' . $scriptSrc);
    $assert(
        'ad_iframe_and_adsense_frames_allowed',
        str_contains($frameSrc, 'https://banners.partner.example.test')
            && str_contains($frameSrc, 'https://*.googlesyndication.com')
            && str_contains($frameSrc, 'https://www.youtube-nocookie.com'),
        $frameSrc,
    );
    $assert('adsense_connect_allowed', str_contains($connectSrc, "'self'") && str_contains($connectSrc, 'https://*.google.com'), $connectSrc);
    $assert(
        'bad_sources_never_reach_header',
        substr_count($csp, 'script-src') === 1
            && !preg_match('~\s\*(\s|;|$)~', $csp)
            && !str_contains($csp, 'plain.example.test')
            && !str_contains($scriptSrc, "'unsafe-inline'"),
        $csp,
    );

    $hit = $bootApp()->handle(Request::create(HttpMethod::GET, '/tr/reklamli-yazi', server: $srv));
    $assert(
        'cached_page_keeps_ad_csp',
        $hit->header('X-Cache') === 'HIT' && (string) $hit->header('Content-Security-Policy') === $csp,
        'x-cache=' . (string) $hit->header('X-Cache'),
    );

    $off = $bootApp(['modules' => ['ads' => false]])->handle(Request::create(HttpMethod::GET, '/tr/reklamli-yazi?nocache=1', server: $srv));
    $offCsp = (string) $off->header('Content-Security-Policy');
    $assert(
        'module_off_keeps_strict_csp',
        $offCsp !== '' && !str_contains($offCsp, 'googlesyndication') && !str_contains($offCsp, 'partner.example.test'),
        $directive($offCsp, 'script-src'),
    );

    $ads->saveSettings(['ads_enabled' => '0']);
    $disabledApp = $bootApp();
    /** @var AdManager $disabledAds */
    $disabledAds = $disabledApp->make(AdManager::class);
    $assert(
        'ads_disabled_adds_no_sources',
        $disabledAds->cspSources() === ['script-src' => [], 'frame-src' => [], 'connect-src' => []],
    );
} finally {
    Event::clear();
    $rmDir($siteDir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'modules/ads_csp',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
