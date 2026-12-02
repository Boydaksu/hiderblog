<?php

declare(strict_types=1);

namespace Core\Media;

use Core\Config;
use Core\Database;
use Core\Enums\StorageDriver;
use Core\Security\SafeHttpClient;
use Core\Security\SafeHttpException;
use Core\Security\SafetyFlags;
use Core\Security\SecretVault;
use Core\Support\FilesystemProbe;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Zero-SDK S3 & Cloudflare R2 Media Offload Client (`v3.0 Faz 8.3`).
 *
 * Features:
 *  - Pure PHP AWS Signature Version 4 (`AWS4-HMAC-SHA256`) request signing
 *  - Cloudflare R2 (auto region, path-style) & Amazon S3 / MinIO / Spaces support
 *  - AES-256-GCM encryption for Secret Access Key bound to `security.app_key`
 *  - Automatic primary + WebP/AVIF srcset variant upload, deletion & batch local offload
 */
final class S3StorageClient
{
    private const string ENCRYPTION_PREFIX = 'enc:gcm:';

    private const array DEFAULT_SETTINGS = [
        'media_storage_driver' => 'local',
        'media_s3_endpoint' => '',
        'media_s3_region' => 'auto',
        'media_s3_bucket' => '',
        'media_s3_access_key' => '',
        'media_s3_secret_key' => '',
        'media_s3_public_url' => '',
        'media_s3_path_prefix' => 'uploads',
        'media_s3_use_path_style' => '1',
        'media_s3_delete_local' => '1',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    /** @var (callable(string, string, array<int, string>, string): array{status: int, headers: array<string, string>, body: string})|null */
    private mixed $httpTransport;

    private readonly SafeHttpClient $safeHttp;
    private readonly SecretVault $vault;

    public StorageDriver $driver {
        get {
            $raw = $this->setting('media_storage_driver', 'local');
            try {
                return StorageDriver::fromString($raw);
            } catch (InvalidArgumentException) {
                return StorageDriver::LOCAL;
            }
        }
    }

    public bool $isRemoteActive {
        // Frozen module: new uploads stay local; already-offloaded objects remain reachable/deletable.
        get => $this->moduleEnabled && $this->driver->isRemote() && $this->isConfigured();
    }

    public bool $shouldDeleteLocal {
        get => $this->setting('media_s3_delete_local', '1') === '1';
    }

    public string $publicBaseUrl {
        get => rtrim(trim($this->setting('media_s3_public_url', '')), '/');
    }

    public string $pathPrefix {
        get => trim($this->setting('media_s3_path_prefix', 'uploads'), '/');
    }

    /**
     * @param (callable(string, string, array<int, string>, string): array{status: int, headers: array<string, string>, body: string})|null $httpTransport
     */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?callable $httpTransport = null,
        ?SafeHttpClient $safeHttp = null,
        ?SecretVault $vault = null,
        private readonly bool $moduleEnabled = true,
    ) {
        $this->httpTransport = $httpTransport;
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
        $this->vault = $vault ?? new SecretVault($this->config);
    }

    /**
     * Checks whether all required S3/R2 credentials and public URL are configured.
     */
    public function isConfigured(): bool
    {
        $cfg = $this->resolvedConfig();

        return $cfg['bucket'] !== ''
            && $cfg['access_key'] !== ''
            && $cfg['secret_key'] !== ''
            && $cfg['public_url'] !== ''
            && ($cfg['driver'] !== StorageDriver::R2 || $cfg['endpoint'] !== '');
    }

    /**
     * Returns resolved S3/R2 configuration (with decrypted secret key).
     *
     * @return array{
     *     driver: StorageDriver,
     *     endpoint: string,
     *     region: string,
     *     bucket: string,
     *     access_key: string,
     *     secret_key: string,
     *     public_url: string,
     *     path_prefix: string,
     *     use_path_style: bool,
     *     delete_local: bool
     * }
     */
    public function resolvedConfig(): array
    {
        $driver = $this->driver;
        $endpoint = rtrim(trim($this->setting('media_s3_endpoint', '')), '/');
        $region = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim($this->setting('media_s3_region', '')))) ?: '';
        if ($region === '') {
            $region = $driver === StorageDriver::R2 ? 'auto' : 'us-east-1';
        }

        $bucket = trim($this->setting('media_s3_bucket', ''));
        $accessKey = trim($this->setting('media_s3_access_key', ''));
        $secretKey = $this->decryptSecret(trim($this->setting('media_s3_secret_key', '')));
        $publicUrl = rtrim(trim($this->setting('media_s3_public_url', '')), '/');
        $prefix = trim($this->setting('media_s3_path_prefix', 'uploads'), '/');
        $usePathStyle = $this->setting('media_s3_use_path_style', '1') === '1';

        return [
            'driver' => $driver,
            'endpoint' => $endpoint,
            'region' => $region,
            'bucket' => $bucket,
            'access_key' => $accessKey,
            'secret_key' => $secretKey,
            'public_url' => $publicUrl,
            'path_prefix' => $prefix,
            'use_path_style' => $usePathStyle,
            'delete_local' => $this->shouldDeleteLocal,
        ];
    }

    /**
     * Returns sanitized configuration summary safe for Admin UI & JSON responses (never leaks secret key).
     *
     * @return array<string, mixed>
     */
    public function settingsSummary(): array
    {
        $cfg = $this->resolvedConfig();

        return [
            'driver' => $cfg['driver']->value,
            'driver_label' => $cfg['driver']->label(),
            'is_configured' => $this->isConfigured(),
            'is_remote_active' => $this->isRemoteActive,
            'endpoint' => $cfg['endpoint'],
            'region' => $cfg['region'],
            'bucket' => $cfg['bucket'],
            'access_key' => $cfg['access_key'],
            'has_secret_key' => $cfg['secret_key'] !== '',
            'public_url' => $cfg['public_url'],
            'path_prefix' => $cfg['path_prefix'],
            'use_path_style' => $cfg['use_path_style'],
            'delete_local' => $cfg['delete_local'],
        ];
    }

    /**
     * Validates and persists S3/R2 storage configuration (encrypting secret key with AES-256-GCM).
     *
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $driver = StorageDriver::fromString((string) ($input['media_storage_driver'] ?? 'local'));

        $endpoint = rtrim(trim((string) ($input['media_s3_endpoint'] ?? '')), '/');
        if ($endpoint !== '') {
            if (!str_starts_with($endpoint, 'https://') && !str_starts_with($endpoint, 'http://')) {
                $endpoint = 'https://' . $endpoint;
            }
            if (filter_var($endpoint, FILTER_VALIDATE_URL) === false) {
                throw new InvalidArgumentException('Geçerli bir S3 / R2 Endpoint URL girin.');
            }
        }

        $region = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim((string) ($input['media_s3_region'] ?? '')))) ?: '';
        if ($region === '') {
            $region = $driver === StorageDriver::R2 ? 'auto' : 'us-east-1';
        }

        $bucket = trim((string) ($input['media_s3_bucket'] ?? ''));
        if ($bucket !== '' && preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $bucket) !== 1) {
            throw new InvalidArgumentException('Geçerli bir bucket adı girin (küçük harf, rakam, nokta veya tire).');
        }

        $accessKey = trim((string) ($input['media_s3_access_key'] ?? ''));
        $rawSecret = trim((string) ($input['media_s3_secret_key'] ?? ''));

        $publicUrl = rtrim(trim((string) ($input['media_s3_public_url'] ?? '')), '/');
        if ($publicUrl !== '' && filter_var($publicUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Geçerli bir Public CDN / R2.dev URL adresi girin.');
        }
        if ($publicUrl !== '' && !str_starts_with($publicUrl, 'https://') && !str_starts_with($publicUrl, 'http://')) {
            throw new InvalidArgumentException('Public CDN URL http:// veya https:// ile başlamalıdır.');
        }

        $prefixRaw = trim((string) ($input['media_s3_path_prefix'] ?? 'uploads'), '/');
        $prefix = preg_replace('/[^a-zA-Z0-9\/_\-]/', '', $prefixRaw) ?? 'uploads';
        $prefix = trim($prefix, '/');

        $usePathStyle = !empty($input['media_s3_use_path_style']) && (string) $input['media_s3_use_path_style'] !== '0' ? '1' : '0';
        $deleteLocal = !empty($input['media_s3_delete_local']) && (string) $input['media_s3_delete_local'] !== '0' ? '1' : '0';

        if ($driver->isRemote()) {
            $existingSecret = $this->setting('media_s3_secret_key', '');
            if ($bucket === '' || $accessKey === '' || ($rawSecret === '' && $existingSecret === '') || $publicUrl === '') {
                throw new InvalidArgumentException('Uzak depolama (R2/S3) için Bucket, Access Key, Secret Key ve Public CDN URL alanları zorunludur.');
            }
            if ($driver === StorageDriver::R2 && $endpoint === '') {
                throw new InvalidArgumentException('Cloudflare R2 için Endpoint URL (https://<account_id>.r2.cloudflarestorage.com) zorunludur.');
            }
        }

        $pairs = [
            'media_storage_driver' => $driver->value,
            'media_s3_endpoint' => $endpoint,
            'media_s3_region' => $region,
            'media_s3_bucket' => $bucket,
            'media_s3_access_key' => $accessKey,
            'media_s3_public_url' => $publicUrl,
            'media_s3_path_prefix' => $prefix,
            'media_s3_use_path_style' => $usePathStyle,
            'media_s3_delete_local' => $deleteLocal,
        ];

        if ($rawSecret !== '') {
            $pairs['media_s3_secret_key'] = $this->encryptSecret($rawSecret);
        }

        foreach ($pairs as $key => $value) {
            $this->db->table('settings')->upsert(
                [
                    'setting_key' => $key,
                    'setting_value' => $value,
                    'autoload' => 1,
                ],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }

        $this->settingsCache = null;
    }

    /**
     * Converts a local public path (e.g. `/uploads/2026/11/pic.webp`) into an S3 object key.
     */
    public function objectKeyFromPublicPath(string $publicPath, string $localPrefix = '/uploads'): string
    {
        $cleanLocalPrefix = '/' . trim($localPrefix, '/');
        $rel = ltrim($publicPath, '/');
        if (str_starts_with($publicPath, $cleanLocalPrefix . '/')) {
            $rel = ltrim(substr($publicPath, strlen($cleanLocalPrefix)), '/');
        } elseif ($this->publicBaseUrl !== '' && str_starts_with($publicPath, $this->publicBaseUrl . '/')) {
            $rel = ltrim(substr($publicPath, strlen($this->publicBaseUrl)), '/');
            $prefix = $this->pathPrefix;
            if ($prefix !== '' && str_starts_with($rel, $prefix . '/')) {
                return $rel;
            }
        }

        $prefix = $this->pathPrefix;

        return $prefix !== '' ? $prefix . '/' . ltrim($rel, '/') : ltrim($rel, '/');
    }

    /**
     * Builds the public CDN URL for a given S3/R2 object key.
     */
    public function publicUrlForKey(string $objectKey): string
    {
        $base = $this->publicBaseUrl;
        if ($base === '') {
            throw new RuntimeException('Public CDN URL tanımlı değil.');
        }

        return $base . '/' . ltrim($objectKey, '/');
    }

    /**
     * Uploads a local file to S3 / Cloudflare R2 via AWS Signature V4 `PUT` and returns its public URL.
     */
    public function putFile(string $localPath, string $objectKey, string $contentType): string
    {
        if (!FilesystemProbe::isReadableFile($localPath)) {
            throw new RuntimeException(sprintf('Yüklenecek yerel dosya okunamadı: %s', $localPath));
        }

        $bytes = @file_get_contents($localPath);
        if (!is_string($bytes)) {
            throw new RuntimeException(sprintf('Dosya içeriği okunamadı: %s', $localPath));
        }

        return $this->putObject($objectKey, $bytes, $contentType);
    }

    /**
     * Uploads raw bytes to S3 / Cloudflare R2 via AWS Signature V4 `PUT`.
     */
    public function putObject(string $objectKey, string $body, string $contentType = 'application/octet-stream'): string
    {
        $cfg = $this->assertRemoteConfigured();
        $cleanKey = ltrim($objectKey, '/');
        if ($cleanKey === '' || str_contains($cleanKey, '..') || str_contains($cleanKey, "\0")) {
            throw new InvalidArgumentException('Geçersiz S3/R2 nesne anahtarı.');
        }

        $target = $this->buildRequestTarget($cfg, $cleanKey);
        $extraHeaders = [
            'Content-Type' => $contentType,
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ];

        $headers = self::buildAwsSigV4Headers(
            method: 'PUT',
            host: $target['host'],
            canonicalUri: $target['canonical_uri'],
            queryParams: [],
            payload: $body,
            region: $cfg['region'],
            service: 's3',
            accessKey: $cfg['access_key'],
            secretKey: $cfg['secret_key'],
            extraHeaders: $extraHeaders,
        );

        $res = $this->sendHttp('PUT', $target['url'], $headers, $body);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new RuntimeException(sprintf(
                '%s yükleme hatası (HTTP %d): %s',
                $cfg['driver']->label(),
                $res['status'],
                self::extractErrorSnippet($res['body']),
            ));
        }

        return $this->publicUrlForKey($cleanKey);
    }

    /**
     * Deletes an object from S3 / Cloudflare R2 via AWS Signature V4 `DELETE`.
     */
    public function deleteObject(string $objectKey): bool
    {
        $cfg = $this->assertRemoteConfigured();
        $cleanKey = ltrim($objectKey, '/');
        if ($cleanKey === '' || str_contains($cleanKey, '..') || str_contains($cleanKey, "\0")) {
            return false;
        }

        $target = $this->buildRequestTarget($cfg, $cleanKey);
        $headers = self::buildAwsSigV4Headers(
            method: 'DELETE',
            host: $target['host'],
            canonicalUri: $target['canonical_uri'],
            queryParams: [],
            payload: '',
            region: $cfg['region'],
            service: 's3',
            accessKey: $cfg['access_key'],
            secretKey: $cfg['secret_key'],
        );

        $res = $this->sendHttp('DELETE', $target['url'], $headers, '');

        return $res['status'] >= 200 && $res['status'] < 300 || $res['status'] === 404;
    }

    /**
     * Probes bucket connectivity using a signed `GET /?list-type=2&max-keys=1` S3 API request.
     *
     * @return array{ok: bool, status: int, driver: string, bucket: string, error?: string}
     */
    public function testConnection(): array
    {
        try {
            $cfg = $this->assertRemoteConfigured();
            $queryParams = ['list-type' => '2', 'max-keys' => '1'];
            $target = $this->buildRequestTarget($cfg, '', $queryParams);

            $headers = self::buildAwsSigV4Headers(
                method: 'GET',
                host: $target['host'],
                canonicalUri: $target['canonical_uri'],
                queryParams: $queryParams,
                payload: '',
                region: $cfg['region'],
                service: 's3',
                accessKey: $cfg['access_key'],
                secretKey: $cfg['secret_key'],
            );

            $res = $this->sendHttp('GET', $target['url'], $headers, '');
            if ($res['status'] >= 200 && $res['status'] < 300) {
                return [
                    'ok' => true,
                    'status' => $res['status'],
                    'driver' => $cfg['driver']->value,
                    'bucket' => $cfg['bucket'],
                ];
            }

            return [
                'ok' => false,
                'status' => $res['status'],
                'driver' => $cfg['driver']->value,
                'bucket' => $cfg['bucket'],
                'error' => sprintf('HTTP %d: %s', $res['status'], self::extractErrorSnippet($res['body'])),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'status' => 0,
                'driver' => $this->driver->value,
                'bucket' => $this->setting('media_s3_bucket', ''),
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Generates AWS Signature Version 4 (`AWS4-HMAC-SHA256`) headers with zero SDK dependencies.
     *
     * @param array<string, string> $queryParams
     * @param array<string, string> $extraHeaders
     * @return list<string>
     */
    public static function buildAwsSigV4Headers(
        string $method,
        string $host,
        string $canonicalUri,
        array $queryParams,
        string $payload,
        string $region,
        string $service,
        string $accessKey,
        string $secretKey,
        array $extraHeaders = [],
        ?int $timestamp = null,
    ): array {
        $ts = $timestamp ?? time();
        $amzDate = gmdate('Ymd\THis\Z', $ts);
        $dateStamp = gmdate('Ymd', $ts);
        $payloadHash = hash('sha256', $payload);

        $headerMap = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];

        $rawHeadersOut = [];
        foreach ($extraHeaders as $k => $v) {
            $lower = strtolower(trim($k));
            $cleanVal = preg_replace('/\s+/', ' ', trim($v)) ?? trim($v);
            if ($lower !== '' && $lower !== 'host' && $lower !== 'x-amz-date' && $lower !== 'x-amz-content-sha256') {
                $headerMap[$lower] = $cleanVal;
                $rawHeadersOut[$k] = $cleanVal;
            }
        }

        ksort($headerMap, SORT_STRING);

        $canonicalHeaders = '';
        foreach ($headerMap as $k => $v) {
            $canonicalHeaders .= $k . ':' . $v . "\n";
        }
        $signedHeaderNames = implode(';', array_keys($headerMap));

        ksort($queryParams, SORT_STRING);
        $queryParts = [];
        foreach ($queryParams as $qk => $qv) {
            $queryParts[] = rawurlencode((string) $qk) . '=' . rawurlencode((string) $qv);
        }
        $canonicalQuery = implode('&', $queryParts);

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQuery,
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

        $out = [
            'Host: ' . $host,
            'X-Amz-Date: ' . $amzDate,
            'X-Amz-Content-Sha256: ' . $payloadHash,
            'Authorization: ' . $authorization,
        ];

        foreach ($rawHeadersOut as $k => $v) {
            $out[] = $k . ': ' . $v;
        }

        return $out;
    }

    /**
     * Resolves request URL, Host header, and SigV4 canonical URI for path-style or virtual-hosted-style endpoints.
     *
     * @param array{
     *     driver: StorageDriver,
     *     endpoint: string,
     *     region: string,
     *     bucket: string,
     *     use_path_style: bool
     * } $cfg
     * @param array<string, string> $queryParams
     * @return array{url: string, host: string, canonical_uri: string}
     */
    public function buildRequestTarget(array $cfg, string $objectKey, array $queryParams = []): array
    {
        $bucket = $cfg['bucket'];
        $cleanKey = ltrim($objectKey, '/');
        $encodedKey = self::encodeUriSegments($cleanKey);

        if ($cfg['endpoint'] !== '') {
            $parsed = parse_url($cfg['endpoint']);
            $scheme = is_array($parsed) && is_string($parsed['scheme'] ?? null) ? $parsed['scheme'] : 'https';
            $baseHost = is_array($parsed) && is_string($parsed['host'] ?? null) ? $parsed['host'] : '';
            $port = is_array($parsed) && isset($parsed['port']) ? ':' . (int) $parsed['port'] : '';
            $basePath = is_array($parsed) && is_string($parsed['path'] ?? null) ? rtrim($parsed['path'], '/') : '';

            if ($cfg['use_path_style']) {
                $host = $baseHost . $port;
                $canonicalUri = $basePath . '/' . rawurlencode($bucket) . ($encodedKey !== '' ? '/' . $encodedKey : '/');
            } else {
                $host = $bucket . '.' . $baseHost . $port;
                $canonicalUri = $basePath . ($encodedKey !== '' ? '/' . $encodedKey : '/');
            }
        } else {
            $region = $cfg['region'];
            if ($cfg['use_path_style']) {
                $host = 's3.' . $region . '.amazonaws.com';
                $canonicalUri = '/' . rawurlencode($bucket) . ($encodedKey !== '' ? '/' . $encodedKey : '/');
            } else {
                $host = $bucket . '.s3.' . $region . '.amazonaws.com';
                $canonicalUri = $encodedKey !== '' ? '/' . $encodedKey : '/';
            }
            $scheme = 'https';
        }

        $qs = '';
        if ($queryParams !== []) {
            ksort($queryParams, SORT_STRING);
            $parts = [];
            foreach ($queryParams as $qk => $qv) {
                $parts[] = rawurlencode((string) $qk) . '=' . rawurlencode((string) $qv);
            }
            $qs = '?' . implode('&', $parts);
        }

        return [
            'url' => $scheme . '://' . $host . $canonicalUri . $qs,
            'host' => $host,
            'canonical_uri' => $canonicalUri,
        ];
    }

    public function resetCache(): void
    {
        $this->settingsCache = null;
    }

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @return array{
     *     driver: StorageDriver,
     *     endpoint: string,
     *     region: string,
     *     bucket: string,
     *     access_key: string,
     *     secret_key: string,
     *     public_url: string,
     *     path_prefix: string,
     *     use_path_style: bool,
     *     delete_local: bool
     * }
     */
    private function assertRemoteConfigured(): array
    {
        $cfg = $this->resolvedConfig();
        if (!$cfg['driver']->isRemote()) {
            throw new RuntimeException('Uzak medya depolama (Cloudflare R2 / S3) etkin değil.');
        }

        if ($cfg['bucket'] === '' || $cfg['access_key'] === '' || $cfg['secret_key'] === '' || $cfg['public_url'] === '') {
            throw new RuntimeException('S3 / Cloudflare R2 kimlik bilgileri veya Public CDN URL eksik.');
        }

        if ($cfg['driver'] === StorageDriver::R2 && $cfg['endpoint'] === '') {
            throw new RuntimeException('Cloudflare R2 Endpoint URL eksik.');
        }

        return $cfg;
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function sendHttp(string $method, string $url, array $headers, string $body): array
    {
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($method, $url, $headers, $body);
        }

        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            throw SafetyFlags::fromConfig($this->config)->exceptionFor(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                'Uzak S3/R2 depolama ağ isteği engellendi.',
            );
        }

        try {
            $resp = $this->safeHttp->request([
                'url' => $url,
                'method' => strtoupper($method),
                'headers' => $headers,
                'body' => ($method === 'PUT' || $method === 'POST') ? $body : null,
                'connect_timeout' => 10,
                'timeout' => 45,
                'max_redirects' => 0,
                'max_bytes' => 52_428_800,
                'allowed_schemes' => ['https', 'http'],
                'allowed_ports' => [80, 443, 9000],
            ]);

            return [
                'status' => $resp->status,
                'headers' => $resp->headers,
                'body' => $resp->body,
            ];
        } catch (SafeHttpException $e) {
            throw new RuntimeException('S3/R2 ağ hatası: ' . $e->getMessage(), 0, $e);
        }
    }

    private function encryptSecret(string $plaintext): string
    {
        return $this->vault->encrypt($plaintext, 's3_secret_key');
    }

    private function decryptSecret(string $stored): string
    {
        return $this->vault->decrypt($stored, 's3_secret_key', function (string $legacy): string {
            if (!str_starts_with($legacy, self::ENCRYPTION_PREFIX) || !function_exists('openssl_decrypt')) {
                return $legacy;
            }
            $appKey = trim($this->config->string('security.app_key', ''));
            if ($appKey === '') {
                return '';
            }
            $raw = base64_decode(substr($legacy, strlen(self::ENCRYPTION_PREFIX)), true);
            if (!is_string($raw) || strlen($raw) <= 28) {
                return '';
            }
            $key = hash('sha256', $appKey, true);
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return is_string($plain) ? $plain : '';
        });
    }

    private static function encodeUriSegments(string $key): string
    {
        if ($key === '') {
            return '';
        }

        $segments = explode('/', $key);
        $encoded = array_map(static fn(string $seg): string => rawurlencode($seg), $segments);

        return implode('/', $encoded);
    }

    private static function extractErrorSnippet(string $body): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');

        return $clean !== '' ? mb_substr($clean, 0, 200) : 'İstek reddedildi.';
    }

    /**
     * @return array<string, string>
     */
    private function loadSettings(): array
    {
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }

        $loaded = self::DEFAULT_SETTINGS;

        try {
            $rows = $this->db->table('settings')
                ->where('setting_key', 'LIKE', 'media_%')
                ->get();

            foreach ($rows as $row) {
                $k = (string) ($row['setting_key'] ?? '');
                if ($k !== '' && array_key_exists('setting_value', $row) && $row['setting_value'] !== null) {
                    $loaded[$k] = (string) $row['setting_value'];
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to defaults during early bootstrap.
        }

        $this->settingsCache = $loaded;

        return $this->settingsCache;
    }
}
