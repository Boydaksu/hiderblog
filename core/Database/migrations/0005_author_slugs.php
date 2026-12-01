<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;
use Core\Support\Slugger;

/**
 * Public author URLs (/{lang}/author/{slug}) use a separate slug so login usernames are not exposed.
 * Existing users get a slug from their display name (deduplicated).
 */
return static function (Database $db, Migrator $m): void {
    if (!$m->columnExists('users', 'author_slug')) {
        $db->execute('ALTER TABLE users ADD COLUMN author_slug VARCHAR(190) NULL');
    }
    if (!$m->indexExists('users', 'users_author_slug_unique')) {
        $db->execute('CREATE UNIQUE INDEX users_author_slug_unique ON users (author_slug)');
    }

    $taken = [];
    foreach ($db->fetchAll('SELECT id, display_name, author_slug FROM users ORDER BY id') as $u) {
        if ($u['author_slug'] !== null && $u['author_slug'] !== '') {
            $taken[(string) $u['author_slug']] = true;
        }
    }
    foreach ($db->fetchAll('SELECT id, display_name FROM users WHERE author_slug IS NULL OR author_slug = \'\' ORDER BY id') as $u) {
        $base = Slugger::slugify((string) $u['display_name'], 'yazar', 150);
        $slug = $base;
        $n = 2;
        while (isset($taken[$slug])) {
            $slug = $base . '-' . $n++;
        }
        $taken[$slug] = true;
        $db->execute('UPDATE users SET author_slug = ? WHERE id = ?', [$slug, (int) $u['id']]);
    }
};
