<?php

declare(strict_types=1);

/**
 * Background jobs: queue semantics (retry/backoff, dead letter, lease expiry, idempotency,
 * continuations, time budget) and the chunked, resumable WordPress import built on top of it
 * — including the admin upload → step polling flow and the cron worker.
 */

use Core\App;
use Core\Config;
use Core\Cron;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Installer;
use Core\Jobs\JobContext;
use Core\Jobs\JobQueue;
use Core\Request;
use Core\Session;
use Modules\WpImporter\WpImportJob;
use Modules\WpImporter\WpWxrImporter;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_jobs_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);

$rmDir = static function (string $dir) use (&$rmDir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
};

/** A WXR export with $n posts (+1 page, 1 draft, 1 attachment) */
$makeWxr = static function (string $path, int $n): void {
    $items = '';
    for ($i = 1; $i <= $n; $i++) {
        $items .= <<<XML
  <item>
    <title>Eski Yazı {$i}</title>
    <link>https://eski.example.invalid/2020/01/eski-yazi-{$i}/</link>
    <wp:post_id>{$i}00</wp:post_id>
    <wp:post_type>post</wp:post_type>
    <wp:status>publish</wp:status>
    <wp:post_name>eski-yazi-{$i}</wp:post_name>
    <wp:post_date_gmt>2020-01-0{$i} 10:00:00</wp:post_date_gmt>
    <content:encoded><![CDATA[<!-- wp:paragraph --><p>İçerik {$i} \\ ters bölü</p><!-- /wp:paragraph -->]]></content:encoded>
    <category domain="category" nicename="genel"><![CDATA[Genel]]></category>
  </item>

XML;
    }
    $xml = <<<XML
<?xml version="1.0" encoding="UTF-8" ?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">
<channel>
  <link>https://eski.example.invalid</link>
  <wp:base_site_url>https://eski.example.invalid</wp:base_site_url>
  <wp:category><wp:category_nicename>genel</wp:category_nicename><wp:cat_name><![CDATA[Genel]]></wp:cat_name></wp:category>
  <item>
    <title>Görsel</title>
    <wp:post_id>9</wp:post_id>
    <wp:post_type>attachment</wp:post_type>
    <wp:attachment_url>https://eski.example.invalid/a.jpg</wp:attachment_url>
  </item>
{$items}  <item>
    <title>Hakkımızda</title>
    <link>https://eski.example.invalid/hakkimizda/</link>
    <wp:post_id>7000</wp:post_id>
    <wp:post_type>page</wp:post_type>
    <wp:status>publish</wp:status>
    <wp:post_name>hakkimizda</wp:post_name>
    <content:encoded><![CDATA[<p>Biz kimiz</p>]]></content:encoded>
  </item>
  <item>
    <title>Taslak</title>
    <wp:post_id>7001</wp:post_id>
    <wp:post_type>post</wp:post_type>
    <wp:status>draft</wp:status>
    <wp:post_name>taslak</wp:post_name>
    <content:encoded><![CDATA[<p>Henüz değil</p>]]></content:encoded>
  </item>
</channel>
</rss>
XML;
    file_put_contents($path, $xml);
};

try {
    // =====================================================================
    // 1. Queue semantics on a bare migrated DB with a controllable clock
    // =====================================================================
    $db = new Database(['driver' => 'sqlite', 'sqlite_path' => $tmpRoot . '/queue.sqlite']);
    (new Migrator($db))->migrate();
    $clock = 1_800_000_000;
    $q = new JobQueue($db, static function () use (&$clock): int {
        return $clock;
    });

    $ran = [];
    $q->registerHandler('ok', static function (array $p) use (&$ran): array {
        $ran[] = $p['n'];

        return ['echo' => $p['n']];
    });
    $id1 = $q->enqueue('ok', ['n' => 1]);
    $w = $q->work();
    $assert('job_runs_and_finishes', $w['done'] === 1 && $ran === [1] && $q->find($id1)['status'] === JobQueue::DONE && ($q->find($id1)['progress']['echo'] ?? null) === 1);

    $k1 = $q->enqueue('ok', ['n' => 2], idempotencyKey: 'same');
    $k2 = $q->enqueue('ok', ['n' => 3], idempotencyKey: 'same');
    $assert('idempotency_key_dedupes', $k1 === $k2 && (int) $db->fetchColumn("SELECT COUNT(*) FROM jobs WHERE idempotency_key = 'same'") === 1);
    $q->work();

    // failure → backoff → dead → manual retry
    $fails = 0;
    $q->registerHandler('flaky', static function () use (&$fails): void {
        $fails++;
        throw new RuntimeException('uzak servis yok');
    });
    $fid = $q->enqueue('flaky', [], maxAttempts: 3);
    $q->work();
    $afterFirst = $q->find($fid);
    $q->work(); // not due yet (backoff)
    $assert('failure_schedules_backoff', $fails === 1 && $afterFirst['status'] === JobQueue::QUEUED && (int) $afterFirst['attempts'] === 1 && str_contains((string) $afterFirst['last_error'], 'uzak servis'));
    $clock += 31;
    $q->work();
    $clock += 61;
    $q->work();
    $assert('dead_after_max_attempts', $fails === 3 && $q->find($fid)['status'] === JobQueue::DEAD, 'fails=' . $fails);
    $clock += 10_000;
    $q->work();
    $assert('dead_jobs_not_retried_automatically', $fails === 3);
    $assert('manual_retry_revives_dead_job', $q->retry($fid) && $q->find($fid)['status'] === JobQueue::QUEUED && (int) $q->find($fid)['attempts'] === 0);
    $q->registerHandler('flaky', static fn(): array => ['fixed' => true]);
    $q->work();
    $assert('revived_job_completes', $q->find($fid)['status'] === JobQueue::DONE);

    // continuation (chunked work)
    $q->registerHandler('chunky', static function (array $p, JobContext $ctx) {
        $step = (int) ($p['step'] ?? 0) + 1;

        return $step < 4 ? JobQueue::again(['step' => $step], ['step' => $step]) : ['steps' => $step];
    });
    $cid = $q->enqueue('chunky');
    $q->work(maxJobs: 2);
    $mid = $q->find($cid);
    $q->work(maxJobs: 10);
    $assert(
        'continuation_saves_payload_and_progress',
        $mid['status'] === JobQueue::QUEUED && ($mid['payload']['step'] ?? 0) === 2 && ($mid['progress']['step'] ?? 0) === 2
            && $q->find($cid)['status'] === JobQueue::DONE && ($q->find($cid)['progress']['steps'] ?? 0) === 4,
    );

    // lease: a running job is not taken while its lease is valid, but is after it expires
    $lid = $q->enqueue('ok', ['n' => 9]);
    $db->execute('UPDATE jobs SET status = ?, locked_until = ?, locked_by = ? WHERE id = ?', [JobQueue::RUNNING, gmdate('Y-m-d H:i:s', $clock + 100), 'dead-worker', $lid]);
    $notYet = $q->runOne($lid);
    $clock += 101;
    $q->work();
    $assert('expired_lease_is_reclaimed', $notYet['outcome'] === 'not_claimed' && $q->find($lid)['status'] === JobQueue::DONE);

    // a worker that died (fatal error) costs an attempt; when attempts run out the job goes dead
    $crashId = $q->enqueue('ok', ['n' => 7], maxAttempts: 2);
    $crashed = 0;
    for ($i = 0; $i < 2; $i++) {
        $db->execute('UPDATE jobs SET status = ?, locked_until = ?, locked_by = ? WHERE id = ?', [JobQueue::RUNNING, gmdate('Y-m-d H:i:s', $clock - 1), 'dead-worker', $crashId]);
        $crashed++;
        $r = $q->runOne($crashId);
    }
    $crashRow = $q->find($crashId);
    $assert('crashed_worker_counts_attempt_and_dies', $crashRow['status'] === JobQueue::DEAD && (int) $crashRow['attempts'] === 2 && str_contains((string) $crashRow['last_error'], 'yarıda'), json_encode($crashRow) ?: '');

    // a worker whose lease was taken over cannot overwrite the new owner's state
    $ownId = $q->enqueue('ok', ['n' => 8]);
    $db->execute('UPDATE jobs SET status = ?, locked_until = ?, locked_by = ? WHERE id = ?', [JobQueue::RUNNING, gmdate('Y-m-d H:i:s', $clock + 300), 'other-worker', $ownId]);
    $execute = (new ReflectionMethod(JobQueue::class, 'execute'))->getClosure($q);
    $execute($db->fetchOne('SELECT * FROM jobs WHERE id = ?', [$ownId]), 1000.0);
    $assert('stale_worker_cannot_finish_foreign_claim', $q->find($ownId)['status'] === JobQueue::RUNNING);
    $db->execute('DELETE FROM jobs WHERE id = ?', [$ownId]);

    // unknown handler is parked without burning attempts
    $uid = $q->enqueue('kayip_modul');
    $q->work();
    $assert('unknown_type_parked', $q->find($uid)['status'] === JobQueue::QUEUED && (int) $q->find($uid)['attempts'] === 0 && str_contains((string) $q->find($uid)['last_error'], 'kayıtlı değil'));

    // time budget
    $q->registerHandler('slow', static function (): void {
        usleep(30_000);
    });
    for ($i = 0; $i < 5; $i++) {
        $q->enqueue('slow');
    }
    $budget = $q->work(maxJobs: 50, timeBudgetMs: 40.0);
    $assert('time_budget_respected', $budget['ran'] >= 1 && $budget['ran'] < 5, 'ran=' . $budget['ran']);

    $clock += 8 * 86400;
    $assert('purge_finished_jobs', $q->purgeFinished() > 0 && $q->stats()[JobQueue::DONE] === 0);

    // =====================================================================
    // 2. Installed site: chunked import, idempotency, admin + cron flows
    // =====================================================================
    $siteDir = $tmpRoot . '/site';
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'storage/backups', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    $install = (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Jobs Test', 'site_url' => 'http://127.0.0.1', 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => 'yonetim-job',
        'admin_username' => 'jobadmin', 'admin_email' => 'admin@example.com', 'admin_display_name' => 'Job Admin',
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('site_installed', ($install['ok'] ?? false) === true);
    $cfg = (array) require $siteDir . '/config.php';

    Core\Event::clear();
    $app = new App($siteDir, new Config($siteDir, $cfg, true), registerErrorHandlers: false);
    $app->boot();
    /** @var Database $sdb */
    $sdb = $app->make(Database::class);
    /** @var WpWxrImporter $importer */
    $importer = $app->make(WpWxrImporter::class);
    $postCount = static fn(): int => (int) $sdb->fetchColumn('SELECT COUNT(*) FROM posts');
    $base = $postCount();

    $wxr = $tmpRoot . '/export.xml';
    $makeWxr($wxr, 7);
    $opts = ['download_images' => false, 'create_redirects' => true, 'import_comments' => false, 'lang' => 'tr'];

    // 2a. chunks of 2 items
    $state = WpWxrImporter::newState();
    $steps = 0;
    do {
        $r = $importer->importChunk($wxr, 1, $opts, $state, INF, 2);
        $state = $r['state'];
        $steps++;
    } while (!$r['done'] && $steps < 50);
    $report = WpWxrImporter::reportFromState($state);
    $assert(
        'chunked_import_complete',
        $steps === 5 && $report->postsImported === 8 && $report->pagesImported === 1 && $postCount() === $base + 9 && (int) $state['total'] === 9,
        sprintf('steps=%d posts=%d pages=%d total=%d', $steps, $report->postsImported, $report->pagesImported, (int) $state['total']),
    );
    $assert('backslash_content_survives_import', str_contains((string) $sdb->fetchColumn("SELECT content FROM posts WHERE slug = 'eski-yazi-3'"), '\\ ters bölü'));
    $assert('redirects_created', (int) $sdb->fetchColumn('SELECT COUNT(*) FROM redirects') >= 8);
    $assert('import_map_recorded', (int) $sdb->fetchColumn("SELECT COUNT(*) FROM import_items WHERE source = 'eski.example.invalid'") === 9);

    // 2b. importing the same file again creates nothing new
    $again = $importer->importFile($wxr, 1, $opts);
    $assert('reimport_is_idempotent', $postCount() === $base + 9 && $again->postsImported === 0 && $again->skipped >= 9, 'skipped=' . $again->skipped);

    // 2c. a retried step (crash after creating posts, before saving state) does not duplicate
    $makeWxr($tmpRoot . '/export2.xml', 3);
    $xml2 = str_replace(['eski.example.invalid', '00</wp:post_id>'], ['ikinci.example.invalid', '01</wp:post_id>'], (string) file_get_contents($tmpRoot . '/export2.xml'));
    $xml2 = str_replace('<wp:post_name>eski-yazi-', '<wp:post_name>ikinci-yazi-', $xml2);
    file_put_contents($tmpRoot . '/export2.xml', $xml2);
    $s0 = WpWxrImporter::newState();
    $firstTry = $importer->importChunk($tmpRoot . '/export2.xml', 1, $opts, $s0, INF, 2);
    $before = $postCount();
    $retry = $importer->importChunk($tmpRoot . '/export2.xml', 1, $opts, $s0, INF, 2); // same input state again
    $assert('retried_step_does_not_duplicate', $postCount() === $before && (int) $retry['state']['counts']['already_imported'] === 2);

    // 2d. admin: upload → queued job → step polling until done
    $cookie = $app->config->string('session.name', 'hb_session');
    $app->handle(new Request(HttpMethod::GET, '/yonetim-job/login'));
    $sess = $app->make(Session::class);
    $sid = (string) ($sess->id ?? '');
    $login = $app->handle(new Request(HttpMethod::POST, '/yonetim-job/login', post: ['_csrf' => $sess->csrfToken, 'identifier' => 'jobadmin', 'password' => 'StrongPassphrase!2026'], cookies: [$cookie => $sid]));
    foreach ($login->cookies as $ck) {
        if ($ck->name === $cookie && $ck->value !== '') {
            $sid = $ck->value;
        }
    }
    if ($app->make(Session::class)->id !== null) {
        $sid = (string) $app->make(Session::class)->id;
    }
    $csrf = $app->make(Session::class)->csrfToken;

    $makeWxr($tmpRoot . '/upload.xml', 4);
    $up = str_replace(['eski.example.invalid', '<wp:post_name>eski-yazi-'], ['ucuncu.example.invalid', '<wp:post_name>ucuncu-yazi-'], (string) file_get_contents($tmpRoot . '/upload.xml'));
    file_put_contents($tmpRoot . '/upload.xml', $up);
    $beforeUpload = $postCount();
    $res = $app->handle(new Request(
        HttpMethod::POST,
        '/yonetim-job/import/wordpress',
        post: ['_csrf' => $csrf, 'lang' => 'tr', 'create_redirects' => '1'],
        cookies: [$cookie => $sid],
        files: ['wxr_file' => ['name' => 'export.xml', 'type' => 'text/xml', 'tmp_name' => $tmpRoot . '/upload.xml', 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmpRoot . '/upload.xml')]],
        headers: ['accept' => 'application/json'],
    ));
    $queued = json_decode($res->body, true);
    $jobId = (int) ($queued['job_id'] ?? 0);
    $assert('upload_enqueues_job_without_importing', $res->statusCode === 202 && $jobId > 0 && $postCount() === $beforeUpload, $res->body);

    $polls = 0;
    $view = [];
    do {
        $stepRes = $app->handle(new Request(HttpMethod::POST, '/yonetim-job/import/jobs/' . $jobId . '/step', post: ['_csrf' => $csrf], cookies: [$cookie => $sid], headers: ['accept' => 'application/json']));
        $view = json_decode($stepRes->body, true) ?: [];
        $polls++;
    } while (empty($view['finished']) && $polls < 20);
    $assert(
        'step_polling_finishes_import',
        ($view['status'] ?? '') === 'done' && ($view['percent'] ?? 0) === 100 && $postCount() === $beforeUpload + 6 && ($view['report']['posts_imported'] ?? 0) === 5,
        json_encode($view) ?: '',
    );
    $stored = glob($siteDir . '/storage/imports/*.xml') ?: [];
    $assert('stored_xml_removed_after_import', $stored === [], implode(',', $stored));

    $page = $app->handle(new Request(HttpMethod::GET, '/yonetim-job/import', query: ['job' => (string) $jobId], cookies: [$cookie => $sid]));
    $assert('import_page_shows_job', $page->statusCode === 200 && str_contains($page->body, 'İçe Aktarma #' . $jobId) && str_contains($page->body, 'Tamamlandı'));
    $cronPage = $app->handle(new Request(HttpMethod::GET, '/yonetim-job/cron', cookies: [$cookie => $sid]));
    $assert('cron_page_lists_jobs', $cronPage->statusCode === 200 && str_contains($cronPage->body, 'Arka Plan İşleri') && str_contains($cronPage->body, 'wp_import'));

    // 2e. cron worker picks up a queued import on its own
    /** @var JobQueue $queue */
    $queue = $app->make(JobQueue::class);
    $makeWxr($tmpRoot . '/cron.xml', 2);
    $cx = str_replace(['eski.example.invalid', '<wp:post_name>eski-yazi-'], ['dorduncu.example.invalid', '<wp:post_name>dorduncu-yazi-'], (string) file_get_contents($tmpRoot . '/cron.xml'));
    file_put_contents($tmpRoot . '/cron.xml', $cx);
    $cronJob = $queue->enqueue(WpImportJob::TYPE, ['file' => $tmpRoot . '/cron.xml', 'author_id' => 1, 'options' => $opts, 'state' => WpWxrImporter::newState()]);
    /** @var Cron $cron */
    $cron = $app->make(Cron::class);
    $cronRes = $cron->runDue(trigger: 'cli', force: true, onlyJob: 'process_jobs');
    $assert('cron_process_jobs_runs_queue', $cronRes['ok'] && $queue->find($cronJob)['status'] === JobQueue::DONE, json_encode($cronRes['jobs']['process_jobs'] ?? []) ?: '');
} finally {
    Core\Event::clear();
    $rmDir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'jobs/job_queue',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
