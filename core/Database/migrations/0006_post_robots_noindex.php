<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * Per-post "hide from search engines" flag (meta robots noindex + left out of the sitemap).
 */
return static function (Database $db, Migrator $m): void {
    if (!$m->columnExists('posts', 'robots_noindex')) {
        $db->execute('ALTER TABLE posts ADD COLUMN robots_noindex ' . ($m->isSqlite() ? 'INTEGER' : 'TINYINT(1)') . ' NOT NULL DEFAULT 0');
    }
};
