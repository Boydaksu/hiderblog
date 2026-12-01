<?php

declare(strict_types=1);

/**
 * HiderBlog backups (CLI).
 *
 *   php backup.php create [--no-uploads]          new archive in storage/backups/
 *   php backup.php list
 *   php backup.php verify <file|path>             checks + test restore into a scratch DB (changes nothing)
 *   php backup.php restore <file|path> --yes [--no-uploads]
 *                                                 safety backup of the current site, then restore
 *   --json                                        machine-readable output
 *
 * <file> is a name from `list`; a path elsewhere (e.g. uploaded over FTP) is first copied into
 * storage/backups/ under a standard name.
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
use Core\Backup\BackupInfo;
use Core\Backup\BackupRestorer;
use Core\BackupManager;

$args = array_slice($argv ?? [], 1);
$asJson = in_array('--json', $args, true);
$positional = array_values(array_filter($args, static fn(string $a): bool => !str_starts_with($a, '--')));
$command = $positional[0] ?? 'help';
$target = $positional[1] ?? '';

$out = static function (array $data, string $text) use ($asJson): void {
    echo $asJson ? json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n" : $text;
};

$app = new App($rootPath, registerErrorHandlers: false);
if (!$app->isInstalled) {
    fwrite(STDERR, "HiderBlog kurulu değil (config.php yok).\n");
    exit(2);
}

/** @var BackupManager $backups */
$backups = $app->make(BackupManager::class);
/** @var BackupRestorer $restorer */
$restorer = $app->make(BackupRestorer::class);

$resolve = static function (string $target) use ($backups): string {
    $path = $backups->resolveBackupPath($target);
    if ($path !== null) {
        return $path;
    }
    if (is_file($target)) {
        return (string) $backups->resolveBackupPath($backups->importArchive($target, isHttpUpload: false));
    }
    fwrite(STDERR, "Yedek bulunamadı: {$target}\n");
    exit(2);
};

switch ($command) {
    case 'create':
        $info = $backups->createBackup(includeUploads: !in_array('--no-uploads', $args, true));
        $out($info->toArray(), sprintf("Yedek oluşturuldu: %s (%s)\n", $info->filename, $info->humanSize()));
        exit(0);

    case 'list':
        $items = array_map(static fn(BackupInfo $b): array => $b->toArray(), $backups->list());
        $text = $items === [] ? "Yedek yok.\n" : implode('', array_map(static fn(array $b): string => sprintf("%s  %s  %s\n", $b['filename'], $b['human_size'] ?? '', $b['created_at'] ?? ''), $items));
        $out($items, $text);
        exit(0);

    case 'verify':
        $report = $restorer->dryRun($resolve($target));
        $out($report, ($report['ok'] ? sprintf("Geçerli: %d tablo, %d satır.\n", $report['tables'], $report['rows']) : 'GEÇERSİZ: ' . implode(' ', $report['errors']) . "\n")
            . implode('', array_map(static fn(string $w): string => "Uyarı: {$w}\n", $report['warnings'])));
        exit($report['ok'] ? 0 : 1);

    case 'restore':
        if (!in_array('--yes', $args, true)) {
            fwrite(STDERR, "Geri yükleme veritabanını değiştirir. Onaylamak için --yes ekleyin.\n");
            exit(2);
        }
        $result = $restorer->restore($resolve($target), withUploads: !in_array('--no-uploads', $args, true));
        $out($result, $result['ok']
            ? sprintf("Geri yüklendi. Önceki durumun yedeği: %s\n", (string) $result['safety_backup'])
            : 'HATA: ' . implode(' ', $result['errors']) . "\n");
        exit($result['ok'] ? 0 : 1);

    default:
        echo "Kullanım: php backup.php create|list|verify <dosya>|restore <dosya> --yes [--no-uploads] [--json]\n";
        exit($command === 'help' ? 0 : 2);
}
