<?php

declare(strict_types=1);

/**
 * CLI Secret & Runtime Artifact Scanner (ST95 R00.01 / SEC-05).
 *
 * Usage:
 *   php tools/secret_scan.php [--target=<dir_or_zip>] [--mode=source|release] [--json]
 */

require_once __DIR__ . '/lib/ReleaseSupport.php';

use Tools\ReleaseSupport;

$root = str_replace('\\', '/', dirname(__DIR__));
$target = $root;
$mode = 'source';
$asJson = false;

foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--target=')) {
        $target = substr($arg, 9);
    } elseif (str_starts_with($arg, '--mode=')) {
        $mode = substr($arg, 7);
    } elseif ($arg === '--json') {
        $asJson = true;
    }
}

if (!in_array($mode, ['source', 'release'], true)) {
    fwrite(STDERR, "Invalid --mode. Expected source or release.\n");
    exit(2);
}

$result = is_file($target) && str_ends_with(strtolower($target), '.zip')
    ? ReleaseSupport::scanZip($target, $mode)
    : ReleaseSupport::scanDirectory($target, $mode);

if ($asJson) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo sprintf(
        "[SECRET_SCAN] mode=%s files=%d findings=%d status=%s\n",
        $result['mode'],
        $result['scanned_files'],
        count($result['findings']),
        $result['ok'] ? 'CLEAN' : 'VIOLATIONS_FOUND',
    );
    foreach ($result['findings'] as $f) {
        echo sprintf("  - [%s] %s (%s): %s\n", strtoupper($f['severity']), $f['rule'], $f['path'], $f['detail']);
    }
}

exit($result['ok'] ? 0 : 1);
