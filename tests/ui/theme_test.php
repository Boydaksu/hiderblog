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
preg_match('/@media \(prefers-color-scheme: dark\)\s*\{\s*:root\s*\{(.*?)\}/s', $css, $darkBlock);
$light = $tokens($lightBlock[1] ?? '');
$dark = array_merge($light, $tokens($darkBlock[1] ?? ''));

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
    $app = new App($siteDir, new Config($siteDir, (array) require $siteDir . '/config.php', true), registerErrorHandlers: false);
    $app->boot();
    /** @var Database $db */
    $db = $app->make(Database::class);
    $db->execute("UPDATE users SET bio = 'Kısa biyografi.'");
    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $posts->create(['type' => 'post', 'status' => 'published', 'lang' => 'tr', 'slug' => 'tema-yazisi', 'title' => 'Tema yazısı', 'excerpt' => 'Özet', 'content' => 'Merhaba', 'content_format' => 'markdown'], 1);

    $home = $app->handle(new Request(HttpMethod::GET, '/tr'))->body;
    $single = $app->handle(new Request(HttpMethod::GET, '/tr/tema-yazisi'))->body;

    $assert('skip_link_targets_main', str_contains($home, 'class="skip-link" href="#main"') && str_contains($home, 'id="main"'));
    $assert('no_js_mobile_menu', str_contains($home, 'id="nav-toggle"') && str_contains($home, 'for="nav-toggle"') && str_contains($home, 'id="site-nav"'));
    $assert('home_list_markup', str_contains($home, '<ol class="post-list">') && str_contains($home, '<li class="post-item">'));
    $assert('exactly_one_h1_on_home', substr_count($home, '<h1') === 1);
    $assert('exactly_one_h1_on_single', substr_count($single, '<h1') === 1);
    $assert('single_author_box', str_contains($single, 'class="author-box"') && str_contains($single, 'Kısa biyografi.'));
    $assert('search_has_label', str_contains($home, '<label for="site-search" class="visually-hidden">'));
    $assert('theme_css_url_is_versioned', preg_match('#href="/theme-assets/style\.css\?v=[0-9a-f]{10}"#', $home) === 1);
    $assert('theme_has_no_inline_scripts', !preg_match('#<script(?![^>]*(application/ld\+json|data-post-id))[^>]*>#', $home . $single), 'only JSON-LD and the analytics beacon may be inline');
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
