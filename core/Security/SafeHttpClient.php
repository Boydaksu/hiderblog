<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Config;

/**
 * Centralized SSRF-hardened, bounded HTTP client.
 *
 * Enforces:
 *  - Scheme & port allowlisting (http/https, ports 80/443 by default)
 *  - Userinfo (`user:pass@host`) rejection
 *  - DNS A & AAAA resolution with mandatory public-IP verification across ALL resolved IPs
 *  - Strict blocking of IPv4/IPv6 loopback, RFC1918, CGNAT, link-local, cloud metadata, ULA, and IPv4-mapped IPv6
 *  - DNS pinning (`CURLOPT_RESOLVE`) to eliminate TOCTOU / DNS rebinding attacks
 *  - Manual hop-by-hop redirect validation (`CURLOPT_FOLLOWLOCATION` disabled) with auth header stripping on cross-host hops
 *  - Mandatory TLS certificate verification
 *  - Streaming max response bytes & timeout budgets
 *  - Explicit opt-in support (`allow_private_network`) for intentional internal integrations
 */
final class SafeHttpClient
{
    public const int DEFAULT_TIMEOUT = 10;
    public const int DEFAULT_CONNECT_TIMEOUT = 5;
    public const int DEFAULT_MAX_BYTES = 2_097_152; // 2 MiB
    public const int DEFAULT_MAX_REDIRECTS = 0;

    /** @var list<string> */
    private const array BLOCKED_HOSTNAMES = [
        'localhost',
        'localhost.localdomain',
        'ip6-localhost',
        'ip6-loopback',
        'metadata',
        'metadata.google.internal',
        'metadata.goog',
        'instance-data',
    ];

    /** @var (callable(string): list<string>)|null */
    private mixed $dnsResolver;

    /** @var (callable(array<string, mixed>): array<string, mixed>)|null */
    private mixed $transport;

    /**
     * @param (callable(string): list<string>)|null $dnsResolver Returns list of IPv4/IPv6 strings for a hostname
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $transport Optional HTTP transport for testing
     */
    public function __construct(
        private readonly ?Config $config = null,
        ?callable $dnsResolver = null,
        ?callable $transport = null,
    ) {
        $this->dnsResolver = $dnsResolver;
        $this->transport = $transport;
    }

    /**
     * Executes an SSRF-protected bounded HTTP request.
     *
     * @param array{
     *     url: string,
     *     method?: string,
     *     headers?: array<string|int, string>,
     *     body?: ?string,
     *     timeout?: int,
     *     connect_timeout?: int,
     *     max_bytes?: int,
     *     max_redirects?: int,
     *     allowed_schemes?: list<string>,
     *     allowed_ports?: list<int>,
     *     allowed_hosts?: list<string>,
     *     allow_private_network?: bool,
     *     save_to_file?: ?string,
     *     user_agent?: string,
     *     range?: ?string,
     *     verify_tls?: bool,
     *     safety_flag?: string|false|null,
     * } $spec
     */
    public function request(array $spec): SafeHttpResponse
    {
        if (($spec['verify_tls'] ?? true) === false) {
            throw new SafeHttpException(
                'TLS sertifika doğrulaması güvenlik nedeniyle devre dışı bırakılamaz.',
                SafeHttpException::ERROR_TLS_REQUIRED,
            );
        }

        // Check active SafetyFlag gate (defaults to ALLOW_OUTBOUND_HTTP unless custom transport/override)
        $safetyFlag = array_key_exists('safety_flag', $spec)
            ? $spec['safety_flag']
            : SafetyFlags::ALLOW_OUTBOUND_HTTP;

        if ($this->transport === null && is_string($safetyFlag) && $safetyFlag !== '') {
            $safety = SafetyFlags::fromConfig($this->config);
            if (!$safety->isEnabled($safetyFlag)) {
                throw $safety->exceptionFor($safetyFlag, 'Güvenli dış ağ istemcisi (SafeHttpClient) isteği duraklatıldı.');
            }
        }

        $method = strtoupper(trim((string) ($spec['method'] ?? 'GET')));
        if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new SafeHttpException(
                sprintf('Desteklenmeyen HTTP metodu: %s', $method),
                SafeHttpException::ERROR_INVALID_URL,
            );
        }

        $currentUrl = trim((string) ($spec['url'] ?? ''));
        $body = isset($spec['body']) ? (string) $spec['body'] : null;
        $timeout = max(1, min(120, (int) ($spec['timeout'] ?? self::DEFAULT_TIMEOUT)));
        $connectTimeout = max(1, min(30, min($timeout, (int) ($spec['connect_timeout'] ?? self::DEFAULT_CONNECT_TIMEOUT))));
        $maxBytes = max(1, min(104_857_600, (int) ($spec['max_bytes'] ?? self::DEFAULT_MAX_BYTES)));
        $maxRedirects = max(0, min(5, (int) ($spec['max_redirects'] ?? self::DEFAULT_MAX_REDIRECTS)));

        $allowedSchemes = array_values(array_unique(array_map(
            static fn(string $s): string => strtolower(trim($s)),
            $spec['allowed_schemes'] ?? ['https', 'http'],
        )));
        $allowedPorts = array_values(array_unique(array_map(
            static fn(int|string $p): int => (int) $p,
            $spec['allowed_ports'] ?? [80, 443],
        )));
        $allowedHosts = array_values(array_filter(array_map(
            static fn(string $h): string => strtolower(trim($h)),
            $spec['allowed_hosts'] ?? [],
        ), static fn(string $h): bool => $h !== ''));

        $allowPrivateNetwork = array_key_exists('allow_private_network', $spec)
            ? (bool) $spec['allow_private_network']
            : ($this->config?->bool('security.allow_private_outbound', false) ?? false);

        $saveToFile = isset($spec['save_to_file']) && trim((string) $spec['save_to_file']) !== ''
            ? (string) $spec['save_to_file']
            : null;
        $userAgent = trim((string) ($spec['user_agent'] ?? 'HiderBlog-SafeHttp/1.0'));
        $range = isset($spec['range']) && trim((string) $spec['range']) !== '' ? trim((string) $spec['range']) : null;
        $headers = $this->normalizeRequestHeaders($spec['headers'] ?? [], $userAgent);

        $startNs = hrtime(true);
        $redirectsFollowed = 0;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $target = $this->validateAndResolveTarget(
                $currentUrl,
                $allowedSchemes,
                $allowedPorts,
                $allowedHosts,
                $allowPrivateNetwork,
            );

            $rawResponse = $this->dispatchHop([
                'url' => $target['url'],
                'method' => $method,
                'scheme' => $target['scheme'],
                'host' => $target['host'],
                'port' => $target['port'],
                'pinned_ip' => $target['pinned_ip'],
                'resolved_ips' => $target['resolved_ips'],
                'headers' => $headers,
                'body' => ($method === 'GET' || $method === 'HEAD') ? null : $body,
                'timeout' => $timeout,
                'connect_timeout' => $connectTimeout,
                'max_bytes' => $maxBytes,
                'allowed_schemes' => $allowedSchemes,
                'save_to_file' => $saveToFile,
                'range' => $range,
            ]);

            $status = (int) ($rawResponse['status'] ?? 0);
            $respHeaders = $this->normalizeResponseHeaders($rawResponse['headers'] ?? []);
            $respBody = (string) ($rawResponse['body'] ?? '');
            $bytesRead = (int) ($rawResponse['bytes_read'] ?? strlen($respBody));

            // Strict size enforcement even when custom transport returns raw string
            if ($bytesRead > $maxBytes || strlen($respBody) > $maxBytes) {
                if ($saveToFile !== null && is_file($saveToFile)) {
                    @unlink($saveToFile);
                }
                throw new SafeHttpException(
                    sprintf('Uzak yanıt boyutu güvenlik bütçesini (%d bayt) aştı.', $maxBytes),
                    SafeHttpException::ERROR_RESPONSE_TOO_LARGE,
                    $status,
                );
            }

            // Handle HTTP redirects manually so every redirect target goes through full SSRF/DNS validation
            if (in_array($status, [301, 302, 303, 307, 308], true) && isset($respHeaders['location'])) {
                if ($maxRedirects === 0) {
                    // Caller disabled redirects explicitly: return 3xx response without following Location
                    return new SafeHttpResponse(
                        status: $status,
                        headers: $respHeaders,
                        body: $respBody,
                        effectiveUrl: $target['url'],
                        resolvedIp: $target['pinned_ip'],
                        redirectsFollowed: $redirectsFollowed,
                        bytesRead: $bytesRead,
                        latencyMs: round((hrtime(true) - $startNs) / 1_000_000, 1),
                    );
                }

                if ($hop >= $maxRedirects) {
                    if ($saveToFile !== null && is_file($saveToFile)) {
                        @unlink($saveToFile);
                    }
                    throw new SafeHttpException(
                        sprintf('Maksimum yönlendirme sınırı (%d) aşıldı.', $maxRedirects),
                        SafeHttpException::ERROR_REDIRECT_LIMIT,
                        $status,
                    );
                }

                $nextUrl = $this->resolveRedirectUrl($target['url'], $respHeaders['location']);
                $nextHost = strtolower(trim((string) (parse_url($nextUrl, PHP_URL_HOST) ?? ''), "[] \t."));

                // Strip sensitive credentials when redirecting to a different host
                if ($nextHost !== '' && $nextHost !== $target['host']) {
                    $headers = $this->stripSensitiveHeaders($headers);
                }

                // Follow RFC 9110 method semantics on redirect
                if (in_array($status, [301, 302, 303], true) && $method !== 'HEAD') {
                    $method = 'GET';
                    $body = null;
                }

                $currentUrl = $nextUrl;
                $redirectsFollowed++;
                continue;
            }

            return new SafeHttpResponse(
                status: $status,
                headers: $respHeaders,
                body: $respBody,
                effectiveUrl: $target['url'],
                resolvedIp: $target['pinned_ip'],
                redirectsFollowed: $redirectsFollowed,
                bytesRead: $bytesRead,
                latencyMs: round((hrtime(true) - $startNs) / 1_000_000, 1),
            );
        }

        throw new SafeHttpException('Yönlendirme döngüsü tamamlanamadı.', SafeHttpException::ERROR_REDIRECT_LIMIT);
    }

    /**
     * Validates URL structure, scheme, port, host allowlist, and DNS A/AAAA public IP constraints.
     *
     * @param list<string> $allowedSchemes
     * @param list<int> $allowedPorts
     * @param list<string> $allowedHosts
     * @return array{url: string, scheme: string, host: string, port: int, pinned_ip: string, resolved_ips: list<string>}
     */
    public function validateAndResolveTarget(
        string $url,
        array $allowedSchemes = ['https', 'http'],
        array $allowedPorts = [80, 443],
        array $allowedHosts = [],
        bool $allowPrivateNetwork = false,
    ): array {
        $cleanUrl = trim($url);
        if ($cleanUrl === '' || preg_match('/[\x00-\x1F\x7F]/', $cleanUrl) === 1) {
            throw new SafeHttpException('Geçersiz veya kontrol karakteri içeren URL.', SafeHttpException::ERROR_INVALID_URL);
        }

        $parts = parse_url($cleanUrl);
        if (!is_array($parts) || !isset($parts['scheme'])) {
            throw new SafeHttpException('URL ayrıştırılamadı (şema eksik).', SafeHttpException::ERROR_INVALID_URL);
        }

        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, $allowedSchemes, true)) {
            throw new SafeHttpException(
                sprintf('İzin verilmeyen URL şeması: %s', $scheme),
                SafeHttpException::ERROR_SCHEME_NOT_ALLOWED,
            );
        }

        if (!isset($parts['host'])) {
            throw new SafeHttpException('URL ayrıştırılamadı (host eksik).', SafeHttpException::ERROR_INVALID_URL);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new SafeHttpException('URL içinde kullanıcı bilgisi (@) kullanılamaz.', SafeHttpException::ERROR_INVALID_URL);
        }

        $rawHost = trim((string) $parts['host'], "[] \t");
        if ($rawHost === '' || str_ends_with($rawHost, '.')) {
            throw new SafeHttpException('Geçersiz hedef sunucu adı.', SafeHttpException::ERROR_INVALID_URL);
        }
        $host = strtolower($rawHost);
        if ($host === '' || preg_match('/\s/', $host) === 1) {
            throw new SafeHttpException('Geçersiz hedef sunucu adı.', SafeHttpException::ERROR_INVALID_URL);
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535 || !in_array($port, $allowedPorts, true)) {
            throw new SafeHttpException(
                sprintf('İzin verilmeyen hedef port: %d', $port),
                SafeHttpException::ERROR_PORT_NOT_ALLOWED,
            );
        }

        if ($allowedHosts !== [] && !self::hostMatchesAllowlist($host, $allowedHosts)) {
            throw new SafeHttpException(
                sprintf('Hedef sunucu (%s) izin verilen host listesinde değil.', $host),
                SafeHttpException::ERROR_HOST_NOT_ALLOWED,
            );
        }

        if (!$allowPrivateNetwork && self::isDisallowedInternalHostname($host)) {
            throw new SafeHttpException(
                sprintf('İç ağ veya metadata ana bilgisayar adı engellendi: %s', $host),
                SafeHttpException::ERROR_SSRF_BLOCKED,
            );
        }

        $ips = $this->resolveIps($host);
        if ($ips === []) {
            throw new SafeHttpException(
                sprintf('DNS çözümlemesi başarısız oldu: %s', $host),
                SafeHttpException::ERROR_DNS_RESOLUTION_FAILED,
            );
        }

        if (!$allowPrivateNetwork) {
            foreach ($ips as $ip) {
                if (!self::isPublicIp($ip)) {
                    throw new SafeHttpException(
                        sprintf('SSRF koruması: %s (%s) özel/yerel/rezerve IP aralığına çözümlendiği için engellendi.', $host, $ip),
                        SafeHttpException::ERROR_SSRF_BLOCKED,
                    );
                }
            }
        }

        // Strip fragment from effective URL
        $normalizedUrl = preg_replace('/#.*$/', '', $cleanUrl) ?? $cleanUrl;

        return [
            'url' => $normalizedUrl,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'pinned_ip' => $ips[0],
            'resolved_ips' => $ips,
        ];
    }

    /**
     * Checks whether a given IPv4 or IPv6 address is strictly globally routable (public).
     */
    public static function isPublicIp(string $ip): bool
    {
        $cleanIp = trim($ip, "[] \t");
        if ($cleanIp === '' || filter_var($cleanIp, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // Basic PHP filter check (rejects obvious private/reserved)
        if (filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $bin = @inet_pton($cleanIp);
        if (!is_string($bin)) {
            return false;
        }

        if (strlen($bin) === 4) {
            return self::isPublicIpv4Binary($bin);
        }

        if (strlen($bin) === 16) {
            return self::isPublicIpv6Binary($bin);
        }

        return false;
    }

    private static function isPublicIpv4Binary(string $bin): bool
    {
        $addr = unpack('N', $bin);
        if (!is_array($addr) || !isset($addr[1])) {
            return false;
        }

        $ipInt = (int) $addr[1];

        // Unsigned 32-bit comparisons via bitmasks
        $blockedCidrs = [
            [0x00000000, 0xFF000000], // 0.0.0.0/8 (Current network)
            [0x0A000000, 0xFF000000], // 10.0.0.0/8 (RFC1918 Private)
            [0x64400000, 0xFFC00000], // 100.64.0.0/10 (RFC6598 CGNAT)
            [0x7F000000, 0xFF000000], // 127.0.0.0/8 (Loopback)
            [0xA9FE0000, 0xFFFF0000], // 169.254.0.0/16 (Link-local / Cloud Metadata)
            [0xAC100000, 0xFFF00000], // 172.16.0.0/12 (RFC1918 Private)
            [0xC0000000, 0xFFFFFF00], // 192.0.0.0/24 (IETF Protocol Assignments)
            [0xC0000200, 0xFFFFFF00], // 192.0.2.0/24 (TEST-NET-1)
            [0xC0586300, 0xFFFFFF00], // 192.88.99.0/24 (6to4 Relay Anycast)
            [0xC0A80000, 0xFFFF0000], // 192.168.0.0/16 (RFC1918 Private)
            [0xC6120000, 0xFFFE0000], // 198.18.0.0/15 (Benchmarking)
            [0xC6336400, 0xFFFFFF00], // 198.51.100.0/24 (TEST-NET-2)
            [0xCB007100, 0xFFFFFF00], // 203.0.113.0/24 (TEST-NET-3)
            [0xE0000000, 0xF0000000], // 224.0.0.0/4 (Multicast)
            [0xF0000000, 0xF0000000], // 240.0.0.0/4 (Reserved / Broadcast 255.255.255.255)
        ];

        foreach ($blockedCidrs as [$network, $mask]) {
            if (($ipInt & $mask) === ($network & $mask)) {
                return false;
            }
        }

        return true;
    }

    private static function isPublicIpv6Binary(string $bin): bool
    {
        // ::/128 (Unspecified) or ::1/128 (Loopback)
        $prefix15 = substr($bin, 0, 15);
        $lastByte = ord($bin[15]);
        if ($prefix15 === str_repeat("\x00", 15) && ($lastByte === 0 || $lastByte === 1)) {
            return false;
        }

        // ::ffff:0:0/96 (IPv4-mapped IPv6) -> verify embedded IPv4
        if (substr($bin, 0, 12) === str_repeat("\x00", 10) . "\xff\xff") {
            return self::isPublicIpv4Binary(substr($bin, 12, 4));
        }

        // ::/96 (IPv4-compatible IPv6 deprecated) -> verify embedded IPv4
        if (substr($bin, 0, 12) === str_repeat("\x00", 12)) {
            return self::isPublicIpv4Binary(substr($bin, 12, 4));
        }

        // 64:ff9b::/96 (NAT64 well-known prefix) -> verify embedded IPv4
        if (substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\x00", 8)) {
            return false;
        }

        // 64:ff9b:1::/48 (NAT64 local-use)
        if (substr($bin, 0, 6) === "\x00\x64\xff\x9b\x00\x01") {
            return false;
        }

        // 100::/64 (Discard-only)
        if (substr($bin, 0, 8) === "\x01\x00" . str_repeat("\x00", 6)) {
            return false;
        }

        // 2001:db8::/32 (Documentation), 2001::/32 (Teredo), 2002::/16 (6to4)
        $b0 = ord($bin[0]);
        $b1 = ord($bin[1]);
        $b2 = ord($bin[2]);
        $b3 = ord($bin[3]);
        if ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x0d && $b3 === 0xb8) {
            return false;
        }
        if ($b0 === 0x20 && $b1 === 0x01 && $b2 === 0x00 && $b3 === 0x00) {
            return false;
        }
        if ($b0 === 0x20 && $b1 === 0x02) {
            return false;
        }

        // fc00::/7 (Unique Local Address: fc00:: - fdff::, includes AWS fd00:ec2::254 metadata)
        if (($b0 & 0xfe) === 0xfc) {
            return false;
        }

        // fe80::/10 (Link-local)
        if ($b0 === 0xfe && ($b1 & 0xc0) === 0x80) {
            return false;
        }

        // fec0::/10 (Site-local deprecated)
        if ($b0 === 0xfe && ($b1 & 0xc0) === 0xc0) {
            return false;
        }

        // ff00::/8 (Multicast)
        if ($b0 === 0xff) {
            return false;
        }

        return true;
    }

    private static function isDisallowedInternalHostname(string $host): bool
    {
        if (in_array($host, self::BLOCKED_HOSTNAMES, true)) {
            return true;
        }

        foreach (['.localhost', '.local', '.internal', '.localdomain', '.home', '.arpa'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $allowedHosts
     */
    private static function hostMatchesAllowlist(string $host, array $allowedHosts): bool
    {
        foreach ($allowedHosts as $pattern) {
            if (str_starts_with($pattern, '*.')) {
                $base = substr($pattern, 2);
                if ($host === $base || str_ends_with($host, '.' . $base)) {
                    return true;
                }
            } elseif ($host === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves both A (IPv4) and AAAA (IPv6) records for a host.
     *
     * @return list<string>
     */
    private function resolveIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            $ips = ($this->dnsResolver)($host);
            return array_values(array_unique(array_filter(
                array_map(static fn(mixed $ip): string => trim((string) $ip, "[] \t"), is_array($ips) ? $ips : []),
                static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false,
            )));
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $ips = [];
        if (function_exists('dns_get_record')) {
            $aRecords = @dns_get_record($host, DNS_A);
            if (is_array($aRecords)) {
                foreach ($aRecords as $rec) {
                    if (isset($rec['ip']) && is_string($rec['ip']) && filter_var($rec['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                        $ips[] = $rec['ip'];
                    }
                }
            }

            $aaaaRecords = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaaRecords)) {
                foreach ($aaaaRecords as $rec) {
                    if (isset($rec['ipv6']) && is_string($rec['ipv6']) && filter_var($rec['ipv6'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                        $ips[] = $rec['ipv6'];
                    }
                }
            }
        }

        if ($ips === [] && function_exists('gethostbynamel')) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                foreach ($fallback as $ip) {
                    if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                        $ips[] = $ip;
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @param array<string, mixed> $prepared
     * @return array<string, mixed>
     */
    private function dispatchHop(array $prepared): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($prepared);
        }

        return $this->executeCurlHop($prepared);
    }

    /**
     * @param array<string, mixed> $prepared
     * @return array{status: int, headers: array<string, string>, body: string, bytes_read: int}
     */
    private function executeCurlHop(array $prepared): array
    {
        if (!function_exists('curl_init')) {
            throw new SafeHttpException('Dış HTTP istekleri için PHP cURL eklentisi gereklidir.', SafeHttpException::ERROR_TRANSPORT);
        }

        $url = (string) $prepared['url'];
        $method = (string) $prepared['method'];
        $host = (string) $prepared['host'];
        $port = (int) $prepared['port'];
        $pinnedIp = (string) $prepared['pinned_ip'];
        /** @var list<string> $headerLines */
        $headerLines = $prepared['headers'];
        $body = $prepared['body'];
        $timeout = (int) $prepared['timeout'];
        $connectTimeout = (int) $prepared['connect_timeout'];
        $maxBytes = (int) $prepared['max_bytes'];
        /** @var list<string> $allowedSchemes */
        $allowedSchemes = $prepared['allowed_schemes'];
        $saveToFile = $prepared['save_to_file'];
        $range = $prepared['range'];

        $ch = curl_init($url);
        if ($ch === false) {
            throw new SafeHttpException('cURL oturumu başlatılamadı.', SafeHttpException::ERROR_TRANSPORT);
        }

        $respHeaders = [];
        $bytesRead = 0;
        $sizeExceeded = false;
        $buffer = '';
        $fileHandle = null;

        if ($saveToFile !== null) {
            $fileHandle = @fopen($saveToFile, 'wb');
            if ($fileHandle === false) {
                curl_close($ch);
                throw new SafeHttpException('İndirme hedef dosyası açılamadı.', SafeHttpException::ERROR_TRANSPORT);
            }
        }

        $protocolMask = 0;
        if (in_array('https', $allowedSchemes, true) && defined('CURLPROTO_HTTPS')) {
            $protocolMask |= CURLPROTO_HTTPS;
        }
        if (in_array('http', $allowedSchemes, true) && defined('CURLPROTO_HTTP')) {
            $protocolMask |= CURLPROTO_HTTP;
        }

        try {
            $opts = [
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_PROXY => '', // Bypass ambient HTTP_PROXY/HTTPS_PROXY so DNS pinning cannot be circumvented
                CURLOPT_FOLLOWLOCATION => false, // Strictly disabled: redirects are validated manually per hop
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
                    $len = strlen($headerLine);
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return $len;
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$bytesRead, &$sizeExceeded, &$buffer, $fileHandle, $maxBytes): int {
                    $chunkLen = strlen($chunk);
                    $bytesRead += $chunkLen;
                    if ($bytesRead > $maxBytes) {
                        $sizeExceeded = true;
                        return 0; // Aborts transfer cleanly via CURLE_WRITE_ERROR
                    }

                    if ($fileHandle !== null) {
                        $written = fwrite($fileHandle, $chunk);
                        if ($written === false || $written !== $chunkLen) {
                            return 0;
                        }
                    } else {
                        $buffer .= $chunk;
                    }

                    return $chunkLen;
                },
            ];

            if ($protocolMask !== 0) {
                $opts[CURLOPT_PROTOCOLS] = $protocolMask;
                $opts[CURLOPT_REDIR_PROTOCOLS] = $protocolMask;
            }

            // Pin connection strictly to the validated IP (eliminates DNS rebinding / TOCTOU)
            if (filter_var($host, FILTER_VALIDATE_IP) === false) {
                $formattedIp = str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp;
                $opts[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$formattedIp}"];
            }

            if ($method === 'HEAD') {
                $opts[CURLOPT_NOBODY] = true;
            } elseif ($method === 'POST') {
                $opts[CURLOPT_POST] = true;
                if ($body !== null) {
                    $opts[CURLOPT_POSTFIELDS] = $body;
                }
            } elseif ($method !== 'GET') {
                $opts[CURLOPT_CUSTOMREQUEST] = $method;
                if ($body !== null) {
                    $opts[CURLOPT_POSTFIELDS] = $body;
                }
            }

            if ($range !== null && $method === 'GET') {
                $opts[CURLOPT_RANGE] = $range;
            }

            curl_setopt_array($ch, $opts);
            $execOk = curl_exec($ch);
            $curlErr = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

            if ($fileHandle !== null) {
                fclose($fileHandle);
                $fileHandle = null;
            }

            if ($sizeExceeded) {
                if ($saveToFile !== null && is_file($saveToFile)) {
                    @unlink($saveToFile);
                }
                throw new SafeHttpException(
                    sprintf('Uzak yanıt boyutu maksimum güvenlik sınırını (%d bayt) aştı.', $maxBytes),
                    SafeHttpException::ERROR_RESPONSE_TOO_LARGE,
                    $status,
                );
            }

            if ($execOk === false) {
                if ($saveToFile !== null && is_file($saveToFile)) {
                    @unlink($saveToFile);
                }
                throw new SafeHttpException(
                    $curlErr !== '' ? $curlErr : 'Uzak HTTP bağlantısı başarısız oldu.',
                    SafeHttpException::ERROR_TRANSPORT,
                    $status,
                );
            }

            return [
                'status' => $status,
                'headers' => $respHeaders,
                'body' => $saveToFile !== null ? '' : $buffer,
                'bytes_read' => $bytesRead,
            ];
        } finally {
            if (is_resource($fileHandle)) {
                fclose($fileHandle);
            }
            curl_close($ch);
        }
    }

    /**
     * @param array<string|int, string> $rawHeaders
     * @return list<string>
     */
    private function normalizeRequestHeaders(array $rawHeaders, string $userAgent): array
    {
        $lines = [];
        $hasUserAgent = false;

        foreach ($rawHeaders as $key => $val) {
            if (is_int($key)) {
                $clean = trim(str_replace(["\r", "\n", "\0"], '', (string) $val));
                if ($clean !== '' && str_contains($clean, ':')) {
                    if (stripos($clean, 'user-agent:') === 0) {
                        $hasUserAgent = true;
                    }
                    $lines[] = $clean;
                }
            } else {
                $cleanName = trim(str_replace(["\r", "\n", "\0"], '', (string) $key));
                $cleanVal = trim(str_replace(["\r", "\n", "\0"], '', (string) $val));
                if ($cleanName !== '') {
                    if (strtolower($cleanName) === 'user-agent') {
                        $hasUserAgent = true;
                    }
                    $lines[] = $cleanName . ': ' . $cleanVal;
                }
            }
        }

        if (!$hasUserAgent && $userAgent !== '') {
            $lines[] = 'User-Agent: ' . str_replace(["\r", "\n", "\0"], '', $userAgent);
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $headers
     * @return array<string, string>
     */
    private function normalizeResponseHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower(trim((string) $k))] = trim((string) $v);
        }
        return $normalized;
    }

    /**
     * @param list<string> $headerLines
     * @return list<string>
     */
    private function stripSensitiveHeaders(array $headerLines): array
    {
        return array_values(array_filter($headerLines, static function (string $line): bool {
            $lower = strtolower($line);
            return !str_starts_with($lower, 'authorization:')
                && !str_starts_with($lower, 'cookie:')
                && !str_starts_with($lower, 'proxy-authorization:');
        }));
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        $loc = trim($location);
        if ($loc === '' || preg_match('/[\x00-\x1F\x7F]/', $loc) === 1) {
            throw new SafeHttpException('Geçersiz yönlendirme (Location) başlığı.', SafeHttpException::ERROR_REDIRECT_INVALID);
        }

        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+\-.]*:/', $loc) === 1) {
            return $loc;
        }

        $baseParts = parse_url($baseUrl);
        if (!is_array($baseParts) || !isset($baseParts['scheme'], $baseParts['host'])) {
            throw new SafeHttpException('Yönlendirme temel URL ayrıştırılamadı.', SafeHttpException::ERROR_REDIRECT_INVALID);
        }

        $scheme = $baseParts['scheme'];
        $host = $baseParts['host'];
        $port = isset($baseParts['port']) ? ':' . $baseParts['port'] : '';

        if (str_starts_with($loc, '//')) {
            return $scheme . ':' . $loc;
        }

        $origin = $scheme . '://' . $host . $port;
        if (str_starts_with($loc, '/')) {
            return $origin . $loc;
        }

        $basePath = (string) ($baseParts['path'] ?? '/');
        $dir = preg_replace('#/[^/]*$#', '/', $basePath) ?: '/';

        return $origin . $dir . $loc;
    }
}
