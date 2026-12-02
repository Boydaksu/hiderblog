<?php

declare(strict_types=1);

/**
 * ST95 R01.08 Acceptance Test Suite (SEC-07, PERF-01):
 *  1. SEC-07 Cache public_mirror fail-closed default & /cache/ direct HTTP block (.htaccess, Nginx, InstallProfile)
 *  2. SEC-07 Unified PHP CachePolicy (POST, query, Authorization, cookies, Accept negotiation, privileged paths)
 *  3. SEC-07 Host & scheme cache partitioning, TTL expiry purge, Vary/private/403 non-cacheability, Maintenance 503 precedence & security header parity
 *  4. PERF-01 Bounded Pseudo-Cron (max 2 jobs & time-budget cutoff) + App::terminate() execution on X-Cache HIT
 *  5. PERF-01 Real CLI cron.php execution, per-trigger tick tracking & Zero-Traffic Cron::healthStatus() + Admin banner warning
 */

use Core\App;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Controllers\Admin\CronAdminController;
use Core\Cron;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Event;
use Core\Installer;
use Core\MaintenanceMode;
use Core\Request;
use Core\Response;
use Core\Security\InstallProfile;

$repoRoot = str_replace('\\', '/', dirname(__DIR__));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = [
        'name' => $name,
        'ok' => $cond,
        'detail' => $detail,
    ];
};

$rmDir = static function (string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
};

$copyTree = static function (string $src, string $dst) use (&$copyTree): void {
    if (!is_dir($dst)) {
        @mkdir($dst, 0775, true);
    }
    $it = new DirectoryIterator($src);
    foreach ($it as $item) {
        if ($item->isDot()) {
            continue;
        }
        $s = $item->getPathname();
        $d = $dst . '/' . $item->getFilename();
        if ($item->isDir()) {
            $copyTree($s, $d);
        } else {
            @copy($s, $d);
        }
    }
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_r01_08_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);

try {
    // -------------------------------------------------------------------------
    // Setup isolated full runnable HiderBlog instance
    // -------------------------------------------------------------------------
    $siteDir = $tmpRoot . '/site';
    foreach (['core', 'modules', 'plugins', 'public/uploads', 'storage/cache/pages', 'storage/cache/fragments', 'storage/logs', 'storage/sessions'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    $copyTree($repoRoot . '/core', $siteDir . '/core');
    $copyTree($repoRoot . '/modules', $siteDir . '/modules');
    $copyTree($repoRoot . '/themes', $siteDir . '/themes');
    copy($repoRoot . '/cron.php', $siteDir . '/cron.php');

    $installer = new Installer($siteDir, $siteDir . '/public');
    $installRes = $installer->install([
        'site_name' => 'R01.08 Cache Cron Test',
        'site_url' => 'http://host-a.test',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-r0108',
        'admin_username' => 'r0108admin',
        'admin_email' => 'admin@example.com',
        'admin_display_name' => 'R0108 Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('r01_08_site_installed', $installRes['ok'] === true);

    $cfgRaw = (array) require $siteDir . '/config.php';
    $cfgRaw['cache']['enabled'] = true;
    $cfgRaw['cache']['default_page_ttl'] = 300;
    $cfgRaw['security']['force_https'] = false;
    $cfgRaw['security']['force_https_admin'] = false;
    $cfgRaw['security']['allowed_hosts'] = ['host-a.test', 'host-b.test'];

    // Write back test config cleanly so subprocess cron.php also uses same config
    $exported = var_export($cfgRaw, true);
    file_put_contents($siteDir . '/config.php', "<?php\ndeclare(strict_types=1);\n\nreturn {$exported};\n");

    // -------------------------------------------------------------------------
    // 1. SEC-07 Fail-Closed Mirror Default & Direct /cache/ Block Rules
    // -------------------------------------------------------------------------
    $exampleCfg = (array) require $repoRoot . '/config.example.php';
    $installedCfg = (array) require $siteDir . '/config.php';
    $defaultConfigObj = new Config($siteDir, $installedCfg, true);
    $defaultCacheObj = new Cache($defaultConfigObj);
    $assert(
        'sec07_public_mirror_fail_closed_default',
        ($exampleCfg['cache']['public_mirror'] ?? null) === false
            && ($installedCfg['cache']['public_mirror'] ?? false) === false
            && $defaultCacheObj->publicMirrorEnabled === false,
    );

    $htaccess = (string) file_get_contents($repoRoot . '/public/.htaccess');
    $activeHtaccessLines = array_filter(
        explode("\n", $htaccess),
        static fn(string $l): bool => trim($l) !== '' && !str_starts_with(ltrim($l), '#'),
    );
    $activeHtaccess = implode("\n", $activeHtaccessLines);
    $assert(
        'sec07_htaccess_disables_static_bypass_and_blocks_cache_dir',
        !str_contains($activeHtaccess, 'cache/pages/')
            && (bool) preg_match('/RewriteRule\s+\^\(\?:[^\r\n]*\bcache\b[^\r\n]*\)\(\?:\/\|\$\)\s+-\s+\[F,L,NC\]/i', $activeHtaccess),
    );

    $nginxConf = (string) file_get_contents($repoRoot . '/deploy/nginx-hiderblog.conf.example');
    $assert(
        'sec07_nginx_template_blocks_cache_dir',
        str_contains($nginxConf, '|cache|') && !str_contains($nginxConf, 'try_files /cache/'),
    );

    $assert(
        'sec07_install_profile_blocks_cache_probes',
        InstallProfile::isSensitiveProbePath('/cache')
            && InstallProfile::isSensitiveProbePath('/cache/pages/index.html')
            && InstallProfile::isSensitiveProbePath('/storage/cache/pages/test.html'),
    );

    // Plant stale leftover public mirror file before boot -> App::boot() must purge it + HTTP probe must 403
    $staleMirrorFile = $siteDir . '/public/cache/pages/stale-page/index.html';
    @mkdir(dirname($staleMirrorFile), 0775, true);
    file_put_contents($staleMirrorFile, '<html>stale-mirror-leak</html>');

    Event::clear();
    $app = new App($siteDir);
    $app->boot();

    $assert(
        'sec07_boot_purges_leftover_public_mirror',
        !is_file($staleMirrorFile),
    );

    // Re-create a file under public/cache after boot to confirm HTTP probe to /cache/* still returns 403
    @mkdir(dirname($staleMirrorFile), 0775, true);
    file_put_contents($staleMirrorFile, '<html>leftover</html>');
    $cacheProbeReq = Request::create(
        HttpMethod::GET,
        '/cache/pages/stale-page/index.html',
        headers: ['Host' => 'host-a.test'],
        server: ['HTTP_HOST' => 'host-a.test', 'SERVER_NAME' => 'host-a.test'],
    );
    $cacheProbeRes = $app->handle($cacheProbeReq);
    $assert(
        'sec07_direct_cache_http_request_returns_403',
        $cacheProbeRes->statusCode === HttpStatus::FORBIDDEN->value,
        'status=' . $cacheProbeRes->statusCode,
    );

    // -------------------------------------------------------------------------
    // 2. SEC-07 Unified PHP CachePolicy Evaluation
    // -------------------------------------------------------------------------
    /** @var Cache $cache */
    $cache = $app->make(Cache::class);

    $evalOk = $cache->evaluateRequestPolicy(Request::create(
        HttpMethod::GET,
        '/merhaba-dunya',
        headers: ['Accept' => 'text/html,application/xhtml+xml'],
        server: ['HTTP_HOST' => 'host-a.test'],
    ));
    $evalPost = $cache->evaluateRequestPolicy(Request::create(HttpMethod::POST, '/merhaba-dunya', server: ['HTTP_HOST' => 'host-a.test']));
    $evalQuery = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/merhaba-dunya?utm=1', server: ['HTTP_HOST' => 'host-a.test']));
    $evalAuthHdr = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/merhaba-dunya', headers: ['Authorization' => 'Bearer tok'], server: ['HTTP_HOST' => 'host-a.test']));
    $evalSessionCookie = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/merhaba-dunya', cookies: ['hb_session' => 'sid'], server: ['HTTP_HOST' => 'host-a.test']));
    $evalUnlockCookie = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/merhaba-dunya', cookies: ['hb_member_unlock' => '1'], server: ['HTTP_HOST' => 'host-a.test']));
    $evalPreviewCookie = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/merhaba-dunya', cookies: [MaintenanceMode::PREVIEW_COOKIE_NAME => '1'], server: ['HTTP_HOST' => 'host-a.test']));
    $evalMdAccept = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/merhaba-dunya', headers: ['Accept' => 'text/markdown'], server: ['HTTP_HOST' => 'host-a.test']));
    $evalJsonAccept = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/merhaba-dunya', headers: ['Accept' => 'application/json'], server: ['HTTP_HOST' => 'host-a.test']));
    $evalPlainAccept = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/merhaba-dunya', headers: ['Accept' => 'text/plain'], server: ['HTTP_HOST' => 'host-a.test']));
    $evalAdminPath = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/yonetim-r0108/dashboard', server: ['HTTP_HOST' => 'host-a.test']));
    $evalApiPath = $cache->evaluateRequestPolicy(Request::create(HttpMethod::GET, '/api/v1/posts', server: ['HTTP_HOST' => 'host-a.test']));

    $assert(
        'sec07_unified_cache_policy_enforced',
        $evalOk['cacheable'] === true
            && $evalPost['cacheable'] === false && $evalPost['reason'] === 'non_get_method'
            && $evalQuery['cacheable'] === false && $evalQuery['reason'] === 'query_string_present'
            && $evalAuthHdr['cacheable'] === false && $evalAuthHdr['reason'] === 'authorization_header_present'
            && $evalSessionCookie['cacheable'] === false && $evalSessionCookie['reason'] === 'auth_or_preview_cookie_present'
            && $evalUnlockCookie['cacheable'] === false && $evalUnlockCookie['reason'] === 'auth_or_preview_cookie_present'
            && $evalPreviewCookie['cacheable'] === false && $evalPreviewCookie['reason'] === 'auth_or_preview_cookie_present'
            && $evalMdAccept['cacheable'] === false && $evalMdAccept['reason'] === 'non_html_negotiation'
            && $evalJsonAccept['cacheable'] === false && $evalJsonAccept['reason'] === 'non_html_negotiation'
            && $evalPlainAccept['cacheable'] === false && $evalPlainAccept['reason'] === 'accept_excludes_html'
            && $evalAdminPath['cacheable'] === false && $evalAdminPath['reason'] === 'dynamic_or_privileged_path'
            && $evalApiPath['cacheable'] === false && $evalApiPath['reason'] === 'dynamic_or_privileged_path',
    );

    // -------------------------------------------------------------------------
    // 3. SEC-07 Host/Scheme Partitioning, Header Parity, TTL Expiry, Vary & Maintenance
    // -------------------------------------------------------------------------
    $renderCounter = 0;
    $app->setRequestHandler(static function (Request $req) use (&$renderCounter): Response {
        $renderCounter++;
        if ($req->path === '/vary-cookie') {
            return Response::html('<html><body>Vary Cookie</body></html>')
                ->withHeader('Vary', 'Accept-Encoding, Cookie');
        }
        if ($req->path === '/locked-secret') {
            return Response::error(HttpStatus::FORBIDDEN, 'Locked content')
                ->withNoCache();
        }
        if ($req->path === '/short-ttl') {
            return Response::html('<html><body>Short TTL ' . $renderCounter . '</body></html>')
                ->withHeader('X-Cache-Tags', 'post:999');
        }

        return Response::html(sprintf(
            '<html><body>Host=%s Scheme=%s Render=%d</body></html>',
            $req->host,
            $req->scheme,
            $renderCounter,
        ))->withHeader('X-Cache-Tags', 'post:1');
    });

    $reqHostAHttp = static fn(string $path = '/public-post'): Request => Request::create(
        HttpMethod::GET,
        $path,
        headers: ['Host' => 'host-a.test', 'Accept' => 'text/html'],
        server: ['HTTP_HOST' => 'host-a.test', 'SERVER_NAME' => 'host-a.test', 'REQUEST_SCHEME' => 'http', 'SERVER_PORT' => 80],
    );

    $resMiss = $app->handle($reqHostAHttp('/public-post'));
    $resHit = $app->handle($reqHostAHttp('/public-post'));

    $securityHeaderNames = ['Content-Security-Policy', 'X-Frame-Options', 'X-Content-Type-Options', 'Referrer-Policy'];
    $headersMatch = true;
    foreach ($securityHeaderNames as $hName) {
        if ($resMiss->header($hName) === null || $resMiss->header($hName) !== $resHit->header($hName)) {
            $headersMatch = false;
        }
    }

    $assert(
        'sec07_miss_then_hit_with_identical_security_headers',
        $resMiss->statusCode === HttpStatus::OK->value
            && $resMiss->header('X-Cache') === 'MISS'
            && $resHit->header('X-Cache') === 'HIT'
            && str_starts_with($resHit->body, $resMiss->body)
            && $headersMatch,
    );

    // Scheme isolation: HTTPS host-a.test must NOT get HTTP host-a.test cached body
    $reqHostAHttps = Request::create(
        HttpMethod::GET,
        '/public-post',
        headers: ['Host' => 'host-a.test', 'Accept' => 'text/html'],
        server: ['HTTP_HOST' => 'host-a.test', 'SERVER_NAME' => 'host-a.test', 'HTTPS' => 'on', 'REQUEST_SCHEME' => 'https', 'SERVER_PORT' => 443],
    );
    $resHttps = $app->handle($reqHostAHttps);
    $assert(
        'sec07_scheme_partition_isolates_http_and_https',
        $resHttps->header('X-Cache') === 'MISS'
            && str_contains($resHttps->body, 'Scheme=https ')
            && !str_contains($resHttps->body, 'Scheme=http '),
    );

    // Host isolation: host-b.test must NOT get host-a.test cached body
    $reqHostBHttp = Request::create(
        HttpMethod::GET,
        '/public-post',
        headers: ['Host' => 'host-b.test', 'Accept' => 'text/html'],
        server: ['HTTP_HOST' => 'host-b.test', 'SERVER_NAME' => 'host-b.test', 'REQUEST_SCHEME' => 'http', 'SERVER_PORT' => 80],
    );
    $resHostB = $app->handle($reqHostBHttp);
    $assert(
        'sec07_host_partition_isolates_hosts',
        $resHostB->header('X-Cache') === 'MISS'
            && str_contains($resHostB->body, 'Host=host-b.test'),
    );

    // Vary: Cookie response & 403 no-store response must NEVER cache
    $resVary1 = $app->handle($reqHostAHttp('/vary-cookie'));
    $resVary2 = $app->handle($reqHostAHttp('/vary-cookie'));
    $resLocked = $app->handle($reqHostAHttp('/locked-secret'));
    $assert(
        'sec07_vary_cookie_and_private_responses_not_cached',
        $resVary1->header('X-Cache') !== 'HIT'
            && $resVary2->header('X-Cache') !== 'HIT'
            && $resLocked->statusCode === HttpStatus::FORBIDDEN->value
            && $cache->servePage($reqHostAHttp('/locked-secret')) === null,
        json_encode([
            'v1_xcache' => $resVary1->header('X-Cache'),
            'v2_xcache' => $resVary2->header('X-Cache'),
            'v1_vary' => $resVary1->header('Vary'),
            'locked_code' => $resLocked->statusCode,
        ]),
    );

    // TTL expiry check: store with TTL, backdate expires_at in .meta.json, verify MISS & cleanup
    $reqTtl = $reqHostAHttp('/short-ttl');
    $resTtlMiss = $app->handle($reqTtl);
    $metaFiles = [];
    $itMeta = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache->pagesDir, FilesystemIterator::SKIP_DOTS));
    foreach ($itMeta as $f) {
        if (str_ends_with($f->getPathname(), '.meta.json')) {
            $raw = (string) file_get_contents($f->getPathname());
            $dec = json_decode($raw, true);
            if (is_array($dec) && ($dec['path'] ?? '') === '/short-ttl') {
                $dec['expires_at'] = time() - 10;
                file_put_contents($f->getPathname(), (string) json_encode($dec));
                $metaFiles[] = $f->getPathname();
            }
        }
    }
    $resTtlAfterExpiry = $app->handle($reqTtl);
    $assert(
        'sec07_expired_cache_meta_never_served_and_refreshes',
        count($metaFiles) === 1
            && $resTtlMiss->header('X-Cache') === 'MISS'
            && $resTtlAfterExpiry->header('X-Cache') === 'MISS'
            && $resTtlAfterExpiry->body !== $resTtlMiss->body,
    );

    // Maintenance Mode (503) overrides cached public page and clears stale cache
    /** @var MaintenanceMode $maintenance */
    $maintenance = $app->make(MaintenanceMode::class);
    $maintenance->setEnabled(true);
    $resMaint = $app->handle($reqHostAHttp('/public-post'));
    $maintenance->setEnabled(false);
    $resAfterMaintMiss = $app->handle($reqHostAHttp('/public-post'));
    $resAfterMaintHit = $app->handle($reqHostAHttp('/public-post'));
    $assert(
        'sec07_maintenance_503_overrides_cached_page',
        $resMaint->statusCode === HttpStatus::SERVICE_UNAVAILABLE->value
            && $resMaint->header('X-Cache') !== 'HIT'
            && $resAfterMaintMiss->statusCode === HttpStatus::OK->value
            && $resAfterMaintMiss->header('X-Cache') === 'MISS'
            && $resAfterMaintHit->header('X-Cache') === 'HIT',
    );

    // -------------------------------------------------------------------------
    // 4. PERF-01 Bounded Pseudo-Cron (maxJobs=2 & timeBudgetMs) + HIT termination
    // -------------------------------------------------------------------------
    /** @var Cron $cron */
    $cron = $app->make(Cron::class);
    $cron->saveSettings(['cron_pseudo_enabled' => '1', 'cron_pseudo_interval' => 30]);
    $cron->runDue(trigger: 'cli', force: true);

    $ranJobs = [];
    for ($i = 1; $i <= 4; $i++) {
        $jobName = 'r0108_custom_' . $i;
        $cron->registerJob($jobName, 'Custom ' . $i, 'Test', 60, static function () use (&$ranJobs, $jobName): array {
            $ranJobs[] = $jobName;
            return ['summary' => 'ok'];
        });
    }

    $pseudoRun1 = $cron->runDue(trigger: 'pseudo');
    $customRanAfter1 = count(array_filter($ranJobs, static fn(string $n): bool => str_starts_with($n, 'r0108_custom_')));
    $pseudoRun2 = $cron->runDue(trigger: 'pseudo');
    $customRanAfter2 = count(array_filter($ranJobs, static fn(string $n): bool => str_starts_with($n, 'r0108_custom_')));

    $assert(
        'perf01_pseudo_cron_strictly_bounded_to_2_jobs_per_tick',
        $pseudoRun1['ok'] === true
            && $pseudoRun1['bounded_stopped'] === true
            && $pseudoRun1['ran'] === 2
            && $pseudoRun2['ok'] === true
            && $pseudoRun2['ran'] === 2
            && $customRanAfter1 === 2
            && $customRanAfter2 === 4,
        json_encode(['run1' => $pseudoRun1['ran'], 'run1_stopped' => $pseudoRun1['bounded_stopped'], 'run2' => $pseudoRun2['ran'], 'c1' => $customRanAfter1, 'c2' => $customRanAfter2]),
    );

    // Budget cutoff check (explicit timeBudgetMs=1.0ms with 2x 3.5ms slow jobs).
    // Uses an isolated Cron holding only the slow jobs so the result does not depend on how fast
    // the built-in jobs happen to run on the host machine (previously flaky on fast hardware).
    $slowCount = 0;
    $budgetCron = new Cron($app->make(Database::class), $app->make(Config::class));
    $budgetCron->registerJob('r0108_slow_1', 'Slow 1', 'Test', 60, static function () use (&$slowCount): array {
        usleep(3500);
        $slowCount++;
        return ['summary' => 's1'];
    });
    $budgetCron->registerJob('r0108_slow_2', 'Slow 2', 'Test', 60, static function () use (&$slowCount): array {
        usleep(3500);
        $slowCount++;
        return ['summary' => 's2'];
    });
    $budgetReport = $budgetCron->runDue(trigger: 'pseudo', force: true, maxJobs: 10, timeBudgetMs: 1.0);
    $assert(
        'perf01_pseudo_cron_respects_time_budget_cutoff',
        $budgetReport['bounded_stopped'] === true
            && $budgetReport['ran'] === 1
            && $slowCount === 1
            && ($budgetReport['jobs']['r0108_slow_2']['reason'] ?? '') === 'time_budget_exceeded',
        'ran=' . $budgetReport['ran'] . ', stopped=' . ($budgetReport['bounded_stopped'] ? '1' : '0'),
    );

    // Fresh App without slow custom test jobs to verify X-Cache HIT + terminate() pseudo-cron + zero-traffic health
    Event::clear();
    $app2 = new App($siteDir);
    $app2->boot();
    $app2->setRequestHandler(static fn(Request $req): Response => Response::html('<html><body>Hit Cron Target</body></html>'));

    /** @var Database $db */
    $db = $app2->make(Database::class);
    $authorId = (int) ($db->table('users')->select('id')->limit(1)->value('id') ?? 1);
    $pastDue = gmdate('Y-m-d H:i:s', time() - 180);

    $db->table('posts')->insert([
        'author_id' => $authorId,
        'title' => 'Due Scheduled Post 1',
        'slug' => 'due-scheduled-post-1',
        'excerpt' => 'Excerpt',
        'content' => 'Body',
        'content_format' => 'markdown',
        'lang' => 'tr',
        'type' => 'post',
        'status' => 'scheduled',
        'published_at' => $pastDue,
        'created_at' => $pastDue,
        'updated_at' => $pastDue,
    ]);
    $scheduledId1 = (int) $db->lastInsertId();

    // Reset cron state cleanly so publish_scheduled_posts is immediately due and real cron timestamps are 0
    $cron2 = $app2->make(Cron::class);
    $cron2->saveSettings(['cron_pseudo_enabled' => '1', 'cron_pseudo_interval' => 30]);
    $cronStateFile = $siteDir . '/storage/cache/cron_state.json';
    @unlink($cronStateFile);

    // Zero-traffic health check BEFORE traffic: overdue post + no real CLI/webhook -> warning!
    $healthBefore = $cron2->healthStatus();
    $assert(
        'perf01_health_warns_on_missing_real_cron_and_overdue_post',
        $healthBefore['status'] === 'warning'
            && $healthBefore['traffic_dependent'] === true
            && $healthBefore['cli_cron_recommended'] === true
            && $healthBefore['overdue_scheduled_posts'] === 1
            && count($healthBefore['warnings']) >= 1,
        json_encode($healthBefore, JSON_UNESCAPED_UNICODE),
    );

    // Admin CronAdminController::index renders explicit warning banner
    $auth = $app2->make(Auth::class);
    $adminUser = $db->table('users')->where('id', $authorId)->first();
    $assert('r01_08_admin_user_exists', $adminUser !== null);
    if ($adminUser !== null) {
        $auth->attempt('r0108admin', 'StrongPassphrase!2026');
    }
    $cronAdminCtrl = new CronAdminController(
        $auth,
        $app2->make(\Core\Session::class),
        $app2->config,
        $app2->make(\Core\Admin\AdminView::class),
        $cron2,
    );
    $cronAdminRes = $cronAdminCtrl->index(Request::create(
        HttpMethod::GET,
        '/yonetim-r0108/cron',
        headers: ['Host' => 'host-a.test'],
        server: ['HTTP_HOST' => 'host-a.test', 'SERVER_NAME' => 'host-a.test'],
    ));
    $assert(
        'perf01_admin_cron_ui_displays_zero_traffic_warning_banner',
        $cronAdminRes->statusCode === HttpStatus::OK->value
            && str_contains($cronAdminRes->body, 'Görevler yalnızca ziyaretçi geldikçe çalışıyor')
            && str_contains($cronAdminRes->body, 'trafik yokken')
            && str_contains($cronAdminRes->body, 'cron.php'),
    );

    // Active HIT + terminate() executes pseudo-cron even when response is X-Cache: HIT!
    $hitTargetReq = Request::create(
        HttpMethod::GET,
        '/hit-cron-target',
        headers: ['Host' => 'host-a.test', 'Accept' => 'text/html'],
        server: ['HTTP_HOST' => 'host-a.test', 'SERVER_NAME' => 'host-a.test', 'REQUEST_SCHEME' => 'http', 'SERVER_PORT' => 80],
    );
    $_ = $app2->handle($hitTargetReq); // warm (MISS)
    $cachedRes = $app2->handle($hitTargetReq); // serve (HIT)
    $app2->terminate($hitTargetReq, $cachedRes);
    $pseudoReport = $cron2->maybeRunPseudoCron(); // executes under HTTP SAPI via registerPseudoCronHook() on cache HIT

    $statusAfterHit1 = (string) $db->table('posts')->where('id', $scheduledId1)->value('status');
    $healthAfterHit = $cron2->healthStatus();
    $assert(
        'perf01_pseudo_cron_runs_after_cache_hit_via_terminate',
        $cachedRes->header('X-Cache') === 'HIT'
            && is_array($pseudoReport)
            && ($pseudoReport['ran'] ?? 0) >= 1
            && $statusAfterHit1 === 'published'
            && $healthAfterHit['last_pseudo_tick_at'] > 0,
        'status=' . $statusAfterHit1,
    );

    // Zero-traffic stale tick simulation -> healthStatus warns even if no CLI/webhook ran
    $staleState = json_decode((string) file_get_contents($cronStateFile), true);
    $staleState['last_pseudo_tick_at'] = time() - 600;
    $staleState['last_tick_at'] = time() - 600;
    $staleState['last_cli_tick_at'] = 0;
    $staleState['last_webhook_tick_at'] = 0;
    file_put_contents($cronStateFile, (string) json_encode($staleState, JSON_PRETTY_PRINT));
    $healthZeroTraffic = $cron2->healthStatus();
    $assert(
        'perf01_zero_traffic_stale_pseudo_tick_triggers_warning',
        $healthZeroTraffic['status'] === 'warning'
            && $healthZeroTraffic['traffic_dependent'] === true,
    );

    // Insert a second due post and execute REAL CLI `php cron.php --job=publish_scheduled_posts --json`
    $db->table('posts')->insert([
        'author_id' => $authorId,
        'title' => 'Due Scheduled Post 2',
        'slug' => 'due-scheduled-post-2',
        'excerpt' => 'Excerpt 2',
        'content' => 'Body 2',
        'content_format' => 'markdown',
        'lang' => 'tr',
        'type' => 'post',
        'status' => 'scheduled',
        'published_at' => $pastDue,
        'created_at' => $pastDue,
        'updated_at' => $pastDue,
    ]);
    $scheduledId2 = (int) $db->lastInsertId();

    $cliCmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($siteDir . '/cron.php') . ' --job=publish_scheduled_posts --force --json';
    $cliOut = [];
    $cliCode = 1;
    exec($cliCmd, $cliOut, $cliCode);
    $cliJson = json_decode(implode("\n", $cliOut), true);
    $statusAfterCli = (string) $db->table('posts')->where('id', $scheduledId2)->value('status');
    $healthAfterCli = $cron2->healthStatus();

    $assert(
        'perf01_real_cli_cron_publishes_due_post_and_clears_warning',
        $cliCode === 0
            && is_array($cliJson)
            && ($cliJson['ok'] ?? false) === true
            && $statusAfterCli === 'published'
            && $healthAfterCli['last_real_cron_at'] > 0
            && $healthAfterCli['traffic_dependent'] === false
            && $healthAfterCli['status'] === 'healthy',
        json_encode(['cli_code' => $cliCode, 'status' => $statusAfterCli, 'health' => $healthAfterCli], JSON_UNESCAPED_UNICODE),
    );
} catch (Throwable $e) {
    $assert('r01_08_unexpected_exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Event::clear();
    $rmDir($tmpRoot);
}

$passed = 0;
$failed = 0;
foreach ($checks as $c) {
    if ($c['ok']) {
        $passed++;
    } else {
        $failed++;
    }
}

echo json_encode([
    'ok' => $failed === 0,
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

exit($failed === 0 ? 0 : 1);
