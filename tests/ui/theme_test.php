<?php

declare(strict_types=1);

/**
 * Default theme contract: WCAG AA colour contrast for both schemes (computed from the CSS tokens)
 * and the accessibility/markup hooks the theme relies on (skip link, no-JS mobile menu, list
 * markup, single H1, author box).
 *
 * Visual layout (overflow at 360 px, light/dark screenshots) is checked by tools/ui/capture.php.
 */

use Core\App;
use Core\Config;
use Core\Content\PostRepository;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Installer;
use Core\Request;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

// ---------------------------------------------------------------- contrast from tokens
$css = (string) file_get_contents($repoRoot . '/themes/default/assets/style.css');
$tokens = static function (string $block): array {
    preg_match_all('/--([a-z-]+):\s*(#[0-9a-fA-F]{6})\b/', $block, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as [, $name, $hex]) {
        $out[$name] = $hex;
    }

    return $out;
};
preg_match('/:root\s*\{(.*?)\}/s', $css, $lightBlock);
preg_match('/:root\[data-theme="dark"\]\s*\{(.*?)\}/s', $css, $darkBlock);
preg_match('/@media \(prefers-color-scheme: dark\)\s*\{\s*:root\[data-theme="auto"\]\s*\{(.*?)\}/s', $css, $autoDarkBlock);
$light = $tokens($lightBlock[1] ?? '');
$dark = array_merge($light, $tokens($darkBlock[1] ?? ''));
$assert('dark_palette_has_tokens', count($tokens($darkBlock[1] ?? '')) >= 8);
$assert('auto_dark_matches_forced_dark', $tokens($darkBlock[1] ?? '') === $tokens($autoDarkBlock[1] ?? ''), 'the two dark palettes must stay in sync');

$luminance = static function (string $hex): float {
    $c = array_map(static fn(string $h): float => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
    $c = array_map(static fn(float $v): float => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$ratio = static function (string $a, string $b) use ($luminance): float {
    [$hi, $lo] = [max($luminance($a), $luminance($b)), min($luminance($a), $luminance($b))];

    return round(($hi + 0.05) / ($lo + 0.05), 2);
};

foreach (['light' => $light, 'dark' => $dark] as $scheme => $t) {
    foreach ([['fg', 'bg'], ['muted', 'bg'], ['accent', 'bg'], ['fg', 'surface'], ['muted', 'surface'], ['ok', 'ok-bg'], ['warn', 'warn-bg'], ['code-fg', 'code-bg']] as [$fgName, $bgName]) {
        if (!isset($t[$fgName], $t[$bgName])) {
            $assert("contrast_{$scheme}_{$fgName}_on_{$bgName}", false, 'token missing');
            continue;
        }
        $r = $ratio($t[$fgName], $t[$bgName]);
        $assert("contrast_{$scheme}_{$fgName}_on_{$bgName}", $r >= 4.5, $r . ':1');
    }
}

// ---------------------------------------------------------------- rendered markup
$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_theme_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot . '/site', 0775, true);
try {
    $siteDir = $tmpRoot . '/site';
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    @symlink($repoRoot . '/themes', $siteDir . '/themes');
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Tema Testi', 'site_url' => 'http://127.0.0.1', 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => 'yonetim-tema',
        'admin_username' => 'temaadmin', 'admin_email' => 'admin@example.com', 'admin_display_name' => 'Tema Yazarı',
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    Core\Event::clear();
    $cfg = (array) require $siteDir . '/config.php';
    if (!is_dir($siteDir . '/themes')) {
        $cfg['paths']['themes'] = $repoRoot . '/themes';
    }
    $app = new App($siteDir, new Config($siteDir, $cfg, true), registerErrorHandlers: false);
    $app->boot();
    /** @var Database $db */
    $db = $app->make(Database::class);
    $db->execute("UPDATE users SET bio = 'Kısa biyografi.'");
    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    foreach (['eski-yazi' => '2026-11-01 10:00:00', 'tema-yazisi' => '2026-11-02 10:00:00', 'ucuncu-yazi' => '2026-11-03 10:00:00', 'dorduncu-yazi' => '2026-11-04 10:00:00', 'en-yeni-yazi' => '2026-11-05 10:00:00'] as $slug => $at) {
        $posts->create(['type' => 'post', 'status' => 'published', 'lang' => 'tr', 'slug' => $slug, 'title' => 'Yazı ' . $slug, 'excerpt' => 'Özet', 'content' => 'Merhaba', 'content_format' => 'markdown', 'published_at' => $at], 1);
    }
    $db->execute("UPDATE posts SET published_at = CASE slug WHEN 'eski-yazi' THEN '2026-11-01 10:00:00' WHEN 'tema-yazisi' THEN '2026-11-02 10:00:00' WHEN 'ucuncu-yazi' THEN '2026-11-03 10:00:00' WHEN 'dorduncu-yazi' THEN '2026-11-04 10:00:00' ELSE '2026-11-05 10:00:00' END");

    $home = $app->handle(new Request(HttpMethod::GET, '/tr'))->body;
    $single = $app->handle(new Request(HttpMethod::GET, '/tr/tema-yazisi'))->body;

    $assert('color_mode_defaults_to_light', str_contains($home, 'data-theme="light"'));
    /** @var Core\ThemeManager $themeManager */
    $themeManager = $app->make(Core\ThemeManager::class);
    $assert('color_mode_rejects_unknown', $themeManager->setColorMode('neon') === false);
    $themeManager->setColorMode('auto');
    $assert('color_mode_auto_rendered', str_contains($app->handle(new Request(HttpMethod::GET, '/tr/eski-yazi'))->body, 'data-theme="auto"'));
    $themeManager->setColorMode('light');

    $assert('home_has_lead_story', substr_count($home, 'class="post-item post-item--lead"') === 1 && str_contains($home, 'Yazı en-yeni-yazi'));
    $assert('home_cards_after_lead', substr_count($home, 'class="post-item post-item--tile"') === 4 && !str_contains($home, 'post-item--row'));
    $assert('home_latest_grid', str_contains($home, 'id="latest-title"') && str_contains($home, '<ol class="post-grid">'));
    $assert('home_side_column', str_contains($home, 'class="home-aside"') && str_contains($home, 'id="newsletter-title"') && !str_contains($home, 'id="picks-title"'));
    $db->execute("UPDATE posts SET is_featured = 1 WHERE slug = 'eski-yazi'");
    $app->make(Core\Cache::class)->purgeAll();
    $homeWithPick = $app->handle(new Request(HttpMethod::GET, '/tr'))->body;
    $idOf = static fn(string $slug): int => (int) $db->fetchColumn('SELECT id FROM posts WHERE slug = ?', [$slug]);
    $trendRows = $posts->publishedCardsByIds([$idOf('ucuncu-yazi'), 999999, $idOf('eski-yazi')], 'tr');
    $assert('trend_cards_keep_order', array_column($trendRows, 'slug') === ['ucuncu-yazi', 'eski-yazi'], implode(',', array_column($trendRows, 'slug')));
    $assert('home_editor_pick_in_side_column', str_contains($homeWithPick, 'id="picks-title"') && preg_match('#class="pick-list">\s*<li><a href="/tr/eski-yazi">#', $homeWithPick) === 1);
    $assert('cover_for_imageless_posts', str_contains($home, 'class="post-cover cover-'));
    $assert('human_dates', str_contains($home, '<time datetime="2026-11-05">5 Kasım 2026</time>'));
    $assert('single_prev_next', str_contains($single, 'href="/tr/eski-yazi" rel="prev"') && str_contains($single, 'href="/tr/ucuncu-yazi" rel="next"'));
    $assert('single_related_posts', str_contains($single, 'id="related-title"') && substr_count($single, 'post-item--tile') === 3 && !str_contains($single, 'href="/tr/tema-yazisi" class="post-thumb"'));

    $assert('skip_link_targets_main', str_contains($home, 'class="skip-link" href="#main"') && str_contains($home, 'id="main"'));
    $assert('no_js_mobile_menu', str_contains($home, 'id="nav-toggle"') && str_contains($home, 'for="nav-toggle"') && str_contains($home, 'id="site-nav"'));
    $assert('home_list_markup', str_contains($home, '<ol class="post-list post-list--lead"') && str_contains($home, '<li class="post-item post-item--tile">'));
    $assert('exactly_one_h1_on_home', substr_count($home, '<h1') === 1);
    $assert('exactly_one_h1_on_single', substr_count($single, '<h1') === 1);
    $assert('single_author_box', str_contains($single, 'class="author-box"') && str_contains($single, 'Kısa biyografi.'));
    $assert('search_has_label', str_contains($home, '<label for="site-search" class="visually-hidden">'));
    $assert('theme_css_url_is_versioned', preg_match('#href="/theme-assets/style\.css\?v=[0-9a-f]{10}"#', $home) === 1);
    $homeRes = $app->handle(new Request(HttpMethod::GET, '/tr'));
    $csp = (string) $homeRes->header('Content-Security-Policy');
    $assert('color_toggle_button', str_contains($home, 'data-theme-toggle') && str_contains($home, ' hidden>') && preg_match('#<script src="/theme-assets/theme-mode\.js\?v=[0-9a-f]{10}" defer></script>#', $home) === 1, 'button hidden until the script shows it');
    $assert('theme_init_script_csp_hashed', str_contains($home, 'data-theme-init') && str_contains($csp, Core\ThemeManager::themeInitScriptHash()) && preg_match("/script-src [^;]*'unsafe-inline'/", $csp) !== 1);
    $assert('single_rail_and_share', str_contains($single, 'class="article-rail"') && str_contains($single, 'class="share-inline"') && str_contains($single, 'https://www.linkedin.com/sharing/share-offsite/?url=http%3A%2F%2F127.0.0.1%2Ftr%2Ftema-yazisi'));
    $header = substr($single, (int) strpos($single, '<header class="article-header">'), (int) strpos($single, '</header>', (int) strpos($single, '<header class="article-header">')) - (int) strpos($single, '<header class="article-header">'));
    $assert('single_share_under_title', str_contains($header, 'class="share-inline"') && substr_count($single, 'class="share-inline"') === 1);
    $assert('single_rail_reading_progress', str_contains($single, 'data-rail-progress') && str_contains($single, 'data-rail-progress-value'));
    $assert('html_revalidates_in_browser', str_contains((string) $app->handle(new Request(HttpMethod::GET, '/tr/ucuncu-yazi'))->header('Cache-Control'), 'max-age=0, s-maxage='));
    $assert('theme_has_no_inline_scripts', !preg_match('#<script(?![^>]*(application/ld\+json|data-post-id|data-theme-init|src=))[^>]*>#', $home . $single), 'only JSON-LD, theme-init and the analytics beacon may be inline');

    // Child theme translation chain merges parent fallback + child overrides cleanly per locale.
    $parentT = $tmpRoot . '/parent-theme';
    $childT = $tmpRoot . '/child-theme';
    @mkdir($parentT . '/lang', 0775, true);
    @mkdir($childT . '/lang', 0775, true);
    file_put_contents($parentT . '/lang/tr.php', "<?php return ['nav.home' => 'Ana Sayfa', 'nav.about' => 'Hakkında'];\n");
    file_put_contents($parentT . '/lang/en.php', "<?php return ['nav.home' => 'Home', 'nav.about' => 'About'];\n");
    file_put_contents($childT . '/lang/tr.php', "<?php return ['nav.about' => 'Özel Hakkında'];\n");
    file_put_contents($childT . '/lang/en.php', "<?php return ['nav.home' => 'Start'];\n");
    Core\Support\Translator::clearCache();
    $trEn = Core\Support\Translator::forLocale('en', [$childT, $parentT]);
    $assert('child_theme_translator_merges_parent_per_locale', $trEn->get('nav.home') === 'Start' && $trEn->get('nav.about') === 'About');
} finally {
    Core\Event::clear();
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isLink() || !$f->isDir() ? @unlink($f->getPathname()) : @rmdir($f->getPathname());
    }
    @rmdir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'ui/theme',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
