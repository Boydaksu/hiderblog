<?php

declare(strict_types=1);

namespace Modules\AiAssistant;

/**
 * Supported BYOK LLM providers for HiderBlog AI Assistant (zero-library cURL adapters).
 */
enum AiProvider: string
{
    case GEMINI = 'gemini';
    case OPENAI = 'openai';
    case CLAUDE = 'claude';

    public static function fromString(string $value): self
    {
        return self::tryFromString($value) ?? self::GEMINI;
    }

    public static function tryFromString(string $value): ?self
    {
        return self::tryFrom(strtolower(trim($value)));
    }

    public function label(): string
    {
        return match ($this) {
            self::GEMINI => 'Google Gemini',
            self::OPENAI => 'OpenAI (GPT)',
            self::CLAUDE => 'Anthropic Claude',
        };
    }

    public function defaultModel(): string
    {
        return match ($this) {
            self::GEMINI => 'gemini-2.5-flash',
            self::OPENAI => 'gpt-4o-mini',
            self::CLAUDE => 'claude-3-5-haiku-latest',
        };
    }

    /**
     * @return list<string>
     */
    public function suggestedModels(): array
    {
        return match ($this) {
            self::GEMINI => ['gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash'],
            self::OPENAI => ['gpt-4o-mini', 'gpt-4o', 'gpt-4.1-mini'],
            self::CLAUDE => ['claude-3-5-haiku-latest', 'claude-sonnet-4-20250514', 'claude-3-7-sonnet-latest'],
        };
    }

    public function endpoint(string $model): string
    {
        $safeModel = rawurlencode(trim($model) !== '' ? trim($model) : $this->defaultModel());

        return match ($this) {
            self::GEMINI => 'https://generativelanguage.googleapis.com/v1beta/models/' . $safeModel . ':generateContent',
            self::OPENAI => 'https://api.openai.com/v1/chat/completions',
            self::CLAUDE => 'https://api.anthropic.com/v1/messages',
        };
    }

    public function apiKeySettingKey(): string
    {
        return 'ai_key_' . $this->value;
    }

    public function modelSettingKey(): string
    {
        return 'ai_model_' . $this->value;
    }
}
