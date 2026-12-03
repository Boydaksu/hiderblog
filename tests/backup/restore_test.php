<?php

declare(strict_types=1);

/**
 * Backup → verify → restore round trips on SQLite:
 *   in-place restore, restore into a brand-new site (different app key), the SQL-only fallback path,
 *   and rejection of tampered / unsafe / incompatible archives.
 */

use Core\App;
use Core\Backup\BackupRestorer;
use Core\BackupManager;
use Core\Config;
use Core\Database;
use Core\Installer;
use Core\MaintenanceMode;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_restore_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);

$rmDir = static function (string $dir) use (&$rmDir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
};

$makeSite = static function (string $name) use ($tmpRoot): App {
    $siteDir = $tmpRoot . '/' . $name;
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'storage/backups', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    $res = (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Restore ' . $name, 'site_url' => 'http://127.0.0.1', 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => 'yonetim-' . $name,
        'admin_username' => 'admin' . $name, 'admin_email' => $name . '@example.com', 'admin_display_name' => 'Admin ' . $name,
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    if (($res['ok'] ?? false) !== true) {
        throw new RuntimeException('install failed: ' . json_encode($res));
    }

    return new App($siteDir, new Config($siteDir, (array) require $siteDir . '/config.php', true), registerErrorHandlers: false);
};

$tricky = "Kod: C:\\Users\\ali\\ ve 'tek tırnak'; \"çift\"; satır\nsonu \\' kaçış \\\\ çift ters bölü; ğüşıöç 🙂";

$addPost = static function (Database $db, string $slug, string $content): void {
    $now = gmdate('Y-m-d H:i:s');
    $db->table('posts')->insert([
        'author_id' => 1, 'title' => 'Başlık ' . $slug, 'slug' => $slug, 'excerpt' => 'x', 'content' => $content,
        'content_format' => 'markdown', 'lang' => 'tr', 'type' => 'post', 'status' => 'published',
        'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);
};

$indexCount = static fn(Database $db): int => (int) $db->fetchColumn("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name NOT LIKE 'sqlite_%'");

$rewriteZip = static function (string $src, string $dst, callable $mutate): void {
    copy($src, $dst);
    $zip = new ZipArchive();
    $zip->open($dst);
    $mutate($zip);
    $zip->close();
};

try {
    // ---------------------------------------------------------------- site A
    $a = $makeSite('a');
    /** @var Database $dbA */
    $dbA = $a->make(Database::class);
    $addPost($dbA, 'zor-icerik', $tricky);
    $addPost($dbA, 'ikinci', 'İkinci yazı');
    $uploadsA = $tmpRoot . '/a/public/uploads';
    @mkdir($uploadsA . '/2026/12', 0775, true);
    file_put_contents($uploadsA . '/2026/12/kapak.webp', 'RIFF-fake-webp');
    $indexesBefore = $indexCount($dbA);

    /** @var BackupManager $bmA */
    $bmA = $a->make(BackupManager::class);
    $info = $bmA->createBackup(includeUploads: true);
    $zipA = $info->path;

    /** @var BackupRestorer $rA */
    $rA = $a->make(BackupRestorer::class);
    $v = $rA->verify($zipA);
    $assert('verify_fresh_backup', $v['ok'] && $v['has_sqlite_snapshot'] && ($v['manifest']['format'] ?? 0) === 2 && $v['upload_files'] === 1, json_encode($v['errors']) ?: '');
    $assert('manifest_has_schema_and_key_fingerprint', is_string($v['manifest']['schema_version'] ?? null) && strlen((string) ($v['manifest']['key_fingerprint'] ?? '')) === 16);

    $zr = new ZipArchive();
    $zr->open($zipA);
    $sqlDump = (string) $zr->getFromName('database.sql');
    $zr->close();
    $assert('sql_dump_includes_indexes', substr_count($sqlDump, 'CREATE INDEX') >= 1);

    $dry = $rA->dryRun($zipA);
    $assert('dry_run_loads_into_scratch_db', $dry['ok'] && $dry['rows'] > 0, json_encode($dry) ?: '');

    // Change site A, then restore in place
    $dbA->execute("DELETE FROM posts WHERE slug = 'ikinci'");
    $addPost($dbA, 'sonradan-eklenen', 'Yedekte yok');
    file_put_contents($uploadsA . '/sonradan.txt', 'kalmalı');
    @unlink($uploadsA . '/2026/12/kapak.webp');

    $res = $rA->restore($zipA, withUploads: true);
    $assert('in_place_restore_ok', $res['ok'] && $res['safety_backup'] !== null && $res['uploads_restored'] === 1, json_encode($res) ?: '');
    $slugs = array_map(static fn(array $r): string => (string) $r['slug'], $dbA->fetchAll('SELECT slug FROM posts'));
    $assert('restored_rows_back', in_array('ikinci', $slugs, true) && !in_array('sonradan-eklenen', $slugs, true), implode(',', $slugs));
    $assert('tricky_content_byte_exact', $dbA->fetchColumn("SELECT content FROM posts WHERE slug = 'zor-icerik'") === $tricky);
    $assert('indexes_survive_restore', $indexCount($dbA) === $indexesBefore, $indexCount($dbA) . ' vs ' . $indexesBefore);
    $assert('integrity_ok_after_restore', $dbA->fetchColumn('PRAGMA integrity_check') === 'ok');
    $assert('uploads_restored_and_extras_kept', is_file($uploadsA . '/2026/12/kapak.webp') && is_file($uploadsA . '/sonradan.txt'));
    /** @var MaintenanceMode $mA */
    $mA = $a->make(MaintenanceMode::class);
    $mA->resetCache();
    $assert('maintenance_off_after_restore', $mA->isEnabled === false);
    $assert('safety_backup_restorable', $rA->verify((string) $bmA->resolveBackupPath((string) $res['safety_backup']))['ok']);

    // ---------------------------------------------------------------- site B: move to a new server
    $b = $makeSite('b');
    /** @var BackupManager $bmB */
    $bmB = $b->make(BackupManager::class);
    /** @var BackupRestorer $rB */
    $rB = $b->make(BackupRestorer::class);
    $imported = (string) $bmB->resolveBackupPath($bmB->importArchive($zipA, isHttpUpload: false));
    $vB = $rB->verify($imported);
    $assert('foreign_key_fingerprint_warns', $vB['ok'] && str_contains(implode(' ', $vB['warnings']), 'app_key'), json_encode($vB['warnings']) ?: '');
    $resB = $rB->restore($imported);
    /** @var Database $dbB */
    $dbB = $b->make(Database::class);
    $assert(
        'restore_into_new_site',
        $resB['ok'] && $dbB->fetchColumn("SELECT content FROM posts WHERE slug = 'zor-icerik'") === $tricky && (string) $dbB->fetchColumn('SELECT username FROM users ORDER BY id LIMIT 1') === 'admina',
        json_encode($resB) ?: '',
    );
    $assert('new_site_gets_uploads', is_file($tmpRoot . '/b/public/uploads/2026/12/kapak.webp'));

    // ---------------------------------------------------------------- SQL-only fallback (older archives)
    $sqlOnly = $tmpRoot . '/sql-only.zip';
    $rewriteZip($zipA, $sqlOnly, static function (ZipArchive $z): void {
        $z->deleteName('database.sqlite');
    });
    $vSql = $rA->verify($sqlOnly);
    $drySql = $rA->dryRun($sqlOnly);
    $assert('sql_only_archive_dry_run', $vSql['ok'] && !$vSql['has_sqlite_snapshot'] && $drySql['ok'], json_encode($drySql) ?: '');
    $dbA->execute("DELETE FROM posts WHERE slug = 'zor-icerik'");
    $resSql = $rA->restore($sqlOnly, withUploads: false);
    $assert(
        'sql_only_restore_keeps_backslashes',
        $resSql['ok'] && $dbA->fetchColumn("SELECT content FROM posts WHERE slug = 'zor-icerik'") === $tricky && $indexCount($dbA) === $indexesBefore,
        json_encode($resSql) ?: '',
    );

    // ---------------------------------------------------------------- rejections
    $tampered = $tmpRoot . '/tampered.zip';
    $rewriteZip($zipA, $tampered, static function (ZipArchive $z): void {
        $z->addFromString('database.sql', "DROP TABLE users;\n");
    });
    $vt = $rA->verify($tampered);
    $assert('tampered_sql_rejected', !$vt['ok'] && str_contains(implode(' ', $vt['errors']), 'checksum'));
    $assert('tampered_restore_refused', !$rA->restore($tampered)['ok'] && $dbA->tableExists('users'));

    $traversal = $tmpRoot . '/traversal.zip';
    $rewriteZip($zipA, $traversal, static function (ZipArchive $z): void {
        $z->addFromString('uploads/../../evil.php', '<?php echo 1;');
    });
    $assert('path_traversal_rejected', !$rA->verify($traversal)['ok']);

    $phpUpload = $tmpRoot . '/php-upload.zip';
    $rewriteZip($zipA, $phpUpload, static function (ZipArchive $z): void {
        $z->addFromString('uploads/shell.php', '<?php echo 1;');
        $z->addFromString('uploads/.htaccess', 'Options +ExecCGI');
        $z->addFromString('uploads/xss.svg', '<svg onload=alert(1)>');
        $z->addFromString('uploads/page.html', '<script>alert(1)</script>');
        $z->addFromString('uploads/.hidden/secret.webp', 'RIFF');
    });
    $resPhp = $rA->restore($phpUpload, withUploads: true);
    $assert(
        'executable_and_active_uploads_skipped',
        $resPhp['ok']
            && !is_file($uploadsA . '/shell.php')
            && !is_file($uploadsA . '/.htaccess')
            && !is_file($uploadsA . '/xss.svg')
            && !is_file($uploadsA . '/page.html')
            && !is_file($uploadsA . '/.hidden/secret.webp'),
        json_encode($resPhp['errors']) ?: '',
    );

    $mutateManifest = static function (string $src, string $dst, array $override) use ($rewriteZip): void {
        $rewriteZip($src, $dst, static function (ZipArchive $z) use ($override): void {
            $m = json_decode((string) $z->getFromName('manifest.json'), true);
            $z->addFromString('manifest.json', (string) json_encode(array_merge($m, $override)));
        });
    };
    $mutateManifest($zipA, $tmpRoot . '/mysql.zip', ['db_driver' => 'mysql']);
    $assert('driver_mismatch_rejected', !$rA->verify($tmpRoot . '/mysql.zip')['ok']);
    $mutateManifest($zipA, $tmpRoot . '/future.zip', ['schema_version' => '9999_from_the_future']);
    $assert('newer_schema_rejected', !$rA->verify($tmpRoot . '/future.zip')['ok']);
    $rewriteZip($zipA, $tmpRoot . '/nomanifest.zip', static function (ZipArchive $z): void {
        $z->deleteName('manifest.json');
    });
    $assert('missing_manifest_rejected', !$rA->verify($tmpRoot . '/nomanifest.zip')['ok']);
    file_put_contents($tmpRoot . '/garbage.zip', 'not a zip');
    $assert('garbage_rejected', !$rA->verify($tmpRoot . '/garbage.zip')['ok']);
} finally {
    $rmDir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'backup/restore',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
