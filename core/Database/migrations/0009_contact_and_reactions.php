<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * Creates tables for the built-in Contact Inbox (`contact_messages`) and
 * cookieless post reactions (`post_reactions`).
 */
return static function (Database $db, Migrator $m): void {
    if ($m->isSqlite()) {
        $db->execute(
            "CREATE TABLE IF NOT EXISTS contact_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL,
                subject TEXT NOT NULL DEFAULT '',
                message TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'new',
                ip_hash TEXT NOT NULL DEFAULT '',
                user_agent TEXT NOT NULL DEFAULT '',
                page_url TEXT NOT NULL DEFAULT '',
                lang TEXT NOT NULL DEFAULT 'tr',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )"
        );
        $db->execute(
            'CREATE INDEX IF NOT EXISTS idx_contact_status_created ON contact_messages (status, created_at)'
        );

        $db->execute(
            'CREATE TABLE IF NOT EXISTS post_reactions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                post_id INTEGER NOT NULL,
                reaction TEXT NOT NULL,
                count INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL
            )'
        );
        $db->execute(
            'CREATE UNIQUE INDEX IF NOT EXISTS uniq_post_reaction ON post_reactions (post_id, reaction)'
        );

        return;
    }

    $db->execute(
        "CREATE TABLE IF NOT EXISTS contact_messages (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            email VARCHAR(190) NOT NULL,
            subject VARCHAR(200) NOT NULL DEFAULT '',
            message TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'new',
            ip_hash VARCHAR(64) NOT NULL DEFAULT '',
            user_agent VARCHAR(255) NOT NULL DEFAULT '',
            page_url VARCHAR(500) NOT NULL DEFAULT '',
            lang VARCHAR(10) NOT NULL DEFAULT 'tr',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            KEY idx_contact_status_created (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $db->execute(
        'CREATE TABLE IF NOT EXISTS post_reactions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            post_id BIGINT UNSIGNED NOT NULL,
            reaction VARCHAR(32) NOT NULL,
            count INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL,
            UNIQUE KEY uniq_post_reaction (post_id, reaction)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
