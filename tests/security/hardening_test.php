<?php

declare(strict_types=1);

/**
 * Faz 1 sertleştirmeleri:
 *  - her tablo (HTML/blok içerik dahil) kaydırma kutusunda; içindekiler sütununun altına taşmaz
 *  - iletişim formu yönlendirmesi yalnızca aynı siteye ("//x", "/\x" reddedilir)
 *  - medya düzenleme/silme editör rotası; revizyon farkı post.edit ister
 *  - hassas işlemler (e-posta değişikliği, kullanıcı ekleme/düzenleme, .sqlite indirme) step-up ister
 *  - parola değişince diğer oturumlar kapanır
 *  - analitik ucu ve 404 günlüğü sınırlı büyür
 */

use Core\Content\ContentRenderer;
use Core\Controllers\ContactController;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};
$src = static fn(string $rel): string => (string) file_get_contents($repoRoot . '/' . $rel);

// Tables
$renderer = new ContentRenderer();
$wrapped = $renderer->wrapTables('<p>a</p><table><tr><td>1</td></tr></table>');
$assert('bare_table_wrapped', $wrapped === '<p>a</p><div class="table-wrap"><table><tr><td>1</td></tr></table></div>', $wrapped);
$already = '<div class="table-wrap"><table><tr><td>1</td></tr></table></div>';
$assert('wrapped_table_untouched', $renderer->wrapTables($already) === $already);
$htmlOut = $renderer->render('<h2>A</h2><table><tr><td>x</td></tr></table>', 'html')->html;
$assert('html_format_table_wrapped', str_contains($htmlOut, '<div class="table-wrap"><table'), $htmlOut);
$mdOut = $renderer->render("| a | b |\n|---|---|\n| 1 | 2 |", 'markdown')->html;
$assert('markdown_table_wrapped_once', substr_count($mdOut, 'table-wrap') === 1, $mdOut);

$css = $src('themes/default/assets/style.css');
$assert('rail_has_opaque_background', preg_match('/\.article-rail\s*\{[^}]*background:\s*var\(--bg\)/s', $css) === 1);

// Contact redirect
$contact = (new ReflectionClass(ContactController::class))->newInstanceWithoutConstructor();
$sanitize = (new ReflectionMethod(ContactController::class, 'sanitizeRedirectTarget'))->getClosure($contact);
$cases = [
    '/yazi/merhaba' => '/yazi/merhaba',
    '//evil.com' => '/',
    '/\\evil.com' => '/',
    'https://blog.test//evil.com' => '/',
    'https://blog.test/iletisim?x=1' => '/iletisim?x=1',
    'https://evil.com/' => '/',
];
foreach ($cases as $in => $want) {
    $got = $sanitize($in, 'blog.test');
    $assert('contact_redirect ' . $in, $got === $want, $got);
}

// Routes and guards (source rules)
$routes = $src('core/Admin/AdminRoutes.php');
$assert('media_update_editor_only', str_contains($routes, "'media.update', \$editorMiddleware"));
$assert('media_delete_editor_only', str_contains($routes, "'media.delete', \$editorMiddleware"));

$post = $src('core/Controllers/Admin/PostController.php');
$diff = substr($post, (int) strpos($post, 'function diffRevision'), 1200);
$assert('revision_diff_needs_edit', str_contains($diff, "'post.edit'") && !str_contains($diff, "'post.view'"));

$users = $src('core/Controllers/Admin/UserAdminController.php');
$assert('email_change_step_up', str_contains($users, "'E-posta adresi değişikliği'"));
$assert('user_create_step_up', str_contains($users, "'Kullanıcı oluşturma'"));
$assert('user_update_step_up', str_contains($users, "'Kullanıcı düzenleme'"));
$assert('password_change_revokes_others', substr_count($users, 'revokeAllUserSessions(') >= 2);
$assert('sqlite_export_step_up', str_contains($src('core/Controllers/Admin/DatabaseAdminController.php'), "'Veritabanı dosyası indirme'"));

// Growth limits
$assert('beacon_rate_limited', str_contains($src('core/Controllers/EngagementController.php'), "consumeWindowLimit('analytics_beacon'"));
$assert('analytics_daily_path_cap', str_contains($src('modules/analytics/AnalyticsEngine.php'), 'dailyPathLimitReached'));
$assert('log404_capped', str_contains($src('core/SeoEngine.php'), 'make404Room'));

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'security/hardening',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
