<?php

declare(strict_types=1);

use Core\Database;
use Core\Database\Migrator;

/**
 * Brings databases created before the migration ledger up to the baseline shape.
 * Fresh installs already have all of this, so every step checks before it changes anything.
 *
 *  - audit_logs.correlation_id + idx_audit_correlation (cross-request audit tracing)
 *  - MySQL: posts.status accepts 'pending_review'; users.totp_secret holds encrypted secrets (512)
 *    (SQLite stores both as untyped TEXT already.)
 */
return static function (Database $db, Migrator $m): void {
    if (!$m->columnExists('audit_logs', 'correlation_id')) {
        $db->execute('ALTER TABLE audit_logs ADD COLUMN correlation_id VARCHAR(64) NULL');
    }

    if ($m->isSqlite()) {
        if (!$m->indexExists('audit_logs', 'audit_logs_idx_audit_correlation')) {
            $db->execute('CREATE INDEX IF NOT EXISTS "audit_logs_idx_audit_correlation" ON "audit_logs" (correlation_id)');
        }

        return;
    }

    if (!$m->indexExists('audit_logs', 'idx_audit_correlation')) {
        $db->execute('CREATE INDEX idx_audit_correlation ON audit_logs (correlation_id)');
    }

    $db->execute(
        "ALTER TABLE posts MODIFY COLUMN status ENUM('draft', 'pending_review', 'published', 'scheduled', 'trash') NOT NULL DEFAULT 'draft'",
    );
    $db->execute('ALTER TABLE users MODIFY COLUMN totp_secret VARCHAR(512) NULL');
};
