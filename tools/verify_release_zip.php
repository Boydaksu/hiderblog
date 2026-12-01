<?php

declare(strict_types=1);

/**
 * Release ZIP Verifier (ST95 R00.01 / SEC-05).
 *
 * Unpacks a built release ZIP into an isolated temporary directory and verifies:
 *  1. Strict allowlist / exclude-pattern compliance (zero runtime/secret/dev files)
 *  2. Required core/installer/config.example files exist
 *  3. Empty storage & uploads directories contain only .gitkeep / .htaccess
 *  4. ZIP POSIX external attributes for storage directories (0750) and protected .htaccess (0640)
 *  5. Zero findings from strict release secret scan
 *  6. Core\Autoloader + Core\Config::fromFile() boots cleanly in uninstalled state
 *
 * Usage:
 *   php tools/verify_release_zip.php [--zip=<zip_path>] [--json]
 */

require_once __DIR__ . '/lib/ReleaseSupport.php';

use Tools\ReleaseSupport;

$root = str_replace('\\', '/', dirname(__DIR__));
$allowlistPath = $root . '/build/release-allowlist.json';
$zipPath = $root . '/dist/hiderblog-release-clean.zip';
$asJson = false;

foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--zip=')) {
        $zipPath = str_replace('\\', '/', substr($arg, 6));
    } elseif ($arg === '--json') {
        $asJson = true;
    }
}

$allowlist = ReleaseSupport::loadAllowlist($allowlistPath);
/** @var list<string> $excludePatterns */
$excludePatterns = $allowlist['exclude_patterns'] ?? [];
/** @var list<string> $requiredFiles */
$requiredFiles = $allowlist['required_files'] ?? [];
/** @var list<string> $emptyStorageDirs */
$emptyStorageDirs = $allowlist['empty_storage_dirs'] ?? [];

$errors = [];

if (!is_file($zipPath)) {
    $errors[] = 'Release ZIP not found: ' . $zipPath;
} else {
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        $errors[] = 'Failed to open ZIP: ' . $zipPath;
    } else {
        $permChecks = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            $isDirEntry = str_ends_with($name, '/');
            $trimmed = rtrim($name, '/');
            if ($trimmed === '' || !ReleaseSupport::isAllowlisted($trimmed, $allowlist, $isDirEntry)) {
                $errors[] = 'Non-allowlisted entry inside ZIP: ' . $name;
            } elseif (!$isDirEntry && ReleaseSupport::isExcluded($trimmed, $excludePatterns)) {
                $errors[] = 'Excluded entry inside ZIP: ' . $name;
            }

            $opsys = 0;
            $attr = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                $mode = ($attr >> 16) & 0777;
                if ($name === 'storage/' || (str_starts_with($name, 'storage/') && $isDirEntry)) {
                    $permChecks[$name] = sprintf('%04o', $mode);
                    if ($mode !== 0750) {
                        $errors[] = sprintf('Storage dir %s expected mode 0750, got %04o', $name, $mode);
                    }
                } elseif ($isDirEntry && $mode !== 0755) {
                    $errors[] = sprintf('Dir %s expected mode 0755, got %04o', $name, $mode);
                } elseif ($name === 'storage/.htaccess' || $name === 'core/.htaccess') {
                    $permChecks[$name] = sprintf('%04o', $mode);
                    if ($mode !== 0640) {
                        $errors[] = sprintf('Protected file %s expected mode 0640, got %04o', $name, $mode);
                    }
                } elseif (!$isDirEntry && $mode !== 0644) {
                    $errors[] = sprintf('File %s expected mode 0644, got %04o', $name, $mode);
                }
            }
        }
        $zip->close();

        $tmpDir = ReleaseSupport::extractZipToTemp($zipPath);
        try {
            foreach ($requiredFiles as $req) {
                if (!is_file($tmpDir . '/' . $req)) {
                    $errors[] = 'Missing required file in unpacked release: ' . $req;
                }
            }

            if (is_file($tmpDir . '/config.php')) {
                $errors[] = 'Live config.php present in unpacked release.';
            }

            foreach ($emptyStorageDirs as $dir) {
                $absDir = $tmpDir . '/' . $dir;
                if (!is_dir($absDir)) {
                    $errors[] = 'Missing empty storage directory: ' . $dir;
                    continue;
                }
                $entries = array_values(array_diff(scandir($absDir) ?: [], ['.', '..']));
                sort($entries);
                $allowedClean = $dir === 'public/uploads'
                    ? (in_array('.gitkeep', $entries, true) && array_diff($entries, ['.gitkeep', '.htaccess']) === [])
                    : ($entries === ['.gitkeep']);
                if (!$allowedClean) {
                    $errors[] = sprintf('Directory %s is not clean-empty (found: %s)', $dir, implode(', ', $entries));
                }
            }

            $scan = ReleaseSupport::scanDirectory($tmpDir, 'release');
            if (!$scan['ok']) {
                foreach ($scan['findings'] as $finding) {
                    $errors[] = sprintf('Secret scan [%s] %s: %s', $finding['rule'], $finding['path'], $finding['detail']);
                }
            }

            // Boot check in isolated subprocess using proc_open array args (Windows-safe)
            $bootCode = sprintf(
                "require %s; Core\\Autoloader::registerDefaults(%s); \$c = Core\\Config::fromFile(%s); echo json_encode(['loaded' => \$c->loadedFromFile, 'driver' => \$c->string('db.driver'), 'app_key_len' => strlen(\$c->string('security.app_key'))]);",
                var_export($tmpDir . '/core/Autoloader.php', true),
                var_export($tmpDir, true),
                var_export($tmpDir, true),
            );
            $proc = proc_open(
                [PHP_BINARY, '-r', $bootCode],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $tmpDir,
            );
            $stdout = '';
            $code = 1;
            if (is_resource($proc)) {
                fclose($pipes[0]);
                $stdout = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $code = proc_close($proc);
            }
            $bootJson = json_decode($stdout, true);
            if ($code !== 0 || !is_array($bootJson) || ($bootJson['loaded'] ?? true) !== false || ($bootJson['app_key_len'] ?? -1) !== 0) {
                $errors[] = 'Unpacked release clean boot verification failed.';
            }
        } finally {
            ReleaseSupport::removeDirectoryRecursive($tmpDir);
        }
    }
}

$report = [
    'ok' => $errors === [],
    'zip_path' => $zipPath,
    'errors' => $errors,
    'perm_checks' => $permChecks ?? [],
];

if ($asJson) {
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo sprintf(
        "[VERIFY_RELEASE] ok=%s errors=%d zip=%s\n",
        $report['ok'] ? 'true' : 'false',
        count($errors),
        $zipPath,
    );
    foreach ($errors as $err) {
        echo "  - ERROR: {$err}\n";
    }
}

exit($report['ok'] ? 0 : 1);
