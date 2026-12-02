<?php

declare(strict_types=1);

/**
 * v2.3.0 Gelir Optimizasyonu, Editoryal Takvim ve Haftalık E-Bülten Özeti doğrulama paketi:
 *  1. Migration 0010 (`editorial_note` sütunu)
 *  2. Ads: `ads_excluded_slugs` içerik + sidebar gizleme & `ads_head_code` enjeksiyonu
 *  3. Affiliate: 2000 karakter URL, yasal bilgilendirme kutusu, CSV export & kırık hedef URL taraması
 *  4. Editoryal Takvim: `/calendar` görünümü, tek tıkla inceleme onayı & dahili not izolasyonu
 *  5. Haftalık Bülten Özeti: `buildWeeklyDigest`, `enqueueWeeklyDigest` mükerrer koruma & cron kaydı
 */

use Core\App;
use Core\Cache;
use Core\Config;
use Core\Content\PostRepository;
use Core\Cron;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Response;
use Modules\Ads\AdManager;
use Modules\Affiliate\AffiliateManager;
use Modules\Newsletter\NewsletterManager;
use Modules\Newsletter\SubscriberStatus;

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

$extractCookie = static function (Response $res, string $name = 'hb_session'): string {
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

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_v23_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    $adminPath = '/yonetim-v23';
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'V23Test',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => ltrim($adminPath, '/'),
        'admin_username' => 'v23admin',
        'admin_email' => 'v23@example.test',
        'admin_display_name' => 'V23 Admin',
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

    $assert(
        'migration_0010_adds_editorial_note',
        $migrator->columnExists('posts', 'editorial_note'),
    );

    // -----------------------------------------------------------------------
    // 2. Ads exclusions + ads_head_code
    // -----------------------------------------------------------------------
    /** @var AdManager $ads */
    $ads = $app->make(AdManager::class);
    $ads->create([
        'name' => 'İçerik İçi Banner',
        'position' => 'after_paragraph',
        'paragraph_index' => 1,
        'device' => 'all',
        'html_code' => '<div class="ad-unit">TEST_INCONTENT_AD</div>',
        'is_active' => 1,
    ]);
    $ads->create([
        'name' => 'Kenar Banner',
        'position' => 'sidebar',
        'device' => 'all',
        'html_code' => '<div class="ad-unit">TEST_SIDEBAR_AD</div>',
        'is_active' => 1,
    ]);
    $ads->saveSettings([
        'ads_enabled' => '1',
        'ads_label' => 'Reklam',
        'ads_delivery_mode' => AdManager::DELIVERY_RESPONSIVE,
        'ads_excluded_slugs' => 'reklamsiz-yazi',
        'ads_head_code' => '<meta name="google-adsense-account" content="ca-pub-0000000000000000">',
    ]);

    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Reklamsız Sponsorlu Yazı',
        'slug' => 'reklamsiz-yazi',
        'excerpt' => 'Sponsorlu içerik özeti.',
        'content' => "Birinci paragraf metni.\n\nİkinci paragraf metni.",
        'content_format' => 'markdown',
    ], 1);
    $normalPostId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Normal Reklamlı Yazı',
        'slug' => 'normal-yazi',
        'excerpt' => 'Normal yazı özeti.',
        'content' => "Birinci paragraf metni.\n\nİkinci paragraf [Partner](/go/uzun-partner) bağlantısı içerir.",
        'content_format' => 'markdown',
    ], 1);

    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $adsApp = $bootApp();
    $resExcluded = $adsApp->handle(Request::create(HttpMethod::GET, '/tr/reklamsiz-yazi', server: $srv));
    $resNormal = $adsApp->handle(Request::create(HttpMethod::GET, '/tr/normal-yazi', server: $srv));

    $assert(
        'ads_exclusions_and_head_code_work',
        $resExcluded->statusCode === 200
            && !str_contains($resExcluded->body, 'TEST_INCONTENT_AD')
            && !str_contains($resExcluded->body, 'TEST_SIDEBAR_AD')
            && str_contains($resExcluded->body, 'ca-pub-0000000000000000')
            && $resNormal->statusCode === 200
            && str_contains($resNormal->body, 'TEST_INCONTENT_AD')
            && str_contains($resNormal->body, 'TEST_SIDEBAR_AD'),
        sprintf('excl_in=%d excl_sb=%d norm_in=%d', (int) str_contains($resExcluded->body, 'TEST_INCONTENT_AD'), (int) str_contains($resExcluded->body, 'TEST_SIDEBAR_AD'), (int) str_contains($resNormal->body, 'TEST_INCONTENT_AD')),
    );

    // -----------------------------------------------------------------------
    // 3. Affiliate: 2000-char URL, disclosure box, CSV export, health check
    // -----------------------------------------------------------------------
    /** @var AffiliateManager $affiliate */
    $affiliate = $adsApp->make(AffiliateManager::class);
    $longUrl = 'https://partner.example.test/checkout?' . str_repeat('param=value&', 65) . 'ref=hider';
    $affiliate->create('uzun-partner', $longUrl);
    $affiliate->create('kirik-partner', 'https://broken.example.test/offer');
    $affiliate->saveSettings([
        'affiliate_enabled' => '1',
        'affiliate_disclosure_enabled' => '1',
        'affiliate_disclosure_text' => 'Bu yazıdaki ortaklık linklerinden komisyon kazanılabilir.',
    ]);

    /** @var Cache $cache */
    $cache = $adsApp->make(Cache::class);
    $cache->purgeAll();
    $affApp = $bootApp();
    $affPostRes = $affApp->handle(Request::create(HttpMethod::GET, '/tr/normal-yazi', server: $srv));

    $healthReport = $affiliate->checkTargetsHealth(10, static function (string $url): array {
        return str_contains($url, 'broken.example.test')
            ? ['status' => 404, 'error' => '']
            : ['status' => 200, 'error' => ''];
    });

    // Admin login for CSV export & calendar tests
    $loginGet = $affApp->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $csrf = $extractCsrf($loginGet->body);
    $loginPost = $affApp->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $csrf, 'identifier' => 'v23admin', 'password' => 'StrongPassphrase!2026'],
        server: $srv,
    ));
    $sid = $extractCookie($loginPost) ?: $sid;
    $csvRes = $affApp->handle(Request::create(HttpMethod::GET, $adminPath . '/affiliate/export', cookies: ['hb_session' => $sid], server: $srv));

    $assert(
        'affiliate_long_url_disclosure_csv_and_health_check',
        strlen($longUrl) > 700
            && str_contains($affPostRes->body, 'class="hb-affiliate-disclosure"')
            && str_contains($affPostRes->body, 'komisyon kazanılabilir')
            && $csvRes->statusCode === 200
            && str_contains((string) $csvRes->header('Content-Type'), 'text/csv')
            && str_contains($csvRes->body, 'uzun-partner')
            && $healthReport['ok'] === true
            && $healthReport['checked'] === 2
            && $healthReport['healthy'] === 1
            && count($healthReport['broken']) === 1
            && ($healthReport['broken'][0]['status'] ?? 0) === 404,
        sprintf('len=%d discl=%d csv=%d broken=%d', strlen($longUrl), (int) str_contains($affPostRes->body, 'hb-affiliate-disclosure'), $csvRes->statusCode, count($healthReport['broken'])),
    );

    // -----------------------------------------------------------------------
    // 4. Editorial Calendar + One-Click Approval + Internal Editorial Note
    // -----------------------------------------------------------------------
    $pendingId = $posts->create([
        'type' => 'post',
        'status' => 'pending_review',
        'lang' => 'tr',
        'title' => 'İnceleme Bekleyen Yazı',
        'slug' => 'inceleme-bekleyen-yazi',
        'excerpt' => 'Taslak özeti.',
        'content' => 'İnceleme gövdesi metni.',
        'content_format' => 'markdown',
        'editorial_note' => 'DAHİLİ_EDİTORYAL_NOT_SIZMAMALI',
    ], 1);

    $calGet = $affApp->handle(Request::create(HttpMethod::GET, $adminPath . '/calendar', cookies: ['hb_session' => $sid], server: $srv));
    $calCsrf = $extractCsrf($calGet->body);
    $calApprove = $affApp->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/calendar/posts/' . $pendingId . '/status',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $calCsrf, 'status' => 'published'],
        server: $srv,
    ));
    $approvedRow = $posts->findById($pendingId);
    $publicApproved = $affApp->handle(Request::create(HttpMethod::GET, '/tr/inceleme-bekleyen-yazi', server: $srv));

    $assert(
        'editorial_calendar_listing_and_one_click_approval',
        $calGet->statusCode === 200
            && str_contains($calGet->body, 'DAHİLİ_EDİTORYAL_NOT_SIZMAMALI')
            && $calApprove->statusCode === 303
            && ($approvedRow['status'] ?? '') === 'published'
            && $publicApproved->statusCode === 200
            && !str_contains($publicApproved->body, 'DAHİLİ_EDİTORYAL_NOT_SIZMAMALI'),
        sprintf('cal=%d approve=%d status=%s pub=%d', $calGet->statusCode, $calApprove->statusCode, (string) ($approvedRow['status'] ?? ''), $publicApproved->statusCode),
    );

    // -----------------------------------------------------------------------
    // 5. Weekly Newsletter Digest & Cron registration
    // -----------------------------------------------------------------------
    $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Bülten Dışı Kilitli Yazı',
        'slug' => 'bulten-disi-kilitli',
        'excerpt' => 'Bu özet bültene girmemeli.',
        'content' => 'Kilitli içerik.',
        'content_format' => 'markdown',
        'is_locked' => 1,
        'lock_type' => 'email',
    ], 1);

    /** @var NewsletterManager $nl */
    $nl = $affApp->make(NewsletterManager::class);
    $nl->addSubscriberAdmin('okur@example.test', SubscriberStatus::ACTIVE);
    $nl->saveSettings([
        'nl_enabled' => '1',
        'nl_digest_enabled' => '1',
        'nl_digest_days' => '7',
        'nl_digest_subject' => 'Haftalık HiderBlog Özeti',
    ]);

    $nowTs = time() + 5;
    $firstDigest = $nl->enqueueWeeklyDigest($nowTs, false);
    $secondDigest = $nl->enqueueWeeklyDigest($nowTs + 120, false);
    $queuedRow = $db->fetchAll('SELECT subject, body FROM mail_queue ORDER BY id DESC LIMIT 1')[0] ?? [];

    /** @var Cron $cron */
    $cron = $affApp->make(Cron::class);
    $cronStatus = $cron->status();
    $cronJobNames = array_column((array) ($cronStatus['jobs'] ?? []), 'name');

    $assert(
        'newsletter_weekly_digest_and_cron_job',
        ($firstDigest['queued'] ?? 0) === 1
            && ($firstDigest['posts_count'] ?? 0) >= 2
            && ($secondDigest['skipped'] ?? '') === 'not_due'
            && ($secondDigest['queued'] ?? -1) === 0
            && str_contains((string) ($queuedRow['subject'] ?? ''), 'Haftalık HiderBlog Özeti')
            && str_contains((string) ($queuedRow['body'] ?? ''), 'Normal Reklamlı Yazı')
            && !str_contains((string) ($queuedRow['body'] ?? ''), 'Bülten Dışı Kilitli Yazı')
            && in_array('weekly_newsletter_digest', $cronJobNames, true),
        sprintf('q1=%d skip2=%s cron=%d', (int) ($firstDigest['queued'] ?? 0), (string) ($secondDigest['skipped'] ?? ''), (int) in_array('weekly_newsletter_digest', $cronJobNames, true)),
    );
} finally {
    $rmDir($siteDir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'core/v2_3_growth_editorial',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
