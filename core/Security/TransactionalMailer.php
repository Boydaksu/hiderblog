<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Config;
use Core\Database;
use Core\Response;
use RuntimeException;
use Throwable;

/**
 * Lightweight zero-dependency Transactional Mailer in Core for security/recovery
 * notifications without coupling Core to optional modules (SEC-09).
 * When configured, automatically delegates live delivery to the active SMTP/Resend/SES transport.
 */
final class TransactionalMailer
{
    /** @var (callable(array{to: string, subject: string, text: string, html?: string, headers: array<string, string>}): bool)|null */
    private mixed $transport;

    /** @var (callable(string, string, string, string): bool)|null */
    private mixed $mailFunction;

    /**
     * @param (callable(array{to: string, subject: string, text: string, html?: string, headers: array<string, string>}): bool)|null $transport
     * @param (callable(string, string, string, string): bool)|null $mailFunction stands in for PHP mail() (tests)
     */
    public function __construct(
        private readonly Config $config,
        ?callable $transport = null,
        private readonly ?Database $db = null,
        private readonly ?SecretVault $vault = null,
        ?callable $mailFunction = null,
    ) {
        $this->transport = $transport;
        $this->mailFunction = $mailFunction;
    }

    /**
     * Sends a sanitized transactional security email (never exposes secrets in exceptions or logs).
     *
     * @return array{ok: bool, dispatched: bool, error?: ?string}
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

        $transportResult = $this->tryConfiguredDriver($cleanTo, $cleanSubject, $textBody, $htmlBody, $fromEmail);
        if ($transportResult !== null) {
            return $transportResult;
        }

        if ($this->mailFunction === null && !function_exists('mail')) {
            throw new RuntimeException('PHP mail() fonksiyonu bu ortamda kullanılamıyor.');
        }

        $body = $textBody;
        $mailHeaders = $headers;
        // mail() sends headers as-is: non-ASCII (Turkish) subject and sender name must be
        // RFC 2047 encoded or many clients show them garbled.
        $mailHeaders['From'] = sprintf('%s <%s>', self::fromDisplayName($this->config->appName), $fromEmail);
        $mailHeaders['MIME-Version'] = '1.0';
        $mailHeaders['Content-Transfer-Encoding'] = '8bit';
        if ($htmlBody !== null && trim($htmlBody) !== '') {
            $boundary = 'hb_' . bin2hex(random_bytes(12));
            unset($mailHeaders['Content-Transfer-Encoding']);
            $mailHeaders['Content-Type'] = 'multipart/alternative; boundary="' . $boundary . '"';
            $body = "--{$boundary}\r\n"
                . "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . $textBody . "\r\n\r\n"
                . "--{$boundary}\r\n"
                . "Content-Type: text/html; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                . $htmlBody . "\r\n\r\n"
                . "--{$boundary}--\r\n";
        }

        $headerStr = '';
        foreach ($mailHeaders as $k => $v) {
            $headerStr .= $k . ': ' . $v . "\r\n";
        }

        $mailFn = $this->mailFunction ?? static fn(string $to, string $subject, string $message, string $hdrs): bool => @mail($to, $subject, $message, $hdrs);
        $sent = (bool) $mailFn($cleanTo, self::encodeHeaderWord($cleanSubject), $body, trim($headerStr));

        return [
            'ok' => $sent,
            'dispatched' => $sent,
            'error' => $sent ? null : 'Sistem posta aktarıcısı e-postayı kabul etmedi.',
        ];
    }

    /**
     * @return array{ok: bool, dispatched: bool, error?: ?string}|null Returns null when no SMTP/API driver is configured
     */
    private function tryConfiguredDriver(
        string $toEmail,
        string $subject,
        string $textBody,
        ?string $htmlBody,
        string $fallbackFromEmail,
    ): ?array {
        if (
            $this->db === null
            || !class_exists(\Modules\Newsletter\MailTransport::class)
            || !class_exists(\Modules\Newsletter\MailDriver::class)
        ) {
            return null;
        }

        $nl = $this->loadMailSettings();
        if ($nl === []) {
            return null;
        }

        $driver = $this->configuredDriver($nl);
        if ($driver === null) {
            return null;
        }

        $smtpHost = trim($nl['nl_smtp_host'] ?? '');
        $resendKey = $this->decryptSetting($nl['nl_resend_key'] ?? '');
        $sesAccess = trim($nl['nl_ses_access_key'] ?? '');
        $sesSecret = $this->decryptSetting($nl['nl_ses_secret_key'] ?? '');

        $fromEmail = trim($nl['nl_from_email'] ?? '');
        if (filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false) {
            $fromEmail = $fallbackFromEmail;
        }
        $fromName = trim($nl['nl_from_name'] ?? '');
        if ($fromName === '') {
            $fromName = $this->config->appName;
        }

        $html = ($htmlBody !== null && trim($htmlBody) !== '')
            ? $htmlBody
            : '<div style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;line-height:1.65;color:#0f172a">'
                . nl2br(Response::escape($textBody))
                . '</div>';

        try {
            $transport = new \Modules\Newsletter\MailTransport(null, $this->config);
            $transport->send($driver, [
                'to' => $toEmail,
                'subject' => $subject,
                'html' => $html,
                'from_email' => self::sanitizeHeaderValue($fromEmail),
                'from_name' => self::sanitizeHeaderValue($fromName),
            ], [
                'site_url' => trim($nl['site_url'] ?? '') !== '' ? $nl['site_url'] : $this->config->baseUrl,
                'smtp_host' => $smtpHost,
                'smtp_port' => max(1, min(65535, (int) ($nl['nl_smtp_port'] ?? 587))),
                'smtp_encryption' => $nl['nl_smtp_encryption'] ?? 'tls',
                'smtp_user' => trim($nl['nl_smtp_user'] ?? ''),
                'smtp_pass' => $this->decryptSetting($nl['nl_smtp_pass'] ?? ''),
                'resend_key' => $resendKey,
                'ses_region' => $nl['nl_ses_region'] ?? 'eu-central-1',
                'ses_access_key' => $sesAccess,
                'ses_secret_key' => $sesSecret,
            ]);

            return ['ok' => true, 'dispatched' => true];
        } catch (Throwable $e) {
            return ['ok' => false, 'dispatched' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array<string, string>
     */
    /**
     * How (and whether) e-mail actually leaves this site: used by doctor.php and the dashboard so
     * a switched-off outbound gate is never silent.
     *
     * @return array{state: 'off'|'driver'|'php_mail'|'none', detail: string}
     */
    public function deliveryStatus(): array
    {
        if ($this->transport !== null) {
            return ['state' => 'driver', 'detail' => 'Özel taşıyıcı (test).'];
        }

        if (!SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            return [
                'state' => 'off',
                'detail' => "Gönderim kilidi açılmamış; config.php içinde 'safety' => ['allow_outbound_dispatches' => true] yapılmadıkça "
                    . 'şifre sıfırlama, bülten onayı/kampanyası ve iletişim formu bildirimleri gönderilmez.',
            ];
        }

        $driver = $this->db !== null && class_exists(\Modules\Newsletter\MailDriver::class)
            ? $this->configuredDriver($this->loadMailSettings())
            : null;
        if ($driver !== null) {
            return ['state' => 'driver', 'detail' => strtoupper($driver->value) . ' ile gönderiliyor.'];
        }

        if (function_exists('mail')) {
            return [
                'state' => 'php_mail',
                'detail' => 'SMTP/Resend/SES ayarlanmamış; PHP mail() kullanılıyor (spam klasörüne düşebilir). E-Bülten → Gönderim ayarlarından SMTP girin.',
            ];
        }

        return ['state' => 'none', 'detail' => 'Ne SMTP/Resend/SES ayarı ne de PHP mail() var; e-posta gönderilemez.'];
    }

    /**
     * @param array<string, string> $nl
     */
    private function configuredDriver(array $nl): ?\Modules\Newsletter\MailDriver
    {
        if ($nl === [] || !class_exists(\Modules\Newsletter\MailDriver::class)) {
            return null;
        }

        $driver = \Modules\Newsletter\MailDriver::fromString(strtolower(trim($nl['nl_driver'] ?? 'smtp')));
        $hasCredentials = match ($driver) {
            \Modules\Newsletter\MailDriver::SMTP => trim($nl['nl_smtp_host'] ?? '') !== '',
            \Modules\Newsletter\MailDriver::RESEND => $this->decryptSetting($nl['nl_resend_key'] ?? '') !== '',
            \Modules\Newsletter\MailDriver::SES => trim($nl['nl_ses_access_key'] ?? '') !== ''
                && $this->decryptSetting($nl['nl_ses_secret_key'] ?? '') !== '',
        };

        return $hasCredentials ? $driver : null;
    }

    private function loadMailSettings(): array
    {
        if ($this->db === null) {
            return [];
        }

        try {
            $rows = $this->db->fetchAll(
                "SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'nl_%' OR setting_key = 'site_url'"
            );
            $map = [];
            foreach ($rows as $row) {
                $map[(string) ($row['setting_key'] ?? '')] = (string) ($row['setting_value'] ?? '');
            }
            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    private function decryptSetting(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        if ($this->vault !== null) {
            return $this->vault->decrypt($trimmed, 'newsletter_secret');
        }

        return str_starts_with($trimmed, 'sv:v1:') || str_starts_with($trimmed, 'enc:v1:') ? '' : $trimmed;
    }

    /**
     * RFC 2047 "B" encoding for header text that is not plain ASCII; ASCII passes unchanged.
     */
    public static function encodeHeaderWord(string $value): string
    {
        $value = self::sanitizeHeaderValue($value);
        if (preg_match('/[^\x20-\x7E]/', $value) !== 1) {
            return $value;
        }

        return '=?UTF-8?B?' . base64_encode($value) . '?=';
    }

    private static function fromDisplayName(string $name): string
    {
        $clean = self::sanitizeHeaderValue($name);

        return preg_match('/[^\x20-\x7E]/', $clean) === 1
            ? self::encodeHeaderWord($clean)
            : '"' . str_replace(['"', '\\'], '', $clean) . '"';
    }

    private static function sanitizeHeaderValue(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }
}
