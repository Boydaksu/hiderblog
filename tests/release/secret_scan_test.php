<?php

declare(strict_types=1);

/**
 * Secret tarayıcı:
 *  - kaynak modu .gitignore'un dışladığı dosyaları (config.php, storage/…) atlar
 *  - tests/ altındaki "secret-scan: fixture" işaretli sahte anahtarlar atlanır
 *  - işaret tests/ dışında işe yaramaz; işaretsiz anahtar her yerde yakalanır
 *  - sürüm (release) modunda istisna yoktur
 */

use Tools\ReleaseSupport;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/tools/lib/ReleaseSupport.php';

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$dir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_scan_' . bin2hex(random_bytes(4));
$fake = 'ghp_' . str_repeat('A1b2', 6);

$write = static function (string $rel, string $body) use ($dir): void {
    @mkdir(dirname($dir . '/' . $rel), 0775, true);
    file_put_contents($dir . '/' . $rel, $body);
};

try {
    $write('.gitignore', "/config.php\n/storage/*\n.DS_Store\n");
    $write('config.php', "<?php return ['security' => ['app_key' => '" . str_repeat('k', 64) . "']];\n");
    $write('storage/database.sqlite', 'x');
    $write('.DS_Store', 'x');
    $write('tests/marked_test.php', "<?php \$t = '{$fake}'; // secret-scan: fixture\n");
    $write('core/Marked.php', "<?php \$t = '{$fake}'; // secret-scan: fixture\n");
    $write('tests/unmarked_test.php', "<?php \$t = '{$fake}';\n");

    $source = ReleaseSupport::scanDirectory($dir, 'source');
    $hits = array_map(static fn(array $f): string => $f['rule'] . '@' . $f['path'], $source['findings']);
    sort($hits);

    $assert('gitignored_local_files_skipped', !preg_grep('/config\.php|database\.sqlite|DS_Store/', $hits), implode(', ', $hits));
    $assert('marked_fixture_in_tests_skipped', !in_array('github_pat_token@tests/marked_test.php', $hits, true), implode(', ', $hits));
    $assert('marker_outside_tests_ignored', in_array('github_pat_token@core/Marked.php', $hits, true), implode(', ', $hits));
    $assert('unmarked_test_key_caught', in_array('github_pat_token@tests/unmarked_test.php', $hits, true), implode(', ', $hits));

    $release = ReleaseSupport::scanDirectory($dir, 'release');
    $releaseHits = array_map(static fn(array $f): string => $f['rule'] . '@' . $f['path'], $release['findings']);
    $assert(
        'release_mode_has_no_exemptions',
        in_array('github_pat_token@tests/marked_test.php', $releaseHits, true)
            && in_array('runtime_config_file@config.php', $releaseHits, true)
            && in_array('os_junk_file@.DS_Store', $releaseHits, true),
        implode(', ', $releaseHits),
    );
} finally {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'release/secret_scan',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
