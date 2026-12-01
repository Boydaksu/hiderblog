<?php

declare(strict_types=1);

/**
 * HiderBlog Server CLI Cron Entrypoint (`v2.0 Faz 7.2`).
 *
 * Crontab example (every minute):
 *   * * * * * /usr/bin/php /path/to/hiderblog/cron.php >/dev/null 2>&1
 *
 * Supported CLI flags:
 *   --force            Run all registered jobs ignoring per-job intervals
 *   --job=<name>       Run only a specific registered job (e.g. --job=publish_scheduled_posts)
 *   --json             Emit structured JSON output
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
use Core\Cron;

$args = array_slice($argv ?? [], 1);
$force = in_array('--force', $args, true);
$asJson = in_array('--json', $args, true);
$onlyJob = null;

foreach ($args as $arg) {
    if (str_starts_with($arg, '--job=')) {
        $onlyJob = trim(substr($arg, 6));
    }
}

$app = new App($rootPath);
if (!$app->isInstalled) {
    $msg = 'HiderBlog henuz kurulmamis (config.php bulunamadi).';
    if ($asJson) {
        echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE) . "\n";
    } else {
        fwrite(STDERR, $msg . "\n");
    }
    exit(1);
}

$app->boot();

/** @var Cron $cron */
$cron = $app->make(Cron::class);
$report = $cron->runDue(trigger: 'cli', force: $force, onlyJob: $onlyJob);

if ($asJson) {
    echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
} else {
    if ($report['locked']) {
        echo "[CRON] Atlandi: baska bir cron islemi calisiyor.\n";
    } else {
        echo sprintf(
            "[CRON] Tamamlandi | calisan=%d atlanan=%d hatali=%d\n",
            $report['ran'],
            $report['skipped'],
            $report['failed'],
        );
        foreach ($report['jobs'] as $name => $info) {
            $st = (string) ($info['status'] ?? 'unknown');
            $detail = (string) ($info['summary'] ?? ($info['error'] ?? ('sonraki: ' . ($info['next_in_seconds'] ?? 0) . 'sn')));
            echo sprintf("  - %s [%s]: %s\n", $name, strtoupper($st), $detail);
        }
    }
}

exit($report['ok'] ? 0 : 1);
