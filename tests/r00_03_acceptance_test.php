<?php

declare(strict_types=1);

/**
 * ST95 R00.03 Acceptance, Fail-Closed Safety Gate & Role Smoke Test Suite.
 *
 * Verifies inside an isolated unpacked copy of dist/hiderblog-release-clean.zip + synthetic SQLite DB:
 *  1. SafetyFlags fail-closed defaults & inventory metadata (7 flags, re-enable conditions, HTTP codes)
 *  2. Public mirror cache disabled & stale public/cache/pages files purged (storage/cache stays active)
 *  3. Unsigned updater (performUpdate) & outbound checkForUpdates fail-closed without data loss
 *  4. Plugin Safe Mode blocks boot & activation (403) while preserving active_plugins setting & files
 *  5. SSRF / outbound HTTP gates fail closed (BrokenLinkChecker, WpWxrImporter, S3, AI, Turnstile)
 *  6. Outbound dispatches paused without losing mail_queue/webhook data (Webhook, IndexNow, Newsletter, Cron)
 *  7. HTTP smoke checks across Anonymous, Author, and Admin sessions (403/503, locked .md/API no-leak, no-store, banners)
 */

$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/tools/lib/ReleaseSupport.php';
require_once $root . '/tests/fixtures/synthetic_seed.php';

use Tools\ReleaseSupport;

$zipPath = $root . '/dist/hiderblog-release-clean.zip';
if (!is_file($zipPath)) {
    fwrite(STDERR, "Missing clean release ZIP: {$zipPath}\n");
    exit(2);
}

$tmpDir = ReleaseSupport::extractZipToTemp($zipPath);
require_once $root . '/tests/fixtures/frozen_modules_overlay.php';
hb_overlay_frozen_modules($root, $tmpDir);
$serverProc = null;
$serverPipes = [];
$exitCode = 1;

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = [
        'name' => $name,
        'ok' => $cond,
        'detail' => $detail,
    ];
};

try {
    $dbPath = $tmpDir . '/storage/fixture_r0003.sqlite';
    hb_seed_synthetic_sqlite($root, $dbPath);

    // Reserve ephemeral port on 127.0.0.1
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!is_resource($sock)) {
        throw new RuntimeException('Failed reserving TCP port: ' . $errstr);
    }
    $sockName = (string) stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr($sockName, strrpos($sockName, ':') + 1);
    $baseUrl = 'http://127.0.0.1:' . $port;

    $testAppKey = bin2hex(random_bytes(32));
    $configPhp = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export([
        'app' => [
            'name' => 'HiderBlog R00.03 Fixture',
            'env' => 'production',
            'debug' => false,
            'url' => $baseUrl,
            'timezone' => 'Europe/Istanbul',
            'locale' => 'tr',
            'locales' => ['tr', 'en'],
        ],
        'db' => [
            'driver' => 'sqlite',
            'sqlite_path' => $dbPath,
            'sqlite' => [
                'journal_mode' => 'WAL',
                'synchronous' => 'NORMAL',
                'busy_timeout' => 5000,
                'cache_size' => -16384,
                'temp_store' => 'MEMORY',
                'foreign_keys' => true,
                'wal_autocheckpoint' => 1000,
            ],
        ],
        'cache' => [
            'enabled' => true,
            'page_ttl' => 3600,
            'litespeed_enabled' => false,
            'litespeed_ttl' => 3600,
            'public_mirror' => false,
        ],
        'modules' => require __DIR__ . '/fixtures/modules_all_on.php',
        'security' => [
            'admin_path' => 'yonetim-test',
            'app_key' => $testAppKey,
            'trusted_proxies' => [],
            'force_https' => false,
            'csp' => null,
        ],
        'session' => [
            'name' => 'hb_session',
            'lifetime' => 7200,
            'same_site' => 'Strict',
            'http_only' => true,
        ],
        'seo' => [
            'markdown_endpoint' => true,
            'llms_txt' => true,
            'indexnow_key' => 'testindexnowkey12345', // secret-scan: fixture (sahte test anahtarı)
        ],
    ], true) . ";\n";
    file_put_contents($tmpDir . '/config.php', $configPhp);

    // Prepare unit & data-preservation test inside isolated unpacked copy
    $secretLockedMarker = 'SUPER-SECRET-LOCKED-BODY-MARKER-95';
    $readTokenPlain = 'hb_live_' . bin2hex(random_bytes(24));
    $writeTokenPlain = 'hb_live_' . bin2hex(random_bytes(24));

    // Seed locked post, active plugin, pending mail_queue, webhook endpoint, and API tokens directly via PDO
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stmtPost = $pdo->prepare(
        'INSERT INTO posts (author_id, type, status, lang, translation_group_id, slug, title, excerpt, content, content_format, is_locked, lock_type, tldr_summary, published_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    );
    $stmtPost->execute([
        1,
        'post',
        'published',
        'tr',
        null,
        'kilitli-ozel-yazi',
        'Kilitli Özel Yazı',
        '',
        "# Başlık\n\nGiriş paragrafı.\n\n<!--locked-->\n\n" . $secretLockedMarker . "\n",
        'markdown',
        1,
        'member',
        '',
        '2026-11-10 12:00:00',
        '2026-11-10 12:00:00',
        '2026-11-10 12:00:00',
    ]);
    $lockedPostId = (int) $pdo->lastInsertId();

    $stmtSet = $pdo->prepare(
        'INSERT INTO settings (setting_key, setting_value, autoload) VALUES (?, ?, 0) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, autoload = 0',
    );
    $stmtSet->execute(['api_tokens_json', json_encode([
        [
            'id' => 'readtok01',
            'name' => 'R0003 Read Token',
            'prefix' => substr($readTokenPlain, 0, 14),
            'hash' => hash('sha256', $readTokenPlain),
            'scope' => 'read',
            'user_id' => 1,
            'is_active' => true,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'last_used_at' => null,
            'expires_at' => null,
        ],
        [
            'id' => 'writetok1',
            'name' => 'R0003 Write Token',
            'prefix' => substr($writeTokenPlain, 0, 14),
            'hash' => hash('sha256', $writeTokenPlain),
            'scope' => 'write',
            'user_id' => 1,
            'is_active' => true,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'last_used_at' => null,
            'expires_at' => null,
        ],
    ])]);
    $stmtSet->execute(['active_plugins', json_encode(['example-plugin'])]);
    $stmtSet->execute(['webhooks_endpoints', json_encode([[
        'id' => 'deadbeef1234',
        'name' => 'Fixture Webhook',
        'provider' => 'custom',
        'url' => 'https://example.invalid/webhook',
        'bot_token' => '',
        'chat_id' => '',
        'secret' => '',
        'events' => ['post.published'],
        'active' => true,
        'created_at' => gmdate('c'),
    ]])]);
    $stmtSet->execute(['media_storage_driver', 's3']);
    $stmtSet->execute(['media_s3_bucket', 'fixture-bucket']);
    $stmtSet->execute(['media_s3_region', 'eu-central-1']);
    $stmtSet->execute(['media_s3_access_key', 'AKIAFIXTUREKEY123456']); // secret-scan: fixture (sahte test anahtarı)
    $stmtSet->execute(['media_s3_secret_key', 'SecretFixtureKey1234567890']);
    $stmtSet->execute(['media_s3_public_url', 'https://cdn.example.invalid']);

    $stmtMail = $pdo->prepare('INSERT INTO mail_queue (to_email, subject, body, status, attempts, scheduled_at) VALUES (?, ?, ?, ?, ?, ?)');
    $stmtMail->execute([
        'subscriber@example.invalid',
        'R00.03 Pending Campaign',
        '<p>Pending body</p>',
        'pending',
        0,
        gmdate('Y-m-d H:i:s', time() - 60),
    ]);
    unset($stmtPost, $stmtSet, $stmtMail, $pdo);

    // Inject executable canary inside plugins/example-plugin/bootstrap.php BEFORE its return statement
    $canaryMarker = $tmpDir . '/storage/plugin_executed_canary.txt';
    $pluginBootstrap = $tmpDir . '/plugins/example-plugin/bootstrap.php';
    $assert('plugin_bootstrap_file_exists', is_file($pluginBootstrap));
    if (is_file($pluginBootstrap)) {
        $origBoot = (string) file_get_contents($pluginBootstrap);
        $injected = str_replace(
            'declare(strict_types=1);',
            "declare(strict_types=1);\n@file_put_contents(" . var_export($canaryMarker, true) . ", 'EXECUTED');",
            $origBoot,
        );
        file_put_contents($pluginBootstrap, $injected);
    }

    // Run unit/service-level safety checks in an isolated PHP subprocess using the unpacked workspace
    $unitScript = $tmpDir . '/storage/r00_03_unit_probe.php';
    $unitCode = <<<'PHP'
<?php
declare(strict_types=1);
$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($root);

$app = new Core\App($root);
$app->boot();

$out = [];

// 1. SafetyFlags inventory & defaults (including null-config fail-closed)
$sfNull = Core\Security\SafetyFlags::fromConfig(null);
$inv = $sfNull->inventory();
$out['flag_count'] = count($inv);
$out['all_fail_closed_null'] = array_reduce($inv, static fn(bool $c, array $f): bool => $c && !$f['enabled'] && $f['fail_closed_default'] === false, true);

$defaultCfg = Core\Config::defaultConfig($root);
$out['config_default_public_mirror_false'] = ($defaultCfg['cache']['public_mirror'] ?? true) === false;
$out['config_default_safety_all_false'] = !in_array(true, array_values($defaultCfg['safety'] ?? []), true) && count($defaultCfg['safety'] ?? []) === 6;

// 2. Cache public mirror disabled + stale mirror cleanup
$publicMirrorDir = $root . '/public/cache/pages';
@mkdir($publicMirrorDir . '/tr', 0755, true);
$staleMirrorFile = $publicMirrorDir . '/tr/stale.html';
file_put_contents($staleMirrorFile, '<html>stale mirror</html>');
/** @var Core\Cache $cache */
$cache = $app->make(Core\Cache::class);
$cacheReq = new Core\Request(
    method: Core\Enums\HttpMethod::GET,
    uri: '/tr/sentetik-mimari-notlari',
    query: [],
    post: [],
    cookies: [],
    files: [],
    headers: [],
    server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/tr/sentetik-mimari-notlari', 'HTTP_HOST' => '127.0.0.1'],
);
$cacheRes = Core\Response::html('<!doctype html><html><body>ok</body></html>', Core\Enums\HttpStatus::OK)->withCacheControl(3600);
$stored = $cache->storePage($cacheReq, $cacheRes);
$out['cache_public_mirror_disabled'] = !$cache->publicMirrorEnabled;
$out['stale_mirror_purged'] = !is_file($staleMirrorFile);
$out['no_new_mirror_written'] = count(glob($publicMirrorDir . '/*.html') ?: []) === 0 && count(glob($publicMirrorDir . '/tr/*.html') ?: []) === 0;
$out['storage_cache_still_works'] = $stored && $cache->servePage($cacheReq) !== null;

// 3. Unsigned updater fails closed (503) & outbound update check blocked without data loss
/** @var Core\Updater $updater */
$updater = $app->make(Core\Updater::class);
$updBlocked = false;
$updHttpStatus = 0;
try {
    $updater->performUpdate(new Core\Updater\ReleaseInfo(
        tagName: 'v9.9.9',
        version: '9.9.9',
        name: 'Synthetic',
        body: 'Notes',
        publishedAt: gmdate('c'),
        htmlUrl: 'https://github.com/hiderblog/hiderblog/releases/tag/v9.9.9',
        downloadUrl: 'https://github.com/hiderblog/hiderblog/releases/download/v9.9.9/release.zip',
        sha256: null,
        prerelease: false,
        checkedAt: gmdate('c'),
    ));
} catch (Core\Security\SafetyDisabledException $e) {
    $updBlocked = true;
    $updHttpStatus = $e->httpStatus->value;
}
$chkRes = $updater->checkForUpdates(force: true);
$out['updater_apply_blocked_503'] = $updBlocked && $updHttpStatus === 503;
$out['updater_check_blocked_no_network'] = ($chkRes['ok'] ?? true) === false && !empty($chkRes['blocked']);

// 4. Plugin Safe Mode blocks boot + activate while preserving active_plugins DB & files
/** @var Core\PluginManager $plugins */
$plugins = $app->make(Core\PluginManager::class);
$out['plugin_safe_mode_active'] = $plugins->isSafeModeActive();
$out['plugin_loaded_empty'] = $plugins->loadedPlugins === [];
$out['plugin_canary_not_executed'] = !is_file($root . '/storage/plugin_executed_canary.txt');
$actRes = $plugins->activate('example-plugin');
$out['plugin_activate_blocked_403'] = ($actRes['ok'] ?? true) === false && !empty($actRes['blocked']) && (int) ($actRes['http_status'] ?? 0) === 403;
$out['plugin_active_db_preserved'] = in_array('example-plugin', $plugins->activeSlugs(), true);

// Positive control: prove canary marker is real and DOES execute if safety flag is enabled on isolated Config
$cfgAllowPlug = Core\Config::fromFile($root);
$cfgAllowPlug->set('safety.allow_unverified_plugins', true);
$pmAllow = new Core\PluginManager($app->make(Core\Database::class), $cfgAllowPlug);
$pmAllow->bootPlugins(new Core\App($root, $cfgAllowPlug));
$out['plugin_canary_verified_executable_when_allowed'] = is_file($root . '/storage/plugin_executed_canary.txt');
@unlink($root . '/storage/plugin_executed_canary.txt');

// 5. Outbound HTTP / SSRF fail-closed checks
/** @var Core\Seo\BrokenLinkChecker $blc */
$blc = $app->make(Core\Seo\BrokenLinkChecker::class);
$blcBlocked = false;
try {
    $blc->scanBatch(5);
} catch (Core\Security\SafetyDisabledException $e) {
    $blcBlocked = $e->httpStatus->value === 503;
}
$out['broken_link_scan_blocked_503'] = $blcBlocked;

/** @var Modules\WpImporter\WpWxrImporter $wxr */
$wxr = $app->make(Modules\WpImporter\WpWxrImporter::class);
$sampleXml = $root . '/storage/sample_wxr.xml';
file_put_contents($sampleXml, <<<'XML'
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">
<channel>
  <link>https://legacy.example.invalid</link>
  <item>
    <title>WXR Protected Import</title>
    <link>https://legacy.example.invalid/wxr-protected-import</link>
    <wp:post_id>901</wp:post_id>
    <wp:post_type>post</wp:post_type>
    <wp:status>publish</wp:status>
    <wp:post_name>wxr-protected-import</wp:post_name>
    <content:encoded><![CDATA[<p>Metin korundu</p><img src="https://legacy.example.invalid/img.jpg" alt="pic">]]></content:encoded>
  </item>
</channel>
</rss>
XML);
$wxrReport = $wxr->importFile($sampleXml, 1, ['download_images' => true, 'lang' => 'tr']);
$out['wxr_post_imported_no_loss'] = $wxrReport->postsImported >= 1;
$out['wxr_remote_image_skipped_with_warning'] = $wxrReport->mediaMigrated === 0 && count($wxrReport->warnings) > 0;

/** @var Core\SeoEngine $seo */
$seo = $app->make(Core\SeoEngine::class);
$indexNowRes = $seo->pingIndexNow(['https://example.com/tr/test']);
$out['indexnow_blocked'] = ($indexNowRes['ok'] ?? true) === false && !empty($indexNowRes['blocked']);

/** @var Modules\Webhooks\WebhookDispatcher $webhooks */
$webhooks = $app->make(Modules\Webhooks\WebhookDispatcher::class);
$webhooks->enqueue('post.published', ['id' => 1, 'title' => 'T', 'slug' => 's', 'lang' => 'tr', 'status' => 'published']);
$flushed = $webhooks->flushQueue();
$out['webhook_auto_flush_blocked'] = $flushed === [];
$whTestBlocked = false;
try {
    $webhooks->sendTest('deadbeef1234');
} catch (Core\Security\SafetyDisabledException $e) {
    $whTestBlocked = $e->httpStatus->value === 503;
}
$out['webhook_test_blocked_503'] = $whTestBlocked;
$out['webhook_config_preserved'] = count($webhooks->listEndpoints()) === 1;

/** @var Modules\Newsletter\NewsletterManager $nl */
$nl = $app->make(Modules\Newsletter\NewsletterManager::class);
$nlRes = $nl->processQueueBatch(10);
/** @var Core\Database $db */
$db = $app->make(Core\Database::class);
$pendingRow = $db->table('mail_queue')->where('status', 'pending')->first();
$out['newsletter_batch_paused'] = !empty($nlRes['blocked']) && (int) ($nlRes['processed'] ?? -1) === 0;
$out['mail_queue_row_preserved_pending'] = $pendingRow !== null && (int) ($pendingRow['attempts'] ?? -1) === 0;

/** @var Core\Cron $cron */
$cron = $app->make(Core\Cron::class);
$cronReport = $cron->runDue('cli', force: true);
$out['cron_runs_cleanly'] = ($cronReport['ok'] ?? false) === true;

/** @var Core\Media\S3StorageClient $s3 */
$s3 = $app->make(Core\Media\S3StorageClient::class);
$s3Res = $s3->testConnection();
$out['s3_blocked_safe'] = ($s3Res['ok'] ?? true) === false;

/** @var Modules\AiAssistant\AiAssistant $ai */
$ai = $app->make(Modules\AiAssistant\AiAssistant::class);
$aiBlocked = false;
try {
    $ai->testConnection();
} catch (Core\Security\SafetyDisabledException $e) {
    $aiBlocked = $e->httpStatus->value === 503;
} catch (RuntimeException $e) {
    // Missing API key in fixture also fails closed before network; verify AiHttpClient directly too
    $aiBlocked = str_contains($e->getMessage(), 'API anahtarı');
}
$aiHttpBlocked = false;
try {
    (new Modules\AiAssistant\AiHttpClient(config: $app->config))->postJson('https://api.openai.com/v1/chat/completions', [], ['test' => true]);
} catch (Core\Security\SafetyDisabledException $e) {
    $aiHttpBlocked = $e->httpStatus->value === 503;
}
$out['ai_client_blocked_503'] = $aiBlocked && $aiHttpBlocked;

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
PHP;
    file_put_contents($unitScript, $unitCode);
    $uProc = proc_open(
        [PHP_BINARY, $unitScript],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $uPipes,
        $tmpDir,
    );
    $uOut = '';
    $uErr = '';
    $uCode = 1;
    if (is_resource($uProc)) {
        fclose($uPipes[0]);
        $uOut = (string) stream_get_contents($uPipes[1]);
        $uErr = (string) stream_get_contents($uPipes[2]);
        fclose($uPipes[1]);
        fclose($uPipes[2]);
        $uCode = proc_close($uProc);
    }
    @unlink($unitScript);
    $uJson = json_decode($uOut, true);
    $assert('unit_probe_exit_0', $uCode === 0 && is_array($uJson), $uErr !== '' ? $uErr : $uOut);
    if (is_array($uJson)) {
        foreach ($uJson as $k => $v) {
            if ($k === 'flag_count') {
                $assert('safety_flag_count_7', $v === 7, 'count=' . (string) $v);
            } else {
                $assert('unit_' . $k, $v === true, var_export($v, true));
            }
        }
    }

    // Start isolated HTTP server for Role (Anonymous / Author / Admin) & Disabled-Feature Smoke Tests
    $srvOutLog = $tmpDir . '/storage/r0003_srv_out.log';
    $srvErrLog = $tmpDir . '/storage/r0003_srv_err.log';
    $serverProc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $tmpDir . '/public', $tmpDir . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $srvOutLog, 'a'], 2 => ['file', $srvErrLog, 'a']],
        $serverPipes,
        $tmpDir,
    );
    if (!is_resource($serverProc)) {
        throw new RuntimeException('Failed starting php -S test server.');
    }

    $ready = false;
    $deadline = microtime(true) + 6.0;
    while (microtime(true) < $deadline) {
        $st = proc_get_status($serverProc);
        if (!$st['running']) {
            break;
        }
        $ch = curl_init($baseUrl . '/robots.txt');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT_MS => 500]);
        $b = curl_exec($ch);
        $c = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);
        if ($b !== false && $c > 0) {
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    $assert('http_server_ready', $ready);
    if (!$ready) {
        throw new RuntimeException('HTTP server failed readiness check.');
    }

    $httpCall = static function (string $method, string $path, array $headers = [], ?string $postBody = null, ?string $cookieJar = null) use ($baseUrl): array {
        $ch = curl_init($baseUrl . $path);
        $respHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOPROXY => '*',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$respHeaders): int {
                $len = strlen($line);
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ];
        if ($postBody !== null) {
            $opts[CURLOPT_POSTFIELDS] = $postBody;
        }
        if ($cookieJar !== null) {
            $opts[CURLOPT_COOKIEJAR] = $cookieJar;
            $opts[CURLOPT_COOKIEFILE] = $cookieJar;
        }
        curl_setopt_array($ch, $opts);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => $body];
    };

    $loginAs = static function (string $identifier, string $password, string $cookieJar) use ($httpCall): string {
        $g = $httpCall('GET', '/yonetim-test/login', [], null, $cookieJar);
        if ($g['status'] !== 200 || preg_match('/name="_csrf"\s+value="([^"]+)"/', $g['body'], $m) !== 1) {
            return '';
        }
        $csrf = $m[1];
        $p = $httpCall(
            'POST',
            '/yonetim-test/login',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['_csrf' => $csrf, 'identifier' => $identifier, 'password' => $password]),
            $cookieJar,
        );
        if (!in_array($p['status'], [200, 302, 303], true)) {
            return '';
        }
        // Fetch dashboard to get active session CSRF token
        $d = $httpCall('GET', '/yonetim-test', [], null, $cookieJar);
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $d['body'], $dm) === 1) {
            return $dm[1];
        }
        if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $d['body'], $dm) === 1) {
            return $dm[1];
        }
        return $csrf;
    };

    // --- Anonymous Smoke & Locked Export Fail-Closed ---
    $anonHome = $httpCall('GET', '/');
    $assert('anon_home_200', $anonHome['status'] === 200, 'status=' . $anonHome['status']);

    $anonLockedHtml = $httpCall('GET', '/tr/kilitli-ozel-yazi');
    $assert('anon_locked_html_200_no_leak', $anonLockedHtml['status'] === 200 && !str_contains($anonLockedHtml['body'], $secretLockedMarker));
    $assert('anon_locked_html_no_store', str_contains(strtolower($anonLockedHtml['headers']['cache-control'] ?? ''), 'no-store'));

    $anonLockedMd = $httpCall('GET', '/tr/kilitli-ozel-yazi.md');
    $assert('anon_locked_md_403_no_leak', $anonLockedMd['status'] === 403 && !str_contains($anonLockedMd['body'], $secretLockedMarker), 'status=' . $anonLockedMd['status']);
    $assert('anon_locked_md_no_store', str_contains(strtolower($anonLockedMd['headers']['cache-control'] ?? ''), 'no-store'));

    $anonLockedAcceptMd = $httpCall('GET', '/tr/kilitli-ozel-yazi', ['Accept: text/markdown']);
    $assert('anon_locked_accept_markdown_403_no_leak', $anonLockedAcceptMd['status'] === 403 && !str_contains($anonLockedAcceptMd['body'], $secretLockedMarker), 'status=' . $anonLockedAcceptMd['status']);

    $anonPublicMd = $httpCall('GET', '/tr/sentetik-mimari-notlari.md');
    $assert('anon_unlocked_md_still_200', $anonPublicMd['status'] === 200);

    $anonFeedJson = $httpCall('GET', '/feed.json');
    $assert('anon_feed_json_no_locked_leak', $anonFeedJson['status'] === 200 && !str_contains($anonFeedJson['body'], $secretLockedMarker));

    $anonFeedXml = $httpCall('GET', '/feed.xml');
    $assert('anon_feed_xml_no_locked_leak', $anonFeedXml['status'] === 200 && !str_contains($anonFeedXml['body'], $secretLockedMarker));

    $apiReadLocked = $httpCall('GET', '/api/v1/posts/' . $lockedPostId, ['Authorization: Bearer ' . $readTokenPlain, 'Accept: application/json']);
    $assert('api_read_locked_403_no_leak', $apiReadLocked['status'] === 403 && !str_contains($apiReadLocked['body'], $secretLockedMarker));

    $apiWriteLocked = $httpCall('GET', '/api/v1/posts/' . $lockedPostId, ['Authorization: Bearer ' . $writeTokenPlain, 'Accept: application/json']);
    $assert('api_write_locked_403_no_leak', $apiWriteLocked['status'] === 403 && !str_contains($apiWriteLocked['body'], $secretLockedMarker));
    $assert('api_locked_no_store', str_contains(strtolower($apiWriteLocked['headers']['cache-control'] ?? ''), 'no-store'));

    $anonAdminUpdates = $httpCall('GET', '/yonetim-test/updates');
    $assert('anon_admin_updates_redirect_302', $anonAdminUpdates['status'] === 302);

    // --- Author Smoke Tests ---
    $authorCookies = $tmpDir . '/storage/author_cookies.txt';
    $authorCsrf = $loginAs('fixture_author', 'Synthetic-Test-Pass-Not-For-Prod!', $authorCookies);
    $assert('author_login_csrf_acquired', $authorCsrf !== '');

    $authorDash = $httpCall('GET', '/yonetim-test', [], null, $authorCookies);
    $assert('author_dashboard_200', $authorDash['status'] === 200, 'status=' . $authorDash['status']);

    $authorMdPreview = $httpCall(
        'POST',
        '/yonetim-test/editor/preview',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $authorCsrf, 'content' => '# Test Preview', 'content_format' => 'markdown', 'lang' => 'tr']),
        $authorCookies,
    );
    $assert('author_markdown_preview_200_no_store', $authorMdPreview['status'] === 200 && str_contains(strtolower($authorMdPreview['headers']['cache-control'] ?? ''), 'no-store'));

    $authorHtmlPreview = $httpCall(
        'POST',
        '/yonetim-test/editor/preview',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $authorCsrf, 'content' => '<script>alert(1)</script>', 'content_format' => 'html', 'lang' => 'tr']),
        $authorCookies,
    );
    $assert('author_raw_html_preview_403', $authorHtmlPreview['status'] === 403, 'status=' . $authorHtmlPreview['status']);

    $authorUpdatesForbidden = $httpCall('GET', '/yonetim-test/updates', ['Accept: application/json'], null, $authorCookies);
    $assert('author_cannot_access_updates_403', $authorUpdatesForbidden['status'] === 403, 'status=' . $authorUpdatesForbidden['status']);

    // --- Admin Smoke & All Disabled Surfaces Return 503/403 with Clear Messages ---
    $adminCookies = $tmpDir . '/storage/admin_cookies.txt';
    $adminCsrf = $loginAs('fixture_admin', 'Synthetic-Test-Pass-Not-For-Prod!', $adminCookies);
    $assert('admin_login_csrf_acquired', $adminCsrf !== '');

    $adminUpdatesPage = $httpCall('GET', '/yonetim-test/updates', [], null, $adminCookies);
    $assert('admin_updates_page_200_with_banner', $adminUpdatesPage['status'] === 200 && str_contains($adminUpdatesPage['body'], 'imzasız tek tık çekirdek güncellemesi'));

    // Extract fresh form CSRF from updates page just in case
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $adminUpdatesPage['body'], $um) === 1) {
        $adminCsrf = $um[1];
    }

    $adminApplyJson = $httpCall(
        'POST',
        '/yonetim-test/updates/apply',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $adminCsrf]),
        $adminCookies,
    );
    $applyDecoded = json_decode($adminApplyJson['body'], true);
    $assert('admin_updater_apply_503_json', $adminApplyJson['status'] === 503 && is_array($applyDecoded) && ($applyDecoded['owner_phase'] ?? '') === 'R02.04', $adminApplyJson['body']);

    $adminApplyHtml = $httpCall(
        'POST',
        '/yonetim-test/updates/apply',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['_csrf' => $adminCsrf]),
        $adminCookies,
    );
    $assert('admin_updater_apply_503_html', $adminApplyHtml['status'] === 503 && str_contains($adminApplyHtml['body'], 'safety.allow_unsigned_updates'));

    $adminCheckJson = $httpCall(
        'POST',
        '/yonetim-test/updates/check',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $adminCsrf]),
        $adminCookies,
    );
    $assert('admin_updater_check_503', $adminCheckJson['status'] === 503, 'status=' . $adminCheckJson['status']);

    $adminPluginsPage = $httpCall('GET', '/yonetim-test/plugins', [], null, $adminCookies);
    $assert('admin_plugins_page_200_with_safe_mode_banner', $adminPluginsPage['status'] === 200 && str_contains($adminPluginsPage['body'], 'Safe Mode'));

    $adminPluginActivate = $httpCall(
        'POST',
        '/yonetim-test/plugins/example-plugin/activate',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $adminCsrf]),
        $adminCookies,
    );
    $assert('admin_plugin_activate_403', $adminPluginActivate['status'] === 403, 'status=' . $adminPluginActivate['status']);

    $adminBrokenLinks = $httpCall(
        'POST',
        '/yonetim-test/seo/broken-links/scan',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $adminCsrf, 'limit' => 5]),
        $adminCookies,
    );
    $assert('admin_broken_links_scan_503', $adminBrokenLinks['status'] === 503, 'status=' . $adminBrokenLinks['status']);

    $adminMediaTest = $httpCall(
        'POST',
        '/yonetim-test/media/storage/test',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $adminCsrf]),
        $adminCookies,
    );
    $assert('admin_media_storage_test_503', $adminMediaTest['status'] === 503, 'status=' . $adminMediaTest['status']);

    $adminAiTest = $httpCall(
        'POST',
        '/yonetim-test/ai/test',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $adminCsrf, 'provider' => 'gemini']),
        $adminCookies,
    );
    $assert('admin_ai_test_503', $adminAiTest['status'] === 503, 'status=' . $adminAiTest['status']);

    $adminWebhookTest = $httpCall(
        'POST',
        '/yonetim-test/webhooks/deadbeef1234/test',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $adminCsrf]),
        $adminCookies,
    );
    $assert('admin_webhook_test_503', $adminWebhookTest['status'] === 503, 'status=' . $adminWebhookTest['status']);

    $adminNewsletterProcess = $httpCall(
        'POST',
        '/yonetim-test/newsletter/process',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['_csrf' => $adminCsrf]),
        $adminCookies,
    );
    $assert('admin_newsletter_process_503', $adminNewsletterProcess['status'] === 503, 'status=' . $adminNewsletterProcess['status']);

    // Check S3 active upload fails closed with 503 + no-store
    $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $tmpPngPath = $tmpDir . '/storage/tiny_upload.png';
    file_put_contents($tmpPngPath, is_string($tinyPng) ? $tinyPng : '');
    $chUp = curl_init($baseUrl . '/yonetim-test/media/upload');
    curl_setopt_array($chUp, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOPROXY => '*',
        CURLOPT_COOKIEFILE => $adminCookies,
        CURLOPT_COOKIEJAR => $adminCookies,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_POSTFIELDS => [
            '_csrf' => $adminCsrf,
            'alt_text' => 'R0003 S3 block check',
            'file' => new CURLFile($tmpPngPath, 'image/png', 'tiny_upload.png'),
        ],
    ]);
    $upBody = (string) curl_exec($chUp);
    $upStatus = (int) curl_getinfo($chUp, CURLINFO_RESPONSE_CODE);
    unset($chUp);
    $assert('admin_media_s3_upload_503', $upStatus === 503, 'status=' . $upStatus . ' body=' . $upBody);

    // Ensure no duplicate "[Güvenlik Kısıtı" banner prefix in JSON errors
    $aiErr = (string) (json_decode($adminAiTest['body'], true)['error'] ?? '');
    $whErr = (string) (json_decode($adminWebhookTest['body'], true)['error'] ?? '');
    $nlErr = (string) (json_decode($adminNewsletterProcess['body'], true)['error'] ?? '');
    $assert('no_duplicate_safety_prefix_in_errors',
        substr_count($aiErr, '[Güvenlik Kısıtı') === 1
        && substr_count($whErr, '[Güvenlik Kısıtı') === 1
        && substr_count($nlErr, '[Güvenlik Kısıtı') === 1
    );

    $passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
    $failed = count($checks) - $passed;
    $exitCode = $failed === 0 ? 0 : 1;

    echo json_encode([
        'ok' => $failed === 0,
        'passed' => $passed,
        'failed' => $failed,
        'total' => count($checks),
        'checks' => $checks,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} finally {
    if (is_resource($serverProc)) {
        $st = proc_get_status($serverProc);
        if ($st['running']) {
            proc_terminate($serverProc);
        }
        proc_close($serverProc);
    }
    ReleaseSupport::removeDirectoryRecursive($tmpDir);
}

exit($exitCode);
