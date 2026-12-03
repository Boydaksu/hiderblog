<?php

declare(strict_types=1);

/**
 * Admin searches ignore Turkish case and accents: "istanbul" finds "İstanbul", "isik" finds "Işık".
 * SQLite's own LIKE folds only ASCII letters, so Database registers hb_fold().
 */

use Core\Content\PostRepository;
use Core\Content\SearchEngine;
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
    $assert('mariadb_pattern_folds_turkish_i', TurkishFold::containsPattern('İstanbul', false) === '%_stanbul%' && TurkishFold::containsPattern('Işık_50%', false) === '%_ş_k!_50!%%');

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

    // Front search without FTS5 (MariaDB, or SQLite built without it): an old post beyond the
    // newest 500 is still found, and a locked post never matches on its body.
    $db->execute('DROP TABLE IF EXISTS posts_fts');
    $insert = static function (string $slug, string $title, string $content, string $date, int $locked = 0) use ($db): void {
        $db->insert('posts', [
            'author_id' => 1, 'type' => 'post', 'status' => 'published', 'lang' => 'tr',
            'slug' => $slug, 'title' => $title, 'content' => $content, 'content_format' => 'markdown',
            'is_locked' => $locked, 'published_at' => $date, 'created_at' => $date, 'updated_at' => $date,
        ]);
    };
    $insert('eski-yazi', 'Eski günlerden', 'Boğaziçi ve IŞIKLI sokaklar.', '2001-01-01 00:00:00');
    $insert('kilitli', 'Üyelere özel', 'Gizli Boğaziçi notu.', '2002-01-01 00:00:00', 1);
    $db->beginTransaction();
    for ($i = 0; $i < 600; $i++) {
        $insert('dolgu-' . $i, 'Dolgu yazısı ' . $i, 'Sıradan içerik.', sprintf('2020-01-01 %02d:%02d:00', intdiv($i, 60) % 24, $i % 60));
    }
    $db->commit();

    $engine = new SearchEngine($db);
    $assert('fallback_used_without_fts', !$engine->isFtsAvailable());
    $res = $engine->search('bogazici', 'tr');
    $slugs = array_map(static fn(array $r): string => (string) $r['slug'], $res['items']);
    $assert('fallback_finds_post_older_than_500', $slugs === ['eski-yazi'], implode(',', $slugs));
    $res = $engine->search('ışıklı', 'tr');
    $assert('fallback_folds_dotless_i', array_map(static fn(array $r): string => (string) $r['slug'], $res['items']) === ['eski-yazi']);
    $assert('fallback_title_match_still_ranked', $engine->search('dolgu 599', 'tr')['total'] >= 1);

    // QueryBuilder::exists() compiles JOIN clauses before WHERE conditions.
    $tax = new TaxonomyRepository($db);
    $catId = $tax->create(['type' => 'category', 'lang' => 'tr', 'name' => 'Join Test', 'slug' => 'join-test']);
    $firstPostId = (int) $db->fetchColumn('SELECT id FROM posts LIMIT 1');
    $db->insert('post_taxonomies', ['post_id' => $firstPostId, 'taxonomy_id' => $catId]);
    $joinExists = $db->table('posts', 'p')
        ->join('post_taxonomies', 'p.id', '=', 'pt.post_id', 'INNER', 'pt')
        ->where('pt.taxonomy_id', $catId)
        ->exists();
    $assert('query_builder_exists_includes_joins', $joinExists);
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
