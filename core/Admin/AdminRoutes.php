<?php

declare(strict_types=1);

namespace Core\Admin;

use Core\App;
use Core\Auth;
use Core\Controllers\Admin\AdsAdminController;
use Core\Controllers\Admin\AffiliateAdminController;
use Core\Controllers\Admin\AiAdminController;
use Core\Controllers\Admin\ApiAdminController;
use Core\Controllers\Admin\AuditAdminController;
use Core\Controllers\Admin\AuthController;
use Core\Controllers\Admin\BackupAdminController;
use Core\Controllers\Admin\CalendarAdminController;
use Core\Controllers\Admin\CommandPaletteController;
use Core\Controllers\Admin\ContactAdminController;
use Core\Controllers\Admin\CronAdminController;
use Core\Controllers\Admin\DashboardController;
use Core\Controllers\Admin\DatabaseAdminController;
use Core\Controllers\Admin\DecayAdminController;
use Core\Controllers\Admin\EngagementAdminController;
use Core\Controllers\Admin\LogAdminController;
use Core\Controllers\Admin\MaintenanceAdminController;
use Core\Controllers\Admin\MediaController;
use Core\Controllers\Admin\MenuAdminController;
use Core\Controllers\Admin\MigrationAdminController;
use Core\Controllers\Admin\NewsletterAdminController;
use Core\Controllers\Admin\PaywallAdminController;
use Core\Controllers\Admin\PluginAdminController;
use Core\Controllers\Admin\PostController;
use Core\Controllers\Admin\SecurityAdminController;
use Core\Controllers\Admin\SeoAdminController;
use Core\Controllers\Admin\SeriesController;
use Core\Controllers\Admin\SettingsAdminController;
use Core\Controllers\Admin\TaxonomyController;
use Core\Controllers\Admin\ThemeAdminController;
use Core\Controllers\Admin\UpdaterAdminController;
use Core\Controllers\Admin\UserAdminController;
use Core\Controllers\Admin\WebhookAdminController;
use Core\Enums\UserRole;
use Core\Modules\ModuleRegistry;
use Core\Router;

/**
 * Registers all core Admin Panel routes under the configured secret admin URL path.
 */
final class AdminRoutes
{
    public static function register(Router $router, App $app): void
    {
        /** @var Auth $auth */
        $auth = $app->make(Auth::class);

        $baseMiddlewares = [
            $auth->sessionMiddleware(),
            $auth->requireCsrfMiddleware(),
        ];

        $authMiddleware = [$auth->requireAuthMiddleware()];
        $editorMiddleware = [
            $auth->requireAuthMiddleware(),
            $auth->requireRoleMiddleware(UserRole::EDITOR),
        ];
        $adminOnlyMiddleware = [
            $auth->requireAuthMiddleware(),
            $auth->requireRoleMiddleware(UserRole::ADMIN),
        ];

        /** @var ModuleRegistry $modules */
        $modules = $app->make(ModuleRegistry::class);

        $router->adminGroup($app->config, static function (Router $r) use ($authMiddleware, $editorMiddleware, $adminOnlyMiddleware, $modules): void {
            // Public authentication & 2FA challenge endpoints under secret admin path
            $r->get('/login', [AuthController::class, 'showLogin'], 'login');
            $r->post('/login', [AuthController::class, 'login'], 'login.post');
            $r->get('/2fa', [AuthController::class, 'showTwoFactor'], '2fa');
            $r->post('/2fa', [AuthController::class, 'verifyTwoFactor'], '2fa.verify');
            $r->get('/forgot-password', [AuthController::class, 'showForgotPassword'], 'forgot_password');
            $r->post('/forgot-password', [AuthController::class, 'requestPasswordReset'], 'forgot_password.post');
            $r->get('/reset-password', [AuthController::class, 'showResetPassword'], 'reset_password');
            $r->post('/reset-password', [AuthController::class, 'completePasswordReset'], 'reset_password.post');

            // Protected admin endpoints
            $r->post('/logout', [AuthController::class, 'logout'], 'logout', $authMiddleware);
            $r->get('/', [DashboardController::class, 'index'], 'dashboard', $authMiddleware);
            $r->get('/dashboard', [DashboardController::class, 'index'], 'dashboard.alias', $authMiddleware);
            $r->get('/command-palette/items', [CommandPaletteController::class, 'items'], 'command_palette.items', $authMiddleware);
            $r->post('/cache/purge', [DashboardController::class, 'purgeCache'], 'cache.purge', $editorMiddleware);

            // Posts CRUD + Revisions + i18n
            $r->get('/posts', [PostController::class, 'indexPosts'], 'posts.index', $authMiddleware);
            $r->get('/posts/create', [PostController::class, 'createPost'], 'posts.create', $authMiddleware);
            $r->post('/posts/bulk', [PostController::class, 'bulkPosts'], 'posts.bulk', $authMiddleware);
            $r->post('/posts', [PostController::class, 'storePost'], 'posts.store', $authMiddleware);
            $r->get('/posts/{id:\d+}/edit', [PostController::class, 'edit'], 'posts.edit', $authMiddleware);
            $r->post('/posts/{id:\d+}', [PostController::class, 'update'], 'posts.update', $authMiddleware);
            $r->post('/posts/{id:\d+}/trash', [PostController::class, 'trash'], 'posts.trash', $authMiddleware);
            $r->post('/posts/{id:\d+}/restore', [PostController::class, 'restore'], 'posts.restore', $authMiddleware);
            $r->post('/posts/{id:\d+}/delete', [PostController::class, 'destroy'], 'posts.delete', $authMiddleware);
            $r->get('/posts/{id:\d+}/revisions/{revId:\d+}/diff', [PostController::class, 'diffRevision'], 'posts.revisions.diff', $authMiddleware);
            $r->post('/posts/{id:\d+}/revisions/{revId:\d+}/restore', [PostController::class, 'restoreRevision'], 'posts.revisions.restore', $authMiddleware);
            $r->post('/posts/{id:\d+}/autosave', [PostController::class, 'autosave'], 'posts.autosave', $authMiddleware);

            // Pages CRUD + Revisions + i18n
            $r->get('/pages', [PostController::class, 'indexPages'], 'pages.index', $authMiddleware);
            $r->get('/pages/create', [PostController::class, 'createPage'], 'pages.create', $authMiddleware);
            $r->post('/pages/bulk', [PostController::class, 'bulkPages'], 'pages.bulk', $authMiddleware);
            $r->post('/pages', [PostController::class, 'storePage'], 'pages.store', $authMiddleware);
            $r->get('/pages/{id:\d+}/edit', [PostController::class, 'edit'], 'pages.edit', $authMiddleware);
            $r->post('/pages/{id:\d+}', [PostController::class, 'update'], 'pages.update', $authMiddleware);
            $r->post('/pages/{id:\d+}/trash', [PostController::class, 'trash'], 'pages.trash', $authMiddleware);
            $r->post('/pages/{id:\d+}/restore', [PostController::class, 'restore'], 'pages.restore', $authMiddleware);
            $r->post('/pages/{id:\d+}/delete', [PostController::class, 'destroy'], 'pages.delete', $authMiddleware);
            $r->get('/pages/{id:\d+}/revisions/{revId:\d+}/diff', [PostController::class, 'diffRevision'], 'pages.revisions.diff', $authMiddleware);
            $r->post('/pages/{id:\d+}/revisions/{revId:\d+}/restore', [PostController::class, 'restoreRevision'], 'pages.revisions.restore', $authMiddleware);
            $r->post('/pages/{id:\d+}/autosave', [PostController::class, 'autosave'], 'pages.autosave', $authMiddleware);

            // Editorial Calendar & One-Click Review Approval
            $r->get('/calendar', [CalendarAdminController::class, 'index'], 'calendar.index', $authMiddleware);
            $r->post('/calendar/posts/{id:\d+}/status', [CalendarAdminController::class, 'transitionStatus'], 'calendar.status', $editorMiddleware);

            // Hybrid Editor server-side preview + Zero-JS TOC & Smart Internal Links
            $r->post('/editor/preview', [PostController::class, 'preview'], 'editor.preview', $authMiddleware);
            $r->post('/editor/internal-links', [SeoAdminController::class, 'suggestInternalLinks'], 'editor.internal_links', $authMiddleware);

            // Categories & Tags CRUD (Editor/Admin)
            $r->get('/taxonomies', [TaxonomyController::class, 'index'], 'taxonomies.index', $editorMiddleware);
            $r->post('/taxonomies', [TaxonomyController::class, 'store'], 'taxonomies.store', $editorMiddleware);
            $r->post('/taxonomies/{id:\d+}', [TaxonomyController::class, 'update'], 'taxonomies.update', $editorMiddleware);
            $r->post('/taxonomies/{id:\d+}/delete', [TaxonomyController::class, 'destroy'], 'taxonomies.delete', $editorMiddleware);

            // Primary navigation menu (Editor/Admin)
            $r->get('/menus', [MenuAdminController::class, 'index'], 'menus.index', $editorMiddleware);
            $r->post('/menus', [MenuAdminController::class, 'save'], 'menus.save', $editorMiddleware);

            // Post Series / Guide Mode CRUD (Editor/Admin)
            $r->get('/series', [SeriesController::class, 'index'], 'series.index', $editorMiddleware);
            $r->post('/series', [SeriesController::class, 'store'], 'series.store', $editorMiddleware);
            $r->post('/series/{id:\d+}', [SeriesController::class, 'update'], 'series.update', $editorMiddleware);
            $r->post('/series/{id:\d+}/delete', [SeriesController::class, 'destroy'], 'series.delete', $editorMiddleware);

            // Media Library (WebP/AVIF + srcset + S3/R2 Offload + Orphan Cleaner)
            $r->get('/media', [MediaController::class, 'index'], 'media.index', $authMiddleware);
            $r->post('/media/upload', [MediaController::class, 'upload'], 'media.upload', $authMiddleware);
            $r->get('/media/orphans', [MediaController::class, 'orphans'], 'media.orphans', $adminOnlyMiddleware);
            $r->post('/media/orphans/purge', [MediaController::class, 'purgeOrphans'], 'media.orphans.purge', $adminOnlyMiddleware);
            if ($modules->enabled('s3')) {
                $r->post('/media/storage/settings', [MediaController::class, 'saveStorageSettings'], 'media.storage.settings', $adminOnlyMiddleware);
                $r->post('/media/storage/test', [MediaController::class, 'testStorage'], 'media.storage.test', $adminOnlyMiddleware);
                $r->post('/media/storage/offload', [MediaController::class, 'offloadLocal'], 'media.storage.offload', $adminOnlyMiddleware);
            }
            $r->post('/media/{id:\d+}', [MediaController::class, 'update'], 'media.update', $editorMiddleware);
            $r->post('/media/{id:\d+}/delete', [MediaController::class, 'destroy'], 'media.delete', $editorMiddleware);

            // 2026 SEO & GEO, 301/410 Redirects & 404 Hunter (Editor/Admin)
            $r->get('/seo', [SeoAdminController::class, 'index'], 'seo.index', $editorMiddleware);
            $r->post('/seo/settings', [SeoAdminController::class, 'saveSettings'], 'seo.settings', $editorMiddleware);
            $r->post('/seo/redirects', [SeoAdminController::class, 'storeRedirect'], 'seo.redirects.store', $editorMiddleware);
            $r->post('/seo/redirects/{id:\d+}/delete', [SeoAdminController::class, 'deleteRedirect'], 'seo.redirects.delete', $editorMiddleware);
            $r->post('/seo/404/{id:\d+}/redirect', [SeoAdminController::class, 'convert404'], 'seo.404.convert', $editorMiddleware);
            $r->post('/seo/404/{id:\d+}/delete', [SeoAdminController::class, 'delete404'], 'seo.404.delete', $editorMiddleware);
            if ($modules->enabled('og_image')) {
                $r->post('/seo/og-settings', [SeoAdminController::class, 'saveOgSettings'], 'seo.og.settings', $editorMiddleware);
                $r->post('/seo/og-purge', [SeoAdminController::class, 'purgeOgCache'], 'seo.og.purge', $editorMiddleware);
                $r->get('/seo/og-preview.png', [SeoAdminController::class, 'ogPreview'], 'seo.og.preview', $editorMiddleware);
            }
            if ($modules->enabled('speculation')) {
                $r->post('/seo/speculation-settings', [SeoAdminController::class, 'saveSpeculationSettings'], 'seo.speculation.settings', $editorMiddleware);
            }
            $r->post('/seo/broken-links/scan', [SeoAdminController::class, 'scanBrokenLinks'], 'seo.broken_links.scan', $editorMiddleware);
            $r->post('/seo/broken-links/replace', [SeoAdminController::class, 'replaceBrokenLink'], 'seo.broken_links.replace', $editorMiddleware);
            $r->post('/seo/broken-links/dismiss', [SeoAdminController::class, 'dismissBrokenLink'], 'seo.broken_links.dismiss', $editorMiddleware);

            // Security Shield: 2FA TOTP, Core Integrity Monitor & CSP/HSTS Headers (Admin)
            $r->get('/security', [SecurityAdminController::class, 'index'], 'security.index', $adminOnlyMiddleware);
            $r->post('/security/step-up', [SecurityAdminController::class, 'confirmStepUp'], 'security.step_up', $authMiddleware);
            $r->post('/security/2fa/enable', [SecurityAdminController::class, 'enableTotp'], 'security.2fa.enable', $adminOnlyMiddleware);
            $r->post('/security/2fa/disable', [SecurityAdminController::class, 'disableTotp'], 'security.2fa.disable', $adminOnlyMiddleware);
            $r->post('/security/2fa/recovery-codes', [SecurityAdminController::class, 'regenerateRecoveryCodes'], 'security.2fa.recovery', $adminOnlyMiddleware);
            $r->post('/security/sessions/revoke', [SecurityAdminController::class, 'revokeSessions'], 'security.sessions.revoke', $authMiddleware);
            $r->post('/security/integrity/refresh', [SecurityAdminController::class, 'refreshIntegrity'], 'security.integrity.refresh', $adminOnlyMiddleware);
            $r->post('/security/headers', [SecurityAdminController::class, 'saveHeaders'], 'security.headers', $adminOnlyMiddleware);

            // Cookieless Analytics & Spam-Protected Comment Moderation
            if ($modules->enabled('analytics')) {
                $r->get('/analytics', [EngagementAdminController::class, 'analyticsIndex'], 'analytics.index', $authMiddleware);
            }
            $r->get('/comments', [EngagementAdminController::class, 'commentsIndex'], 'comments.index', $editorMiddleware);
            $r->post('/comments/{id:\d+}/status', [EngagementAdminController::class, 'updateCommentStatus'], 'comments.status', $editorMiddleware);
            $r->post('/comments/{id:\d+}/delete', [EngagementAdminController::class, 'deleteComment'], 'comments.delete', $editorMiddleware);
            $r->post('/comments/settings', [EngagementAdminController::class, 'saveCommentSettings'], 'comments.settings', $adminOnlyMiddleware);

            // Plugin Manager & Panic Shield (Admin)
            if ($modules->enabled('plugins')) {
                $r->get('/plugins', [PluginAdminController::class, 'index'], 'plugins.index', $adminOnlyMiddleware);
                $r->post('/plugins/safe-mode', [PluginAdminController::class, 'toggleSafeMode'], 'plugins.safe_mode', $adminOnlyMiddleware);
                $r->post('/plugins/{slug:[a-z0-9\-_]+}/activate', [PluginAdminController::class, 'activate'], 'plugins.activate', $adminOnlyMiddleware);
                $r->post('/plugins/{slug:[a-z0-9\-_]+}/deactivate', [PluginAdminController::class, 'deactivate'], 'plugins.deactivate', $adminOnlyMiddleware);
                $r->post('/plugins/{slug:[a-z0-9\-_]+}/dismiss-panic', [PluginAdminController::class, 'dismissPanic'], 'plugins.dismiss_panic', $adminOnlyMiddleware);
            }

            // Themes & Child-Theme Switcher (Admin)
            $r->get('/themes', [ThemeAdminController::class, 'index'], 'themes.index', $adminOnlyMiddleware);
            $r->post('/themes/{slug:[a-z0-9\-_]+}/activate', [ThemeAdminController::class, 'activate'], 'themes.activate', $adminOnlyMiddleware);
            $r->post('/themes/appearance', [ThemeAdminController::class, 'saveAppearance'], 'themes.appearance', $adminOnlyMiddleware);

            // WordPress WXR (.xml) Migration Engine (Admin)
            if ($modules->enabled('wp_import')) {
                $r->get('/import', [MigrationAdminController::class, 'index'], 'import.index', $adminOnlyMiddleware);
                $r->get('/import/report', [MigrationAdminController::class, 'report'], 'import.report', $adminOnlyMiddleware);
                $r->post('/import/wordpress', [MigrationAdminController::class, 'importWordpress'], 'import.wordpress', $adminOnlyMiddleware);
                $r->post('/import/jobs/{id:\d+}/step', [MigrationAdminController::class, 'step'], 'import.step', $adminOnlyMiddleware);
            }

            // One-Click Backup (.sql + uploads/ -> .zip) (Admin)
            $r->get('/backups', [BackupAdminController::class, 'index'], 'backups.index', $adminOnlyMiddleware);
            $r->post('/backups/create', [BackupAdminController::class, 'create'], 'backups.create', $adminOnlyMiddleware);
            $r->post('/backups/schedule', [BackupAdminController::class, 'saveSchedule'], 'backups.schedule', $adminOnlyMiddleware);
            $r->get('/backups/{file:[a-zA-Z0-9._\-]+}/download', [BackupAdminController::class, 'download'], 'backups.download', $adminOnlyMiddleware);
            $r->post('/backups/{file:[a-zA-Z0-9._\-]+}/delete', [BackupAdminController::class, 'destroy'], 'backups.delete', $adminOnlyMiddleware);
            $r->post('/backups/upload', [BackupAdminController::class, 'upload'], 'backups.upload', $adminOnlyMiddleware);
            $r->post('/backups/{file:[a-zA-Z0-9._\-]+}/verify', [BackupAdminController::class, 'verify'], 'backups.verify', $adminOnlyMiddleware);
            $r->post('/backups/{file:[a-zA-Z0-9._\-]+}/restore', [BackupAdminController::class, 'restore'], 'backups.restore', $adminOnlyMiddleware);

            // SQLite Zero-Configuration (WAL) Health & Maintenance (Admin)
            $r->get('/database', [DatabaseAdminController::class, 'index'], 'database.index', $adminOnlyMiddleware);
            $r->post('/database/migrate', [DatabaseAdminController::class, 'migrate'], 'database.migrate', $adminOnlyMiddleware);
            $r->post('/database/checkpoint', [DatabaseAdminController::class, 'checkpoint'], 'database.checkpoint', $adminOnlyMiddleware);
            $r->post('/database/vacuum', [DatabaseAdminController::class, 'vacuum'], 'database.vacuum', $adminOnlyMiddleware);
            $r->post('/database/optimize', [DatabaseAdminController::class, 'optimize'], 'database.optimize', $adminOnlyMiddleware);
            $r->post('/database/integrity', [DatabaseAdminController::class, 'integrity'], 'database.integrity', $adminOnlyMiddleware);
            $r->get('/database/export-sqlite', [DatabaseAdminController::class, 'exportSqlite'], 'database.export_sqlite', $adminOnlyMiddleware);

            // Smart Ad Manager: Paragraph-level & Device-Targeted Ad Slots (Admin)
            if ($modules->enabled('ads')) {
                $r->get('/ads', [AdsAdminController::class, 'index'], 'ads.index', $adminOnlyMiddleware);
                $r->post('/ads', [AdsAdminController::class, 'store'], 'ads.store', $adminOnlyMiddleware);
                $r->post('/ads/settings', [AdsAdminController::class, 'saveSettings'], 'ads.settings', $adminOnlyMiddleware);
                $r->post('/ads/preview', [AdsAdminController::class, 'preview'], 'ads.preview', $adminOnlyMiddleware);
                $r->post('/ads/{id:\d+}', [AdsAdminController::class, 'update'], 'ads.update', $adminOnlyMiddleware);
                $r->post('/ads/{id:\d+}/toggle', [AdsAdminController::class, 'toggle'], 'ads.toggle', $adminOnlyMiddleware);
                $r->post('/ads/{id:\d+}/delete', [AdsAdminController::class, 'destroy'], 'ads.delete', $adminOnlyMiddleware);
            }

            // Affiliate Link Cloaking (/go/) & Click Tracking (Editor/Admin; settings Admin-only)
            if ($modules->enabled('affiliate')) {
                $r->get('/affiliate', [AffiliateAdminController::class, 'index'], 'affiliate.index', $editorMiddleware);
                $r->get('/affiliate/export', [AffiliateAdminController::class, 'export'], 'affiliate.export', $editorMiddleware);
                $r->post('/affiliate/check-health', [AffiliateAdminController::class, 'checkHealth'], 'affiliate.check_health', $editorMiddleware);
                $r->post('/affiliate', [AffiliateAdminController::class, 'store'], 'affiliate.store', $editorMiddleware);
                $r->post('/affiliate/settings', [AffiliateAdminController::class, 'saveSettings'], 'affiliate.settings', $adminOnlyMiddleware);
                $r->post('/affiliate/{id:\d+}', [AffiliateAdminController::class, 'update'], 'affiliate.update', $editorMiddleware);
                $r->post('/affiliate/{id:\d+}/reset', [AffiliateAdminController::class, 'resetClicks'], 'affiliate.reset', $editorMiddleware);
                $r->post('/affiliate/{id:\d+}/delete', [AffiliateAdminController::class, 'destroy'], 'affiliate.delete', $editorMiddleware);
            }

            // Content Lock (Lead Capture & Paywall) Settings & Leads (Admin)
            if ($modules->enabled('paywall')) {
                $r->get('/paywall', [PaywallAdminController::class, 'index'], 'paywall.index', $adminOnlyMiddleware);
                $r->post('/paywall/settings', [PaywallAdminController::class, 'saveSettings'], 'paywall.settings', $adminOnlyMiddleware);
                $r->post('/paywall/leads/{id:\d+}/delete', [PaywallAdminController::class, 'deleteLead'], 'paywall.leads.delete', $adminOnlyMiddleware);
            }

            // BYOK AI Assistant: Gemini, OpenAI & Claude (Admin config; Authors/Editors can generate in editor)
            if ($modules->enabled('ai')) {
                $r->get('/ai', [AiAdminController::class, 'index'], 'ai.index', $adminOnlyMiddleware);
                $r->post('/ai/settings', [AiAdminController::class, 'saveSettings'], 'ai.settings', $adminOnlyMiddleware);
                $r->post('/ai/test', [AiAdminController::class, 'testConnection'], 'ai.test', $adminOnlyMiddleware);
                $r->post('/ai/generate', [AiAdminController::class, 'generate'], 'ai.generate', $authMiddleware);
            }

            // Content Decay Radar: 6–12+ Month Stale Posts & Traffic Decline Monitor
            if ($modules->enabled('decay')) {
                $r->get('/content-decay', [DecayAdminController::class, 'index'], 'decay.index', $editorMiddleware);
                $r->post('/content-decay/{id:\d+}/refresh', [DecayAdminController::class, 'refreshPost'], 'decay.refresh', $editorMiddleware);
                $r->post('/content-decay/settings', [DecayAdminController::class, 'saveSettings'], 'decay.settings', $adminOnlyMiddleware);
            }

            // Built-in Newsletter & Hourly-Batched SMTP/SES/Resend Queue
            if ($modules->enabled('newsletter')) {
                $r->get('/newsletter', [NewsletterAdminController::class, 'index'], 'newsletter.index', $editorMiddleware);
                $r->post('/newsletter/campaign', [NewsletterAdminController::class, 'enqueueCampaign'], 'newsletter.campaign', $editorMiddleware);
                $r->post('/newsletter/digest', [NewsletterAdminController::class, 'enqueueDigest'], 'newsletter.digest', $editorMiddleware);
                $r->post('/newsletter/process', [NewsletterAdminController::class, 'processBatch'], 'newsletter.process', $editorMiddleware);
                $r->post('/newsletter/retry-failed', [NewsletterAdminController::class, 'retryFailed'], 'newsletter.retry', $editorMiddleware);
                $r->post('/newsletter/purge-sent', [NewsletterAdminController::class, 'purgeSent'], 'newsletter.purge', $editorMiddleware);
                $r->post('/newsletter/test', [NewsletterAdminController::class, 'sendTest'], 'newsletter.test', $editorMiddleware);
                $r->post('/newsletter/subscribers', [NewsletterAdminController::class, 'addSubscriber'], 'newsletter.subscribers.add', $editorMiddleware);
                $r->post('/newsletter/subscribers/{id:\d+}/status', [NewsletterAdminController::class, 'updateSubscriberStatus'], 'newsletter.subscribers.status', $editorMiddleware);
                $r->post('/newsletter/subscribers/{id:\d+}/delete', [NewsletterAdminController::class, 'deleteSubscriber'], 'newsletter.subscribers.delete', $editorMiddleware);
                $r->post('/newsletter/settings', [NewsletterAdminController::class, 'saveSettings'], 'newsletter.settings', $adminOnlyMiddleware);
            }

            // Hybrid Cron System (CLI + Pseudo-Cron + Secret Webhook) (Admin)
            $r->get('/cron', [CronAdminController::class, 'index'], 'cron.index', $adminOnlyMiddleware);
            $r->post('/cron/run', [CronAdminController::class, 'runNow'], 'cron.run', $adminOnlyMiddleware);
            $r->post('/cron/settings', [CronAdminController::class, 'saveSettings'], 'cron.settings', $adminOnlyMiddleware);
            $r->post('/cron/rotate-token', [CronAdminController::class, 'rotateToken'], 'cron.rotate_token', $adminOnlyMiddleware);
            $r->post('/cron/jobs/{id:\d+}/retry', [CronAdminController::class, 'retryJob'], 'cron.jobs.retry', $adminOnlyMiddleware);

            // Headless REST API v1 Bearer Token Manager (Admin)
            if ($modules->enabled('api')) {
                $r->get('/api-tokens', [ApiAdminController::class, 'index'], 'api.index', $adminOnlyMiddleware);
                $r->post('/api-tokens', [ApiAdminController::class, 'createToken'], 'api.create', $adminOnlyMiddleware);
                $r->post('/api-tokens/settings', [ApiAdminController::class, 'saveSettings'], 'api.settings', $adminOnlyMiddleware);
                $r->post('/api-tokens/{id:[a-f0-9]+}/revoke', [ApiAdminController::class, 'revokeToken'], 'api.revoke', $adminOnlyMiddleware);
                $r->post('/api-tokens/{id:[a-f0-9]+}/delete', [ApiAdminController::class, 'deleteToken'], 'api.delete', $adminOnlyMiddleware);
            }

            // One-Click Self-Updater via GitHub Releases (Admin)
            if ($modules->enabled('updater')) {
                $r->get('/updates', [UpdaterAdminController::class, 'index'], 'updates.index', $adminOnlyMiddleware);
                $r->post('/updates/check', [UpdaterAdminController::class, 'check'], 'updates.check', $adminOnlyMiddleware);
                $r->post('/updates/apply', [UpdaterAdminController::class, 'apply'], 'updates.apply', $adminOnlyMiddleware);
                $r->post('/updates/settings', [UpdaterAdminController::class, 'saveSettings'], 'updates.settings', $adminOnlyMiddleware);
            }

            // SEO-Friendly Maintenance Mode (503) + Secret Preview Links (Admin)
            $r->get('/maintenance', [MaintenanceAdminController::class, 'index'], 'maintenance.index', $adminOnlyMiddleware);
            $r->post('/maintenance/settings', [MaintenanceAdminController::class, 'saveSettings'], 'maintenance.settings', $adminOnlyMiddleware);
            $r->post('/maintenance/toggle', [MaintenanceAdminController::class, 'toggle'], 'maintenance.toggle', $adminOnlyMiddleware);
            $r->post('/maintenance/preview-token', [MaintenanceAdminController::class, 'createPreviewToken'], 'maintenance.preview', $adminOnlyMiddleware);
            $r->post('/maintenance/revoke-preview', [MaintenanceAdminController::class, 'revokePreview'], 'maintenance.revoke', $adminOnlyMiddleware);

            // Webhook & Social Media Autopilot (Discord, Slack, Telegram, n8n/Make) (Admin)
            if ($modules->enabled('webhooks')) {
                $r->get('/webhooks', [WebhookAdminController::class, 'index'], 'webhooks.index', $adminOnlyMiddleware);
                $r->post('/webhooks', [WebhookAdminController::class, 'store'], 'webhooks.store', $adminOnlyMiddleware);
                $r->post('/webhooks/{id:[a-f0-9]+}/toggle', [WebhookAdminController::class, 'toggle'], 'webhooks.toggle', $adminOnlyMiddleware);
                $r->post('/webhooks/{id:[a-f0-9]+}/test', [WebhookAdminController::class, 'test'], 'webhooks.test', $adminOnlyMiddleware);
                $r->post('/webhooks/{id:[a-f0-9]+}/delete', [WebhookAdminController::class, 'destroy'], 'webhooks.delete', $adminOnlyMiddleware);
                $r->post('/webhooks/logs/clear', [WebhookAdminController::class, 'clearLogs'], 'webhooks.logs.clear', $adminOnlyMiddleware);
            }

            // Enterprise Audit Log Viewer, Filters, CSV/JSON Export & Retention Policy (Admin)
            $r->get('/audit-logs', [AuditAdminController::class, 'index'], 'audit.index', $adminOnlyMiddleware);
            $r->get('/audit-logs/export', [AuditAdminController::class, 'export'], 'audit.export', $adminOnlyMiddleware);
            $r->post('/audit-logs/settings', [AuditAdminController::class, 'saveSettings'], 'audit.settings', $adminOnlyMiddleware);
            $r->post('/audit-logs/purge', [AuditAdminController::class, 'purge'], 'audit.purge', $adminOnlyMiddleware);

            // Users & Role Management (Admin)
            $r->get('/users', [UserAdminController::class, 'index'], 'users.index', $adminOnlyMiddleware);
            $r->get('/users/create', [UserAdminController::class, 'createForm'], 'users.create', $adminOnlyMiddleware);
            $r->post('/users', [UserAdminController::class, 'store'], 'users.store', $adminOnlyMiddleware);
            $r->get('/users/{id:\d+}/edit', [UserAdminController::class, 'editForm'], 'users.edit', $adminOnlyMiddleware);
            $r->post('/users/{id:\d+}', [UserAdminController::class, 'update'], 'users.update', $adminOnlyMiddleware);
            $r->post('/users/{id:\d+}/delete', [UserAdminController::class, 'delete'], 'users.delete', $adminOnlyMiddleware);

            // Personal Profile & Self-Service 2FA / Password (All Authenticated Users)
            $r->get('/profile', [UserAdminController::class, 'profileIndex'], 'profile.index', $authMiddleware);
            $r->post('/profile', [UserAdminController::class, 'profileUpdate'], 'profile.update', $authMiddleware);
            $r->post('/profile/password', [UserAdminController::class, 'profilePassword'], 'profile.password', $authMiddleware);
            $r->post('/profile/2fa/enable', [UserAdminController::class, 'profileEnableTotp'], 'profile.2fa.enable', $authMiddleware);
            $r->post('/profile/2fa/disable', [UserAdminController::class, 'profileDisableTotp'], 'profile.2fa.disable', $authMiddleware);
            $r->post('/profile/2fa/recovery-codes', [UserAdminController::class, 'profileRegenerateRecoveryCodes'], 'profile.2fa.recovery', $authMiddleware);

            // General Site Settings & Module Toggle Manager (Admin)
            $r->get('/settings', [SettingsAdminController::class, 'index'], 'settings.index', $adminOnlyMiddleware);
            $r->post('/settings/general', [SettingsAdminController::class, 'saveGeneral'], 'settings.general', $adminOnlyMiddleware);
            $r->post('/settings/modules', [SettingsAdminController::class, 'saveModules'], 'settings.modules', $adminOnlyMiddleware);

            // Contact Inbox (Optional Module)
            if ($modules->enabled('contact')) {
                $r->get('/contact', [ContactAdminController::class, 'index'], 'contact.index', $editorMiddleware);
                $r->post('/contact/{id:\d+}/status', [ContactAdminController::class, 'updateStatus'], 'contact.status', $editorMiddleware);
                $r->post('/contact/{id:\d+}/delete', [ContactAdminController::class, 'destroy'], 'contact.delete', $editorMiddleware);
                $r->post('/contact/settings', [ContactAdminController::class, 'saveSettings'], 'contact.settings', $adminOnlyMiddleware);
            }

            // Operational & Panic Log Viewer (Admin)
            $r->get('/logs', [LogAdminController::class, 'index'], 'logs.index', $adminOnlyMiddleware);
            $r->post('/logs/clear', [LogAdminController::class, 'clear'], 'logs.clear', $adminOnlyMiddleware);
        }, $baseMiddlewares, 'admin.');
    }
}
