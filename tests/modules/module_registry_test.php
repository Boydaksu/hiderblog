<?php

declare(strict_types=1);

/**
 * Module registry: frozen modules are fully off by default (routes, hooks, admin UI, release ZIP),
 * optional modules are on, and every admin page still renders with the default module set.
 *
 * Usage: php tests/modules/module_registry_test.php  (prints JSON, exit 0 on success)
 */

use Core\Admin\AdminView;
use Core\App;
use Core\Config;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Installer;
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Router;
use Core\Session;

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
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
};

$copyTree = static function (string $src, string $dst) use (&$copyTree): void {
    @mkdir($dst, 0775, true);
    foreach (new DirectoryIterator($src) as $item) {
        if ($item->isDot()) {
            continue;
        }
        $item->isDir()
            ? $copyTree($item->getPathname(), $dst . '/' . $item->getFilename())
            : @copy($item->getPathname(), $dst . '/' . $item->getFilename());
    }
};

$frozen = ['ai', 'api', 'webhooks', 'updater', 'plugins', 'paywall', 's3', 'og_image', 'speculation', 'decay'];
$optional = ['ads', 'affiliate', 'newsletter', 'wp_import', 'analytics', 'contact', 'reactions', 'code_embeds'];

// ---------------------------------------------------------------------------
// 1. Registry unit behaviour
// ---------------------------------------------------------------------------
$defaults = new ModuleRegistry(new Config($repoRoot, [], true));
$assert('frozen_modules_off_by_default', array_filter($frozen, static fn(string $m): bool => $defaults->enabled($m)) === []);
$assert('optional_modules_on_by_default', array_filter($optional, static fn(string $m): bool => !$defaults->enabled($m)) === []);

$overridden = new ModuleRegistry(new Config($repoRoot, ['modules' => ['ai' => true, 'ads' => false, 'decay' => '1']], true));
$assert(
    'config_overrides_apply',
    $overridden->enabled('ai') && !$overridden->enabled('ads') && $overridden->enabled('decay') && !$overridden->enabled('webhooks'),
);

$unknownThrows = false;
try {
    $defaults->enabled('no_such_module');
} catch (InvalidArgumentException) {
    $unknownThrows = true;
}
$assert('unknown_module_id_throws', $unknownThrows);

$assert(
    'admin_path_prefix_boundaries',
    $defaults->adminPathEnabled('/') === true
        && $defaults->adminPathEnabled('/posts') === true
        && $defaults->adminPathEnabled('/ai') === false
        && $defaults->adminPathEnabled('/ai/settings') === false
        && $defaults->adminPathEnabled('/aimless') === true
        && $defaults->adminPathEnabled('/seo') === true
        && $defaults->adminPathEnabled('/seo/og-settings') === false
        && $defaults->adminPathEnabled('/media') === true
        && $defaults->adminPathEnabled('/media/storage/settings') === false
        && $defaults->adminPathEnabled('/ads') === true,
);

$all = $defaults->all();
$assert('all_lists_every_module', count($all) === count($frozen) + count($optional));

// ---------------------------------------------------------------------------
// 2. Release ZIP never ships release_excluded modules
// ---------------------------------------------------------------------------
$zipPath = $repoRoot . '/dist/hiderblog-release-clean.zip';
if (is_file($zipPath)) {
    $zip = new ZipArchive();
    $leaked = [];
    if ($zip->open($zipPath) === true) {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('#^(modules/(ai_assistant|webhooks)/|core/Api/|core/Controllers/Api/|core/Updater(\.php|/)|plugins/example-plugin/|core/Controllers/Admin/(Ai|Api|Webhook|Updater)AdminController\.php)#', $name)) {
                $leaked[] = $name;
            }
        }
        $zip->close();
    }
    $assert('release_zip_excludes_frozen_module_code', $leaked === [], implode(', ', array_slice($leaked, 0, 5)));
}

// ---------------------------------------------------------------------------
// 3. Installed site: routes, admin pages, menu and public surface
// ---------------------------------------------------------------------------
$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_modules_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);

try {
    $siteDir = $tmpRoot . '/site';
    foreach (['core/Database', 'modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    $copyTree($repoRoot . '/themes', $siteDir . '/themes');

    $installRes = (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Modules Test Site',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-mod',
        'admin_username' => 'modadmin',
        'admin_email' => 'admin@example.com',
        'admin_display_name' => 'Mod Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('site_installed', ($installRes['ok'] ?? false) === true);

    $cfgRaw = (array) require $siteDir . '/config.php';

    // 3a. Route table with default modules vs. everything switched on
    $routesFor = static function (array $cfg) use ($siteDir): Router {
        $app = new App($siteDir, new Config($siteDir, $cfg, true), registerErrorHandlers: false);
        $app->boot();

        return $app->make(Router::class);
    };

    Core\Event::clear();
    $defaultRouter = $routesFor($cfgRaw);
    $frozenRouteNames = ['admin.ai.index', 'admin.api.index', 'admin.webhooks.index', 'admin.updates.index', 'admin.plugins.index', 'admin.paywall.index', 'admin.decay.index', 'admin.media.storage.settings', 'admin.seo.og.settings', 'admin.seo.speculation.settings', 'paywall.unlock', 'seo.og_image'];
    $present = array_values(array_filter($frozenRouteNames, static fn(string $n): bool => $defaultRouter->hasNamedRoute($n)));
    $assert('frozen_routes_absent_by_default', $present === [], implode(', ', $present));

    $optionalRouteNames = ['admin.ads.index', 'admin.affiliate.index', 'admin.newsletter.index', 'admin.import.index', 'admin.analytics.index', 'admin.contact.index', 'contact.submit', 'reactions.react', 'newsletter.subscribe', 'affiliate.go', 'analytics.beacon', 'admin.posts.index', 'admin.seo.index', 'admin.media.index'];
    $missing = array_values(array_filter($optionalRouteNames, static fn(string $n): bool => !$defaultRouter->hasNamedRoute($n)));
    $assert('optional_and_core_routes_present_by_default', $missing === [], implode(', ', $missing));

    Core\Event::clear();
    $allOnCfg = $cfgRaw;
    $allOnCfg['modules'] = require dirname(__DIR__) . '/fixtures/modules_all_on.php';
    $allOnRouter = $routesFor($allOnCfg);
    $stillMissing = array_values(array_filter($frozenRouteNames, static fn(string $n): bool => !$allOnRouter->hasNamedRoute($n)));
    $assert('frozen_routes_return_when_enabled', $stillMissing === [], implode(', ', $stillMissing));

    // 3b. Logged-in admin walk with default modules
    Core\Event::clear();
    $app = new App($siteDir, new Config($siteDir, $cfgRaw, true), registerErrorHandlers: false);
    $cookieName = $app->config->string('session.name', 'hb_session');
    $app->handle(new Request(HttpMethod::GET, '/yonetim-mod/login'));
    $session = $app->make(Session::class);
    $sessId = (string) ($session->id ?? '');
    $loginRes = $app->handle(new Request(
        HttpMethod::POST,
        '/yonetim-mod/login',
        post: ['_csrf' => $session->csrfToken, 'identifier' => 'modadmin', 'password' => 'StrongPassphrase!2026'],
        cookies: [$cookieName => $sessId],
    ));
    foreach ($loginRes->cookies as $ck) {
        if ($ck->name === $cookieName && $ck->value !== '') {
            $sessId = $ck->value;
        }
    }
    if ($app->make(Session::class)->id !== null) {
        $sessId = (string) $app->make(Session::class)->id;
    }
    $assert('admin_login', in_array($loginRes->statusCode, [200, 302, 303], true), 'status=' . $loginRes->statusCode);

    /** @var Database $db */
    $db = $app->make(Database::class);
    $postId = (int) ($db->table('posts')->select('id')->limit(1)->value('id') ?? 0);
    if ($postId === 0) {
        $now = gmdate('Y-m-d H:i:s');
        $db->table('posts')->insert([
            'author_id' => 1, 'title' => 'Modül Testi', 'slug' => 'modul-testi', 'excerpt' => 'x',
            'content' => 'Merhaba', 'content_format' => 'markdown', 'lang' => 'tr', 'type' => 'post',
            'status' => 'published', 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $postId = (int) $db->lastInsertId();
    }

    $get = static function (string $path) use ($app, $cookieName, &$sessId): Core\Response {
        return $app->handle(new Request(HttpMethod::GET, $path, cookies: [$cookieName => $sessId]));
    };

    $pages = ['', '/posts', '/posts/create', '/posts/' . $postId . '/edit', '/pages', '/taxonomies', '/series', '/media', '/media/orphans', '/seo', '/security', '/analytics', '/comments', '/contact', '/themes', '/import', '/backups', '/database', '/ads', '/affiliate', '/newsletter', '/cron', '/maintenance', '/audit-logs', '/logs'];
    $bad = [];
    foreach ($pages as $p) {
        $res = $get('/yonetim-mod' . $p);
        if ($res->statusCode !== 200) {
            $bad[] = ($p === '' ? '/' : $p) . '=' . $res->statusCode;
        }
    }
    $assert('all_core_and_optional_admin_pages_render_200', $bad === [], implode(', ', $bad));

    $frozenPages = ['/ai', '/api-tokens', '/webhooks', '/updates', '/plugins', '/paywall', '/content-decay'];
    $notHidden = [];
    foreach ($frozenPages as $p) {
        $res = $get('/yonetim-mod' . $p);
        if ($res->statusCode !== 404) {
            $notHidden[] = $p . '=' . $res->statusCode;
        }
    }
    $assert('frozen_admin_pages_404', $notHidden === [], implode(', ', $notHidden));

    $dash = $get('/yonetim-mod');
    $leakedLinks = array_values(array_filter($frozenPages, static fn(string $p): bool => str_contains($dash->body, 'href="/yonetim-mod' . $p . '"')));
    $assert('admin_menu_hides_frozen_modules', $leakedLinks === [], implode(', ', $leakedLinks));
    $assert('admin_menu_keeps_optional_modules', str_contains($dash->body, 'href="/yonetim-mod/ads"') && str_contains($dash->body, 'href="/yonetim-mod/newsletter"'));

    $editor = $get('/yonetim-mod/posts/' . $postId . '/edit');
    $assert(
        'editor_hides_ai_and_paywall_controls',
        !str_contains($editor->body, 'ai-assistant-widget')
            && !str_contains($editor->body, 'data-md-action="paywall"')
            && !str_contains($editor->body, 'name="lock_type"'),
    );

    $palette = $get('/yonetim-mod/command-palette/items');
    $paletteJson = json_decode($palette->body, true);
    $paletteHrefs = array_map(static fn(array $c): string => (string) ($c['href'] ?? ''), (array) ($paletteJson['commands'] ?? []));
    $paletteLeaks = array_values(array_filter($paletteHrefs, static function (string $h) use ($frozenPages): bool {
        foreach ($frozenPages as $p) {
            if ($h === '/yonetim-mod' . $p || str_starts_with($h, '/yonetim-mod' . $p . '/')) {
                return true;
            }
        }

        return false;
    }));
    $assert('command_palette_hides_frozen_modules', $palette->statusCode === 200 && $paletteLeaks === [], implode(', ', $paletteLeaks));

    $media = $get('/yonetim-mod/media');
    $assert('media_page_hides_s3_panel', !str_contains($media->body, '/media/storage/settings'));

    // 3c. Public surface
    $front = $app->handle(new Request(HttpMethod::GET, '/'));
    $assert('home_renders', $front->statusCode === 200, 'status=' . $front->statusCode);
    $assert('no_speculation_rules_injected', !str_contains($front->body, 'speculationrules'));
    $api = $app->handle(new Request(HttpMethod::GET, '/api/v1/health'));
    $assert('api_v1_absent', $api->statusCode === 404, 'status=' . $api->statusCode);
    $unlock = $app->handle(new Request(HttpMethod::POST, '/_hb/unlock'));
    $assert('paywall_unlock_absent', $unlock->statusCode === 404, 'status=' . $unlock->statusCode);
    // 3b'. With every module switched on, the frozen modules' admin pages still render
    Core\Event::clear();
    $onApp = new App($siteDir, new Config($siteDir, $allOnCfg, true), registerErrorHandlers: false);
    $onApp->handle(new Request(HttpMethod::GET, '/yonetim-mod/login'));
    $onSess = $onApp->make(Session::class);
    $onSid = (string) ($onSess->id ?? '');
    $onLogin = $onApp->handle(new Request(HttpMethod::POST, '/yonetim-mod/login', post: ['_csrf' => $onSess->csrfToken, 'identifier' => 'modadmin', 'password' => 'StrongPassphrase!2026'], cookies: [$cookieName => $onSid]));
    foreach ($onLogin->cookies as $ck) {
        if ($ck->name === $cookieName && $ck->value !== '') {
            $onSid = $ck->value;
        }
    }
    if ($onApp->make(Session::class)->id !== null) {
        $onSid = (string) $onApp->make(Session::class)->id;
    }
    $broken = [];
    foreach ($frozenPages as $p) {
        $res = $onApp->handle(new Request(HttpMethod::GET, '/yonetim-mod' . $p, cookies: [$cookieName => $onSid]));
        if ($res->statusCode !== 200) {
            $broken[] = $p . '=' . $res->statusCode;
        }
    }
    $assert('frozen_admin_pages_render_when_enabled', $broken === [], implode(', ', $broken));
} finally {
    Core\Event::clear();
    $rmDir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'modules/module_registry',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
