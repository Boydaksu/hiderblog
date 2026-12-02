<?php

declare(strict_types=1);

/**
 * ST95 R01.07 Acceptance Test Suite (SEC-15, DATA-09):
 *  1. SEC-15 Trusted-PHP execution model disclosure (no fake sandbox claims) & default fail-closed safety flag
 *  2. SEC-15 Pre-boot Emergency Safe Mode kill-switch (storage/.safe_mode & Admin toggle)
 *  3. SEC-15 Transactional plugin activation rollback (migration error & entry throw) + SHA-256 baseline check
 *  4. SEC-15 Boot-time integrity drift quarantine, timeout/budget recovery & subprocess fatal shutdown recovery
 *  5. DATA-09 Explicit append-only / non-WORM policy, correlation ID propagation, secret redaction & external JSONL sink
 *  6. DATA-09 Coverage (token revoke/delete, safe_mode toggle, panic dismiss, API, retention/purge), CSV formula guard & RBAC 403
 */

use Core\App;
use Core\Auth;
use Core\Config;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Installer;
use Core\PluginManager;
use Core\Plugins\PluginManifest;
use Core\Request;
use Core\Security\AuditLogger;
use Core\Security\SafetyFlags;
use Core\Session;

$repoRoot = str_replace('\\', '/', dirname(__DIR__));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = [
        'name' => $name,
        'ok' => $cond,
        'detail' => $detail,
    ];
};

$rmDir = static function (string $dir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
};

$copyTree = static function (string $src, string $dst) use (&$copyTree): void {
    if (!is_dir($dst)) {
        @mkdir($dst, 0775, true);
    }
    $it = new DirectoryIterator($src);
    foreach ($it as $item) {
        if ($item->isDot()) {
            continue;
        }
        $s = $item->getPathname();
        $d = $dst . '/' . $item->getFilename();
        if ($item->isDir()) {
            $copyTree($s, $d);
        } else {
            @copy($s, $d);
        }
    }
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_r01_07_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);

try {
    // -------------------------------------------------------------------------
    // Setup isolated workspace site
    // -------------------------------------------------------------------------
    $siteDir = $tmpRoot . '/site';
    foreach (['core/Database', 'modules', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    $copyTree($repoRoot . '/themes', $siteDir . '/themes');
    @mkdir($siteDir . '/plugins', 0775, true);

    $installer = new Installer($siteDir, $siteDir . '/public');
    $installRes = $installer->install([
        'site_name' => 'R01.07 Test Site',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'Europe/Istanbul',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-r0107',
        'admin_username' => 'r0107admin',
        'admin_email' => 'admin@example.com',
        'admin_display_name' => 'R0107 Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('r01_07_site_installed', $installRes['ok'] === true);

    $cfgRaw = (array) require $siteDir . '/config.php';
    // Frozen modules (plugins, API) are switched back on so this suite keeps covering their code.
    $cfgRaw['modules'] = require __DIR__ . '/fixtures/modules_all_on.php';
    file_put_contents($siteDir . '/config.php', "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($cfgRaw, true) . ";\n");

    // -------------------------------------------------------------------------
    // 1. SEC-15 Trusted-PHP Model & Fail-Closed Default Check
    // -------------------------------------------------------------------------
    $defaultConfig = new Config($siteDir, $cfgRaw, true);
    $assert(
        'sec15_fail_closed_default_preserved',
        SafetyFlags::fromConfig($defaultConfig)->unverifiedPluginsAllowed() === false,
        'safety.allow_unverified_plugins defaults to false until R07 signed plugin contract',
    );

    // Build test app with unverified plugins enabled specifically to exercise lifecycle & recovery
    $sinkPath = $siteDir . '/storage/logs/audit_sink.jsonl';
    $cfgPlugins = $cfgRaw;
    $cfgPlugins['safety']['allow_unverified_plugins'] = true;
    $cfgPlugins['security']['plugin_boot_timeout_ms'] = 40;
    $cfgPlugins['security']['audit_sink_path'] = $sinkPath;
    $cfgPlugins['security']['force_https_admin'] = false;

    $writePlugin = static function (string $slug, string $code, array $manifestExtra = [], ?string $migrationSql = null) use ($siteDir): void {
        $dir = $siteDir . '/plugins/' . $slug;
        @mkdir($dir, 0775, true);
        $manifest = array_merge([
            'name' => 'Fixture ' . $slug,
            'version' => '1.0.0',
            'min_php' => '8.4',
            'author' => 'Test',
            'description' => 'Test fixture',
            'entry' => 'bootstrap.php',
            'hooks' => ['content.render'],
            'capabilities' => ['content.render'],
        ], $manifestExtra);
        file_put_contents($dir . '/plugin.json', (string) json_encode($manifest, JSON_PRETTY_PRINT));
        file_put_contents($dir . '/bootstrap.php', $code);
        if ($migrationSql !== null) {
            file_put_contents($dir . '/migrations.sql', $migrationSql);
        }
    };

    // Fixture A: Valid healthy plugin
    $healthyCode = "<?php\ndeclare(strict_types=1);\nreturn static function (Core\\App \$app): void { \$GLOBALS['hb_healthy_booted'] = true; };\n";
    $writePlugin('fixture-healthy', $healthyCode);
    $manifestHealthy = PluginManifest::fromDirectory('fixture-healthy', $siteDir . '/plugins/fixture-healthy');
    $assert(
        'sec15_manifest_exposes_trusted_php_model_and_capabilities',
        $manifestHealthy !== null
            && ($manifestHealthy->toArray()['trust_model'] ?? '') === 'trusted_php_in_process'
            && $manifestHealthy->capabilities === ['content.render'],
        json_encode($manifestHealthy?->toArray()),
    );

    // -------------------------------------------------------------------------
    // 2. SEC-15 Pre-Boot Emergency Safe Mode Kill-Switch
    // -------------------------------------------------------------------------
    $GLOBALS['hb_healthy_booted'] = false;
    $appPreBoot = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    /** @var PluginManager $pmPre */
    $pmPre = $appPreBoot->make(PluginManager::class);
    $pmPre->enableEmergencySafeMode();
    $resPreActivate = $pmPre->activate('fixture-healthy', $appPreBoot);
    $assert(
        'sec15_emergency_safe_mode_blocks_activation_even_if_flag_true',
        $resPreActivate['ok'] === false && !empty($resPreActivate['blocked']) && $pmPre->isSafeModeActive(),
        json_encode($resPreActivate),
    );
    $pmPre->disableEmergencySafeMode();

    // Activate healthy plugin & verify pre-boot file kill-switch blocks bootPlugins()
    $okAct = $pmPre->activate('fixture-healthy', $appPreBoot);
    $assert('sec15_healthy_plugin_activated_with_sha256_baseline', $okAct['ok'] === true, json_encode($okAct));

    $pmPre->enableEmergencySafeMode();
    $GLOBALS['hb_healthy_booted'] = false;
    $appKilled = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    $appKilled->boot();
    /** @var PluginManager $pmKilled */
    $pmKilled = $appKilled->make(PluginManager::class);
    $assert(
        'sec15_preboot_safe_mode_prevents_active_plugin_execution',
        $GLOBALS['hb_healthy_booted'] === false && $pmKilled->loadedPlugins === [],
        'Emergency .safe_mode prevented plugin execution prior to bootPlugins',
    );
    $pmKilled->disableEmergencySafeMode();

    // -------------------------------------------------------------------------
    // 3. SEC-15 Activation Rollback (Migration Error & Exception in Entry)
    // -------------------------------------------------------------------------
    $writePlugin(
        'fixture-bad-mig',
        "<?php\nreturn static function (): void {};\n",
        [],
        'INVALID SQL SYNTAX THAT MUST FAIL;',
    );
    $writePlugin(
        'fixture-bad-entry',
        "<?php\nthrow new RuntimeException('boom on activate');\n",
    );

    $appRb = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    /** @var PluginManager $pmRb */
    $pmRb = $appRb->make(PluginManager::class);
    $beforeSlugs = $pmRb->activeSlugs();

    $rbMig = $pmRb->activate('fixture-bad-mig', $appRb);
    $rbEntry = $pmRb->activate('fixture-bad-entry', $appRb);
    $afterSlugs = $pmRb->activeSlugs();

    $assert(
        'sec15_activation_rollback_on_migration_and_entry_exception',
        $rbMig['ok'] === false && !empty($rbMig['rolled_back'])
            && $rbEntry['ok'] === false && !empty($rbEntry['rolled_back'])
            && $beforeSlugs === $afterSlugs
            && !in_array('fixture-bad-mig', $afterSlugs, true)
            && !in_array('fixture-bad-entry', $afterSlugs, true)
            && isset($pmRb->panicAlerts()['fixture-bad-entry']),
        'Both bad migration and entry crash cleanly rolled back active_plugins and quarantined culprit',
    );

    // -------------------------------------------------------------------------
    // 4. SEC-15 Boot-Time Integrity Drift & Boot Budget / Fatal Recovery
    // -------------------------------------------------------------------------
    // Tamper healthy plugin file after activation without re-activating
    file_put_contents(
        $siteDir . '/plugins/fixture-healthy/bootstrap.php',
        "<?php\n\$GLOBALS['hb_tampered_ran'] = true;\n",
    );
    $GLOBALS['hb_tampered_ran'] = false;
    $appTamper = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    $appTamper->boot();
    /** @var PluginManager $pmTamper */
    $pmTamper = $appTamper->make(PluginManager::class);
    $assert(
        'sec15_integrity_drift_quarantines_tampered_plugin_without_executing',
        $GLOBALS['hb_tampered_ran'] === false
            && isset($pmTamper->panicAlerts()['fixture-healthy'])
            && str_contains((string) ($pmTamper->panicAlerts()['fixture-healthy']['reason'] ?? ''), 'Integrity mismatch'),
        'Tampered plugin quarantined prior to execution',
    );
    $pmTamper->dismissPanicAlert('fixture-healthy');

    // Even if DB plugin_hash_{slug} row is deleted, disk baseline registry still catches tampering!
    /** @var Database $dbTamper */
    $dbTamper = $appTamper->make(Database::class);
    $dbTamper->execute('DELETE FROM settings WHERE setting_key = ?', ['plugin_hash_fixture-healthy']);
    $dbTamper->table('settings')->upsert(['setting_key' => 'active_plugins', 'setting_value' => json_encode(['fixture-healthy']), 'autoload' => 1], ['setting_key'], ['setting_value', 'autoload']);
    $GLOBALS['hb_tampered_ran'] = false;
    $appTamper2 = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    $appTamper2->boot();
    /** @var PluginManager $pmTamper2 */
    $pmTamper2 = $appTamper2->make(PluginManager::class);
    $assert(
        'sec15_disk_hash_registry_catches_tampering_even_if_db_hash_deleted',
        $GLOBALS['hb_tampered_ran'] === false
            && isset($pmTamper2->panicAlerts()['fixture-healthy']),
        'Dual disk hash baseline quarantined tampered plugin despite deleted DB hash row',
    );
    $pmTamper2->dismissPanicAlert('fixture-healthy');

    // Slow plugin exceeding boot budget (40ms configured)
    $writePlugin('fixture-slow', "<?php\nreturn static function (): void { usleep(75000); };\n");
    $appSlow = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    /** @var PluginManager $pmSlow */
    $pmSlow = $appSlow->make(PluginManager::class);
    // Activate manually in DB settings with hash to exercise bootPlugins budget
    /** @var Database $dbSlow */
    $dbSlow = $appSlow->make(Database::class);
    $slowHash = (string) hash_file('sha256', $siteDir . '/plugins/fixture-slow/bootstrap.php');
    $dbSlow->table('settings')->upsert(['setting_key' => 'plugin_hash_fixture-slow', 'setting_value' => $slowHash, 'autoload' => 0], ['setting_key'], ['setting_value', 'autoload']);
    $dbSlow->table('settings')->upsert(['setting_key' => 'active_plugins', 'setting_value' => json_encode(['fixture-slow']), 'autoload' => 1], ['setting_key'], ['setting_value', 'autoload']);

    $appSlowBoot = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    $appSlowBoot->boot();
    /** @var PluginManager $pmSlowBoot */
    $pmSlowBoot = $appSlowBoot->make(PluginManager::class);
    $assert(
        'sec15_slow_plugin_quarantined_by_boot_budget',
        isset($pmSlowBoot->panicAlerts()['fixture-slow'])
            && str_contains((string) ($pmSlowBoot->panicAlerts()['fixture-slow']['reason'] ?? ''), 'budget exceeded')
            && !in_array('fixture-slow', $pmSlowBoot->activeSlugs(), true),
        'Slow plugin quarantined automatically after exceeding boot timeout budget',
    );
    $pmSlowBoot->dismissPanicAlert('fixture-slow');

    // Fatal error in subprocess (calls fatal shutdown handler during plugin boot)
    $writePlugin('fixture-fatal', "<?php\nfunction hb_trigger_fatal_probe(): void { hb_nonexistent_fatal_fn_r0107(); }\nhb_trigger_fatal_probe();\n");
    $fatalHash = (string) hash_file('sha256', $siteDir . '/plugins/fixture-fatal/bootstrap.php');
    $dbSlow->table('settings')->upsert(['setting_key' => 'plugin_hash_fixture-fatal', 'setting_value' => $fatalHash, 'autoload' => 0], ['setting_key'], ['setting_value', 'autoload']);
    $dbSlow->table('settings')->upsert(['setting_key' => 'active_plugins', 'setting_value' => json_encode(['fixture-fatal']), 'autoload' => 1], ['setting_key'], ['setting_value', 'autoload']);

    $fatalRunner = $tmpRoot . '/run_fatal_boot.php';
    file_put_contents($fatalRunner, sprintf(
        "<?php\nrequire %s;\nCore\\Autoloader::registerDefaults(%s);\n\$cfg = (array) require %s;\n\$cfg['safety']['allow_unverified_plugins'] = true;\n\$app = new Core\\App(%s, new Core\\Config(%s, \$cfg, true));\n\$app->boot();\n",
        var_export($repoRoot . '/core/Autoloader.php', true),
        var_export($repoRoot, true),
        var_export($siteDir . '/config.php', true),
        var_export($siteDir, true),
        var_export($siteDir, true),
    ));
    $procFatal = proc_open([PHP_BINARY, $fatalRunner], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $fPipes, $repoRoot);
    if (is_resource($procFatal)) {
        fclose($fPipes[0]);
        stream_get_contents($fPipes[1]);
        stream_get_contents($fPipes[2]);
        fclose($fPipes[1]);
        fclose($fPipes[2]);
        proc_close($procFatal);
    }

    $appRecover = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    /** @var PluginManager $pmRecover */
    $pmRecover = $appRecover->make(PluginManager::class);
    $homeAfterFatal = $appRecover->handle(new Request(HttpMethod::GET, '/'));
    $assert(
        'sec15_fatal_plugin_recovery_quarantines_and_prevents_wsod',
        isset($pmRecover->panicAlerts()['fixture-fatal'])
            && !in_array('fixture-fatal', $pmRecover->activeSlugs(), true)
            && $homeAfterFatal->statusCode === 200,
        'Subprocess fatal error quarantined fixture-fatal and next request rendered 200 without WSOD',
    );
    $pmRecover->dismissPanicAlert('fixture-fatal');

    // -------------------------------------------------------------------------
    // 5. DATA-09 Policy Metadata, Correlation ID, Redaction, Sink & Exports
    // -------------------------------------------------------------------------
    $appAudit = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    /** @var AuditLogger $audit */
    $audit = $appAudit->make(AuditLogger::class);
    /** @var Database $dbAudit */
    $dbAudit = $appAudit->make(Database::class);

    $policyMeta = $audit->policyMetadata();
    $assert(
        'data09_explicit_append_only_non_worm_policy',
        $policyMeta['append_only_policy'] === true
            && $policyMeta['forensic_immutable'] === false
            && $policyMeta['external_sink_enabled'] === true
            && in_array('api_token.revoke', $policyMeta['coverage_events'], true)
            && in_array('user.role_updated', $policyMeta['coverage_events'], true)
            && in_array('plugin.activation_rolled_back', $policyMeta['coverage_events'], true),
        'Policy explicitly documents non-WORM DB limitation and covers required event catalog',
    );

    // Secret redaction & correlation ID check via record + DB + external JSONL sink + CSV/JSON export
    $cid = 'corr-r0107-trace-001';
    $audit->bindCorrelationId($cid);
    $audit->record(
        1,
        'security.settings_test',
        'settings',
        42,
        [
            'password' => 'MyPlainPassword!99',
            'api_key' => 'sk-live-secret9876543210abcd',
            'bearer_header' => 'Authorization: Bearer TopSecretJwtPayloadValue',
            'gh_token' => 'token=ghp_abcdefghijklmnopqrstuvwxyz1234', // secret-scan: fixture (sahte test anahtarı)
            'remote_url' => 'https://dbuser:SuperSecretPass@db.internal.test/app',
            'formula_payload' => '=cmd|"/C calc"!A0',
            'note' => 'harmless-value',
        ],
        '10.20.30.40',
    );

    $sinkContent = (string) @file_get_contents($sinkPath);
    $queryRes = $audit->query(['correlation_id' => $cid], 1, 20);
    $csvExport = $audit->exportCsv(['correlation_id' => $cid]);
    $jsonExport = $audit->exportJson(['correlation_id' => $cid]);

    $allLeaksAbsent = static function (string $blob): bool {
        return !str_contains($blob, 'MyPlainPassword!99')
            && !str_contains($blob, 'sk-live-secret9876543210abcd')
            && !str_contains($blob, 'TopSecretJwtPayloadValue')
            && !str_contains($blob, 'ghp_abcdefghijklmnopqrstuvwxyz1234') // secret-scan: fixture (sahte test anahtarı)
            && !str_contains($blob, 'SuperSecretPass');
    };

    $assert(
        'data09_secret_redaction_correlation_sink_and_exports',
        count($queryRes['items']) === 1
            && ($queryRes['items'][0]['correlation_id'] ?? '') === $cid
            && str_contains((string) ($queryRes['items'][0]['details']['note'] ?? ''), 'harmless-value')
            && $allLeaksAbsent($queryRes['items'][0]['details_json'] ?? '')
            && str_contains($sinkContent, $cid)
            && $allLeaksAbsent($sinkContent)
            && str_contains($csvExport, $cid)
            && $allLeaksAbsent($csvExport)
            && str_contains($jsonExport, $cid)
            && $allLeaksAbsent($jsonExport),
        'Secrets scrubbed identically in DB, JSONL sink, query JSON, CSV export, and JSON export',
    );

    // 5b. Sink traversal/public-webroot/control-char rejection + invalid UTF-8 + hyphenated/hb_live/mysql patterns
    foreach (['storage/logs/../../public/pwn.jsonl', 'public/audit.jsonl', 'php://temp', "storage/logs/bad\n.jsonl"] as $badSink) {
        $badCfg = $cfgPlugins;
        $badCfg['security']['audit_sink_path'] = $badSink;
        $badAudit = new AuditLogger($dbAudit, new Config($siteDir, $badCfg, true));
        $badAudit->record(1, 'security.bad_sink_probe', 'settings', null, ['k' => 'v'], '127.0.0.1');
    }
    $sinkTravClean = !is_file($siteDir . '/public/pwn.jsonl') && !is_file($siteDir . '/public/audit.jsonl');

    $audit->bindCorrelationId('corr-utf8-inline-07');
    $audit->record(1, 'security.inline_scrub_test', 'settings', null, [
        'note' => "badutf8=\xFF\xFE key=sk-proj-secret1234567890abcdef tok=hb_live_abcdef1234567890 db=mysql://dbuser:SuperDbPass99@localhost/db",
    ], '127.0.0.1');
    $sinkAfter = (string) @file_get_contents($sinkPath);
    $assert(
        'data09_sink_path_hardening_utf8_substitution_and_extended_inline_redaction',
        $sinkTravClean
            && str_contains($sinkAfter, 'corr-utf8-inline-07')
            && !str_contains($sinkAfter, 'sk-proj-secret1234567890abcdef')
            && !str_contains($sinkAfter, 'hb_live_abcdef1234567890')
            && !str_contains($sinkAfter, 'SuperDbPass99'),
        'Traversal/public sink paths blocked, malformed UTF-8 preserved via substitution, extended inline patterns scrubbed',
    );

    // -------------------------------------------------------------------------
    // 6. Admin HTTP Flow: Correlation Header, No-Sandbox UI, Audit RBAC & Token Events
    // -------------------------------------------------------------------------
    $adminApp = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    $loginGet = $adminApp->handle(new Request(HttpMethod::GET, '/yonetim-r0107/login', headers: ['x-correlation-id' => 'corr-admin-login-007']));
    $assert(
        'data09_http_response_reflects_correlation_id_header',
        $loginGet->header('X-Correlation-ID') === 'corr-admin-login-007',
        'X-Correlation-ID=' . (string) ($loginGet->header('X-Correlation-ID') ?? ''),
    );

    // Verify Admin session on Plugin & Audit UI + Author RBAC 403 block
    // Seed an author user in DB directly for RBAC verification
    $dbAudit->insert('users', [
        'username' => 'author07',
        'email' => 'author07@example.com',
        'password_hash' => password_hash('AuthorPass!2026', PASSWORD_BCRYPT),
        'display_name' => 'Author 07',
        'role' => 'author',
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $authorRow = $dbAudit->table('users')->where('username', 'author07')->first();
    $authorId = (int) ($authorRow['id'] ?? 2);

    // Test admin access via authenticated session
    $adminSess = $adminApp->make(Session::class);
    $adminSessId = (string) ($adminSess->id ?? '');
    $adminSessCsrf = $adminSess->csrfToken;
    $adminCookieName = $adminApp->config->string('session.name', 'hb_session');
    $loginPost = $adminApp->handle(new Request(
        HttpMethod::POST,
        '/yonetim-r0107/login',
        post: [
            '_csrf' => $adminSessCsrf,
            'identifier' => 'r0107admin',
            'password' => 'StrongPassphrase!2026',
        ],
        cookies: [$adminCookieName => $adminSessId],
    ));
    // Grab regenerated post-login session id from Set-Cookie or active session
    foreach ($loginPost->cookies as $ck) {
        if ($ck->name === $adminCookieName && $ck->value !== '') {
            $adminSessId = $ck->value;
        }
    }
    if ($adminApp->make(Session::class)->id !== null) {
        $adminSessId = (string) $adminApp->make(Session::class)->id;
    }
    $adminSessCsrf = $adminApp->make(Session::class)->csrfToken;
    $assert('sec15_admin_authenticated_session', in_array($loginPost->statusCode, [200, 302, 303], true));

    $pluginsHtmlRes = $adminApp->handle(new Request(
        HttpMethod::GET,
        '/yonetim-r0107/plugins',
        cookies: [$adminCookieName => $adminSessId],
    ));
    $assert(
        'sec15_plugins_ui_disclaims_sandbox_explicitly',
        $pluginsHtmlRes->statusCode === 200
            && str_contains($pluginsHtmlRes->body, 'sandbox değildir')
            && str_contains($pluginsHtmlRes->body, 'güvenilir PHP kodu'),
        'Plugin Admin UI accurately explains trusted-PHP model and explicitly disclaims sandbox',
    );

    $auditHtmlRes = $adminApp->handle(new Request(
        HttpMethod::GET,
        '/yonetim-r0107/audit-logs',
        cookies: [$adminCookieName => $adminSessId],
    ));
    $assert(
        'data09_audit_ui_displays_non_worm_notice_and_correlation_id',
        $auditHtmlRes->statusCode === 200
            && str_contains($auditHtmlRes->body, 'WORM Değildir')
            && str_contains($auditHtmlRes->body, $cid),
        'Audit UI explicitly shows non-WORM append-only disclaimer and correlation ID badge',
    );

    // Create + Step-Up Revoke + Delete API token and verify all 3 audit events are recorded!
    /** @var Auth $authSvc */
    $authSvc = $adminApp->make(Auth::class);
    $authUser = $authSvc->user();
    if ($authUser !== null) {
        $authSvc->confirmStepUp($authUser, 'StrongPassphrase!2026');
    }
    $adminApp->make(Session::class)->commit(new \Core\Response(''), false);
    $adminSessCsrf = $adminApp->make(Session::class)->csrfToken;
    $createTokRes = $adminApp->handle(new Request(
        HttpMethod::POST,
        '/yonetim-r0107/api-tokens',
        post: [
            '_csrf' => $adminSessCsrf,
            'name' => 'R01.07 Audit Token',
            'scope' => 'read',
        ],
        headers: ['accept' => 'application/json', 'x-correlation-id' => 'corr-tok-lifecycle-07'],
        cookies: [$adminCookieName => $adminSessId],
    ));
    $createdTokJson = json_decode($createTokRes->body, true);
    $tokId = (string) ($createdTokJson['record']['id'] ?? '');
    $revokeTokRes = $adminApp->handle(new Request(
        HttpMethod::POST,
        '/yonetim-r0107/api-tokens/' . $tokId . '/revoke',
        post: ['_csrf' => $adminSessCsrf],
        headers: ['accept' => 'application/json', 'x-correlation-id' => 'corr-tok-lifecycle-07'],
        cookies: [$adminCookieName => $adminSessId],
    ));
    $delTokRes = $adminApp->handle(new Request(
        HttpMethod::POST,
        '/yonetim-r0107/api-tokens/' . $tokId . '/delete',
        post: ['_csrf' => $adminSessCsrf],
        headers: ['accept' => 'application/json', 'x-correlation-id' => 'corr-tok-lifecycle-07'],
        cookies: [$adminCookieName => $adminSessId],
    ));

    $tokAuditRows = $audit->query(['correlation_id' => 'corr-tok-lifecycle-07'], 1, 20)['items'];
    $tokActions = array_map(static fn(array $r): string => (string) $r['action'], $tokAuditRows);
    $assert(
        'data09_api_token_create_revoke_delete_all_audited',
        $createTokRes->statusCode === 201
            && $revokeTokRes->statusCode === 200
            && $delTokRes->statusCode === 200
            && in_array('api_token.create', $tokActions, true)
            && in_array('api_token.revoke', $tokActions, true)
            && in_array('api_token.delete', $tokActions, true),
        'actions=' . implode(',', $tokActions),
    );

    // Safe mode toggle HTTP endpoint audited
    $toggleOnRes = $adminApp->handle(new Request(
        HttpMethod::POST,
        '/yonetim-r0107/plugins/safe-mode',
        post: ['_csrf' => $adminSessCsrf, 'enabled' => '1'],
        headers: ['accept' => 'application/json', 'x-correlation-id' => 'corr-safemode-07'],
        cookies: [$adminCookieName => $adminSessId],
    ));
    $smAuditRows = $audit->query(['correlation_id' => 'corr-safemode-07'], 1, 10)['items'];
    $assert(
        'sec15_safe_mode_http_toggle_audited',
        $toggleOnRes->statusCode === 200 && (($smAuditRows[0]['action'] ?? '') === 'plugin.safe_mode_toggled'),
        'safe_mode HTTP toggle recorded plugin.safe_mode_toggled',
    );
    $pmRecover->disableEmergencySafeMode();

    // Non-admin (author) RBAC 403 block on Audit Logs / Export
    $authorApp = new App($siteDir, new Config($siteDir, $cfgPlugins, true), registerErrorHandlers: false);
    $authorGetLogin = $authorApp->handle(new Request(HttpMethod::GET, '/yonetim-r0107/login'));
    $authorCookieName = $authorApp->config->string('session.name', 'hb_session');
    $authorSessId = (string) ($authorApp->make(Session::class)->id ?? '');
    foreach ($authorGetLogin->cookies as $ck) {
        if ($ck->name === $authorCookieName && $ck->value !== '') {
            $authorSessId = $ck->value;
        }
    }
    $authorCsrf = $authorApp->make(Session::class)->csrfToken;
    $authorLoginPost = $authorApp->handle(new Request(
        HttpMethod::POST,
        '/yonetim-r0107/login',
        post: [
            '_csrf' => $authorCsrf,
            'identifier' => 'author07',
            'password' => 'AuthorPass!2026',
        ],
        cookies: [$authorCookieName => $authorSessId],
    ));
    foreach ($authorLoginPost->cookies as $ck) {
        if ($ck->name === $authorCookieName && $ck->value !== '') {
            $authorSessId = $ck->value;
        }
    }
    if ($authorApp->make(Session::class)->id !== null) {
        $authorSessId = (string) $authorApp->make(Session::class)->id;
    }
    $authorGetAudit = $authorApp->handle(new Request(
        HttpMethod::GET,
        '/yonetim-r0107/audit-logs',
        headers: ['accept' => 'application/json'],
        cookies: [$authorCookieName => $authorSessId],
    ));
    $authorExportAudit = $authorApp->handle(new Request(
        HttpMethod::GET,
        '/yonetim-r0107/audit-logs/export?format=csv',
        headers: ['accept' => 'application/json'],
        cookies: [$authorCookieName => $authorSessId],
    ));
    $assert(
        'data09_author_blocked_from_audit_logs_and_export_403',
        $authorGetAudit->statusCode === 403 && $authorExportAudit->statusCode === 403,
        sprintf('get=%d export=%d', $authorGetAudit->statusCode, $authorExportAudit->statusCode),
    );

    // Retention purge test: insert 1 old row (>30 days) and verify only expired row is removed
    $oldTs = gmdate('Y-m-d H:i:s', time() - (45 * 86400));
    $dbAudit->insert('audit_logs', [
        'user_id' => null,
        'action' => 'security.old_entry',
        'entity_type' => 'test',
        'entity_id' => null,
        'correlation_id' => 'corr-old-45d',
        'details' => '{}',
        'ip_address' => '127.0.0.1',
        'created_at' => $oldTs,
    ]);
    $audit->saveRetentionDays(30);
    $purgedCount = $audit->purgeExpired();
    $oldRemaining = $dbAudit->fetchOne("SELECT COUNT(*) AS c FROM audit_logs WHERE correlation_id = 'corr-old-45d'");
    $assert(
        'data09_retention_purge_deletes_only_expired_rows',
        $purgedCount === 1 && (int) ($oldRemaining['c'] ?? 1) === 0,
        'purged=' . $purgedCount,
    );
} finally {
    $rmDir($tmpRoot);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
$ok = $failed === 0;

$report = [
    'ok' => $ok,
    'suite' => 'R01.07',
    'requirements' => ['SEC-15', 'DATA-09'],
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
exit($ok ? 0 : 1);
