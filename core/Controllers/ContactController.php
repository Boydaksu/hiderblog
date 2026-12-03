<?php

declare(strict_types=1);

namespace Core\Controllers;

use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Modules\Contact\ContactManager;

/**
 * Public endpoint for Contact Form submissions (/contact/submit).
 */
final class ContactController
{
    public function __construct(
        private readonly ContactManager $contacts,
    ) {}

    public function submit(Request $request): Response
    {
        $input = $request->allInput();
        $result = $this->contacts->submit($input, $request->ip, $request->userAgent);
        $status = (int) ($result['http_status'] ?? ($result['ok'] ? 201 : 422));

        if ($request->wantsJson) {
            return Response::json([
                'ok' => $result['ok'],
                'id' => $result['id'] ?? null,
                'status' => $result['status'] ?? null,
                'message' => $result['ok']
                    ? 'Mesajınız alındı, en kısa sürede dönüş yapılacaktır.'
                    : ($result['error'] ?? 'Mesaj gönderilemedi.'),
            ], $status)->withNoCache();
        }

        $target = trim((string) ($input['page_url'] ?? ''));
        $back = $this->sanitizeRedirectTarget($target !== '' ? $target : $request->referer, $request->host);
        $sep = str_contains($back, '?') ? '&' : '?';

        return Response::redirect(
            $back . $sep . 'contact=' . ($result['ok'] ? 'sent' : 'error'),
            HttpStatus::SEE_OTHER,
        );
    }

    private function sanitizeRedirectTarget(string $raw, string $requestHost): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1 || str_contains($trimmed, '\\')) {
            return '/';
        }

        if (str_starts_with($trimmed, '/')) {
            return Request::sanitizeLocalPath($trimmed);
        }

        $parsed = parse_url($trimmed);
        $curHost = strtolower(trim(explode(':', $requestHost)[0]));
        if (
            is_array($parsed)
            && isset($parsed['host'])
            && $curHost !== ''
            && strcasecmp((string) $parsed['host'], $curHost) === 0
        ) {
            $path = (string) ($parsed['path'] ?? '/');
            $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?' . $parsed['query'] : '';

            return Request::sanitizeLocalPath(($path === '' ? '/' : $path) . $query);
        }

        return '/';
    }
}
