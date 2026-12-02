<?php

declare(strict_types=1);

/**
 * Tepki işaret dosyaları:
 *  - aynı gün aynı tepki ikinci kez sayılmaz
 *  - dünden eski işaretler cron ile silinir, bugünkü/dünkü kalır
 *  - işaret klasörü oluşturulamıyorsa tepki sayılmaz (sınırsız oy yok)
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
use Core\Cron;
use Modules\Reactions\ReactionManager;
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

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_react_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'React',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-react',
        'admin_username' => 'reactadmin',
        'admin_email' => 'react@example.test',
        'admin_display_name' => 'React Admin',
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

    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $postId = $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Tepkili Yazı',
        'slug' => 'tepkili-yazi',
        'excerpt' => 'Özet.',
        'content' => 'Gövde.',
        'content_format' => 'markdown',
    ], 1);

    $now = (int) strtotime('2026-12-02 12:00:00 UTC');
    /** @var ReactionManager $reactions */
    $reactions = $app->make(ReactionManager::class);
    $first = $reactions->record($postId, 'clap', '203.0.113.7', $now);
    $second = $reactions->record($postId, 'clap', '203.0.113.7', $now + 60);
    $assert(
        'same_day_repeat_not_counted',
        $first['ok'] && empty($first['duplicate']) && !empty($second['duplicate']) && $second['counts']['clap'] === 1,
        json_encode([$first['counts'], $second['duplicate'] ?? null]) ?: '',
    );

    $flagDir = $siteDir . '/storage/cache/reactions';
    $hash = str_repeat('a', 64);
    touch($flagDir . '/20261115_' . $hash . '.flag');
    touch($flagDir . '/20261130_' . $hash . '.flag');
    touch($flagDir . '/20261201_' . $hash . '.flag');
    file_put_contents($flagDir . '/notes.txt', 'keep');
    $removed = $reactions->purgeOldFlags($now);
    $left = array_values(array_diff(scandir($flagDir) ?: [], ['.', '..']));
    sort($left);
    $assert(
        'old_flags_purged_recent_kept',
        $removed === 2
            && in_array('20261201_' . $hash . '.flag', $left, true)
            && in_array('notes.txt', $left, true)
            && count(array_filter($left, static fn(string $f): bool => str_starts_with($f, '20261202_'))) === 1
            && count($left) === 3,
        "removed={$removed} left=" . implode(',', $left),
    );

    /** @var Cron $cron */
    $cron = $app->make(Cron::class);
    $names = array_column((array) ($cron->status()['jobs'] ?? []), 'name');
    $assert('cleanup_cron_registered', in_array('cleanup_reaction_flags', $names, true));
    $offNames = array_column((array) ($bootApp(['modules' => ['reactions' => false]])->make(Cron::class)->status()['jobs'] ?? []), 'name');
    $assert('cleanup_cron_absent_when_module_off', !in_array('cleanup_reaction_flags', $offNames, true));

    // Unwritable flag directory: a file sits where the directory should be.
    $blockedCache = $siteDir . '/blocked-cache';
    mkdir($blockedCache, 0775, true);
    file_put_contents($blockedCache . '/reactions', 'not a directory');
    $blockedApp = $bootApp(['paths' => ['cache' => $blockedCache]]);
    /** @var ReactionManager $blockedReactions */
    $blockedReactions = $blockedApp->make(ReactionManager::class);
    $tries = [];
    for ($i = 0; $i < 3; $i++) {
        $tries[] = $blockedReactions->record($postId, 'helpful', '198.51.100.' . $i, $now);
    }
    $assert(
        'no_flag_dir_counts_nothing',
        $reactions->countsForPost($postId)['helpful'] === 0 && !empty($tries[2]['duplicate']),
        'helpful=' . $reactions->countsForPost($postId)['helpful'],
    );
} finally {
    Event::clear();
    $rmDir($siteDir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'modules/reaction_flags',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
