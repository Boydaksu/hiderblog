<?php

declare(strict_types=1);

/**
 * Generates and verifies build/asset-manifest.json and build/sbom.json.
 *
 * Usage:
 *   php tools/generate_sbom_and_assets.php [--verify] [--json]
 */

$root = str_replace('\\', '/', dirname(__DIR__));
$verifyOnly = in_array('--verify', $argv ?? [], true);
$asJson = in_array('--json', $argv ?? [], true);

$assetPaths = [
    'public/assets/admin.css',
    'public/assets/admin.js',
    'public/assets/editor-tiptap.js',
    'public/assets/editor.js',
    'public/assets/autosave.js',
    'public/assets/seo-panel.js',
    'themes/default/assets/style.css',
    'themes/default/assets/theme-mode.js',
];

$assets = [];
foreach ($assetPaths as $rel) {
    $abs = $root . '/' . $rel;
    if (!is_file($abs)) {
        fwrite(STDERR, "Missing asset: {$rel}\n");
        exit(1);
    }
    $raw = (string) file_get_contents($abs);
    $gzip = gzencode($raw, 9);
    $sha256 = hash('sha256', $raw);
    $assets[$rel] = [
        'path' => $rel,
        'bytes' => strlen($raw),
        'gzip_bytes' => is_string($gzip) ? strlen($gzip) : strlen($raw),
        'sha256' => $sha256,
        'version_hash' => substr($sha256, 0, 12),
    ];
}

$assetManifest = [
    'schema_version' => 1,
    'generated_at_utc' => gmdate('c'),
    'generator' => 'tools/generate_sbom_and_assets.php',
    'budgets_baseline_note' => 'Numerical budgets defined in ADR-0002 from the baseline measurements.',
    'assets' => $assets,
];

$runToolVersion = static function (array $cmd): string {
    $actualCmd = $cmd;
    if (PHP_OS_FAMILY === 'Windows' && in_array($cmd[0], ['composer', 'npm'], true)) {
        $actualCmd = array_merge(['cmd.exe', '/c'], $cmd);
    }
    $proc = @proc_open(
        $actualCmd,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (!is_resource($proc)) {
        return 'unavailable';
    }
    fclose($pipes[0]);
    $out = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0 || $out === '') {
        return 'unavailable';
    }
    return strtok($out, "\r\n") ?: 'unavailable';
};

$composerVersion = $runToolVersion(['composer', '--version']);
$nodeVersion = $runToolVersion(['node', '-v']);
$npmVersion = $runToolVersion(['npm', '-v']);

$devPackages = [];
$pkgFile = $root . '/package.json';
if (is_file($pkgFile)) {
    $pkg = json_decode((string) file_get_contents($pkgFile), true);
    if (is_array($pkg['devDependencies'] ?? null)) {
        foreach ($pkg['devDependencies'] as $pkgName => $pkgVer) {
            $devPackages[] = ['name' => (string) $pkgName, 'version' => (string) $pkgVer];
        }
    }
}

$sbom = [
    'bomFormat' => 'HiderBlog-SBOM',
    'specVersion' => '1.0',
    'generated_at_utc' => gmdate('c'),
    'runtime_policy' => 'zero_production_install_dependency',
    'runtime_platform' => [
        'php_version' => PHP_VERSION,
        'php_min_version' => '8.4.0',
        'loaded_extensions' => get_loaded_extensions(),
    ],
    'dev_build_toolchain' => [
        'composer' => $composerVersion,
        'node' => $nodeVersion,
        'npm' => $npmVersion,
    ],
    'third_party_runtime_packages' => [],
    'third_party_dev_packages' => $devPackages,
    'allowed_licenses' => ['MIT', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', 'ISC'],
];

$assetManifestFile = $root . '/build/asset-manifest.json';
$sbomFile = $root . '/build/sbom.json';

if ($verifyOnly) {
    $errors = [];
    if (!is_file($assetManifestFile) || !is_file($sbomFile)) {
        $errors[] = 'Missing build/asset-manifest.json or build/sbom.json';
    } else {
        $existingAssets = json_decode((string) file_get_contents($assetManifestFile), true);
        if (!is_array($existingAssets) || !is_array($existingAssets['assets'] ?? null)) {
            $errors[] = 'Invalid build/asset-manifest.json structure';
        } else {
            $recordedAssets = $existingAssets['assets'];
            if (array_keys($recordedAssets) !== array_keys($assets)) {
                $errors[] = 'Asset manifest keys mismatch expected asset set';
            }
            foreach ($assets as $rel => $meta) {
                $recorded = $recordedAssets[$rel] ?? null;
                if (
                    !is_array($recorded)
                    || ($recorded['sha256'] ?? '') !== $meta['sha256']
                    || ($recorded['bytes'] ?? -1) !== $meta['bytes']
                    || ($recorded['gzip_bytes'] ?? -1) !== $meta['gzip_bytes']
                    || ($recorded['version_hash'] ?? '') !== $meta['version_hash']
                ) {
                    $errors[] = "Asset manifest mismatch for {$rel}";
                }
            }
        }
        $existingSbom = json_decode((string) file_get_contents($sbomFile), true);
        if (
            !is_array($existingSbom)
            || !isset($existingSbom['third_party_runtime_packages'])
            || !is_array($existingSbom['third_party_runtime_packages'])
            || $existingSbom['third_party_runtime_packages'] !== []
        ) {
            $errors[] = 'Invalid build/sbom.json structure or unexpected runtime packages';
        }
    }

    $out = ['ok' => $errors === [], 'errors' => $errors, 'asset_count' => count($assets)];
    if ($asJson) {
        echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        echo sprintf("[SBOM_ASSETS_VERIFY] ok=%s errors=%d\n", $out['ok'] ? 'true' : 'false', count($errors));
    }
    exit($errors === [] ? 0 : 1);
}

file_put_contents(
    $assetManifestFile,
    json_encode($assetManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
);
file_put_contents(
    $sbomFile,
    json_encode($sbom, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
);

$result = [
    'ok' => true,
    'asset_manifest' => 'build/asset-manifest.json',
    'sbom' => 'build/sbom.json',
    'assets' => $assets,
];

if ($asJson) {
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo "[SBOM_ASSETS] Generated build/asset-manifest.json (" . count($assets) . " assets) and build/sbom.json\n";
}
