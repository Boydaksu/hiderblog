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

// Setup token: a fresh install asks for a token the owner reads from storage/
$instRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_tok_' . bin2hex(random_bytes(4));
@mkdir($instRoot . '/storage', 0775, true);
$made = Core\Security\InstallProfile::ensureSetupToken($instRoot);
$note = (string) @file_get_contents($instRoot . '/storage/kurulum-anahtari.txt');
preg_match('/^[a-f0-9]{48}$/m', $note, $tok);
$assert('setup_token_auto_created', $made && Core\Security\InstallProfile::hasActiveSetupTokenRequirement($instRoot) && isset($tok[0]) && Core\Security\InstallProfile::verifySetupToken($instRoot, $tok[0]));
Core\Security\InstallProfile::ensureSetupToken($instRoot);
$assert('setup_token_stable_while_valid', isset($tok[0]) && Core\Security\InstallProfile::verifySetupToken($instRoot, $tok[0]));
file_put_contents($instRoot . '/storage/.install_token', json_encode(['token_hash' => 'x', 'expires_at' => time() - 10]));
Core\Security\InstallProfile::ensureSetupToken($instRoot);
preg_match('/^[a-f0-9]{48}$/m', (string) @file_get_contents($instRoot . '/storage/kurulum-anahtari.txt'), $tok2);
$assert('expired_setup_token_replaced', isset($tok2[0]) && Core\Security\InstallProfile::verifySetupToken($instRoot, $tok2[0]));
@unlink($instRoot . '/storage/.install_token');
@unlink($instRoot . '/storage/kurulum-anahtari.txt');
@rmdir($instRoot . '/storage');
@rmdir($instRoot);

// Growth limits
$assert('beacon_rate_limited', str_contains($src('core/Controllers/EngagementController.php'), "consumeWindowLimit('analytics_beacon'"));
$assert('analytics_daily_path_cap', str_contains($src('modules/analytics/AnalyticsEngine.php'), 'dailyPathLimitReached'));
$assert('log404_capped', str_contains($src('core/SeoEngine.php'), 'make404Room'));

// Phase 1 launch blockers
$assert('root_htaccess_allows_well_known', str_contains($src('.htaccess'), '\\.well-known/'));
$rootInstallSrc = $src('install.php');
$assert('root_install_php_fail_closed_503', str_contains($rootInstallSrc, 'http_response_code(503)') && !str_contains($rootInstallSrc, 'handleHttpEntrypoint'));
$assert(
    'sensitive_cli_scripts_blocked',
    Core\Security\InstallProfile::isSensitiveProbePath('/backup.php')
        && Core\Security\InstallProfile::isSensitiveProbePath('/migrate.php')
        && Core\Security\InstallProfile::isSensitiveProbePath('/doctor.php')
        && Core\Security\InstallProfile::isSensitiveProbePath('/user.php'),
);

$tmpInst = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_inst_val_' . bin2hex(random_bytes(4));
@mkdir($tmpInst . '/storage', 0775, true);
$instCheck = new Core\Installer($tmpInst, $tmpInst . '/public');
$subErrs = $instCheck->validateInput([
    'site_name' => 'Test',
    'site_url' => 'https://example.com/blog',
    'timezone' => 'Europe/Istanbul',
    'locale' => 'tr',
    'db_driver' => 'sqlite',
    'sqlite_path' => 'public/leak.txt',
    'admin_path' => 'yonetim-ab12',
    'admin_username' => 'adminuser',
    'admin_email' => 'a@example.com',
    'admin_display_name' => 'Admin',
    'admin_password' => 'StrongPassphrase!2026',
    'admin_password_confirm' => 'StrongPassphrase!2026',
]);
$probeBadDb = $instCheck->testDatabase(['db_driver' => 'sqlite', 'sqlite_path' => '../escape.sqlite']);
$assert(
    'installer_rejects_subdir_and_unsafe_sqlite_path',
    isset($subErrs['site_url'], $subErrs['sqlite_path']) && ($probeBadDb['ok'] ?? true) === false,
    json_encode([$subErrs, $probeBadDb]),
);
$forceHttpsApp = new Core\App($tmpInst, new Core\Config($tmpInst, [
    'app' => ['url' => 'https://site.example', 'env' => 'production'],
    'security' => ['app_key' => str_repeat('b', 64), 'allowed_hosts' => [], 'force_https' => true],
], true), registerErrorHandlers: false);
$redirRes = $forceHttpsApp->handle(new Core\Request(Core\Enums\HttpMethod::GET, '/tr', headers: ['host' => 'evil.attacker'], server: ['HTTPS' => 'off']));
$assert(
    'force_https_uses_configured_host_not_request_host',
    $redirRes->statusCode === 301 && $redirRes->header('Location') === 'https://site.example/tr',
    (string) ($redirRes->header('Location') ?? ''),
);
@rmdir($tmpInst . '/storage');
@rmdir($tmpInst);

$parsedSocial = Core\Auth\UserRepository::parseSocialLinks("GitHub | https://github.com/hider\nhttps://example.com/@ali");
$pubAuthorMethod = new ReflectionMethod(Core\Content\AuthorRepository::class, 'publicView');
$pubAuthor = $pubAuthorMethod->invoke(null, [
    'id' => 1,
    'author_slug' => 'ali',
    'display_name' => 'Ali',
    'bio' => '',
    'avatar_url' => '',
    'social_links' => $parsedSocial,
]);
$assert(
    'author_social_links_roundtrip',
    ($pubAuthor['social_links']['GitHub'] ?? '') === 'https://github.com/hider'
        && ($pubAuthor['social_links']['example.com'] ?? '') === 'https://example.com/@ali',
    json_encode($pubAuthor['social_links']),
);

// Phase 2 security hardening
$assert(
    'request_sanitize_local_path_blocks_backslash_and_scheme',
    Core\Request::sanitizeLocalPath('/tr/yazi?a=1') === '/tr/yazi?a=1'
        && Core\Request::sanitizeLocalPath('/\\evil.com') === '/'
        && Core\Request::sanitizeLocalPath('//evil.com') === '/'
        && Core\Request::sanitizeLocalPath("https://evil.com\n") === '/',
);
$assert(
    'contact_redirect_allows_host_with_port',
    $sanitize('https://blog.test/iletisim?ok=1', 'blog.test:8080') === '/iletisim?ok=1',
);
$assert(
    'safe_http_blocks_teredo_6to4_and_trailing_dot',
    !Core\Security\SafeHttpClient::isPublicIp('2001:0000:4136:e378:8000:63bf:3fff:fdd2')
        && !Core\Security\SafeHttpClient::isPublicIp('2002:7f00:0001::1')
        && str_contains($src('core/Security/SafeHttpClient.php'), "str_ends_with(\$rawHost, '.')"),
);
$assert('imagick_guards_pixel_bomb', str_contains($src('core/MediaEngine.php'), 'function processWithImagick(') && str_contains(substr($src('core/MediaEngine.php'), (int) strpos($src('core/MediaEngine.php'), 'function processWithImagick('), 800), 'assertDecodableSize'));
$assert('user_delete_requires_step_up', str_contains($users, "'Kullanıcı silme'"));
$cronCtrlSrc = $src('core/Controllers/Admin/CronAdminController.php');
$assert('cron_webhook_rate_limited_and_no_force', str_contains($cronCtrlSrc, "consumeWindowLimit('cron_webhook_bad'") && str_contains($cronCtrlSrc, 'force: false'));

// Paywall cookie does not leak raw subscriber token and does not force-resubscribe unsubscribed users
$pwDb = new Core\Database(['driver' => 'sqlite', 'sqlite_path' => ':memory:']);
$pwMigrator = new Core\Database\Migrator($pwDb, $repoRoot . '/core/Database/migrations');
$pwMigrator->migrate();
$pwCfg = new Core\Config($repoRoot, ['security' => ['app_key' => str_repeat('c', 64)]], true);
$pwLocker = new Core\Content\ContentLocker($pwDb, $pwCfg);
$unsubTok = bin2hex(random_bytes(16));
$pwDb->insert('newsletter_subscribers', [
    'email' => 'optout@example.test',
    'status' => 'unsubscribed',
    'token' => $unsubTok,
    'created_at' => gmdate('Y-m-d H:i:s'),
]);
$pwReq = new Core\Request(Core\Enums\HttpMethod::POST, '/_hb/unlock', server: ['REMOTE_ADDR' => '127.0.0.1']);
$pwRes = $pwLocker->unlockWithEmail('optout@example.test', 1, $pwReq, null, $pwLocker->createUnlockFormToken(1), marketingConsent: true);
$pwCookieVal = $pwRes['cookie']->value ?? '';
$pwPayload = json_decode((string) base64_decode(strtr(explode('.', $pwCookieVal)[0], '-_', '+/')), true);
$unsubAfter = $pwDb->fetchColumn("SELECT status FROM newsletter_subscribers WHERE email = 'optout@example.test'");
$assert(
    'paywall_cookie_no_raw_token_and_preserves_unsubscribed',
    !empty($pwRes['ok'])
        && is_array($pwPayload)
        && !isset($pwPayload['tok'])
        && !str_contains((string) json_encode($pwPayload), $unsubTok)
        && $unsubAfter === 'unsubscribed',
    json_encode([$pwPayload, $unsubAfter]),
);

// Redirect validation & multi-hop cycle detection
$seoEngineTest = new Core\SeoEngine($pwDb, $pwCfg, new Core\Content\ContentRenderer(), $pwLocker, new Core\Security\SafeHttpClient($pwCfg), new Core\ThemeManager($pwDb, $pwCfg));
$seoEngineTest->createRedirect('/a', '/b');
$cycleRejected = false;
try {
    $seoEngineTest->createRedirect('/b', '/a');
} catch (InvalidArgumentException) {
    $cycleRejected = true;
}
$jsRejected = false;
try {
    $seoEngineTest->createRedirect('/c', 'javascript:alert(1)');
} catch (InvalidArgumentException) {
    $jsRejected = true;
}
$assert('redirect_rejects_multihop_cycle_and_js_scheme', $cycleRejected && $jsRejected);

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
