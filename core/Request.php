<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\HttpMethod;
use JsonException;

/**
 * Immutable HTTP Request abstraction with safe proxy handling and content negotiation helpers.
 */
final class Request
{
    public private(set) HttpMethod $method;

    public private(set) string $uri;

    public private(set) string $path;

    /** @var array<string, mixed> */
    public private(set) array $query;

    /** @var array<string, mixed> */
    public private(set) array $post;

    /** @var array<string, string> */
    public private(set) array $cookies;

    /** @var array<string, mixed> */
    public private(set) array $files;

    /** @var array<string, string> */
    public private(set) array $headers;

    /** @var array<string, mixed> */
    public private(set) array $server;

    public private(set) string $rawBody;

    /** @var array<string, string> */
    public private(set) array $routeParams = [];

    /** @var list<string> */
    public private(set) array $trustedProxies = [];

    public private(set) string $cspNonce = '';

    public private(set) string $correlationId = '';

    /** @var array<string, mixed>|null */
    private ?array $parsedJson = null;

    public bool $isSecure {
        get {
            $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
            if ($https !== '' && $https !== 'off' && $https !== '0') {
                return true;
            }

            if (strtolower((string) ($this->server['REQUEST_SCHEME'] ?? '')) === 'https') {
                return true;
            }

            if ((int) ($this->server['SERVER_PORT'] ?? 0) === 443) {
                return true;
            }

            if ($this->isFromTrustedProxy()) {
                $forwardedProto = strtolower((string) ($this->header('x-forwarded-proto') ?? ''));
                $firstProto = trim(explode(',', $forwardedProto)[0]);
                if ($firstProto === 'https') {
                    return true;
                }
            }

            return false;
        }
    }

    public string $scheme {
        get => $this->isSecure ? 'https' : 'http';
    }

    public string $host {
        get {
            $rawHost = '';

            if ($this->isFromTrustedProxy()) {
                $forwardedHost = $this->header('x-forwarded-host');
                if ($forwardedHost !== null && $forwardedHost !== '') {
                    $rawHost = trim(explode(',', $forwardedHost)[0]);
                }
            }

            if ($rawHost === '') {
                $rawHost = $this->header('host')
                    ?? (string) ($this->server['SERVER_NAME'] ?? 'localhost');
            }

            // Strip any illegal characters to prevent host header injection
            $sanitized = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', trim($rawHost)) ?? 'localhost';

            return $sanitized !== '' ? strtolower($sanitized) : 'localhost';
        }
    }

    public string $fullUrl {
        get {
            $queryString = (string) ($this->server['QUERY_STRING'] ?? '');
            if ($queryString === '' && $this->query !== []) {
                $queryString = http_build_query($this->query);
            }

            $base = $this->scheme . '://' . $this->host . $this->path;

            return $queryString !== '' ? $base . '?' . $queryString : $base;
        }
    }

    public string $ip {
        get {
            $remoteAddr = (string) ($this->server['REMOTE_ADDR'] ?? '127.0.0.1');

            if ($this->isFromTrustedProxy()) {
                $cfIp = $this->header('cf-connecting-ip');
                if ($cfIp !== null && trim($cfIp) !== '' && filter_var(trim($cfIp), FILTER_VALIDATE_IP) !== false) {
                    return trim($cfIp);
                }

                $xRealIp = $this->header('x-real-ip');
                if ($xRealIp !== null && trim($xRealIp) !== '' && filter_var(trim($xRealIp), FILTER_VALIDATE_IP) !== false) {
                    return trim($xRealIp);
                }

                // Traverse X-Forwarded-For right-to-left skipping trusted proxies to resist header spoofing
                $xff = $this->header('x-forwarded-for');
                if ($xff !== null && $xff !== '') {
                    $parts = array_reverse(array_map('trim', explode(',', $xff)));
                    $lastValid = null;
                    foreach ($parts as $ip) {
                        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                            continue;
                        }
                        $lastValid = $ip;
                        if (!$this->isIpInTrustedProxies($ip)) {
                            return $ip;
                        }
                    }
                    if ($lastValid !== null) {
                        return $lastValid;
                    }
                }
            }

            return filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '127.0.0.1';
        }
    }

    public string $userAgent {
        get => $this->header('user-agent') ?? '';
    }

    public string $referer {
        get => $this->header('referer') ?? '';
    }

    public bool $isAjax {
        get => strtolower($this->header('x-requested-with') ?? '') === 'xmlhttprequest';
    }

    public bool $wantsJson {
        get {
            $accept = strtolower($this->header('accept') ?? '');

            return str_contains($accept, 'application/json')
                || str_contains($accept, '+json')
                || $this->isAjax;
        }
    }

    public bool $wantsMarkdown {
        get {
            $accept = strtolower($this->header('accept') ?? '');

            return str_contains($accept, 'text/markdown')
                || str_ends_with(strtolower($this->path), '.md');
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $cookies
     * @param array<string, mixed> $files
     * @param array<string, string> $headers
     * @param array<string, mixed> $server
     * @param list<string> $trustedProxies
     */
    public function __construct(
        HttpMethod $method,
        string $uri,
        array $query = [],
        array $post = [],
        array $cookies = [],
        array $files = [],
        array $headers = [],
        array $server = [],
        string $rawBody = '',
        array $trustedProxies = [],
    ) {
        $this->method = $method;
        $this->uri = $uri === '' ? '/' : $uri;
        $this->path = self::normalizePath($this->uri);
        $this->query = $query;
        $this->post = $post;
        $this->cookies = $cookies;
        $this->files = $files;
        $this->headers = self::normalizeHeaders($headers);
        $this->server = $server;
        $this->rawBody = $rawBody;
        $this->trustedProxies = $trustedProxies;
        $this->cspNonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $incomingCorr = $this->headers['x-correlation-id'] ?? $this->headers['x-request-id'] ?? '';
        $this->correlationId = preg_match('/\A[a-zA-Z0-9._-]{8,64}\z/', $incomingCorr) === 1
            ? $incomingCorr
            : bin2hex(random_bytes(12));
    }

    /**
     * Captures the current HTTP request from PHP superglobals.
     *
     * @param list<string> $trustedProxies
     */
    public static function capture(array $trustedProxies = []): self
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;
        /** @var array<string, mixed> $query */
        $query = $_GET;
        /** @var array<string, mixed> $post */
        $post = $_POST;
        /** @var array<string, string> $cookies */
        $cookies = [];
        foreach ($_COOKIE as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $cookies[$k] = (string) $v;
            }
        }
        /** @var array<string, mixed> $files */
        $files = $_FILES;

        $headers = self::extractHeadersFromServer($server);
        $rawBody = file_get_contents('php://input');
        $rawBody = is_string($rawBody) ? $rawBody : '';

        $rawMethod = (string) ($server['REQUEST_METHOD'] ?? 'GET');
        $method = HttpMethod::fromString($rawMethod);

        // Allow HTML forms to tunnel PUT/PATCH/DELETE via POST + _method field
        if ($method === HttpMethod::POST) {
            $override = $post['_method'] ?? ($headers['x-http-method-override'] ?? null);
            if (is_string($override)) {
                $candidate = HttpMethod::tryFrom(strtoupper(trim($override)));
                if (in_array($candidate, [HttpMethod::PUT, HttpMethod::PATCH, HttpMethod::DELETE], true)) {
                    $method = $candidate;
                }
            }
        }

        $uri = (string) ($server['REQUEST_URI'] ?? '/');

        return new self(
            method: $method,
            uri: $uri,
            query: $query,
            post: $post,
            cookies: $cookies,
            files: $files,
            headers: $headers,
            server: $server,
            rawBody: $rawBody,
            trustedProxies: $trustedProxies,
        );
    }

    /**
     * Creates a synthetic Request instance (useful for CLI execution, sub-requests, and tests).
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $cookies
     * @param array<string, mixed> $files
     * @param array<string, string> $headers
     * @param array<string, mixed> $server
     * @param list<string> $trustedProxies
     */
    public static function create(
        HttpMethod|string $method = HttpMethod::GET,
        string $uri = '/',
        array $query = [],
        array $post = [],
        array $cookies = [],
        array $files = [],
        array $headers = [],
        array $server = [],
        string $rawBody = '',
        array $trustedProxies = [],
    ): self {
        $httpMethod = $method instanceof HttpMethod ? $method : HttpMethod::fromString($method);

        $parsedQuery = [];
        $queryStr = parse_url($uri, PHP_URL_QUERY);
        if (is_string($queryStr) && $queryStr !== '') {
            parse_str($queryStr, $parsedQuery);
        }

        /** @var array<string, mixed> $mergedQuery */
        $mergedQuery = array_merge($parsedQuery, $query);

        $defaultServer = [
            'REQUEST_METHOD' => $httpMethod->value,
            'REQUEST_URI' => $uri,
            'REMOTE_ADDR' => '127.0.0.1',
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => 80,
            'REQUEST_SCHEME' => 'http',
            'QUERY_STRING' => is_string($queryStr) ? $queryStr : '',
        ];

        return new self(
            method: $httpMethod,
            uri: $uri,
            query: $mergedQuery,
            post: $post,
            cookies: $cookies,
            files: $files,
            headers: $headers,
            server: array_merge($defaultServer, $server),
            rawBody: $rawBody,
            trustedProxies: $trustedProxies,
        );
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $key = strtolower(trim($name));

        return $this->headers[$key] ?? $default;
    }

    public function hasHeader(string $name): bool
    {
        return array_key_exists(strtolower(trim($name)), $this->headers);
    }

    /**
     * Validates raw Host (or trusted X-Forwarded-Host) header syntax against host-injection payloads.
     */
    public function isValidHostSyntax(): bool
    {
        $candidates = [];

        $directHost = $this->header('host');
        if ($directHost !== null && $directHost !== '') {
            $candidates[] = $directHost;
        }

        if ($this->isFromTrustedProxy()) {
            $fwdHost = $this->header('x-forwarded-host');
            if ($fwdHost !== null && $fwdHost !== '') {
                $candidates[] = trim(explode(',', $fwdHost)[0]);
            }
        }

        foreach ($candidates as $raw) {
            if (preg_match('/^(\[[a-fA-F0-9:]+\]|[a-zA-Z0-9](?:[a-zA-Z0-9\-]*[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9\-]*[a-zA-Z0-9])?)*)(?::(\d{1,5}))?$/', trim($raw), $m) !== 1) {
                return false;
            }
            if (isset($m[2]) && ((int) $m[2] < 1 || (int) $m[2] > 65535)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns normalized host without port (preserving IPv6 brackets).
     */
    public function hostWithoutPort(): string
    {
        $host = strtolower(trim($this->host));
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');
            return $end !== false ? substr($host, 0, $end + 1) : $host;
        }

        $colon = strrpos($host, ':');

        return $colon !== false ? substr($host, 0, $colon) : $host;
    }

    public function queryParam(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function postParam(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $default;
    }

    /**
     * Retrieves input from parsed JSON body, POST body, or query string (in that precedence order).
     */
    public function input(string $key, mixed $default = null): mixed
    {
        $json = $this->json();
        if (array_key_exists($key, $json)) {
            return $json[$key];
        }

        if (array_key_exists($key, $this->post)) {
            return $this->post[$key];
        }

        if (array_key_exists($key, $this->query)) {
            return $this->query[$key];
        }

        return $default;
    }

    /**
     * Returns merged input from query, POST, and JSON payload.
     *
     * @return array<string, mixed>
     */
    public function allInput(): array
    {
        return array_merge($this->query, $this->post, $this->json());
    }

    public function cookie(string $key, ?string $default = null): ?string
    {
        return $this->cookies[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function file(string $key): ?array
    {
        $file = $this->files[$key] ?? null;

        return is_array($file) ? $file : null;
    }

    /**
     * Lazily decodes JSON request body as an associative array.
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if ($this->parsedJson !== null) {
            return $this->parsedJson;
        }

        $contentType = strtolower($this->header('content-type') ?? '');
        if ($this->rawBody === '' || (!str_contains($contentType, 'application/json') && !str_contains($contentType, '+json'))) {
            $this->parsedJson = [];
            return $this->parsedJson;
        }

        try {
            $decoded = json_decode($this->rawBody, true, 64, JSON_THROW_ON_ERROR);
            $this->parsedJson = is_array($decoded) ? $decoded : [];
        } catch (JsonException) {
            $this->parsedJson = [];
        }

        return $this->parsedJson;
    }

    /**
     * Extracts a Bearer token from the Authorization header if present.
     */
    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth === null) {
            return null;
        }

        if (preg_match('/^\s*Bearer\s+(.+)\s*$/i', $auth, $matches) === 1) {
            $token = trim($matches[1]);
            return $token !== '' ? $token : null;
        }

        return null;
    }

    public function isMethod(HttpMethod|string $method): bool
    {
        $target = $method instanceof HttpMethod ? $method : HttpMethod::fromString($method);

        return $this->method === $target;
    }

    public function routeParam(string $key, mixed $default = null): mixed
    {
        return $this->routeParams[$key] ?? $default;
    }

    /**
     * Returns a cloned Request populated with matched route parameters.
     *
     * @param array<string, string> $params
     */
    public function withRouteParams(array $params): self
    {
        $clone = clone $this;
        $clone->routeParams = $params;

        return $clone;
    }

    /**
     * Returns a cloned Request with updated trusted proxy IP/CIDR entries.
     *
     * @param list<string> $proxies
     */
    public function withTrustedProxies(array $proxies): self
    {
        $clone = clone $this;
        $clone->trustedProxies = $proxies;

        return $clone;
    }

    private function isFromTrustedProxy(): bool
    {
        if ($this->trustedProxies === []) {
            return false;
        }

        $remoteAddr = (string) ($this->server['REMOTE_ADDR'] ?? '');
        if ($remoteAddr === '' || filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $this->isIpInTrustedProxies($remoteAddr);
    }

    private function isIpInTrustedProxies(string $ip): bool
    {
        foreach ($this->trustedProxies as $proxy) {
            $cleanProxy = trim((string) $proxy);
            if ($cleanProxy === '' || $cleanProxy === '*') {
                continue; // Never allow wildcard trusted proxy (fail-closed against IP spoofing)
            }

            if ($cleanProxy === $ip) {
                return true;
            }

            if (str_contains($cleanProxy, '/') && self::ipMatchesCidr($ip, $cleanProxy)) {
                return true;
            }
        }

        return false;
    }

    private static function ipMatchesCidr(string $ip, string $cidr): bool
    {
        [$subnet, $prefixLength] = explode('/', $cidr, 2);
        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);

        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = (int) $prefixLength;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits > 0) {
            $mask = (~((1 << (8 - $remainingBits)) - 1)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validates a relative/local path (blocking "//", "\", control chars, schemes, and hosts).
     */
    public static function sanitizeLocalPath(string $raw, string $fallback = '/'): string
    {
        $clean = trim($raw);
        if (
            $clean === ''
            || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1
            || str_contains($clean, '\\')
            || !str_starts_with($clean, '/')
            || str_starts_with($clean, '//')
        ) {
            return $fallback;
        }

        $parsed = parse_url($clean);
        if (!is_array($parsed) || isset($parsed['scheme']) || isset($parsed['host']) || isset($parsed['user'])) {
            return $fallback;
        }

        $path = (string) ($parsed['path'] ?? '/');
        if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $fallback;
        }

        $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?' . $parsed['query'] : '';

        return $path . $query;
    }

    private static function normalizePath(string $uri): string
    {
        $rawPath = parse_url($uri, PHP_URL_PATH);
        $path = is_string($rawPath) ? rawurldecode($rawPath) : '/';
        $path = str_replace("\0", '', $path);
        $path = preg_replace('#/+#', '/', $path) ?? '/';

        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        return $path === '' ? '/' : $path;
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $key = strtolower(trim($name));
            if ($key !== '') {
                $normalized[$key] = trim($value);
            }
        }

        return $normalized;
    }

    /**
     * Extracts HTTP headers reliably across Apache, LiteSpeed, Nginx, and PHP-FPM.
     *
     * @param array<string, mixed> $server
     * @return array<string, string>
     */
    private static function extractHeadersFromServer(array $server): array
    {
        $headers = [];

        foreach ($server as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $headerName = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$headerName] = trim((string) $value);
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $headerName = strtolower(str_replace('_', '-', $key));
                $headers[$headerName] = trim((string) $value);
            }
        }

        // Handle Authorization header forwarded via Apache/LiteSpeed rewrite rule
        if (!isset($headers['authorization'])) {
            $redirectAuth = $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
            if (is_string($redirectAuth) && $redirectAuth !== '') {
                $headers['authorization'] = trim($redirectAuth);
            }
        }

        return $headers;
    }
}
