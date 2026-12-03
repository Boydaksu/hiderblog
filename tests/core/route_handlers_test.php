<?php

declare(strict_types=1);

/**
 * Rota → controller bağlantıları:
 *  - her rota işleyicisi var olan bir metoda gider ve Router'ın geçirdiği (Request, App) imzasına uyar
 *    (v1.2.0'da kullanıcı düzenle/güncelle/sil `array $params` beklediği için 500 veriyordu)
 *  - kullanıcı düzenleme, güncelleme ve silme HTTP üzerinden uçtan uca çalışır
 *  - yorum moderasyonunda durum filtresi sayfalama bağlantılarında korunur
 */

use Core\App;
use Core\Config;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Auth\UserRepository;
use Core\Router;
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

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_routes_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    $adminPath = '/yonetim-rt';
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Routes', 'site_url' => 'http://127.0.0.1', 'timezone' => 'UTC', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => ltrim($adminPath, '/'),
        'admin_username' => 'rtadmin', 'admin_email' => 'rt@example.test', 'admin_display_name' => 'RT Admin',
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);

    $cfg = (array) require $siteDir . '/config.php';
    $cfg['paths']['themes'] = $repoRoot . '/themes';
    $cfg['app']['env'] = 'testing';
    $cfg['app']['debug'] = true;
    $cfg['modules'] = (array) require $repoRoot . '/tests/fixtures/modules_all_on.php';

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

    // 1. Every route handler matches what Router::dispatch passes: ($request, $app).
    /** @var Router $router */
    $router = $app->router();
    $bad = [];
    foreach ($router->routes as $route) {
        $handler = $route->handler;
        if (!is_array($handler) || count($handler) !== 2 || !is_string($handler[0])) {
            continue;
        }
        [$class, $method] = $handler;
        if (!class_exists($class) || !method_exists($class, $method)) {
            $bad[] = "{$route->pattern} → {$class}::{$method} (yok)";
            continue;
        }
        $params = (new ReflectionMethod($class, $method))->getParameters();
        if ($params === []) {
            // House rule: every action takes (Request $request[, App $app]), even if it does not read it.
            $bad[] = "{$route->pattern} → {$class}::{$method}() Request parametresi yok";
        }
        foreach ($params as $i => $param) {
            $type = $param->getType();
            $name = $type instanceof ReflectionNamedType ? $type->getName() : (string) $type;
            $ok = match ($i) {
                0 => $type === null || $name === Request::class,
                1 => $type === null || $name === App::class || $name === 'mixed',
                default => $param->isOptional(),
            };
            if (!$ok) {
                $bad[] = "{$route->pattern} → {$class}::{$method}() parametre #" . ($i + 1) . " {$name}";
            }
        }
    }
    $assert('all_route_handlers_match_dispatch_signature', $bad === [], implode('; ', $bad));
    $assert('routes_were_checked', count($router->routes) > 100, (string) count($router->routes));

    // 2. User edit / update / delete over HTTP.
    /** @var UserRepository $users */
    $users = $app->make(UserRepository::class);
    $uid = $users->create(['username' => 'yazar1', 'email' => 'yazar1@example.test', 'password' => 'AnotherStrongPass!2026', 'display_name' => 'Yazar Bir', 'role' => 'author']);

    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $extractCsrf = static fn(string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
    $web = $bootApp();
    $loginGet = $web->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $loginPost = $web->handle(Request::create(HttpMethod::POST, $adminPath . '/login', cookies: ['hb_session' => $sid], post: ['_csrf' => $extractCsrf($loginGet->body), 'identifier' => 'rtadmin', 'password' => 'StrongPassphrase!2026'], server: $srv));
    $sid = $extractCookie($loginPost) ?: $sid;

    $edit = $web->handle(Request::create(HttpMethod::GET, "{$adminPath}/users/{$uid}/edit", cookies: ['hb_session' => $sid], server: $srv));
    $assert('user_edit_form_renders', $edit->statusCode === 200 && str_contains($edit->body, 'yazar1'), 'status=' . $edit->statusCode);

    $update = $web->handle(Request::create(HttpMethod::POST, "{$adminPath}/users/{$uid}", cookies: ['hb_session' => $sid], post: [
        '_csrf' => $extractCsrf($edit->body), 'username' => 'yazar1', 'email' => 'yazar1@example.test',
        'display_name' => 'Yazar Güncel', 'role' => 'editor', 'author_slug' => 'yazar-guncel',
    ], server: $srv));
    $after = $users->findById($uid);
    $assert(
        'user_update_saves',
        $update->statusCode === 303 && is_array($after) && ($after['display_name'] ?? '') === 'Yazar Güncel' && ($after['role'] ?? '') === 'editor',
        'status=' . $update->statusCode . ' name=' . (string) ($after['display_name'] ?? '?'),
    );

    $list = $web->handle(Request::create(HttpMethod::GET, "{$adminPath}/users", cookies: ['hb_session' => $sid], server: $srv));
    $delete = $web->handle(Request::create(HttpMethod::POST, "{$adminPath}/users/{$uid}/delete", cookies: ['hb_session' => $sid], post: ['_csrf' => $extractCsrf($list->body)], server: $srv));
    $assert('user_delete_removes', $delete->statusCode === 303 && $users->findById($uid) === null, 'status=' . $delete->statusCode);

    // 3. Comment moderation keeps the status filter on pagination links (the filter used to be overwritten with '').
    $postId = (int) $db->insert('posts', ['type' => 'post', 'status' => 'published', 'lang' => 'tr', 'title' => 'Yorumlu', 'slug' => 'yorumlu', 'content' => 'x', 'content_format' => 'markdown', 'author_id' => 1, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
    for ($i = 0; $i < 30; $i++) {
        $db->insert('comments', ['post_id' => $postId, 'author_name' => 'Spam ' . $i, 'author_email' => 's@example.test', 'content' => 'spam', 'status' => 'spam', 'ip_hash' => str_repeat('a', 64), 'created_at' => gmdate('Y-m-d H:i:s')]);
    }
    $spamList = $web->handle(Request::create(HttpMethod::GET, "{$adminPath}/comments", query: ['status' => 'spam'], cookies: ['hb_session' => $sid], server: $srv));
    $assert(
        'comment_filter_kept_in_pagination',
        $spamList->statusCode === 200 && str_contains($spamList->body, 'status=spam&amp;page=2'),
        'status=' . $spamList->statusCode,
    );
} finally {
    Event::clear();
    $rmDir($siteDir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'core/route_handlers',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
