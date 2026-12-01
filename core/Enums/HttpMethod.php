<?php

declare(strict_types=1);

namespace Core\Enums;

enum HttpMethod: string
{
    case GET = 'GET';
    case POST = 'POST';
    case PUT = 'PUT';
    case PATCH = 'PATCH';
    case DELETE = 'DELETE';
    case HEAD = 'HEAD';
    case OPTIONS = 'OPTIONS';

    public static function fromString(string $method): self
    {
        $normalized = strtoupper(trim($method));

        return self::tryFrom($normalized) ?? self::GET;
    }

    public function isSafe(): bool
    {
        return match ($this) {
            self::GET, self::HEAD, self::OPTIONS => true,
            default => false,
        };
    }

    public function isIdempotent(): bool
    {
        return match ($this) {
            self::GET, self::HEAD, self::OPTIONS, self::PUT, self::DELETE => true,
            default => false,
        };
    }

    public function hasBody(): bool
    {
        return match ($this) {
            self::POST, self::PUT, self::PATCH, self::DELETE => true,
            default => false,
        };
    }
}
