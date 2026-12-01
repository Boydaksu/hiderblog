<?php

declare(strict_types=1);

namespace Core\Themes;

use Core\Controllers\FrontController;
use Core\Router;

/**
 * Registers public theme & frontend routes (homepage, archives, single posts, and theme assets).
 */
final class FrontRoutes
{
    public static function register(Router $router): void
    {
        $router->get('/', [FrontController::class, 'homeDefault'], 'front.home');
        $router->get('/theme-assets/{path:.+}', [FrontController::class, 'asset'], 'front.theme_asset');
        $router->get('/{lang:[a-z]{2}}', [FrontController::class, 'homeLang'], 'front.home.lang');
        $router->get('/{lang:[a-z]{2}}/category/{slug:[a-z0-9\-]+}', [FrontController::class, 'categoryArchive'], 'front.category');
        $router->get('/{lang:[a-z]{2}}/tag/{slug:[a-z0-9\-]+}', [FrontController::class, 'tagArchive'], 'front.tag');
        $router->get('/{lang:[a-z]{2}}/series/{slug:[a-z0-9\-]+}', [FrontController::class, 'seriesArchive'], 'front.series');
        $router->get('/{lang:[a-z]{2}}/ara', [FrontController::class, 'search'], 'front.search');
        $router->get('/{lang:[a-z]{2}}/search', [FrontController::class, 'search'], 'front.search.en');
        $router->get('/{lang:[a-z]{2}}/author/{slug:[a-z0-9\-]+}', [FrontController::class, 'author'], 'front.author');
        $router->get('/{lang:[a-z]{2}}/{slug:[a-z0-9\-]+}', [FrontController::class, 'single'], 'front.single');
    }
}
