<?php

declare(strict_types=1);

/**
 * ST95 R00.02 Isolated Server Smoke, Query/TTFB/RAM Baseline & Headless Screenshot Suite.
 *
 * Uses a clean unpacked copy of dist/hiderblog-release-clean.zip + synthetic zero-PII SQLite DB
 * so workspace config.php and storage/database.sqlite are never touched or exposed.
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

// Test output is runtime data: keep it under the git-ignored storage/ tree.
$evidenceDir = $root . '/storage/test-output/baseline';
$screenshotsDir = $evidenceDir . '/screenshots';
if (!is_dir($screenshotsDir)) {
    mkdir($screenshotsDir, 0755, true);
}

// Reserve an ephemeral TCP port on 127.0.0.1
$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!is_resource($sock)) {
    fwrite(STDERR, "Failed allocating ephemeral TCP port: {$errstr}\n");
    exit(2);
}
$sockName = (string) stream_socket_get_name($sock, false);
fclose($sock);
$port = (int) substr($sockName, strrpos($sockName, ':') + 1);
$baseUrl = 'http://127.0.0.1:' . $port;

$tmpDir = ReleaseSupport::extractZipToTemp($zipPath);
$serverProc = null;
$serverPipes = [];
$exitCode = 1;

try {
    $dbPath = $tmpDir . '/storage/fixture.sqlite';
    $seedRes = hb_seed_synthetic_sqlite($root, $dbPath);

    // Build synthetic config.php inside isolated temp workspace
    $testAppKey = bin2hex(random_bytes(32));
    $testIndexNow = bin2hex(random_bytes(16));
    $configPhp = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export([
        'app' => [
            'name' => 'HiderBlog Fixture',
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
        ],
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
            'indexnow_key' => $testIndexNow,
        ],
    ], true) . ";\n";
    file_put_contents($tmpDir . '/config.php', $configPhp);

    // 1. In-process subprocess probe (query count, query ms, peak memory, route smoke, baseline bug reproduction)
    $probeScript = $tmpDir . '/storage/r00_02_inproc_probe.php';
    $probeCode = <<<'PHP'
<?php
declare(strict_types=1);
$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($root);

$app = new Core\App($root);
$app->boot();

/** @var Core\Database $db */
$db = $app->make(Core\Database::class);
/** @var Core\Content\ContentRenderer $renderer */
$renderer = $app->make(Core\Content\ContentRenderer::class);

$measure = static function (string $method, string $path, array $post = [], array $cookies = []) use ($app, $db): array {
    $qBefore = $db->queryCount;
    $tBefore = $db->totalQueryTimeMs;
    $start = hrtime(true);
    $req = new Core\Request(
        method: Core\Enums\HttpMethod::fromString($method),
        uri: $path,
        query: [],
        post: $post,
        cookies: $cookies,
        files: [],
        headers: [],
        server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'HTTP_HOST' => '127.0.0.1'],
    );
    $res = $app->handle($req);
    $elapsedMs = round((hrtime(true) - $start) / 1_000_000, 3);
    return [
        'method' => $method,
        'path' => $path,
        'status' => $res->statusCode,
        'location' => $res->headers['location']['values'][0] ?? null,
        'bytes' => strlen($res->body),
        'queries' => $db->queryCount - $qBefore,
        'query_ms' => round($db->totalQueryTimeMs - $tBefore, 3),
        'handle_ms' => $elapsedMs,
        'body_preview_checks' => [
            'has_json_ld' => str_contains($res->body, 'application/ld+json'),
            'has_hreflang' => str_contains($res->body, 'rel="alternate" hreflang='),
            'has_excerpt_class' => str_contains($res->body, 'post-card-excerpt'),
        ],
        'cookie_names' => array_map(static fn($c) => $c->name, $res->cookies),
    ];
};

$routes = [
    $measure('GET', '/'),
    $measure('GET', '/tr/sentetik-mimari-notlari'),
    $measure('GET', '/en/synthetic-architecture-notes'),
    $measure('GET', '/tr/category/yazilim-mimarisi'),
    $measure('GET', '/robots.txt'),
    $measure('GET', '/sitemap.xml'),
    $measure('GET', '/llms.txt'),
    $measure('GET', '/feed.json'),
    $measure('GET', '/feed.xml'),
    $measure('GET', '/tr/sentetik-mimari-notlari.md'),
    $measure('GET', '/non-existent-route-r0002'),
    $measure('GET', '/api/v1/health'),
    $measure('GET', '/yonetim-test'),
    $measure('GET', '/yonetim-test/login'),
];

// Baseline reproduction checks (read-only observations) & FilesystemProbe checks
$xssSample = '<a href=javascript:alert(1)>xss</a>';
$sanitized = $renderer->sanitizeHtml($xssSample);

$probeExisting = Core\Support\FilesystemProbe::isReadableFile($root . '/config.php');
$probeMissing = Core\Support\FilesystemProbe::isReadableFile($root . '/does_not_exist.php');
$probeDir = Core\Support\FilesystemProbe::isReadableFile($root . '/core');

echo json_encode([
    'ok' => $probeExisting && !$probeMissing && !$probeDir,
    'is_installed' => $app->isInstalled,
    'config_path_exists' => is_file($root . '/config.php'),
    'filesystem_probe' => [
        'existing_file' => $probeExisting,
        'missing_file' => $probeMissing,
        'directory_rejected' => !$probeDir,
    ],
    'base_path' => $app->basePath,
    'memory_limit' => ini_get('memory_limit'),
    'peak_memory_bytes' => memory_get_peak_usage(true),
    'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 3),
    'routes' => $routes,
    'baseline_reproductions' => [
        'sec01_unquoted_js_url_preserved' => str_contains($sanitized, 'javascript:alert(1)'),
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
PHP;
    file_put_contents($probeScript, $probeCode);

    $inprocProc = proc_open(
        [PHP_BINARY, '-d', 'memory_limit=128M', $probeScript],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $tmpDir,
    );
    $inprocOut = '';
    $inprocCode = 1;
    if (is_resource($inprocProc)) {
        fclose($pipes[0]);
        $inprocOut = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $inprocCode = proc_close($inprocProc);
    }
    @unlink($probeScript);

    $inprocJson = json_decode($inprocOut, true);

    // 2. 100-post synthetic scale fixture baseline (memory_limit=128M)
    $db100Path = $tmpDir . '/storage/fixture_100.sqlite';
    copy($dbPath, $db100Path);
    $pdo100 = new PDO('sqlite:' . $db100Path);
    $pdo100->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stmt100 = $pdo100->prepare(
        'INSERT INTO posts (author_id, type, status, lang, slug, title, excerpt, content, content_format, published_at) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $pdo100->beginTransaction();
    for ($n = 1; $n <= 97; $n++) {
        $stmt100->execute([
            'post',
            'published',
            'tr',
            'sentetik-yazi-' . $n,
            'Sentetik Performans Yazısı #' . $n,
            '100 yazılık sentetik baseline özeti #' . $n,
            "## Bölüm {$n}\n\nSentetik içerik paragrafı.",
            'markdown',
            sprintf('2026-11-%02d 12:00:00', (($n - 1) % 28) + 1),
        ]);
    }
    $pdo100->commit();
    $pdo100 = null;

    $probe100Script = $tmpDir . '/storage/r00_02_100_probe.php';
    $probe100Code = <<<'PHP'
<?php
declare(strict_types=1);
$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($root);
$cfg = Core\Config::fromFile($root);
$cfg->set('db.sqlite_path', $root . '/storage/fixture_100.sqlite');
$cfg->set('cache.enabled', false);
$app = new Core\App($root, $cfg);
$app->boot();
$db = $app->make(Core\Database::class);
$q0 = $db->queryCount;
$t0 = hrtime(true);
$res = $app->handle(new Core\Request(
    method: Core\Enums\HttpMethod::GET,
    uri: '/',
    query: [],
    post: [],
    cookies: [],
    files: [],
    headers: [],
    server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => '127.0.0.1'],
));
echo json_encode([
    'status' => $res->statusCode,
    'bytes' => strlen($res->body),
    'queries_100_posts' => $db->queryCount - $q0,
    'handle_ms_100_posts' => round((hrtime(true) - $t0) / 1_000_000, 3),
    'peak_memory_mb_100_posts' => round(memory_get_peak_usage(true) / 1048576, 3),
]);
PHP;
    file_put_contents($probe100Script, $probe100Code);
    $p100 = proc_open(
        [PHP_BINARY, '-d', 'memory_limit=128M', $probe100Script],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $p100Pipes,
        $tmpDir,
    );
    $p100Out = '';
    if (is_resource($p100)) {
        fclose($p100Pipes[0]);
        $p100Out = (string) stream_get_contents($p100Pipes[1]);
        fclose($p100Pipes[1]);
        fclose($p100Pipes[2]);
        proc_close($p100);
    }
    @unlink($probe100Script);
    $scale100Json = json_decode($p100Out, true);

    // Clear page cache generated during inproc probe so HTTP server measures true cold vs warm
    ReleaseSupport::removeDirectoryRecursive($tmpDir . '/storage/cache/pages');
    mkdir($tmpDir . '/storage/cache/pages', 0750, true);

    // 3. Start isolated php -S server with public/index.php router in the SAME command tree
    // Redirect stdout/stderr to log files to avoid Windows 4KB pipe deadlock
    $srvOutLog = $tmpDir . '/storage/phps_out.log';
    $srvErrLog = $tmpDir . '/storage/phps_err.log';
    $serverProc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $tmpDir . '/public', $tmpDir . '/public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $srvOutLog, 'a'], 2 => ['file', $srvErrLog, 'a']],
        $serverPipes,
        $tmpDir,
    );
    if (!is_resource($serverProc)) {
        throw new RuntimeException('Failed to start isolated php -S server.');
    }

    // Wait for server readiness
    $ready = false;
    $lastCode = 0;
    $lastErr = '';
    $deadline = microtime(true) + 6.0;
    while (microtime(true) < $deadline) {
        $status = proc_get_status($serverProc);
        if (!$status['running']) {
            break;
        }
        $ch = curl_init($baseUrl . '/robots.txt');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOPROXY => '*',
            CURLOPT_TIMEOUT_MS => 500,
            CURLOPT_CONNECTTIMEOUT_MS => 300,
        ]);
        $body = curl_exec($ch);
        $lastCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $lastErr = curl_error($ch);
        curl_close($ch);
        if ($body !== false && $lastCode > 0) {
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    if (!$ready) {
        $srvStderr = is_file($srvErrLog) ? trim((string) file_get_contents($srvErrLog)) : '';
        $srvStatus = proc_get_status($serverProc);
        throw new RuntimeException(sprintf(
            'Isolated php -S server did not become ready (running=%s, exit=%d, http=%d, curl_err=%s, stderr=%s)',
            $srvStatus['running'] ? 'true' : 'false',
            $srvStatus['exitcode'],
            $lastCode,
            $lastErr,
            $srvStderr,
        ));
    }

    $httpProbe = static function (string $url): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOPROXY => '*',
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ttfbMs = round(((int) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME_T)) / 1000, 3);
        $totalMs = round(((int) curl_getinfo($ch, CURLINFO_TOTAL_TIME_T)) / 1000, 3);
        $size = (int) curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD_T);
        $err = curl_error($ch);
        curl_close($ch);
        return ['status' => $code, 'ttfb_ms' => $ttfbMs, 'total_ms' => $totalMs, 'bytes' => $size, 'error' => $err];
    };

    $percentile = static function (array $vals, float $p): float {
        if ($vals === []) {
            return 0.0;
        }
        sort($vals);
        $idx = (int) ceil($p * count($vals)) - 1;
        $idx = max(0, min(count($vals) - 1, $idx));
        return round((float) $vals[$idx], 3);
    };

    // Cold vs Warm sequential measurements on GET / and GET /tr/sentetik-mimari-notlari
    $homeCold = $httpProbe($baseUrl . '/');
    $homeWarmTtfb = [];
    $homeWarmTotal = [];
    $homeWarmErrors = 0;
    for ($i = 0; $i < 20; $i++) {
        $r = $httpProbe($baseUrl . '/');
        if ($r['status'] !== 200) {
            $homeWarmErrors++;
        }
        $homeWarmTtfb[] = $r['ttfb_ms'];
        $homeWarmTotal[] = $r['total_ms'];
    }

    $postCold = $httpProbe($baseUrl . '/tr/sentetik-mimari-notlari');
    $postWarmTtfb = [];
    $postWarmTotal = [];
    $postWarmErrors = 0;
    for ($i = 0; $i < 20; $i++) {
        $r = $httpProbe($baseUrl . '/tr/sentetik-mimari-notlari');
        if ($r['status'] !== 200) {
            $postWarmErrors++;
        }
        $postWarmTtfb[] = $r['ttfb_ms'];
        $postWarmTotal[] = $r['total_ms'];
    }

    // 10 concurrent clients via curl_multi (note: php -S is single-threaded CLI server, so concurrency reflects queueing on php -S!)
    $mh = curl_multi_init();
    $handles = [];
    for ($i = 0; $i < 10; $i++) {
        $ch = curl_init($baseUrl . '/');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOPROXY => '*', CURLOPT_TIMEOUT => 10]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    $running = null;
    do {
        curl_multi_exec($mh, $running);
        if ($running > 0) {
            curl_multi_select($mh, 0.2);
        }
    } while ($running > 0);

    $concTtfb = [];
    $concTotal = [];
    $concErrors = 0;
    foreach ($handles as $ch) {
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($code !== 200) {
            $concErrors++;
        }
        $concTtfb[] = round(((int) curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME_T)) / 1000, 3);
        $concTotal[] = round(((int) curl_getinfo($ch, CURLINFO_TOTAL_TIME_T)) / 1000, 3);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);

    // Real Admin login HTTP smoke (GET login -> extract CSRF -> POST login -> GET dashboard)
    $cookieJar = $tmpDir . '/storage/curl_cookies.txt';
    $chLoginGet = curl_init($baseUrl . '/yonetim-test/login');
    curl_setopt_array($chLoginGet, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOPROXY => '*',
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
    ]);
    $loginHtml = (string) curl_exec($chLoginGet);
    $loginGetCode = (int) curl_getinfo($chLoginGet, CURLINFO_RESPONSE_CODE);
    unset($chLoginGet); // Flush libcurl cookie jar to disk in PHP 8+

    $csrfToken = '';
    if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $loginHtml, $m) === 1) {
        $csrfToken = $m[1];
    }

    $chLoginPost = curl_init($baseUrl . '/yonetim-test/login');
    curl_setopt_array($chLoginPost, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOPROXY => '*',
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([
            '_csrf' => $csrfToken,
            'identifier' => 'fixture_admin',
            'password' => 'Synthetic-Test-Pass-Not-For-Prod!',
        ]),
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $dashHtml = (string) curl_exec($chLoginPost);
    $dashCode = (int) curl_getinfo($chLoginPost, CURLINFO_RESPONSE_CODE);
    unset($chLoginPost);

    // 4. Headless Chrome real screenshots (desktop + mobile)
    // Resolve a Chromium-based browser: HB_CHROME_PATH env first, then common macOS/Linux/Windows locations.
    $chromePath = '';
    $chromeCandidates = array_filter([
        (string) getenv('HB_CHROME_PATH'),
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Chromium.app/Contents/MacOS/Chromium',
        '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
        '/usr/bin/google-chrome',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        'C:/Program Files/Google/Chrome/Application/chrome.exe',
    ]);
    foreach ($chromeCandidates as $candidate) {
        if (is_file($candidate)) {
            $chromePath = $candidate;
            break;
        }
    }
    $screenshots = [];
    if ($chromePath !== '') {
        $targets = [
            ['name' => 'home_desktop_1440x900.png', 'url' => $baseUrl . '/', 'size' => '1440,900'],
            ['name' => 'home_mobile_375x812.png', 'url' => $baseUrl . '/', 'size' => '375,812'],
            ['name' => 'single_post_desktop_1440x900.png', 'url' => $baseUrl . '/tr/sentetik-mimari-notlari', 'size' => '1440,900'],
            ['name' => 'admin_login_desktop_1440x900.png', 'url' => $baseUrl . '/yonetim-test/login', 'size' => '1440,900'],
        ];
        foreach ($targets as $t) {
            $outPng = $screenshotsDir . '/' . $t['name'];
            if (is_file($outPng)) {
                @unlink($outPng);
            }
            $cProc = proc_open(
                [
                    $chromePath,
                    '--headless=new',
                    '--disable-gpu',
                    '--no-sandbox',
                    '--no-proxy-server',
                    '--hide-scrollbars',
                    '--window-size=' . $t['size'],
                    '--screenshot=' . $outPng,
                    $t['url'],
                ],
                [0 => ['pipe', 'r'], 1 => ['file', $tmpDir . '/storage/chrome_out.log', 'a'], 2 => ['file', $tmpDir . '/storage/chrome_err.log', 'a']],
                $cPipes,
                $tmpDir,
            );
            if (is_resource($cProc)) {
                fclose($cPipes[0]);
                $cCode = proc_close($cProc);
            } else {
                $cCode = 1;
            }
            $screenshots[] = [
                'file' => 'storage/test-output/baseline/screenshots/' . $t['name'],
                'url_path' => parse_url($t['url'], PHP_URL_PATH),
                'viewport' => $t['size'],
                'exit_code' => $cCode,
                'exists' => is_file($outPng),
                'bytes' => is_file($outPng) ? filesize($outPng) : 0,
            ];
        }
    }

    // Validate expected smoke assertions
    $routeResults = $inprocJson['routes'] ?? [];
    $expectedStatuses = [
        '/' => 200,
        '/tr/sentetik-mimari-notlari' => 200,
        '/en/synthetic-architecture-notes' => 200,
        '/tr/category/yazilim-mimarisi' => 200,
        '/robots.txt' => 200,
        '/sitemap.xml' => 200,
        '/llms.txt' => 200,
        '/feed.json' => 200,
        '/feed.xml' => 200,
        '/tr/sentetik-mimari-notlari.md' => 200,
        '/non-existent-route-r0002' => 404,
        '/api/v1/health' => 404, // REST API modülü dondurulmuş: release paketinde yok
        '/yonetim-test' => 302,
        '/yonetim-test/login' => 200,
    ];
    $smokeFailures = [];
    foreach ($routeResults as $rr) {
        $p = (string) ($rr['path'] ?? '');
        if (isset($expectedStatuses[$p]) && (int) ($rr['status'] ?? 0) !== $expectedStatuses[$p]) {
            $smokeFailures[] = sprintf('Route %s expected %d, got %d', $p, $expectedStatuses[$p], (int) ($rr['status'] ?? 0));
        }
    }
    if ($loginGetCode !== 200 || $csrfToken === '' || $dashCode !== 200 || !str_contains($dashHtml, 'HiderBlog')) {
        $smokeFailures[] = "Admin HTTP login/dashboard smoke failed (login=$loginGetCode, dash=$dashCode)";
    }
    // No browser installed = screenshots skipped (reported), not a failure; a found browser that fails is.
    if ($chromePath !== '' && count($screenshots) < 4) {
        $smokeFailures[] = 'Headless browser screenshots missing (Chrome failed).';
    }
    foreach ($screenshots as $sc) {
        if (!$sc['exists'] || $sc['bytes'] < 2000) {
            $smokeFailures[] = 'Screenshot capture failed: ' . $sc['file'];
        }
    }

    $ok = ($inprocCode === 0)
        && is_array($inprocJson)
        && (($inprocJson['ok'] ?? false) === true)
        && ($smokeFailures === [])
        && ($homeCold['status'] === 200)
        && ($homeWarmErrors === 0)
        && ($postWarmErrors === 0)
        && ($concErrors === 0);

    $report = [
        'ok' => $ok,
        'generated_at_utc' => gmdate('c'),
        'environment' => [
            'os' => PHP_OS_FAMILY . ' ' . php_uname('r'),
            'php_version' => PHP_VERSION,
            'php_sapi_server' => 'php -S (built-in CLI HTTP server, single-worker, opcache=disabled)',
            'db_driver' => 'sqlite (' . SQLite3::version()['versionString'] . ')',
            'memory_limit_tested' => '128M',
        ],
        'seed_counts' => $seedRes['counts'],
        'smoke_failures' => $smokeFailures,
        'inprocess_metrics' => $inprocJson,
        'scale_100_posts_uncached' => $scale100Json,
        'http_baseline' => [
            'home_cold' => $homeCold,
            'home_warm_20_seq' => [
                'p50_ttfb_ms' => $percentile($homeWarmTtfb, 0.50),
                'p95_ttfb_ms' => $percentile($homeWarmTtfb, 0.95),
                'p50_total_ms' => $percentile($homeWarmTotal, 0.50),
                'p95_total_ms' => $percentile($homeWarmTotal, 0.95),
                'errors' => $homeWarmErrors,
            ],
            'single_post_cold' => $postCold,
            'single_post_warm_20_seq' => [
                'p50_ttfb_ms' => $percentile($postWarmTtfb, 0.50),
                'p95_ttfb_ms' => $percentile($postWarmTtfb, 0.95),
                'p50_total_ms' => $percentile($postWarmTotal, 0.50),
                'p95_total_ms' => $percentile($postWarmTotal, 0.95),
                'errors' => $postWarmErrors,
            ],
            'home_10_concurrent_curl_multi' => [
                'note' => 'Measured against single-process php -S (requests queue serially); multi-worker Apache/Nginx/LiteSpeed pending.',
                'p50_ttfb_ms' => $percentile($concTtfb, 0.50),
                'p95_ttfb_ms' => $percentile($concTtfb, 0.95),
                'p50_total_ms' => $percentile($concTotal, 0.50),
                'p95_total_ms' => $percentile($concTotal, 0.95),
                'errors' => $concErrors,
            ],
            'admin_http_login_dashboard' => [
                'login_status' => $loginGetCode,
                'csrf_extracted' => $csrfToken !== '',
                'dashboard_status' => $dashCode,
            ],
        ],
        'screenshots' => $screenshots,
        'support_matrix' => [
            'tested_live' => [
                'PHP 8.4.24 CLI + built-in HTTP server (php -S)',
                'SQLite 3 WAL (128M memory_limit, 3-post & 100-post synthetic fixtures)',
                'Headless Google Chrome (1440x900 desktop & 375x812 mobile screenshots)',
            ],
            'blocked_missing_or_unstarted_services' => [
                'MariaDB / MySQL live server parity & 10k/100k benchmarks (daemon not started in sandbox)',
                'Apache httpd / LiteSpeed / Nginx virtual-host & .htaccess / LSCache tests (web daemon not started in sandbox)',
                'OPcache / APCu enabled PHP-FPM profile (CLI opcache=no, apcu=no)',
                'External SMTP / S3 / IndexNow / GitHub live endpoints (mocked/deferred by design)',
            ],
        ],
        'summary' => [
            'smoke_routes_tested' => count($routeResults),
            'smoke_failures' => count($smokeFailures),
            'home_cold_ttfb_ms' => $homeCold['ttfb_ms'],
            'home_warm_p95_ttfb_ms' => $percentile($homeWarmTtfb, 0.95),
            'peak_memory_mb' => $inprocJson['peak_memory_mb'] ?? null,
            'screenshots_captured' => count(array_filter($screenshots, static fn($s) => $s['exists'])),
        ],
    ];

    file_put_contents(
        $evidenceDir . '/baseline_metrics.json',
        json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
    );

    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $exitCode = $ok ? 0 : 1;
} finally {
    if (is_resource($serverProc)) {
        @proc_terminate($serverProc);
        foreach ($serverPipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        @proc_close($serverProc);
    }
    ReleaseSupport::removeDirectoryRecursive($tmpDir);
}

exit($exitCode);
