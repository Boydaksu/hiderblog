<?php

declare(strict_types=1);

namespace Core\Bootstrap;

use Core\App;
use Core\Cache;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\MediaEngine;
use Core\Modules\ModuleRegistry;
use Core\Security;
use Core\Security\TransactionalMailer;
use Core\SeoEngine;
use Modules\Ads\AdManager;
use Modules\Affiliate\AffiliateManager;
use Modules\AiAssistant\AiAssistant;
use Modules\Analytics\AnalyticsEngine;
use Modules\CodeEmbeds\CodeEmbedsManager;
use Modules\Contact\ContactManager;
use Modules\Newsletter\NewsletterManager;
use Modules\Reactions\ReactionManager;
use Modules\Webhooks\WebhookDispatcher;
use Modules\WpImporter\MigrationReport;
use Modules\WpImporter\WpWxrImporter;

/**
 * Service bindings for optional modules (modules/*). Registered even when a module is off; ModuleRegistry decides whether routes/hooks use them.
 */
final class ModuleServices
{
    public static function register(App $app): void
    {
        $app->singleton(AnalyticsEngine::class, static function (App $app): AnalyticsEngine {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AnalyticsEngine($db, $app->config, $app->make(ModuleRegistry::class)->enabled('analytics'));
        });

        $app->singleton(WpWxrImporter::class, static function (App $app): WpWxrImporter {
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
        $app->singleton(MigrationReport::class, static fn(App $app): MigrationReport => new MigrationReport(
            $app->make(Database::class),
            $app->make(SeoEngine::class),
        ));

        $app->singleton(AdManager::class, static function (App $app): AdManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AdManager($db, $app->config);
        });
        $app->singleton('ads', static fn(App $app): AdManager => $app->make(AdManager::class));

        $app->singleton(AffiliateManager::class, static function (App $app): AffiliateManager {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AffiliateManager($db, $app->config);
        });
        $app->singleton('affiliate', static fn(App $app): AffiliateManager => $app->make(AffiliateManager::class));

        $app->singleton(AiAssistant::class, static function (App $app): AiAssistant {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new AiAssistant($db, $app->config);
        });
        $app->singleton('ai', static fn(App $app): AiAssistant => $app->make(AiAssistant::class));

        $app->singleton(CodeEmbedsManager::class, static fn(): CodeEmbedsManager => new CodeEmbedsManager());
        $app->singleton('code_embeds', static fn(App $app): CodeEmbedsManager => $app->make(CodeEmbedsManager::class));

        $app->singleton(NewsletterManager::class, static function (App $app): NewsletterManager {
            /** @var Database $db */
            $db = $app->make(Database::class);
            /** @var ContentRenderer $renderer */
            $renderer = $app->make(ContentRenderer::class);
            /** @var Security $security */
            $security = $app->make(Security::class);

            return new NewsletterManager($db, $app->config, $renderer, $security);
        });
        $app->singleton('newsletter', static fn(App $app): NewsletterManager => $app->make(NewsletterManager::class));

        $app->singleton(WebhookDispatcher::class, static function (App $app): WebhookDispatcher {
            /** @var Database $db */
            $db = $app->make(Database::class);

            return new WebhookDispatcher($db, $app->config);
        });
        $app->singleton('webhooks', static fn(App $app): WebhookDispatcher => $app->make(WebhookDispatcher::class));

        $app->singleton(ContactManager::class, static function (App $app): ContactManager {
            return new ContactManager(
                $app->make(Database::class),
                $app->config,
                $app->make(Security::class),
                $app->make(TransactionalMailer::class),
            );
        });
        $app->singleton('contact', static fn(App $app): ContactManager => $app->make(ContactManager::class));

        $app->singleton(ReactionManager::class, static function (App $app): ReactionManager {
            return new ReactionManager(
                $app->make(Database::class),
                $app->config,
                $app->make(Security::class),
            );
        });
        $app->singleton('reactions', static fn(App $app): ReactionManager => $app->make(ReactionManager::class));
    }
}
