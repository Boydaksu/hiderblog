<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * The original WordPress address of each imported post, for the migration report
 * (old URL → new URL, redirect present or not).
 */
return static function (Database $db, Migrator $m): void {
    if ($db->tableExists('import_items') && !$m->columnExists('import_items', 'source_url')) {
        $db->execute('ALTER TABLE import_items ADD COLUMN source_url ' . ($m->isSqlite() ? 'TEXT' : 'VARCHAR(2048)') . ' NULL');
    }
};
