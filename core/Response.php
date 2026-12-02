<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\HttpStatus;
use Core\Http\Cookie;
use InvalidArgumentException;
use JsonException;

/**
 * Immutable HTTP Response builder with LiteSpeed Cache and security header management.
 */
final class Response
{
    public private(set) int $statusCode = 200 {
        set (int $value) {
            if ($value < 100 || $value > 599) {
                throw new InvalidArgumentException(sprintf('Invalid HTTP status code: %d.', $value));
            }
            $this->statusCode = $value;
        }
    }

    public string $reasonPhrase {
        get => HttpStatus::tryFrom($this->statusCode)?->reasonPhrase() ?? 'Unknown';
    }

    public private(set) string $body = '';

    public private(set) ?string $filePath = null;

    /** @var array<string, array{name: string, values: list<string>}> */
    public private(set) array $headers = [];

    /** @var list<Cookie> */
    public private(set) array $cookies = [];

    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        string $body = '',
        HttpStatus|int $status = HttpStatus::OK,
        array $headers = [],
    ) {
        $this->body = $body;
        $this->statusCode = $status instanceof HttpStatus ? $status->value : $status;

        foreach ($headers as $name => $value) {
            if (is_array($value)) {
                foreach ($value as $item) {
                    $this->addHeaderInternal($name, $item, false);
                }
            } else {
                $this->addHeaderInternal($name, $value, true);
            }
        }
    }

    /**
     * Escapes text safely for HTML output to prevent XSS.
     */
    public static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public static function html(
        string $html,
        HttpStatus|int $status = HttpStatus::OK,
        array $headers = [],
    ): self {
        return new self(
            body: $html,
            status: $status,
            headers: array_merge(['Content-Type' => 'text/html; charset=UTF-8'], $headers),
        );
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public static function json(
        mixed $data,
        HttpStatus|int $status = HttpStatus::OK,
        array $headers = [],
        int $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ): self {
        try {
            $encoded = json_encode($data, $flags | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Failed to encode JSON response: ' . $e->getMessage(), 0, $e);
        }

        return new self(
            body: $encoded,
            status: $status,
            headers: array_merge(['Content-Type' => 'application/json; charset=UTF-8'], $headers),
        );
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public static function text(
        string $text,
        HttpStatus|int $status = HttpStatus::OK,
        array $headers = [],
    ): self {
        return new self(
            body: $text,
            status: $status,
            headers: array_merge(['Content-Type' => 'text/plain; charset=UTF-8'], $headers),
        );
    }

    /**
     * Returns clean Markdown output (used by /llms.txt and AI bot .md endpoints).
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function markdown(
        string $markdown,
        HttpStatus|int $status = HttpStatus::OK,
        array $headers = [],
    ): self {
        return new self(
            body: $markdown,
            status: $status,
            headers: array_merge(['Content-Type' => 'text/markdown; charset=UTF-8'], $headers),
        );
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    public static function xml(
        string $xml,
        HttpStatus|int $status = HttpStatus::OK,
        array $headers = [],
    ): self {
        return new self(
            body: $xml,
            status: $status,
            headers: array_merge(['Content-Type' => 'application/xml; charset=UTF-8'], $headers),
        );
    }

    public static function redirect(
        string $url,
        HttpStatus|int $status = HttpStatus::FOUND,
    ): self {
        $code = $status instanceof HttpStatus ? $status->value : $status;
        if ($code < 300 || $code > 308) {
            throw new InvalidArgumentException(sprintf('Invalid redirect status code: %d.', $code));
        }

        self::assertSafeHeaderValue($url);

        return new self(
            body: '',
            status: $code,
            headers: [
                'Location' => $url,
                'Cache-Control' => $code === 301 || $code === 308 ? 'public, max-age=3600' : 'no-store',
            ],
        );
    }

    public static function noContent(): self
    {
        return new self(body: '', status: HttpStatus::NO_CONTENT);
    }

    /**
     * Streams a local file from disk in 64 KB chunks without buffering the full payload in RAM.
     */
    public static function file(
        string $path,
        string $contentType,
        string $downloadName,
        HttpStatus|int $status = HttpStatus::OK,
    ): self {
        $safeName = preg_replace('/[^a-zA-Z0-9._\-]/', '_', basename($downloadName)) ?: 'download.bin';
        self::assertSafeHeaderValue($safeName);
        self::assertSafeHeaderValue($contentType);

        $size = is_file($path) ? (int) @filesize($path) : 0;
        $resp = new self(
            body: '',
            status: $status,
            headers: [
                'Content-Type' => $contentType,
                'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
                'Content-Length' => (string) max(0, $size),
            ],
        );
        $resp->filePath = $path;

        return $resp;
    }

    /**
     * Creates a standardized, XSS-safe error response in HTML or JSON format.
     */
    public static function error(
        HttpStatus|int $status,
        string $message = '',
        bool $asJson = false,
    ): self {
        $enum = $status instanceof HttpStatus ? $status : HttpStatus::tryFrom($status);
        $code = $status instanceof HttpStatus ? $status->value : $status;
        $title = $enum?->reasonPhrase() ?? 'Error';
        $detail = $message !== '' ? $message : $title;

        if ($asJson) {
            return self::json([
                'error' => true,
                'status' => $code,
                'title' => $title,
                'message' => $detail,
            ], $code)->withNoCache();
        }

        $safeTitle = self::escape($title);
        $safeDetail = self::escape($detail);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>{$code} - {$safeTitle}</title>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--fg:#0f172a;--muted:#475569;--card:#ffffff;--border:#e2e8f0}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--fg:#f1f5f9;--muted:#94a3b8;--card:#111827;--border:#1e293b}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;padding:1.5rem}
main{max-width:32rem;width:100%;background:var(--card);border:1px solid var(--border);border-radius:12px;padding:2rem}
h1{margin:0 0 .5rem;font-size:1.75rem;line-height:1.2}
p{margin:0;color:var(--muted);line-height:1.6}
</style>
</head>
<body>
<main>
<h1>{$code} &mdash; {$safeTitle}</h1>
<p>{$safeDetail}</p>
</main>
</body>
</html>
HTML;

        return self::html($html, $code)->withNoCache();
    }

    /**
     * Standalone, XSS-safe notice page (e.g. newsletter confirm/unsubscribe result) with a link back to the site.
     */
    public static function notice(
        string $title,
        string $message,
        bool $isSuccess,
        string $backPath,
        string $siteName,
        HttpStatus|int $status = HttpStatus::OK,
    ): self {
        $e = static fn(string $v): string => self::escape($v);
        $badgeColor = $isSuccess ? '#15803d' : '#b91c1c';
        $badgeText = $isSuccess ? 'Başarılı' : 'Uyarı';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>{$e($title)} &mdash; {$e($siteName)}</title>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--card:#ffffff;--fg:#0f172a;--muted:#475569;--border:#e2e8f0;--accent:#2563eb}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--card:#111827;--fg:#f1f5f9;--muted:#94a3b8;--border:#1e293b;--accent:#60a5fa}}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.5rem;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
main{max-width:32rem;width:100%;padding:2rem;background:var(--card);border:1px solid var(--border);border-radius:14px;text-align:center}
.pill{display:inline-block;padding:.2rem .65rem;border-radius:999px;font-size:.78rem;font-weight:700;color:#fff;background:{$badgeColor}}
h1{margin:.9rem 0 .6rem;font-size:1.45rem}
p{margin:0 0 1.5rem;color:var(--muted);line-height:1.6}
a{display:inline-block;padding:.6rem 1.2rem;border-radius:8px;background:var(--accent);color:#fff;text-decoration:none;font-weight:600}
</style>
</head>
<body>
<main>
<span class="pill">{$e($badgeText)}</span>
<h1>{$e($title)}</h1>
<p>{$e($message)}</p>
<a href="{$e($backPath)}">&larr; Siteye Dön</a>
</main>
</body>
</html>
HTML;

        return self::html($html, $status)->withNoCache();
    }

    public function withStatus(HttpStatus|int $status): self
    {
        $clone = clone $this;
        $clone->statusCode = $status instanceof HttpStatus ? $status->value : $status;

        return $clone;
    }

    public function withBody(string $body): self
    {
        $clone = clone $this;
        $clone->body = $body;

        return $clone;
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->addHeaderInternal($name, $value, true);

        return $clone;
    }

    public function withAddedHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->addHeaderInternal($name, $value, false);

        return $clone;
    }

    public function withoutHeader(string $name): self
    {
        $clone = clone $this;
        unset($clone->headers[strtolower(trim($name))]);

        return $clone;
    }

    public function header(string $name): ?string
    {
        $key = strtolower(trim($name));
        if (!isset($this->headers[$key])) {
            return null;
        }

        return implode(', ', $this->headers[$key]['values']);
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower(trim($name))]);
    }

    public function withCookie(Cookie $cookie): self
    {
        $clone = clone $this;
        $clone->cookies[] = $cookie;

        return $clone;
    }

    /**
     * Applies standard browser/CDN Cache-Control directives.
     */
    public function withCacheControl(
        int $maxAge,
        bool $public = true,
        ?int $staleWhileRevalidate = null,
    ): self {
        $ttl = max(0, $maxAge);
        $directives = [
            $public ? 'public' : 'private',
            'max-age=' . $ttl,
        ];

        // Public HTML: browsers revalidate every time (cheap 304 via ETag) so a theme or content
        // update shows at once; shared caches (LiteSpeed, CDN) keep the full TTL via s-maxage.
        if ($public && $ttl > 0 && str_starts_with(strtolower((string) ($this->header('Content-Type') ?? '')), 'text/html')) {
            $directives = ['public', 'max-age=0', 's-maxage=' . $ttl, 'must-revalidate'];
        }

        if ($staleWhileRevalidate !== null && $staleWhileRevalidate > 0) {
            $directives[] = 'stale-while-revalidate=' . $staleWhileRevalidate;
        }

        return $this->withHeader('Cache-Control', implode(', ', $directives));
    }

    /**
     * Disables all browser, proxy, and LiteSpeed caching for this response.
     */
    public function withNoCache(): self
    {
        return $this
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-LiteSpeed-Cache-Control', 'no-cache');
    }

    /**
     * Sets LiteSpeed Cache (LSCache) response headers with optional targeted cache tags.
     *
     * @param list<string> $tags
     */
    public function withLiteSpeedCache(int $maxAge, array $tags = [], bool $public = true): self
    {
        $ttl = max(0, $maxAge);
        $visibility = $public ? 'public' : 'private';

        $response = $this->withHeader('X-LiteSpeed-Cache-Control', sprintf('%s,max-age=%d', $visibility, $ttl));

        $cleanTags = array_values(array_filter(array_map(
            static fn(string $tag): string => preg_replace('/[^a-zA-Z0-9._:-]/', '', $tag) ?? '',
            $tags,
        ), static fn(string $tag): bool => $tag !== ''));

        if ($cleanTags !== []) {
            $response = $response->withHeader('X-LiteSpeed-Tag', implode(',', $cleanTags));
        }

        return $response;
    }

    /**
     * Instructs LiteSpeed Web Server to purge cached entries matching the given tags.
     *
     * @param list<string> $tags
     */
    public function withLiteSpeedPurge(array $tags = ['*']): self
    {
        $formatted = [];

        foreach ($tags as $tag) {
            $trimmed = trim($tag);
            if ($trimmed === '*') {
                $formatted[] = '*';
                continue;
            }

            $clean = preg_replace('/[^a-zA-Z0-9._:-]/', '', $trimmed) ?? '';
            if ($clean !== '') {
                $formatted[] = 'tag=' . $clean;
            }
        }

        if ($formatted === []) {
            $formatted = ['*'];
        }

        return $this->withHeader('X-LiteSpeed-Purge', implode(',', $formatted));
    }

    public function withETag(string $etag, bool $weak = false): self
    {
        $clean = trim($etag, "\" \t\r\n");
        $value = ($weak ? 'W/' : '') . '"' . $clean . '"';

        return $this->withHeader('ETag', $value);
    }

    /**
     * Applies baseline HTTP security headers without overwriting explicitly customized headers.
     */
    public function withSecurityHeaders(bool $isHttps = false, ?string $csp = null): self
    {
        $response = $this;

        $defaults = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        ];

        foreach ($defaults as $name => $value) {
            if (!$response->hasHeader($name)) {
                $response = $response->withHeader($name, $value);
            }
        }

        if ($csp !== null && $csp !== '' && !$response->hasHeader('Content-Security-Policy')) {
            $response = $response->withHeader('Content-Security-Policy', $csp);
        }

        if ($isHttps && !$response->hasHeader('Strict-Transport-Security')) {
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    /**
     * Emits HTTP status code, headers, cookies, and response body to the client.
     */
    public function send(bool $headOnly = false): void
    {
        if (!headers_sent()) {
            http_response_code($this->statusCode);

            foreach ($this->headers as $entry) {
                $replace = true;
                foreach ($entry['values'] as $value) {
                    header($entry['name'] . ': ' . $value, $replace);
                    $replace = false;
                }
            }

            foreach ($this->cookies as $cookie) {
                setcookie($cookie->name, $cookie->value, $cookie->toOptions());
            }
        }

        if ($headOnly || $this->statusCode === 204 || $this->statusCode === 304) {
            return;
        }

        if ($this->filePath !== null && is_file($this->filePath)) {
            $fp = @fopen($this->filePath, 'rb');
            if ($fp !== false) {
                while (!feof($fp)) {
                    $chunk = fread($fp, 65536);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                }
                fclose($fp);
            }

            return;
        }

        echo $this->body;
    }

    private function addHeaderInternal(string $name, string $value, bool $replace): void
    {
        $trimmedName = trim($name);
        if ($trimmedName === '' || preg_match('/^[A-Za-z0-9\-]+$/', $trimmedName) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid HTTP header name: "%s".', $name));
        }

        self::assertSafeHeaderValue($value);
        $key = strtolower($trimmedName);

        if ($replace || !isset($this->headers[$key])) {
            $this->headers[$key] = [
                'name' => $trimmedName,
                'values' => [$value],
            ];
            return;
        }

        $this->headers[$key]['values'][] = $value;
    }

    private static function assertSafeHeaderValue(string $value): void
    {
        if (str_contains($value, "\r") || str_contains($value, "\n") || str_contains($value, "\0")) {
            throw new InvalidArgumentException('HTTP header value contains forbidden CR, LF, or NUL bytes.');
        }
    }
}
