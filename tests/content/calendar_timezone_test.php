<?php

declare(strict_types=1);

/**
 * Yayın takvimi sitenin saat diliminde gün hesaplar (veriler UTC saklanır):
 *  - 30.11 22:30 UTC = 01.12 01:30 İstanbul → Aralık'ta, 1 Aralık gününde görünür, Kasım'da görünmez
 *  - saat sütunu yerel saati gösterir
 *  - durum geçişi editoryal notu sürüm kontrolü olmadan değiştiremez
 */

use Core\App;
use Core\Config;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Content\PostRepository;
use Core\Response;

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

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_caltz_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    $adminPath = '/yonetim-cal';
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'CalTz',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => ltrim($adminPath, '/'),
        'admin_username' => 'caladmin',
        'admin_email' => 'cal@example.test',
        'admin_display_name' => 'Cal Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);

    $cfg = (array) require $siteDir . '/config.php';
    $cfg['paths']['themes'] = $repoRoot . '/themes';
    $cfg['app']['env'] = 'testing';
    $cfg['app']['debug'] = true;
    $cfg['app']['timezone'] = 'Europe/Istanbul';

    $bootApp = static function () use ($siteDir, $cfg): App {
        Event::clear();
        $app = new App($siteDir, new Config($siteDir, $cfg, loadedFromFile: true), registerErrorHandlers: false);
        $app->boot();

        return $app;
    };

    $app = $bootApp();
    /** @var Database $db */
    $db = $app->make(Database::class);
    (new Migrator($db, $repoRoot . '/core/Database/migrations'))->migrate();

    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $postId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Gece Yarısı Yazısı',
        'slug' => 'gece-yarisi',
        'excerpt' => 'Özet.',
        'content' => 'Gövde.',
        'content_format' => 'markdown',
        'editorial_note' => 'ILK_NOT',
    ], 1);
    $db->table('posts')->where('id', $postId)->update([
        'published_at' => '2026-11-30 22:30:00',
        'updated_at' => '2026-11-30 22:30:00',
        'created_at' => '2026-11-30 22:30:00',
    ]);

    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $jsonHeaders = ['Accept' => 'application/json'];
    $extractCsrf = static fn(string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
    $web = $bootApp();
    $loginGet = $web->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $loginPost = $web->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $extractCsrf($loginGet->body), 'identifier' => 'caladmin', 'password' => 'StrongPassphrase!2026'],
        server: $srv,
    ));
    $sid = $extractCookie($loginPost) ?: $sid;

    $dec = $web->handle(Request::create(HttpMethod::GET, $adminPath . '/calendar', query: ['month' => '2026-12'], cookies: ['hb_session' => $sid], headers: $jsonHeaders, server: $srv));
    $nov = $web->handle(Request::create(HttpMethod::GET, $adminPath . '/calendar', query: ['month' => '2026-11'], cookies: ['hb_session' => $sid], headers: $jsonHeaders, server: $srv));
    $decData = json_decode($dec->body, true);
    $novData = json_decode($nov->body, true);
    $decDays = is_array($decData['days'] ?? null) ? $decData['days'] : [];
    $novDays = is_array($novData['days'] ?? null) ? $novData['days'] : [];

    $assert('post_on_local_day_in_december', isset($decDays['2026-12-01']), 'dec keys=' . implode(',', array_keys($decDays)) . ' status=' . $dec->statusCode);
    $assert('post_not_in_november', !isset($novDays['2026-11-30']) && $novDays === [], 'nov keys=' . implode(',', array_keys($novDays)));
    $assert('local_time_shown', ($decDays['2026-12-01'][0]['calendar_local'] ?? '') === '2026-12-01 01:30', (string) ($decDays['2026-12-01'][0]['calendar_local'] ?? ''));

    $page = $web->handle(Request::create(HttpMethod::GET, $adminPath . '/calendar', query: ['month' => '2026-12'], cookies: ['hb_session' => $sid], server: $srv));
    $transition = $web->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/calendar/posts/' . $postId . '/status',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $extractCsrf($page->body), 'status' => 'draft', 'editorial_note' => 'EZILMIS_NOT'],
        server: $srv,
    ));
    $row = $posts->findById($postId);
    $assert(
        'transition_does_not_overwrite_note',
        $transition->statusCode === 303 && ($row['status'] ?? '') === 'draft' && ($row['editorial_note'] ?? '') === 'ILK_NOT',
        'status=' . ($row['status'] ?? '?') . ' note=' . ($row['editorial_note'] ?? '?'),
    );
} finally {
    Event::clear();
    $rmDir($siteDir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'content/calendar_timezone',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
