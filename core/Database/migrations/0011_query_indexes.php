<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * Indexes for the queries every visitor runs:
 *  - home/archive lists filter posts by language, type and status and sort by published_at;
 *  - category/tag archives look up post_taxonomies by taxonomy_id (its primary key starts with
 *    post_id, so SQLite scanned the whole table; MySQL already has one through the foreign key);
 *  - author pages filter posts by author_id (same story).
 */
return static function (Database $db, Migrator $m): void {
    if (!$m->indexExists('posts', 'posts_idx_listing')) {
        $db->execute('CREATE INDEX posts_idx_listing ON posts (lang, type, status, published_at)');
    }

    if ($m->isSqlite()) {
        if (!$m->indexExists('post_taxonomies', 'post_taxonomies_idx_taxonomy')) {
            $db->execute('CREATE INDEX post_taxonomies_idx_taxonomy ON post_taxonomies (taxonomy_id, post_id)');
        }
        if (!$m->indexExists('posts', 'posts_idx_author')) {
            $db->execute('CREATE INDEX posts_idx_author ON posts (author_id)');
        }
    }
};
