<?php

declare(strict_types=1);

/**
 * HiderBlog database update (CLI).
 *
 *   php migrate.php             back up the database, then apply pending migrations
 *   php migrate.php --status    show applied / pending migrations (changes nothing)
 *   php migrate.php --dry-run   same as --status, exits 1 when migrations are pending
 *   php migrate.php --no-backup skip the backup (not recommended)
 *   --json                      machine-readable output
 *
 * The same update can be run from the admin panel: Veritabanı → Şema güncellemesi.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "CLI only.\n";
    exit(1);
}

$rootPath = __DIR__;
require $rootPath . '/core/Autoloader.php';
\Core\Autoloader::registerDefaults($rootPath);

use Core\App;
use Core\Database\SchemaUpdater;

$args = array_slice($argv ?? [], 1);
$asJson = in_array('--json', $args, true);
$statusOnly = in_array('--status', $args, true) || in_array('--dry-run', $args, true);
$withBackup = !in_array('--no-backup', $args, true);

$app = new App($rootPath, registerErrorHandlers: false);
if (!$app->isInstalled) {
    fwrite(STDERR, "HiderBlog kurulu değil (config.php yok).\n");
    exit(2);
}

/** @var SchemaUpdater $updater */
$updater = $app->make(SchemaUpdater::class);

if ($statusOnly) {
    $status = $updater->status();
    if ($asJson) {
        echo json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    } else {
        printf("Sürücü: %s\nUygulanmış: %s\nBekleyen: %s\n", $status['driver'], implode(', ', $status['applied']) ?: '-', implode(', ', $status['pending']) ?: '-');
        if ($status['adopt_legacy']) {
            echo "Not: eski kurulum algılandı; temel şema mevcut olarak kaydedilecek.\n";
        }
        foreach ($status['problems'] as $p) {
            echo "SORUN: {$p}\n";
        }
    }
    exit($status['problems'] === [] && ($status['pending'] === [] || !in_array('--dry-run', $args, true)) ? 0 : 1);
}

$result = $updater->update($withBackup);
if ($asJson) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
} elseif ($result['ok']) {
    echo $result['applied'] === []
        ? "Veritabanı güncel.\n"
        : sprintf("Uygulandı: %s\nYedek: %s\n", implode(', ', $result['applied']), $result['backup'] ?? '(alınmadı)');
} else {
    fwrite(STDERR, 'HATA: ' . (string) $result['error'] . "\n");
    if ($result['backup'] !== null) {
        fwrite(STDERR, 'Güncelleme öncesi yedek: storage/backups/' . $result['backup'] . "\n");
    }
}

exit($result['ok'] ? 0 : 1);
