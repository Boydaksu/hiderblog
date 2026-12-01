<?php

declare(strict_types=1);

namespace Core\Security;

/**
 * Bounded HTTP response returned by SafeHttpClient::request() (SEC-04).
 */
final readonly class SafeHttpResponse
{
    /**
     * @param array<string, string> $headers Lowercase response headers
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public string $effectiveUrl,
        public string $resolvedIp,
        public int $redirectsFollowed = 0,
        public int $bytesRead = 0,
        public float $latencyMs = 0.0,
    ) {}

    public function isSuccess(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower(trim($name))] ?? null;
    }
}
