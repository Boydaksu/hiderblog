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
        if ($trimmed === '' || preg_match('/[\r\n\0]/', $trimmed) === 1) {
            return '/';
        }

        if (str_starts_with($trimmed, '/')) {
            return self::isSafeLocalPath($trimmed) ? $trimmed : '/';
        }

        $parsed = parse_url($trimmed);
        if (is_array($parsed) && isset($parsed['host']) && strcasecmp((string) $parsed['host'], $requestHost) === 0) {
            $path = (string) ($parsed['path'] ?? '/');
            $query = isset($parsed['query']) ? '?' . $parsed['query'] : '';
            $target = ($path === '' ? '/' : $path) . $query;
            return self::isSafeLocalPath($target) ? $target : '/';
        }

        return '/';
    }

    /**
     * A same-site path: one leading slash, not followed by another slash or a backslash
     * (browsers read "//x" and "/\x" as another host), and no backslashes or control chars at all.
     */
    private static function isSafeLocalPath(string $path): bool
    {
        return str_starts_with($path, '/')
            && !str_starts_with($path, '//')
            && !str_contains($path, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }
}
