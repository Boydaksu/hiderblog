<?php

declare(strict_types=1);

namespace Core\Bootstrap;

use Core\App;
use Core\Cache;
use Core\Content\ContentLocker;
use Core\Content\SearchEngine;
use Core\Cron;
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

        /** @var SearchEngine $search */
        $search = $app->make(SearchEngine::class);
        $search->registerHooks($app);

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
            /** @var WebhookDispatcher $webhooks */
            $webhooks = $app->make(WebhookDispatcher::class);
            $webhooks->registerHooks($app);
        }

        /** @var JobQueue $jobs */
        $jobs = $app->make(JobQueue::class);
        if ($modules->enabled('wp_import')) {
            $jobs->registerHandler(WpImportJob::TYPE, new WpImportJob($app->make(WpWxrImporter::class)));
        }
        if ($modules->enabled('affiliate')) {
            $jobs->registerHandler(AffiliateHealthJob::TYPE, new AffiliateHealthJob($app->make(AffiliateManager::class)));
        }
        if ($modules->enabled('s3')) {
            $jobs->registerHandler(S3OffloadJob::TYPE, new S3OffloadJob($app->make(MediaEngine::class), $app->make(Cache::class)));
        }
        if ($modules->enabled('webhooks')) {
            $jobs->registerHandler(WebhookDeliveryJob::TYPE, new WebhookDeliveryJob($app->make(WebhookDispatcher::class)));
        }

        /** @var Cron $cron */
        $cron = $app->make(Cron::class);
        $cron->registerDefaultJobs($app);
        $cron->registerPseudoCronHook($app);
    }
}
