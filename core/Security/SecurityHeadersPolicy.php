<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Config;
use Core\Database;
use Core\Event;
use Core\Performance\SpeculationRules;
use Core\Request;
use Core\Response;
use Core\ThemeManager;
use Modules\Analytics\AnalyticsEngine;
use Throwable;

/**
 * Single authoritative owner of HTTP Security Headers, Context-Aware CSP
 * (Public vs Admin/Installer), Trusted Host Validation, HTTPS Admin Enforcement,
 * and Explicit HSTS Policy across dynamic routes, static cache hits, and error pages.
 */
final class SecurityHeadersPolicy
{
    public const string CSP_MODE_ENFORCE = 'enforce';
    public const string CSP_MODE_REPORT_ONLY = 'report-only';
    public const string CSP_MODE_OFF = 'off';

    public private(set) string $currentNonce = '';

    public function __construct(
        private readonly Config $config,
        private readonly ?Database $db = null,
        private readonly ?SpeculationRules $speculation = null,
    ) {}

    public function bindRequest(Request $request): void
    {
        $this->currentNonce = $request->cspNonce;
    }

    /**
     * Resolves merged header settings (Config defaults overridden by persisted DB settings).
     *
     * @return array{
     *     csp: string,
     *     csp_mode: string,
     *     csp_report_uri: string,
     *     x_frame_options: string,
     *     hsts_enabled: bool,
     *     hsts_max_age: int,
     *     hsts_include_subdomains: bool
     * }
     */
    public function resolveSettings(): array
    {
        $map = [];
        if ($this->db !== null && $this->config->loadedFromFile) {
            try {
                $rows = $this->db->table('settings')
                    ->select('setting_key', 'setting_value')
                    ->whereIn('setting_key', [
                        'security_csp',
                        'security_csp_mode',
                        'security_csp_report_uri',
                        'security_x_frame_options',
                        'security_hsts_enabled',
                        'security_hsts_max_age',
                        'security_hsts_include_subdomains',
                    ])
                    ->get();
                foreach ($rows as $row) {
                    $map[(string) $row['setting_key']] = (string) ($row['setting_value'] ?? '');
                }
            } catch (Throwable) {
                // Pre-install or unavailable DB falls back cleanly to Config values.
            }
        }

        $configCsp = $this->config->get('security.csp');
        $customCsp = array_key_exists('security_csp', $map)
            ? $map['security_csp']
            : (is_string($configCsp) ? $configCsp : '');
        $customCsp = self::sanitizeHeaderValue($customCsp);

        $rawMode = strtolower(trim($map['security_csp_mode'] ?? $this->config->string('security.csp_mode', self::CSP_MODE_ENFORCE)));
        $cspMode = in_array($rawMode, [self::CSP_MODE_ENFORCE, self::CSP_MODE_REPORT_ONLY, self::CSP_MODE_OFF], true)
            ? $rawMode
            : self::CSP_MODE_ENFORCE;

        $reportUri = self::sanitizeHeaderValue(
            $map['security_csp_report_uri'] ?? $this->config->string('security.csp_report_uri', ''),
        );

        $frame = strtoupper(trim($map['security_x_frame_options'] ?? $this->config->string('security.x_frame_options', 'SAMEORIGIN')));
        if (!in_array($frame, ['DENY', 'SAMEORIGIN'], true)) {
            $frame = 'SAMEORIGIN';
        }

        $defaultHsts = $this->config->get('security.hsts_enabled');
        $hstsFallback = $defaultHsts !== null
            ? ($this->config->bool('security.hsts_enabled', false) ? '1' : '0')
            : ($this->config->bool('security.force_https', false) ? '1' : '0');
        $hstsEnabled = ($map['security_hsts_enabled'] ?? $hstsFallback) === '1';

        $hstsMaxAge = max(
            300,
            (int) ($map['security_hsts_max_age'] ?? $this->config->int('security.hsts_max_age', 31536000)),
        );

        $subdomainsDefault = $this->config->bool('security.hsts_include_subdomains', false) ? '1' : '0';
        $hstsIncludeSubdomains = ($map['security_hsts_include_subdomains'] ?? $subdomainsDefault) === '1';

        return [
            'csp' => $customCsp,
            'csp_mode' => $cspMode,
            'csp_report_uri' => $reportUri,
            'x_frame_options' => $frame,
            'hsts_enabled' => $hstsEnabled,
            'hsts_max_age' => $hstsMaxAge,
            'hsts_include_subdomains' => $hstsIncludeSubdomains,
        ];
    }

    /**
     * Validates Host header syntax and optional security.allowed_hosts allowlist.
     */
    public function isHostAllowed(Request $request): bool
    {
        if (!$request->isValidHostSyntax()) {
            return false;
        }

        /** @var list<mixed> $rawAllowlist */
        $rawAllowlist = $this->config->array('security.allowed_hosts', []);
        $allowlist = array_values(array_filter(
            array_map(static fn(mixed $v): string => is_string($v) ? strtolower(trim($v)) : '', $rawAllowlist),
            static fn(string $v): bool => $v !== '',
        ));

        if ($allowlist === []) {
            return true;
        }

        $hostWithPort = strtolower(trim($request->host));
        $hostOnly = $request->hostWithoutPort();

        foreach ($allowlist as $pattern) {
            if (str_contains($pattern, ':')) {
                if ($hostWithPort === $pattern) {
                    return true;
                }
                continue;
            }

            if ($hostOnly === $pattern) {
                return true;
            }

            if (str_starts_with($pattern, '*.')) {
                $suffix = substr($pattern, 1); // ".example.com"
                if (str_ends_with($hostOnly, $suffix) && strlen($hostOnly) > strlen($suffix)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function isAdminOrInstallerPath(string $path): bool
    {
        $norm = '/' . ltrim($path, '/');
        $adminBase = $this->config->adminPath;

        if (
            $norm === '/install.php'
            || str_starts_with($norm, '/install.php/')
            || $norm === '/public/install.php'
            || str_starts_with($norm, '/public/install.php/')
        ) {
            return true;
        }

        return $adminBase !== '/'
            && ($norm === $adminBase || str_starts_with($norm, $adminBase . '/'));
    }

    /**
     * Enforces HTTPS for Admin / Installer routes in production unless both Host AND client IP
     * are genuine loopback addresses or force_https_admin is explicitly disabled.
     */
    public function requiresHttpsForAdmin(Request $request): bool
    {
        if ($request->isSecure || !$this->isAdminOrInstallerPath($request->path)) {
            return false;
        }

        $explicit = $this->config->get('security.force_https_admin');
        if ($explicit !== null) {
            return $this->config->bool('security.force_https_admin', false);
        }

        if ($this->config->environment !== 'production') {
            return false;
        }

        $remoteAddr = (string) ($request->server['REMOTE_ADDR'] ?? '');
        $isGenuineLoopback = self::isLoopbackHost($request->hostWithoutPort())
            && self::isLoopbackIp($request->ip)
            && ($remoteAddr === '' || self::isLoopbackIp($remoteAddr));

        return !$isGenuineLoopback;
    }

    /**
     * Applies authoritative security headers uniformly to EVERY response (dynamic, cached, or error).
     */
    public function apply(Response $response, Request $request): Response
    {
        $settings = $this->resolveSettings();
        $isAdminContext = $this->isAdminOrInstallerPath($request->path);

        $response = $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', $settings['x_frame_options'])
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->withHeader('Cross-Origin-Opener-Policy', $isAdminContext ? 'same-origin' : 'same-origin-allow-popups');

        if ($settings['csp_mode'] !== self::CSP_MODE_OFF) {
            $cspPolicy = $this->buildCspHeader($request, $settings, $isAdminContext);
            $headerName = $settings['csp_mode'] === self::CSP_MODE_REPORT_ONLY
                ? 'Content-Security-Policy-Report-Only'
                : 'Content-Security-Policy';
            $otherHeaderName = $settings['csp_mode'] === self::CSP_MODE_REPORT_ONLY
                ? 'Content-Security-Policy'
                : 'Content-Security-Policy-Report-Only';

            $response = $response
                ->withoutHeader($otherHeaderName)
                ->withHeader($headerName, $cspPolicy);
        } else {
            $response = $response
                ->withoutHeader('Content-Security-Policy')
                ->withoutHeader('Content-Security-Policy-Report-Only');
        }

        if ($settings['hsts_enabled'] && $request->isSecure) {
            $hstsValue = 'max-age=' . $settings['hsts_max_age'];
            if ($settings['hsts_include_subdomains']) {
                $hstsValue .= '; includeSubDomains';
            }
            $response = $response->withHeader('Strict-Transport-Security', $hstsValue);
        } else {
            $response = $response->withoutHeader('Strict-Transport-Security');
        }

        return $response;
    }

    /**
     * Builds strict context-specific CSP directives using nonces for Admin/Installer
     * and deterministic SHA-256 script hashes for cacheable Public routes.
     *
     * @param array{
     *     csp: string,
     *     csp_mode: string,
     *     csp_report_uri: string,
     *     x_frame_options: string,
     *     hsts_enabled: bool,
     *     hsts_max_age: int,
     *     hsts_include_subdomains: bool
     * } $settings
     */
    public function buildCspHeader(Request $request, array $settings, bool $isAdminContext): string
    {
        if ($settings['csp'] !== '') {
            $custom = str_replace('{nonce}', $request->cspNonce, $settings['csp']);
            if ($settings['csp_report_uri'] !== '' && !str_contains(strtolower($custom), 'report-uri')) {
                $custom .= '; report-uri ' . $settings['csp_report_uri'];
            }

            return $custom;
        }

        $frameAncestors = $settings['x_frame_options'] === 'DENY' ? "'none'" : "'self'";

        if ($isAdminContext) {
            $directives = [
                "default-src 'self'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors {$frameAncestors}",
                "object-src 'none'",
                "script-src 'self' 'nonce-{$request->cspNonce}'",
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: https:",
                "font-src 'self' data:",
                "connect-src 'self'",
            ];
        } else {
            $scriptSrc = [
                "'self'",
                "'" . AnalyticsEngine::scriptHash() . "'",
                "'" . ThemeManager::themeInitScriptHash() . "'",
            ];

            if ($this->speculation !== null && $this->speculation->isEnabled) {
                $scriptSrc[] = "'inline-speculation-rules'";
                $specHash = $this->speculation->scriptHash();
                if ($specHash !== null) {
                    $scriptSrc[] = $specHash;
                }
            }

            $frameSources = [
                "'self'",
                'https://www.youtube.com',
                'https://www.youtube-nocookie.com',
                'https://player.vimeo.com',
                'https://codepen.io',
            ];
            if ($this->hasTurnstileConfigured()) {
                $scriptSrc[] = 'https://challenges.cloudflare.com';
                $frameSources[] = 'https://challenges.cloudflare.com';
            }

            // Modules (e.g. ads) whose admin-entered HTML loads third-party scripts add their
            // sources here; anything that is not a plain https origin or a hash is dropped.
            $connectSources = ["'self'"];
            $extra = Event::apply('security.csp_sources', [], $request);
            if (is_array($extra)) {
                $scriptSrc = self::mergeSources($scriptSrc, $extra['script-src'] ?? []);
                $frameSources = self::mergeSources($frameSources, $extra['frame-src'] ?? []);
                $connectSources = self::mergeSources($connectSources, $extra['connect-src'] ?? []);
            }

            $frameSrc = 'frame-src ' . implode(' ', $frameSources);

            $directives = [
                "default-src 'self'",
                "base-uri 'self'",
                "form-action 'self'",
                "frame-ancestors {$frameAncestors}",
                "object-src 'none'",
                'script-src ' . implode(' ', $scriptSrc),
                "style-src 'self' 'unsafe-inline'",
                "img-src 'self' data: https:",
                "font-src 'self' data:",
                'connect-src ' . implode(' ', $connectSources),
                $frameSrc,
            ];
        }

        if ($settings['csp_report_uri'] !== '') {
            $directives[] = 'report-uri ' . $settings['csp_report_uri'];
        }

        return implode('; ', $directives);
    }

    public static function isLoopbackHost(string $host): bool
    {
        $clean = strtolower(trim($host, "[] \t\r\n"));

        return in_array($clean, ['localhost', '127.0.0.1', '::1'], true);
    }

    public static function isLoopbackIp(string $ip): bool
    {
        $clean = strtolower(trim($ip, "[] \t\r\n"));
        if ($clean === '::1' || $clean === '0:0:0:0:0:0:0:1') {
            return true;
        }

        return str_starts_with($clean, '127.') && filter_var($clean, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    private function hasTurnstileConfigured(): bool
    {
        if ($this->db === null || !$this->config->loadedFromFile) {
            return false;
        }

        try {
            $siteKey = $this->db->table('settings')
                ->where('setting_key', 'turnstile_site_key')
                ->value('setting_value');

            return is_string($siteKey) && trim($siteKey) !== '';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param list<string> $base
     * @return list<string>
     */
    private static function mergeSources(array $base, mixed $extra): array
    {
        if (!is_array($extra)) {
            return $base;
        }
        foreach ($extra as $source) {
            if (is_string($source) && self::isSafeCspSource($source) && !in_array($source, $base, true)) {
                $base[] = $source;
            }
        }

        return $base;
    }

    /**
     * Accepts `https://host[:port]`, `https://*.host` and `'sha256-…'` only, so a module can
     * never inject `'unsafe-inline'`, a bare `*` or a directive separator into the header.
     */
    public static function isSafeCspSource(string $source): bool
    {
        if (preg_match('~^https://(\*\.)?[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+(?::\d{1,5})?$~D', $source) === 1) {
            return true;
        }

        return preg_match('~^\'sha(256|384|512)-[A-Za-z0-9+/]+={0,2}\'$~D', $source) === 1;
    }

    private static function sanitizeHeaderValue(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }
}
