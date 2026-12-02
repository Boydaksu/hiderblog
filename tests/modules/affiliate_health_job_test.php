<?php

declare(strict_types=1);

/**
 * Affiliate kırık hedef taraması kuyrukta adım adım ilerler:
 *  - her adım en fazla 20 link, imleç id tabanlı (araya eklenen/silinen link kaymaz)
 *  - 45 link → 3 adım, rapor ayarlara kaydedilir, kırıklar doğru sayılır
 *  - panel ucu kilit kapalıyken taramayı hiç başlatmaz
 *  - panel ucu süren işi yeniden başlatmaz, kaldığı yerden devam ettirir
 */

use Core\App;
use Core\Config;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Jobs\JobQueue;
use Core\Response;
use Modules\Affiliate\AffiliateHealthJob;
use Modules\Affiliate\AffiliateManager;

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

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_affjob_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    $adminPath = '/yonetim-aff';
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'AffJob',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => ltrim($adminPath, '/'),
        'admin_username' => 'affadmin',
        'admin_email' => 'aff@example.test',
        'admin_display_name' => 'Aff Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);

    $cfg = (array) require $siteDir . '/config.php';
    $cfg['paths']['themes'] = $repoRoot . '/themes';
    $cfg['app']['env'] = 'testing';
    $cfg['app']['debug'] = true;

    $bootApp = static function (array $override = []) use ($siteDir, $cfg): App {
        Event::clear();
        $app = new App($siteDir, new Config($siteDir, array_replace_recursive($cfg, $override), loadedFromFile: true), registerErrorHandlers: false);
        $app->boot();

        return $app;
    };

    $app = $bootApp();
    /** @var Database $db */
    $db = $app->make(Database::class);
    (new Migrator($db, $repoRoot . '/core/Database/migrations'))->migrate();

    /** @var AffiliateManager $affiliate */
    $affiliate = $app->make(AffiliateManager::class);
    for ($i = 1; $i <= 45; $i++) {
        $affiliate->create(sprintf('link-%02d', $i), $i % 10 === 0 ? "https://broken.example.test/{$i}" : "https://ok.example.test/{$i}");
    }

    $calls = [];
    $transport = static function (string $url) use (&$calls): array {
        $calls[] = $url;

        return str_contains($url, 'broken.') ? ['status' => 404] : ['status' => 200];
    };

    /** @var JobQueue $jobs */
    $jobs = $app->make(JobQueue::class);
    $jobs->registerHandler(AffiliateHealthJob::TYPE, new AffiliateHealthJob($affiliate, $transport));

    $assert('handler_registered_on_boot', $bootApp()->make(JobQueue::class)->hasHandler(AffiliateHealthJob::TYPE));

    $jobId = $jobs->enqueue(AffiliateHealthJob::TYPE, []);
    $step1 = $jobs->runOne($jobId, 60_000.0);
    $p1 = (array) ($step1['job']['progress'] ?? []);
    $assert(
        'first_step_checks_twenty_and_continues',
        ($step1['outcome'] ?? '') === 'continued' && ($p1['checked'] ?? 0) === 20 && ($p1['total'] ?? 0) === 45 && count($calls) === 20,
        json_encode($step1['outcome'] ?? null) . ' ' . json_encode($p1),
    );
    $assert('active_of_type_finds_running_scan', ($jobs->activeOfType(AffiliateHealthJob::TYPE)['id'] ?? 0) === $jobId);

    // A link added between steps must still be checked, and none checked twice.
    $affiliate->create('link-46', 'https://broken.example.test/46');

    $jobs->runOne($jobId, 60_000.0);
    $step3 = $jobs->runOne($jobId, 60_000.0);
    $final = $jobs->find($jobId);
    $report = $affiliate->lastHealthReport();
    $assert(
        'scan_finishes_after_three_steps',
        ($final['status'] ?? '') === JobQueue::DONE && count($calls) === 46 && count(array_unique($calls)) === 46,
        'status=' . ($final['status'] ?? '?') . ' calls=' . count($calls) . ' outcome=' . ($step3['outcome'] ?? ''),
    );
    $assert(
        'report_saved_with_broken_links',
        is_array($report) && $report['checked'] === 46 && count($report['broken']) === 5
            && ($report['broken'][0]['slug'] ?? '') === 'link-10' && $report['finished_at'] !== '',
        json_encode($report === null ? null : ['checked' => $report['checked'], 'broken' => count($report['broken'])]) ?: '',
    );
    $assert('no_active_scan_after_finish', $jobs->activeOfType(AffiliateHealthJob::TYPE) === null);

    $assert(
        'sync_helper_still_works',
        $affiliate->checkTargetsHealth(10, $transport)['checked'] === 10,
    );

    // Admin endpoint with outbound HTTP locked: no job is created.
    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $extractCsrf = static fn(string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
    $web = $bootApp();
    $loginGet = $web->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $loginPost = $web->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $extractCsrf($loginGet->body), 'identifier' => 'affadmin', 'password' => 'StrongPassphrase!2026'],
        server: $srv,
    ));
    $sid = $extractCookie($loginPost) ?: $sid;
    $page = $web->handle(Request::create(HttpMethod::GET, $adminPath . '/affiliate', cookies: ['hb_session' => $sid], server: $srv));
    $assert('index_shows_last_report', $page->statusCode === 200 && str_contains($page->body, 'Son tarama') && str_contains($page->body, 'link-10'), 'status=' . $page->statusCode);

    $before = (int) $db->fetchColumn("SELECT COUNT(*) FROM jobs WHERE type = 'affiliate_health'");
    $blocked = $web->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/affiliate/check-health',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $extractCsrf($page->body)],
        server: $srv,
    ));
    $after = (int) $db->fetchColumn("SELECT COUNT(*) FROM jobs WHERE type = 'affiliate_health'");
    $assert('locked_outbound_starts_no_job', $blocked->statusCode === 303 && $before === $after, "status={$blocked->statusCode} before={$before} after={$after}");

    // Resume: an active scan is continued, not duplicated.
    $resumeId = $jobs->enqueue(AffiliateHealthJob::TYPE, ['last_id' => 40, 'checked' => 40, 'healthy' => 36, 'broken' => []]);
    $open = $bootApp(['safety' => ['allow_outbound_http' => true]]);
    $open->make(JobQueue::class)->registerHandler(AffiliateHealthJob::TYPE, new AffiliateHealthJob($open->make(AffiliateManager::class), $transport));
    $resume = $open->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/affiliate/check-health',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $extractCsrf($page->body)],
        server: $srv,
    ));
    $resumed = $jobs->find($resumeId);
    $count = (int) $db->fetchColumn("SELECT COUNT(*) FROM jobs WHERE type = 'affiliate_health'");
    $assert(
        'endpoint_resumes_active_scan',
        $resume->statusCode === 303 && ($resumed['status'] ?? '') === JobQueue::DONE && $count === $after + 1,
        'status=' . ($resumed['status'] ?? '?') . " jobs={$count}",
    );
} finally {
    Event::clear();
    $rmDir($siteDir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'modules/affiliate_health_job',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
