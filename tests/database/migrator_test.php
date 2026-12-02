<?php

declare(strict_types=1);

/**
 * Migration ledger: fresh install, legacy adoption, drift / interrupted-run detection, locking,
 * rollback on failure, SQLite ⇄ MySQL baseline parity and the backup-first update flow.
 *
 * Optional MariaDB/MySQL run: set HB_TEST_MYSQL_DSN (e.g. "mysql:host=127.0.0.1;port=3306"),
 * HB_TEST_MYSQL_USER and HB_TEST_MYSQL_PASS. A throwaway database is created and dropped.
 */

use Core\App;
use Core\Config;
use Core\Database;
use Core\Database\Migrator;
use Core\Database\SchemaUpdater;
use Core\Installer;
use Core\MaintenanceMode;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_migrator_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);
$migrationsDir = $repoRoot . '/core/Database/migrations';

$sqlite = static function (string $name) use ($tmpRoot): Database {
    return new Database(['driver' => 'sqlite', 'sqlite_path' => $tmpRoot . '/' . $name . '.sqlite']);
};

/** @return array<string, list<string>> table => sorted column names */
$shape = static function (Database $db): array {
    $out = [];
    if ($db->driver === Core\Enums\DatabaseDriver::SQLITE) {
        // posts_fts* is SQLite's FTS5 search index (MySQL uses a FULLTEXT key on posts instead).
        foreach ($db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name NOT LIKE 'posts_fts%'") as $t) {
            $cols = array_map(static fn(array $c): string => (string) $c['name'], $db->fetchAll('PRAGMA table_info(' . $t['name'] . ')'));
            sort($cols);
            $out[(string) $t['name']] = $cols;
        }
    } else {
        foreach ($db->fetchAll('SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE()') as $r) {
            $out[(string) $r['t']][] = (string) $r['c'];
        }
        foreach ($out as &$cols) {
            sort($cols);
        }
        unset($cols);
    }
    ksort($out);

    return $out;
};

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

try {
    // 1. Fresh database
    $fresh = $sqlite('fresh');
    $m = new Migrator($fresh, $migrationsDir);
    $first = $m->migrate();
    $ledger = $m->ledger();
    $assert(
        'fresh_install_applies_all_migrations',
        $first['ok'] && !$first['adopted'] && isset($ledger['0001_baseline'], $ledger['0002_legacy_schema_fixups']) && $fresh->tableExists('posts'),
        json_encode($first) ?: '',
    );
    $assert('fresh_baseline_has_real_checksum', strlen((string) $ledger['0001_baseline']['checksum']) === 64);
    $second = $m->migrate();
    $assert('second_run_is_noop', $second['ok'] && $second['applied'] === []);
    $assert('fresh_status_clean', $m->status()['pending'] === [] && $m->status()['problems'] === []);
    // 0010 calls Migrator::tableExists() on MySQL only; keep the helper covered on SQLite too.
    $assert('migrator_table_exists_helper', $m->tableExists('affiliate_links') && !$m->tableExists('no_such_table'));

    // 2. Legacy database (created before the ledger, missing audit_logs.correlation_id)
    $legacy = $sqlite('legacy');
    foreach (Database::splitSqlStatements((string) file_get_contents($migrationsDir . '/0001_baseline.sqlite.sql')) as $stmt) {
        $legacy->pdo->exec($stmt);
    }
    $legacy->pdo->exec('DROP INDEX audit_logs_idx_audit_correlation');
    $legacy->pdo->exec('ALTER TABLE audit_logs DROP COLUMN correlation_id');
    $legacy->insert('users', ['username' => 'eski', 'email' => 'eski@example.com', 'password_hash' => 'x', 'display_name' => 'Eski']);
    $lm = new Migrator($legacy, $migrationsDir);
    $lStatus = $lm->status();
    $afterBaseline = array_values(array_diff(array_keys($lm->available()), [Migrator::BASELINE_ID]));
    $assert('legacy_detected_for_adoption', $lStatus['adopt_legacy'] && $lStatus['pending'] === $afterBaseline && in_array('0002_legacy_schema_fixups', $afterBaseline, true), json_encode($lStatus) ?: '');
    $lRes = $lm->migrate();
    $assert(
        'legacy_adopted_and_fixed',
        $lRes['ok'] && $lRes['adopted'] && $lm->columnExists('audit_logs', 'correlation_id') && $lm->indexExists('audit_logs', 'audit_logs_idx_audit_correlation'),
        json_encode($lRes) ?: '',
    );
    $assert('legacy_data_preserved', (int) $legacy->fetchColumn('SELECT COUNT(*) FROM users') === 1);
    $assert('legacy_shape_matches_fresh', $shape($legacy) === $shape($fresh));

    // 3. Drift: an applied migration file changed afterwards
    $driftDir = $tmpRoot . '/mig_drift';
    @mkdir($driftDir);
    foreach (glob($migrationsDir . '/*') ?: [] as $f) {
        copy($f, $driftDir . '/' . basename($f));
    }
    $driftDb = $sqlite('drift');
    (new Migrator($driftDb, $driftDir))->migrate();
    file_put_contents($driftDir . '/0002_legacy_schema_fixups.php', "\n// edited", FILE_APPEND);
    $driftRes = (new Migrator($driftDb, $driftDir))->migrate();
    $assert('checksum_drift_blocks_migrate', !$driftRes['ok'] && str_contains((string) $driftRes['error'], 'checksum'), (string) $driftRes['error']);

    // 4. Interrupted run (MySQL-style "running" row) blocks further runs
    $runDb = $sqlite('running');
    $runM = new Migrator($runDb, $migrationsDir);
    $runM->migrate();
    $runDb->execute("UPDATE schema_migrations SET status = 'running' WHERE id = '0002_legacy_schema_fixups'");
    $runRes = $runM->migrate();
    $assert('interrupted_migration_blocks_migrate', !$runRes['ok'] && str_contains((string) $runRes['error'], 'yarım'), (string) $runRes['error']);

    // 5. A failing migration rolls back completely on SQLite
    $failDir = $tmpRoot . '/mig_fail';
    @mkdir($failDir);
    foreach (glob($migrationsDir . '/*') ?: [] as $f) {
        copy($f, $failDir . '/' . basename($f));
    }
    file_put_contents($failDir . '/9999_broken.sql', "CREATE TABLE half_done (id INTEGER);\nTHIS IS NOT SQL;\n");
    $failDb = $sqlite('fail');
    $failRes = (new Migrator($failDb, $failDir))->migrate();
    $assert(
        'failed_migration_rolls_back',
        !$failRes['ok'] && !$failDb->tableExists('half_done') && !isset((new Migrator($failDb, $failDir))->ledger()['9999_broken']) && $failDb->tableExists('posts'),
        (string) $failRes['error'],
    );

    // 6. Concurrent run is refused while the lock is held
    $lockFile = $tmpRoot . '/migrate.lock';
    $held = fopen($lockFile, 'c');
    flock($held, LOCK_EX);
    $lockRefused = false;
    try {
        (new Migrator($sqlite('locked'), $migrationsDir, $lockFile))->migrate();
    } catch (RuntimeException $e) {
        $lockRefused = str_contains($e->getMessage(), 'zaten çalışıyor');
    }
    flock($held, LOCK_UN);
    fclose($held);
    $assert('concurrent_migrate_refused', $lockRefused);

    // 7. SQLite and MySQL baselines describe the same tables and columns
    $fromMysqlFile = $sqlite('from_mysql_dialect');
    foreach (Database::splitSqlStatements((string) file_get_contents($migrationsDir . '/0001_baseline.mysql.sql')) as $stmt) {
        foreach (Database::translateMysqlDdlToSqlite($stmt) as $ddl) {
            $fromMysqlFile->pdo->exec($ddl);
        }
    }
    $baselineOnly = $sqlite('baseline_only');
    foreach (Database::splitSqlStatements((string) file_get_contents($migrationsDir . '/0001_baseline.sqlite.sql')) as $stmt) {
        $baselineOnly->pdo->exec($stmt);
    }
    $assert('sqlite_and_mysql_baselines_in_sync', $shape($fromMysqlFile) === $shape($baselineOnly));

    // 8. Update flow on an installed site: maintenance + backup + migrate, then maintenance restored
    $siteDir = $tmpRoot . '/site';
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'storage/backups', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    $install = (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Migrator Test', 'site_url' => 'http://127.0.0.1', 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => 'yonetim-mig',
        'admin_username' => 'migadmin', 'admin_email' => 'admin@example.com', 'admin_display_name' => 'Mig Admin',
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('installer_uses_migrator', ($install['ok'] ?? false) === true);

    $app = new App($siteDir, new Config($siteDir, (array) require $siteDir . '/config.php', true), registerErrorHandlers: false);
    /** @var Database $siteDb */
    $siteDb = $app->make(Database::class);
    $assert('installed_site_has_ledger', $siteDb->tableExists('schema_migrations'));

    // Turn it back into a pre-ledger install, then run the update
    $siteDb->pdo->exec('DROP TABLE schema_migrations');
    $siteDb->pdo->exec('DROP INDEX audit_logs_idx_audit_correlation');
    $siteDb->pdo->exec('ALTER TABLE audit_logs DROP COLUMN correlation_id');
    /** @var SchemaUpdater $updater */
    $updater = $app->make(SchemaUpdater::class);
    $upd = $updater->update();
    /** @var MaintenanceMode $maint */
    $maint = $app->make(MaintenanceMode::class);
    $maint->resetCache();
    $assert(
        'update_backs_up_then_migrates',
        $upd['ok'] && ($upd['applied'][0] ?? '') === '0002_legacy_schema_fixups' && $upd['backup'] !== null && is_file($siteDir . '/storage/backups/' . $upd['backup']),
        json_encode($upd) ?: '',
    );
    $assert('update_restores_maintenance_state', $maint->isEnabled === false);
    $assert('update_when_current_is_noop', $updater->update()['applied'] === [] && $updater->update()['backup'] === null);

    // 9. Optional: real MariaDB/MySQL
    $dsn = (string) getenv('HB_TEST_MYSQL_DSN');
    if ($dsn !== '') {
        $dbName = 'hb_migtest_' . bin2hex(random_bytes(4));
        $admin = new PDO($dsn, (string) getenv('HB_TEST_MYSQL_USER'), (string) getenv('HB_TEST_MYSQL_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec('CREATE DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        try {
            preg_match('/host=([^;]+)/', $dsn, $h);
            preg_match('/port=(\d+)/', $dsn, $p);
            $my = new Database([
                'driver' => 'mysql', 'host' => $h[1] ?? '127.0.0.1', 'port' => (int) ($p[1] ?? 3306), 'database' => $dbName,
                'username' => (string) getenv('HB_TEST_MYSQL_USER'), 'password' => (string) getenv('HB_TEST_MYSQL_PASS'),
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ]);
            $myM = new Migrator($my, $migrationsDir);
            $myRes = $myM->migrate();
            $assert('mysql_fresh_install', $myRes['ok'] && $myM->status()['pending'] === [], json_encode($myRes) ?: '');
            $assert('mysql_second_run_noop', $myM->migrate()['applied'] === []);
            $myShape = $shape($my);
            $liteShape = $shape($fresh);
            $shapeDiff = [
                'only_mysql' => array_keys(array_diff_key($myShape, $liteShape)),
                'only_sqlite' => array_keys(array_diff_key($liteShape, $myShape)),
                'columns' => array_filter(array_map(
                    static fn(string $t): array => array_merge(
                        array_map(static fn(string $c): string => '+' . $c, array_diff($myShape[$t], $liteShape[$t])),
                        array_map(static fn(string $c): string => '-' . $c, array_diff($liteShape[$t], $myShape[$t])),
                    ),
                    array_combine(array_keys(array_intersect_key($myShape, $liteShape)), array_keys(array_intersect_key($myShape, $liteShape))),
                )),
            ];
            $assert('mysql_shape_matches_sqlite', $myShape === $liteShape, json_encode($shapeDiff) ?: '');

            $my->execute('DROP TABLE schema_migrations');
            $my->execute('DROP INDEX idx_audit_correlation ON audit_logs');
            $my->execute('ALTER TABLE audit_logs DROP COLUMN correlation_id');
            $myLegacy = (new Migrator($my, $migrationsDir))->migrate();
            $assert('mysql_legacy_adoption', $myLegacy['ok'] && $myLegacy['adopted'] && $myM->columnExists('audit_logs', 'correlation_id'), json_encode($myLegacy) ?: '');
        } finally {
            $admin->exec('DROP DATABASE IF EXISTS `' . $dbName . '`');
        }
    } else {
        $checks[] = ['name' => 'mysql_suite', 'ok' => true, 'skipped' => true, 'detail' => 'HB_TEST_MYSQL_DSN tanımlı değil; MariaDB testleri atlandı'];
    }
} finally {
    $rmDir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'database/migrator',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
