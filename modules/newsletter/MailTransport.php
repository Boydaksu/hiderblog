<?php

declare(strict_types=1);

namespace Modules\Newsletter;

use Core\Config;
use Core\Security\SafeHttpClient;
use Core\Security\SafeHttpException;
use Core\Security\SafetyFlags;
use JsonException;
use RuntimeException;

/**
 * Zero-dependency Multi-Driver Email Transport supporting:
 *  1. Direct RFC 5321 SMTP (`stream_socket_client`, STARTTLS / SSL / AUTH LOGIN)
 *  2. Resend REST API (`SafeHttpClient`)
 *  3. Amazon SES v2 API (`SafeHttpClient` + native AWS Signature Version 4 HMAC-SHA256)
 */
final class MailTransport
{
    /** @var (callable(array<string, mixed>, array<string, mixed>): void)|null */
    private mixed $customSender;

    private readonly SafeHttpClient $safeHttp;

    /**
     * @param (callable(array<string, mixed>, array<string, mixed>): void)|null $customSender Optional injectable transport for testing
     */
    public function __construct(
        ?callable $customSender = null,
        private readonly ?Config $config = null,
        ?SafeHttpClient $safeHttp = null,
    ) {
        $this->customSender = $customSender;
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
    }

    public function hasCustomSender(): bool
    {
        return $this->customSender !== null;
    }

    /**
     * Sends a single HTML email message using the configured driver.
     *
     * @param array{
     *     to: string,
     *     subject: string,
     *     html: string,
     *     from_email: string,
     *     from_name: string,
     *     unsubscribe_url?: string
     * } $message
     * @param array<string, mixed> $driverConfig
     */
    public function send(MailDriver $driver, array $message, array $driverConfig): void
    {
        if ($this->customSender !== null) {
            ($this->customSender)($message, array_merge(['driver' => $driver->value], $driverConfig));
            return;
        }

        if (!SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            throw SafetyFlags::fromConfig($this->config)->exceptionFor(
                SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                'Harici e-posta gönderimi duraklatıldı.',
            );
        }

        match ($driver) {
            MailDriver::SMTP => $this->sendViaSmtp($message, $driverConfig),
            MailDriver::RESEND => $this->sendViaResend($message, $driverConfig),
            MailDriver::SES => $this->sendViaSes($message, $driverConfig),
        };
    }

    // ========================================================================
    // 1. Native Socket SMTP Client (STARTTLS / SSL / AUTH LOGIN)
    // ========================================================================

    /**
     * @param array{to: string, subject: string, html: string, from_email: string, from_name: string, unsubscribe_url?: string} $message
     * @param array<string, mixed> $cfg
     */
    private function sendViaSmtp(array $message, array $cfg): void
    {
        $host = trim((string) ($cfg['smtp_host'] ?? ''));
        $port = max(1, min(65535, (int) ($cfg['smtp_port'] ?? 587)));
        $encryption = strtolower(trim((string) ($cfg['smtp_encryption'] ?? 'tls')));
        $username = trim((string) ($cfg['smtp_user'] ?? ''));
        $password = (string) ($cfg['smtp_pass'] ?? '');
        $timeout = 20;

        if ($host === '') {
            throw new RuntimeException('SMTP sunucu adresi (host) tanımlı değil.');
        }

        $scheme = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            $scheme . $host . ':' . $port,
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if (!is_resource($socket)) {
            throw new RuntimeException(sprintf('SMTP bağlantısı kurulamadı (%s:%d): %s (%d)', $host, $port, $errstr, $errno));
        }

        stream_set_timeout($socket, $timeout);

        try {
            $this->expectSmtpCode($socket, [220]);

            $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', (string) (parse_url((string) ($cfg['site_url'] ?? ''), PHP_URL_HOST) ?: 'localhost')) ?: 'localhost';
            $this->smtpCommand($socket, 'EHLO ' . $ehloHost, [250]);

            if ($encryption === 'tls') {
                $this->smtpCommand($socket, 'STARTTLS', [220]);
                $cryptoOk = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if ($cryptoOk !== true) {
                    throw new RuntimeException('SMTP STARTTLS şifrelemesi başlatılamadı.');
                }
                $this->smtpCommand($socket, 'EHLO ' . $ehloHost, [250]);
            }

            if ($username !== '') {
                $this->smtpCommand($socket, 'AUTH LOGIN', [334]);
                $this->smtpCommand($socket, base64_encode($username), [334]);
                $this->smtpCommand($socket, base64_encode($password), [235]);
            }

            $fromEmail = $this->sanitizeHeaderAddr($message['from_email']);
            $toEmail = $this->sanitizeHeaderAddr($message['to']);

            $this->smtpCommand($socket, 'MAIL FROM:<' . $fromEmail . '>', [250]);
            $this->smtpCommand($socket, 'RCPT TO:<' . $toEmail . '>', [250, 251]);
            $this->smtpCommand($socket, 'DATA', [354]);

            $rawMime = $this->buildRfc5322Message($message);
            // RFC 5321 dot-stuffing
            $stuffed = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $rawMime)) ?? $rawMime;
            $wireBody = str_replace("\n", "\r\n", $stuffed) . "\r\n.\r\n";

            fwrite($socket, $wireBody);
            $this->expectSmtpCode($socket, [250]);

            @fwrite($socket, "QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     * @param list<int> $expectedCodes
     */
    private function smtpCommand(mixed $socket, string $command, array $expectedCodes): string
    {
        fwrite($socket, $command . "\r\n");

        return $this->expectSmtpCode($socket, $expectedCodes);
    }

    /**
     * @param resource $socket
     * @param list<int> $expectedCodes
     */
    private function expectSmtpCode(mixed $socket, array $expectedCodes): string
    {
        $response = '';
        while (($line = fgets($socket, 2048)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }

        $code = (int) substr($response, 0, 3);
        if (!in_array($code, $expectedCodes, true)) {
            throw new RuntimeException(sprintf('SMTP hatası (beklenen %s, dönen %d): %s', implode('/', $expectedCodes), $code, trim($response)));
        }

        return $response;
    }

    /**
     * @param array{to: string, subject: string, html: string, from_email: string, from_name: string, unsubscribe_url?: string} $message
     */
    public function buildRfc5322Message(array $message): string
    {
        $fromEmail = $this->sanitizeHeaderAddr($message['from_email']);
        $toEmail = $this->sanitizeHeaderAddr($message['to']);
        $fromName = trim(str_replace(["\r", "\n"], '', $message['from_name']));
        $encodedFromName = $fromName !== '' ? '=?UTF-8?B?' . base64_encode($fromName) . '?=' : '';
        $fromHeader = $encodedFromName !== '' ? sprintf('%s <%s>', $encodedFromName, $fromEmail) : $fromEmail;
        $encodedSubject = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $message['subject'])) . '?=';

        $domain = substr(strrchr($fromEmail, '@') ?: '@localhost', 1);
        $messageId = sprintf('<%s.%s@%s>', gmdate('YmdHis'), bin2hex(random_bytes(6)), $domain);

        $headers = [
            'Date: ' . gmdate('r'),
            'Message-ID: ' . $messageId,
            'From: ' . $fromHeader,
            'To: <' . $toEmail . '>',
            'Subject: ' . $encodedSubject,
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];

        $unsub = trim((string) ($message['unsubscribe_url'] ?? ''));
        if ($unsub !== '' && !preg_match('/[\r\n]/', $unsub)) {
            $headers[] = 'List-Unsubscribe: <' . $unsub . '>';
            $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }

        return implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($message['html']));
    }

    // ========================================================================
    // 2. Native Resend REST API (`POST https://api.resend.com/emails`)
    // ========================================================================

    /**
     * @param array{to: string, subject: string, html: string, from_email: string, from_name: string, unsubscribe_url?: string} $message
     * @param array<string, mixed> $cfg
     */
    private function sendViaResend(array $message, array $cfg): void
    {
        $apiKey = trim((string) ($cfg['resend_key'] ?? ''));
        if ($apiKey === '') {
            throw new RuntimeException('Resend API anahtarı tanımlı değil.');
        }

        $fromName = trim(str_replace(["\r", "\n", '"'], '', $message['from_name']));
        $from = $fromName !== ''
            ? sprintf('%s <%s>', $fromName, $this->sanitizeHeaderAddr($message['from_email']))
            : $this->sanitizeHeaderAddr($message['from_email']);

        $payload = [
            'from' => $from,
            'to' => [$this->sanitizeHeaderAddr($message['to'])],
            'subject' => $message['subject'],
            'html' => $message['html'],
        ];

        $unsub = trim((string) ($message['unsubscribe_url'] ?? ''));
        if ($unsub !== '' && !preg_match('/[\r\n]/', $unsub)) {
            $payload['headers'] = [
                'List-Unsubscribe' => '<' . $unsub . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ];
        }

        $this->curlPostJson(
            url: 'https://api.resend.com/emails',
            headers: [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
            payload: $payload,
            providerLabel: 'Resend',
        );
    }

    // ========================================================================
    // 3. Native Amazon SES v2 API (Zero-SDK AWS Signature v4)
    // ========================================================================

    /**
     * @param array{to: string, subject: string, html: string, from_email: string, from_name: string, unsubscribe_url?: string} $message
     * @param array<string, mixed> $cfg
     */
    private function sendViaSes(array $message, array $cfg): void
    {
        $region = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim((string) ($cfg['ses_region'] ?? 'eu-central-1')))) ?: 'eu-central-1';
        $accessKey = trim((string) ($cfg['ses_access_key'] ?? ''));
        $secretKey = trim((string) ($cfg['ses_secret_key'] ?? ''));

        if ($accessKey === '' || $secretKey === '') {
            throw new RuntimeException('Amazon SES Access Key ve Secret Key tanımlı olmalıdır.');
        }

        $host = 'email.' . $region . '.amazonaws.com';
        $uri = '/v2/email/outbound-emails';
        $url = 'https://' . $host . $uri;

        $fromName = trim(str_replace(["\r", "\n", '"'], '', $message['from_name']));
        $from = $fromName !== ''
            ? sprintf('%s <%s>', $fromName, $this->sanitizeHeaderAddr($message['from_email']))
            : $this->sanitizeHeaderAddr($message['from_email']);

        $simpleContent = [
            'Subject' => ['Data' => $message['subject'], 'Charset' => 'UTF-8'],
            'Body' => [
                'Html' => ['Data' => $message['html'], 'Charset' => 'UTF-8'],
            ],
        ];
        $unsub = trim((string) ($message['unsubscribe_url'] ?? ''));
        if ($unsub !== '' && !preg_match('/[\r\n]/', $unsub)) {
            $simpleContent['Headers'] = [
                ['Name' => 'List-Unsubscribe', 'Value' => '<' . $unsub . '>'],
                ['Name' => 'List-Unsubscribe-Post', 'Value' => 'List-Unsubscribe=One-Click'],
            ];
        }

        $payload = [
            'FromEmailAddress' => $from,
            'Destination' => [
                'ToAddresses' => [$this->sanitizeHeaderAddr($message['to'])],
            ],
            'Content' => [
                'Simple' => $simpleContent,
            ],
        ];

        $bodyJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signedHeaders = self::buildAwsSigV4Headers(
            method: 'POST',
            host: $host,
            canonicalUri: $uri,
            payload: $bodyJson,
            region: $region,
            service: 'ses',
            accessKey: $accessKey,
            secretKey: $secretKey,
        );

        $this->curlPostRaw(
            url: $url,
            headers: $signedHeaders,
            rawBody: $bodyJson,
            providerLabel: 'Amazon SES',
        );
    }

    /**
     * Generates AWS Signature Version 4 (`AWS4-HMAC-SHA256`) headers with zero SDK dependencies.
     *
     * @return list<string>
     */
    public static function buildAwsSigV4Headers(
        string $method,
        string $host,
        string $canonicalUri,
        string $payload,
        string $region,
        string $service,
        string $accessKey,
        string $secretKey,
        ?int $timestamp = null,
    ): array {
        $ts = $timestamp ?? time();
        $amzDate = gmdate('Ymd\THis\Z', $ts);
        $dateStamp = gmdate('Ymd', $ts);
        $payloadHash = hash('sha256', $payload);

        $canonicalHeaders = "content-type:application/json\nhost:{$host}\nx-amz-content-sha256:{$payloadHash}\nx-amz-date:{$amzDate}\n";
        $signedHeaderNames = 'content-type;host;x-amz-content-sha256;x-amz-date';

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            '',
            $canonicalHeaders,
            $signedHeaderNames,
            $payloadHash,
        ]);

        $credentialScope = "{$dateStamp}/{$region}/{$service}/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $authorization = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $accessKey,
            $credentialScope,
            $signedHeaderNames,
            $signature,
        );

        return [
            'Content-Type: application/json',
            'Host: ' . $host,
            'X-Amz-Date: ' . $amzDate,
            'X-Amz-Content-Sha256: ' . $payloadHash,
            'Authorization: ' . $authorization,
        ];
    }

    /**
     * @param list<string> $headers
     * @param array<string, mixed> $payload
     */
    private function curlPostJson(string $url, array $headers, array $payload, string $providerLabel): void
    {
        try {
            $raw = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new RuntimeException($providerLabel . ' JSON kodlama hatası: ' . $e->getMessage(), 0, $e);
        }

        $this->curlPostRaw($url, $headers, $raw, $providerLabel);
    }

    /**
     * @param list<string> $headers
     */
    private function curlPostRaw(string $url, array $headers, string $rawBody, string $providerLabel): void
    {
        try {
            $resp = $this->safeHttp->request([
                'url' => $url,
                'method' => 'POST',
                'headers' => $headers,
                'body' => $rawBody,
                'connect_timeout' => 10,
                'timeout' => 25,
                'max_redirects' => 0,
                'max_bytes' => 1_048_576,
                'allowed_schemes' => ['https'],
                'allowed_ports' => [443],
                'safety_flag' => SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                'user_agent' => 'HiderBlog-Mailer/1.0',
            ]);

            if ($resp->status < 200 || $resp->status >= 300) {
                $snippet = $resp->body !== '' ? mb_substr(trim(strip_tags($resp->body)), 0, 200) : '';
                throw new RuntimeException(sprintf('%s HTTP %d hatası: %s', $providerLabel, $resp->status, $snippet !== '' ? $snippet : 'Gönderim reddedildi.'));
            }
        } catch (SafeHttpException $e) {
            throw new RuntimeException($providerLabel . ' ağ hatası: ' . $e->getMessage(), 0, $e);
        }
    }

    private function sanitizeHeaderAddr(string $email): string
    {
        return trim(str_replace(["\r", "\n", '<', '>', "\0"], '', $email));
    }
}
