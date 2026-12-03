<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * "Editörün seçimi": posts the editor pins to the home page's side column.
 */
return static function (Database $db, Migrator $m): void {
    if (!$m->columnExists('posts', 'is_featured')) {
        $db->execute('ALTER TABLE posts ADD COLUMN is_featured ' . ($m->isSqlite() ? 'INTEGER' : 'TINYINT(1)') . ' NOT NULL DEFAULT 0');
    }
};
