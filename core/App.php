<?php

declare(strict_types=1);

namespace Core;

use Core\Admin\AdminRoutes;
use Core\Admin\AdminView;
use Core\Backup\BackupRestorer;
use Core\Api\ApiRoutes;
use Core\Api\ApiTokenManager;
use Core\Auth\PasswordResetService;
use Core\Auth\UserRepository;
use Core\Content\AuthorRepository;
use Core\Content\CommentEngine;
use Core\Content\ContentDecayRadar;
use Core\Content\ContentAccessPolicy;
use Core\Content\ContentLocker;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Content\PublicationService;
use Core\Content\SearchEngine;
use Core\Content\SeriesRepository;
use Core\Content\TaxonomyRepository;
use Core\Controllers\Admin\CronAdminController;
use Core\Controllers\AffiliateController;
use Core\Controllers\ContactController;
use Core\Controllers\EngagementController;
use Core\Controllers\NewsletterController;
use Core\Controllers\PaywallController;
use Core\Controllers\ReactionController;
use Core\Database\Migrator;
use Core\Database\SchemaUpdater;
use Core\Database\SqliteManager;
use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Jobs\JobQueue;
use Core\Media\OgImageGenerator;
use Core\Media\OrphanMediaScanner;
use Core\Media\S3OffloadJob;
use Core\Media\S3StorageClient;
use Core\Performance\SpeculationRules;
use Core\Security\AuditLogger;
use Core\Security\AuthorizationPolicy;
use Core\Security\InstallProfile;
use Core\Security\SafeHttpClient;
use Core\Security\SecretVault;
use Core\Security\SecurityHeadersPolicy;
use Core\Security\TransactionalMailer;
use Core\Seo\BrokenLinkChecker;
use Core\Seo\FeedGenerator;
use Core\Modules\ModuleRegistry;
use Core\Seo\SeoRoutes;
use Core\Themes\FrontRoutes;
use Core\Themes\SiteMenu;
use ErrorException;
use Modules\Ads\AdManager;
use Modules\Affiliate\AffiliateHealthJob;
use Modules\Affiliate\AffiliateManager;
use Modules\AiAssistant\AiAssistant;
use Modules\Analytics\AnalyticsEngine;
use Modules\CodeEmbeds\CodeEmbedsManager;
use Modules\Contact\ContactManager;
use Modules\Newsletter\NewsletterManager;
use Modules\Reactions\ReactionManager;
use Modules\Webhooks\WebhookDeliveryJob;
use Modules\Webhooks\WebhookDispatcher;
use Modules\WpImporter\MigrationReport;
use Modules\WpImporter\WpImportJob;
use Modules\WpImporter\WpWxrImporter;
use RuntimeException;
use Throwable;

/**
 * Core application lifecycle manager and lightweight zero-dependency service container.
 */
final class App
{
    public const string VERSION = '2.3.0';

    public private(set) string $basePath;

    public private(set) Config $config;

    public private(set) bool $booted = false;

    public private(set) int $startTimeNs;

    public bool $isInstalled {
        get => $this->config->loadedFromFile || InstallProfile::isInstalledAt($this->basePath);
    }

    public bool $isDebug {
        get => $this->config->isDebug;
    }

    public string $environment {
        get => $this->config->environment;
    }

    public float $uptimeMs {
        get => round((hrtime(true) - $this->startTimeNs) / 1_000_000, 3);
    }

    /** @var array<string, array{factory: callable(self): mixed, shared: bool}> */
    private array $bindings = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var list<callable(self): void> */
    private array $bootCallbacks = [];

    /** @var list<callable(Request, Response, self): void> */
    private array $terminateCallbacks = [];

    /** @var list<callable(array<string, mixed>, self): void> */
    private array $fatalCallbacks = [];

    /** @var list<callable(Request, callable(Request): Response): Response> */
    private array $middlewares = [];

    /** @var (callable(Request, self): Response)|null */
    private mixed $requestHandler = null;

    private bool $registerErrorHandlers;

    private bool $errorHandlersRegistered = false;

    public function __construct(
        string $basePath,
        ?Config $config = null,
        ?int $startTimeNs = null,
        bool $registerErrorHandlers = true,
    ) {
        if (PHP_VERSION_ID < 80400) {
            throw new RuntimeException('PHP 8.4 or higher is required.');
        }

        $this->basePath = rtrim(str_replace('\\', '/', $basePath), '/');
        $this->startTimeNs = $startTimeNs ?? hrtime(true);
        $this->config = $config ?? Config::fromFile($this->basePath);
        $this->registerErrorHandlers = $registerErrorHandlers;

        $this->instance(self::class, $this);
        $this->instance('app', $this);
        $this->instance(Config::class, $this->config);
        $this->instance('config', $this->config);

        $this->singleton(ModuleRegistry::class, static function (self $app): ModuleRegistry {
            $db = $app->isInstalled ? $app->make(Database::class) : null;

            return new ModuleRegistry($app->config, $db instanceof Database ? $db : null);
        });
        $this->singleton(Database::class, static fn(self $app): Database => Database::fromConfig($app->config));
        $this->singleton('db', static fn(self $app): Database => $app->make(Database::class));

        $this->singleton(SqliteManager::class, static function (self $app): SqliteManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new SqliteManager($db, $app->config);
        });
        $this->singleton('sqlite', static fn(self $app): SqliteManager => $app->make(SqliteManager::class));

        $this->singleton(Router::class, static fn(): Router => new Router());
        $this->singleton('router', static fn(self $app): Router => $app->make(Router::class));

        $this->singleton(Session::class, static fn(self $app): Session => new Session($app->config));
        $this->singleton('session', static fn(self $app): Session => $app->make(Session::class));

        $this->singleton(Auth::class, static function (self $app): Auth {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Session $session */
            $session = $app->make(Session::class);
            /** @var AuditLogger $audit */
            $audit = $app->make(AuditLogger::class);

            return new Auth($db, $session, $app->config, $audit);
        });
        $this->singleton('auth', static fn(self $app): Auth => $app->make(Auth::class));

        $this->singleton(UserRepository::class, static function (self $app): UserRepository {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new UserRepository($db);
        });
        $this->singleton('users', static fn(self $app): UserRepository => $app->make(UserRepository::class));

        $this->singleton(AuthorizationPolicy::class, static function (self $app): AuthorizationPolicy {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AuthorizationPolicy($db);
        });
        $this->singleton('authorization_policy', static fn(self $app): AuthorizationPolicy => $app->make(AuthorizationPolicy::class));

        $this->singleton(SecurityHeadersPolicy::class, static function (self $app): SecurityHeadersPolicy {
            $db = $app->isInstalled ? $app->make(Database::class) : null;
            /** @var SpeculationRules|null $speculation */
            $speculation = $app->isInstalled ? $app->make(SpeculationRules::class) : null;

            return new SecurityHeadersPolicy(
                $app->config,
                $db instanceof Database ? $db : null,
                $speculation instanceof SpeculationRules ? $speculation : null,
            );
        });
        $this->singleton('security_headers', static fn(self $app): SecurityHeadersPolicy => $app->make(SecurityHeadersPolicy::class));

        $this->singleton(AdminView::class, static function (self $app): AdminView {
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

            return new AdminView($app->config, $session, $plugins, $maintenance, $headersPolicy, $modules);
        });

        $this->singleton(TaxonomyRepository::class, static function (self $app): TaxonomyRepository {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new TaxonomyRepository($db);
        });

        $this->singleton(SeriesRepository::class, static function (self $app): SeriesRepository {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new SeriesRepository($db);
        });
        $this->singleton('series', static fn(self $app): SeriesRepository => $app->make(SeriesRepository::class));

        $this->singleton(SearchEngine::class, static function (self $app): SearchEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new SearchEngine($db);
        });
        $this->singleton('search', static fn(self $app): SearchEngine => $app->make(SearchEngine::class));

        $this->singleton(PostRepository::class, static function (self $app): PostRepository {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var TaxonomyRepository $taxonomies */
            $taxonomies = $app->make(TaxonomyRepository::class);
            /** @var SearchEngine $search */
            $search = $app->make(SearchEngine::class);

            return new PostRepository($db, $taxonomies, max(1, $app->config->int('content.revisions_keep', PostRepository::MAX_REVISIONS)), $search);
        });

        $this->singleton(PublicationService::class, static function (self $app): PublicationService {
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
        $this->singleton('publication_service', static fn(self $app): PublicationService => $app->make(PublicationService::class));

        $this->singleton(ContentRenderer::class, static fn(): ContentRenderer => new ContentRenderer());

        $this->singleton(S3StorageClient::class, static function (self $app): S3StorageClient {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new S3StorageClient($db, $app->config, moduleEnabled: $app->make(ModuleRegistry::class)->enabled('s3'));
        });
        $this->singleton('s3_storage', static fn(self $app): S3StorageClient => $app->make(S3StorageClient::class));

        $this->singleton(MediaEngine::class, static function (self $app): MediaEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var S3StorageClient $s3 */
            $s3 = $app->make(S3StorageClient::class);

            return new MediaEngine($db, $app->config, $s3);
        });
        $this->singleton('media', static fn(self $app): MediaEngine => $app->make(MediaEngine::class));

        $this->singleton(OrphanMediaScanner::class, static function (self $app): OrphanMediaScanner {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var MediaEngine $media */
            $media = $app->make(MediaEngine::class);

            return new OrphanMediaScanner($db, $media, $app->config);
        });
        $this->singleton('orphan_media', static fn(self $app): OrphanMediaScanner => $app->make(OrphanMediaScanner::class));

        $this->singleton(SeoEngine::class, static function (self $app): SeoEngine {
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
        $this->singleton('seo', static fn(self $app): SeoEngine => $app->make(SeoEngine::class));

        $this->singleton(SpeculationRules::class, static function (self $app): SpeculationRules {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new SpeculationRules($db, $app->config, $app->make(ModuleRegistry::class)->enabled('speculation'));
        });
        $this->singleton('speculation', static fn(self $app): SpeculationRules => $app->make(SpeculationRules::class));

        $this->singleton(FeedGenerator::class, static function (self $app): FeedGenerator {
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
        $this->singleton('feeds', static fn(self $app): FeedGenerator => $app->make(FeedGenerator::class));

        $this->singleton(BrokenLinkChecker::class, static function (self $app): BrokenLinkChecker {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new BrokenLinkChecker($db, $app->config);
        });
        $this->singleton('broken_links', static fn(self $app): BrokenLinkChecker => $app->make(BrokenLinkChecker::class));

        $this->singleton(Cache::class, static fn(self $app): Cache => new Cache($app->config));
        $this->singleton('cache', static fn(self $app): Cache => $app->make(Cache::class));

        $this->singleton(MaintenanceMode::class, static function (self $app): MaintenanceMode {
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
        $this->singleton('maintenance', static fn(self $app): MaintenanceMode => $app->make(MaintenanceMode::class));

        $this->singleton(AuditLogger::class, static function (self $app): AuditLogger {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AuditLogger($db, $app->config);
        });
        $this->singleton('audit', static fn(self $app): AuditLogger => $app->make(AuditLogger::class));

        $this->singleton(SafeHttpClient::class, static fn(self $app): SafeHttpClient => new SafeHttpClient($app->config));
        $this->singleton('safe_http', static fn(self $app): SafeHttpClient => $app->make(SafeHttpClient::class));

        $this->singleton(SecretVault::class, static fn(self $app): SecretVault => new SecretVault($app->config));
        $this->singleton('secret_vault', static fn(self $app): SecretVault => $app->make(SecretVault::class));

        $this->singleton(TransactionalMailer::class, static function (self $app): TransactionalMailer {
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

        $this->singleton(PasswordResetService::class, static function (self $app): PasswordResetService {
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

        $this->singleton(Security::class, static function (self $app): Security {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new Security($db, $app->config);
        });
        $this->singleton('security', static fn(self $app): Security => $app->make(Security::class));

        $this->singleton(AnalyticsEngine::class, static function (self $app): AnalyticsEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AnalyticsEngine($db, $app->config, $app->make(ModuleRegistry::class)->enabled('analytics'));
        });

        $this->singleton(CommentEngine::class, static function (self $app): CommentEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Security $security */
            $security = $app->make(Security::class);

            return new CommentEngine($db, $app->config, $security);
        });

        $this->singleton(PluginManager::class, static function (self $app): PluginManager {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var AuditLogger $audit */
            $audit = $app->make(AuditLogger::class);

            return new PluginManager($db, $app->config, $audit);
        });
        $this->singleton('plugins', static fn(self $app): PluginManager => $app->make(PluginManager::class));

        $this->singleton(ThemeManager::class, static function (self $app): ThemeManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new ThemeManager($db, $app->config);
        });
        $this->singleton('themes', static fn(self $app): ThemeManager => $app->make(ThemeManager::class));

        $this->singleton(WpWxrImporter::class, static function (self $app): WpWxrImporter {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var PostRepository $posts */
            $posts = $app->make(PostRepository::class);
            /** @var TaxonomyRepository $taxonomies */
            $taxonomies = $app->make(TaxonomyRepository::class);
            /** @var MediaEngine $media */
            $media = $app->make(MediaEngine::class);
            /** @var SeoEngine $seo */
            $seo = $app->make(SeoEngine::class);
            /** @var ContentRenderer $renderer */
            $renderer = $app->make(ContentRenderer::class);
            /** @var Cache $cache */
            $cache = $app->make(Cache::class);

            return new WpWxrImporter($db, $posts, $taxonomies, $media, $seo, $renderer, $cache, $app->config);
        });
        $this->singleton(MigrationReport::class, static fn(self $app): MigrationReport => new MigrationReport(
            $app->make(Database::class),
            $app->make(SeoEngine::class),
        ));

        $this->singleton(BackupManager::class, static function (self $app): BackupManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new BackupManager($db, $app->config);
        });
        $this->singleton('backups', static fn(self $app): BackupManager => $app->make(BackupManager::class));

        $this->singleton(Migrator::class, static fn(self $app): Migrator => new Migrator(
            $app->make(Database::class),
            lockFile: $app->storagePath('cache/migrate.lock'),
        ));
        $this->singleton(AuthorRepository::class, static fn(self $app): AuthorRepository => new AuthorRepository($app->make(Database::class)));
        $this->singleton(SiteMenu::class, static fn(self $app): SiteMenu => new SiteMenu($app->make(Database::class)));
        $this->singleton(JobQueue::class, static fn(self $app): JobQueue => new JobQueue($app->make(Database::class)));
        $this->singleton(BackupRestorer::class, static fn(self $app): BackupRestorer => new BackupRestorer(
            $app->make(Database::class),
            $app->config,
            $app->make(BackupManager::class),
            $app->make(MaintenanceMode::class),
            $app->make(Migrator::class),
        ));
        $this->singleton(SchemaUpdater::class, static fn(self $app): SchemaUpdater => new SchemaUpdater(
            $app->make(Migrator::class),
            $app->make(BackupManager::class),
            $app->make(MaintenanceMode::class),
            $app->make(Cache::class),
        ));

        $this->singleton(AdManager::class, static function (self $app): AdManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AdManager($db, $app->config);
        });
        $this->singleton('ads', static fn(self $app): AdManager => $app->make(AdManager::class));

        $this->singleton(AffiliateManager::class, static function (self $app): AffiliateManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AffiliateManager($db, $app->config);
        });
        $this->singleton('affiliate', static fn(self $app): AffiliateManager => $app->make(AffiliateManager::class));

        $this->singleton(ContentLocker::class, static function (self $app): ContentLocker {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Security $security */
            $security = $app->make(Security::class);
            /** @var ModuleRegistry $modules */
            $modules = $app->make(ModuleRegistry::class);

            return new ContentLocker($db, $app->config, $security, moduleEnabled: $modules->enabled('paywall'));
        });
        $this->singleton('paywall', static fn(self $app): ContentLocker => $app->make(ContentLocker::class));

        $this->singleton(ContentAccessPolicy::class, static function (self $app): ContentAccessPolicy {
            /** @var ContentLocker $locker */
            $locker = $app->make(ContentLocker::class);
            /** @var AuthorizationPolicy $policy */
            $policy = $app->make(AuthorizationPolicy::class);

            return new ContentAccessPolicy($locker, $policy, $app->config);
        });
        $this->singleton('content_access_policy', static fn(self $app): ContentAccessPolicy => $app->make(ContentAccessPolicy::class));

        $this->singleton(AiAssistant::class, static function (self $app): AiAssistant {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AiAssistant($db, $app->config);
        });
        $this->singleton('ai', static fn(self $app): AiAssistant => $app->make(AiAssistant::class));

        $this->singleton(OgImageGenerator::class, static function (self $app): OgImageGenerator {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new OgImageGenerator($db, $app->config, $app->make(ModuleRegistry::class)->enabled('og_image'));
        });
        $this->singleton('og', static fn(self $app): OgImageGenerator => $app->make(OgImageGenerator::class));

        $this->singleton(ContentDecayRadar::class, static function (self $app): ContentDecayRadar {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var PostRepository $posts */
            $posts = $app->make(PostRepository::class);

            return new ContentDecayRadar($db, $posts);
        });
        $this->singleton('decay', static fn(self $app): ContentDecayRadar => $app->make(ContentDecayRadar::class));

        $this->singleton(CodeEmbedsManager::class, static fn(): CodeEmbedsManager => new CodeEmbedsManager());
        $this->singleton('code_embeds', static fn(self $app): CodeEmbedsManager => $app->make(CodeEmbedsManager::class));

        $this->singleton(NewsletterManager::class, static function (self $app): NewsletterManager {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var ContentRenderer $renderer */
            $renderer = $app->make(ContentRenderer::class);
            /** @var Security $security */
            $security = $app->make(Security::class);

            return new NewsletterManager($db, $app->config, $renderer, $security);
        });
        $this->singleton('newsletter', static fn(self $app): NewsletterManager => $app->make(NewsletterManager::class));

        $this->singleton(Cron::class, static function (self $app): Cron {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new Cron($db, $app->config);
        });
        $this->singleton('cron', static fn(self $app): Cron => $app->make(Cron::class));

        $this->singleton(ApiTokenManager::class, static function (self $app): ApiTokenManager {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var Security $security */
            $security = $app->make(Security::class);

            return new ApiTokenManager($db, $app->config, $security);
        });
        $this->singleton('api_tokens', static fn(self $app): ApiTokenManager => $app->make(ApiTokenManager::class));

        $this->singleton(Updater::class, static function (self $app): Updater {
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
        $this->singleton('updater', static fn(self $app): Updater => $app->make(Updater::class));

        $this->singleton(WebhookDispatcher::class, static function (self $app): WebhookDispatcher {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new WebhookDispatcher($db, $app->config);
        });
        $this->singleton('webhooks', static fn(self $app): WebhookDispatcher => $app->make(WebhookDispatcher::class));

        $this->singleton(ContactManager::class, static function (self $app): ContactManager {
            return new ContactManager(
                $app->make(Database::class),
                $app->config,
                $app->make(Security::class),
                $app->make(TransactionalMailer::class),
            );
        });
        $this->singleton('contact', static fn(self $app): ContactManager => $app->make(ContactManager::class));

        $this->singleton(ReactionManager::class, static function (self $app): ReactionManager {
            return new ReactionManager(
                $app->make(Database::class),
                $app->config,
                $app->make(Security::class),
            );
        });
        $this->singleton('reactions', static fn(self $app): ReactionManager => $app->make(ReactionManager::class));
    }

    /**
     * Registers a transient factory binding in the service container.
     *
     * @param callable(self): mixed $factory
     */
    public function bind(string $id, callable $factory): self
    {
        $this->bindings[$id] = ['factory' => $factory, 'shared' => false];
        unset($this->instances[$id]);

        return $this;
    }

    /**
     * Registers a lazily-instantiated singleton binding in the service container.
     *
     * @param callable(self): mixed $factory
     */
    public function singleton(string $id, callable $factory): self
    {
        $this->bindings[$id] = ['factory' => $factory, 'shared' => true];
        unset($this->instances[$id]);

        return $this;
    }

    /**
     * Registers a pre-built object or value directly in the service container.
     */
    public function instance(string $id, mixed $instance): self
    {
        $this->instances[$id] = $instance;

        return $this;
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances) || isset($this->bindings[$id]);
    }

    /**
     * Resolves a service from the container.
     */
    public function make(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        if (!isset($this->bindings[$id])) {
            throw new RuntimeException(sprintf('Service "%s" is not registered in the container.', $id));
        }

        $entry = $this->bindings[$id];
        $resolved = ($entry['factory'])($this);

        if ($entry['shared']) {
            $this->instances[$id] = $resolved;
        }

        return $resolved;
    }

    /**
     * Registers a callback to execute during application boot.
     *
     * @param callable(self): void $callback
     */
    public function onBoot(callable $callback): self
    {
        if ($this->booted) {
            $callback($this);
            return $this;
        }

        $this->bootCallbacks[] = $callback;

        return $this;
    }

    /**
     * Registers a post-response callback (e.g. pseudo-cron, async logging, analytics flush).
     *
     * @param callable(Request, Response, self): void $callback
     */
    public function onTerminate(callable $callback): self
    {
        $this->terminateCallbacks[] = $callback;

        return $this;
    }

    /**
     * Registers a fatal shutdown hook (used by Panic Shield for plugin crash isolation).
     *
     * @param callable(array<string, mixed>, self): void $callback
     */
    public function onFatalError(callable $callback): self
    {
        $this->fatalCallbacks[] = $callback;

        return $this;
    }

    /**
     * Appends an HTTP middleware to the request pipeline.
     *
     * @param callable(Request, callable(Request): Response): Response $middleware
     */
    public function addMiddleware(callable $middleware): self
    {
        $this->middlewares[] = $middleware;

        return $this;
    }

    /**
     * Sets the primary HTTP request dispatcher (e.g. Router::dispatch).
     *
     * @param callable(Request, self): Response $handler
     */
    public function setRequestHandler(callable $handler): self
    {
        $this->requestHandler = $handler;

        return $this;
    }

    /**
     * Initializes runtime settings, error handlers, storage folders, and boot hooks.
     */
    public function boot(): self
    {
        if ($this->booted) {
            return $this;
        }

        $this->configureRuntime();

        if ($this->registerErrorHandlers && !$this->errorHandlersRegistered) {
            $this->registerErrorHandling();
        }

        // Fail-closed master key check in installed production environments (SEC-12)
        /** @var SecretVault $vault */
        $vault = $this->make(SecretVault::class);
        $vault->assertProductionReady();

        $this->ensureStorageDirectories();

        if ($this->isInstalled && !$this->router()->hasNamedRoute('admin.login')) {
            /** @var ModuleRegistry $modules */
            $modules = $this->make(ModuleRegistry::class);

            AdminRoutes::register($this->router(), $this);
            if ($modules->enabled('api')) {
                ApiRoutes::register($this->router(), $this);
            }
            SeoRoutes::register($this->router(), $modules->enabled('og_image'));
            if ($modules->enabled('analytics')) {
                $this->router()->post('/_hb/a', [EngagementController::class, 'trackAnalytics'], 'analytics.beacon');
            }
            if ($modules->enabled('paywall')) {
                $this->router()->post('/_hb/unlock', [PaywallController::class, 'unlock'], 'paywall.unlock');
            }
            if ($modules->enabled('reactions')) {
                $this->router()->post('/_hb/react', [ReactionController::class, 'react'], 'reactions.react');
            }
            if ($modules->enabled('contact')) {
                $this->router()->post('/contact/submit', [ContactController::class, 'submit'], 'contact.submit');
            }
            $this->router()->match([HttpMethod::GET, HttpMethod::POST], '/_hb/cron', [CronAdminController::class, 'webhook'], 'cron.webhook');
            $this->router()->post('/comments', [EngagementController::class, 'submitComment'], 'comments.submit');
            if ($modules->enabled('newsletter')) {
                $this->router()->post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'], 'newsletter.subscribe');
                $this->router()->get('/newsletter/confirm/{token:[a-f0-9]{32,64}}', [NewsletterController::class, 'confirm'], 'newsletter.confirm');
                $this->router()->match(
                    [HttpMethod::GET, HttpMethod::POST],
                    '/newsletter/unsubscribe/{token:[a-f0-9]{32,64}}',
                    [NewsletterController::class, 'unsubscribe'],
                    'newsletter.unsubscribe',
                );
            }
            /** @var AffiliateManager $affiliate */
            $affiliate = $this->make(AffiliateManager::class);
            if ($modules->enabled('affiliate')) {
                $affiliatePrefix = $affiliate->prefix;
                $this->router()->get(
                    '/' . $affiliatePrefix . '/{slug:[a-zA-Z0-9\-_]+}',
                    [AffiliateController::class, 'redirect'],
                    'affiliate.go',
                );
                if ($affiliatePrefix !== AffiliateManager::DEFAULT_PREFIX) {
                    $this->router()->get(
                        '/' . AffiliateManager::DEFAULT_PREFIX . '/{slug:[a-zA-Z0-9\-_]+}',
                        [AffiliateController::class, 'redirect'],
                        'affiliate.go.default',
                    );
                }
            }

            // Boot plugins before wildcard FrontRoutes and Cron::registerDefaultJobs() so plugins
            // can register custom frontend routes and attach `cron.register` tasks cleanly.
            if ($modules->enabled('plugins')) {
                /** @var PluginManager $plugins */
                $plugins = $this->make(PluginManager::class);
                $plugins->bootPlugins($this);
            }

            FrontRoutes::register($this->router());

            /** @var SeoEngine $seo */
            $seo = $this->make(SeoEngine::class);
            $seo->registerHooks($this);

            /** @var SearchEngine $search */
            $search = $this->make(SearchEngine::class);
            $search->registerHooks($this);

            if ($modules->enabled('contact')) {
                /** @var ContactManager $contact */
                $contact = $this->make(ContactManager::class);
                $contact->registerHooks($this);
            }

            if ($modules->enabled('code_embeds')) {
                /** @var CodeEmbedsManager $codeEmbeds */
                $codeEmbeds = $this->make(CodeEmbedsManager::class);
                $codeEmbeds->registerHooks($this);
            }

            if ($modules->enabled('ads')) {
                /** @var AdManager $ads */
                $ads = $this->make(AdManager::class);
                $ads->registerHooks($this);
            }

            if ($modules->enabled('affiliate')) {
                $affiliate->registerHooks($this);
            }

            /** @var ContentLocker $locker */
            $locker = $this->make(ContentLocker::class);
            $locker->registerHooks($this);

            if ($modules->enabled('og_image')) {
                /** @var OgImageGenerator $og */
                $og = $this->make(OgImageGenerator::class);
                $og->registerHooks($this);
            }

            if ($modules->enabled('speculation')) {
                /** @var SpeculationRules $speculation */
                $speculation = $this->make(SpeculationRules::class);
                $speculation->registerHooks($this);
            }

            if ($modules->enabled('webhooks')) {
                /** @var WebhookDispatcher $webhooks */
                $webhooks = $this->make(WebhookDispatcher::class);
                $webhooks->registerHooks($this);
            }

            /** @var JobQueue $jobs */
            $jobs = $this->make(JobQueue::class);
            if ($modules->enabled('wp_import')) {
                $jobs->registerHandler(WpImportJob::TYPE, new WpImportJob($this->make(WpWxrImporter::class)));
            }
            if ($modules->enabled('affiliate')) {
                $jobs->registerHandler(AffiliateHealthJob::TYPE, new AffiliateHealthJob($this->make(AffiliateManager::class)));
            }
            if ($modules->enabled('s3')) {
                $jobs->registerHandler(S3OffloadJob::TYPE, new S3OffloadJob($this->make(MediaEngine::class), $this->make(Cache::class)));
            }
            if ($modules->enabled('webhooks')) {
                $jobs->registerHandler(WebhookDeliveryJob::TYPE, new WebhookDeliveryJob($this->make(WebhookDispatcher::class)));
            }

            /** @var Cron $cron */
            $cron = $this->make(Cron::class);
            $cron->registerDefaultJobs($this);
            $cron->registerPseudoCronHook($this);

            /** @var MaintenanceMode $maintenance */
            $maintenance = $this->make(MaintenanceMode::class);
            $this->addMiddleware($maintenance->middleware());

            /** @var Cache $cache */
            $cache = $this->make(Cache::class);
            if (!$cache->publicMirrorEnabled) {
                $cache->purgePublicMirror();
            }
            $cache->registerHooks();
            Event::listen('comment.status_changed', static function (int $cid, string $status, int $postId) use ($cache): void {
                $cache->purgeTags(['post:' . $postId]);
            }, priority: 10);
            Event::listen('comment.deleted', static function (int $cid, int $postId) use ($cache): void {
                $cache->purgeTags(['post:' . $postId]);
            }, priority: 10);
            $this->addMiddleware($cache->pageCacheMiddleware());

            /** @var Security $security */
            $security = $this->make(Security::class);
            $this->addMiddleware($security->headersMiddleware());
        }

        foreach ($this->bootCallbacks as $callback) {
            $callback($this);
        }

        $this->booted = true;

        return $this;
    }

    /**
     * Executes the full HTTP lifecycle for an incoming or synthetic request.
     */
    public function handle(Request $request): Response
    {
        $this->boot();
        $this->instance(Request::class, $request);
        $this->instance('request', $request);

        /** @var SecurityHeadersPolicy $headersPolicy */
        $headersPolicy = $this->make(SecurityHeadersPolicy::class);
        $headersPolicy->bindRequest($request);

        /** @var AuditLogger $auditLogger */
        $auditLogger = $this->make(AuditLogger::class);
        $auditLogger->bindRequest($request);

        try {
            if (!$headersPolicy->isHostAllowed($request)) {
                return $this->finalizeResponse(
                    Response::error(HttpStatus::BAD_REQUEST, 'Güvenilmeyen veya geçersiz Host başlığı.', $request->wantsJson),
                    $request,
                );
            }

            if (InstallProfile::isSensitiveProbePath($request->path)) {
                return $this->finalizeResponse(
                    Response::error(HttpStatus::FORBIDDEN, 'Bu kaynağa doğrudan erişim yasaktır.', $request->wantsJson),
                    $request,
                );
            }

            if ($this->config->bool('security.force_https', false) && !$request->isSecure) {
                $httpsUrl = 'https://' . $request->host . $request->uri;
                return $this->finalizeResponse(
                    Response::redirect($httpsUrl, HttpStatus::MOVED_PERMANENTLY),
                    $request,
                );
            }

            if ($headersPolicy->requiresHttpsForAdmin($request)) {
                return $this->finalizeResponse(
                    Response::error(
                        HttpStatus::FORBIDDEN,
                        'Yönetim paneli ve kurulum sihirbazı üretim ortamında yalnızca HTTPS üzerinden erişilebilir.',
                        $request->wantsJson,
                    ),
                    $request,
                );
            }

            $pipeline = array_reduce(
                array_reverse($this->middlewares),
                static fn(callable $next, callable $middleware): callable =>
                    static fn(Request $req): Response => $middleware($req, $next),
                fn(Request $req): Response => $this->dispatch($req),
            );

            $response = $pipeline($request);

            return $this->finalizeResponse($response, $request);
        } catch (Throwable $e) {
            $this->log('error', $e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'method' => $request->method->value,
                'path' => $request->path,
            ]);

            return $this->finalizeResponse($this->renderExceptionResponse($e, $request), $request);
        }
    }

    /**
     * Runs post-response termination callbacks, flushing the client connection first when supported.
     */
    public function terminate(Request $request, Response $response): void
    {
        if (PHP_SAPI !== 'cli') {
            if (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            } elseif (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
        }

        foreach ($this->terminateCallbacks as $callback) {
            try {
                $callback($request, $response, $this);
            } catch (Throwable $e) {
                $this->log('error', 'Termination callback failed: ' . $e->getMessage(), [
                    'exception' => $e::class,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }
    }

    /**
     * Full Front Controller entry point: boot -> capture -> handle -> send -> terminate.
     */
    public function run(?Request $request = null): void
    {
        $this->boot();

        /** @var list<string> $trustedProxies */
        $trustedProxies = array_values(array_filter(
            $this->config->array('security.trusted_proxies', []),
            static fn(mixed $item): bool => is_string($item) && $item !== '',
        ));

        $incoming = $request ?? Request::capture($trustedProxies);
        $response = $this->handle($incoming);
        $response->send($incoming->isMethod(HttpMethod::HEAD));
        $this->terminate($incoming, $response);
    }

    /**
     * Appends a structured JSON log line to storage/logs/{channel}.log without throwing on failure.
     *
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = [], string $channel = 'error'): void
    {
        $safeChannel = preg_replace('/[^a-zA-Z0-9_-]/', '', $channel) ?: 'error';
        $logDir = $this->storagePath('logs');

        if (!is_dir($logDir) && !@mkdir($logDir, 0755, true) && !is_dir($logDir)) {
            return;
        }

        $correlationId = '';
        if ($this->has(Request::class)) {
            $req = $this->make(Request::class);
            if ($req instanceof Request) {
                $correlationId = $req->correlationId;
            }
        }

        $record = [
            'timestamp' => gmdate('c'),
            'level' => strtolower($level),
            'correlation_id' => $correlationId,
            'message' => $message,
            'context' => SecretVault::sanitizeForLog($context),
        ];

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($line)) {
            return;
        }

        $targetFile = $logDir . '/' . $safeChannel . '.log';
        clearstatcache(true, $targetFile);
        if (is_file($targetFile) && (@filesize($targetFile) ?: 0) >= 5 * 1024 * 1024) {
            for ($gen = 2; $gen >= 1; $gen--) {
                $older = $targetFile . '.' . $gen;
                if (is_file($older)) {
                    @rename($older, $targetFile . '.' . ($gen + 1));
                }
            }
            @rename($targetFile, $targetFile . '.1');
        }

        @file_put_contents($targetFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    public function basePath(string $subPath = ''): string
    {
        return self::joinPath($this->basePath, $subPath);
    }

    public function corePath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.core', $this->basePath . '/core'), $subPath);
    }

    public function publicPath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.public', $this->basePath . '/public'), $subPath);
    }

    public function storagePath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.storage', $this->basePath . '/storage'), $subPath);
    }

    public function modulesPath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.modules', $this->basePath . '/modules'), $subPath);
    }

    public function pluginsPath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.plugins', $this->basePath . '/plugins'), $subPath);
    }

    public function themesPath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.themes', $this->basePath . '/themes'), $subPath);
    }

    /**
     * Returns the shared Router singleton registered in the container.
     */
    public function router(): Router
    {
        $router = $this->make(Router::class);
        if (!$router instanceof Router) {
            throw new RuntimeException('Registered router service must be an instance of Core\\Router.');
        }

        return $router;
    }

    private function dispatch(Request $request): Response
    {
        if ($this->requestHandler !== null) {
            return ($this->requestHandler)($request, $this);
        }

        if ($request->path === '/install.php') {
            if ($this->isInstalled) {
                return Response::error(
                    HttpStatus::FORBIDDEN,
                    'Kurulum zaten tamamlanmış. Güvenlik nedeniyle install.php kilitlenmiştir.',
                    $request->wantsJson,
                );
            }

            return (new Installer($this->basePath, $this->publicPath()))->handle($request);
        }

        if (!$this->isInstalled && (is_file($this->basePath('install.php')) || is_file($this->publicPath('install.php')))) {
            return Response::redirect('/install.php', HttpStatus::FOUND);
        }

        $router = $this->router();
        if ($router->routeCount > 0) {
            return $router->dispatch($request, $this);
        }

        return $this->renderBootstrapResponse($request);
    }

    private function finalizeResponse(Response $response, Request $request): Response
    {
        /** @var SecurityHeadersPolicy $headersPolicy */
        $headersPolicy = $this->make(SecurityHeadersPolicy::class);
        $finalized = $headersPolicy->apply($response, $request)
            ->withHeader('X-Correlation-ID', $request->correlationId);

        if ($this->isDebug) {
            $finalized = $finalized->withHeader('X-Response-Time', sprintf('%.3fms', $this->uptimeMs));
        }

        return $finalized;
    }

    private function configureRuntime(): void
    {
        if (function_exists('mb_internal_encoding')) {
            mb_internal_encoding('UTF-8');
        }

        $timezone = $this->config->timezone;
        if (!@date_default_timezone_set($timezone)) {
            date_default_timezone_set('UTC');
        }

        error_reporting(E_ALL);
        ini_set('display_errors', $this->isDebug ? '1' : '0');
        ini_set('log_errors', '1');
    }

    private function registerErrorHandling(): void
    {
        $this->errorHandlersRegistered = true;

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(function (Throwable $e): void {
            $this->log('critical', $e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, sprintf("[%s] %s in %s:%d\n", $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
                return;
            }

            $request = $this->has(Request::class)
                ? $this->make(Request::class)
                : Request::create();

            $response = $this->renderExceptionResponse($e, $request instanceof Request ? $request : Request::create());
            $response->send();
        });

        register_shutdown_function(function (): void {
            $error = error_get_last();
            if ($error === null) {
                return;
            }

            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
            if (!in_array($error['type'], $fatalTypes, true)) {
                return;
            }

            $this->log('emergency', $error['message'], [
                'type' => $error['type'],
                'file' => $error['file'],
                'line' => $error['line'],
            ], 'panic');

            foreach ($this->fatalCallbacks as $callback) {
                try {
                    $callback($error, $this);
                } catch (Throwable) {
                    // Never allow shutdown hooks to cascade another fatal error.
                }
            }
        });
    }

    private function ensureStorageDirectories(): void
    {
        foreach (['cache', 'logs', 'backups', 'sessions'] as $subDir) {
            $dir = $this->storagePath($subDir);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }
    }

    private function renderBootstrapResponse(Request $request): Response
    {
        $payload = [
            'engine' => $this->config->appName,
            'version' => self::VERSION,
            'php' => PHP_VERSION,
            'installed' => $this->isInstalled,
            'status' => 'ready',
            'path' => $request->path,
        ];

        if ($request->wantsJson) {
            return Response::json($payload, HttpStatus::OK)->withNoCache();
        }

        $appName = Response::escape($this->config->appName);
        $version = Response::escape(self::VERSION);
        $phpVersion = Response::escape(PHP_VERSION);
        $stateText = $this->isInstalled ? 'Kurulu ve Hazır' : 'Kurulum Bekleniyor';
        $safeState = Response::escape($stateText);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$appName} &mdash; Çekirdek Durumu</title>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--fg:#0f172a;--muted:#475569;--card:#ffffff;--border:#e2e8f0;--accent:#2563eb}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--fg:#f1f5f9;--muted:#94a3b8;--card:#111827;--border:#1e293b;--accent:#60a5fa}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;padding:1.5rem}
main{max-width:34rem;width:100%;background:var(--card);border:1px solid var(--border);border-radius:14px;padding:2rem}
h1{margin:0 0 .75rem;font-size:1.5rem}
p{margin:0 0 1rem;color:var(--muted);line-height:1.6}
dl{display:grid;grid-template-columns:auto 1fr;gap:.5rem 1rem;margin:0;padding-top:1rem;border-top:1px solid var(--border);font-size:.925rem}
dt{font-weight:600}
dd{margin:0;color:var(--muted)}
.badge{display:inline-block;padding:.15rem .55rem;border-radius:999px;background:color-mix(in srgb,var(--accent) 15%,transparent);color:var(--accent);font-weight:600;font-size:.8rem}
</style>
</head>
<body>
<main>
<h1>{$appName}</h1>
<p>PHP 8.4+ sıfır bağımlılıklı modüler blog motoru çekirdeği aktif.</p>
<dl>
<dt>Durum</dt><dd><span class="badge">{$safeState}</span></dd>
<dt>Sürüm</dt><dd>{$version}</dd>
<dt>PHP</dt><dd>{$phpVersion}</dd>
</dl>
</main>
</body>
</html>
HTML;

        return Response::html($html, HttpStatus::OK)->withNoCache();
    }

    private function renderExceptionResponse(Throwable $e, Request $request): Response
    {
        if (!$this->isDebug) {
            return Response::error(
                HttpStatus::INTERNAL_SERVER_ERROR,
                'Sunucu tarafında beklenmeyen bir hata oluştu.',
                $request->wantsJson,
            );
        }

        if ($request->wantsJson) {
            return Response::json([
                'error' => true,
                'status' => HttpStatus::INTERNAL_SERVER_ERROR->value,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => explode("\n", $e->getTraceAsString()),
            ], HttpStatus::INTERNAL_SERVER_ERROR)->withNoCache();
        }

        $class = Response::escape($e::class);
        $msg = Response::escape($e->getMessage());
        $file = Response::escape($e->getFile());
        $line = $e->getLine();
        $trace = Response::escape($e->getTraceAsString());

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>500 &mdash; {$class}</title>
<style>
body{margin:0;padding:2rem;background:#0b1120;color:#e2e8f0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
main{max-width:60rem;margin:0 auto;background:#111827;border:1px solid #334155;border-radius:12px;padding:1.5rem}
h1{margin:0 0 .5rem;color:#f87171;font-size:1.35rem}
p{margin:.25rem 0;color:#cbd5e1}
pre{margin:1rem 0 0;padding:1rem;background:#020617;border:1px solid #1e293b;border-radius:8px;overflow:auto;font-size:.825rem;line-height:1.5;color:#93c5fd}
</style>
</head>
<body>
<main>
<h1>{$class}</h1>
<p><strong>Mesaj:</strong> {$msg}</p>
<p><strong>Konum:</strong> {$file}:{$line}</p>
<pre>{$trace}</pre>
</main>
</body>
</html>
HTML;

        return Response::html($html, HttpStatus::INTERNAL_SERVER_ERROR)->withNoCache();
    }

    private static function joinPath(string $base, string $subPath): string
    {
        $cleanBase = rtrim(str_replace('\\', '/', $base), '/');
        $cleanSub = ltrim(str_replace('\\', '/', $subPath), '/');

        return $cleanSub === '' ? $cleanBase : $cleanBase . '/' . $cleanSub;
    }
}
