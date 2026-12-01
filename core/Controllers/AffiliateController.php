<?php

declare(strict_types=1);

namespace Core\Controllers;

use Core\Request;
use Core\Response;
use Core\SeoEngine;
use Modules\Affiliate\AffiliateManager;

/**
 * Public `/go/{slug}` Affiliate Link Cloaking Redirector Controller.
 */
final class AffiliateController
{
    public function __construct(
        private readonly AffiliateManager $affiliate,
        private readonly SeoEngine $seo,
    ) {}

    public function redirect(Request $request): Response
    {
        $slug = strtolower(trim((string) $request->routeParam('slug', '')));
        $response = $this->affiliate->resolveAndTrack($slug, $request);

        return $response ?? $this->seo->handleFallback($request);
    }
}
