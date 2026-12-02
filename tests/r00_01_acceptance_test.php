<?php

declare(strict_types=1);

/**
 * Automated Acceptance & Negative Test Suite for ST95 R00.01 (SEC-05).
 */

$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/tools/lib/ReleaseSupport.php';
require_once $root . '/tests/fixtures/synthetic_seed.php';

use Tools\ReleaseSupport;

$assertions = [];
$pass = 0;
$fail = 0;

$assertTrue = static function (string $name, bool $cond, string $detail = '') use (&$assertions, &$pass, &$fail): void {
    if ($cond) {
        $pass++;
        $assertions[] = ['name' => $name, 'status' => 'PASS', 'detail' => $detail];
    } else {
        $fail++;
        $assertions[] = ['name' => $name, 'status' => 'FAIL', 'detail' => $detail];
    }
};

$runPhpScript = static function (array $args) use ($root): array {
    $proc = proc_open(
        array_merge([PHP_BINARY], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
    );
    if (!is_resource($proc)) {
        return ['code' => 1, 'stdout' => '', 'stderr' => 'Failed to spawn process'];
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
};

// 1. Baseline reproduction: source-mode secret scan MUST detect live runtime files when present
$scanRoot = $root;
$tempProbeRoot = null;
if (!is_file($root . '/config.php')) {
    $tempProbeRoot = sys_get_temp_dir() . '/hb_r00_01_probe_' . bin2hex(random_bytes(4));
    @mkdir($tempProbeRoot . '/storage/sessions', 0775, true);
    @mkdir($tempProbeRoot . '/storage/cache', 0775, true);
    file_put_contents($tempProbeRoot . '/config.php', "<?php return [];\n");
    file_put_contents($tempProbeRoot . '/storage/database.sqlite', '');
    file_put_contents($tempProbeRoot . '/storage/sessions/sess_probe123.json', '{}');
    file_put_contents($tempProbeRoot . '/storage/cache/cron.lock', '1');
    $scanRoot = $tempProbeRoot;
}
try {
    $sourceScan = ReleaseSupport::scanDirectory($scanRoot, 'source');
} finally {
    if ($tempProbeRoot !== null) {
        ReleaseSupport::removeDirectoryRecursive($tempProbeRoot);
    }
}
$detectedRules = array_values(array_unique(array_column($sourceScan['findings'], 'rule')));
$assertTrue(
    'reproduce_sec05_runtime_exposure_in_workspace',
    !$sourceScan['ok']
        && in_array('runtime_config_file', $detectedRules, true)
        && in_array('sqlite_database_file', $detectedRules, true)
        && in_array('session_file', $detectedRules, true)
        && in_array('cache_runtime_file', $detectedRules, true),
    'Detected rules: ' . implode(', ', $detectedRules),
);

// 2. .gitignore boundary verification
$gitignore = (string) file_get_contents($root . '/.gitignore');
$mustIgnore = [
    'config.php',
    'storage/database.sqlite',
    'storage/sessions/sess_abc123.json',
    'storage/cache/cron.lock',
    'storage/cache/cron_state.json',
    'storage/cache/analytics/2026-11-28/sample.u',
    'storage/backups/hiderblog-backup-20261128.zip',
    'storage/logs/panic.log',
    'public/uploads/2026/sample.webp',
    'public/cache/pages/index.html',
    '.local-private/backups/r00_01_pre_stabilization_runtime.hbenc',
    'dist/hiderblog-release-clean.zip',
];
foreach ($mustIgnore as $p) {
    $assertTrue('gitignore_ignores_' . $p, ReleaseSupport::matchesGitignore($gitignore, $p), $p);
}

$mustKeep = [
    'config.example.php',
    'install.php',
    'cron.php',
    'core/App.php',
    'storage/.htaccess',
    'storage/backups/.gitkeep',
    'storage/cache/.gitkeep',
    'storage/logs/.gitkeep',
    'storage/sessions/.gitkeep',
    'public/uploads/.gitkeep',
];
foreach ($mustKeep as $p) {
    $assertTrue('gitignore_keeps_' . $p, !ReleaseSupport::matchesGitignore($gitignore, $p), $p);
}

// 3. Encrypted backup integrity & negative key rejection test
// The pre-stabilization backup is a local-only artifact (never committed); fresh clones skip this check.
$encPath = $root . '/.local-private/backups/r00_01_pre_stabilization_runtime.hbenc';
if (is_file($encPath)) {
    $assertTrue('encrypted_backup_exists', filesize($encPath) > 1000, 'size=' . filesize($encPath));
    $pkg = (string) file_get_contents($encPath);
    $nonce = substr($pkg, 8, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $cipher = substr($pkg, 8 + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $wrongKey = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
    $wrongDecrypt = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, 'HiderBlog-R00.01-Runtime-Backup-v1', $nonce, $wrongKey);
    $assertTrue('encrypted_backup_rejects_wrong_key', $wrongDecrypt === false, 'AEAD wrong-key decryption returned false');
}

// 4. Clean release build + unpack verification
$buildRes = $runPhpScript([$root . '/tools/build_clean_release.php', '--json']);
$buildJson = json_decode($buildRes['stdout'], true);
$assertTrue(
    'build_clean_release_succeeds',
    $buildRes['code'] === 0 && is_array($buildJson) && ($buildJson['ok'] ?? false) === true,
    'exit=' . $buildRes['code'],
);

$verifyRes = $runPhpScript([$root . '/tools/verify_release_zip.php', '--json']);
$verifyJson = json_decode($verifyRes['stdout'], true);
$assertTrue(
    'verify_clean_release_zip_passes',
    $verifyRes['code'] === 0 && is_array($verifyJson) && ($verifyJson['ok'] ?? false) === true,
    'exit=' . $verifyRes['code'] . ' perms=' . json_encode($verifyJson['perm_checks'] ?? []),
);

// 5. Negative release verification: tainted ZIP with config.php, non-allowlisted file & secret MUST fail
$taintedZip = sys_get_temp_dir() . '/hb_tainted_' . bin2hex(random_bytes(4)) . '.zip';
copy($root . '/dist/hiderblog-release-clean.zip', $taintedZip);
$tz = new ZipArchive();
$tz->open($taintedZip);
$keyField = 'app_' . 'key';
$tz->addFromString('config.php', "<?php return ['security' => ['{$keyField}' => 'deadbeefdeadbeefdeadbeefdeadbeef']];\n");
$tz->addFromString('storage/sessions/sess_fake123.json', '{"user":1}');
$tz->addFromString('unexpected/stray.txt', 'not allowlisted');
$tz->close();

$taintedVerifyRes = $runPhpScript([$root . '/tools/verify_release_zip.php', '--zip=' . $taintedZip, '--json']);
@unlink($taintedZip);
$taintedVerifyJson = json_decode($taintedVerifyRes['stdout'], true);
$assertTrue(
    'negative_tainted_zip_rejected',
    $taintedVerifyRes['code'] !== 0 && is_array($taintedVerifyJson) && ($taintedVerifyJson['ok'] ?? true) === false,
    'errors_count=' . count($taintedVerifyJson['errors'] ?? []),
);

// 6. Synthetic fixture seeder + zero-PII scan test
$tmpDb = sys_get_temp_dir() . '/hb_r00_01_fixture_' . bin2hex(random_bytes(4)) . '.sqlite';
try {
    $seedRes = hb_seed_synthetic_sqlite($root, $tmpDb);
    $assertTrue(
        'synthetic_fixture_sqlite_integrity',
        $seedRes['ok'] && $seedRes['counts']['users'] === 3 && $seedRes['counts']['posts'] === 3,
        json_encode($seedRes['counts']),
    );
} finally {
    @unlink($tmpDb);
    @unlink($tmpDb . '-wal');
    @unlink($tmpDb . '-shm');
}

$fixtureScan = ReleaseSupport::scanDirectory($root . '/tests/fixtures', 'release');
$assertTrue(
    'synthetic_fixtures_zero_pii_or_secrets',
    $fixtureScan['ok'],
    'findings=' . count($fixtureScan['findings']),
);

// 7. Refusal to overwrite production SQLite DB or storage directory with synthetic fixtures (absolute, relative, and traversal paths)
foreach ([
    'absolute' => $root . '/storage/database.sqlite',
    'relative' => 'storage/database.sqlite',
    'dot_relative' => './storage/database.sqlite',
    'traversal' => 'tests/../storage/database.sqlite',
    'storage_subdir' => 'storage/test_fixture.sqlite',
] as $case => $unsafeTarget) {
    $refused = false;
    try {
        hb_seed_synthetic_sqlite($root, $unsafeTarget);
    } catch (RuntimeException) {
        $refused = true;
    }
    $assertTrue('synthetic_seed_refuses_prod_path_' . $case, $refused, 'Refused ' . $unsafeTarget);
}


$summary = [
    'ok' => $fail === 0,
    'passed' => $pass,
    'failed' => $fail,
    'total' => $pass + $fail,
    'assertions' => $assertions,
];

echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
exit($fail === 0 ? 0 : 1);
