<?php

declare(strict_types=1);

namespace Modules\Newsletter;

/**
 * Supported outbound email delivery drivers (zero external SDK/libraries).
 */
enum MailDriver: string
{
    case SMTP = 'smtp';
    case RESEND = 'resend';
    case SES = 'ses';

    public static function fromString(string $value): self
    {
        return self::tryFromString($value) ?? self::SMTP;
    }

    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }

    public function label(): string
    {
        return match ($this) {
            self::SMTP => 'Özel SMTP Sunucusu (STARTTLS / SSL)',
            self::RESEND => 'Resend REST API',
            self::SES => 'Amazon SES v2 (AWS SigV4)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::SMTP => 'SMTP',
            self::RESEND => 'Resend',
            self::SES => 'Amazon SES',
        };
    }
}
