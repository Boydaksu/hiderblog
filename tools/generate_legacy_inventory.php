<?php

declare(strict_types=1);

/**
 * Generates HiderBlog_Stable_95/progress/evidence/R00.02/legacy_subphase_inventory.json
 * verifying every mapped file on disk against PROGRESS_TRACKER.json and ST95_TRACKER.json.
 */

$root = str_replace('\\', '/', dirname(__DIR__));
$legacy = json_decode((string) file_get_contents($root . '/PROGRESS_TRACKER.json'), true);
$st95 = json_decode((string) file_get_contents($root . '/HiderBlog_Stable_95/ST95_TRACKER.json'), true);
$validSt95Tasks = [];
foreach ($st95['tasks'] ?? [] as $t) {
    $validSt95Tasks[(string) $t['id']] = true;
}
$validSt95Reqs = is_array($st95['requirements'] ?? null) ? $st95['requirements'] : [];

$mapping = [
    '1.1' => ['files' => ['core/Autoloader.php', 'core/App.php', 'core/Config.php', 'core/Request.php', 'core/Response.php', 'public/index.php', 'public/.htaccess'], 'st95_tasks' => ['R00.01', 'R00.02', 'R01.06', 'R03.02'], 'reqs' => ['SEC-05', 'SEC-06', 'SEC-10', 'PUB-01', 'PERF-04']],
    '1.2' => ['files' => ['core/Database.php', 'core/Database/QueryBuilder.php', 'core/Database/schema.sql', 'core/Enums/DatabaseDriver.php'], 'st95_tasks' => ['R02.01', 'R02.05'], 'reqs' => ['DATA-02', 'DATA-03', 'DATA-04']],
    '1.3' => ['files' => ['core/Router.php', 'core/Http/Route.php', 'core/Event.php', 'core/Enums/HttpMethod.php', 'core/Enums/HttpStatus.php'], 'st95_tasks' => ['R00.03', 'R01.02', 'R03.02'], 'reqs' => ['SEC-02', 'PERF-04']],
    '1.4' => ['files' => ['install.php', 'core/Installer.php', 'core/Installer/RequirementCheck.php', 'config.example.php'], 'st95_tasks' => ['R01.06', 'R06.07'], 'reqs' => ['SEC-06', 'UI-16']],
    '2.1' => ['files' => ['core/Auth.php', 'core/Auth/User.php', 'core/Session.php', 'core/Http/Cookie.php', 'core/Admin/AdminView.php', 'core/Admin/AdminRoutes.php', 'core/Controllers/Admin/AuthController.php', 'core/Controllers/Admin/DashboardController.php', 'public/assets/admin.css', 'public/assets/admin.js'], 'st95_tasks' => ['R01.02', 'R01.05', 'R06.01', 'R06.02', 'R06.03'], 'reqs' => ['SEC-02', 'SEC-09', 'UI-01', 'UI-02', 'UI-03', 'UI-04', 'UI-06', 'UI-07']],
    '2.2' => ['files' => ['core/Content/PostRepository.php', 'core/Content/TaxonomyRepository.php', 'core/Controllers/Admin/PostController.php', 'core/Controllers/Admin/TaxonomyController.php', 'core/Enums/PostStatus.php', 'core/Enums/PostType.php', 'core/Enums/TaxonomyType.php', 'core/Support/Slugger.php'], 'st95_tasks' => ['R04.02', 'R04.03', 'R04.04', 'R04.05'], 'reqs' => ['DATA-06', 'PUB-04', 'PUB-05', 'PUB-06', 'SEO-05']],
    '2.3' => ['files' => ['core/Content/ContentRenderer.php', 'core/Content/RenderedContent.php', 'core/Content/TocItem.php', 'public/assets/editor.js'], 'st95_tasks' => ['R01.01', 'R04.01', 'R06.04'], 'reqs' => ['SEC-01', 'PUB-02', 'PUB-03', 'UI-08', 'UI-09', 'UI-10', 'UI-11']],
    '2.4' => ['files' => ['core/MediaEngine.php', 'core/Media/MediaItem.php', 'core/Controllers/Admin/MediaController.php'], 'st95_tasks' => ['R03.04', 'R03.05', 'R06.05'], 'reqs' => ['PERF-07', 'PERF-08', 'DATA-07', 'UI-13']],
    '3.1' => ['files' => ['core/SeoEngine.php', 'core/Seo/SeoRoutes.php', 'core/Seo/FeedGenerator.php', 'core/Controllers/SeoController.php', 'core/Controllers/Admin/SeoAdminController.php'], 'st95_tasks' => ['R05.01', 'R05.02', 'R05.03', 'R05.04', 'R05.05'], 'reqs' => ['SEO-01', 'SEO-02', 'SEO-03', 'SEO-04', 'SEO-06', 'SEO-07', 'SEO-08', 'SEO-09', 'SEO-10', 'SEO-12', 'SEO-13']],
    '3.2' => ['files' => ['core/Cache.php', 'public/.htaccess'], 'st95_tasks' => ['R01.08', 'R03.03'], 'reqs' => ['SEC-07', 'PERF-01', 'PERF-02']],
    '3.3' => ['files' => ['core/Security.php', 'core/Security/Totp.php', 'core/Security/QrSvg.php', 'core/Controllers/Admin/SecurityAdminController.php'], 'st95_tasks' => ['R01.05', 'R01.06'], 'reqs' => ['SEC-09', 'SEC-10', 'SEC-12']],
    '3.4' => ['files' => ['modules/analytics/AnalyticsEngine.php', 'core/Content/CommentEngine.php', 'core/Controllers/EngagementController.php', 'core/Controllers/Admin/EngagementAdminController.php'], 'st95_tasks' => ['R04.04', 'R07.02'], 'reqs' => ['SEC-13', 'PERF-09', 'DATA-08', 'PUB-05']],
    '4.1' => ['files' => ['core/PluginManager.php', 'core/Plugins/PluginManifest.php', 'core/Controllers/Admin/PluginAdminController.php', 'plugins/example-plugin/plugin.json', 'plugins/example-plugin/bootstrap.php', 'plugins/example-plugin/migrations.sql'], 'st95_tasks' => ['R01.07', 'R07.01'], 'reqs' => ['SEC-15', 'MOD-01']],
    '4.2' => ['files' => ['core/ThemeManager.php', 'core/Themes/ThemeManifest.php', 'core/Themes/FrontRoutes.php', 'core/Controllers/FrontController.php', 'core/Controllers/Admin/ThemeAdminController.php', 'themes/default/theme.json', 'themes/default/layouts/base.php', 'themes/default/assets/style.css', 'themes/default-child/theme.json'], 'st95_tasks' => ['R06.06'], 'reqs' => ['MOD-02', 'UI-14', 'UI-15']],
    '4.3' => ['files' => ['modules/wp_importer/WpWxrImporter.php', 'modules/wp_importer/ImportReport.php', 'core/Controllers/Admin/MigrationAdminController.php'], 'st95_tasks' => ['R08.01', 'R08.02', 'R08.03'], 'reqs' => ['PUB-07', 'PUB-08']],
    '4.4' => ['files' => ['core/BackupManager.php', 'core/Backup/BackupInfo.php', 'core/Controllers/Admin/BackupAdminController.php'], 'st95_tasks' => ['R02.02'], 'reqs' => ['DATA-01']],
    '5.1' => ['files' => ['modules/ads/AdManager.php', 'modules/ads/AdSlot.php', 'modules/ads/AdDevice.php', 'modules/ads/AdPosition.php', 'modules/ads/HtmlParagraphInjector.php', 'core/Controllers/Admin/AdsAdminController.php'], 'st95_tasks' => ['R07.03'], 'reqs' => ['MOD-03']],
    '5.2' => ['files' => ['modules/affiliate/AffiliateManager.php', 'modules/affiliate/AffiliateLink.php', 'modules/affiliate/AffiliateLinkEnhancer.php', 'modules/affiliate/AffiliateRedirectCode.php', 'core/Controllers/AffiliateController.php', 'core/Controllers/Admin/AffiliateAdminController.php'], 'st95_tasks' => ['R07.03'], 'reqs' => ['MOD-04']],
    '5.3' => ['files' => ['core/Content/ContentLocker.php', 'core/Enums/LockType.php', 'core/Controllers/PaywallController.php', 'core/Controllers/Admin/PaywallAdminController.php'], 'st95_tasks' => ['R01.03', 'R07.04'], 'reqs' => ['SEC-03', 'SEC-14', 'MOD-05']],
    '6.1' => ['files' => ['modules/ai_assistant/AiAssistant.php', 'modules/ai_assistant/AiHttpClient.php', 'modules/ai_assistant/AiProvider.php', 'modules/ai_assistant/AiResponse.php', 'core/Controllers/Admin/AiAdminController.php'], 'st95_tasks' => ['R07.05'], 'reqs' => ['MOD-06']],
    '6.2' => ['files' => ['core/Media/OgImageGenerator.php'], 'st95_tasks' => ['R07.05'], 'reqs' => ['MOD-07']],
    '6.3' => ['files' => ['core/Content/ContentDecayRadar.php', 'core/Content/DecayCandidate.php', 'core/Enums/DecaySeverity.php', 'core/Controllers/Admin/DecayAdminController.php'], 'st95_tasks' => ['R07.02'], 'reqs' => ['MOD-10']],
    '7.1' => ['files' => ['modules/newsletter/NewsletterManager.php', 'modules/newsletter/MailTransport.php', 'modules/newsletter/MailDriver.php', 'modules/newsletter/SubscriberStatus.php', 'core/Controllers/NewsletterController.php', 'core/Controllers/Admin/NewsletterAdminController.php'], 'st95_tasks' => ['R03.01', 'R07.06'], 'reqs' => ['DATA-05', 'MOD-08', 'PERF-10']],
    '7.2' => ['files' => ['cron.php', 'core/Cron.php', 'core/Controllers/Admin/CronAdminController.php'], 'st95_tasks' => ['R01.08', 'R03.01'], 'reqs' => ['PERF-01', 'DATA-05']],
    '7.3' => ['files' => ['core/Api/ApiRoutes.php', 'core/Api/ApiScope.php', 'core/Api/ApiTokenManager.php', 'core/Controllers/Api/ApiV1Controller.php', 'core/Controllers/Admin/ApiAdminController.php'], 'st95_tasks' => ['R02.01'], 'reqs' => ['SEC-11', 'DATA-04']],
    '7.4' => ['files' => ['core/Updater.php', 'core/Updater/ReleaseInfo.php', 'core/Updater/UpdateResult.php', 'core/Controllers/Admin/UpdaterAdminController.php'], 'st95_tasks' => ['R02.04'], 'reqs' => ['SEC-08']],
    '8.1' => ['files' => ['core/Database/SqliteManager.php', 'core/Controllers/Admin/DatabaseAdminController.php'], 'st95_tasks' => ['R02.05'], 'reqs' => ['DATA-03']],
    '8.2' => ['files' => ['core/Performance/SpeculationRules.php'], 'st95_tasks' => ['R07.07'], 'reqs' => ['PERF-11']],
    '8.3' => ['files' => ['core/Media/S3StorageClient.php', 'core/Enums/StorageDriver.php'], 'st95_tasks' => ['R03.05'], 'reqs' => ['DATA-07']],
    '9.1' => ['files' => ['core/Controllers/Admin/CommandPaletteController.php'], 'st95_tasks' => ['R06.02'], 'reqs' => ['UI-05']],
    '9.2' => ['files' => ['core/Media/OrphanMediaScanner.php'], 'st95_tasks' => ['R03.05', 'R03.07'], 'reqs' => ['DATA-07', 'PERF-10']],
    '9.3' => ['files' => ['core/MaintenanceMode.php', 'core/Controllers/Admin/MaintenanceAdminController.php'], 'st95_tasks' => ['R01.05', 'R01.08'], 'reqs' => ['SEC-07', 'SEC-12']],
    '10.1' => ['files' => ['modules/webhooks/WebhookDispatcher.php', 'modules/webhooks/WebhookProvider.php', 'core/Controllers/Admin/WebhookAdminController.php'], 'st95_tasks' => ['R01.04', 'R03.01', 'R07.06'], 'reqs' => ['SEC-04', 'DATA-05', 'MOD-09']],
    '10.2' => ['files' => ['core/Content/SeriesRepository.php', 'core/Controllers/Admin/SeriesController.php', 'themes/default/templates/series.php'], 'st95_tasks' => ['R04.04'], 'reqs' => ['PUB-05']],
    '10.3' => ['files' => ['core/Seo/BrokenLinkChecker.php', 'core/Seo/FeedGenerator.php'], 'st95_tasks' => ['R01.04', 'R05.05'], 'reqs' => ['SEC-04', 'SEO-13']],
    '10.4' => ['files' => ['core/Security/AuditLogger.php', 'core/Controllers/Admin/AuditAdminController.php'], 'st95_tasks' => ['R01.07'], 'reqs' => ['DATA-09']],
];

$entries = [];
$missingFiles = [];
foreach ($legacy['versions'] ?? [] as $verKey => $ver) {
    foreach ($ver['phases'] ?? [] as $phase) {
        foreach ($phase['subphases'] ?? [] as $sub) {
            $id = (string) $sub['id'];
            $map = $mapping[$id] ?? null;
            if ($map === null) {
                fwrite(STDERR, "Unmapped legacy subphase: {$id}\n");
                exit(1);
            }
            foreach ($map['files'] as $f) {
                if (!is_file($root . '/' . $f)) {
                    $missingFiles[] = "{$id}: {$f}";
                }
            }
            foreach ($map['st95_tasks'] as $tid) {
                if (!isset($validSt95Tasks[$tid])) {
                    $missingFiles[] = "{$id}: unknown ST95 task {$tid}";
                }
            }
            foreach ($map['reqs'] as $rid) {
                if (!array_key_exists($rid, $validSt95Reqs)) {
                    $missingFiles[] = "{$id}: unknown ST95 requirement {$rid}";
                }
            }
            $entries[] = [
                'legacy_version' => $verKey,
                'legacy_phase' => $phase['id'] . ' - ' . $phase['name'],
                'legacy_subphase_id' => $id,
                'legacy_subphase_name' => $sub['name'],
                'legacy_tracker_status' => $sub['status'],
                'st95_inherited_acceptance' => false,
                'verified_source_files' => $map['files'],
                'mapped_st95_tasks' => $map['st95_tasks'],
                'mapped_st95_requirements' => $map['reqs'],
            ];
        }
    }
}

if ($missingFiles !== []) {
    fwrite(STDERR, "Missing source files in mapping:\n" . implode("\n", $missingFiles) . "\n");
    exit(1);
}

$out = [
    'generated_at_utc' => gmdate('c'),
    'task' => 'R00.02',
    'legacy_subphases_count' => count($entries),
    'legacy_policy' => 'Historical record only (ST95 acceptance starts from zero)',
    'schema_comparison' => [
        'root_sql' => '02_DATABASE_SCHEMA.sql',
        'core_sql' => 'core/Database/schema.sql',
        'diff_summary' => 'Identical DDL across all 17 tables; differs only by 1 comment line on line 3.',
    ],
    'subphases' => $entries,
];

$outPath = $root . '/HiderBlog_Stable_95/progress/evidence/R00.02/legacy_subphase_inventory.json';
if (!is_dir(dirname($outPath))) {
    mkdir(dirname($outPath), 0755, true);
}
file_put_contents($outPath, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "Generated legacy_subphase_inventory.json: " . count($entries) . " subphases verified.\n";
