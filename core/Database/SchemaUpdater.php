<?php

declare(strict_types=1);

namespace Core\Database;

use Core\BackupManager;
use Core\MaintenanceMode;
use Throwable;

/**
 * The "apply update" flow used after uploading a new release ZIP:
 *   maintenance on → database backup → migrations → maintenance back to its previous state.
 *
 * Nothing destructive runs without a backup: if the backup fails, migrations are not attempted.
 * Used by both `php migrate.php` and the admin Database page.
 */
final class SchemaUpdater
{
    public function __construct(
        private readonly Migrator $migrator,
        private readonly BackupManager $backups,
        private readonly MaintenanceMode $maintenance,
        private readonly ?\Core\Cache $cache = null,
    ) {}

    /**
     * @return array{driver: string, applied: list<string>, pending: list<string>, adopt_legacy: bool, problems: list<string>}
     */
    public function status(): array
    {
        return $this->migrator->status();
    }

    /**
     * @return array{ok: bool, applied: list<string>, pending: list<string>, backup: ?string, error: ?string}
     */
    public function update(bool $withBackup = true): array
    {
        $status = $this->migrator->status();
        if ($status['problems'] !== []) {
            return ['ok' => false, 'applied' => [], 'pending' => $status['pending'], 'backup' => null, 'error' => implode(' ', $status['problems'])];
        }
        if ($status['pending'] === []) {
            // New code may still ship new CSS/JS URLs: drop cached pages that reference the old ones.
            $this->cache?->purgeAll();

            return ['ok' => true, 'applied' => [], 'pending' => [], 'backup' => null, 'error' => null];
        }

        $wasInMaintenance = $this->maintenance->isEnabled;
        if (!$wasInMaintenance) {
            $this->maintenance->setEnabled(true);
        }

        try {
            $backupName = null;
            if ($withBackup) {
                try {
                    $backupName = $this->backups->createBackup(includeUploads: false)->filename;
                } catch (Throwable $e) {
                    return ['ok' => false, 'applied' => [], 'pending' => $status['pending'], 'backup' => null, 'error' => 'Yedek alınamadı, güncelleme yapılmadı: ' . $e->getMessage()];
                }
            }

            $result = $this->migrator->migrate();
            if ($result['ok']) {
                $this->cache?->purgeAll();
            }

            return [
                'ok' => $result['ok'],
                'applied' => $result['applied'],
                'pending' => $result['pending'],
                'backup' => $backupName,
                'error' => $result['error'],
            ];
        } finally {
            if (!$wasInMaintenance) {
                $this->maintenance->setEnabled(false);
            }
        }
    }
}
