<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * Full revision snapshots, optimistic locking for posts, and server-side autosaves.
 * Each step checks first, so it is safe on databases that already have part of it.
 */
return static function (Database $db, Migrator $m): void {
    $sqlite = $m->isSqlite();

    if (!$m->columnExists('posts', 'lock_version')) {
        $db->execute($sqlite
            ? 'ALTER TABLE posts ADD COLUMN lock_version INTEGER NOT NULL DEFAULT 0'
            : 'ALTER TABLE posts ADD COLUMN lock_version INT UNSIGNED NOT NULL DEFAULT 0');
    }

    $revisionColumns = [
        'excerpt' => 'TEXT NULL',
        'content_format' => 'VARCHAR(16) NULL',
        'seo_title' => 'VARCHAR(255) NULL',
        'seo_description' => 'TEXT NULL',
        'featured_image_id' => $sqlite ? 'INTEGER NULL' : 'BIGINT UNSIGNED NULL',
        'reason' => 'VARCHAR(32) NULL',
    ];
    foreach ($revisionColumns as $column => $type) {
        if (!$m->columnExists('post_revisions', $column)) {
            $db->execute('ALTER TABLE post_revisions ADD COLUMN ' . $column . ' ' . $type);
        }
    }

    if ($sqlite) {
        $db->execute('CREATE TABLE IF NOT EXISTS autosaves (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            base_version INTEGER NOT NULL DEFAULT 0,
            payload TEXT NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE (post_id, user_id),
            CONSTRAINT fk_autosave_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
        )');

        return;
    }

    $db->execute('CREATE TABLE IF NOT EXISTS autosaves (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        post_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        base_version INT UNSIGNED NOT NULL DEFAULT 0,
        payload LONGTEXT NOT NULL,
        updated_at DATETIME NOT NULL,
        UNIQUE KEY autosaves_post_user (post_id, user_id),
        CONSTRAINT fk_autosave_post FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
};
