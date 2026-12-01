<?php

declare(strict_types=1);

namespace Modules\AiAssistant;

use Core\Config;
use Core\Security\SafeHttpClient;
use Core\Security\SafeHttpException;
use Core\Security\SafetyFlags;
use JsonException;
use RuntimeException;

/**
 * Zero-dependency JSON HTTP client powered by SafeHttpClient (with injectable transport for testing).
 */
final class AiHttpClient
{
    /** @var (callable(string, list<string>, string, int): array{status: int, body: string, error: string})|null */
    private mixed $transport;

    private readonly SafeHttpClient $safeHttp;

    /**
     * @param (callable(string, list<string>, string, int): array{status: int, body: string, error: string})|null $transport
     */
    public function __construct(
        ?callable $transport = null,
        private readonly ?Config $config = null,
        ?SafeHttpClient $safeHttp = null,
    ) {
        $this->transport = $transport;
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
    }

    /**
     * Sends a JSON POST request and returns status code, decoded JSON payload, and latency.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $payload
     * @return array{status: int, data: array<string, mixed>, raw_body: string, latency_ms: float}
     */
    public function postJson(string $url, array $headers, array $payload, int $timeoutSeconds = 45): array
    {
        try {
            $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new RuntimeException('AI istek verisi JSON olarak kodlanamadı: ' . $e->getMessage(), 0, $e);
        }

        $headerLines = [
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: HiderBlog-AI/2.0',
        ];
        foreach ($headers as $name => $value) {
            $cleanName = trim(str_replace(["\r", "\n"], '', $name));
            $cleanValue = trim(str_replace(["\r", "\n"], '', $value));
            if ($cleanName !== '') {
                $headerLines[] = $cleanName . ': ' . $cleanValue;
            }
        }

        $startNs = hrtime(true);
        if ($this->transport === null && !SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            throw SafetyFlags::fromConfig($this->config)->exceptionFor(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                'Yapay zeka dış sağlayıcı isteği duraklatıldı.',
            );
        }

        $rawResult = $this->transport !== null
            ? ($this->transport)($url, $headerLines, $jsonBody, $timeoutSeconds)
            : $this->executeCurl($url, $headerLines, $jsonBody, $timeoutSeconds);
        $latencyMs = round((hrtime(true) - $startNs) / 1_000_000, 1);

        $status = (int) ($rawResult['status'] ?? 0);
        $rawBody = (string) ($rawResult['body'] ?? '');
        $error = trim((string) ($rawResult['error'] ?? ''));

        if ($error !== '') {
            throw new RuntimeException('AI API ağ hatası: ' . $error);
        }

        $decoded = [];
        if (trim($rawBody) !== '') {
            try {
                $parsed = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
                if (is_array($parsed)) {
                    $decoded = $parsed;
                }
            } catch (JsonException) {
                $decoded = [];
            }
        }

        if ($status < 200 || $status >= 300) {
            $apiMessage = self::extractProviderErrorMessage($decoded, $rawBody);
            throw new RuntimeException(sprintf('AI API HTTP %d hatası: %s', $status, $apiMessage));
        }

        return [
            'status' => $status,
            'data' => $decoded,
            'raw_body' => $rawBody,
            'latency_ms' => $latencyMs,
        ];
    }

    /**
     * @param list<string> $headerLines
     * @return array{status: int, body: string, error: string}
     */
    private function executeCurl(string $url, array $headerLines, string $jsonBody, int $timeoutSeconds): array
    {
        $safeTimeout = max(5, min(120, $timeoutSeconds));
        try {
            $resp = $this->safeHttp->request([
                'url' => $url,
                'method' => 'POST',
                'headers' => $headerLines,
                'body' => $jsonBody,
                'timeout' => $safeTimeout,
                'connect_timeout' => min(12, $safeTimeout),
                'max_redirects' => 0,
                'max_bytes' => 4_194_304,
                'allowed_schemes' => ['https', 'http'],
                'allowed_ports' => [80, 443],
                'user_agent' => 'HiderBlog-AI/2.0',
            ]);

            return [
                'status' => $resp->status,
                'body' => $resp->body,
                'error' => '',
            ];
        } catch (SafeHttpException $e) {
            return [
                'status' => $e->httpStatus,
                'body' => '',
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private static function extractProviderErrorMessage(array $decoded, string $rawBody): string
    {
        if (isset($decoded['error']['message']) && is_string($decoded['error']['message'])) {
            return trim($decoded['error']['message']);
        }
        if (isset($decoded['message']) && is_string($decoded['message'])) {
            return trim($decoded['message']);
        }
        if (isset($decoded['error']) && is_string($decoded['error'])) {
            return trim($decoded['error']);
        }

        $snippet = trim(strip_tags($rawBody));

        return $snippet !== '' ? mb_substr($snippet, 0, 200) : 'Bilinmeyen sunucu yanıtı.';
    }
}
