<?php

declare(strict_types=1);

namespace Core\Bootstrap;

use Core\App;
use Core\Cache;
use Core\Content\ContentLocker;
use Core\Content\SearchEngine;
use Core\Cron;
use Core\Event;
use Core\Jobs\JobContext;
use Core\Jobs\JobQueue;
use Core\Media\OgImageGenerator;
use Core\Media\S3OffloadJob;
use Core\MediaEngine;
use Core\Modules\ModuleRegistry;
use Core\Performance\SpeculationRules;
use Core\SeoEngine;
use Modules\Ads\AdManager;
use Modules\Affiliate\AffiliateHealthJob;
use Modules\Affiliate\AffiliateManager;
use Modules\CodeEmbeds\CodeEmbedsManager;
use Modules\Contact\ContactManager;
use Modules\Webhooks\WebhookDeliveryJob;
use Modules\Webhooks\WebhookDispatcher;
use Modules\WpImporter\WpImportJob;
use Modules\WpImporter\WpWxrImporter;

/**
 * Event hooks, background job handlers and cron jobs. Module parts run only when the module is on
 * (ModuleRegistry); the core parts (SEO, search, content lock, cron) always run.
 */
final class ModuleHooks
{
    public static function register(App $app, ModuleRegistry $modules): void
    {
        /** @var SeoEngine $seo */
        $seo = $app->make(SeoEngine::class);
        $seo->registerHooks($app);

        Event::listen('post.after_save', static function (array $post) use ($app): void {
            try {
                $app->make(SearchEngine::class)->syncPost($post);
            } catch (\Throwable) {
            }
        }, priority: 25);
        Event::listen('post.after_delete', static function (array|int $post) use ($app): void {
            try {
                $postId = is_array($post) ? (int) ($post['id'] ?? 0) : $post;
                if ($postId > 0) {
                    $app->make(SearchEngine::class)->removePost($postId);
                }
            } catch (\Throwable) {
            }
        }, priority: 25);
        Event::listen('post.status_changed', static function (array $post) use ($app): void {
            try {
                $app->make(SearchEngine::class)->syncPost($post);
            } catch (\Throwable) {
            }
        }, priority: 25);

        if ($modules->enabled('contact')) {
            /** @var ContactManager $contact */
            $contact = $app->make(ContactManager::class);
            $contact->registerHooks($app);
        }

        if ($modules->enabled('code_embeds')) {
            /** @var CodeEmbedsManager $codeEmbeds */
            $codeEmbeds = $app->make(CodeEmbedsManager::class);
            $codeEmbeds->registerHooks($app);
        }

        if ($modules->enabled('ads')) {
            /** @var AdManager $ads */
            $ads = $app->make(AdManager::class);
            $ads->registerHooks($app);
        }

        if ($modules->enabled('affiliate')) {
            $app->make(AffiliateManager::class)->registerHooks($app);
        }

        /** @var ContentLocker $locker */
        $locker = $app->make(ContentLocker::class);
        $locker->registerHooks($app);

        if ($modules->enabled('og_image')) {
            /** @var OgImageGenerator $og */
            $og = $app->make(OgImageGenerator::class);
            $og->registerHooks($app);
        }

        if ($modules->enabled('speculation')) {
            /** @var SpeculationRules $speculation */
            $speculation = $app->make(SpeculationRules::class);
            $speculation->registerHooks($app);
        }

        if ($modules->enabled('webhooks')) {
            $dispatchWebhook = static function (string $event, array $payload) use ($app): void {
                $app->make(WebhookDispatcher::class)->enqueue($event, $payload);
            };
            Event::listen('post.published', static fn(array $post) => $dispatchWebhook('post.published', $post), priority: 20);
            Event::listen('post.after_save', static function (array $post, string $action = 'save') use ($dispatchWebhook): void {
                if ($action === 'update' && ($post['status'] ?? '') === 'published') {
                    $dispatchWebhook('post.updated', $post);
                }
            }, priority: 20);
            Event::listen('post.after_delete', static fn(array $post) => $dispatchWebhook('post.deleted', $post), priority: 20);
            Event::listen('comment.created', static fn(array $comment) => $dispatchWebhook('comment.created', $comment), priority: 20);
            Event::listen('contact.submitted', static fn(array $contact) => $dispatchWebhook('contact.submitted', $contact), priority: 20);
            $app->onTerminate(static function () use ($app): void {
                if ($app->has(WebhookDispatcher::class)) {
                    $app->make(WebhookDispatcher::class)->flushQueue();
                }
            });
        }

        /** @var JobQueue $jobs */
        $jobs = $app->make(JobQueue::class);
        if ($modules->enabled('wp_import')) {
            $jobs->registerHandler(WpImportJob::TYPE, static fn(array $p, JobContext $c): mixed => (new WpImportJob($app->make(WpWxrImporter::class)))($p, $c));
        }
        if ($modules->enabled('affiliate')) {
            $jobs->registerHandler(AffiliateHealthJob::TYPE, static fn(array $p, JobContext $c): mixed => (new AffiliateHealthJob($app->make(AffiliateManager::class)))($p, $c));
        }
        if ($modules->enabled('s3')) {
            $jobs->registerHandler(S3OffloadJob::TYPE, static fn(array $p, JobContext $c): mixed => (new S3OffloadJob($app->make(MediaEngine::class), $app->make(Cache::class)))($p, $c));
        }
        if ($modules->enabled('webhooks')) {
            $jobs->registerHandler(WebhookDeliveryJob::TYPE, static fn(array $p, JobContext $c): mixed => (new WebhookDeliveryJob($app->make(WebhookDispatcher::class)))($p, $c));
        }

        /** @var Cron $cron */
        $cron = $app->make(Cron::class);
        $cron->registerDefaultJobs($app);
        $cron->registerPseudoCronHook($app);
    }
}
