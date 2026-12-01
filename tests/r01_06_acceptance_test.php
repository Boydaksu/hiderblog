<?php

declare(strict_types=1);

/**
 * ST95 R01.06 Acceptance Test Suite (SEC-06, SEC-10):
 *  1. SEC-06 Public-only bootstrap, cPanel private sibling profile & HIDERBLOG_PRIVATE_ROOT
 *  2. SEC-06 Clean install, partial install recovery, setup lock (.installed.lock) & one-time setup token
 *  3. SEC-06 Live HTTP probing against sensitive paths (/config.php, /.env, /core/, /storage/, /uploads/evil.php)
 *  4. SEC-06 Apache, LiteSpeed, and Nginx configuration parity + upload script execution disabled
 *  5. SEC-10 Strict context-aware CSP (Public SHA-256 hashes vs Admin nonce), Report-Only -> Enforce transition
 *  6. SEC-10 Single SecurityHeaders/HSTS owner with 100% cache-hit vs dynamic response header parity
 *  7. SEC-10 Trusted host allowlist, host injection rejection, HTTPS admin enforcement, explicit subdomain HSTS
 */

use Core\App;
use Core\Config;
use Core\Enums\HttpMethod;
use Core\Installer;
use Core\Request;
use Core\Security;
use Core\Security\InstallProfile;
use Core\Security\SecurityHeadersPolicy;
use Modules\Analytics\AnalyticsEngine;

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

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_r01_06_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);

try {
    // -------------------------------------------------------------------------
    // 1. Web Server Hardening Files Check (Apache / LiteSpeed / Nginx / cPanel)
    // -------------------------------------------------------------------------
    $pubHtaccess = (string) @file_get_contents($repoRoot . '/public/.htaccess');
    $uploadsHtaccess = (string) @file_get_contents($repoRoot . '/public/uploads/.htaccess');
    $nginxConf = (string) @file_get_contents($repoRoot . '/deploy/nginx-hiderblog.conf.example');
    $apacheConf = (string) @file_get_contents($repoRoot . '/deploy/apache-hiderblog.conf.example');
    $cpanelDoc = (string) @file_get_contents($repoRoot . '/deploy/cpanel-sibling-bootstrap.md');

    $assert(
        'sec06_apache_litespeed_uploads_exec_disabled',
        str_contains($uploadsHtaccess, 'php_flag engine off')
            && str_contains($uploadsHtaccess, 'Require all denied')
            && str_contains($pubHtaccess, 'RewriteRule ^uploads/.*\.(?:php'),
        'public/uploads/.htaccess and public/.htaccess disable PHP/CGI execution in uploads',
    );
    $assert(
        'sec06_nginx_server_template_complete',
        str_contains($nginxConf, 'location ^~ /uploads/')
            && str_contains($nginxConf, 'deny all')
            && str_contains($nginxConf, 'location ~ ^/(index|install)\\.php$')
            && str_contains($nginxConf, '(core|storage|modules|plugins|themes'),
        'Nginx configuration template denies internal dirs, uploads scripts, and restricts PHP entrypoints',
    );
    $assert(
        'sec06_apache_vhost_and_cpanel_sibling_docs',
        str_contains($apacheConf, 'DocumentRoot /var/www/hiderblog/public')
            && str_contains($apacheConf, 'Require all denied')
            && str_contains($cpanelDoc, 'public_html')
            && str_contains($cpanelDoc, 'HIDERBLOG_PRIVATE_ROOT'),
        'Apache VirtualHost example and cPanel sibling deployment guide present',
    );

    // -------------------------------------------------------------------------
    // 2. Profile Resolution: standard_public, cpanel_sibling, env_override
    // -------------------------------------------------------------------------
    $profStandard = $tmpRoot . '/prof_standard';
    @mkdir($profStandard . '/core', 0775, true);
    @mkdir($profStandard . '/public', 0775, true);
    file_put_contents($profStandard . '/core/Autoloader.php', "<?php\n");
    $resStd = InstallProfile::resolveBasePath($profStandard . '/public');
    $assert(
        'sec06_profile_standard_public',
        $resStd['profile'] === InstallProfile::PROFILE_STANDARD_PUBLIC
            && $resStd['base_path'] === $profStandard,
        json_encode($resStd),
    );

    $profSibling = $tmpRoot . '/prof_cpanel';
    @mkdir($profSibling . '/private/core', 0775, true);
    @mkdir($profSibling . '/public_html', 0775, true);
    file_put_contents($profSibling . '/private/core/Autoloader.php', "<?php\n");
    $resSib = InstallProfile::resolveBasePath($profSibling . '/public_html');
    $assert(
        'sec06_profile_cpanel_sibling',
        $resSib['profile'] === InstallProfile::PROFILE_CPANEL_SIBLING
            && $resSib['base_path'] === $profSibling . '/private'
            && $resSib['public_path'] === $profSibling . '/public_html',
        json_encode($resSib),
    );

    $resEnv = InstallProfile::resolveBasePath($profSibling . '/public_html', $profStandard);
    $assert(
        'sec06_profile_explicit_env_override',
        $resEnv['profile'] === InstallProfile::PROFILE_ENV_OVERRIDE
            && $resEnv['base_path'] === $profStandard,
        json_encode($resEnv),
    );

    // -------------------------------------------------------------------------
    // 3. One-Time Setup Token, Partial Install Recovery & Setup Lock (.installed.lock)
    // -------------------------------------------------------------------------
    $instRoot = $tmpRoot . '/site_install';
    foreach (['core', 'modules', 'plugins', 'themes', 'storage', 'storage/cache', 'storage/logs', 'public', 'public/uploads'] as $sub) {
        @mkdir($instRoot . '/' . $sub, 0775, true);
    }
    copy($repoRoot . '/core/Database/schema.sql', $instRoot . '/core/schema.sql'); // keep base
    @mkdir($instRoot . '/core/Database', 0775, true);
    copy($repoRoot . '/core/Database/schema.sql', $instRoot . '/core/Database/schema.sql');
    copy($repoRoot . '/install.php', $instRoot . '/install.php');
    copy($repoRoot . '/public/install.php', $instRoot . '/public/install.php');

    // Simulate partial / interrupted previous install (half-written empty sqlite file & stale install secret)
    file_put_contents($instRoot . '/storage/database.sqlite', '');
    file_put_contents($instRoot . '/storage/.install_secret', bin2hex(random_bytes(32)));

    // Provision one-time setup token
    $setupToken = InstallProfile::provisionSetupToken($instRoot);
    $assert(
        'sec06_setup_token_provisioned',
        InstallProfile::hasActiveSetupTokenRequirement($instRoot)
            && InstallProfile::verifySetupToken($instRoot, $setupToken)
            && !InstallProfile::verifySetupToken($instRoot, 'wrong-token-value'),
        'Provisioned token verifies in constant time and rejects mismatched tokens',
    );

    $installer = new Installer($instRoot, $instRoot . '/public');
    $basePayload = [
        'site_name' => 'R01.06 Test Blog',
        'site_url' => 'https://blog.example.test',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-r0106',
        'admin_username' => 'r0106admin',
        'admin_email' => 'admin@example.test',
        'admin_display_name' => 'Test Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ];

    // Wrong setup token must fail-closed before touching config
    $badTokenRes = $installer->install(array_merge($basePayload, ['_setup_token' => 'forged-token-000']), selfDestruct: true);
    $assert(
        'sec06_install_rejects_invalid_setup_token',
        $badTokenRes['ok'] === false && isset($badTokenRes['errors']['_setup_token']) && !is_file($instRoot . '/config.php'),
        json_encode($badTokenRes),
    );

    // Valid one-time token + partial sqlite recovery completes cleanly and self-destructs install scripts
    $goodRes = $installer->install(array_merge($basePayload, ['_setup_token' => $setupToken]), selfDestruct: true);
    $assert(
        'sec06_install_completes_after_partial_db_and_consumes_token',
        $goodRes['ok'] === true
            && is_file($instRoot . '/config.php')
            && is_file($instRoot . '/storage/.installed.lock')
            && !is_file($instRoot . '/storage/.install_token')
            && !is_file($instRoot . '/storage/.install_secret')
            && !is_file($instRoot . '/install.php')
            && !is_file($instRoot . '/public/install.php'),
        json_encode($goodRes),
    );

    // Re-install attempt after install must fail-closed
    $reinstallRes = $installer->install($basePayload, selfDestruct: false);
    $assert(
        'sec06_reinstall_blocked_after_completion',
        $reinstallRes['ok'] === false,
        'Second install rejected',
    );

    // HTTP /install.php request against installed site must return 403
    $installedApp = new App($instRoot, Config::fromFile($instRoot), registerErrorHandlers: false);
    $reinstallHttpRes = $installedApp->handle(new Request(HttpMethod::GET, '/install.php', server: ['HTTPS' => 'on']));
    $assert(
        'sec06_http_install_php_returns_403_once_installed',
        $reinstallHttpRes->statusCode === 403,
        'status=' . $reinstallHttpRes->statusCode,
    );

    // Even if config.php were temporarily unreadable/missing, .installed.lock keeps system locked
    @rename($instRoot . '/config.php', $instRoot . '/config.php.bak');
    $assert(
        'sec06_install_lock_survives_missing_config',
        InstallProfile::isInstalledAt($instRoot) && (new Installer($instRoot))->isInstalled,
        '.installed.lock enforces fail-closed lock',
    );
    @rename($instRoot . '/config.php.bak', $instRoot . '/config.php');

    // -------------------------------------------------------------------------
    // 4. cPanel Sibling Layout End-to-End Boot & Live PHP Server Probing
    // -------------------------------------------------------------------------
    $sibSite = $tmpRoot . '/cpanel_live';
    $sibPrivate = $sibSite . '/private';
    $sibPublic = $sibSite . '/public_html';
    $copyTree($repoRoot . '/core', $sibPrivate . '/core');
    $copyTree($repoRoot . '/modules', $sibPrivate . '/modules');
    $copyTree($repoRoot . '/plugins', $sibPrivate . '/plugins');
    $copyTree($repoRoot . '/themes', $sibPrivate . '/themes');
    foreach (['storage', 'storage/cache', 'storage/cache/pages', 'storage/logs', 'storage/backups', 'storage/sessions'] as $sub) {
        @mkdir($sibPrivate . '/' . $sub, 0775, true);
    }
    $copyTree($repoRoot . '/public', $sibPublic);
    file_put_contents($sibPublic . '/uploads/probe.php', "<?php echo 'OWNED_BY_UPLOAD_EXEC';\n");
    file_put_contents($sibPrivate . '/.env', "SECRET_KEY=topsecret\n");

    $sibInstaller = new Installer($sibPrivate, $sibPublic);
    $sibToken = InstallProfile::provisionSetupToken($sibPrivate);
    $sibRes = $sibInstaller->install([
        'site_name' => 'Sibling Blog',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-sib06',
        'admin_username' => 'sibadmin',
        'admin_email' => 'sib@example.test',
        'admin_display_name' => 'Sibling Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
        '_setup_token' => $sibToken,
    ], selfDestruct: true);

    $sibCfgRaw = is_file($sibPrivate . '/config.php') ? (array) require $sibPrivate . '/config.php' : [];
    $assert(
        'sec06_cpanel_sibling_install_isolates_secrets',
        $sibRes['ok'] === true
            && is_file($sibPrivate . '/config.php')
            && !is_file($sibPublic . '/config.php')
            && !is_dir($sibPublic . '/storage')
            && (($sibCfgRaw['paths']['public'] ?? '') === $sibPublic),
        'Sibling install kept config & sqlite in private/ and paths.public pointing to public_html/',
    );

    // Boot isolated live PHP built-in web server pointing strictly to public_html/
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $port = 0;
    if (is_resource($sock)) {
        $addr = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $parts = explode(':', $addr);
        $port = (int) end($parts);
    }
    $assert('sec06_ephemeral_port_allocated', $port > 1024, 'port=' . $port);

    $proc = null;
    if ($port > 1024) {
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $sibPublic, $sibPublic . '/index.php'];
        $pipes = [];
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $sibSite);
        $ready = false;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $fp = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
            if (is_resource($fp)) {
                fclose($fp);
                $ready = true;
                break;
            }
            usleep(60_000);
        }
        $assert('sec06_live_sibling_server_started', $ready, 'http://127.0.0.1:' . $port);

        if ($ready) {
            $httpGet = static function (string $path) use ($port): array {
                $ctx = stream_context_create([
                    'http' => [
                        'method' => 'GET',
                        'ignore_errors' => true,
                        'timeout' => 5,
                        'header' => "Accept: text/html\r\n",
                    ],
                ]);
                $body = (string) @file_get_contents('http://127.0.0.1:' . $port . $path, false, $ctx);
                $headersRaw = $http_response_header ?? [];
                $status = 0;
                $hdrMap = [];
                foreach ($headersRaw as $idx => $line) {
                    if ($idx === 0 && preg_match('/\s(\d{3})\s/', $line, $m)) {
                        $status = (int) $m[1];
                    } elseif (str_contains($line, ':')) {
                        [$k, $v] = explode(':', $line, 2);
                        $hdrMap[strtolower(trim($k))][] = trim($v);
                    }
                }
                return ['status' => $status, 'body' => $body, 'headers' => $hdrMap];
            };

            $home = $httpGet('/');
            $assert(
                'sec06_live_sibling_home_200_with_csp',
                $home['status'] === 200
                    && str_contains($home['body'], 'Sibling Blog')
                    && isset($home['headers']['content-security-policy'][0]),
                'status=' . $home['status'],
            );

            $probePaths = [
                '/config.php',
                '/config.example.php',
                '/.env',
                '/core/App.php',
                '/storage/database.sqlite',
                '/cron.php',
                '/.git/config',
                '/uploads/probe.php',
                '/uploads/.user.ini',
                '/uploads/.env',
                '/uploads/test.pht',
                '/install.php',
            ];
            $allBlocked = true;
            $probeDetails = [];
            foreach ($probePaths as $p) {
                $res = $httpGet($p);
                $okBlocked = $res['status'] === 403 && !str_contains($res['body'], 'OWNED_BY_UPLOAD_EXEC') && !str_contains($res['body'], 'SECRET_KEY');
                if (!$okBlocked) {
                    $allBlocked = false;
                }
                $probeDetails[] = $p . '=' . $res['status'];
            }
            $assert(
                'sec06_live_sensitive_and_upload_php_probes_403',
                $allBlocked,
                implode(', ', $probeDetails),
            );

            // Live cache hit vs dynamic parity check
            $missRes = $httpGet('/');
            $hitRes = $httpGet('/');
            $assert(
                'sec10_live_cache_hit_header_parity',
                ($missRes['headers']['content-security-policy'][0] ?? null) !== null
                    && ($missRes['headers']['content-security-policy'][0] ?? '') === ($hitRes['headers']['content-security-policy'][0] ?? '')
                    && ($missRes['headers']['x-frame-options'][0] ?? '') === ($hitRes['headers']['x-frame-options'][0] ?? '')
                    && ($missRes['headers']['x-content-type-options'][0] ?? '') === ($hitRes['headers']['x-content-type-options'][0] ?? '')
                    && ($missRes['headers']['permissions-policy'][0] ?? '') === ($hitRes['headers']['permissions-policy'][0] ?? ''),
                'Dynamic vs cached HTTP responses emit identical CSP and baseline security headers',
            );
        }

        if (is_resource($proc)) {
            proc_terminate($proc);
            foreach ($pipes as $p) {
                if (is_resource($p)) {
                    fclose($p);
                }
            }
            proc_close($proc);
        }
    }

    // -------------------------------------------------------------------------
    // 5. SEC-10 Unit & Lifecycle Tests (CSP Context Split, Report-Only->Enforce,
    //    HSTS Single Owner, Trusted Host Allowlist, HTTPS Admin Enforcement)
    // -------------------------------------------------------------------------
    $secSite = $tmpRoot . '/sec10_site';
    foreach (['core/Database', 'modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($secSite . '/' . $sub, 0775, true);
    }
    $copyTree($repoRoot . '/themes', $secSite . '/themes');
    copy($repoRoot . '/core/Database/schema.sql', $secSite . '/core/Database/schema.sql');
    $secInst = new Installer($secSite, $secSite . '/public');
    $secInstallRes = $secInst->install([
        'site_name' => 'SEC10 Site',
        'site_url' => 'https://blog.example.com',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-sec10',
        'admin_username' => 'sec10admin',
        'admin_email' => 'sec10@example.com',
        'admin_display_name' => 'Sec10 Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('sec10_test_site_installed', $secInstallRes['ok'] === true, json_encode($secInstallRes));

    if (!is_file($secSite . '/config.php')) {
        $probePut = @file_put_contents($secSite . '/probe.txt', 'ok');
        throw new RuntimeException('SEC10 site install failed: ' . json_encode($secInstallRes) . ' | tmp_w=' . (int)is_writable($tmpRoot) . ' inst_w=' . (int)is_writable($instRoot) . ' put=' . var_export($probePut, true) . ' stat=' . json_encode([is_dir($secSite), is_writable($secSite), is_dir($secSite . '/storage'), is_writable($secSite . '/storage'), @fileperms($secSite)]));
    }

    $cfgItems = (array) require $secSite . '/config.php';
    $cfgItems['security']['force_https'] = false;
    $cfgItems['security']['force_https_admin'] = null;
    $cfgItems['security']['allowed_hosts'] = ['blog.example.com', '*.trusted.example', '127.0.0.1'];
    $cfgItems['security']['hsts_enabled'] = true;
    $cfgItems['security']['hsts_include_subdomains'] = false;

    $appSec = new App($secSite, new Config($secSite, $cfgItems, true), registerErrorHandlers: false);

    // 5a. Host Allowlist & Host Injection Rejection
    $goodHostReq = new Request(HttpMethod::GET, '/', headers: ['host' => 'blog.example.com'], server: ['HTTPS' => 'on']);
    $wildHostReq = new Request(HttpMethod::GET, '/', headers: ['host' => 'cdn.trusted.example'], server: ['HTTPS' => 'on']);
    $evilHostReq = new Request(HttpMethod::GET, '/', headers: ['host' => 'attacker.evil'], server: ['HTTPS' => 'on']);
    $malformedHostReq = new Request(HttpMethod::GET, '/', headers: ['host' => 'blog.example.com:80@evil.com'], server: ['HTTPS' => 'on']);

    $sGood = $appSec->handle($goodHostReq)->statusCode;
    $sWild = $appSec->handle($wildHostReq)->statusCode;
    $sEvil = $appSec->handle($evilHostReq)->statusCode;
    $sMal = $appSec->handle($malformedHostReq)->statusCode;

    $assert(
        'sec10_trusted_host_allowlist_and_injection_blocked',
        $sGood === 200 && $sWild === 200 && $sEvil === 400 && $sMal === 400,
        sprintf('good=%d wild=%d evil=%d mal=%d', $sGood, $sWild, $sEvil, $sMal),
    );

    // 5b. HTTPS Admin Enforcement (production + non-loopback plain HTTP denied)
    $httpAdminReq = new Request(HttpMethod::GET, '/yonetim-sec10/login', headers: ['host' => 'blog.example.com'], server: ['HTTPS' => 'off']);
    $httpAdminPost = new Request(HttpMethod::POST, '/yonetim-sec10/login', post: ['identifier' => 'x', 'password' => 'y'], headers: ['host' => 'blog.example.com', 'accept' => 'application/json']);
    $httpsAdminReq = new Request(HttpMethod::GET, '/yonetim-sec10/login', headers: ['host' => 'blog.example.com'], server: ['HTTPS' => 'on']);

    $httpsAdminRes = $appSec->handle($httpsAdminReq);
    $assert(
        'sec10_admin_over_http_blocked_https_allowed',
        $appSec->handle($httpAdminReq)->statusCode === 403
            && $appSec->handle($httpAdminPost)->statusCode === 403
            && $httpsAdminRes->statusCode === 200,
        'Plain HTTP admin GET/POST denied with 403; HTTPS admin login returns 200',
    );

    // 5c. Explicit Loopback force_https_admin => true also blocks loopback HTTP
    $cfgLoopForce = $cfgItems;
    $cfgLoopForce['security']['force_https_admin'] = true;
    $appLoopForce = new App($secSite, new Config($secSite, $cfgLoopForce, true), registerErrorHandlers: false);
    $assert(
        'sec10_explicit_force_https_admin_blocks_loopback_http',
        $appLoopForce->handle(new Request(HttpMethod::GET, '/yonetim-sec10/login', headers: ['host' => '127.0.0.1']))->statusCode === 403,
        'Explicit force_https_admin=true rejects loopback plain HTTP admin access',
    );

    // 5c-bis. Remote IP spoofing Host: localhost must NOT bypass plain-HTTP admin enforcement
    $spoofLocalReq = new Request(
        HttpMethod::GET,
        '/yonetim-sec10/login',
        headers: ['host' => 'localhost'],
        server: ['REMOTE_ADDR' => '203.0.113.5', 'HTTPS' => 'off'],
    );
    $cfgRemoteSpoof = $cfgItems;
    $cfgRemoteSpoof['security']['allowed_hosts'] = [];
    $appRemoteSpoof = new App($secSite, new Config($secSite, $cfgRemoteSpoof, true), registerErrorHandlers: false);
    $assert(
        'sec10_remote_client_cannot_bypass_https_via_localhost_host_spoof',
        $appRemoteSpoof->handle($spoofLocalReq)->statusCode === 403,
        'Remote REMOTE_ADDR spoofing Host: localhost over HTTP denied with 403',
    );

    // 5c-ter. Direct InstallProfile::handleHttpEntrypoint enforces host allowlist & HTTPS checks
    $uninstDir = $tmpRoot . '/uninst_direct_entry';
    @mkdir($uninstDir . '/core/Database', 0775, true);
    @mkdir($uninstDir . '/storage', 0775, true);
    copy($repoRoot . '/core/Database/schema.sql', $uninstDir . '/core/Database/schema.sql');
    file_put_contents($uninstDir . '/config.php', "<?php return ['app'=>['env'=>'production'],'security'=>['app_key'=>'" . str_repeat('a', 64) . "','allowed_hosts'=>['allowed.example'],'force_https_admin'=>true]];");
    // Uninstalled clone with pre-seed defaults via Config fallback using temporary non-installed sibling:
    $uninstDirect = $tmpRoot . '/uninst_guard';
    @mkdir($uninstDirect . '/core', 0775, true);
    @mkdir($uninstDirect . '/storage', 0775, true);
    $savedRemote = $_SERVER['REMOTE_ADDR'] ?? null;
    $savedHost = $_SERVER['HTTP_HOST'] ?? null;
    $savedHttps = $_SERVER['HTTPS'] ?? null;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['HTTPS'] = 'off';
    $_SERVER['REQUEST_URI'] = '/public/install.php';
    $directRes = InstallProfile::handleHttpEntrypoint($uninstDirect, $uninstDirect . '/public');
    if ($savedRemote === null) { unset($_SERVER['REMOTE_ADDR']); } else { $_SERVER['REMOTE_ADDR'] = $savedRemote; }
    if ($savedHost === null) { unset($_SERVER['HTTP_HOST']); } else { $_SERVER['HTTP_HOST'] = $savedHost; }
    if ($savedHttps === null) { unset($_SERVER['HTTPS']); } else { $_SERVER['HTTPS'] = $savedHttps; }
    unset($_SERVER['REQUEST_URI']);
    $assert(
        'sec06_direct_install_entrypoint_enforces_https_on_remote_http',
        $directRes->statusCode === 403,
        'Direct public/install.php entrypoint rejects remote HTTP access with 403 (status=' . $directRes->statusCode . ')',
    );

    // 5d. Admin Nonce CSP vs Public Hash CSP Separation + HSTS Explicit Subdomains
    $adminCsp = (string) ($httpsAdminRes->header('Content-Security-Policy') ?? '');
    $adminHsts = (string) ($httpsAdminRes->header('Strict-Transport-Security') ?? '');
    $nonceExtracted = preg_match("/'nonce-([A-Za-z0-9\-_]+)'/", $adminCsp, $nm) === 1 ? $nm[1] : '';

    $publicRes = $appSec->handle(new Request(HttpMethod::GET, '/', headers: ['host' => 'blog.example.com'], server: ['HTTPS' => 'on']));
    $publicCsp = (string) ($publicRes->header('Content-Security-Policy') ?? '');

    $assert(
        'sec10_admin_nonce_csp_and_public_hash_csp_separation',
        $nonceExtracted !== ''
            && str_contains($httpsAdminRes->body, 'nonce="' . $nonceExtracted . '"')
            && !str_contains($adminCsp, "'unsafe-inline'") /* only in style-src, let's check script-src specifically */
            || ($nonceExtracted !== ''
                && str_contains($httpsAdminRes->body, 'nonce="' . $nonceExtracted . '"')
                && preg_match('/script-src[^;]+/', $adminCsp, $smA) === 1
                && !str_contains($smA[0], "'unsafe-inline'")
                && str_contains($smA[0], "'nonce-{$nonceExtracted}'")
                && preg_match('/script-src[^;]+/', $publicCsp, $smP) === 1
                && !str_contains($smP[0], "'unsafe-inline'")
                && !str_contains($smP[0], "'nonce-")
                && str_contains($smP[0], AnalyticsEngine::scriptHash())),
        'Admin uses per-request script nonce; Public uses deterministic SHA-256 hashes (no script unsafe-inline)',
    );

    // Explicitly re-verify HSTS without vs with hsts_include_subdomains
    $assert(
        'sec10_hsts_excludes_subdomains_until_explicitly_enabled',
        $adminHsts === 'max-age=31536000'
            && !str_contains($adminHsts, 'includeSubDomains')
            && $appSec->handle(new Request(HttpMethod::GET, '/', headers: ['host' => 'blog.example.com']))->header('Strict-Transport-Security') === null,
        'HSTS=' . $adminHsts . '; omitted on plain HTTP',
    );

    /** @var Security $secService */
    $secService = $appSec->make(Security::class);
    $secService->saveHeaderSettings('', 'DENY', true, 63072000, SecurityHeadersPolicy::CSP_MODE_REPORT_ONLY, '/_hb/csp-report', true);

    // Test Report-Only mode transition + HSTS includeSubDomains + Cache Hit parity
    $roMiss = $appSec->handle(new Request(HttpMethod::GET, '/', headers: ['host' => 'blog.example.com'], server: ['HTTPS' => 'on']));
    $roHit = $appSec->handle(new Request(HttpMethod::GET, '/', headers: ['host' => 'blog.example.com'], server: ['HTTPS' => 'on']));
    $roHeader = (string) ($roMiss->header('Content-Security-Policy-Report-Only') ?? '');
    $roHitHeader = (string) ($roHit->header('Content-Security-Policy-Report-Only') ?? '');
    $hstsSubHeader = (string) ($roHit->header('Strict-Transport-Security') ?? '');

    $assert(
        'sec10_csp_report_only_transition_and_cache_hit_parity',
        $roMiss->header('Content-Security-Policy') === null
            && $roHeader !== ''
            && str_contains($roHeader, 'report-uri /_hb/csp-report')
            && $roHit->header('X-Cache') === 'HIT'
            && $roHitHeader === $roHeader
            && $roHit->header('X-Frame-Options') === 'DENY'
            && $hstsSubHeader === 'max-age=63072000; includeSubDomains',
        sprintf(
            'roMiss_xcache=%s roHit_xcache=%s roHit_csp=%s roHit_ro=%s xfo=%s hsts=%s',
            (string) ($roMiss->header('X-Cache') ?? 'null'),
            (string) ($roHit->header('X-Cache') ?? 'null'),
            (string) ($roHit->header('Content-Security-Policy') ?? 'null'),
            substr($roHitHeader, 0, 60),
            (string) ($roHit->header('X-Frame-Options') ?? 'null'),
            $hstsSubHeader,
        ),
    );

    // Transition back to Enforce and verify cached hit picks it up immediately via single owner
    $secService->saveHeaderSettings('', 'SAMEORIGIN', true, 31536000, SecurityHeadersPolicy::CSP_MODE_ENFORCE, '', false);
    $enfHit = $appSec->handle(new Request(HttpMethod::GET, '/', headers: ['host' => 'blog.example.com'], server: ['HTTPS' => 'on']));
    $assert(
        'sec10_csp_report_only_to_enforce_transition_on_cached_page',
        $enfHit->header('X-Cache') === 'HIT'
            && $enfHit->header('Content-Security-Policy-Report-Only') === null
            && $enfHit->header('Content-Security-Policy') !== null
            && $enfHit->header('X-Frame-Options') === 'SAMEORIGIN'
            && $enfHit->header('Strict-Transport-Security') === 'max-age=31536000',
        sprintf(
            'enfHit_xcache=%s csp=%s ro=%s xfo=%s hsts=%s',
            (string) ($enfHit->header('X-Cache') ?? 'null'),
            $enfHit->header('Content-Security-Policy') !== null ? 'set' : 'null',
            (string) ($enfHit->header('Content-Security-Policy-Report-Only') ?? 'null'),
            (string) ($enfHit->header('X-Frame-Options') ?? 'null'),
            (string) ($enfHit->header('Strict-Transport-Security') ?? 'null'),
        ),
    );
} finally {
    $rmDir($tmpRoot);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
$ok = $failed === 0;

$report = [
    'ok' => $ok,
    'suite' => 'R01.06',
    'requirements' => ['SEC-06', 'SEC-10'],
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
exit($ok ? 0 : 1);
