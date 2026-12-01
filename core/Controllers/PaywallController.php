<?php

declare(strict_types=1);

namespace Core\Controllers;

use Core\Content\ContentLocker;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;

/**
 * Public Content Lock Unlock Endpoint (`POST /_hb/unlock`) for Lead Capture (Email) paywalls.
 */
final class PaywallController
{
    public function __construct(
        private readonly ContentLocker $locker,
    ) {}

    public function unlock(Request $request): Response
    {
        $email = (string) ($request->input('email') ?? '');
        $postId = (int) ($request->input('post_id') ?? 0);
        $honeypot = (string) ($request->input('website_url') ?? '');
        $formToken = (string) ($request->input('_lock_token') ?? '');
        $marketingConsent = (bool) ($request->input('marketing_consent') ?? $request->input('consent') ?? false);
        $returnUrl = $this->sanitizeReturnPath((string) ($request->input('return_url') ?? '/'));

        $result = $this->locker->unlockWithEmail(
            rawEmail: $email,
            postId: $postId,
            request: $request,
            honeypot: $honeypot,
            formToken: $formToken !== '' ? $formToken : null,
            marketingConsent: $marketingConsent,
        );

        if (!$result['ok']) {
            $status = match ($result['error_code'] ?? '') {
                'rate_limit' => HttpStatus::TOO_MANY_REQUESTS,
                'missing_token', 'invalid_token' => HttpStatus::UNPROCESSABLE_ENTITY,
                default => HttpStatus::UNPROCESSABLE_ENTITY,
            };

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => false,
                    'error' => $result['error'] ?? 'Kilit açılamadı.',
                    'error_code' => $result['error_code'] ?? 'error',
                ], $status)->withNoCache();
            }

            $sep = str_contains($returnUrl, '?') ? '&' : '?';

            return Response::redirect(
                $returnUrl . $sep . 'lock_error=' . rawurlencode((string) ($result['error_code'] ?? 'error')),
                HttpStatus::SEE_OTHER,
            )->withNoCache();
        }

        $cookie = $result['cookie'];

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'unlocked' => true,
                'redirect_url' => $returnUrl,
            ], HttpStatus::OK)
                ->withCookie($cookie)
                ->withNoCache();
        }

        $sep = str_contains($returnUrl, '?') ? '&' : '?';

        return Response::redirect($returnUrl . $sep . 'unlocked=1', HttpStatus::SEE_OTHER)
            ->withCookie($cookie)
            ->withNoCache();
    }

    /**
     * Prevents open redirects by allowing only local relative paths starting with a single "/".
     */
    private function sanitizeReturnPath(string $raw): string
    {
        $clean = trim(str_replace(["\0", "\r", "\n"], '', $raw));
        if ($clean === '' || !str_starts_with($clean, '/') || str_starts_with($clean, '//')) {
            return '/';
        }

        $parsedPath = parse_url($clean, PHP_URL_PATH);

        return is_string($parsedPath) && str_starts_with($parsedPath, '/') ? $parsedPath : '/';
    }
}
