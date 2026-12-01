<?php

declare(strict_types=1);

namespace Core\Api;

use Core\App;
use Core\Controllers\Api\ApiV1Controller;
use Core\Enums\HttpMethod;
use Core\Router;

/**
 * Registers Bearer-Token protected Headless REST API v1 routes under `/api/v1/`.
 */
final class ApiRoutes
{
    public static function register(Router $router, App $app): void
    {
        /** @var ApiTokenManager $tokens */
        $tokens = $app->make(ApiTokenManager::class);

        $readMw = [$tokens->requireScopeMiddleware(ApiScope::READ)];
        $writeMw = [$tokens->requireScopeMiddleware(ApiScope::WRITE)];
        $adminMw = [$tokens->requireScopeMiddleware(ApiScope::ADMIN)];

        $router->group('/api/v1', static function (Router $r) use ($readMw, $writeMw, $adminMw): void {
            // CORS preflight handler
            $r->options('/{any:.+}', [ApiV1Controller::class, 'preflight'], 'preflight');

            // System health & info
            $r->get('/health', [ApiV1Controller::class, 'health'], 'health', $readMw);

            // Posts & Pages (GET read, POST/PUT/PATCH/DELETE write)
            $r->get('/posts', [ApiV1Controller::class, 'listPosts'], 'posts.index', $readMw);
            $r->get('/posts/by-slug/{lang:[a-z]{2}}/{slug:[a-z0-9\-]+}', [ApiV1Controller::class, 'showPostBySlug'], 'posts.by_slug', $readMw);
            $r->get('/posts/{id:\d+}', [ApiV1Controller::class, 'showPost'], 'posts.show', $readMw);
            $r->post('/posts', [ApiV1Controller::class, 'createPost'], 'posts.create', $writeMw);
            $r->match([HttpMethod::PUT, HttpMethod::PATCH, HttpMethod::POST], '/posts/{id:\d+}', [ApiV1Controller::class, 'updatePost'], 'posts.update', $writeMw);
            $r->delete('/posts/{id:\d+}', [ApiV1Controller::class, 'deletePost'], 'posts.delete', $writeMw);

            // Taxonomies (Categories & Tags)
            $r->get('/taxonomies', [ApiV1Controller::class, 'listTaxonomies'], 'taxonomies.index', $readMw);
            $r->post('/taxonomies', [ApiV1Controller::class, 'createTaxonomy'], 'taxonomies.create', $writeMw);

            // Post Comments
            $r->get('/posts/{id:\d+}/comments', [ApiV1Controller::class, 'listComments'], 'comments.index', $readMw);
            $r->post('/posts/{id:\d+}/comments', [ApiV1Controller::class, 'createComment'], 'comments.create', $writeMw);

            // Admin-scope site & analytics summary
            $r->get('/stats', [ApiV1Controller::class, 'stats'], 'stats', $adminMw);
        }, [], 'api.v1.');
    }
}
