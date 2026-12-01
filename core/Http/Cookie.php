<?php

declare(strict_types=1);

namespace Core\Http;

use InvalidArgumentException;

/**
 * Immutable HTTP Cookie value object with secure defaults (HttpOnly, SameSite=Strict).
 */
final readonly class Cookie
{
    public string $sameSite;

    public function __construct(
        public string $name,
        public string $value,
        public int $expires = 0,
        public string $path = '/',
        public string $domain = '',
        public bool $secure = true,
        public bool $httpOnly = true,
        string $sameSite = 'Strict',
    ) {
        if ($name === '' || preg_match('/[=,; \t\r\n\013\014]/', $name) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid cookie name: "%s".', $name));
        }

        $normalizedSameSite = match (strtolower(trim($sameSite))) {
            'strict' => 'Strict',
            'lax' => 'Lax',
            'none' => 'None',
            default => throw new InvalidArgumentException(sprintf('Invalid SameSite attribute: "%s".', $sameSite)),
        };

        if ($normalizedSameSite === 'None' && !$secure) {
            throw new InvalidArgumentException('Cookies with SameSite=None must have Secure enabled.');
        }

        $this->sameSite = $normalizedSameSite;
    }

    /**
     * Converts the cookie into options compatible with PHP's setcookie().
     *
     * @return array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: 'Lax'|'None'|'Strict'}
     */
    public function toOptions(): array
    {
        return [
            'expires' => $this->expires,
            'path' => $this->path,
            'domain' => $this->domain,
            'secure' => $this->secure,
            'httponly' => $this->httpOnly,
            'samesite' => $this->sameSite,
        ];
    }

    /**
     * Formats the cookie as a Set-Cookie HTTP header value.
     */
    public function toHeaderValue(): string
    {
        $parts = [rawurlencode($this->name) . '=' . rawurlencode($this->value)];

        if ($this->expires > 0) {
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', $this->expires);
            $maxAge = max(0, $this->expires - time());
            $parts[] = 'Max-Age=' . $maxAge;
        }

        if ($this->path !== '') {
            $parts[] = 'Path=' . $this->path;
        }

        if ($this->domain !== '') {
            $parts[] = 'Domain=' . $this->domain;
        }

        if ($this->secure) {
            $parts[] = 'Secure';
        }

        if ($this->httpOnly) {
            $parts[] = 'HttpOnly';
        }

        $parts[] = 'SameSite=' . $this->sameSite;

        return implode('; ', $parts);
    }
}
