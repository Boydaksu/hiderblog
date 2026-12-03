<?php

declare(strict_types=1);

/**
 * Faz 4 (v2.0.0) Yeni Modüller, Plugin SDK v1, Operasyonel Dayanıklılık,
 * SeoEngine Refactoring ve CI/CD doğrulama testleri:
 *  1. Migration 0009 (contact_messages, post_reactions)
 *  2. Contact modülü (:::contact-form render, honeypot reddi, imzalı submit, admin /contact)
 *  3. Reactions modülü (.reaction-bar, .reading-progress, inline script yasağı, /_hb/react tekilleştirme)
 *  4. Plugin SDK v1 (boot sırası: cron.register + ön yüz rota, UI dry-run rollback, runtime hook izolasyonu, genişletilmiş hooklar)
 *  5. Operasyon & Yedekleme (.hbenc şifreli yedek, pruneOldBackups, streaming Response::file, scheduled_backup cron, log redaction/rotasyon, /logs)
 *  6. SeoEngine modüler delegasyon (JsonLdBuilder + SitemapGenerator + seo.sitemap_entries)
 */

use Core\App;
use Core\BackupManager;
use Core\Config;
use Core\Content\PostRepository;
use Core\Cron;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\PluginManager;
use Core\Request;
use Core\Response;
use Core\SeoEngine;
use Modules\Contact\ContactManager;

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

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_phase4_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    $adminPath = '/yonetim-p4';
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Faz4Test',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => ltrim($adminPath, '/'),
        'admin_username' => 'p4admin',
        'admin_email' => 'p4@example.test',
        'admin_display_name' => 'Faz 4 Admin',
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

    // 1. Migration 0009
    $assert(
        'migration_0009_tables_exist',
        $db->tableExists('contact_messages') && $db->tableExists('post_reactions'),
    );

    $srv = ['HTTP_HOST' => '127.0.0.1'];

    // Login as admin
    $loginGet = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $csrf = $extractCsrf($loginGet->body);
    $loginPost = $app->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $csrf, 'identifier' => 'p4admin', 'password' => 'StrongPassphrase!2026'],
        server: $srv,
    ));
    $sid = $extractCookie($loginPost) ?: $sid;
    $assert('admin_login_ok', $loginPost->statusCode === 303);

    // Create sample page with :::contact-form and sample post for reactions/SEO
    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $contactPageId = $posts->create([
        'type' => 'page',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'İletişim',
        'slug' => 'iletisim',
        'content' => "Bize ulaşın.\n\n:::contact-form",
        'content_format' => 'markdown',
    ], 1);
    $articleId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Faz 4 Reaksiyon Yazısı',
        'slug' => 'faz4-reaksiyon',
        'excerpt' => 'Kısa özet',
        'content' => "## Bölüm 1\n\nİçerik gövdesi.",
        'content_format' => 'markdown',
        'schema_type' => 'HowTo',
    ], 1);

    // 2. Contact module
    $contactPageRes = $app->handle(Request::create(HttpMethod::GET, '/tr/iletisim', server: $srv));
    $assert(
        'contact_form_rendered_in_page',
        $contactPageRes->statusCode === 200
            && str_contains($contactPageRes->body, 'action="/contact/submit"')
            && str_contains($contactPageRes->body, 'name="_sig"'),
    );

    /** @var ContactManager $contactMgr */
    $contactMgr = $app->make(ContactManager::class);
    $pastTs = time() - 10;
    $sig = $contactMgr->signTimestamp($pastTs);

    $honeypotRes = $app->handle(Request::create(
        HttpMethod::POST,
        '/contact/submit',
        post: [
            '_ts' => (string) $pastTs,
            '_sig' => $sig,
            'name' => 'Bot Kullanıcısı',
            'email' => 'bot@example.test',
            'subject' => 'Spam',
            'message' => 'Honeypot test mesajı.',
            'website_url' => 'https://spam.invalid',
        ],
        headers: ['Accept' => 'application/json'],
        server: $srv + ['REMOTE_ADDR' => '203.0.113.10'],
    ));
    $assert('contact_honeypot_rejected', $honeypotRes->statusCode === 422);

    $validContactRes = $app->handle(Request::create(
        HttpMethod::POST,
        '/contact/submit',
        post: [
            '_ts' => (string) $pastTs,
            '_sig' => $sig,
            'name' => 'Ahmet Yılmaz',
            'email' => 'ahmet@example.test',
            'subject' => 'Merhaba',
            'message' => 'HiderBlog v2.0 iletişim testi başarılı görünüyor.',
            'page_url' => '/tr/iletisim',
            'lang' => 'tr',
        ],
        headers: ['Accept' => 'application/json'],
        server: $srv + ['REMOTE_ADDR' => '203.0.113.11'],
    ));
    $validContactJson = json_decode($validContactRes->body, true);
    $contactId = (int) ($validContactJson['id'] ?? 0);
    $assert(
        'contact_valid_submission_persisted',
        $validContactRes->statusCode === 201 && !empty($validContactJson['ok']) && $contactId > 0,
    );

    $adminContactGet = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/contact', cookies: ['hb_session' => $sid], server: $srv));
    $contactCsrf = $extractCsrf($adminContactGet->body);
    $assert(
        'admin_contact_inbox_lists_message',
        $adminContactGet->statusCode === 200 && str_contains($adminContactGet->body, 'Ahmet Yılmaz'),
    );

    $app->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/contact/' . $contactId . '/status',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $contactCsrf, 'status' => 'replied'],
        server: $srv,
    ));
    $updatedStatus = (string) $db->fetchColumn('SELECT status FROM contact_messages WHERE id = ?', [$contactId]);
    $app->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/contact/' . $contactId . '/delete',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $contactCsrf],
        server: $srv,
    ));
    $afterDeleteCnt = (int) $db->fetchColumn('SELECT COUNT(*) FROM contact_messages WHERE id = ?', [$contactId]);
    $assert('admin_contact_status_and_delete_work', $updatedStatus === 'replied' && $afterDeleteCnt === 0);

    // 3. Reactions module & theme integration
    $singleRes = $app->handle(Request::create(HttpMethod::GET, '/tr/faz4-reaksiyon', server: $srv));
    $hasDisallowedInlineScript = preg_match('#<script(?![^>]*(application/ld\+json|data-post-id|data-theme-init|src=))[^>]*>#', $singleRes->body) === 1;
    $assert(
        'reactions_and_progress_rendered_without_inline_js',
        $singleRes->statusCode === 200
            && str_contains($singleRes->body, 'class="reading-progress"')
            && str_contains($singleRes->body, 'class="reaction-bar"')
            && str_contains($singleRes->body, 'data-copy-url=')
            && !$hasDisallowedInlineScript,
    );

    $react1 = $app->handle(Request::create(
        HttpMethod::POST,
        '/_hb/react',
        post: ['post_id' => (string) $articleId, 'reaction' => 'clap'],
        headers: ['Accept' => 'application/json'],
        server: $srv + ['REMOTE_ADDR' => '198.51.100.42'],
    ));
    $react1Json = json_decode($react1->body, true);
    $react2 = $app->handle(Request::create(
        HttpMethod::POST,
        '/_hb/react',
        post: ['post_id' => (string) $articleId, 'reaction' => 'clap'],
        headers: ['Accept' => 'application/json'],
        server: $srv + ['REMOTE_ADDR' => '198.51.100.42'],
    ));
    $react2Json = json_decode($react2->body, true);
    $assert(
        'reactions_increment_and_deduplicate',
        $react1->statusCode === 200
            && (int) ($react1Json['counts']['clap'] ?? 0) === 1
            && ($react1Json['duplicate'] ?? true) === false
            && (int) ($react2Json['counts']['clap'] ?? 0) === 1
            && ($react2Json['duplicate'] ?? false) === true,
    );

    // 4. Plugin SDK v1
    // 4a. Create a working SDK test plugin that registers cron.register, frontend route, and all new hooks
    $sdkSlug = 'sdk-test-plugin';
    $sdkDir = $siteDir . '/plugins/' . $sdkSlug;
    mkdir($sdkDir, 0775, true);
    $sdkBootstrap = <<<'PHP'
<?php
declare(strict_types=1);

use Core\App;
use Core\Cron;
use Core\Event;
use Core\Response;

return static function (App $app): void {
    $app->router()->get('/sdk-ping', static fn(): Response => Response::text('SDK_PONG'));

    Event::listen('cron.register', static function (Cron $cron): void {
        $cron->registerJob('sdk_custom_job', 'SDK Job', 'Plugin cron job', 60, static fn(): array => ['summary' => 'sdk-ok']);
    });

    Event::filter('theme.head', static fn(string $v): string => $v . '<meta name="x-sdk-head" content="1">');
    Event::filter('theme.footer', static fn(string $v): string => $v . '<!-- sdk-footer-hook -->');
    Event::filter('content.before_render', static fn(string $md): string => $md . "\n\nSDK_BEFORE_MARKER");
    Event::filter('admin.dashboard.widgets', static function (array $widgets): array {
        $widgets[] = ['title' => 'SDK Widget', 'html' => '<p>Canli SDK Widget</p>'];
        return $widgets;
    });
    Event::filter('seo.sitemap_entries', static function (array $entries, string $siteUrl): array {
        $entries[] = '  <sitemap><loc>' . $siteUrl . '/sitemap-sdk.xml</loc></sitemap>';
        return $entries;
    });
};
PHP;
    file_put_contents($sdkDir . '/bootstrap.php', $sdkBootstrap);
    file_put_contents($sdkDir . '/plugin.json', json_encode([
        'name' => 'SDK Test Plugin',
        'version' => '1.0.0',
        'entry' => 'bootstrap.php',
        'sha256' => hash_file('sha256', $sdkDir . '/bootstrap.php'),
    ], JSON_PRETTY_PRINT));

    // 4b. Create a failing-on-activate plugin for UI dry-run rollback test
    $badActivateSlug = 'bad-activate-plugin';
    $badActivateDir = $siteDir . '/plugins/' . $badActivateSlug;
    mkdir($badActivateDir, 0775, true);
    $badActivateBootstrap = "<?php\nthrow new \\RuntimeException('Broken bootstrap during activate');\n";
    file_put_contents($badActivateDir . '/bootstrap.php', $badActivateBootstrap);
    file_put_contents($badActivateDir . '/plugin.json', json_encode([
        'name' => 'Bad Activate',
        'version' => '1.0.0',
        'entry' => 'bootstrap.php',
        'sha256' => hash_file('sha256', $badActivateDir . '/bootstrap.php'),
    ]));

    // 4c. Create a runtime-hook-throwing plugin for Event isolation test
    $runtimeBoomSlug = 'runtime-boom-plugin';
    $runtimeBoomDir = $siteDir . '/plugins/' . $runtimeBoomSlug;
    mkdir($runtimeBoomDir, 0775, true);
    $runtimeBoomBootstrap = <<<'PHP'
<?php
use Core\Event;
Event::filter('theme.head', static function (): string {
    throw new \RuntimeException('Hook boom');
});
PHP;
    file_put_contents($runtimeBoomDir . '/bootstrap.php', $runtimeBoomBootstrap);
    file_put_contents($runtimeBoomDir . '/plugin.json', json_encode([
        'name' => 'Runtime Boom',
        'version' => '1.0.0',
        'entry' => 'bootstrap.php',
        'sha256' => hash_file('sha256', $runtimeBoomDir . '/bootstrap.php'),
    ]));

    $pluginApp = $bootApp([
        'modules' => ['plugins' => true],
        'safety' => ['allow_unverified_plugins' => true],
    ]);

    /** @var PluginManager $pm */
    $pm = $pluginApp->make(PluginManager::class);
    $actGood = $pm->activate($sdkSlug, $pluginApp);
    $assert('plugin_sdk_good_activated', !empty($actGood['ok']));

    // Reboot so plugins boot cleanly before FrontRoutes & Cron::registerDefaultJobs
    $pluginApp2 = $bootApp([
        'modules' => ['plugins' => true],
        'safety' => ['allow_unverified_plugins' => true],
    ]);

    $pingRes = $pluginApp2->handle(Request::create(HttpMethod::GET, '/sdk-ping', server: $srv));
    /** @var Cron $cronObj */
    $cronObj = $pluginApp2->make(Cron::class);
    $registeredJobNames = array_column($cronObj->status()['jobs'] ?? [], 'name');
    $assert(
        'plugin_sdk_boot_order_routes_and_cron',
        $pingRes->statusCode === 200 && $pingRes->body === 'SDK_PONG' && in_array('sdk_custom_job', $registeredJobNames, true),
    );

    // Check theme.head, theme.footer, content.before_render, admin.dashboard.widgets hooks
    $pluginApp2->make(\Core\Cache::class)->purgeAll();
    $themedWithSdk = $pluginApp2->handle(Request::create(HttpMethod::GET, '/tr/faz4-reaksiyon', server: $srv));
    $dashWithSdk = $pluginApp2->handle(Request::create(HttpMethod::GET, $adminPath . '/', cookies: ['hb_session' => $sid], server: $srv));
    $assert(
        'plugin_sdk_extended_hooks_fire',
        str_contains($themedWithSdk->body, 'x-sdk-head')
            && str_contains($themedWithSdk->body, 'sdk-footer-hook')
            && str_contains($themedWithSdk->body, 'SDK_BEFORE_MARKER')
            && str_contains($dashWithSdk->body, 'Canli SDK Widget'),
        sprintf(
            'head=%d footer=%d before=%d widget=%d dashStatus=%d',
            (int) str_contains($themedWithSdk->body, 'x-sdk-head'),
            (int) str_contains($themedWithSdk->body, 'sdk-footer-hook'),
            (int) str_contains($themedWithSdk->body, 'SDK_BEFORE_MARKER'),
            (int) str_contains($dashWithSdk->body, 'Canli SDK Widget'),
            $dashWithSdk->statusCode,
        ),
    );

    // Check UI activation dry-run rollback via HTTP controller
    $pluginsPage = $pluginApp2->handle(Request::create(HttpMethod::GET, $adminPath . '/plugins', cookies: ['hb_session' => $sid], server: $srv));
    $pluginCsrf = $extractCsrf($pluginsPage->body);
    $badActRes = $pluginApp2->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/plugins/' . $badActivateSlug . '/activate',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $pluginCsrf],
        headers: ['Accept' => 'application/json'],
        server: $srv,
    ));
    $assert(
        'plugin_ui_activation_rolls_back_faulty_plugin',
        $badActRes->statusCode === 422 && !in_array($badActivateSlug, $pluginApp2->make(PluginManager::class)->activeSlugs(), true),
    );

    // Deactivate sdk-test-plugin and activate runtime-boom-plugin without dry-run $app, then boot & trigger hook
    $pluginApp2->make(PluginManager::class)->deactivate($sdkSlug);
    $pluginApp2->make(PluginManager::class)->activate($runtimeBoomSlug, null);
    $pluginApp3 = $bootApp([
        'modules' => ['plugins' => true],
        'safety' => ['allow_unverified_plugins' => true],
    ]);
    $pluginApp3->make(\Core\Cache::class)->purgeAll();
    $boomPageRes = $pluginApp3->handle(Request::create(HttpMethod::GET, '/tr/faz4-reaksiyon', server: $srv));
    $alertsAfterBoom = $pluginApp3->make(PluginManager::class)->panicAlerts();
    $assert(
        'plugin_runtime_hook_exception_quarantined_without_500',
        $boomPageRes->statusCode === 200
            && isset($alertsAfterBoom[$runtimeBoomSlug])
            && !in_array($runtimeBoomSlug, $pluginApp3->make(PluginManager::class)->activeSlugs(), true),
        sprintf('status=%d alerts=%s', $boomPageRes->statusCode, implode(',', array_keys($alertsAfterBoom))),
    );

    // 5. Backup (.hbenc, retention, streaming, scheduled_backup cron) & Log Redaction/Rotation/Viewer
    /** @var BackupManager $bm */
    $bm = $app->make(BackupManager::class);
    $enc = $bm->createEncryptedBackup(includeUploads: false);
    $encName = basename($enc['encrypted_path']);
    $backupList = $bm->list();
    $listedNames = array_map(static fn($b): string => $b->filename, $backupList);
    $foundEnc = null;
    foreach ($backupList as $b) {
        if ($b->filename === $encName) {
            $foundEnc = $b;
        }
    }
    $decZip = $siteDir . '/storage/decrypted_check.zip';
    $decOk = $bm->decryptBackupArchive($enc['encrypted_path'], $decZip) && is_file($decZip) && filesize($decZip) > 100;
    @unlink($decZip);

    $dlRes = $bm->buildDownloadResponse($encName);
    $assert(
        'backup_encrypted_hbenc_and_streaming_response',
        $foundEnc !== null
            && $foundEnc->encrypted === true
            && in_array($encName, $listedNames, true)
            && $decOk
            && $dlRes !== null
            && $dlRes->filePath !== null
            && str_ends_with($dlRes->filePath, '.hbenc'),
    );

    // Retention test: create 2 plain backups (now 3 total including .hbenc), prune keepCount=2
    usleep(1_050_000);
    $b2 = $bm->createBackup(includeUploads: false);
    usleep(1_050_000);
    $b3 = $bm->createBackup(includeUploads: false);
    $pruned = $bm->pruneOldBackups(keepCount: 2);
    $assert(
        'backup_retention_prunes_oldest',
        count($pruned['deleted']) === 1 && $pruned['kept'] === 2 && count($bm->list()) === 2,
    );

    // Scheduled backup cron test
    $bm->saveScheduleSettings([
        'backup_schedule_enabled' => '1',
        'backup_schedule_interval' => '3600',
        'backup_schedule_uploads' => '0',
        'backup_schedule_encrypt' => '0',
        'backup_retention_count' => '2',
        'backup_retention_days' => '0',
    ]);
    // Set latest backup file mtime back 2 hours so cron considers it due
    $latestBeforeCron = $bm->list()[0]->path;
    touch($latestBeforeCron, time() - 7200);
    clearstatcache(true, $latestBeforeCron);
    /** @var Cron $appCron */
    $appCron = $app->make(Cron::class);
    $cronRun = $appCron->runDue(trigger: 'cli', force: true, onlyJob: 'scheduled_backup');
    $assert(
        'backup_scheduled_cron_creates_and_prunes',
        ($cronRun['jobs']['scheduled_backup']['status'] ?? '') === 'ok' && count($bm->list()) === 2,
        json_encode($cronRun['jobs']['scheduled_backup'] ?? $cronRun),
    );

    // Log redaction, rotation, and admin /logs viewer
    $errorLog = $siteDir . '/storage/logs/error.log';
    file_put_contents($errorLog, str_repeat("{\"line\":\"pad\"}\n", 360_000)); // > 5 MB
    $app->log('warning', 'Demo test log', ['password' => 'demo-pass-123', 'safe_note' => 'visible'], 'error');
    $rotatedExists = is_file($errorLog . '.1');
    $newLogBody = (string) @file_get_contents($errorLog);
    $logsAdminRes = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/logs?channel=error', cookies: ['hb_session' => $sid], server: $srv));
    $assert(
        'log_rotation_redaction_and_admin_viewer',
        $rotatedExists
            && !str_contains($newLogBody, 'demo-pass-123')
            && str_contains($newLogBody, 'visible')
            && $logsAdminRes->statusCode === 200
            && str_contains($logsAdminRes->body, 'Demo test log'),
    );

    // 6. SeoEngine modular refactoring verification
    Event::clear();
    /** @var SeoEngine $seo */
    $seo = $app->make(SeoEngine::class);
    $postRow = $posts->findById($articleId);
    $graph = $seo->buildJsonLdGraph($postRow ?? [], ['word_count' => 120]);
    Event::filter('seo.sitemap_entries', static function (array $entries, string $siteUrl): array {
        $entries[] = '  <sitemap><loc>' . $siteUrl . '/sitemap-custom.xml</loc></sitemap>';
        return $entries;
    });
    $smIndex = $seo->generateSitemapIndex();
    $smPosts = $seo->generatePostsSitemap('post', 1);
    $assert(
        'seo_engine_delegates_jsonld_and_sitemaps',
        isset($graph['@graph']) && is_array($graph['@graph']) && count($graph['@graph']) >= 5
            && str_contains($smIndex, '/sitemap-custom.xml')
            && str_contains($smPosts, '/tr/faz4-reaksiyon'),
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
    'suite' => 'core/phase4_ecosystem_ops',
    'passed' => $passed,
    'failed' => $failed,
    'total' => $total,
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
