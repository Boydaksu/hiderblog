<?php

declare(strict_types=1);

/**
 * Admin HTML snapshots for refactors that must not change output (e.g. moving controller HTML
 * into templates). Installs a throwaway site with every module on and some content, signs in,
 * fetches every parameterless (or {id}) admin GET route and stores normalised HTML.
 *
 *   php tools/admin_snapshot.php --out=<dir>                 # take snapshots
 *   php tools/admin_snapshot.php --out=<dir> --compare=<dir> # take and diff against an earlier run
 *
 * Normalisation removes what changes between runs: CSRF tokens, nonces, timestamps, random ids.
 */

use Core\App;
use Core\Config;
use Core\Content\PostRepository;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Response;
use Core\Router;

$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($root);

$opts = getopt('', ['out:', 'compare:']);
$out = rtrim((string) ($opts['out'] ?? ''), '/');
if ($out === '') {
    fwrite(STDERR, "Kullanım: php tools/admin_snapshot.php --out=<klasör> [--compare=<klasör>]\n");
    exit(2);
}
@mkdir($out, 0775, true);

$site = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_snap_' . bin2hex(random_bytes(4));
foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
    @mkdir($site . '/' . $sub, 0775, true);
}

$adminPath = '/yonetim-snap';
(new Installer($site, $site . '/public'))->install([
    'site_name' => 'Snapshot', 'site_url' => 'http://127.0.0.1', 'timezone' => 'UTC', 'locale' => 'tr',
    'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => ltrim($adminPath, '/'),
    'admin_username' => 'snapadmin', 'admin_email' => 'snap@example.test', 'admin_display_name' => 'Snap Admin',
    'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
], selfDestruct: false);

$cfg = (array) require $site . '/config.php';
$cfg['paths']['themes'] = $root . '/themes';
$cfg['paths']['plugins'] = $root . '/plugins';
$cfg['app']['env'] = 'testing';
$cfg['app']['debug'] = true;
$cfg['modules'] = (array) require $root . '/tests/fixtures/modules_all_on.php';

$boot = static function () use ($site, $cfg): App {
    Event::clear();
    $app = new App($site, new Config($site, $cfg, loadedFromFile: true), registerErrorHandlers: false);
    $app->boot();

    return $app;
};

$app = $boot();
/** @var Database $db */
$db = $app->make(Database::class);
(new Migrator($db, $root . '/core/Database/migrations'))->migrate();

// --- content so lists and tables render rows
/** @var PostRepository $posts */
$posts = $app->make(PostRepository::class);
foreach ([['published', 'post'], ['draft', 'post'], ['pending_review', 'post'], ['published', 'page']] as $i => [$status, $type]) {
    $posts->create([
        'type' => $type, 'status' => $status, 'lang' => 'tr', 'title' => "Örnek {$type} {$i}", 'slug' => "ornek-{$type}-{$i}",
        'excerpt' => 'Özet metni.', 'content' => "İlk paragraf.\n\n## Başlık\n\nİkinci paragraf.", 'content_format' => 'markdown',
    ], 1);
}
$now = gmdate('Y-m-d H:i:s');
$db->insert('comments', ['post_id' => 1, 'author_name' => 'Okur', 'author_email' => 'okur@example.test', 'content' => 'Güzel yazı.', 'status' => 'pending', 'ip_hash' => str_repeat('0', 64), 'created_at' => $now]);
$app->make(Modules\Affiliate\AffiliateManager::class)->create('ornek-link', 'https://partner.example.test/urun');
$app->make(Modules\Ads\AdManager::class)->create(['name' => 'Kenar', 'position' => 'sidebar', 'device' => 'all', 'html_code' => '<div>Reklam</div>', 'is_active' => 1]);
$app->make(Modules\Newsletter\NewsletterManager::class)->addSubscriberAdmin('abone@example.test', Modules\Newsletter\SubscriberStatus::ACTIVE);
$contact = $app->make(Modules\Contact\ContactManager::class);
$ts = time() - 30;
$contact->submit(['name' => 'Ayşe', 'email' => 'ayse@example.test', 'subject' => 'Merhaba', 'message' => 'Bir mesaj metni.', '_ts' => $ts, '_sig' => $contact->signTimestamp($ts)], '203.0.113.1');

// --- sign in
$web = $boot();
$srv = ['HTTP_HOST' => '127.0.0.1'];
$cookie = static function (Response $res, string $fallback): string {
    foreach ($res->cookies as $c) {
        if ($c->name === 'hb_session') {
            return $c->value;
        }
    }

    return $fallback;
};
$login = $web->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
$sid = $cookie($login, '');
preg_match('/name="_csrf" value="([^"]+)"/', $login->body, $m);
$sid = $cookie($web->handle(Request::create(HttpMethod::POST, $adminPath . '/login', cookies: ['hb_session' => $sid], post: ['_csrf' => $m[1] ?? '', 'identifier' => 'snapadmin', 'password' => 'StrongPassphrase!2026'], server: $srv)), $sid);

// --- collect admin GET routes
/** @var Router $router */
$router = $web->router();
$paths = [];
foreach ($router->routes as $route) {
    if ($route->method !== HttpMethod::GET || !str_starts_with($route->pattern, $adminPath)) {
        continue;
    }
    $path = preg_replace('/\{[a-zA-Z_]+:\\\\d\+\}/', '1', $route->pattern) ?? '';
    if (str_contains($path, '{') || preg_match('#/(logout|login|download|export[a-z-]*|stream|forgot-password|reset-password)(/|$)#', $path) === 1) {
        continue;
    }
    $paths[$path] = true;
}
ksort($paths);

$normalise = static function (string $html) use ($site): string {
    $html = str_replace($site, '<SITE>', $html);
    $html = preg_replace('/(name="_csrf" value=|data-csrf=|"csrf":|content=)"[A-Za-z0-9+\/=_-]{20,}"/', '$1"<TOKEN>"', $html) ?? $html;
    $html = preg_replace('/nonce="[^"]+"/', 'nonce="<NONCE>"', $html) ?? $html;
    $html = preg_replace('/\b\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:\d{2})?/', '<DATETIME>', $html) ?? $html;
    $html = preg_replace('/\b\d{2}\.\d{2}\.\d{4}( \d{2}:\d{2})?/', '<DATE>', $html) ?? $html;
    $html = preg_replace('/\b[a-f0-9]{16,}\b/', '<HEX>', $html) ?? $html;
    $html = preg_replace('/<path d="M[0-9,hvzM.-]+"/', '<path d="<QR>"', $html) ?? $html;
    $html = preg_replace('/\b[A-Z2-7]{16,}\b/', '<BASE32>', $html) ?? $html;
    $html = preg_replace('/otpauth:\/\/[^"<\s]+/', '<OTPAUTH>', $html) ?? $html;
    $html = preg_replace('/\b\d+(\.\d+)? ?(ms|sn|KB|MB|B)\b/u', '<N$2>', $html) ?? $html;

    return $html;
};

$summary = [];
foreach (array_keys($paths) as $path) {
    $res = $web->handle(Request::create(HttpMethod::GET, $path, cookies: ['hb_session' => $sid], server: $srv));
    $file = trim(str_replace('/', '_', substr($path, strlen($adminPath))), '_') ?: 'dashboard';
    file_put_contents($out . '/' . $file . '.html', "<!-- {$res->statusCode} {$path} -->\n" . $normalise($res->body));
    $summary[] = sprintf('%d %s', $res->statusCode, $path);
}

exec('rm -rf ' . escapeshellarg($site));
echo implode("\n", $summary) . "\n" . count($summary) . " ekran kaydedildi: {$out}\n";

if (isset($opts['compare'])) {
    $prev = rtrim((string) $opts['compare'], '/');
    $diffs = [];
    foreach (glob($out . '/*.html') ?: [] as $f) {
        $other = $prev . '/' . basename($f);
        if (!is_file($other)) {
            $diffs[] = 'YENİ: ' . basename($f);
        } elseif (file_get_contents($other) !== file_get_contents($f)) {
            $diffs[] = 'FARKLI: ' . basename($f);
        }
    }
    foreach (glob($prev . '/*.html') ?: [] as $f) {
        if (!is_file($out . '/' . basename($f))) {
            $diffs[] = 'EKSİK: ' . basename($f);
        }
    }
    echo $diffs === [] ? "Karşılaştırma: tüm ekranlar birebir aynı.\n" : "Karşılaştırma:\n  " . implode("\n  ", $diffs) . "\n";
    exit($diffs === [] ? 0 : 1);
}
