<?php

declare(strict_types=1);

use Core\Content\SearchEngine;
use Core\Database;
use Core\Database\Migrator;

/**
 * Adds SQLite FTS5 (`posts_fts`) or MySQL FULLTEXT (`ft_posts_search`) search indexing
 * with Turkish character folding. Locked post bodies are never indexed.
 */
return static function (Database $db, Migrator $m): void {
    if ($m->isSqlite()) {
        try {
            $db->execute(
                "CREATE VIRTUAL TABLE IF NOT EXISTS posts_fts USING fts5(
                    post_id UNINDEXED,
                    lang UNINDEXED,
                    type UNINDEXED,
                    title_norm,
                    excerpt_norm,
                    content_norm,
                    tokenize='unicode61'
                )"
            );
            (new SearchEngine($db))->rebuildIndex();
        } catch (Throwable) {
            // SQLite build without FTS5 falls back safely to SearchEngine::searchFallback().
        }
        return;
    }

    try {
        $existing = $db->fetchOne(
            "SELECT INDEX_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND INDEX_NAME = 'ft_posts_search'
             LIMIT 1"
        );
        if ($existing === null) {
            $db->execute('ALTER TABLE posts ADD FULLTEXT KEY ft_posts_search (title, excerpt, content)');
        }
    } catch (Throwable) {
        // Ignore on engines without FULLTEXT support on the posts table.
    }
};
