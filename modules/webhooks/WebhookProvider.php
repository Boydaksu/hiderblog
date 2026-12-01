<?php

declare(strict_types=1);

namespace Modules\Webhooks;

use InvalidArgumentException;

enum WebhookProvider: string
{
    case DISCORD = 'discord';
    case SLACK = 'slack';
    case TELEGRAM = 'telegram';
    case CUSTOM = 'custom';

    public static function fromString(string $value): self
    {
        return match (strtolower(trim($value))) {
            'discord' => self::DISCORD,
            'slack' => self::SLACK,
            'telegram' => self::TELEGRAM,
            'custom', 'n8n', 'make', 'json' => self::CUSTOM,
            default => throw new InvalidArgumentException(sprintf('Desteklenmeyen webhook sağlayıcısı: "%s".', $value)),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::DISCORD => 'Discord Webhook',
            self::SLACK => 'Slack Incoming Webhook',
            self::TELEGRAM => 'Telegram Bot API',
            self::CUSTOM => 'Özel JSON Webhook (n8n / Make / Zapier)',
        };
    }
}
