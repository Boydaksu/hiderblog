<?php

declare(strict_types=1);

namespace Core\Bootstrap;

use Core\Admin\AdminView;
use Core\Api\ApiTokenManager;
use Core\App;
use Core\Auth;
use Core\Auth\PasswordResetService;
use Core\Auth\UserRepository;
use Core\Backup\BackupRestorer;
use Core\BackupManager;
use Core\Cache;
use Core\Content\AuthorRepository;
use Core\Content\CommentEngine;
use Core\Content\ContentAccessPolicy;
use Core\Content\ContentDecayRadar;
use Core\Content\ContentLocker;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Content\PublicationService;
use Core\Content\SearchEngine;
use Core\Content\SeriesRepository;
use Core\Content\TaxonomyRepository;
use Core\Cron;
use Core\Database;
use Core\Database\Migrator;
use Core\Database\SchemaUpdater;
use Core\Database\SqliteManager;
use Core\Jobs\JobQueue;
use Core\MaintenanceMode;
use Core\Media\OgImageGenerator;
use Core\Media\OrphanMediaScanner;
use Core\Media\S3StorageClient;
use Core\MediaEngine;
use Core\Modules\ModuleRegistry;
use Core\Performance\SpeculationRules;
use Core\PluginManager;
use Core\Router;
use Core\Security;
use Core\Security\AuditLogger;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafeHttpClient;
use Core\Security\SecretVault;
use Core\Security\SecurityHeadersPolicy;
use Core\Security\TransactionalMailer;
use Core\Seo\BrokenLinkChecker;
use Core\Seo\FeedGenerator;
use Core\SeoEngine;
use Core\Session;
use Core\ThemeManager;
use Core\Themes\SiteMenu;
use Core\Updater;

/**
 * Core service container bindings (database, auth, content, media, SEO, cache, security, jobs…). Lazy singletons; order does not matter.
 */
final class CoreServices
{
    public static function register(App $app): void
    {
        $app->singleton(ModuleRegistry::class, static function (App $app): ModuleRegistry {
            $db = $app->isInstalled ? $app->make(Database::class) : null;

            return new ModuleRegistry($app->config, $db instanceof Database ? $db : null);
        });
        $app->singleton(Database::class, static fn(App $app): Database => Database::fromConfig($app->config));
        $app->singleton('db', static fn(App $app): Database => $app->make(Database::class));

        $app->singleton(SqliteManager::class, static function (App $app): SqliteManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new SqliteManager($db, $app->config);
        });
        $app->singleton('sqlite', static fn(App $app): SqliteManager => $app->make(SqliteManager::class));

        $app->singleton(Router::class, static fn(): Router => new Router());
        $app->singleton('router', static fn(App $app): Router => $app->make(Router::class));

        $app->singleton(Session::class, static fn(App $app): Session => new Session($app->config));
        $app->singleton('session', static fn(App $app): Session => $app->make(Session::class));

        $app->singleton(Auth::class, static function (App $app): Auth {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Session $session */
            $session = $app->make(Session::class);
            /** @var AuditLogger $audit */
            $audit = $app->make(AuditLogger::class);

            return new Auth($db, $session, $app->config, $audit);
        });
        $app->singleton('auth', static fn(App $app): Auth => $app->make(Auth::class));

        $app->singleton(UserRepository::class, static function (App $app): UserRepository {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new UserRepository($db);
        });
        $app->singleton('users', static fn(App $app): UserRepository => $app->make(UserRepository::class));

        $app->singleton(AuthorizationPolicy::class, static function (App $app): AuthorizationPolicy {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AuthorizationPolicy($db);
        });
        $app->singleton('authorization_policy', static fn(App $app): AuthorizationPolicy => $app->make(AuthorizationPolicy::class));

        $app->singleton(SecurityHeadersPolicy::class, static function (App $app): SecurityHeadersPolicy {
            $db = $app->isInstalled ? $app->make(Database::class) : null;
            /** @var SpeculationRules|null $speculation */
            $speculation = $app->isInstalled ? $app->make(SpeculationRules::class) : null;

            return new SecurityHeadersPolicy(
                $app->config,
                $db instanceof Database ? $db : null,
                $speculation instanceof SpeculationRules ? $speculation : null,
            );
        });
        $app->singleton('security_headers', static fn(App $app): SecurityHeadersPolicy => $app->make(SecurityHeadersPolicy::class));

        $app->singleton(AdminView::class, static function (App $app): AdminView {
            /** @var Session $session */
            $session = $app->make(Session::class);
            /** @var PluginManager $plugins */
            $plugins = $app->make(PluginManager::class);
            /** @var MaintenanceMode $maintenance */
            $maintenance = $app->make(MaintenanceMode::class);
            /** @var SecurityHeadersPolicy $headersPolicy */
            $headersPolicy = $app->make(SecurityHeadersPolicy::class);

            /** @var ModuleRegistry $modules */
            $modules = $app->make(ModuleRegistry::class);

            return new AdminView(
                $app->config,
                $session,
                $plugins,
                $maintenance,
                $headersPolicy,
                $modules,
                static fn(): bool => $app->make(SeoEngine::class)->isHiddenFromSearch,
            );
        });

        $app->singleton(TaxonomyRepository::class, static function (App $app): TaxonomyRepository {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new TaxonomyRepository($db);
        });

        $app->singleton(SeriesRepository::class, static function (App $app): SeriesRepository {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new SeriesRepository($db);
        });
        $app->singleton('series', static fn(App $app): SeriesRepository => $app->make(SeriesRepository::class));

        $app->singleton(SearchEngine::class, static function (App $app): SearchEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new SearchEngine($db);
        });
        $app->singleton('search', static fn(App $app): SearchEngine => $app->make(SearchEngine::class));

        $app->singleton(PostRepository::class, static function (App $app): PostRepository {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var TaxonomyRepository $taxonomies */
            $taxonomies = $app->make(TaxonomyRepository::class);
            /** @var SearchEngine $search */
            $search = $app->make(SearchEngine::class);

            return new PostRepository($db, $taxonomies, max(1, $app->config->int('content.revisions_keep', PostRepository::MAX_REVISIONS)), $search);
        });

        $app->singleton(PublicationService::class, static function (App $app): PublicationService {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var PostRepository $posts */
            $posts = $app->make(PostRepository::class);
            /** @var AuthorizationPolicy $policy */
            $policy = $app->make(AuthorizationPolicy::class);
            /** @var Auth $auth */
            $auth = $app->make(Auth::class);

            return new PublicationService($db, $posts, $policy, $auth);
        });
        $app->singleton('publication_service', static fn(App $app): PublicationService => $app->make(PublicationService::class));

        $app->singleton(ContentRenderer::class, static fn(): ContentRenderer => new ContentRenderer());

        $app->singleton(S3StorageClient::class, static function (App $app): S3StorageClient {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new S3StorageClient($db, $app->config, moduleEnabled: $app->make(ModuleRegistry::class)->enabled('s3'));
        });
        $app->singleton('s3_storage', static fn(App $app): S3StorageClient => $app->make(S3StorageClient::class));

        $app->singleton(MediaEngine::class, static function (App $app): MediaEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var S3StorageClient $s3 */
            $s3 = $app->make(S3StorageClient::class);

            return new MediaEngine($db, $app->config, $s3);
        });
        $app->singleton('media', static fn(App $app): MediaEngine => $app->make(MediaEngine::class));

        $app->singleton(OrphanMediaScanner::class, static function (App $app): OrphanMediaScanner {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var MediaEngine $media */
            $media = $app->make(MediaEngine::class);

            return new OrphanMediaScanner($db, $media, $app->config);
        });
        $app->singleton('orphan_media', static fn(App $app): OrphanMediaScanner => $app->make(OrphanMediaScanner::class));

        $app->singleton(SeoEngine::class, static function (App $app): SeoEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var ContentRenderer $renderer */
            $renderer = $app->make(ContentRenderer::class);
            /** @var ContentLocker $locker */
            $locker = $app->make(ContentLocker::class);
            /** @var SafeHttpClient $safeHttp */
            $safeHttp = $app->make(SafeHttpClient::class);
            /** @var ThemeManager $themes */
            $themes = $app->make(ThemeManager::class);

            return new SeoEngine($db, $app->config, $renderer, $locker, $safeHttp, $themes);
        });
        $app->singleton('seo', static fn(App $app): SeoEngine => $app->make(SeoEngine::class));

        $app->singleton(SpeculationRules::class, static function (App $app): SpeculationRules {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new SpeculationRules($db, $app->config, $app->make(ModuleRegistry::class)->enabled('speculation'));
        });
        $app->singleton('speculation', static fn(App $app): SpeculationRules => $app->make(SpeculationRules::class));

        $app->singleton(FeedGenerator::class, static function (App $app): FeedGenerator {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var PostRepository $posts */
            $posts = $app->make(PostRepository::class);
            /** @var ContentRenderer $renderer */
            $renderer = $app->make(ContentRenderer::class);
            /** @var ContentLocker $locker */
            $locker = $app->make(ContentLocker::class);
            /** @var SeoEngine $seo */
            $seo = $app->make(SeoEngine::class);
            /** @var OgImageGenerator $og */
            $og = $app->make(OgImageGenerator::class);

            return new FeedGenerator($db, $posts, $renderer, $locker, $seo, $og, $app->config);
        });
        $app->singleton('feeds', static fn(App $app): FeedGenerator => $app->make(FeedGenerator::class));

        $app->singleton(BrokenLinkChecker::class, static function (App $app): BrokenLinkChecker {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new BrokenLinkChecker($db, $app->config);
        });
        $app->singleton('broken_links', static fn(App $app): BrokenLinkChecker => $app->make(BrokenLinkChecker::class));

        $app->singleton(Cache::class, static fn(App $app): Cache => new Cache($app->config));
        $app->singleton('cache', static fn(App $app): Cache => $app->make(Cache::class));

        $app->singleton(MaintenanceMode::class, static function (App $app): MaintenanceMode {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Cache $cache */
            $cache = $app->make(Cache::class);
            /** @var Auth $auth */
            $auth = $app->make(Auth::class);
            /** @var Session $session */
            $session = $app->make(Session::class);
            /** @var ThemeManager $themes */
            $themes = $app->make(ThemeManager::class);

            return new MaintenanceMode($db, $app->config, $cache, $auth, session: $session, themes: $themes);
        });
        $app->singleton('maintenance', static fn(App $app): MaintenanceMode => $app->make(MaintenanceMode::class));

        $app->singleton(AuditLogger::class, static function (App $app): AuditLogger {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AuditLogger($db, $app->config);
        });
        $app->singleton('audit', static fn(App $app): AuditLogger => $app->make(AuditLogger::class));

        $app->singleton(SafeHttpClient::class, static fn(App $app): SafeHttpClient => new SafeHttpClient($app->config));
        $app->singleton('safe_http', static fn(App $app): SafeHttpClient => $app->make(SafeHttpClient::class));

        $app->singleton(SecretVault::class, static fn(App $app): SecretVault => new SecretVault($app->config));
        $app->singleton('secret_vault', static fn(App $app): SecretVault => $app->make(SecretVault::class));

        $app->singleton(TransactionalMailer::class, static function (App $app): TransactionalMailer {
            $db = $app->isInstalled ? $app->make(Database::class) : null;
            /** @var SecretVault $vault */
            $vault = $app->make(SecretVault::class);

            return new TransactionalMailer(
                $app->config,
                null,
                $db instanceof Database ? $db : null,
                $vault,
            );
        });

        $app->singleton(PasswordResetService::class, static function (App $app): PasswordResetService {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Auth $auth */
            $auth = $app->make(Auth::class);
            /** @var Security $security */
            $security = $app->make(Security::class);
            /** @var SecretVault $vault */
            $vault = $app->make(SecretVault::class);
            /** @var TransactionalMailer $mailer */
            $mailer = $app->make(TransactionalMailer::class);

            return new PasswordResetService($db, $app->config, $auth, $security, $vault, $mailer);
        });

        $app->singleton(Security::class, static function (App $app): Security {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new Security($db, $app->config);
        });
        $app->singleton('security', static fn(App $app): Security => $app->make(Security::class));

        $app->singleton(CommentEngine::class, static function (App $app): CommentEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Security $security */
            $security = $app->make(Security::class);

            return new CommentEngine($db, $app->config, $security);
        });

        $app->singleton(PluginManager::class, static function (App $app): PluginManager {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var AuditLogger $audit */
            $audit = $app->make(AuditLogger::class);

            return new PluginManager($db, $app->config, $audit);
        });
        $app->singleton('plugins', static fn(App $app): PluginManager => $app->make(PluginManager::class));

        $app->singleton(ThemeManager::class, static function (App $app): ThemeManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new ThemeManager($db, $app->config);
        });
        $app->singleton('themes', static fn(App $app): ThemeManager => $app->make(ThemeManager::class));

        $app->singleton(BackupManager::class, static function (App $app): BackupManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new BackupManager($db, $app->config);
        });
        $app->singleton('backups', static fn(App $app): BackupManager => $app->make(BackupManager::class));

        $app->singleton(Migrator::class, static fn(App $app): Migrator => new Migrator(
            $app->make(Database::class),
            lockFile: $app->storagePath('cache/migrate.lock'),
        ));
        $app->singleton(AuthorRepository::class, static fn(App $app): AuthorRepository => new AuthorRepository($app->make(Database::class)));
        $app->singleton(SiteMenu::class, static fn(App $app): SiteMenu => new SiteMenu($app->make(Database::class)));
        $app->singleton(JobQueue::class, static fn(App $app): JobQueue => new JobQueue($app->make(Database::class)));
        $app->singleton(BackupRestorer::class, static fn(App $app): BackupRestorer => new BackupRestorer(
            $app->make(Database::class),
            $app->config,
            $app->make(BackupManager::class),
            $app->make(MaintenanceMode::class),
            $app->make(Migrator::class),
            $app->make(Cache::class),
        ));
        $app->singleton(SchemaUpdater::class, static fn(App $app): SchemaUpdater => new SchemaUpdater(
            $app->make(Migrator::class),
            $app->make(BackupManager::class),
            $app->make(MaintenanceMode::class),
            $app->make(Cache::class),
        ));

        $app->singleton(ContentLocker::class, static function (App $app): ContentLocker {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Security $security */
            $security = $app->make(Security::class);
            /** @var ModuleRegistry $modules */
            $modules = $app->make(ModuleRegistry::class);

            return new ContentLocker($db, $app->config, $security, moduleEnabled: $modules->enabled('paywall'));
        });
        $app->singleton('paywall', static fn(App $app): ContentLocker => $app->make(ContentLocker::class));

        $app->singleton(ContentAccessPolicy::class, static function (App $app): ContentAccessPolicy {
            /** @var ContentLocker $locker */
            $locker = $app->make(ContentLocker::class);
            /** @var AuthorizationPolicy $policy */
            $policy = $app->make(AuthorizationPolicy::class);

            return new ContentAccessPolicy($locker, $policy, $app->config);
        });
        $app->singleton('content_access_policy', static fn(App $app): ContentAccessPolicy => $app->make(ContentAccessPolicy::class));

        $app->singleton(OgImageGenerator::class, static function (App $app): OgImageGenerator {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new OgImageGenerator($db, $app->config, $app->make(ModuleRegistry::class)->enabled('og_image'));
        });
        $app->singleton('og', static fn(App $app): OgImageGenerator => $app->make(OgImageGenerator::class));

        $app->singleton(ContentDecayRadar::class, static function (App $app): ContentDecayRadar {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var PostRepository $posts */
            $posts = $app->make(PostRepository::class);

            return new ContentDecayRadar($db, $posts);
        });
        $app->singleton('decay', static fn(App $app): ContentDecayRadar => $app->make(ContentDecayRadar::class));

        $app->singleton(Cron::class, static function (App $app): Cron {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new Cron($db, $app->config);
        });
        $app->singleton('cron', static fn(App $app): Cron => $app->make(Cron::class));

        $app->singleton(ApiTokenManager::class, static function (App $app): ApiTokenManager {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Security $security */
            $security = $app->make(Security::class);

            return new ApiTokenManager($db, $app->config, $security);
        });
        $app->singleton('api_tokens', static fn(App $app): ApiTokenManager => $app->make(ApiTokenManager::class));

        $app->singleton(Updater::class, static function (App $app): Updater {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var BackupManager $backups */
            $backups = $app->make(BackupManager::class);
            /** @var Security $security */
            $security = $app->make(Security::class);
            /** @var Cache $cache */
            $cache = $app->make(Cache::class);

            return new Updater($db, $app->config, $backups, $security, $cache);
        });
        $app->singleton('updater', static fn(App $app): Updater => $app->make(Updater::class));
    }
}
