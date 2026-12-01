<?php

declare(strict_types=1);

/**
 * Synthetic Zero-PII Database Fixture Seeder (ST95 R00.01).
 *
 * Populates an isolated SQLite test database from core/Database/schema.sql and
 * tests/fixtures/synthetic_dataset.json. Refuses to write to production storage/database.sqlite.
 *
 * Usage:
 *   php tests/fixtures/synthetic_seed.php --out=<sqlite_path> [--json]
 */

$root = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $root . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($root);

use Core\Database;

if (!function_exists('hb_canonicalize_path')) {
    /**
     * Resolves relative paths against cwd and normalizes ., .., and duplicate slashes.
     */
    function hb_canonicalize_path(string $path): string
    {
        $norm = str_replace('\\', '/', trim($path));
        $isAbs = str_starts_with($norm, '/') || preg_match('/^[A-Za-z]:\//', $norm) === 1;
        if (!$isAbs) {
            $cwd = str_replace('\\', '/', (string) (getcwd() ?: '.'));
            $norm = rtrim($cwd, '/') . '/' . $norm;
        }

        $drive = '';
        if (preg_match('/^([A-Za-z]:)(\/.*)$/', $norm, $m) === 1) {
            $drive = $m[1];
            $norm = $m[2];
        }

        $parts = [];
        foreach (explode('/', $norm) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }

        $resolved = $drive . '/' . implode('/', $parts);
        $parent = dirname($resolved);
        $realParent = @realpath($parent);
        if (is_string($realParent) && $realParent !== '') {
            $resolved = rtrim(str_replace('\\', '/', $realParent), '/') . '/' . basename($resolved);
        }

        return $resolved;
    }
}

if (!function_exists('hb_seed_synthetic_sqlite')) {
    /**
     * @return array{ok: bool, db_path: string, counts: array<string, int>, integrity_check: string, fk_violations: int}
     */
    function hb_seed_synthetic_sqlite(string $rootPath, string $targetSqlitePath): array
    {
        $realRoot = @realpath($rootPath);
        $normRoot = rtrim(str_replace('\\', '/', is_string($realRoot) ? $realRoot : $rootPath), '/');
        $normTarget = hb_canonicalize_path($targetSqlitePath);
        $storagePrefix = strtolower($normRoot . '/storage/');
        $prodDb = strtolower($normRoot . '/storage/database.sqlite');

        if (strtolower($normTarget) === $prodDb || str_starts_with(strtolower($normTarget), $storagePrefix)) {
            throw new RuntimeException('Refusing to seed synthetic fixtures inside production storage directory.');
        }

        if (is_file($normTarget)) {
            @unlink($normTarget);
        }

        $schemaSql = (string) file_get_contents($normRoot . '/core/Database/schema.sql');
        $dataset = json_decode((string) file_get_contents($normRoot . '/tests/fixtures/synthetic_dataset.json'), true);
        if (!is_array($dataset)) {
            throw new RuntimeException('Invalid synthetic_dataset.json');
        }

        $db = new Database([
            'driver' => 'sqlite',
            'sqlite_path' => $normTarget,
            'sqlite' => [
                'journal_mode' => 'WAL',
                'foreign_keys' => true,
            ],
        ]);
        $pdo = $db->connect();

        foreach (Database::splitSqlStatements($schemaSql) as $stmt) {
            foreach (Database::translateMysqlDdlToSqlite($stmt) as $sqliteStmt) {
                $pdo->exec($sqliteStmt);
            }
        }

        $testPasswordHash = password_hash('Synthetic-Test-Pass-Not-For-Prod!', PASSWORD_BCRYPT);
        $userIds = [];

        $db->beginTransaction();
        try {
            foreach ($dataset['users'] ?? [] as $u) {
                $db->execute(
                    'INSERT INTO users (username, email, password_hash, display_name, role, bio) VALUES (?, ?, ?, ?, ?, ?)',
                    [$u['username'], $u['email'], $testPasswordHash, $u['display_name'], $u['role'], $u['bio']],
                );
                $userIds[(string) $u['username']] = (int) $pdo->lastInsertId();
            }

            $taxIds = [];
            foreach ($dataset['taxonomies'] ?? [] as $t) {
                $db->execute(
                    'INSERT INTO taxonomies (type, lang, slug, name, description) VALUES (?, ?, ?, ?, ?)',
                    [$t['type'], $t['lang'], $t['slug'], $t['name'], $t['description']],
                );
                $taxIds[(string) $t['slug']] = (int) $pdo->lastInsertId();
            }

            $postIds = [];
            foreach ($dataset['posts'] ?? [] as $p) {
                $authorId = $userIds[(string) $p['author_username']] ?? 1;
                $db->execute(
                    'INSERT INTO posts (author_id, type, status, lang, translation_group_id, slug, title, excerpt, content, content_format, seo_title, seo_description, tldr_summary, published_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $authorId,
                        $p['type'],
                        $p['status'],
                        $p['lang'],
                        $p['translation_group_id'],
                        $p['slug'],
                        $p['title'],
                        $p['excerpt'],
                        $p['content'],
                        $p['content_format'],
                        $p['seo_title'],
                        $p['seo_description'],
                        $p['tldr_summary'],
                        $p['published_at'],
                    ],
                );
                $pid = (int) $pdo->lastInsertId();
                $postIds[(string) $p['slug']] = $pid;
                if ($p['lang'] === 'tr' && isset($taxIds['yazilim-mimarisi'])) {
                    $db->execute('INSERT INTO post_taxonomies (post_id, taxonomy_id) VALUES (?, ?)', [$pid, $taxIds['yazilim-mimarisi']]);
                } elseif ($p['lang'] === 'en' && isset($taxIds['architecture'])) {
                    $db->execute('INSERT INTO post_taxonomies (post_id, taxonomy_id) VALUES (?, ?)', [$pid, $taxIds['architecture']]);
                }
            }

            foreach ($dataset['comments'] ?? [] as $c) {
                $pid = $postIds[(string) $c['post_slug']] ?? null;
                if ($pid !== null) {
                    $db->execute(
                        'INSERT INTO comments (post_id, author_name, author_email, content, status, ip_hash) VALUES (?, ?, ?, ?, ?, ?)',
                        [$pid, $c['author_name'], $c['author_email'], $c['content'], $c['status'], $c['ip_hash']],
                    );
                }
            }

            foreach ($dataset['settings'] ?? [] as $k => $v) {
                $db->execute(
                    'INSERT INTO settings (setting_key, setting_value, autoload) VALUES (?, ?, 1)',
                    [(string) $k, (string) $v],
                );
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $integrity = (string) $db->fetchColumn('PRAGMA integrity_check');
        $fkRows = $db->fetchAll('PRAGMA foreign_key_check');

        $counts = [
            'users' => (int) $db->fetchColumn('SELECT COUNT(*) FROM users'),
            'taxonomies' => (int) $db->fetchColumn('SELECT COUNT(*) FROM taxonomies'),
            'posts' => (int) $db->fetchColumn('SELECT COUNT(*) FROM posts'),
            'post_taxonomies' => (int) $db->fetchColumn('SELECT COUNT(*) FROM post_taxonomies'),
            'comments' => (int) $db->fetchColumn('SELECT COUNT(*) FROM comments'),
            'settings' => (int) $db->fetchColumn('SELECT COUNT(*) FROM settings'),
        ];

        $db->disconnect();

        return [
            'ok' => $integrity === 'ok' && $fkRows === [],
            'db_path' => $normTarget,
            'counts' => $counts,
            'integrity_check' => $integrity,
            'fk_violations' => count($fkRows),
        ];
    }
}

if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $outDb = sys_get_temp_dir() . '/hb_synthetic_fixture_' . bin2hex(random_bytes(4)) . '.sqlite';
    $asJson = false;
    foreach (array_slice($argv ?? [], 1) as $arg) {
        if (str_starts_with($arg, '--out=')) {
            $outDb = substr($arg, 6);
        } elseif ($arg === '--json') {
            $asJson = true;
        }
    }

    $res = hb_seed_synthetic_sqlite($root, $outDb);
    if ($asJson) {
        echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        echo sprintf("[SYNTHETIC_SEED] ok=%s integrity=%s fk=%d posts=%d\n", $res['ok'] ? 'true' : 'false', $res['integrity_check'], $res['fk_violations'], $res['counts']['posts']);
    }
    exit($res['ok'] ? 0 : 1);
}
