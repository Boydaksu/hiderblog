<?php

declare(strict_types=1);

/**
 * Unified ST95 Test Runner (R00.02 / PUB-01).
 *
 * Runs:
 *  1. Full PHP syntax lint across all repository PHP files
 *  2. JS syntax check via node --check on public/assets/*.js
 *  3. SBOM & asset manifest verification
 *  4. R00.01 acceptance & release verification suite
 *  5. R00.02 isolated server smoke, baseline metrics, and screenshots suite
 *
 * Usage:
 *   php tools/test_runner.php [--only=lint|r00.01|r00.02|r00.03|r01.01|r01.02|r01.03|r01.04|r01.05|r01.06|r01.07|r01.08|features] [--json]
 *
 * "features" runs every tests/<area>/*_test.php (new-style suites, one per feature area).
 */

$root = str_replace('\\', '/', dirname(__DIR__));
$only = 'all';
$asJson = false;

foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = substr($arg, 7);
    } elseif ($arg === '--json') {
        $asJson = true;
    }
}

if (!in_array($only, ['all', 'lint', 'r00.01', 'r00.02', 'r00.03', 'r01.01', 'r01.02', 'r01.03', 'r01.04', 'r01.05', 'r01.06', 'r01.07', 'r01.08', 'features'], true)) {
    fwrite(STDERR, "Invalid --only value: {$only}. Expected all, lint, r00.01..r00.03, r01.01..r01.08, features.\n");
    exit(2);
}

$runProcess = static function (array $cmd) use ($root): array {
    $start = hrtime(true);
    $proc = proc_open(
        $cmd,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
    );
    if (!is_resource($proc)) {
        return ['code' => 1, 'stdout' => '', 'stderr' => 'Failed to start process', 'duration_ms' => 0.0];
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $durationMs = round((hrtime(true) - $start) / 1_000_000, 2);

    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'duration_ms' => $durationMs];
};

$results = [];
$allOk = true;

// 1. Lint stage (PHP + JS + SBOM/asset manifest)
if ($only === 'all' || $only === 'lint') {
    $phpFiles = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
            continue;
        }
        $abs = str_replace('\\', '/', $file->getPathname());
        $rel = ltrim(substr($abs, strlen($root)), '/');
        if (
            str_starts_with($rel, '.git/')
            || str_starts_with($rel, 'vendor/')
            || str_starts_with($rel, 'node_modules/')
            || str_starts_with($rel, '.local-private/')
            || str_starts_with($rel, 'dist/')
            || str_starts_with($rel, 'storage/')
            || $rel === 'config.php'
        ) {
            continue;
        }
        $phpFiles[] = $rel;
    }
    sort($phpFiles);

    // Fast syntax check using php -l in batches via a small worker or direct check
    $lintErrors = [];
    $startLint = hrtime(true);
    foreach ($phpFiles as $rel) {
        $res = $runProcess([PHP_BINARY, '-l', $rel]);
        if ($res['code'] !== 0) {
            $lintErrors[] = $rel . ': ' . trim($res['stdout'] . ' ' . $res['stderr']);
        }
    }
    $lintMs = round((hrtime(true) - $startLint) / 1_000_000, 2);
    $phpLintOk = $lintErrors === [];
    $allOk = $allOk && $phpLintOk;
    $results['php_lint'] = [
        'ok' => $phpLintOk,
        'files_checked' => count($phpFiles),
        'errors' => $lintErrors,
        'duration_ms' => $lintMs,
    ];

    $jsFiles = [
        'public/assets/admin.js',
        'public/assets/editor.js',
        'public/assets/autosave.js',
        'public/assets/seo-panel.js',
        'themes/default/assets/theme-mode.js',
    ];
    $jsErrors = [];
    foreach ($jsFiles as $jsRel) {
        $res = $runProcess(['node', '--check', $jsRel]);
        if ($res['code'] !== 0) {
            $jsErrors[] = $jsRel . ': ' . trim($res['stdout'] . ' ' . $res['stderr']);
        }
    }
    $jsOk = $jsErrors === [];
    $allOk = $allOk && $jsOk;
    $results['js_syntax'] = [
        'ok' => $jsOk,
        'files_checked' => count($jsFiles),
        'errors' => $jsErrors,
    ];

    $sbomRes = $runProcess([PHP_BINARY, 'tools/generate_sbom_and_assets.php', '--verify', '--json']);
    $sbomOk = $sbomRes['code'] === 0;
    $allOk = $allOk && $sbomOk;
    $results['sbom_and_assets'] = [
        'ok' => $sbomOk,
        'duration_ms' => $sbomRes['duration_ms'],
        'detail' => json_decode($sbomRes['stdout'], true) ?? trim($sbomRes['stdout']),
    ];
}

// 2. R00.01 Acceptance Suite
if ($only === 'all' || $only === 'r00.01') {
    $r01 = $runProcess([PHP_BINARY, 'tests/r00_01_acceptance_test.php']);
    $r01Json = json_decode($r01['stdout'], true);
    $r01Ok = $r01['code'] === 0 && is_array($r01Json) && ($r01Json['ok'] ?? false) === true;
    $allOk = $allOk && $r01Ok;
    $results['r00_01_acceptance'] = [
        'ok' => $r01Ok,
        'exit_code' => $r01['code'],
        'duration_ms' => $r01['duration_ms'],
        'passed' => $r01Json['passed'] ?? 0,
        'failed' => $r01Json['failed'] ?? 0,
        'total' => $r01Json['total'] ?? 0,
    ];
}

// 3. R00.02 Baseline & Smoke Suite
if ($only === 'all' || $only === 'r00.02') {
    $r02 = $runProcess([PHP_BINARY, 'tests/r00_02_baseline_suite.php']);
    $r02Json = json_decode($r02['stdout'], true);
    $r02Ok = $r02['code'] === 0 && is_array($r02Json) && ($r02Json['ok'] ?? false) === true;
    $allOk = $allOk && $r02Ok;
    $results['r00_02_baseline'] = [
        'ok' => $r02Ok,
        'exit_code' => $r02['code'],
        'duration_ms' => $r02['duration_ms'],
        'summary' => is_array($r02Json) ? ($r02Json['summary'] ?? $r02Json) : trim($r02['stdout'] . "\n" . $r02['stderr']),
    ];
}

// 4. R00.03 Safety Gate, Smoke (Anon/Author/Admin) & Data Preservation Suite
if ($only === 'all' || $only === 'r00.03') {
    $r03 = $runProcess([PHP_BINARY, 'tests/r00_03_acceptance_test.php']);
    $r03Json = json_decode($r03['stdout'], true);
    $r03Ok = $r03['code'] === 0 && is_array($r03Json) && ($r03Json['ok'] ?? false) === true;
    $allOk = $allOk && $r03Ok;
    $results['r00_03_safety_gates'] = [
        'ok' => $r03Ok,
        'exit_code' => $r03['code'],
        'duration_ms' => $r03['duration_ms'],
        'passed' => $r03Json['passed'] ?? 0,
        'failed' => $r03Json['failed'] ?? 0,
        'total' => $r03Json['total'] ?? 0,
    ];
}

// 5. R01.01 Content Sanitization & Output Escaping Suite (SEC-01)
if ($only === 'all' || $only === 'r01.01') {
    $r11 = $runProcess([PHP_BINARY, 'tests/r01_01_acceptance_test.php']);
    $r11Json = json_decode($r11['stdout'], true);
    $r11Ok = $r11['code'] === 0 && is_array($r11Json) && ($r11Json['ok'] ?? false) === true;
    $allOk = $allOk && $r11Ok;
    $results['r01_01_content_sanitization'] = [
        'ok' => $r11Ok,
        'exit_code' => $r11['code'],
        'duration_ms' => $r11['duration_ms'],
        'passed' => $r11Json['passed'] ?? 0,
        'failed' => $r11Json['failed'] ?? 0,
        'total' => $r11Json['total'] ?? 0,
    ];
}

// 6. R01.02 Centralized Authorization & Publication Workflow Suite (SEC-02)
if ($only === 'all' || $only === 'r01.02') {
    $r12 = $runProcess([PHP_BINARY, 'tests/r01_02_acceptance_test.php']);
    $r12Json = json_decode($r12['stdout'], true);
    $r12Ok = $r12['code'] === 0 && is_array($r12Json) && ($r12Json['ok'] ?? false) === true;
    $allOk = $allOk && $r12Ok;
    $results['r01_02_centralized_authorization'] = [
        'ok' => $r12Ok,
        'exit_code' => $r12['code'],
        'duration_ms' => $r12['duration_ms'],
        'passed' => $r12Json['passed'] ?? 0,
        'failed' => $r12Json['failed'] ?? 0,
        'total' => $r12Json['total'] ?? 0,
    ];
}

// 7. R01.03 Single Content Access Policy & Cache Boundaries Suite (SEC-03, SEC-14)
if ($only === 'all' || $only === 'r01.03') {
    $r13 = $runProcess([PHP_BINARY, 'tests/r01_03_acceptance_test.php']);
    $r13Json = json_decode($r13['stdout'], true);
    $r13Ok = $r13['code'] === 0 && is_array($r13Json) && ($r13Json['ok'] ?? false) === true;
    $allOk = $allOk && $r13Ok;
    $results['r01_03_single_access_policy'] = [
        'ok' => $r13Ok,
        'exit_code' => $r13['code'],
        'duration_ms' => $r13['duration_ms'],
        'passed' => $r13Json['passed'] ?? 0,
        'failed' => $r13Json['failed'] ?? 0,
        'total' => $r13Json['total'] ?? 0,
    ];
}

// 8. R01.04 Safe Outbound HTTP Client & SSRF Protection Suite (SEC-04)
if ($only === 'all' || $only === 'r01.04') {
    $r14 = $runProcess([PHP_BINARY, 'tests/r01_04_acceptance_test.php']);
    $r14Json = json_decode($r14['stdout'], true);
    $r14Ok = $r14['code'] === 0 && is_array($r14Json) && ($r14Json['ok'] ?? false) === true;
    $allOk = $allOk && $r14Ok;
    $results['r01_04_safe_http_client'] = [
        'ok' => $r14Ok,
        'exit_code' => $r14['code'],
        'duration_ms' => $r14['duration_ms'],
        'passed' => $r14Json['passed'] ?? 0,
        'failed' => $r14Json['failed'] ?? 0,
        'total' => $r14Json['total'] ?? 0,
    ];
}

// 9. R01.05 Session, 2FA, Recovery & SecretVault Suite (SEC-09, SEC-12)
if ($only === 'all' || $only === 'r01.05') {
    $r15 = $runProcess([PHP_BINARY, 'tests/r01_05_acceptance_test.php']);
    $r15Json = json_decode($r15['stdout'], true);
    $r15Ok = $r15['code'] === 0 && is_array($r15Json) && ($r15Json['ok'] ?? false) === true;
    $allOk = $allOk && $r15Ok;
    $results['r01_05_secret_vault_and_auth'] = [
        'ok' => $r15Ok,
        'exit_code' => $r15['code'],
        'duration_ms' => $r15['duration_ms'],
        'passed' => $r15Json['passed'] ?? 0,
        'failed' => $r15Json['failed'] ?? 0,
        'total' => $r15Json['total'] ?? 0,
    ];
}

// 10. R01.06 Public Root, Installer Hardening & Security Headers/CSP Suite (SEC-06, SEC-10)
if ($only === 'all' || $only === 'r01.06') {
    $r16 = $runProcess([PHP_BINARY, 'tests/r01_06_acceptance_test.php']);
    $r16Json = json_decode($r16['stdout'], true);
    $r16Ok = $r16['code'] === 0 && is_array($r16Json) && ($r16Json['ok'] ?? false) === true;
    $allOk = $allOk && $r16Ok;
    $results['r01_06_public_root_and_headers'] = [
        'ok' => $r16Ok,
        'exit_code' => $r16['code'],
        'duration_ms' => $r16['duration_ms'],
        'passed' => $r16Json['passed'] ?? 0,
        'failed' => $r16Json['failed'] ?? 0,
        'total' => $r16Json['total'] ?? 0,
    ];
}

// 11. R01.07 Panic Shield & Audit Security Suite (SEC-15, DATA-09)
if ($only === 'all' || $only === 'r01.07') {
    $r17 = $runProcess([PHP_BINARY, 'tests/r01_07_acceptance_test.php']);
    $r17Json = json_decode($r17['stdout'], true);
    $r17Ok = $r17['code'] === 0 && is_array($r17Json) && ($r17Json['ok'] ?? false) === true;
    $allOk = $allOk && $r17Ok;
    $results['r01_07_panic_shield_and_audit'] = [
        'ok' => $r17Ok,
        'exit_code' => $r17['code'],
        'duration_ms' => $r17['duration_ms'],
        'passed' => $r17Json['passed'] ?? 0,
        'failed' => $r17Json['failed'] ?? 0,
        'total' => $r17Json['total'] ?? 0,
    ];
}

// 12. R01.08 Static Cache & Cron P0 Security Suite (SEC-07, PERF-01)
if ($only === 'all' || $only === 'r01.08') {
    $r18 = $runProcess([PHP_BINARY, 'tests/r01_08_acceptance_test.php']);
    $r18Json = json_decode($r18['stdout'], true);
    $r18Ok = $r18['code'] === 0 && is_array($r18Json) && ($r18Json['ok'] ?? false) === true;
    $allOk = $allOk && $r18Ok;
    $results['r01_08_cache_and_cron'] = [
        'ok' => $r18Ok,
        'exit_code' => $r18['code'],
        'duration_ms' => $r18['duration_ms'],
        'passed' => $r18Json['passed'] ?? 0,
        'failed' => $r18Json['failed'] ?? 0,
        'total' => $r18Json['total'] ?? 0,
    ];
}

// 13. Feature suites: tests/<area>/*_test.php, each printing {ok, passed, failed, total} JSON
if ($only === 'all' || $only === 'features') {
    $featureFiles = glob($root . '/tests/*/*_test.php') ?: [];
    sort($featureFiles);
    foreach ($featureFiles as $featureFile) {
        $rel = ltrim(substr(str_replace('\\', '/', $featureFile), strlen($root)), '/');
        if (str_starts_with($rel, 'tests/fixtures/')) {
            continue;
        }
        $fr = $runProcess([PHP_BINARY, $rel]);
        $frJson = json_decode($fr['stdout'], true);
        $frOk = $fr['code'] === 0 && is_array($frJson) && ($frJson['ok'] ?? false) === true;
        $allOk = $allOk && $frOk;
        $results['feature:' . substr($rel, strlen('tests/'), -strlen('_test.php'))] = [
            'ok' => $frOk,
            'exit_code' => $fr['code'],
            'duration_ms' => $fr['duration_ms'],
            'passed' => $frJson['passed'] ?? 0,
            'failed' => $frJson['failed'] ?? 0,
            'total' => $frJson['total'] ?? 0,
        ];
    }
}

$output = [
    'ok' => $allOk,
    'executed_at_utc' => gmdate('c'),
    'only' => $only,
    'results' => $results,
];

if ($asJson) {
    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} else {
    echo sprintf("[TEST_RUNNER] ok=%s only=%s\n", $allOk ? 'true' : 'false', $only);
    foreach ($results as $step => $data) {
        echo sprintf("  - %s: %s\n", $step, ($data['ok'] ?? false) ? 'PASS' : 'FAIL');
    }
}

exit($allOk ? 0 : 1);
