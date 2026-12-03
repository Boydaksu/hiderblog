<?php

declare(strict_types=1);

/**
 * Admin searches ignore Turkish case and accents: "istanbul" finds "İstanbul", "isik" finds "Işık".
 * SQLite's own LIKE folds only ASCII letters, so Database registers hb_fold().
 */

use Core\Content\PostRepository;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\Database\Migrator;
use Core\Support\TurkishFold;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$path = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_trsearch_' . bin2hex(random_bytes(5)) . '.sqlite';

try {
    $assert('fold_basic', TurkishFold::fold('İSTANBUL Işık ŞEHİR çöğü') === 'istanbul isik sehir cogu');
    $assert('pattern_escapes_wildcards', TurkishFold::containsPattern('%5_!') === '%!%5!_!!%');

    $db = new Database(['driver' => 'sqlite', 'sqlite_path' => $path]);
    (new Migrator($db, $repoRoot . '/core/Database/migrations'))->migrate();

    $now = gmdate('Y-m-d H:i:s');
    $db->insert('users', ['username' => 'yazar', 'display_name' => 'Yazar', 'email' => 'yazar@example.test', 'password_hash' => 'x', 'role' => 'admin', 'created_at' => $now]);
    $titles = ['İstanbul Şehir Rehberi', 'Işık ve Gölge', 'Ankara notları', 'Yüzde %50 indirim'];
    foreach ($titles as $i => $title) {
        $db->insert('posts', [
            'author_id' => 1, 'type' => 'post', 'status' => 'draft', 'lang' => 'tr',
            'slug' => 'yazi-' . $i, 'title' => $title, 'content' => '', 'content_format' => 'markdown',
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $titlesFor = static function (string $term) use ($db): array {
        $rows = $db->table('posts')->select('title')->whereContainsAny(['title', 'slug'], $term)->orderBy('id')->get();

        return array_map(static fn(array $r): string => (string) $r['title'], $rows);
    };

    foreach (['istanbul', 'İSTANBUL', 'ISTANBUL', 'şehir', 'SEHIR'] as $term) {
        $assert('finds_istanbul_with_' . $term, $titlesFor($term) === ['İstanbul Şehir Rehberi']);
    }
    $assert('dotless_i_and_accents', $titlesFor('isik') === ['Işık ve Gölge'] && $titlesFor('IŞIK') === ['Işık ve Gölge'] && $titlesFor('golge') === ['Işık ve Gölge']);
    $assert('percent_is_literal', $titlesFor('%50') === ['Yüzde %50 indirim'] && $titlesFor('%') === ['Yüzde %50 indirim']);
    $assert('underscore_is_literal', $titlesFor('_') === []);
    $assert('slug_column_also_searched', count($titlesFor('yazi-')) === 4);

    // AND with other conditions keeps the OR group intact.
    $db->execute("UPDATE posts SET status = 'published' WHERE title = 'Ankara notları'");
    $published = $db->table('posts')->where('status', 'published')->whereContainsAny(['title', 'slug'], 'yazi')->count();
    $assert('or_group_respects_other_filters', $published === 1, (string) $published);

    $repo = new PostRepository($db, new TaxonomyRepository($db));
    $list = $repo->list(['type' => 'post', 'search' => 'istanbul']);
    $assert('admin_post_list_search', $list['total'] === 1, (string) $list['total']);
} catch (Throwable $e) {
    $assert('no_exception', false, $e::class . ': ' . $e->getMessage());
} finally {
    foreach ([$path, $path . '-wal', $path . '-shm'] as $f) {
        @unlink($f);
    }
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'database/turkish_search',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
