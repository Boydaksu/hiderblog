<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * Composite performance indexes for frontend archives, author/series views,
 * sitemaps, comments, media picker lists, and analytics rollups.
 */
return static function (Database $db, Migrator $m): void {
    $indexes = [
        ['posts', 'posts_idx_status_type_lang_pub', 'CREATE INDEX posts_idx_status_type_lang_pub ON posts (status, type, lang, published_at)'],
        ['posts', 'posts_idx_featured', 'CREATE INDEX posts_idx_featured ON posts (status, type, lang, is_featured, published_at)'],
        ['posts', 'posts_idx_author_pub', 'CREATE INDEX posts_idx_author_pub ON posts (author_id, status, type, lang, published_at)'],
        ['posts', 'posts_idx_series', 'CREATE INDEX posts_idx_series ON posts (series_id, status, series_order)'],
        ['posts', 'posts_idx_status_updated', 'CREATE INDEX posts_idx_status_updated ON posts (status, updated_at)'],
        ['post_taxonomies', 'post_taxonomies_idx_taxonomy', 'CREATE INDEX post_taxonomies_idx_taxonomy ON post_taxonomies (taxonomy_id, post_id)'],
        ['comments', 'comments_idx_post_status_created', 'CREATE INDEX comments_idx_post_status_created ON comments (post_id, status, created_at)'],
        ['analytics_daily', 'analytics_idx_date_post', 'CREATE INDEX analytics_idx_date_post ON analytics_daily (stat_date, post_id)'],
        ['analytics_daily', 'analytics_idx_post_date', 'CREATE INDEX analytics_idx_post_date ON analytics_daily (post_id, stat_date)'],
        ['media', 'media_idx_created_at', 'CREATE INDEX media_idx_created_at ON media (created_at)'],
    ];

    foreach ($indexes as [$table, $name, $sql]) {
        if (!$m->indexExists($table, $name)) {
            $db->execute($sql);
        }
    }
};
