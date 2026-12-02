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

$db->insert('redirects', ['source_path' => '/eski-yazi', 'target_url' => '/tr/yeni-yazi', 'status_code' => 301, 'hits' => 3, 'created_at' => $now]);
$db->insert('redirects', ['source_path' => '/silinen', 'target_url' => null, 'status_code' => 410, 'hits' => 1, 'created_at' => $now]);
$db->insert('error_404_logs', ['path' => '/kayip-sayfa', 'referrer' => 'https://ref.example.test/', 'hits' => 5, 'last_seen_at' => $now]);
$db->insert('media', ['filename' => 'kapak.png', 'path' => 'uploads/2026/01/kapak.png', 'mime_type' => 'image/png', 'file_size' => 2048, 'width' => 800, 'height' => 450, 'alt_text' => 'Kapak', 'created_at' => $now]);
$db->insert('media', ['filename' => 'belge.pdf', 'path' => 'uploads/2026/01/belge.pdf', 'mime_type' => 'application/pdf', 'file_size' => 4096, 'created_at' => $now]);
$db->insert('taxonomies', ['type' => 'category', 'lang' => 'tr', 'slug' => 'php', 'name' => 'PHP', 'description' => 'PHP yazıları']);
$db->insert('taxonomies', ['type' => 'tag', 'lang' => 'tr', 'slug' => 'guvenlik', 'name' => 'Güvenlik']);
$db->insert('series', ['slug' => 'baslangic', 'title' => 'Başlangıç Serisi', 'description' => 'Adım adım.', 'created_at' => $now]);
$db->insert('settings', ['setting_key' => 'seo_broken_links_report', 'autoload' => 0, 'setting_value' => json_encode([
    'scanned_at' => $now, 'posts_scanned' => 3, 'unique_urls_checked' => 2, 'unique_urls_total' => 2, 'broken_count' => 2,
    'items' => [
        ['url' => 'https://kirik.example.test/a', 'status_code' => 404, 'error' => '', 'post_id' => 1, 'post_title' => 'Örnek post 0', 'occurrences' => [1, 2]],
        ['url' => 'https://yok.example.test/', 'status_code' => 0, 'error' => 'DNS çözülemedi', 'post_id' => 2, 'post_title' => 'Örnek post 1'],
    ],
])]);
$db->insert('audit_logs', ['user_id' => null, 'action' => 'seo.test', 'entity_type' => 'post', 'entity_id' => 1, 'details' => '{"a":1}', 'ip_address' => '203.0.113.9', 'correlation_id' => 'cid-123', 'created_at' => $now]);

$jobs = $app->make(Core\Jobs\JobQueue::class);
$jobs->enqueue('snapshot_demo', ['n' => 1]);
$dead = $jobs->enqueue('snapshot_demo', ['n' => 2], maxAttempts: 1);
$db->table('jobs')->where('id', $dead)->update(['status' => 'dead', 'attempts' => 1, 'last_error' => 'Örnek hata']);
$wpReport = ['posts_imported' => 4, 'pages_imported' => 1, 'media_migrated' => 2, 'redirects_created' => 3, 'comments_imported' => 5, 'skipped' => 1, 'links_rewritten' => 2];
foreach ([['queued', null, 40], ['done', null, 100], ['dead', 'XML okunamadı', 10]] as [$wpStatus, $wpError, $wpHandled]) {
    $wpId = $jobs->enqueue('wp_import', ['file' => 'x.xml'], maxAttempts: 1);
    $db->table('jobs')->where('id', $wpId)->update(['status' => $wpStatus, 'last_error' => $wpError, 'progress' => json_encode(['total' => 100, 'handled' => $wpHandled, 'report' => $wpReport])]);
}

$app->make(Core\BackupManager::class)->createBackup(false);

foreach ([0, 1, 2] as $back) {
    $day = gmdate('Y-m-d', time() - $back * 86400);
    $db->insert('analytics_daily', ['post_id' => 1, 'path' => '/tr/ornek-post-0', 'stat_date' => $day, 'views' => 10 + $back, 'unique_visitors' => 4, 'avg_read_seconds' => 42]);
    $db->insert('analytics_daily', ['post_id' => null, 'path' => '/tr/ara', 'stat_date' => $day, 'views' => 3, 'unique_visitors' => 2, 'avg_read_seconds' => 0]);
}
$db->insert('comments', ['post_id' => 1, 'author_name' => 'Onaylı', 'author_email' => 'onay@example.test', 'content' => "Satır bir\nSatır iki", 'status' => 'approved', 'ip_hash' => str_repeat('1', 64), 'created_at' => $now]);

$db->insert('mail_queue', ['to_email' => 'abone@example.test', 'subject' => 'Haftalık özet', 'body' => 'x', 'status' => 'sent', 'attempts' => 1, 'scheduled_at' => $now, 'sent_at' => $now]);
$db->insert('mail_queue', ['to_email' => 'abone@example.test', 'subject' => 'Bekleyen', 'body' => 'x', 'status' => 'pending', 'attempts' => 0, 'scheduled_at' => $now]);

$tokens = $app->make(Core\Api\ApiTokenManager::class);
$tokens->createToken('Mobil uygulama', Core\Api\ApiScope::READ, 1);
$revoked = $tokens->createToken('Eski entegrasyon', Core\Api\ApiScope::WRITE, 1, 30);
$tokens->revokeToken((string) ($revoked['record']['id'] ?? ''));

@mkdir($site . '/public/uploads/2026/01', 0775, true);
file_put_contents($site . '/public/uploads/2026/01/sahipsiz.txt', 'x');

// Edit-screen branches: revision, newer autosave draft, translation sibling, taxonomy, featured image.
$db->insert('post_revisions', ['post_id' => 1, 'author_id' => 1, 'title' => 'Örnek post 0 (eski)', 'content' => 'Eski metin.', 'created_at' => $now]);
$posts->saveAutosave(1, 1, ['title' => 'Taslak başlık', 'content' => 'Taslak metin'], 1);
$db->table('autosaves')->where('post_id', 1)->update(['updated_at' => gmdate('Y-m-d H:i:s', time() + 3600)]);
$enId = $posts->create(['type' => 'post', 'status' => 'draft', 'lang' => 'en', 'title' => 'Sample post', 'slug' => 'sample-post', 'content' => 'Body.', 'content_format' => 'markdown'], 1);
$db->table('posts')->where('id', 1)->update(['translation_group_id' => 1, 'featured_image_id' => 1]);
$db->table('posts')->where('id', $enId)->update(['translation_group_id' => 1]);
$db->insert('post_taxonomies', ['post_id' => 1, 'taxonomy_id' => 1]);
// Distinct timestamps so list ordering is stable between runs.
foreach ($db->table('posts')->select('id')->get() as $row) {
    $stamp = gmdate('Y-m-d H:i:s', time() - 600 * (int) $row['id']);
    $db->table('posts')->where('id', (int) $row['id'])->update(['created_at' => $stamp, 'updated_at' => $stamp]);
}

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
// Query-string variants of list/edit screens (filters, edit mode).
foreach (['/ads?edit=1', '/affiliate?edit=1', '/comments?status=approved', '/posts?status=draft', '/audit-logs?prefix=seo', '/media?type=image', '/newsletter?status=active', '/import?job=3', '/import?job=4', '/import?job=5', '/posts/create?translate_from=1&lang=en'] as $variant) {
    $paths[$adminPath . $variant] = true;
}
ksort($paths);

$normalise = static function (string $html) use ($site): string {
    $html = str_replace($site, '<SITE>', $html);
    $html = preg_replace('/(name="_csrf" value=|data-csrf=|"csrf":|content=)"[A-Za-z0-9+\/=_-]{20,}"/', '$1"<TOKEN>"', $html) ?? $html;
    $html = preg_replace('/nonce="[^"]+"/', 'nonce="<NONCE>"', $html) ?? $html;
    $html = preg_replace('/\b\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:\d{2})?/', '<DATETIME>', $html) ?? $html;
    $html = preg_replace('/\b\d{2}\.\d{2}\.\d{4}( \d{2}:\d{2})?/', '<DATE>', $html) ?? $html;
    $html = preg_replace('/\b[a-f0-9]{16,}\b/', '<HEX>', $html) ?? $html;
    $html = preg_replace('/hiderblog-backup-[A-Za-z0-9_.-]+/', '<BACKUP>', $html) ?? $html;
    $html = preg_replace('#(api-tokens/|hb_live_)[a-f0-9]{6,}#', '$1<ID>', $html) ?? $html;
    $html = preg_replace('/(?<![\d:])\d{2}:\d{2}(:\d{2})?(?![\d:])/', '<TIME>', $html) ?? $html;
    $html = preg_replace('/<path d="M[0-9,hvzM.-]+"/', '<path d="<QR>"', $html) ?? $html;
    $html = preg_replace('/\b[A-Z2-7]{16,}\b/', '<BASE32>', $html) ?? $html;
    $html = preg_replace('/otpauth:\/\/[^"<\s]+/', '<OTPAUTH>', $html) ?? $html;
    $html = preg_replace('/\b\d+(\.\d+)? ?(ms|sn|KB|MB|B)\b/u', '<N$2>', $html) ?? $html;

    // Whitespace between tags and repeated whitespace render the same; templates add newlines
    // that inline string building did not. <pre>/<textarea> content is kept as is.
    $keep = [];
    $html = preg_replace_callback('#<(pre|textarea)\b.*?</\1>#is', static function (array $m) use (&$keep): string {
        $keep[] = $m[0];

        return "\x00" . (count($keep) - 1) . "\x00";
    }, $html) ?? $html;
    $html = preg_replace('/>\s+</', '><', $html) ?? $html;
    $html = preg_replace('/\s+/', ' ', $html) ?? $html;
    $html = preg_replace('/\s*(<\/?(?:div|p|section|article|header|footer|ul|ol|li|table|thead|tbody|tr|td|th|form|select|option|label|h[1-6]|nav|aside|details|summary|dl|dt|dd|fieldset|legend)\b[^>]*>)\s*/i', '$1', $html) ?? $html;
    $html = preg_replace_callback("/\x00(\d+)\x00/", static fn(array $m): string => $keep[(int) $m[1]], $html) ?? $html;

    return str_replace('><', ">\n<", $html);
};

$summary = [];
foreach (array_keys($paths) as $path) {
    $res = $web->handle(Request::create(HttpMethod::GET, $path, cookies: ['hb_session' => $sid], server: $srv));
    $file = trim(str_replace(['/', '?', '=', '&'], '_', substr($path, strlen($adminPath))), '_') ?: 'dashboard';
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
