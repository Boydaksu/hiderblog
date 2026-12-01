<?php

declare(strict_types=1);

namespace Modules\AiAssistant;

/**
 * Immutable response returned by an AI provider call.
 */
final readonly class AiResponse
{
    /**
     * @param array<string, mixed>|null $parsedJson
     */
    public function __construct(
        public AiProvider $provider,
        public string $model,
        public string $text,
        public ?array $parsedJson = null,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public float $latencyMs = 0.0,
    ) {}

    /**
     * @return array{
     *     provider: string,
     *     model: string,
     *     text: string,
     *     input_tokens: int,
     *     output_tokens: int,
     *     latency_ms: float
     * }
     */
    public function meta(): array
    {
        return [
            'provider' => $this->provider->value,
            'model' => $this->model,
            'text' => $this->text,
            'input_tokens' => $this->inputTokens,
            'output_tokens' => $this->outputTokens,
            'latency_ms' => $this->latencyMs,
        ];
    }
}
