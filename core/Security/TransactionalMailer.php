<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Config;
use RuntimeException;

/**
 * Lightweight zero-dependency Transactional Mailer in Core for security/recovery
 * notifications without coupling Core to optional modules (SEC-09).
 */
final class TransactionalMailer
{
    /** @var (callable(array{to: string, subject: string, text: string, html?: string, headers: array<string, string>}): bool)|null */
    private mixed $transport;

    /**
     * @param (callable(array{to: string, subject: string, text: string, html?: string, headers: array<string, string>}): bool)|null $transport
     */
    public function __construct(
        private readonly Config $config,
        ?callable $transport = null,
    ) {
        $this->transport = $transport;
    }

    /**
     * Sends a sanitized transactional security email (never exposes secrets in exceptions or logs).
     *
     * @return array{ok: bool, dispatched: bool, error?: string}
     */
    public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): array
    {
        $cleanTo = self::sanitizeHeaderValue($toEmail);
        if (filter_var($cleanTo, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'dispatched' => false, 'error' => 'Geçersiz alıcı e-posta adresi.'];
        }

        $cleanSubject = self::sanitizeHeaderValue($subject);
        $siteUrl = $this->config->baseUrl;
        $host = (string) (parse_url($siteUrl, PHP_URL_HOST) ?? 'localhost');
        $fromEmail = 'noreply@' . ($host !== '' ? $host : 'localhost');

        $headers = [
            'From' => sprintf('"%s" <%s>', self::sanitizeHeaderValue($this->config->appName), $fromEmail),
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Auto-Response-Suppress' => 'OOF, AutoReply',
        ];

        $payload = [
            'to' => $cleanTo,
            'subject' => $cleanSubject,
            'text' => $textBody,
            'headers' => $headers,
        ];
        if ($htmlBody !== null) {
            $payload['html'] = $htmlBody;
        }

        if ($this->transport !== null) {
            $ok = (bool) ($this->transport)($payload);
            return ['ok' => $ok, 'dispatched' => $ok];
        }

        // Respect fail-closed outbound dispatch gate when sending live network mail
        $safety = SafetyFlags::fromConfig($this->config);
        if (!$safety->outboundDispatchesAllowed()) {
            return [
                'ok' => false,
                'dispatched' => false,
                'error' => $safety->exceptionFor(
                    SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                    'Kurtarma e-postası gönderimi duraklatıldı.',
                )->getMessage(),
            ];
        }

        if (!function_exists('mail')) {
            throw new RuntimeException('PHP mail() fonksiyonu bu ortamda kullanılamıyor.');
        }

        $headerStr = '';
        foreach ($headers as $k => $v) {
            $headerStr .= $k . ': ' . $v . "\r\n";
        }

        $sent = @mail($cleanTo, $cleanSubject, $textBody, trim($headerStr));

        return [
            'ok' => $sent,
            'dispatched' => $sent,
            'error' => $sent ? null : 'Sistem posta aktarıcısı e-postayı kabul etmedi.',
        ];
    }

    private static function sanitizeHeaderValue(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }
}
