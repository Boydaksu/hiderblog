<?php

declare(strict_types=1);

/**
 * Paylaşımlı hosting kararlılığı:
 *  - cron'suz (pseudo) çalıştırmada en gecikmiş iş önce koşar; günlük işler dakikalık işlerin arkasında kalmaz
 *  - bellek sınırını aşacak kadar büyük görsel, açılmadan anlaşılır bir hatayla reddedilir
 *  - sayfa önbelleği: takip parametreli (utm, fbclid) ve ?page=N istekleri de önbellekten; yazı
 *    kaydı listenin bütün sayfalarını düşürür; toplu işlemde etiket temizliği tek tarama
 *  - şifreli yedek parça parça yazılır/okunur; yarıda kesilmiş dosya kabul edilmez; eski biçim okunur
 */

use Core\Cache;
use Core\Config;
use Core\Cron;
use Core\Enums\HttpMethod;
use Core\Request;
use Core\Response;
use Core\Database;
use Core\MediaEngine;
use Core\Security\SecretVault;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$tmp = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_stab_' . bin2hex(random_bytes(5));
@mkdir($tmp . '/cache', 0775, true);

try {
    $config = new Config($tmp, [
        'paths' => ['cache' => $tmp . '/cache'],
        'security' => ['app_key' => bin2hex(random_bytes(32)), 'app_key_id' => 'k1', 'previous_app_keys' => []],
    ], loadedFromFile: true);

    // --- pseudo-cron order
    $db = new Database(['driver' => 'sqlite', 'sqlite_path' => $tmp . '/db.sqlite']);
    $cron = new Cron($db, $config);
    $ran = [];
    $cron->registerJob('minute_a', 'A', '', 60, static function () use (&$ran): array { $ran[] = 'minute_a'; return []; });
    $cron->registerJob('minute_b', 'B', '', 60, static function () use (&$ran): array { $ran[] = 'minute_b'; return []; });
    $cron->registerJob('daily_c', 'C', '', 86400, static function () use (&$ran): array { $ran[] = 'daily_c'; return []; });
    $cron->registerJob('daily_d', 'D', '', 86400, static function () use (&$ran): array { $ran[] = 'daily_d'; return []; });

    $now = 1_800_000_000;
    for ($i = 0; $i < 4; $i++) {
        $cron->runDue('pseudo', nowTs: $now + $i * 120);
    }
    $assert('pseudo_cron_reaches_daily_jobs', in_array('daily_c', $ran, true) && in_array('daily_d', $ran, true), implode(',', $ran));
    $report = $cron->runDue('pseudo', nowTs: $now + 10_000);
    $assert('cron_report_in_registration_order', array_keys($report['jobs']) === ['minute_a', 'minute_b', 'daily_c', 'daily_d'], implode(',', array_keys($report['jobs'])));
    $assert('not_due_job_reported_skipped', ($report['jobs']['daily_c']['status'] ?? '') === 'skipped', json_encode($report['jobs']) ?: '');

    // --- huge image refused before GD opens it (header says 9000×6000, file is tiny)
    $png = $tmp . '/small.png';
    $im = imagecreatetruecolor(10, 10);
    imagepng($im, $png);
    $bytes = (string) file_get_contents($png);
    $bytes = substr_replace($bytes, pack('NN', 9000, 6000), 16, 8);
    file_put_contents($tmp . '/huge.png', $bytes);
    $media = (new ReflectionClass(MediaEngine::class))->newInstanceWithoutConstructor();
    $check = (new ReflectionMethod(MediaEngine::class, 'assertDecodableSize'))->getClosure($media);
    $msg = '';
    try {
        $check($tmp . '/huge.png');
    } catch (InvalidArgumentException $e) {
        $msg = $e->getMessage();
    }
    $assert('huge_image_refused', str_contains($msg, '9000×6000'), $msg);
    $okSmall = true;
    try {
        $check($png);
    } catch (Throwable) {
        $okSmall = false;
    }
    $assert('small_image_allowed', $okSmall);

    // --- page cache: tracking params, ?page=N, purge of all pages, batched purges
    $cache = new Cache($config);
    $req = static fn(string $uri): Request => Request::create(HttpMethod::GET, $uri, headers: ['Accept' => 'text/html'], server: ['HTTP_HOST' => 'blog.test']);
    $html = static fn(string $body): Response => Response::html($body)->withCacheControl(600);
    $assert('utm_request_cacheable', $cache->evaluateRequestPolicy($req('/yazi?utm_source=x&fbclid=1'))['cacheable']);
    $assert('other_query_not_cacheable', !$cache->evaluateRequestPolicy($req('/ara?q=php'))['cacheable']);
    $assert('bad_page_not_cacheable', !$cache->evaluateRequestPolicy($req('/?page=abc'))['cacheable']);
    $assert('huge_page_number_not_cacheable', !$cache->evaluateRequestPolicy($req('/?page=5000'))['cacheable']);
    $cache->storePage($req('/kategori/php'), $html('<p>sayfa 1</p>'), ['archive:tr']);
    $cache->storePage($req('/kategori/php?page=2'), $html('<p>sayfa 2</p>'), ['archive:tr']);
    $assert('single_post_page2_not_stored', !$cache->storePage($req('/tr/tekil-yazi?page=2'), $html('<p>tekil</p>'), ['post:1', 'lang:tr']));
    $p1 = $cache->servePage($req('/kategori/php?utm_campaign=x'));
    $p2 = $cache->servePage($req('/kategori/php?page=2'));
    $assert('pages_cached_separately', $p1 !== null && str_contains($p1->body, 'sayfa 1') && $p2 !== null && str_contains($p2->body, 'sayfa 2'));
    $etag1 = $p1 !== null ? (string) ($p1->header('ETag') ?? '') : '';
    $req304 = Request::create(HttpMethod::GET, '/kategori/php', headers: ['Accept' => 'text/html', 'If-None-Match' => $etag1], server: ['HTTP_HOST' => 'blog.test']);
    $res304 = $etag1 !== '' ? $cache->servePage($req304) : null;
    $assert('cache_304_keeps_max_age_zero', $res304 !== null && $res304->statusCode === 304 && str_contains((string) ($res304->header('Cache-Control') ?? ''), 'max-age=0'));
    $cache->batchPurges(static function () use ($cache): void {
        $cache->purgeTags(['archive:tr']);
        $cache->purgeTags(['post:1']);
    });
    $assert('batched_purge_removes_all_pages', $cache->servePage($req('/kategori/php')) === null && $cache->servePage($req('/kategori/php?page=2')) === null);

    // --- streamed backup encryption
    $vault = new SecretVault($config);
    $plain = $tmp . '/plain.bin';
    file_put_contents($plain, random_bytes(3 * 1024 * 1024 + 12345));
    $vault->encryptFile($plain, $tmp . '/enc.bin');
    $encHead = (string) file_get_contents($tmp . '/enc.bin', false, null, 0, 8);
    $vault->decryptFile($tmp . '/enc.bin', $tmp . '/dec.bin');
    $assert('stream_encrypt_roundtrip', $encHead === SecretVault::BACKUP_STREAM_MAGIC && hash_file('sha256', $plain) === hash_file('sha256', $tmp . '/dec.bin'));

    $encBytes = (string) file_get_contents($tmp . '/enc.bin');
    file_put_contents($tmp . '/cut.bin', substr($encBytes, 0, 1024 * 1024 + 200));
    $truncatedRefused = false;
    try {
        $vault->decryptFile($tmp . '/cut.bin', $tmp . '/cut.out');
    } catch (Throwable) {
        $truncatedRefused = !is_file($tmp . '/cut.out');
    }
    $assert('truncated_backup_refused', $truncatedRefused);

    file_put_contents($tmp . '/legacy.bin', $vault->encryptBinary('eski yedek', 'backup_archive'));
    $vault->decryptFile($tmp . '/legacy.bin', $tmp . '/legacy.out');
    $assert('legacy_envelope_still_readable', file_get_contents($tmp . '/legacy.out') === 'eski yedek');
} finally {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($tmp);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'core/stability',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
