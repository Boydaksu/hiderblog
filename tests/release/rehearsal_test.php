<?php

declare(strict_types=1);

/**
 * Release rehearsal on the real artifact (dist/hiderblog-release-clean.zip), using only the CLI
 * tools that ship in it:
 *
 *   1. install from the ZIP, add content, serve it (home, versioned CSS, admin login)
 *   2. `php backup.php create`
 *   3. update an older install: database one migration behind + new ZIP copied over → `php migrate.php`
 *   4. restore drill: brand-new second site ← `php backup.php restore <file> --yes`
 *   5. `php doctor.php` reports no blocking problem
 */

use Core\App;
use Core\Config;
use Core\Content\PostRepository;
use Core\Database;
use Core\Installer;
use Tools\ReleaseSupport;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);
require_once $repoRoot . '/tools/lib/ReleaseSupport.php';

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

/** @return array{code: int, out: string, json: mixed} */
$cli = static function (string $siteDir, array $args): array {
    $p = proc_open(array_merge([PHP_BINARY, $siteDir . '/' . array_shift($args)], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $siteDir);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);

    return ['code' => $code, 'out' => $out . $err, 'json' => json_decode($out, true)];
};

$install = static function (string $siteDir, string $who): array {
    return (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Prova ' . $who, 'site_url' => 'http://127.0.0.1', 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => 'yonetim-' . $who,
        'admin_username' => 'admin' . $who, 'admin_email' => $who . '@example.com', 'admin_display_name' => 'Admin ' . $who,
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
};

$build = $cli($repoRoot, ['tools/build_clean_release.php', '--json']);
$zip = $repoRoot . '/dist/hiderblog-release-clean.zip';
$assert('release_zip_built', $build['code'] === 0 && is_file($zip), $build['out']);

$siteA = ReleaseSupport::extractZipToTemp($zip);
$siteB = ReleaseSupport::extractZipToTemp($zip);
$server = null;

try {
    foreach (['migrate.php', 'backup.php', 'doctor.php', 'cron.php', 'core/Database/migrations/0001_baseline.sqlite.sql', 'core/Admin/views/layout.php'] as $f) {
        if (!is_file($siteA . '/' . $f)) {
            $assert('release_contains_' . $f, false);
        }
    }
    $assert('release_contains_cli_tools_and_views', true);

    // ---------------------------------------------------------------- 1. install + content
    $assert('install_from_release', ($install($siteA, 'a')['ok'] ?? false) === true);
    $appA = new App($siteA, Config::fromFile($siteA), registerErrorHandlers: false);
    $appA->boot();
    /** @var PostRepository $posts */
    $posts = $appA->make(PostRepository::class);
    foreach (['ilk-yazi' => 'İlk yazı', 'ikinci-yazi' => 'İkinci yazı \\ ters bölü'] as $slug => $title) {
        $posts->create(['type' => 'post', 'status' => 'published', 'lang' => 'tr', 'slug' => $slug, 'title' => $title, 'content' => "## Başlık\n\n:::tip\nİpucu\n:::", 'content_format' => 'markdown'], 1);
    }
    $appA = null;

    // serve the release site
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $siteA . '/public', $siteA . '/public/index.php'], [1 => ['file', $siteA . '/storage/phps.log', 'a'], 2 => ['file', $siteA . '/storage/phps.log', 'a']], $sp, $siteA);
    $get = static function (string $path) use ($port): array {
        $ch = curl_init('http://127.0.0.1:' . $port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOPROXY => '*', CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 5, CURLOPT_HTTPHEADER => ['Host: 127.0.0.1']]);
        $raw = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        return ['code' => $code, 'headers' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
    };
    $deadline = microtime(true) + 6;
    do {
        usleep(100_000);
        $home = $get('/tr');
    } while ($home['code'] === 0 && microtime(true) < $deadline);
    $assert('served_home', $home['code'] === 200 && str_contains($home['body'], 'İlk yazı'), 'status=' . $home['code']);
    preg_match('#href="(/theme-assets/style\.css\?v=[0-9a-f]{10})"#', $home['body'], $css);
    $cssRes = isset($css[1]) ? $get($css[1]) : ['code' => 0, 'headers' => ''];
    $assert('versioned_immutable_css', $cssRes['code'] === 200 && str_contains(strtolower($cssRes['headers']), 'immutable'), $css[1] ?? 'no versioned css link');
    $login = $get('/yonetim-a/login');
    $assert('served_admin_login_with_versioned_assets', $login['code'] === 200 && preg_match('#/assets/admin\.css\?v=[0-9a-f]{10}#', $login['body']) === 1);

    // ---------------------------------------------------------------- 2. backup via CLI
    $bk = $cli($siteA, ['backup.php', 'create', '--json']);
    $backupFile = (string) ($bk['json']['filename'] ?? '');
    $assert('cli_backup_create', $bk['code'] === 0 && $backupFile !== '' && is_file($siteA . '/storage/backups/' . $backupFile), $bk['out']);
    $vf = $cli($siteA, ['backup.php', 'verify', $backupFile, '--json']);
    $assert('cli_backup_verify', $vf['code'] === 0 && ($vf['json']['ok'] ?? false) === true, $vf['out']);

    // ---------------------------------------------------------------- 3. update an older install
    // Make site A look like the previous version: last migration not applied yet.
    $dbA = new Database(['driver' => 'sqlite', 'sqlite_path' => $siteA . '/storage/database.sqlite']);
    $last = (string) $dbA->fetchColumn("SELECT id FROM schema_migrations ORDER BY id DESC LIMIT 1");
    $dbA->execute('DELETE FROM schema_migrations WHERE id = ?', [$last]);
    if ($last === '0006_post_robots_noindex') {
        $dbA->pdo->exec('ALTER TABLE posts DROP COLUMN robots_noindex');
    }
    $dbA->disconnect();
    $status = $cli($siteA, ['migrate.php', '--status', '--json']);
    $assert('older_install_shows_pending', ($status['json']['pending'] ?? []) === [$last], $status['out']);

    // "Upload the new ZIP": overwrite code, keep config.php and storage/.
    $fresh = ReleaseSupport::extractZipToTemp($zip);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fresh, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($fresh) + 1);
        if ($f->isDir() || str_starts_with($rel, 'storage/') || $rel === 'config.php') {
            continue;
        }
        @mkdir(dirname($siteA . '/' . $rel), 0775, true);
        copy($f->getPathname(), $siteA . '/' . $rel);
    }
    ReleaseSupport::removeDirectoryRecursive($fresh);

    $mig = $cli($siteA, ['migrate.php', '--json']);
    $assert(
        'cli_migrate_applies_update_with_backup',
        $mig['code'] === 0 && ($mig['json']['applied'] ?? []) === [$last] && is_file($siteA . '/storage/backups/' . (string) ($mig['json']['backup'] ?? '-')),
        $mig['out'],
    );
    $again = $cli($siteA, ['migrate.php', '--json']);
    $assert('cli_migrate_second_run_noop', $again['code'] === 0 && ($again['json']['applied'] ?? null) === []);
    $after = $get('/tr/ikinci-yazi');
    $assert('content_survives_update', $after['code'] === 200 && str_contains($after['body'], 'İkinci yazı \\ ters bölü'), 'status=' . $after['code']);

    // ---------------------------------------------------------------- 4. restore drill into a new site
    $assert('install_second_site', ($install($siteB, 'b')['ok'] ?? false) === true);
    $restore = $cli($siteB, ['backup.php', 'restore', $siteA . '/storage/backups/' . $backupFile, '--yes', '--json']);
    $assert('cli_restore_into_new_site', $restore['code'] === 0 && ($restore['json']['ok'] ?? false) === true, $restore['out']);
    $dbB = new Database(['driver' => 'sqlite', 'sqlite_path' => $siteB . '/storage/database.sqlite']);
    $slugs = array_column($dbB->fetchAll('SELECT slug FROM posts ORDER BY slug'), 'slug');
    $assert('restored_site_has_content', $slugs === ['ikinci-yazi', 'ilk-yazi'] && (string) $dbB->fetchColumn('SELECT username FROM users ORDER BY id LIMIT 1') === 'admina', implode(',', $slugs));
    $statusB = $cli($siteB, ['migrate.php', '--status', '--json']);
    $assert('restored_site_schema_current', ($statusB['json']['pending'] ?? null) === [] && ($statusB['json']['problems'] ?? null) === []);
    $dbB->disconnect();

    // ---------------------------------------------------------------- 5. doctor
    $doc = $cli($siteA, ['doctor.php', '--json']);
    $fails = array_values(array_filter((array) ($doc['json']['checks'] ?? []), static fn(array $c): bool => $c['level'] === 'fail'));
    $assert('doctor_no_blocking_problems', $doc['code'] === 0 && $fails === [], json_encode($fails, JSON_UNESCAPED_UNICODE) ?: $doc['out']);
    $assert('doctor_flags_missing_cron', str_contains(json_encode($doc['json'], JSON_UNESCAPED_UNICODE) ?: '', '"id":"cron","label":"Zamanlanmış görevler (cron)","level":"warn"'));
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    ReleaseSupport::removeDirectoryRecursive($siteA);
    ReleaseSupport::removeDirectoryRecursive($siteB);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'release/rehearsal',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
