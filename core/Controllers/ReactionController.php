<?php

declare(strict_types=1);

namespace Core\Controllers;

use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Modules\Reactions\ReactionManager;

/**
 * Cookieless reaction endpoint (POST /_hb/react).
 */
final class ReactionController
{
    public function __construct(
        private readonly ReactionManager $reactions,
    ) {}

    public function react(Request $request): Response
    {
        $payload = $request->allInput();
        $postId = (int) ($payload['post_id'] ?? 0);
        $reaction = (string) ($payload['reaction'] ?? '');

        $result = $this->reactions->record($postId, $reaction, $request->ip);
        $status = (int) ($result['http_status'] ?? ($result['ok'] ? 200 : 422));

        return Response::json([
            'ok' => $result['ok'],
            'duplicate' => (bool) ($result['duplicate'] ?? false),
            'counts' => $result['counts'],
            'error' => $result['error'] ?? null,
        ], $status)->withNoCache();
    }
}
