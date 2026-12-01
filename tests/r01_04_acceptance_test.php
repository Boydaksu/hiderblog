<?php

declare(strict_types=1);

/**
 * R01.04 Acceptance Test Suite — Güvenli Dış Ağ İstemcisi / SafeHttpClient (SEC-04)
 *
 * Tests in isolation (unpacked release ZIP + synthetic SQLite + mock DNS/HTTP + real loopback php -S):
 *  1. Safety flags & TLS / URL / Scheme / Port / Userinfo / Host-allowlist enforcement
 *  2. IPv4 & IPv6 SSRF blocking matrix (RFC1918, loopback, link-local, metadata, CGNAT, ULA, IPv4-mapped IPv6)
 *  3. DNS pinning, dual-stack poisoning rejection, redirect hop re-validation, DNS rebinding, header stripping
 *  4. Real cURL loopback HTTP server (`php -S`): allow_private_network gating, safe redirect, streaming byte-cap truncation
 *  5. Integration across all 9 outbound clients (BrokenLinkChecker, WpWxrImporter, WebhookDispatcher, S3StorageClient,
 *     AiHttpClient, Updater, CommentEngine, SeoEngine::pingIndexNow, MailTransport)
 *
 * Usage:
 *   php tests/r01_04_acceptance_test.php [--json]
 */

require_once __DIR__ . '/../tools/lib/ReleaseSupport.php';

use Core\Autoloader;
use Core\BackupManager;
use Core\Cache;
use Core\Config;
use Core\Content\CommentEngine;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\Media\S3StorageClient;
use Core\MediaEngine;
use Core\Security;
use Core\Security\SafeHttpClient;
use Core\Security\SafeHttpException;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use Core\Seo\BrokenLinkChecker;
use Core\SeoEngine;
use Core\Updater;
use Modules\AiAssistant\AiHttpClient;
use Modules\Newsletter\MailDriver;
use Modules\Newsletter\MailTransport;
use Modules\Webhooks\WebhookDispatcher;
use Modules\WpImporter\WpWxrImporter;
use Tools\ReleaseSupport;

$root = str_replace('\\', '/', dirname(__DIR__));
$zipPath = $root . '/dist/hiderblog-release-clean.zip';

$assertions = [];
$assert = static function (string $id, bool $condition, string $detail = '') use (&$assertions): void {
    $assertions[] = [
        'id' => $id,
        'pass' => $condition,
        'detail' => $detail,
    ];
};

$serverProc = null;
$serverPipes = [];
$tmpDir = null;
$exitCode = 1;

try {
    if (!is_file($zipPath)) {
        throw new RuntimeException('Release zip not found: ' . $zipPath);
    }

    $tmpDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_r01_04_test_' . bin2hex(random_bytes(4));
    mkdir($tmpDir, 0775, true);

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('Cannot open release ZIP: ' . $zipPath);
    }
    $zip->extractTo($tmpDir);
    $zip->close();

    require_once $root . '/tests/fixtures/synthetic_seed.php';
    Autoloader::registerDefaults($tmpDir);

    $dbPath = $tmpDir . '/synthetic_test.sqlite';
    hb_seed_synthetic_sqlite($root, $dbPath);

    $testAppKey = bin2hex(random_bytes(32));
    $configClosed = new Config($tmpDir, [
        'db' => ['driver' => 'sqlite', 'sqlite_path' => $dbPath],
        'security' => ['app_key' => $testAppKey, 'allow_private_outbound' => false],
        'safety' => ['allow_outbound_http' => false, 'allow_outbound_dispatches' => false],
    ]);

    $configOpen = new Config($tmpDir, [
        'db' => ['driver' => 'sqlite', 'sqlite_path' => $dbPath],
        'security' => ['app_key' => $testAppKey, 'allow_private_outbound' => false],
        'safety' => ['allow_outbound_http' => true, 'allow_outbound_dispatches' => true],
    ]);

    $db = new Database(['driver' => 'sqlite', 'sqlite_path' => $dbPath]);

    // ========================================================================
    // SECTION 1: Safety Flags, TLS, Schemes, Ports, Userinfo, Host Allowlist
    // ========================================================================
    $closedClient = new SafeHttpClient($configClosed);
    $caughtSafety = '';
    try {
        $closedClient->request(['url' => 'https://example.com/']);
    } catch (SafetyDisabledException $e) {
        $caughtSafety = $e->flag;
    }
    $assert('sec04_fail_closed_when_outbound_http_disabled', $caughtSafety === SafetyFlags::ALLOW_OUTBOUND_HTTP, "Flag: {$caughtSafety}");

    $publicDns = static fn(string $host): array => ['93.184.216.34'];
    $noopTransport = static fn(array $req): array => [
        'status' => 200,
        'headers' => ['content-type' => 'text/plain'],
        'body' => 'ok',
    ];
    $mockClient = new SafeHttpClient($configOpen, $publicDns, $noopTransport);

    // Reject verify_tls = false
    $tlsErr = '';
    try {
        $mockClient->request(['url' => 'https://example.com/', 'verify_tls' => false]);
    } catch (SafeHttpException $e) {
        $tlsErr = $e->errorCode;
    }
    $assert('sec04_tls_disable_rejected', $tlsErr === SafeHttpException::ERROR_TLS_REQUIRED, $tlsErr);

    // Reject userinfo SSRF trick (`https://allowed.com@127.0.0.1/`)
    $userinfoErr = '';
    try {
        $mockClient->request(['url' => 'https://example.com@127.0.0.1/admin']);
    } catch (SafeHttpException $e) {
        $userinfoErr = $e->errorCode;
    }
    $assert('sec04_userinfo_url_rejected', $userinfoErr === SafeHttpException::ERROR_INVALID_URL, $userinfoErr);

    // Reject non-HTTP schemes
    foreach (['file:///etc/passwd', 'gopher://127.0.0.1:6379/_INFO', 'ftp://example.com/a', 'phar://evil.phar'] as $badSchemeUrl) {
        $code = '';
        try {
            $mockClient->request(['url' => $badSchemeUrl]);
        } catch (SafeHttpException $e) {
            $code = $e->errorCode;
        }
        $assert('sec04_bad_scheme_rejected_' . parse_url($badSchemeUrl, PHP_URL_SCHEME), $code === SafeHttpException::ERROR_SCHEME_NOT_ALLOWED, "{$badSchemeUrl} => {$code}");
    }

    // Reject disallowed ports
    foreach ([22, 3306, 6379, 8080, 9200] as $badPort) {
        $code = '';
        try {
            $mockClient->request(['url' => "https://example.com:{$badPort}/probe"]);
        } catch (SafeHttpException $e) {
            $code = $e->errorCode;
        }
        $assert("sec04_disallowed_port_rejected_{$badPort}", $code === SafeHttpException::ERROR_PORT_NOT_ALLOWED, $code);
    }

    // Host allowlist enforcement
    $hostErr = '';
    try {
        $mockClient->request([
            'url' => 'https://evil.example.net/payload',
            'allowed_hosts' => ['api.github.com', '*.githubusercontent.com'],
        ]);
    } catch (SafeHttpException $e) {
        $hostErr = $e->errorCode;
    }
    $assert('sec04_host_allowlist_blocks_unlisted', $hostErr === SafeHttpException::ERROR_HOST_NOT_ALLOWED, $hostErr);

    $wildcardRes = $mockClient->request([
        'url' => 'https://objects.githubusercontent.com/release.zip',
        'allowed_hosts' => ['api.github.com', '*.githubusercontent.com'],
    ]);
    $assert('sec04_host_allowlist_permits_wildcard_match', $wildcardRes->status === 200, "Status: {$wildcardRes->status}");

    // ========================================================================
    // SECTION 2: IPv4 & IPv6 SSRF Blocking Matrix
    // ========================================================================
    $blockedIps = [
        'ipv4_loopback_1' => '127.0.0.1',
        'ipv4_loopback_2' => '127.255.255.254',
        'ipv4_rfc1918_10' => '10.0.0.1',
        'ipv4_rfc1918_172' => '172.16.45.2',
        'ipv4_rfc1918_192' => '192.168.1.10',
        'ipv4_metadata_aws' => '169.254.169.254',
        'ipv4_cgnat' => '100.64.0.1',
        'ipv4_current_net' => '0.0.0.0',
        'ipv4_benchmark' => '198.18.0.1',
        'ipv4_multicast' => '224.0.0.1',
        'ipv4_broadcast' => '255.255.255.255',
        'ipv6_loopback' => '::1',
        'ipv6_unspecified' => '::',
        'ipv6_link_local' => 'fe80::1',
        'ipv6_ula_fc00' => 'fc00::1',
        'ipv6_aws_metadata' => 'fd00:ec2::254',
        'ipv6_mapped_loopback' => '::ffff:127.0.0.1',
        'ipv6_mapped_metadata' => '::ffff:169.254.169.254',
        'ipv6_mapped_private' => '::ffff:10.0.0.5',
        'ipv6_mapped_reserved' => '::ffff:93.184.216.34',
        'ipv6_nat64_local' => '64:ff9b::127.0.0.1',
        'ipv6_multicast' => 'ff02::1',
    ];
    foreach ($blockedIps as $label => $ip) {
        $assert('sec04_blocked_ip_' . $label, SafeHttpClient::isPublicIp($ip) === false, $ip);
    }

    $publicIps = [
        'ipv4_example' => '93.184.216.34',
        'ipv4_cf' => '1.1.1.1',
        'ipv6_cf' => '2606:4700:4700::1111',
        'ipv6_google' => '2001:4860:4860::8888',
    ];
    foreach ($publicIps as $label => $ip) {
        $assert('sec04_public_ip_allowed_' . $label, SafeHttpClient::isPublicIp($ip) === true, $ip);
    }

    foreach (['localhost', 'api.localhost', 'metadata.google.internal', 'redis.internal', 'nas.local'] as $badHost) {
        $code = '';
        try {
            $mockClient->request(['url' => "http://{$badHost}/health"]);
        } catch (SafeHttpException $e) {
            $code = $e->errorCode;
        }
        $assert('sec04_blocked_internal_hostname_' . str_replace('.', '_', $badHost), $code === SafeHttpException::ERROR_SSRF_BLOCKED, $code);
    }

    // Mixed A + AAAA where one record is private/loopback -> MUST fail closed
    $dualStackClient = new SafeHttpClient(
        $configOpen,
        static fn(string $host): array => ['93.184.216.34', 'fe80::1'],
        $noopTransport,
    );
    $dualErr = '';
    try {
        $dualStackClient->request(['url' => 'https://dualstack-evil.example/']);
    } catch (SafeHttpException $e) {
        $dualErr = $e->errorCode;
    }
    $assert('sec04_dual_stack_poisoned_record_rejected', $dualErr === SafeHttpException::ERROR_SSRF_BLOCKED, $dualErr);

    // ========================================================================
    // SECTION 3: DNS Pinning, Redirect Validation, Rebinding & Header Stripping
    // ========================================================================
    // 3a. Redirect to metadata / private IP rejected before second hop transport is ever called
    $redirectTransportCalls = 0;
    $rebindTransport = static function (array $req) use (&$redirectTransportCalls): array {
        $redirectTransportCalls++;
        if ($req['host'] === 'public-start.example') {
            return [
                'status' => 302,
                'headers' => ['location' => 'http://169.254.169.254/latest/meta-data/iam/'],
                'body' => '',
            ];
        }
        return ['status' => 200, 'headers' => [], 'body' => 'SHOULD_NEVER_REACH'];
    };
    $rebindDns = static fn(string $host): array => match ($host) {
        'public-start.example' => ['93.184.216.34'],
        '169.254.169.254' => ['169.254.169.254'],
        default => ['127.0.0.1'],
    };
    $redirectClient = new SafeHttpClient($configOpen, $rebindDns, $rebindTransport);
    $redirCode = '';
    try {
        $redirectClient->request(['url' => 'https://public-start.example/img.png', 'max_redirects' => 3]);
    } catch (SafeHttpException $e) {
        $redirCode = $e->errorCode;
    }
    $assert('sec04_redirect_to_metadata_blocked', $redirCode === SafeHttpException::ERROR_SSRF_BLOCKED, $redirCode);
    $assert('sec04_redirect_second_hop_never_executed', $redirectTransportCalls === 1, "Calls: {$redirectTransportCalls}");

    // 3b. Time-shifted DNS rebinding on same hostname across redirect hop
    $lookupCount = 0;
    $timeShiftedDns = static function (string $host) use (&$lookupCount): array {
        $lookupCount++;
        return $lookupCount === 1 ? ['93.184.216.34'] : ['127.0.0.1'];
    };
    $rebindHopCalls = 0;
    $rebindHopTransport = static function (array $req) use (&$rebindHopCalls): array {
        $rebindHopCalls++;
        return [
            'status' => 302,
            'headers' => ['location' => '/step2'],
            'body' => '',
        ];
    };
    $rebindHostClient = new SafeHttpClient($configOpen, $timeShiftedDns, $rebindHopTransport);
    $rebindCode = '';
    try {
        $rebindHostClient->request(['url' => 'https://rebind.example/step1', 'max_redirects' => 2]);
    } catch (SafeHttpException $e) {
        $rebindCode = $e->errorCode;
    }
    $assert('sec04_dns_rebinding_caught_on_redirect', $rebindCode === SafeHttpException::ERROR_SSRF_BLOCKED && $rebindHopCalls === 1, "Code={$rebindCode}, calls={$rebindHopCalls}");

    // 3c. Cross-host redirect strips Authorization & Cookie headers + preserves pinned IP
    $capturedHops = [];
    $crossHostTransport = static function (array $req) use (&$capturedHops): array {
        $capturedHops[] = $req;
        if ($req['host'] === 'origin.example') {
            return [
                'status' => 302,
                'headers' => ['location' => 'https://cdn.other.example/asset.json'],
                'body' => '',
            ];
        }
        return ['status' => 200, 'headers' => [], 'body' => '{"ok":true}'];
    };
    $crossHostClient = new SafeHttpClient($configOpen, $publicDns, $crossHostTransport);
    $crossRes = $crossHostClient->request([
        'url' => 'https://origin.example/v1',
        'headers' => [
            'Authorization' => 'Bearer secret-token-123',
            'Cookie' => 'sid=secret',
            'Accept' => 'application/json',
        ],
        'max_redirects' => 2,
    ]);
    $assert('sec04_cross_host_redirect_succeeds', $crossRes->status === 200 && $crossRes->redirectsFollowed === 1, "Redirects: {$crossRes->redirectsFollowed}");
    $secondHeadersJoined = implode("\n", $capturedHops[1]['headers'] ?? []);
    $assert('sec04_cross_host_redirect_strips_auth_and_cookie', !str_contains($secondHeadersJoined, 'Bearer secret') && !str_contains($secondHeadersJoined, 'sid=secret'), $secondHeadersJoined);
    $assert('sec04_cross_host_redirect_pins_ip', ($capturedHops[0]['pinned_ip'] ?? '') === '93.184.216.34');

    // 3d. Max redirects exceeded
    $loopTransport = static fn(array $req): array => [
        'status' => 302,
        'headers' => ['location' => 'https://loop.example/next'],
        'body' => '',
    ];
    $loopClient = new SafeHttpClient($configOpen, $publicDns, $loopTransport);
    $loopErr = '';
    try {
        $loopClient->request(['url' => 'https://loop.example/start', 'max_redirects' => 2]);
    } catch (SafeHttpException $e) {
        $loopErr = $e->errorCode;
    }
    $assert('sec04_redirect_limit_enforced', $loopErr === SafeHttpException::ERROR_REDIRECT_LIMIT, $loopErr);

    // 3e. Max response bytes budget in mock mode
    $oversizeTransport = static fn(array $req): array => [
        'status' => 200,
        'headers' => [],
        'body' => str_repeat('A', 2048),
    ];
    $oversizeClient = new SafeHttpClient($configOpen, $publicDns, $oversizeTransport);
    $sizeErr = '';
    try {
        $oversizeClient->request(['url' => 'https://example.com/big', 'max_bytes' => 512]);
    } catch (SafeHttpException $e) {
        $sizeErr = $e->errorCode;
    }
    $assert('sec04_max_bytes_enforced', $sizeErr === SafeHttpException::ERROR_RESPONSE_TOO_LARGE, $sizeErr);

    // ========================================================================
    // SECTION 4: Real Loopback HTTP Server (`php -S`) Streaming & Pinning Tests
    // ========================================================================
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException('Cannot allocate free loopback port: ' . $errstr);
    }
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr((string) $addr, strrpos((string) $addr, ':') + 1);

    $mockRouterFile = $tmpDir . '/mock_http_server.php';
    file_put_contents($mockRouterFile, <<<'PHP'
<?php
$uri = $_SERVER['REQUEST_URI'] ?? '/';
if (str_starts_with($uri, '/ok')) {
    header('Content-Type: text/plain');
    echo 'SAFE_HTTP_LIVE_OK';
    exit;
}
if (str_starts_with($uri, '/redirect-safe')) {
    http_response_code(302);
    header('Location: /ok');
    exit;
}
if (str_starts_with($uri, '/redirect-evil')) {
    http_response_code(302);
    header('Location: http://169.254.169.254/latest/meta-data');
    exit;
}
if (str_starts_with($uri, '/huge')) {
    header('Content-Type: text/plain');
    echo str_repeat('X', 32768);
    exit;
}
http_response_code(404);
echo 'Not found';
PHP
    );

    $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $mockRouterFile];
    $serverProc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $serverPipes, $tmpDir);
    if (!is_resource($serverProc)) {
        throw new RuntimeException('Failed to start loopback test server');
    }
    usleep(350_000);

    // 4a. Live request to 127.0.0.1 blocked when allow_private_network = false
    $liveBlockedClient = new SafeHttpClient($configOpen);
    $liveBlockedErr = '';
    try {
        $liveBlockedClient->request([
            'url' => "http://127.0.0.1:{$port}/ok",
            'allowed_ports' => [$port],
        ]);
    } catch (SafeHttpException $e) {
        $liveBlockedErr = $e->errorCode;
    }
    $assert('sec04_live_loopback_blocked_by_default', $liveBlockedErr === SafeHttpException::ERROR_SSRF_BLOCKED, $liveBlockedErr);

    // 4b. Hostname resolving via custom DNS to 127.0.0.1 allowed ONLY when allow_private_network = true (CURLOPT_RESOLVE pinning test!)
    $pinnedLoopbackClient = new SafeHttpClient(
        $configOpen,
        static fn(string $host): array => $host === 'internal-webhook.local' ? ['127.0.0.1'] : ['93.184.216.34'],
    );
    $liveOk = $pinnedLoopbackClient->request([
        'url' => "http://internal-webhook.local:{$port}/redirect-safe",
        'allowed_ports' => [$port],
        'allow_private_network' => true,
        'max_redirects' => 2,
    ]);
    $assert('sec04_live_curl_resolve_pinning_and_redirect_ok', $liveOk->status === 200 && $liveOk->body === 'SAFE_HTTP_LIVE_OK' && $liveOk->redirectsFollowed === 1 && $liveOk->resolvedIp === '127.0.0.1', "Body={$liveOk->body}, redir={$liveOk->redirectsFollowed}");

    // 4c. Live streaming byte limit kills real TCP cURL transfer + cleans up temp file
    $dlTarget = $tmpDir . '/truncated_download.bin';
    $liveSizeErr = '';
    try {
        $pinnedLoopbackClient->request([
            'url' => "http://127.0.0.1:{$port}/huge",
            'allowed_ports' => [$port],
            'allow_private_network' => true,
            'max_bytes' => 1024,
            'save_to_file' => $dlTarget,
        ]);
    } catch (SafeHttpException $e) {
        $liveSizeErr = $e->errorCode;
    }
    $assert('sec04_live_curl_stream_max_bytes_aborts_transfer', $liveSizeErr === SafeHttpException::ERROR_RESPONSE_TOO_LARGE, $liveSizeErr);
    $assert('sec04_live_curl_aborted_download_file_cleaned', !is_file($dlTarget), 'Truncated file unlinked');

    // ========================================================================
    // SECTION 5: All 9 Outbound Consumers Use SafeHttpClient
    // ========================================================================
    // Shared poison DNS where everything resolves to metadata/loopback
    $poisonDns = static fn(string $host): array => ['169.254.169.254'];
    $poisonSafeHttp = new SafeHttpClient($configOpen, $poisonDns, $noopTransport);

    // 5.1 BrokenLinkChecker
    $linkChecker = new BrokenLinkChecker($db, $configOpen, null, $poisonSafeHttp);
    $probeRes = $linkChecker->probeUrl('https://metadata-leak.example/secret');
    $assert('sec04_broken_link_checker_blocks_ssrf', $probeRes['status'] === 0 && str_contains((string) $probeRes['error'], 'SSRF'), json_encode($probeRes));

    // 5.2 WpWxrImporter
    $cache = new Cache($configOpen);
    $renderer = new ContentRenderer($configOpen);
    $media = new MediaEngine($db, $configOpen);
    $taxonomies = new TaxonomyRepository($db);
    $posts = new PostRepository($db, $taxonomies);
    $seo = new SeoEngine($db, $configOpen, $renderer, null, $poisonSafeHttp);
    $importer = new WpWxrImporter($db, $posts, $taxonomies, $media, $seo, $renderer, $cache, $configOpen, $poisonSafeHttp);

    $wxrPath = $tmpDir . '/ssrf_test.xml';
    file_put_contents($wxrPath, <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/">
<channel>
  <item>
    <title>WXR SSRF Test</title>
    <wp:post_id>901</wp:post_id>
    <wp:post_name>wxr-ssrf-test</wp:post_name>
    <wp:status>draft</wp:status>
    <wp:post_type>post</wp:post_type>
    <content:encoded><![CDATA[<p><img src="https://evil-ssrf.example/1.jpg" alt="test"></p>]]></content:encoded>
  </item>
</channel>
</rss>
XML
    );
    $wxrReport = $importer->importFile($wxrPath, 1, ['download_images' => true]);
    $assert('sec04_wxr_importer_skips_ssrf_image_safely', $wxrReport->postsImported === 1 && $wxrReport->mediaMigrated === 0 && count($wxrReport->warnings) > 0, json_encode($wxrReport->warnings));

    // 5.3 WebhookDispatcher
    $webhook = new WebhookDispatcher($db, $configOpen, null, $poisonSafeHttp);
    $ep = $webhook->createEndpoint([
        'name' => 'SSRF Webhook',
        'provider' => 'custom',
        'url' => 'https://metadata-target.example/hook',
        'events' => ['post.published'],
    ]);
    $whRes = $webhook->sendTest($ep['id']);
    $assert('sec04_webhook_dispatcher_blocks_ssrf', $whRes['ok'] === false && str_contains((string) $whRes['error'], 'SSRF'), (string) ($whRes['error'] ?? ''));

    // 5.4 S3StorageClient
    $s3 = new S3StorageClient($db, $configOpen, null, $poisonSafeHttp);
    $s3->saveSettings([
        'media_storage_driver' => 's3',
        'media_s3_endpoint' => 'https://internal-s3.example',
        'media_s3_bucket' => 'test-bucket',
        'media_s3_access_key' => 'AKIATEST',
        'media_s3_secret_key' => 'secret123',
        'media_s3_public_url' => 'https://cdn.example.com',
    ]);
    $s3TestRes = $s3->testConnection();
    $s3ErrMsg = (string) ($s3TestRes['error'] ?? '');
    $assert('sec04_s3_client_blocks_ssrf_endpoint', $s3TestRes['ok'] === false && str_contains($s3ErrMsg, 'SSRF'), $s3ErrMsg);

    // 5.5 AiHttpClient
    $aiClient = new AiHttpClient(null, $configOpen, $poisonSafeHttp);
    $aiErr = '';
    try {
        $aiClient->postJson('https://internal-ai.example/v1/chat', [], ['test' => 1]);
    } catch (RuntimeException $e) {
        $aiErr = $e->getMessage();
    }
    $assert('sec04_ai_client_blocks_ssrf', str_contains($aiErr, 'SSRF'), $aiErr);

    // 5.6 Updater (enforces GitHub host allowlist & HTTPS)
    $security = new Security($db, $configOpen);
    $backups = new BackupManager($db, $configOpen);
    $updater = new Updater($db, $configOpen, $backups, $security, $cache, null, '1.0.0', null, $poisonSafeHttp);
    $updRes = $updater->checkForUpdates(true);
    $assert('sec04_updater_blocks_ssrf_on_github_check', $updRes['ok'] === false && str_contains((string) ($updRes['error'] ?? ''), 'SSRF'), (string) ($updRes['error'] ?? ''));

    // 5.7 CommentEngine (Turnstile)
    $db->table('settings')->upsert(['setting_key' => 'turnstile_site_key', 'setting_value' => 'site_k', 'autoload' => 1], ['setting_key'], ['setting_value']);
    $db->table('settings')->upsert(['setting_key' => 'turnstile_secret_key', 'setting_value' => 'sec_k', 'autoload' => 1], ['setting_key'], ['setting_value']);
    $commentEngine = new CommentEngine($db, $configOpen, $security, $poisonSafeHttp);
    $tsOk = $commentEngine->verifyTurnstile('dummy-token', '198.51.100.1');
    $assert('sec04_comment_turnstile_uses_safe_http_and_fails_closed_on_ssrf', $tsOk === false, 'Turnstile blocked poisoned DNS');

    // 5.8 SeoEngine::pingIndexNow
    $db->table('settings')->upsert(['setting_key' => 'site_url', 'setting_value' => 'https://example.com', 'autoload' => 1], ['setting_key'], ['setting_value']);
    $db->table('settings')->upsert(['setting_key' => 'indexnow_key', 'setting_value' => 'indexnowtestkey1234', 'autoload' => 1], ['setting_key'], ['setting_value']);
    $idxRes = $seo->pingIndexNow(['https://example.com/hello']);
    $assert('sec04_seo_indexnow_uses_safe_http_and_blocks_ssrf', $idxRes['ok'] === false && str_contains((string) ($idxRes['error'] ?? ''), 'SSRF'), (string) ($idxRes['error'] ?? ''));

    // 5.9 MailTransport (Resend HTTP driver)
    $mailTransport = new MailTransport(null, $configOpen, $poisonSafeHttp);
    $mailErr = '';
    try {
        $mailTransport->send(MailDriver::RESEND, [
            'to' => 'reader@example.com',
            'subject' => 'Test',
            'html' => '<p>Test</p>',
            'from_email' => 'noreply@example.com',
            'from_name' => 'HiderBlog',
        ], ['resend_key' => 're_test_123']);
    } catch (RuntimeException $e) {
        $mailErr = $e->getMessage();
    }
    $assert('sec04_mail_transport_api_uses_safe_http_and_blocks_ssrf', str_contains($mailErr, 'SSRF'), $mailErr);

    $allPassed = true;
    foreach ($assertions as $a) {
        if (!$a['pass']) {
            $allPassed = false;
            break;
        }
    }
    $exitCode = $allPassed ? 0 : 1;
} catch (Throwable $e) {
    fwrite(STDERR, "FATAL EXCEPTION in r01_04_acceptance_test: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if (is_resource($serverProc)) {
        foreach ($serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    if ($tmpDir !== null && is_dir($tmpDir)) {
        ReleaseSupport::removeDirectoryRecursive($tmpDir);
    }
}

$passed = count(array_filter($assertions, static fn(array $a): bool => $a['pass']));
$total = count($assertions);
$failed = $total - $passed;

echo json_encode([
    'ok' => $exitCode === 0 && $failed === 0,
    'total' => $total,
    'passed' => $passed,
    'failed' => $failed,
    'assertions' => $assertions,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($exitCode);
