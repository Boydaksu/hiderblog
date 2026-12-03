<?php

declare(strict_types=1);

namespace Core\Controllers;

use Core\Content\CommentEngine;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security;
use Modules\Analytics\AnalyticsEngine;

/**
 * Public endpoints for zero-cookie analytics beacons (/_hb/a) and spam-protected comments (/comments).
 */
final class EngagementController
{
    public function __construct(
        private readonly AnalyticsEngine $analytics,
        private readonly CommentEngine $comments,
        private readonly Security $security,
    ) {}

    /** Beacons one visitor (IP) may send per window: a page view plus a reading-time beacon per page. */
    private const BEACON_LIMIT = 120;
    private const BEACON_WINDOW_SECONDS = 600;

    /**
     * Receives zero-cookie page view and active reading-time beacons via navigator.sendBeacon().
     */
    public function trackAnalytics(Request $request): Response
    {
        $payload = $request->allInput();
        $path = trim((string) ($payload['path'] ?? ''));
        $postId = isset($payload['post_id']) && is_numeric($payload['post_id']) ? (int) $payload['post_id'] : null;
        $event = strtolower(trim((string) ($payload['event'] ?? 'view')));
        $seconds = (int) ($payload['seconds'] ?? 0);

        // Unauthenticated endpoint: a script posting random paths must not be able to grow the table
        // without bound. Over the limit the beacon is accepted and dropped (204, nothing to retry).
        $limit = $this->security->consumeWindowLimit('analytics_beacon', $request->ip, self::BEACON_LIMIT, self::BEACON_WINDOW_SECONDS);
        if ($path !== '' && $limit['allowed']) {
            $this->analytics->recordHit(
                path: $path,
                postId: $postId,
                eventType: $event === 'duration' ? 'duration' : 'view',
                readSeconds: $seconds,
                ipAddress: $request->ip,
                userAgent: $request->userAgent,
            );
        }

        return Response::noContent()->withNoCache();
    }

    /**
     * Handles public comment submission protected by Honeypot + Signed Timer + Cloudflare Turnstile + Rate Limit.
     */
    public function submitComment(Request $request): Response
    {
        $input = $request->allInput();
        $postId = (int) ($input['post_id'] ?? 0);

        $result = $this->comments->submit($postId, $input, $request->ip);
        $status = (int) ($result['http_status'] ?? ($result['ok'] ? 201 : 422));

        if ($request->wantsJson) {
            return Response::json([
                'ok' => $result['ok'],
                'id' => $result['id'] ?? null,
                'status' => $result['status'] ?? null,
                'message' => $result['ok']
                    ? 'Yorumunuz alındı, yönetici onayından sonra yayınlanacaktır.'
                    : ($result['error'] ?? 'Yorum gönderilemedi.'),
            ], $status)->withNoCache();
        }

        if ($result['ok']) {
            $back = $this->sanitizeRedirectReferer($request->referer, $request->host);
            $sep = str_contains($back, '?') ? '&' : '?';
            return Response::redirect($back . $sep . 'comment=submitted', HttpStatus::SEE_OTHER);
        }

        return Response::error($status, (string) ($result['error'] ?? 'Yorum gönderilemedi.'), false);
    }

    private function sanitizeRedirectReferer(string $referer, string $requestHost): string
    {
        $trimmed = trim($referer);
        if ($trimmed === '' || preg_match('/[\r\n\0]/', $trimmed) === 1) {
            return '/';
        }

        if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//')) {
            return $trimmed;
        }

        $parsed = parse_url($trimmed);
        if (!is_array($parsed) || empty($parsed['host'])) {
            return '/';
        }

        $refHost = strtolower((string) $parsed['host']);
        $curHost = strtolower(trim(explode(':', $requestHost)[0]));
        if ($curHost === '' || $refHost !== $curHost) {
            return '/';
        }

        $path = (string) ($parsed['path'] ?? '/');
        if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            $path = '/';
        }

        return $path . (!empty($parsed['query']) ? '?' . $parsed['query'] : '');
    }
}
