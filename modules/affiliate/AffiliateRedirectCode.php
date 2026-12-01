<?php

declare(strict_types=1);

namespace Modules\Affiliate;

use Core\Enums\HttpStatus;

/**
 * Supported HTTP redirect status codes for cloaked `/go/{slug}` affiliate links.
 */
enum AffiliateRedirectCode: int
{
    case FOUND = 302;
    case TEMPORARY_REDIRECT = 307;
    case MOVED_PERMANENTLY = 301;

    public static function fromInt(int $code): self
    {
        return self::tryFrom($code) ?? self::FOUND;
    }

    public function toHttpStatus(): HttpStatus
    {
        return match ($this) {
            self::FOUND => HttpStatus::FOUND,
            self::TEMPORARY_REDIRECT => HttpStatus::TEMPORARY_REDIRECT,
            self::MOVED_PERMANENTLY => HttpStatus::MOVED_PERMANENTLY,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::FOUND => '302 Found (Önerilen — Tıklama Sayımı & Esnek Hedef)',
            self::TEMPORARY_REDIRECT => '307 Temporary Redirect (Katı Geçici Yönlendirme)',
            self::MOVED_PERMANENTLY => '301 Moved Permanently (Kalıcı Yönlendirme)',
        };
    }
}
