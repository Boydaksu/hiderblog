<?php

declare(strict_types=1);

namespace Core\Bootstrap;

use Core\Admin\AdminRoutes;
use Core\Api\ApiRoutes;
use Core\App;
use Core\Controllers\Admin\CronAdminController;
use Core\Controllers\AffiliateController;
use Core\Controllers\ContactController;
use Core\Controllers\EngagementController;
use Core\Controllers\NewsletterController;
use Core\Controllers\PaywallController;
use Core\Controllers\ReactionController;
use Core\Enums\HttpMethod;
use Core\Modules\ModuleRegistry;
use Core\Seo\SeoRoutes;
use Modules\Affiliate\AffiliateManager;

/**
 * HTTP routes that must exist before plugins boot: admin, API, SEO, form/beacon endpoints and
 * module routes. Wildcard front routes (FrontRoutes) are added after plugins by App::boot().
 */
final class HttpRoutes
{
    public static function register(App $app, ModuleRegistry $modules): void
    {
        $router = $app->router();

        AdminRoutes::register($router, $app);
        if ($modules->enabled('api')) {
            ApiRoutes::register($router, $app);
        }
        SeoRoutes::register($router, $modules->enabled('og_image'));
        if ($modules->enabled('analytics')) {
            $router->post('/_hb/a', [EngagementController::class, 'trackAnalytics'], 'analytics.beacon');
        }
        if ($modules->enabled('paywall')) {
            $router->post('/_hb/unlock', [PaywallController::class, 'unlock'], 'paywall.unlock');
        }
        if ($modules->enabled('reactions')) {
            $router->post('/_hb/react', [ReactionController::class, 'react'], 'reactions.react');
        }
        if ($modules->enabled('contact')) {
            $router->post('/contact/submit', [ContactController::class, 'submit'], 'contact.submit');
        }
        $router->match([HttpMethod::GET, HttpMethod::POST], '/_hb/cron', [CronAdminController::class, 'webhook'], 'cron.webhook');
        $router->post('/comments', [EngagementController::class, 'submitComment'], 'comments.submit');
        if ($modules->enabled('newsletter')) {
            $router->post('/newsletter/subscribe', [NewsletterController::class, 'subscribe'], 'newsletter.subscribe');
            $router->get('/newsletter/confirm/{token:[a-f0-9]{32,64}}', [NewsletterController::class, 'confirm'], 'newsletter.confirm');
            $router->match(
                [HttpMethod::GET, HttpMethod::POST],
                '/newsletter/unsubscribe/{token:[a-f0-9]{32,64}}',
                [NewsletterController::class, 'unsubscribe'],
                'newsletter.unsubscribe',
            );
        }
        if ($modules->enabled('affiliate')) {
            /** @var AffiliateManager $affiliate */
            $affiliate = $app->make(AffiliateManager::class);
            $affiliatePrefix = $affiliate->prefix;
            $router->get(
                '/' . $affiliatePrefix . '/{slug:[a-zA-Z0-9\-_]+}',
                [AffiliateController::class, 'redirect'],
                'affiliate.go',
            );
            if ($affiliatePrefix !== AffiliateManager::DEFAULT_PREFIX) {
                $router->get(
                    '/' . AffiliateManager::DEFAULT_PREFIX . '/{slug:[a-zA-Z0-9\-_]+}',
                    [AffiliateController::class, 'redirect'],
                    'affiliate.go.default',
                );
            }
        }
    }
}
