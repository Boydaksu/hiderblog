<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * Adds internal `editorial_note` column on `posts` for author/editor collaboration and
 * widens `affiliate_links.target_url` on MySQL to match the 2000-character limit.
 */
return static function (Database $db, Migrator $m): void {
    if (!$m->columnExists('posts', 'editorial_note')) {
        $db->execute('ALTER TABLE posts ADD COLUMN editorial_note TEXT NULL');
    }

    if (!$m->isSqlite() && $m->tableExists('affiliate_links') && $m->columnExists('affiliate_links', 'target_url')) {
        $db->execute('ALTER TABLE affiliate_links MODIFY COLUMN target_url VARCHAR(2048) NOT NULL');
    }
};
