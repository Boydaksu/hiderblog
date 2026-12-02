<?php

declare(strict_types=1);

/**
 * Faz 1 (v1.1.1) Stabilizasyon doğrulama testleri:
 *  1. FeedGenerator tam içerik/özet/görsel/etiket çıktısı + paywall koruması + dil bazlı feed linki
 *  2. 2FA rate-limit atlatma düzeltmesi + kurtarma kodu UI alanı
 *  3. Step-up rate-limit + POST /security/step-up + step-up banner
 *  4. Bakım modunda public oturum ile yönetici geçişi
 *  5. Dondurulmuş/kapalı modül sınırları (seo/og/speculation, paywall, ads)
 *  6. Varsayılan ön yüz CSP frame-src (YouTube/Vimeo)
 *  7. Cache::purgeForPost()'un aynı dildeki ilgisiz yazıları silmemesi
 *  8. E-bülten ön yüz formu ve yorum harici Referer açık yönlendirme engeli
 */

use Core\App;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Content\CommentEngine;
use Core\Content\PostRepository;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\MediaEngine;
use Core\Request;
use Core\Security;
use Core\Security\Totp;
use Core\Seo\FeedGenerator;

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
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $m) === 1) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $m) === 1) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_p1_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot . '/site', 0775, true);

try {
    $siteDir = $tmpRoot . '/site';
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    @symlink($repoRoot . '/themes', $siteDir . '/themes');

    $installer = new Installer($siteDir, $siteDir . '/public');
    $installRes = $installer->install([
        'site_name' => 'Faz 1 Test',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-p1',
        'admin_username' => 'p1admin',
        'admin_email' => 'p1admin@example.com',
        'admin_display_name' => 'Faz1 Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('installer_ok', ($installRes['ok'] ?? false) === true);

    $rawConfig = (array) require $siteDir . '/config.php';
    $assert('installer_writes_safety_block', isset($rawConfig['safety']) && ($rawConfig['safety']['allow_outbound_http'] ?? true) === false);
    if (!is_dir($siteDir . '/themes')) {
        $rawConfig['paths']['themes'] = $repoRoot . '/themes';
    }

    Event::clear();
    $app = new App($siteDir, new Config($siteDir, $rawConfig, true), registerErrorHandlers: false);
    $app->boot();

    /** @var Database $db */
    $db = $app->make(Database::class);
    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    /** @var TaxonomyRepository $tax */
    $tax = $app->make(TaxonomyRepository::class);
    /** @var MediaEngine $media */
    $media = $app->make(MediaEngine::class);
    /** @var FeedGenerator $feeds */
    $feeds = $app->make(FeedGenerator::class);
    /** @var Security $security */
    $security = $app->make(Security::class);
    /** @var Auth $auth */
    $auth = $app->make(Auth::class);
    /** @var Cache $cache */
    $cache = $app->make(Cache::class);

    // 1. FeedGenerator + language-scoped feed links
    $png = $tmpRoot . '/cover.png';
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
    $cover = $media->importFromFile($png, 'feed-kapak.png', 'Feed Kapak');
    $tagId = $tax->create(['type' => 'tag', 'lang' => 'tr', 'name' => 'TestEtiket', 'slug' => 'test-etiket']);

    $openId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'slug' => 'acik-besleme-yazisi',
        'title' => 'Açık Besleme Yazısı',
        'excerpt' => 'Kısa feed özeti',
        'content' => "## Alt Başlık\n\nBesleme gövdesi benzersiz metin burada.",
        'content_format' => 'markdown',
        'featured_image_id' => $cover->id,
        'taxonomy_ids' => [$tagId],
    ], 1);

    $lockedId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'slug' => 'kilitli-besleme-yazisi',
        'title' => 'Kilitli Besleme Yazısı',
        'excerpt' => 'Genel özet',
        'content' => "İlk paragraf.\n\n[paywall]\n\nGİZLİ_PAYWALL_GÖVDESİ_SIZMAMALI",
        'content_format' => 'markdown',
        'is_locked' => 1,
        'lock_type' => 'email',
    ], 1);

    $jsonFeed = $feeds->buildJsonFeed('tr', 10);
    $openFeedItem = null;
    $lockedFeedItem = null;
    foreach ($jsonFeed['items'] as $item) {
        if (str_ends_with((string) $item['url'], '/acik-besleme-yazisi')) {
            $openFeedItem = $item;
        }
        if (str_ends_with((string) $item['url'], '/kilitli-besleme-yazisi')) {
            $lockedFeedItem = $item;
        }
    }

    $assert(
        'feed_has_full_content_summary_image_tags',
        is_array($openFeedItem)
            && str_contains((string) ($openFeedItem['content_html'] ?? ''), 'Besleme gövdesi benzersiz metin')
            && ($openFeedItem['summary'] ?? '') === 'Kısa feed özeti'
            && str_contains((string) ($openFeedItem['image'] ?? ''), '/uploads/')
            && in_array('TestEtiket', $openFeedItem['tags'] ?? [], true),
    );
    $assert(
        'feed_protects_locked_post_body',
        is_array($lockedFeedItem)
            && !str_contains((string) ($lockedFeedItem['content_html'] ?? ''), 'GİZLİ_PAYWALL_GÖVDESİ_SIZMAMALI')
            && !str_contains((string) ($lockedFeedItem['content_text'] ?? ''), 'GİZLİ_PAYWALL_GÖVDESİ_SIZMAMALI'),
    );

    $singleRes = $app->handle(Request::create(HttpMethod::GET, '/tr/acik-besleme-yazisi', server: ['HTTP_HOST' => '127.0.0.1']));
    $assert(
        'single_head_uses_lang_scoped_feed_links',
        str_contains($singleRes->body, 'http://127.0.0.1/tr/feed.xml')
            && str_contains($singleRes->body, 'http://127.0.0.1/tr/feed.json'),
    );

    // 2. Public CSP frame-src & Newsletter form on frontend
    $csp = (string) $singleRes->header('Content-Security-Policy');
    $assert(
        'public_csp_allows_youtube_vimeo_and_self',
        str_contains($csp, "frame-src 'self'")
            && str_contains($csp, 'https://www.youtube.com')
            && str_contains($csp, 'https://www.youtube-nocookie.com')
            && str_contains($csp, 'https://player.vimeo.com'),
        $csp,
    );

    $homeRes = $app->handle(Request::create(HttpMethod::GET, '/tr', server: ['HTTP_HOST' => '127.0.0.1']));
    $assert(
        'newsletter_form_rendered_on_home_and_single',
        str_contains($homeRes->body, 'action="/newsletter/subscribe"')
            && str_contains($singleRes->body, 'action="/newsletter/subscribe"'),
    );

    // 3. Frozen module boundaries: paywall gate hides /_hb/unlock when frozen; ads hides sidebar when disabled
    $lockedRes = $app->handle(Request::create(HttpMethod::GET, '/tr/kilitli-besleme-yazisi', server: ['HTTP_HOST' => '127.0.0.1']));
    $assert(
        'frozen_paywall_keeps_post_locked_without_broken_unlock_form',
        $lockedRes->statusCode === 200
            && !str_contains($lockedRes->body, 'GİZLİ_PAYWALL_GÖVDESİ_SIZMAMALI')
            && !str_contains($lockedRes->body, 'action="/_hb/unlock"'),
    );

    // 4. Cache::purgeForPost() keeps unrelated same-lang single posts cached
    $secondId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'slug' => 'ikinci-yazimiz',
        'title' => 'İkinci Yazımız',
        'excerpt' => 'İkinci özet',
        'content' => 'İkinci yazı içeriği.',
        'content_format' => 'markdown',
    ], 1);

    $reqOne = Request::create(HttpMethod::GET, '/tr/acik-besleme-yazisi', headers: ['Accept' => 'text/html'], server: ['HTTP_HOST' => '127.0.0.1']);
    $reqTwo = Request::create(HttpMethod::GET, '/tr/ikinci-yazimiz', headers: ['Accept' => 'text/html'], server: ['HTTP_HOST' => '127.0.0.1']);
    $reqHome = Request::create(HttpMethod::GET, '/tr', headers: ['Accept' => 'text/html'], server: ['HTTP_HOST' => '127.0.0.1']);
    $app->handle($reqOne);
    $app->handle($reqTwo);
    $app->handle($reqHome);
    $assert(
        'cache_warmed_for_two_posts_and_home',
        $cache->servePage($reqOne) !== null && $cache->servePage($reqTwo) !== null && $cache->servePage($reqHome) !== null,
    );

    $posts->update($openId, ['title' => 'Açık Besleme Yazısı Güncel'], 1);
    $assert(
        'cache_purge_for_post_preserves_other_single_post',
        $cache->servePage($reqOne) === null
            && $cache->servePage($reqHome) === null
            && $cache->servePage($reqTwo) !== null,
    );

    // 5. Comment Referer open-redirect protection
    $timer = $app->make(CommentEngine::class)->createTimerToken(time() - 10);
    $commentRes = $app->handle(Request::create(
        HttpMethod::POST,
        '/comments',
        post: [
            'post_id' => (string) $openId,
            '_ts' => (string) $timer['ts'],
            '_ts_sig' => $timer['sig'],
            'author_name' => 'Test Okur',
            'author_email' => 'okur@example.com',
            'content' => 'Güvenli yönlendirme testi yorumu.',
        ],
        headers: ['Referer' => 'https://evil.example/phish'],
        server: ['HTTP_HOST' => '127.0.0.1', 'REMOTE_ADDR' => '10.10.0.5'],
    ));
    $loc = (string) ($commentRes->header('Location') ?? '');
    $assert('comment_blocks_external_referer_redirect', $commentRes->statusCode === 303 && !str_contains($loc, 'evil.example') && str_starts_with($loc, '/?'), $loc);

    // 6. 2FA throttle bypass fix, recovery UI, Step-up UI, /seo frozen cards & Maintenance admin bypass
    $secret = Totp::generateSecret(32);
    $codeNow = Totp::generateCode($secret, time());
    $security->enableUserTotp(1, $secret, $codeNow);
    $recoveryCodes = $security->generateTotpRecoveryCodes(1, 8);

    // Login step 1 (password ok -> 2FA pending)
    $loginGet = $app->handle(Request::create(HttpMethod::GET, '/yonetim-p1/login', server: ['HTTP_HOST' => '127.0.0.1']));
    $sid = $extractCookie($loginGet);
    $csrf = $extractCsrf($loginGet->body);
    $loginPost = $app->handle(Request::create(
        HttpMethod::POST,
        '/yonetim-p1/login',
        post: ['_csrf' => $csrf, 'identifier' => 'p1admin', 'password' => 'StrongPassphrase!2026'],
        cookies: ['hb_session' => $sid],
        server: ['HTTP_HOST' => '127.0.0.1', 'REMOTE_ADDR' => '10.20.30.40'],
    ));
    $sid = $extractCookie($loginPost) ?: $sid;
    $tfaGet = $app->handle(Request::create(HttpMethod::GET, '/yonetim-p1/2fa', cookies: ['hb_session' => $sid], server: ['HTTP_HOST' => '127.0.0.1']));
    $assert(
        'twofa_input_allows_recovery_codes',
        $tfaGet->statusCode === 200
            && !str_contains($tfaGet->body, 'pattern="[0-9]{6}"')
            && str_contains($tfaGet->body, 'maxlength="32"'),
    );
    $tfaCsrf = $extractCsrf($tfaGet->body);

    // 4 wrong attempts via 2FA, then re-POST valid password to /login, then 1 more wrong 2FA -> must hit 429!
    for ($i = 0; $i < 4; $i++) {
        $app->handle(Request::create(
            HttpMethod::POST,
            '/yonetim-p1/2fa',
            post: ['_csrf' => $tfaCsrf, 'code' => '999999'],
            cookies: ['hb_session' => $sid],
            server: ['HTTP_HOST' => '127.0.0.1', 'REMOTE_ADDR' => '10.20.30.40'],
        ));
    }
    $reLogin = $app->handle(Request::create(
        HttpMethod::POST,
        '/yonetim-p1/login',
        post: ['_csrf' => $tfaCsrf, 'identifier' => 'p1admin', 'password' => 'StrongPassphrase!2026'],
        cookies: ['hb_session' => $sid],
        server: ['HTTP_HOST' => '127.0.0.1', 'REMOTE_ADDR' => '10.20.30.40'],
    ));
    $sid = $extractCookie($reLogin) ?: $sid;
    $tfaAfterRelogin = $app->handle(Request::create(HttpMethod::GET, '/yonetim-p1/2fa', cookies: ['hb_session' => $sid], server: ['HTTP_HOST' => '127.0.0.1']));
    $tfaCsrf2 = $extractCsrf($tfaAfterRelogin->body);
    $fifthFail = $app->handle(Request::create(
        HttpMethod::POST,
        '/yonetim-p1/2fa',
        post: ['_csrf' => $tfaCsrf2, 'code' => '888888'],
        cookies: ['hb_session' => $sid],
        server: ['HTTP_HOST' => '127.0.0.1', 'REMOTE_ADDR' => '10.20.30.40'],
    ));
    $assert('twofa_throttle_survives_password_relogin_and_locks_at_5', $fifthFail->statusCode === 429, 'status=' . $fifthFail->statusCode);

    // Clear throttle from test IP, login cleanly using a recovery code
    $security->clearLoginThrottle('uid:1', '10.20.30.40');
    $security->clearLoginThrottle('p1admin', '10.20.30.40');
    $loginOk2 = $app->handle(Request::create(
        HttpMethod::POST,
        '/yonetim-p1/2fa',
        post: ['_csrf' => $tfaCsrf2, 'code' => $recoveryCodes[0]],
        cookies: ['hb_session' => $sid],
        server: ['HTTP_HOST' => '127.0.0.1', 'REMOTE_ADDR' => '10.20.30.40'],
    ));
    $sid = $extractCookie($loginOk2) ?: $sid;
    $assert('twofa_login_succeeds_with_recovery_code', $loginOk2->statusCode === 303);

    // /seo hides frozen OG & Speculation cards
    $seoAdmin = $app->handle(Request::create(HttpMethod::GET, '/yonetim-p1/seo', cookies: ['hb_session' => $sid], server: ['HTTP_HOST' => '127.0.0.1']));
    $assert(
        'admin_seo_hides_frozen_og_and_speculation_cards',
        $seoAdmin->statusCode === 200
            && !str_contains($seoAdmin->body, '/seo/og-preview.png')
            && !str_contains($seoAdmin->body, '/seo/og-settings')
            && !str_contains($seoAdmin->body, '/seo/speculation-settings'),
    );

    // Step-up UI banner appears when _stepup_at expired & POST /security/step-up unlocks it
    $auth->invalidateStepUp();
    $app->make(Core\Session::class)->start(Request::create(HttpMethod::GET, '/yonetim-p1/backups', cookies: ['hb_session' => $sid]));
    // Force expire _stepup_at directly in the session file
    $sessFile = $siteDir . '/storage/sessions/sess_' . $sid . '.json';
    $sessJson = json_decode((string) file_get_contents($sessFile), true);
    $sessJson['data']['_stepup_at'] = time() - 700;
    file_put_contents($sessFile, json_encode($sessJson));

    $backupsPage = $app->handle(Request::create(HttpMethod::GET, '/yonetim-p1/backups', cookies: ['hb_session' => $sid], server: ['HTTP_HOST' => '127.0.0.1']));
    $stepupCsrf = $extractCsrf($backupsPage->body);
    $assert('backups_renders_stepup_banner_when_expired', str_contains($backupsPage->body, '/yonetim-p1/security/step-up') && str_contains($backupsPage->body, 'name="stepup_credential"'));

    // Rate-limit on confirmStepUp()
    $adminUser = $auth->user();
    $stepupBlocked = false;
    for ($i = 0; $i < 6; $i++) {
        $auth->confirmStepUp($adminUser, 'wrong-secret', '10.30.0.1', $security);
    }
    $stepupLimit = $security->checkRateLimit('admin_stepup', 'u:1:10.30.0.1');
    $stepupBlocked = !$stepupLimit['allowed'];
    $assert('stepup_confirm_enforces_rate_limit', $stepupBlocked);

    // Valid step-up POST unlocks banner
    $stepupPost = $app->handle(Request::create(
        HttpMethod::POST,
        '/yonetim-p1/security/step-up',
        post: ['_csrf' => $stepupCsrf, 'return_to' => '/yonetim-p1/backups', 'stepup_credential' => 'StrongPassphrase!2026'],
        cookies: ['hb_session' => $sid],
        server: ['HTTP_HOST' => '127.0.0.1', 'REMOTE_ADDR' => '10.40.0.1'],
    ));
    $backupsUnlocked = $app->handle(Request::create(HttpMethod::GET, '/yonetim-p1/backups', cookies: ['hb_session' => $sid], server: ['HTTP_HOST' => '127.0.0.1']));
    $assert(
        'stepup_post_unlocks_and_hides_banner',
        $stepupPost->statusCode === 303
            && !str_contains($backupsUnlocked->body, 'name="stepup_credential"'),
    );

    // Maintenance mode admin bypass on public route
    $app->make(Core\MaintenanceMode::class)->setEnabled(true);
    $anonMaint = $app->handle(Request::create(HttpMethod::GET, '/tr', server: ['HTTP_HOST' => '127.0.0.1']));
    $adminMaint = $app->handle(Request::create(HttpMethod::GET, '/tr', cookies: ['hb_session' => $sid], server: ['HTTP_HOST' => '127.0.0.1']));
    $assert('maintenance_blocks_anon_and_allows_logged_in_admin', $anonMaint->statusCode === 503 && $adminMaint->statusCode === 200, "anon={$anonMaint->statusCode} admin={$adminMaint->statusCode}");
    $app->make(Core\MaintenanceMode::class)->setEnabled(false);

    // Disabled ads/newsletter hides sidebar ads and subscribe form
    $cfgOff = $rawConfig;
    $cfgOff['modules'] = ['ads' => false, 'newsletter' => false];
    Event::clear();
    $appOff = new App($siteDir, new Config($siteDir, $cfgOff, true), registerErrorHandlers: false);
    $appOff->boot();
    $db->insert('ad_slots', ['name' => 'Yan Reklam', 'position' => 'sidebar', 'device' => 'all', 'html_code' => '<div class="ad-secret">AD_LEAK</div>', 'is_active' => 1]);
    $cache->purgeAll();
    $offHome = $appOff->handle(Request::create(HttpMethod::GET, '/tr', server: ['HTTP_HOST' => '127.0.0.1']));
    $assert(
        'disabled_ads_and_newsletter_render_nothing_on_frontend',
        !str_contains($offHome->body, 'AD_LEAK') && !str_contains($offHome->body, 'action="/newsletter/subscribe"'),
    );
} finally {
    Event::clear();
    $rmDir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'security/phase1_stabilization',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
