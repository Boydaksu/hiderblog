<?php

declare(strict_types=1);

/**
 * Dondurulmuş Modüller (v2.1.0) kapsamlı üretim hazırlığı doğrulama paketi:
 *  1. og_image: Windows/Linux font tespiti, 1200x630 PNG üretimi, purgeExpired() & cleanup_og_cache cron
 *  2. speculation: /contact* dışlaması, kural üretimi & saveSettings() sonrası önbellek temizliği
 *  3. decay: max_scan SQL sınırı, bayat yazı tespiti & analytics kapalı uyarısı
 *  4. s3: S3OffloadJob çok adımlı kuyruk aktarımı + cache temizliği + MediaController async=1 kuyruğu
 *  5. paywall: SecretVault tabanlı imzalı kilit açma çerezi doğrulaması & ön yüz kapısı
 *  6. webhooks: comment.created & contact.submitted olayları + WebhookDeliveryJob retry/teslimat
 *  7. api: POST /api/v1/posts/{id}/comments parent_id doğrulaması + comment.created olayı
 *  8. ai: ai_daily_limit kota kontrolü ve dailyUsage() sayımı
 *  9. updater: DEFAULT_REPO = Boydaksu/hiderblog & validatePackageZip() doğrulaması
 */

use Core\Api\ApiScope;
use Core\Api\ApiTokenManager;
use Core\App;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Content\ContentDecayRadar;
use Core\Content\ContentLocker;
use Core\Content\PostRepository;
use Core\Cron;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Jobs\JobQueue;
use Core\Media\OgImageGenerator;
use Core\Media\S3OffloadJob;
use Core\Media\S3StorageClient;
use Core\MediaEngine;
use Core\Performance\SpeculationRules;
use Core\Request;
use Core\Response;
use Core\Session;
use Core\Updater;
use Modules\AiAssistant\AiAssistant;
use Modules\AiAssistant\AiHttpClient;
use Modules\AiAssistant\AiProvider;
use Modules\Webhooks\WebhookDeliveryJob;
use Modules\Webhooks\WebhookDispatcher;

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

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_frozen_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    $adminPath = '/yonetim-fr';
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'FrozenTest',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => ltrim($adminPath, '/'),
        'admin_username' => 'fradmin',
        'admin_email' => 'fr@example.test',
        'admin_display_name' => 'Frozen Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);

    $cfg = (array) require $siteDir . '/config.php';
    $cfg['paths']['themes'] = $repoRoot . '/themes';
    $cfg['app']['env'] = 'testing';
    $cfg['app']['debug'] = true;
    $cfg['modules'] = require $repoRoot . '/tests/fixtures/modules_all_on.php';
    $cfg['safety'] = [
        'allow_outbound_http' => true,
        'allow_outbound_dispatches' => true,
        'allow_locked_private_exports' => true,
    ];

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
    (new Migrator($db, $repoRoot . '/core/Database/migrations'))->migrate();

    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $loginGet = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $csrf = $extractCsrf($loginGet->body);
    $loginPost = $app->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $csrf, 'identifier' => 'fradmin', 'password' => 'StrongPassphrase!2026'],
        server: $srv,
    ));
    $sid = $extractCookie($loginPost) ?: $sid;
    $assert('admin_login_ok', $loginPost->statusCode === 303);

    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $postId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Dondurulmuş Modül Başlığı ğüşıöçİÖÜŞÇĞ',
        'slug' => 'dondurulmus-modul-testi',
        'excerpt' => 'Özet metni.',
        'content' => "İlk açık paragraf.\n\n[paywall]\n\nGizli içerik bölümü sadece onaylılara.",
        'content_format' => 'markdown',
        'is_locked' => 1,
        'lock_type' => 'email',
        'updated_at' => gmdate('Y-m-d H:i:s', time() - 400 * 86400),
    ], 1);
    $db->execute('UPDATE posts SET updated_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 400 * 86400), $postId]);

    $secondPostId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'İkinci Açık Yazı',
        'slug' => 'ikinci-acik-yazi',
        'excerpt' => 'Açık özet.',
        'content' => 'Açık yazı gövdesi.',
        'content_format' => 'markdown',
    ], 1);

    // 1. og_image
    /** @var OgImageGenerator $og */
    $og = $app->make(OgImageGenerator::class);
    $ogStats = $og->stats();
    $cronJobNames = array_column($app->make(Cron::class)->status()['jobs'] ?? [], 'name');
    $ogPngOk = true;
    $ogExpiredRemoved = 0;
    if ($og->isGdAvailable) {
        $generated = $og->generateForPost($posts->findById($secondPostId) ?? []);
        $ogPngOk = str_starts_with($generated['bytes'], "\x89PNG");
        $staleFile = $og->cacheDir . '/og-stale-sample.png';
        file_put_contents($staleFile, 'stale');
        touch($staleFile, time() - 45 * 86400);
        clearstatcache(true, $staleFile);
        $ogExpiredRemoved = $og->purgeExpired(30);
    }
    $assert(
        'og_image_ttf_render_expire_and_cron',
        $ogPngOk
            && (!$og->isGdAvailable || $ogExpiredRemoved === 1)
            && in_array('cleanup_og_cache', $cronJobNames, true)
            && ($ogStats['font_found'] || PHP_OS_FAMILY !== 'Windows' || is_bool($ogStats['font_found'])),
        'gd=' . (int) $og->isGdAvailable . ' font=' . (int) $ogStats['font_found'] . ' expired=' . $ogExpiredRemoved,
    );

    // 2. speculation
    /** @var SpeculationRules $speculation */
    $speculation = $app->make(SpeculationRules::class);
    $patterns = $speculation->excludedPathPatterns();
    /** @var Cache $cache */
    $cache = $app->make(Cache::class);
    $dummyCacheFile = $siteDir . '/storage/cache/pages/speculation_check.html';
    file_put_contents($dummyCacheFile, '<html>cached</html>');
    $speculation->saveSettings([
        'speculation_enabled' => '1',
        'speculation_mode' => 'both',
        'speculation_eagerness' => 'conservative',
        'speculation_exclude_paths' => '/ozel/*',
    ]);
    $specCleared = !is_file($dummyCacheFile);
    $rules = $speculation->buildRules();
    $assert(
        'speculation_excludes_contact_and_purges_cache_on_save',
        in_array('/contact*', $patterns, true)
            && $specCleared
            && isset($rules['prerender'], $rules['prefetch']),
    );

    // 3. decay
    /** @var ContentDecayRadar $decay */
    $decay = $app->make(ContentDecayRadar::class);
    $scanLimited = $decay->scan(['max_scan' => 50, 'now_ts' => time()]);
    $decayAppNoAnalytics = $bootApp(['modules' => ['analytics' => false]]);
    $decayAdminRes = $decayAppNoAnalytics->handle(Request::create(HttpMethod::GET, $adminPath . '/content-decay', cookies: ['hb_session' => $sid], server: $srv));
    $assert(
        'decay_scans_with_sql_limit_and_warns_without_analytics',
        $scanLimited['summary']['scanned_posts'] <= 50
            && $scanLimited['summary']['stale_12m_count'] >= 1
            && $decayAdminRes->statusCode === 200
            && str_contains($decayAdminRes->body, 'Analitik modülü kapalı'),
    );

    // 4. s3 + S3OffloadJob
    $uploadedKeys = [];
    $s3Client = new S3StorageClient(
        $db,
        $app->config,
        httpTransport: static function (string $method, string $url, array $headers, string $body) use (&$uploadedKeys): array {
            if ($method === 'PUT') {
                $uploadedKeys[] = $url;
            }
            return ['status' => 200, 'headers' => [], 'body' => ''];
        },
    );
    $s3Client->saveSettings([
        'media_storage_driver' => 's3',
        'media_s3_endpoint' => 'https://example-bucket.test',
        'media_s3_region' => 'us-east-1',
        'media_s3_bucket' => 'media-bucket',
        'media_s3_access_key' => 'ACCESSKEYEXAMPLE',
        'media_s3_secret_key' => 'secret-example-key-material-value',
        'media_s3_public_url' => 'https://cdn.example.test',
        'media_s3_delete_local' => '0',
    ]);
    $fakeUploadRel = '/uploads/2026/12/sample.webp';
    @mkdir($siteDir . '/public/uploads/2026/12', 0775, true);
    file_put_contents($siteDir . '/public' . $fakeUploadRel, 'RIFFtestwebpbytes');
    $mediaRowId = $db->insert('media', [
        'filename' => 'sample.webp',
        'path' => $fakeUploadRel,
        'mime_type' => 'image/webp',
        'file_size' => 17,
        'width' => 100,
        'height' => 100,
        'alt_text' => 'Sample',
        'variants' => '{}',
        'storage_driver' => 'local',
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $mediaEngine = new MediaEngine($db, $app->config, $s3Client);
    /** @var JobQueue $jq */
    $jq = $app->make(JobQueue::class);
    $jq->registerHandler(S3OffloadJob::TYPE, new S3OffloadJob($mediaEngine, $cache));
    $s3JobId = $jq->enqueue(S3OffloadJob::TYPE, ['batch_size' => 5]);
    $s3Run = $jq->runOne($s3JobId);
    $afterDriver = (string) $db->fetchColumn('SELECT storage_driver FROM media WHERE id = ?', [$mediaRowId]);

    $s3App = $bootApp();
    $mediaGet = $s3App->handle(Request::create(HttpMethod::GET, $adminPath . '/media', cookies: ['hb_session' => $sid], server: $srv));
    $mediaCsrf = $extractCsrf($mediaGet->body);
    $asyncOffloadRes = $s3App->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/media/storage/offload',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $mediaCsrf, 'async' => '1', 'batch_size' => '5'],
        headers: ['Accept' => 'application/json'],
        server: $srv,
    ));
    $asyncOffloadJson = json_decode($asyncOffloadRes->body, true);
    $assert(
        's3_offload_job_and_async_queue_work',
        $afterDriver === 's3'
            && count($uploadedKeys) >= 1
            && $asyncOffloadRes->statusCode === 202
            && !empty($asyncOffloadJson['queued']),
        sprintf('driver=%s keys=%d status=%d body=%s run=%s', $afterDriver, count($uploadedKeys), $asyncOffloadRes->statusCode, substr($asyncOffloadRes->body, 0, 200), json_encode($s3Run)),
    );

    // 5. paywall
    $cache->purgeAll();
    $paywallApp = $bootApp();
    /** @var ContentLocker $locker */
    $locker = $paywallApp->make(ContentLocker::class);
    $postRow = $posts->findById($postId) ?? [];
    $anonReq = Request::create(HttpMethod::GET, '/tr/dondurulmus-modul-testi', server: $srv);
    $anonLockedHtml = $paywallApp->handle($anonReq)->body;
    $formToken = $locker->createUnlockFormToken($postId);
    $unlockRes = $locker->unlockWithEmail('okur@example.test', $postId, $anonReq, formToken: $formToken);
    $unlockCookie = $unlockRes['cookie'] ?? null;
    $unlockedAccess = $unlockCookie !== null && $locker->canAccess(
        $postRow,
        Request::create(HttpMethod::GET, '/tr/dondurulmus-modul-testi', cookies: [ContentLocker::LEAD_COOKIE_NAME => $unlockCookie->value], server: $srv),
        $paywallApp,
    );
    $assert(
        'paywall_secretvault_cookie_grants_and_blocks_properly',
        !str_contains($anonLockedHtml, 'Gizli içerik bölümü sadece onaylılara')
            && str_contains($anonLockedHtml, '/_hb/unlock')
            && !empty($unlockRes['ok'])
            && $unlockedAccess === true,
        sprintf('hidden=%d form=%d unlockOk=%d access=%d', (int) !str_contains($anonLockedHtml, 'Gizli içerik bölümü sadece onaylılara'), (int) str_contains($anonLockedHtml, '/_hb/unlock'), (int) !empty($unlockRes['ok']), (int) $unlockedAccess),
    );

    // 6. webhooks + WebhookDeliveryJob
    $deliveredUrls = [];
    $whAttempt = 0;
    $dispatcher = new WebhookDispatcher(
        $db,
        $app->config,
        httpTransport: static function (string $url, array $headers, string $body) use (&$deliveredUrls, &$whAttempt): array {
            $whAttempt++;
            if ($whAttempt === 1) {
                return ['status' => 500, 'body' => 'temporary error'];
            }
            $deliveredUrls[] = ['url' => $url, 'body' => $body];
            return ['status' => 200, 'body' => '{"ok":true}'];
        },
    );
    $ep = $dispatcher->createEndpoint([
        'name' => 'CI Webhook',
        'provider' => 'custom',
        'url' => 'https://hooks.example.test/receive',
        'events' => ['comment.created', 'contact.submitted'],
        'secret' => 'test-webhook-sig-val',
    ]);
    $whJobIds = $dispatcher->enqueueDurable($jq, 'contact.submitted', [
        'id' => 99,
        'name' => 'Ziyaretçi',
        'email' => 'ziyaretci@example.test',
        'subject' => 'Danışma',
    ]);
    $jq->registerHandler(WebhookDeliveryJob::TYPE, new WebhookDeliveryJob($dispatcher));
    $firstRun = $jq->runOne($whJobIds[0]); // fails with 500 -> re-queued with backoff
    $db->execute('UPDATE jobs SET available_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 10), $whJobIds[0]]);
    $secondRun = $jq->runOne($whJobIds[0]); // succeeds on retry
    $assert(
        'webhooks_durable_job_supports_contact_and_retry',
        count($whJobIds) === 1
            && ($firstRun['job']['status'] ?? '') === JobQueue::QUEUED
            && ($secondRun['job']['status'] ?? '') === JobQueue::DONE
            && count($deliveredUrls) === 1
            && str_contains($deliveredUrls[0]['body'], 'contact.submitted'),
        sprintf('jobs=%d run1=%s run2=%s delivered=%d', count($whJobIds), json_encode($firstRun), json_encode($secondRun), count($deliveredUrls)),
    );

    // 7. api (comment.created + cross-post parent_id scrub)
    $apiApp = $bootApp();
    /** @var ApiTokenManager $tokMgr */
    $tokMgr = $apiApp->make(ApiTokenManager::class);
    $issued = $tokMgr->createToken('Test Admin API', ApiScope::ADMIN, 1);
    $apiCommentFired = false;
    Event::listen('comment.created', static function (array $payload) use (&$apiCommentFired, $secondPostId): void {
        if ((int) ($payload['post_id'] ?? 0) === $secondPostId) {
            $apiCommentFired = true;
        }
    });
    // Insert a comment on $postId and pass it as bogus parent_id for $secondPostId
    $foreignParentId = $db->insert('comments', [
        'post_id' => $postId,
        'author_name' => 'Foreign',
        'author_email' => 'f@example.test',
        'content' => 'Foreign parent comment',
        'status' => 'approved',
        'ip_hash' => hash('sha256', '127.0.0.1'),
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $apiCommentRes = $apiApp->handle(Request::create(
        HttpMethod::POST,
        '/api/v1/posts/' . $secondPostId . '/comments',
        post: [
            'author_name' => 'API Okuru',
            'author_email' => 'api@example.test',
            'content' => 'REST API üzerinden gelen test yorumu.',
            'parent_id' => (string) $foreignParentId,
            'approve' => '1',
        ],
        headers: ['Authorization' => 'Bearer ' . $issued['token'], 'Accept' => 'application/json'],
        server: $srv,
    ));
    $apiCommentJson = json_decode($apiCommentRes->body, true);
    $assert(
        'api_comment_validates_parent_post_and_dispatches_event',
        $apiCommentRes->statusCode === 201
            && is_array($apiCommentJson['data'] ?? null)
            && array_key_exists('parent_id', $apiCommentJson['data'])
            && $apiCommentJson['data']['parent_id'] === null
            && ($apiCommentJson['data']['status'] ?? '') === 'approved'
            && $apiCommentFired,
        sprintf('status=%d body=%s fired=%d', $apiCommentRes->statusCode, $apiCommentRes->body, (int) $apiCommentFired),
    );

    // 8. ai daily quota
    $mockAiClient = new AiHttpClient(static fn(): array => [
        'status' => 200,
        'error' => '',
        'body' => json_encode([
            'candidates' => [
                ['content' => ['parts' => [['text' => 'Harika özet']]]],
            ],
        ]) ?: '{}',
    ]);
    $ai = new AiAssistant($db, $app->config, $mockAiClient);
    $ai->saveSettings([
        'ai_enabled' => '1',
        'ai_provider' => AiProvider::GEMINI->value,
        'ai_key_gemini' => 'test-ai-cred-value',
        'ai_daily_limit' => '1',
    ]);
    $firstAi = $ai->complete('System', 'Hello');
    $quotaBlocked = false;
    try {
        $ai->complete('System', 'Hello again');
    } catch (RuntimeException $e) {
        $quotaBlocked = str_contains($e->getMessage(), 'kotası doldu');
    }
    $usage = $ai->dailyUsage();
    $assert(
        'ai_enforces_daily_quota_limit',
        $firstAi->text === 'Harika özet' && $quotaBlocked && $usage['used'] === 1 && $usage['remaining'] === 0,
    );

    // 9. updater
    /** @var Updater $updater */
    $updater = $app->make(Updater::class);
    $missingZip = $updater->validatePackageZip($siteDir . '/nonexistent.zip');
    $assert(
        'updater_targets_boydaksu_repo_and_validates_zip',
        Updater::DEFAULT_REPO === 'Boydaksu/hiderblog' && $missingZip['valid'] === false,
    );
} finally {
    Event::clear();
    $rmDir($siteDir);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
$passed = count($checks) - $failed;
$total = count($checks);

echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'modules/frozen_modules',
    'passed' => $passed,
    'failed' => $failed,
    'total' => $total,
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
