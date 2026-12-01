<?php

declare(strict_types=1);

/**
 * HiderBlog health check (CLI). Run it after installing and after every update:
 *
 *   php doctor.php          readable report; exit code 1 when something must be fixed
 *   php doctor.php --json   machine-readable
 *
 * Changes nothing.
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
use Core\Support\HealthCheck;

$app = new App($rootPath, registerErrorHandlers: false);
if (!$app->isInstalled) {
    fwrite(STDERR, "HiderBlog kurulu değil (config.php yok). Önce tarayıcıdan kurulum sihirbazını çalıştırın.\n");
    exit(2);
}

$report = (new HealthCheck($app))->run();

if (in_array('--json', $argv ?? [], true)) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    exit($report['ok'] ? 0 : 1);
}

$icon = ['ok' => '✓', 'warn' => '!', 'fail' => '✗'];
foreach ($report['checks'] as $c) {
    printf("%s %s%s\n", $icon[$c['level']], $c['label'], $c['detail'] !== '' ? ' — ' . $c['detail'] : '');
}
printf("\n%s: %d kritik sorun, %d uyarı.\n", $report['ok'] ? 'Canlıya hazır' : 'Canlıya HAZIR DEĞİL', $report['fails'], $report['warns']);
exit($report['ok'] ? 0 : 1);
