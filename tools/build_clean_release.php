<?php

declare(strict_types=1);

/**
 * Clean Production Release ZIP Builder (ST95 R00.01 / SEC-05).
 *
 * Builds an installable production ZIP strictly from build/release-allowlist.json,
 * excluding config.php, SQLite databases, live sessions, caches, logs, uploads,
 * and development/audit tooling, while embedding secure POSIX storage permissions.
 *
 * Usage:
 *   php tools/build_clean_release.php [--out=<zip_path>] [--json]
 */

require_once __DIR__ . '/lib/ReleaseSupport.php';

use Tools\ReleaseSupport;

$root = str_replace('\\', '/', dirname(__DIR__));
$allowlistPath = $root . '/build/release-allowlist.json';
$outPath = $root . '/dist/hiderblog-release-clean.zip';
$asJson = false;

foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $outPath = str_replace('\\', '/', substr($arg, 6));
    } elseif ($arg === '--json') {
        $asJson = true;
    }
}

if (!extension_loaded('zip') || !class_exists(ZipArchive::class)) {
    fwrite(STDERR, "PHP zip extension (ZipArchive) is required.\n");
    exit(2);
}

$allowlist = ReleaseSupport::loadAllowlist($allowlistPath);
$files = ReleaseSupport::collectAllowlistedFiles($root, $allowlist);

$outDir = dirname($outPath);
if (!is_dir($outDir) && !mkdir($outDir, 0755, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Cannot create output directory: {$outDir}\n");
    exit(2);
}

$tmpPath = $outPath . '.tmp.' . bin2hex(random_bytes(4));
$zip = new ZipArchive();
if ($zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot open output ZIP: {$tmpPath}\n");
    exit(2);
}

// Collect unique directories to create explicit directory entries with deterministic POSIX permissions
$dirs = [];
foreach ($files as $rel) {
    $parts = explode('/', $rel);
    array_pop($parts);
    $acc = '';
    foreach ($parts as $part) {
        $acc = $acc === '' ? $part : $acc . '/' . $part;
        $dirs[$acc] = true;
    }
}
$dirList = array_keys($dirs);
sort($dirList);

$permCfg = is_array($allowlist['permissions'] ?? null) ? $allowlist['permissions'] : [];
$storageDirMode = octdec((string) ($permCfg['storage_dirs_mode'] ?? '0750'));
$uploadsDirMode = octdec((string) ($permCfg['public_uploads_dir_mode'] ?? '0755'));
$standardDirMode = octdec((string) ($permCfg['standard_dir_mode'] ?? '0755'));
$protectedFileMode = octdec((string) ($permCfg['protected_htaccess_mode'] ?? '0640'));
$standardFileMode = octdec((string) ($permCfg['standard_file_mode'] ?? '0644'));

foreach ($dirList as $dir) {
    $entryName = $dir . '/';
    $zip->addEmptyDir($entryName);
    $idx = $zip->locateName($entryName);
    if ($idx !== false) {
        $mode = ($dir === 'storage' || str_starts_with($dir, 'storage/'))
            ? $storageDirMode
            : ($dir === 'public/uploads' ? $uploadsDirMode : $standardDirMode);
        $zip->setExternalAttributesIndex($idx, ZipArchive::OPSYS_UNIX, (0040000 | $mode) << 16);
    }
}

foreach ($files as $rel) {
    $abs = $root . '/' . $rel;
    if (!$zip->addFile($abs, $rel)) {
        $zip->close();
        @unlink($tmpPath);
        fwrite(STDERR, "Failed adding file to ZIP: {$rel}\n");
        exit(2);
    }
    $idx = $zip->locateName($rel);
    if ($idx !== false) {
        $mode = in_array($rel, ['storage/.htaccess', 'core/.htaccess'], true)
            ? $protectedFileMode
            : $standardFileMode;
        $zip->setExternalAttributesIndex($idx, ZipArchive::OPSYS_UNIX, (0100000 | $mode) << 16);
    }
}

if (!$zip->close()) {
    @unlink($tmpPath);
    fwrite(STDERR, "Failed closing release ZIP.\n");
    exit(2);
}

if (is_file($outPath)) {
    @unlink($outPath);
}
rename($tmpPath, $outPath);

$summary = [
    'ok' => true,
    'zip_path' => $outPath,
    'zip_bytes' => filesize($outPath),
    'zip_sha256' => hash_file('sha256', $outPath),
    'dir_count' => count($dirList),
    'file_count' => count($files),
];

if ($asJson) {
    echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    echo sprintf(
        "[BUILD_RELEASE] ok=true path=%s dirs=%d files=%d bytes=%d sha256=%s\n",
        $summary['zip_path'],
        $summary['dir_count'],
        $summary['file_count'],
        $summary['zip_bytes'],
        $summary['zip_sha256'],
    );
}
