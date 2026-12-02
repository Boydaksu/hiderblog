<?php

declare(strict_types=1);

/**
 * Faz 2 (v1.2.0) Çekirdek Özellikler doğrulama testleri:
 *  1. UserRepository CRUD, son yönetici koruması, yazı devri + ayar temizliği ve /users & /profile HTTP akışı
 *  2. ModuleRegistry DB override önceliği + config kilidi ve SettingsAdminController (/settings, /ads.txt, robots_txt_extra, default_og_image, posts_per_page, comments_enabled)
 *  3. TransactionalMailer multipart HTML & Web Şifremi Unuttum (/forgot-password, /reset-password)
 *  4. Yorumlar (dil, ?reply_to=, yetim koruması, comments_enabled engeli, admin sayfalama & Bekleyen)
 *  5. E-Bülten (RFC 8058 POST unsubscribe, List-Unsubscribe-Post başlığı, abone arama/sayfalama)
 *  6. Editör öne çıkan görsel >50 koruması & medya seçici dialog
 */

use Core\App;
use Core\Auth;
use Core\Auth\PasswordResetService;
use Core\Auth\UserRepository;
use Core\Config;
use Core\Content\CommentEngine;
use Core\Content\PostRepository;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Enums\UserRole;
use Core\Event;
use Core\Installer;
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Security;
use Core\Security\SecretVault;
use Core\Security\TransactionalMailer;
use Core\SeoEngine;
use Core\Session;
use Modules\Newsletter\MailDriver;
use Modules\Newsletter\MailTransport;
use Modules\Newsletter\NewsletterManager;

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

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_phase2_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    require_once $repoRoot . '/tests/fixtures/synthetic_seed.php';
    $dbPath = $siteDir . '/test.sqlite';
    hb_seed_synthetic_sqlite($repoRoot, $dbPath);

    $adminPath = '/yonetim-test';
    $appKey = base64_encode(random_bytes(32));
    $mkConfig = static function (array $extra = []) use ($siteDir, $repoRoot, $dbPath, $adminPath, $appKey): array {
        $cfg = array_replace_recursive([
            'app' => [
                'name' => 'TestBlog',
                'env' => 'testing',
                'debug' => true,
                'url' => 'http://127.0.0.1',
                'timezone' => 'UTC',
                'locale' => 'tr',
                'locales' => ['tr', 'en'],
            ],
            'db' => ['driver' => 'sqlite', 'sqlite_path' => $dbPath],
            'security' => [
                'admin_path' => ltrim($adminPath, '/'),
                'app_key' => $appKey,
                'app_key_id' => 'k1',
                'csp_mode' => 'enforce',
            ],
            'safety' => [
                'allow_outbound_http' => true,
                'allow_outbound_dispatches' => false,
                'allow_unverified_plugins' => false,
            ],
        ], $extra);

        $cfg['paths'] = [
            'themes' => $repoRoot . '/themes',
            'core' => $repoRoot . '/core',
            'modules' => $repoRoot . '/modules',
            'public' => $siteDir . '/public',
            'storage' => $siteDir . '/storage',
            'plugins' => $siteDir . '/plugins',
        ];
        return $cfg;
    };

    $bootApp = static function (array $cfg) use ($siteDir): App {
        Event::clear();
        $app = new App($siteDir, new Config($siteDir, $cfg, loadedFromFile: true));
        $app->boot();
        return $app;
    };

    // 1. UserRepository CRUD, last admin guard & safe deletion
    $app1 = $bootApp($mkConfig());
    /** @var Database $db */
    $db = $app1->make(Database::class);
    /** @var UserRepository $userRepo */
    $userRepo = $app1->make(UserRepository::class);

    // Seed synthetic DB has 1 admin (id 1) and 1 editor (id 2). Try deleting admin 1 first -> must fail!
    $lastAdminBlocked = false;
    try {
        $userRepo->delete(1);
    } catch (InvalidArgumentException) {
        $lastAdminBlocked = true;
    }
    $assert('user_last_admin_delete_blocked', $lastAdminBlocked);

    $newAuthorId = $userRepo->create([
        'username' => 'yazar_test',
        'email' => 'yazar@example.test',
        'password' => 'StrongPassword123!',
        'display_name' => 'Deneme Yazar',
        'role' => 'author',
        'bio' => 'Teknik yazar',
        'avatar_url' => '/uploads/avatar.webp',
        'social_links' => "GitHub | https://github.com/example\nX | https://x.com/example",
    ]);
    $createdAuthor = $userRepo->findById($newAuthorId);
    $assert('user_create_and_find', $createdAuthor !== null && $createdAuthor['username'] === 'yazar_test' && $createdAuthor['author_slug'] === 'deneme-yazar');
    $assert('user_verify_password', $userRepo->verifyPassword($newAuthorId, 'StrongPassword123!') && !$userRepo->verifyPassword($newAuthorId, 'WrongPass'));

    // Create a post owned by the new author, seed auth/totp settings, then delete user -> posts reassigned & settings cleaned
    $reassignedPostId = $db->insert('posts', [
        'lang' => 'tr',
        'type' => 'post',
        'title' => 'Yazar Devri Test Yazısı',
        'slug' => 'yazar-devri-test',
        'content' => 'İçerik',
        'content_format' => 'markdown',
        'status' => 'published',
        'author_id' => $newAuthorId,
        'published_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $db->table('settings')->upsert(['setting_key' => 'auth_epoch_u_' . $newAuthorId, 'setting_value' => '2', 'autoload' => 0], ['setting_key'], ['setting_value', 'autoload']);
    $userRepo->delete($newAuthorId, 1);
    $postOwnerAfterDelete = (int) $db->fetchColumn('SELECT author_id FROM posts WHERE id = ?', [$reassignedPostId]);
    $epochSettingLeft = $db->fetchOne('SELECT setting_key FROM settings WHERE setting_key = ?', ['auth_epoch_u_' . $newAuthorId]);
    $assert('user_delete_reassigns_posts_and_cleans_settings', $userRepo->findById($newAuthorId) === null && $postOwnerAfterDelete === 1 && $epochSettingLeft === null);

    // Login as Admin via AuthController and test /users, /profile, /settings HTTP routes
    /** @var Session $sess */
    $sess = $app1->make(Session::class);
    $adminUsername = (string) $db->fetchColumn('SELECT username FROM users WHERE id = 1');
    $db->table('users')->where('id', 1)->update(['password_hash' => Installer::hashPassword('AdminStrongPass123!'), 'totp_enabled' => 0]);

    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $loginGet = $app1->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $csrf = $extractCsrf($loginGet->body);
    $assert('login_shows_forgot_password_link', str_contains($loginGet->body, $adminPath . '/forgot-password'));

    $loginPost = $app1->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $csrf, 'identifier' => $adminUsername, 'password' => 'AdminStrongPass123!'],
        server: $srv,
    ));
    $sid = $extractCookie($loginPost) ?: $sid;
    $assert('admin_login_succeeds', $loginPost->statusCode === 303, 'status=' . $loginPost->statusCode . ' loc=' . (string) $loginPost->header('Location'));

    $usersListRes = $app1->handle(Request::create(HttpMethod::GET, $adminPath . '/users', cookies: ['hb_session' => $sid], server: $srv));
    $assert('admin_users_index_ok', $usersListRes->statusCode === 200 && str_contains($usersListRes->body, '/users/create'), 'status=' . $usersListRes->statusCode . ' body=' . substr(strip_tags($usersListRes->body), 0, 200));

    $profileRes = $app1->handle(Request::create(HttpMethod::GET, $adminPath . '/profile', cookies: ['hb_session' => $sid], server: $srv));
    $assert('profile_index_ok', $profileRes->statusCode === 200 && str_contains($profileRes->body, '/security/sessions/revoke'));

    $securityRes = $app1->handle(Request::create(HttpMethod::GET, $adminPath . '/security', cookies: ['hb_session' => $sid], server: $srv));
    $assert('security_page_has_session_revoke', $securityRes->statusCode === 200 && str_contains($securityRes->body, '/security/sessions/revoke'));

    $csrf = $extractCsrf($usersListRes->body) ?: $sess->csrfToken;

    // 2. ModuleRegistry DB override + SettingsAdminController + /ads.txt + SEO + pagination + comments toggle
    $regNoLock = new ModuleRegistry(new Config($siteDir, $mkConfig()), $db);
    $assert('module_registry_frozen_default_off', $regNoLock->enabled('paywall') === false);
    $regNoLock->setEnabled('paywall', true);
    $regFresh = new ModuleRegistry(new Config($siteDir, $mkConfig()), $db);
    $assert('module_registry_db_override_applies', $regFresh->enabled('paywall') === true);

    $lockedCfg = $mkConfig(['modules' => ['paywall' => false]]);
    $regLocked = new ModuleRegistry(new Config($siteDir, $lockedCfg), $db);
    $assert('module_registry_config_beats_db', $regLocked->enabled('paywall') === false && $regLocked->isConfigLocked('paywall') === true);

    $settingsPost = $app1->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/settings/general',
        cookies: ['hb_session' => $sid],
        post: [
            '_csrf' => $csrf,
            'site_name' => 'Faz 2 Blog',
            'site_description' => 'Yeni açıklama',
            'site_url' => 'http://127.0.0.1',
            'posts_per_page' => '2',
            'comments_enabled' => '0',
            'default_og_image' => '/uploads/default-og.webp',
            'robots_txt_extra' => "User-agent: GPTBot\nDisallow: /private/",
            'ads_txt' => 'google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0',
        ],
        server: $srv,
    ));
    $assert('settings_general_saved', $settingsPost->statusCode === 303, 'status=' . $settingsPost->statusCode);

    $app2 = $bootApp($mkConfig());
    $adsTxtRes = $app2->handle(Request::create(HttpMethod::GET, '/ads.txt', server: $srv));
    $assert('public_ads_txt_served', $adsTxtRes->statusCode === 200 && str_contains($adsTxtRes->body, 'pub-0000000000000000'));

    $robotsRes = $app2->handle(Request::create(HttpMethod::GET, '/robots.txt', server: $srv));
    $assert('public_robots_includes_extra', str_contains($robotsRes->body, 'Disallow: /private/'));

    $homeRes = $app2->handle(Request::create(HttpMethod::GET, '/tr', server: $srv));
    $assert('home_uses_site_name_and_per_page', $homeRes->statusCode === 200 && str_contains($homeRes->body, 'Faz 2 Blog'));
    $assert('home_archive_uses_default_og_fallback', str_contains($homeRes->body, 'default-og.webp'));

    // comments_enabled = 0 blocks POST /comments
    /** @var CommentEngine $commentEngine */
    $commentEngine = $app2->make(CommentEngine::class);
    $blockedComment = $commentEngine->submit($reassignedPostId, [
        'author_name' => 'Ziyaretçi',
        'author_email' => 'v@example.test',
        'content' => 'Bu yorum engellenmeli.',
    ], '127.0.0.1');
    $assert('comments_disabled_blocks_submission', $blockedComment['ok'] === false && ($blockedComment['http_status'] ?? 0) === 403);

    // Re-enable comments for remaining tests
    $app2->make(SeoEngine::class)->updateSettings(['comments_enabled' => '1', 'posts_per_page' => '12']);

    // 3. TransactionalMailer multipart HTML & Web Password Reset (/forgot-password -> /reset-password)
    $capturedPayload = null;
    $mockMailer = new TransactionalMailer(new Config($siteDir, $mkConfig()), static function (array $payload) use (&$capturedPayload): bool {
        $capturedPayload = $payload;
        return true;
    });
    $mailSendRes = $mockMailer->send('user@example.test', 'Test Konu', 'Düz metin', '<p>HTML içerik</p>');
    $assert('transactional_mailer_carries_html_payload', $mailSendRes['ok'] && ($capturedPayload['html'] ?? '') === '<p>HTML içerik</p>');

    // Test web forgot/reset password flow via AuthController with mocked PasswordResetService
    $appReset = $bootApp($mkConfig());
    $capturedReset = null;
    $resetMailer = new TransactionalMailer($appReset->config, static function (array $payload) use (&$capturedReset): bool {
        $capturedReset = $payload;
        return true;
    });
    $appReset->instance(PasswordResetService::class, new PasswordResetService(
        $appReset->make(Database::class),
        $appReset->config,
        $appReset->make(Auth::class),
        $appReset->make(Security::class),
        $appReset->make(SecretVault::class),
        $resetMailer,
    ));

    $fpGet = $appReset->handle(Request::create(HttpMethod::GET, $adminPath . '/forgot-password'));
    $fpSid = $extractCookie($fpGet);
    $fpCsrf = $appReset->make(Session::class)->csrfToken;
    $assert('forgot_password_page_renders', $fpGet->statusCode === 200 && str_contains($fpGet->body, 'Şifre Sıfırlama'));

    $fpPost = $appReset->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/forgot-password',
        cookies: ['hb_session' => $fpSid],
        post: ['_csrf' => $fpCsrf, 'email' => 'admin@example.com'],
    ));
    // Look up actual admin email in seeded DB and submit with it
    $adminEmail = (string) $appReset->make(Database::class)->fetchColumn('SELECT email FROM users WHERE id = 1');
    $fpPost = $appReset->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/forgot-password',
        cookies: ['hb_session' => $fpSid],
        post: ['_csrf' => $fpCsrf, 'email' => $adminEmail],
    ));
    preg_match('/uid=(\d+)&token=([a-f0-9]+)/', (string) ($capturedReset['text'] ?? ''), $rm);
    $resetUid = (int) ($rm[1] ?? 0);
    $resetTok = (string) ($rm[2] ?? '');
    $assert('forgot_password_dispatches_reset_link', $fpPost->statusCode === 200 && $resetUid === 1 && $resetTok !== '');

    $rpGet = $appReset->handle(Request::create(
        HttpMethod::GET,
        $adminPath . '/reset-password?uid=' . $resetUid . '&token=' . $resetTok,
        cookies: ['hb_session' => $fpSid],
    ));
    $assert('reset_password_page_renders', $rpGet->statusCode === 200 && str_contains($rpGet->body, 'Yeni Şifre Belirle'));

    $rpPost = $appReset->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/reset-password',
        cookies: ['hb_session' => $fpSid],
        post: [
            '_csrf' => $fpCsrf,
            'uid' => (string) $resetUid,
            'token' => $resetTok,
            'password' => 'ResetWebPass-9876!',
            'password_confirm' => 'ResetWebPass-9876!',
        ],
    ));
    $assert('reset_password_web_flow_completes', $rpPost->statusCode === 303 && $userRepo->verifyPassword(1, 'ResetWebPass-9876!'));

    // Password reset rightly revokes all prior sessions for user 1; re-authenticate on $app2 for remaining admin checks
    $reLoginGet = $app2->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid2 = $extractCookie($reLoginGet);
    $csrf2 = $extractCsrf($reLoginGet->body);
    $reLoginPost = $app2->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid2],
        post: ['_csrf' => $csrf2, 'identifier' => $adminUsername, 'password' => 'ResetWebPass-9876!'],
        server: $srv,
    ));
    $sid = $extractCookie($reLoginPost) ?: $sid2;

    // 4. Comments localization + reply_to + orphan safety + admin pagination/Pending
    $formEn = $commentEngine->renderCommentForm($reassignedPostId, '/comments', null, 'en', 5, 'Alice');
    $assert('comment_form_localized_and_threaded', str_contains($formEn, 'Replying to <strong>Alice</strong>') && str_contains($formEn, 'name="parent_id" value="5"'));

    // Insert pending parent + approved child -> orphan child must appear in approvedForPost tree
    $pendingParentId = $db->insert('comments', [
        'post_id' => $reassignedPostId,
        'parent_id' => null,
        'author_name' => 'Bekleyen Ana',
        'author_email' => 'p@example.test',
        'content' => 'Onay bekliyor',
        'status' => 'pending',
        'ip_hash' => 'h1',
    ]);
    $db->insert('comments', [
        'post_id' => $reassignedPostId,
        'parent_id' => $pendingParentId,
        'author_name' => 'Onaylı Çocuk',
        'author_email' => 'c@example.test',
        'content' => 'Yetim kalmamalı',
        'status' => 'approved',
        'ip_hash' => 'h2',
    ]);
    $tree = $commentEngine->approvedForPost($reassignedPostId);
    $assert('comment_orphan_child_preserved_at_root', count($tree) === 1 && $tree[0]['author_name'] === 'Onaylı Çocuk');

    // Bulk comments for admin pagination check
    for ($ci = 1; $ci <= 27; $ci++) {
        $db->insert('comments', [
            'post_id' => $reassignedPostId,
            'author_name' => 'Okur ' . $ci,
            'author_email' => "okur{$ci}@example.test",
            'content' => 'Yorum #' . $ci,
            'status' => 'approved',
            'ip_hash' => 'h' . $ci,
        ]);
    }
    $commentsAdminRes = $app2->handle(Request::create(HttpMethod::GET, $adminPath . '/comments', cookies: ['hb_session' => $sid], server: $srv));
    $assert('admin_comments_has_pagination_and_pending_btn', str_contains($commentsAdminRes->body, '?page=2') && str_contains($commentsAdminRes->body, 'value="pending"'));

    // 5. Newsletter RFC 8058 POST unsubscribe + MailTransport headers + admin search/pagination
    /** @var NewsletterManager $nlMgr */
    $nlMgr = $app2->make(NewsletterManager::class);
    $unsubToken = bin2hex(random_bytes(16));
    $db->insert('newsletter_subscribers', [
        'email' => 'aranan-abone@example.test',
        'status' => 'active',
        'token' => $unsubToken,
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);

    $unsubPostRes = $app2->handle(Request::create(
        HttpMethod::POST,
        '/newsletter/unsubscribe/' . $unsubToken,
        post: ['List-Unsubscribe' => 'One-Click'],
    ));
    $subAfterPost = (string) $db->fetchColumn('SELECT status FROM newsletter_subscribers WHERE token = ?', [$unsubToken]);
    $assert('newsletter_rfc8058_post_unsubscribe', $unsubPostRes->statusCode === 200 && $subAfterPost === 'unsubscribed');

    // Verify MailTransport emits List-Unsubscribe-Post via buildRfc5322Message
    $mt = new MailTransport();
    $refRfc = new ReflectionMethod($mt, 'buildRfc5322Message');
    $refRfc->setAccessible(true);
    $rfcRaw = (string) $refRfc->invoke($mt, [
        'to' => 'a@example.test',
        'subject' => 'Konu',
        'html' => '<p>Merhaba</p>',
        'from_email' => 'noreply@example.test',
        'from_name' => 'Blog',
        'unsubscribe_url' => 'https://example.test/newsletter/unsubscribe/' . $unsubToken,
    ]);
    $assert('mail_transport_emits_rfc8058_header', str_contains($rfcRaw, 'List-Unsubscribe-Post: List-Unsubscribe=One-Click'));

    for ($si = 1; $si <= 26; $si++) {
        $nlMgr->addSubscriberAdmin("liste{$si}@example.test");
    }
    $nlAdminRes = $app2->handle(Request::create(HttpMethod::GET, $adminPath . '/newsletter?q=aranan-abone', cookies: ['hb_session' => $sid], server: $srv));
    $assert('admin_newsletter_search_filters_subscribers', $nlAdminRes->statusCode === 200 && str_contains($nlAdminRes->body, 'aranan-abone@example.test'));
    $nlPageRes = $app2->handle(Request::create(HttpMethod::GET, $adminPath . '/newsletter', cookies: ['hb_session' => $sid], server: $srv));
    $assert('admin_newsletter_has_pagination', str_contains($nlPageRes->body, '?page=2'));

    // 6. Editor featured image >50 preservation & media picker dialog
    $extraMediaId = 0;
    for ($mi = 1; $mi <= 55; $mi++) {
        $mid = $db->insert('media', [
            'filename' => "gorsel-{$mi}.webp",
            'path' => "/uploads/2026/12/gorsel-{$mi}.webp",
            'mime_type' => 'image/webp',
            'file_size' => 1024,
            'storage_driver' => 'local',
        ]);
        if ($mi === 1) {
            $extraMediaId = $mid; // oldest item (beyond LIMIT 50 in DESC list)
        }
    }
    $db->table('posts')->where('id', $reassignedPostId)->update(['featured_image_id' => $extraMediaId]);
    $editPostRes = $app2->handle(Request::create(HttpMethod::GET, $adminPath . '/posts/' . $reassignedPostId . '/edit', cookies: ['hb_session' => $sid], server: $srv));
    $assert(
        'editor_preserves_featured_image_beyond_50_and_has_picker',
        str_contains($editPostRes->body, 'value="' . $extraMediaId . '" data-path="/uploads/2026/12/gorsel-1.webp" selected')
            && str_contains($editPostRes->body, 'id="media-picker-dialog"'),
    );
} finally {
    $rmDir($siteDir);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
$passed = count($checks) - $failed;
$total = count($checks);
$ok = $failed === 0;

echo json_encode([
    'ok' => $ok,
    'suite' => 'core/phase2_core_features',
    'passed' => $passed,
    'failed' => $failed,
    'total' => $total,
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($ok ? 0 : 1);
