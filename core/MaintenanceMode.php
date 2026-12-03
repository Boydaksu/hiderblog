<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\HttpStatus;
use Core\Http\Cookie;
use Core\Security\SecretVault;
use Throwable;

/**
 * SEO-Friendly Maintenance Mode Engine (`v3.0 Faz 9.3`).
 *
 * Features:
 *  - Returns HTTP `503 Service Unavailable` + `Retry-After` + `X-Robots-Tag: noindex, nofollow`
 *    and strict `no-store` Cache/LiteSpeed headers to visitors and search engines.
 *  - Never blocks Secret Admin URL, assets, `/_hb/cron`, or `install.php`.
 *  - Secret Preview Links (`?_hb_preview=<token>`) with configurable TTL and optional single-use
 *    redemption (mints an HttpOnly HMAC-signed preview cookie and strips the token from URL).
 *  - Instant preview revocation via `maintenance_preview_epoch` rotation.
 */
final class MaintenanceMode
{
    public const string PREVIEW_QUERY_PARAM = '_hb_preview';

    public const string PREVIEW_COOKIE_NAME = 'hb_maintenance_preview';

    private const string ENCRYPTION_PREFIX = 'enc:gcm:';

    private const array DEFAULT_SETTINGS = [
        'maintenance_enabled' => '0',
        'maintenance_title' => 'Planlı Bakım Çalışması',
        'maintenance_message' => 'Sitemizi daha hızlı ve güvenli bir deneyim için güncelliyoruz. Kısa süre içinde tekrar yayındayız.',
        'maintenance_retry_after' => '3600',
        'maintenance_allow_admins' => '1',
        'maintenance_preview_token' => '',
        'maintenance_preview_expires_at' => '0',
        'maintenance_preview_single_use' => '0',
        'maintenance_preview_consumed_at' => '0',
        'maintenance_preview_epoch' => '1',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    public bool $isEnabled {
        get => $this->setting('maintenance_enabled', '0') === '1';
    }

    public string $title {
        get {
            $t = trim($this->setting('maintenance_title', self::DEFAULT_SETTINGS['maintenance_title']));

            return $t !== '' ? $t : self::DEFAULT_SETTINGS['maintenance_title'];
        }
    }

    public string $message {
        get {
            $m = trim($this->setting('maintenance_message', self::DEFAULT_SETTINGS['maintenance_message']));

            return $m !== '' ? $m : self::DEFAULT_SETTINGS['maintenance_message'];
        }
    }

    public int $retryAfterSeconds {
        get => max(60, min(604800, (int) $this->setting('maintenance_retry_after', '3600')));
    }

    public bool $allowLoggedInAdmins {
        get => $this->setting('maintenance_allow_admins', '1') === '1';
    }

    private readonly SecretVault $vault;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly Cache $cache,
        private readonly ?Auth $auth = null,
        ?SecretVault $vault = null,
        private readonly ?Session $session = null,
        private readonly ?ThemeManager $themes = null,
    ) {
        $this->vault = $vault ?? new SecretVault($this->config);
    }

    /**
     * Global App middleware enforcing 503 Maintenance Mode before static page cache.
     *
     * @return callable(Request, callable(Request): Response): Response
     */
    public function middleware(): callable
    {
        return function (Request $request, callable $next): Response {
            $previewParam = trim((string) ($request->queryParam(self::PREVIEW_QUERY_PARAM) ?? ''));
            if ($previewParam !== '') {
                $redemption = $this->redeemPreviewToken($previewParam, $request);
                if ($redemption !== null) {
                    return $redemption;
                }
            }

            if (!$this->isEnabled || $this->isExemptPath($request->path)) {
                return $next($request);
            }

            if ($this->hasValidPreviewCookie($request) || $this->isAuthenticatedAdmin($request)) {
                $response = $next($request);

                return $response
                    ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                    ->withNoCache();
            }

            return $this->renderMaintenanceResponse($request);
        };
    }

    /**
     * Enables or disables Maintenance Mode and clears static page cache so 503 / 200 transitions are immediate.
     */
    public function setEnabled(bool $enabled): void
    {
        $this->upsertSetting('maintenance_enabled', $enabled ? '1' : '0');
        $this->settingsCache = null;
        $this->cache->purgeAll();

        Event::dispatch('maintenance.toggled', $enabled);
    }

    /**
     * Saves Maintenance Mode display & behavior settings.
     *
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $wasEnabled = $this->isEnabled;
        $enabled = !empty($input['maintenance_enabled']) && (string) $input['maintenance_enabled'] !== '0';
        $title = mb_substr(trim((string) ($input['maintenance_title'] ?? self::DEFAULT_SETTINGS['maintenance_title'])), 0, 160);
        if ($title === '') {
            $title = self::DEFAULT_SETTINGS['maintenance_title'];
        }

        $message = mb_substr(trim((string) ($input['maintenance_message'] ?? self::DEFAULT_SETTINGS['maintenance_message'])), 0, 1000);
        if ($message === '') {
            $message = self::DEFAULT_SETTINGS['maintenance_message'];
        }

        $retryAfter = max(60, min(604800, (int) ($input['maintenance_retry_after'] ?? 3600)));
        $allowAdmins = !empty($input['maintenance_allow_admins']) && (string) $input['maintenance_allow_admins'] !== '0' ? '1' : '0';

        $pairs = [
            'maintenance_enabled' => $enabled ? '1' : '0',
            'maintenance_title' => $title,
            'maintenance_message' => $message,
            'maintenance_retry_after' => (string) $retryAfter,
            'maintenance_allow_admins' => $allowAdmins,
        ];

        foreach ($pairs as $k => $v) {
            $this->upsertSetting($k, $v);
        }

        $this->settingsCache = null;

        if ($wasEnabled !== $enabled || $enabled) {
            $this->cache->purgeAll();
        }
    }

    /**
     * Generates a new secret preview link token (timed and optionally single-use).
     *
     * @return array{token: string, url: string, expires_at: int, single_use: bool}
     */
    public function createPreviewLink(int $ttlSeconds = 3600, bool $singleUse = false, ?int $nowTs = null): array
    {
        $ts = $nowTs ?? time();
        $ttl = max(60, min(604800, $ttlSeconds));
        $expiresAt = $ts + $ttl;
        $token = bin2hex(random_bytes(24));

        $pairs = [
            'maintenance_preview_token' => $this->encryptSecret($token),
            'maintenance_preview_expires_at' => (string) $expiresAt,
            'maintenance_preview_single_use' => $singleUse ? '1' : '0',
            'maintenance_preview_consumed_at' => '0',
        ];

        foreach ($pairs as $k => $v) {
            $this->upsertSetting($k, $v);
        }

        $this->settingsCache = null;

        return [
            'token' => $token,
            'url' => $this->buildPreviewUrl($token),
            'expires_at' => $expiresAt,
            'single_use' => $singleUse,
        ];
    }

    /**
     * Revokes active preview link token AND bumps epoch so previously minted preview cookies immediately stop working.
     */
    public function revokePreviewLinks(): int
    {
        $nextEpoch = max(1, (int) $this->setting('maintenance_preview_epoch', '1')) + 1;

        $pairs = [
            'maintenance_preview_token' => '',
            'maintenance_preview_expires_at' => '0',
            'maintenance_preview_consumed_at' => '0',
            'maintenance_preview_epoch' => (string) $nextEpoch,
        ];

        foreach ($pairs as $k => $v) {
            $this->upsertSetting($k, $v);
        }

        $this->settingsCache = null;

        return $nextEpoch;
    }

    /**
     * Returns full Maintenance Mode & Secret Preview Link status for Admin UI / JSON API.
     *
     * @return array<string, mixed>
     */
    public function status(?int $nowTs = null): array
    {
        $ts = $nowTs ?? time();
        $token = $this->decryptSecret(trim($this->setting('maintenance_preview_token', '')));
        $expiresAt = (int) $this->setting('maintenance_preview_expires_at', '0');
        $singleUse = $this->setting('maintenance_preview_single_use', '0') === '1';
        $consumedAt = (int) $this->setting('maintenance_preview_consumed_at', '0');

        $tokenActive = $token !== '' && $expiresAt > $ts && (!$singleUse || $consumedAt === 0);
        $previewState = match (true) {
            $token === '' && $consumedAt > 0 => 'consumed',
            $token === '' => 'none',
            $singleUse && $consumedAt > 0 => 'consumed',
            $expiresAt <= $ts => 'expired',
            default => 'active',
        };

        return [
            'enabled' => $this->isEnabled,
            'title' => $this->title,
            'message' => $this->message,
            'retry_after' => $this->retryAfterSeconds,
            'allow_admins' => $this->allowLoggedInAdmins,
            'preview_state' => $previewState,
            'preview_active' => $tokenActive,
            'preview_url' => $tokenActive ? $this->buildPreviewUrl($token) : '',
            'preview_expires_at' => $expiresAt,
            'preview_single_use' => $singleUse,
            'preview_consumed_at' => $consumedAt,
            'preview_epoch' => (int) $this->setting('maintenance_preview_epoch', '1'),
        ];
    }

    /**
     * Verifies a submitted secret preview URL token, consumes it if single-use,
     * and returns a redirect Response setting the signed HttpOnly preview cookie.
     */
    public function redeemPreviewToken(string $candidateToken, Request $request, ?int $nowTs = null): ?Response
    {
        $ts = $nowTs ?? time();
        $storedToken = $this->decryptSecret(trim($this->setting('maintenance_preview_token', '')));
        $expiresAt = (int) $this->setting('maintenance_preview_expires_at', '0');
        $singleUse = $this->setting('maintenance_preview_single_use', '0') === '1';
        $consumedAt = (int) $this->setting('maintenance_preview_consumed_at', '0');

        if (
            $storedToken === ''
            || $expiresAt <= $ts
            || ($singleUse && $consumedAt > 0)
            || !hash_equals($storedToken, $candidateToken)
        ) {
            return null;
        }

        if ($singleUse) {
            $this->upsertSetting('maintenance_preview_token', '');
            $this->upsertSetting('maintenance_preview_consumed_at', (string) $ts);
            $this->settingsCache = null;
        }

        $cookieExpires = $singleUse ? min($expiresAt, $ts + 3600) : $expiresAt;
        $epoch = max(1, (int) $this->setting('maintenance_preview_epoch', '1'));
        $cookieVal = $this->signPreviewCookie($cookieExpires, $epoch);

        $cookie = new Cookie(
            name: self::PREVIEW_COOKIE_NAME,
            value: $cookieVal,
            expires: $cookieExpires,
            path: '/',
            secure: $request->isSecure,
            httpOnly: true,
            sameSite: 'Lax',
        );

        $cleanRedirect = $this->stripPreviewQueryParam($request);

        return Response::redirect($cleanRedirect, HttpStatus::SEE_OTHER)
            ->withCookie($cookie)
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withNoCache();
    }

    public function hasValidPreviewCookie(Request $request, ?int $nowTs = null): bool
    {
        $raw = $request->cookie(self::PREVIEW_COOKIE_NAME);
        if (!is_string($raw) || $raw === '') {
            return false;
        }

        $parts = explode('.', $raw);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
            return false;
        }

        $expiresAt = (int) $parts[0];
        $cookieEpoch = (int) $parts[1];
        $sig = $parts[2];

        $ts = $nowTs ?? time();
        $activeEpoch = max(1, (int) $this->setting('maintenance_preview_epoch', '1'));

        if ($expiresAt <= $ts || $cookieEpoch !== $activeEpoch) {
            return false;
        }

        $expectedSig = hash_hmac('sha256', $expiresAt . '.' . $cookieEpoch, $this->signingKey());

        return hash_equals($expectedSig, $sig);
    }

    /**
     * Renders the SEO-safe `503 Service Unavailable` HTML or JSON response.
     */
    public function renderMaintenanceResponse(Request $request): Response
    {
        $retryAfter = $this->retryAfterSeconds;

        if ($request->wantsJson || str_starts_with($request->path, '/api/')) {
            return Response::json([
                'error' => true,
                'status' => HttpStatus::SERVICE_UNAVAILABLE->value,
                'maintenance' => true,
                'title' => $this->title,
                'message' => $this->message,
                'retry_after' => $retryAfter,
            ], HttpStatus::SERVICE_UNAVAILABLE)
                ->withHeader('Retry-After', (string) $retryAfter)
                ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                ->withNoCache();
        }

        $minutes = max(1, (int) ceil($retryAfter / 60));
        $etaLabel = $minutes >= 60
            ? sprintf('Tahmini süre: ~%d saat', (int) ceil($minutes / 60))
            : sprintf('Tahmini süre: ~%d dakika', $minutes);

        if ($this->themes !== null && $this->themes->resolveFile('templates/maintenance.php') !== null) {
            try {
                $rendered = $this->themes->render('templates/maintenance.php', [
                    'lang' => $this->config->defaultLocale,
                    'siteName' => $this->config->appName,
                    'title' => $this->title,
                    'message' => $this->message,
                    'retryAfter' => $retryAfter,
                    'etaLabel' => $etaLabel,
                ], layout: null);

                return Response::html($rendered, HttpStatus::SERVICE_UNAVAILABLE)
                    ->withHeader('Retry-After', (string) $retryAfter)
                    ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                    ->withNoCache();
            } catch (Throwable) {
                // Fall back to built-in minimal HTML.
            }
        }

        $e = static fn(string $v): string => Response::escape($v);

        $siteName = $e($this->config->appName);
        $title = $e($this->title);
        $message = $e($this->message);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>{$title} &mdash; {$siteName}</title>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--card:#ffffff;--fg:#0f172a;--muted:#475569;--border:#e2e8f0;--accent:#2563eb;--soft:rgba(37,99,235,.12)}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--card:#111827;--fg:#f1f5f9;--muted:#94a3b8;--border:#1e293b;--accent:#3b82f6;--soft:rgba(59,130,246,.16)}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.5rem;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;line-height:1.6}
main{max-width:34rem;width:100%;background:var(--card);border:1px solid var(--border);border-radius:16px;padding:2.25rem 2rem;text-align:center;box-shadow:0 16px 40px -20px rgba(15,23,42,.2)}
.pill{display:inline-block;padding:.25rem .75rem;border-radius:999px;background:var(--soft);color:var(--accent);font-size:.8rem;font-weight:700;letter-spacing:.03em;margin-bottom:.9rem}
h1{margin:0 0 .75rem;font-size:1.55rem;letter-spacing:-.02em}
p{margin:0 0 1.25rem;color:var(--muted)}
.meta{font-size:.84rem;color:var(--muted);padding-top:1rem;border-top:1px solid var(--border);display:flex;justify-content:center;gap:1rem;flex-wrap:wrap}
</style>
</head>
<body>
<main>
<span class="pill">503 &bull; BAKIM MODU</span>
<h1>{$title}</h1>
<p>{$message}</p>
<div class="meta">
<span>{$siteName}</span>
<span>&bull;</span>
<span>{$e($etaLabel)}</span>
</div>
</main>
</body>
</html>
HTML;

        return Response::html($html, HttpStatus::SERVICE_UNAVAILABLE)
            ->withHeader('Retry-After', (string) $retryAfter)
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withNoCache();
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

    private function isExemptPath(string $path): bool
    {
        $adminBase = $this->config->adminPath;

        return $path === $adminBase
            || str_starts_with($path, $adminBase . '/')
            || $path === '/install.php'
            || $path === '/_hb/cron'
            || str_starts_with($path, '/assets/')
            || str_starts_with($path, '/theme-assets/');
    }

    private function isAuthenticatedAdmin(Request $request): bool
    {
        if (!$this->allowLoggedInAdmins || $this->auth === null) {
            return false;
        }

        $sessionCookie = $this->config->string('session.name', 'hb_session');
        if ($request->cookie($sessionCookie) === null) {
            return false;
        }

        try {
            $this->session?->start($request);
            $this->auth->resetCache();

            return $this->auth->check();
        } catch (Throwable) {
            return false;
        }
    }

    private function buildPreviewUrl(string $token): string
    {
        $siteUrl = $this->resolvedSiteUrl();

        return ($siteUrl !== '' ? $siteUrl : '') . '/?' . self::PREVIEW_QUERY_PARAM . '=' . rawurlencode($token);
    }

    private function resolvedSiteUrl(): string
    {
        try {
            $val = $this->db->table('settings')
                ->where('setting_key', 'site_url')
                ->value('setting_value');
            if (is_string($val) && trim($val) !== '') {
                return rtrim(trim($val), '/');
            }
        } catch (Throwable) {
            // Fall back to Config::baseUrl.
        }

        return $this->config->baseUrl;
    }

    private function stripPreviewQueryParam(Request $request): string
    {
        $params = $request->query;
        unset($params[self::PREVIEW_QUERY_PARAM]);

        $qs = $params !== [] ? '?' . http_build_query($params) : '';

        return Request::sanitizeLocalPath($request->path . $qs);
    }

    private function signPreviewCookie(int $expiresAt, int $epoch): string
    {
        $payload = $expiresAt . '.' . $epoch;

        return $payload . '.' . hash_hmac('sha256', $payload, $this->signingKey());
    }

    private function signingKey(): string
    {
        return $this->vault->deriveKey('maintenance_preview');
    }

    private function encryptSecret(string $plaintext): string
    {
        return $this->vault->encrypt($plaintext, 'maintenance_preview_token');
    }

    private function decryptSecret(string $stored): string
    {
        return $this->vault->decrypt($stored, 'maintenance_preview_token', function (string $legacy): string {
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
            $key = hash('sha256', $appKey . '|maintenance_preview', true);
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return is_string($plain) ? $plain : '';
        });
    }

    private function upsertSetting(string $key, string $value): void
    {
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
                ->where('setting_key', 'LIKE', 'maintenance_%')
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
