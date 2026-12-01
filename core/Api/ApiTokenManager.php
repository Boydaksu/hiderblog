<?php

declare(strict_types=1);

namespace Core\Api;

use Core\Config;
use Core\Database;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security;
use InvalidArgumentException;
use Throwable;

/**
 * Bearer Token Manager & Middleware for Headless REST API v1 (`/api/v1/`):
 *  - Tokens are prefixed (`hb_live_...`), shown ONCE upon creation, and stored strictly as SHA-256 hashes
 *  - Supports granular scopes (`read`, `write`, `admin`), expiration, revocation, CORS, and rate limiting
 */
final class ApiTokenManager
{
    private const string TOKENS_SETTING_KEY = 'api_tokens_json';

    private const array DEFAULT_SETTINGS = [
        'api_enabled' => '1',
        'api_public_read' => '0',
        'api_cors_origins' => '',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    /** @var array<string, mixed>|null Current authenticated token record for the active request */
    private ?array $currentToken = null;

    public bool $isEnabled {
        get => $this->setting('api_enabled', '1') === '1';
    }

    public bool $isPublicReadEnabled {
        get => $this->setting('api_public_read', '0') === '1';
    }

    public string $corsOrigins {
        get => trim($this->setting('api_cors_origins', ''));
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly ?Security $security = null,
    ) {}

    // ========================================================================
    // 1. Token Lifecycle (Create, List, Revoke, Delete, Authenticate)
    // ========================================================================

    /**
     * Generates a cryptographically strong `hb_live_...` Bearer Token, stores only its SHA-256 hash,
     * and returns both the one-time raw token and safe metadata.
     *
     * @return array{token: string, record: array<string, mixed>}
     */
    public function createToken(string $name, ApiScope $scope, int $userId, ?int $expiresInDays = null): array
    {
        $cleanName = trim($name);
        if ($cleanName === '' || mb_strlen($cleanName) > 80) {
            throw new InvalidArgumentException('Token adı 1 ile 80 karakter arasında olmalıdır.');
        }

        $rawToken = 'hb_live_' . bin2hex(random_bytes(24));
        $id = bin2hex(random_bytes(6));
        $now = gmdate('Y-m-d H:i:s');
        $expiresAt = ($expiresInDays !== null && $expiresInDays > 0)
            ? gmdate('Y-m-d H:i:s', time() + (min(3650, $expiresInDays) * 86400))
            : null;

        $record = [
            'id' => $id,
            'name' => $cleanName,
            'prefix' => substr($rawToken, 0, 14),
            'hash' => hash('sha256', $rawToken),
            'scope' => $scope->value,
            'user_id' => max(1, $userId),
            'is_active' => true,
            'created_at' => $now,
            'last_used_at' => null,
            'expires_at' => $expiresAt,
        ];

        $tokens = $this->loadRawTokens();
        array_unshift($tokens, $record);
        $this->saveRawTokens($tokens);

        return [
            'token' => $rawToken,
            'record' => self::sanitizeTokenRecord($record),
        ];
    }

    /**
     * Lists all API tokens without exposing stored SHA-256 hashes.
     *
     * @return list<array<string, mixed>>
     */
    public function listTokens(): array
    {
        return array_map(
            static fn(array $row): array => self::sanitizeTokenRecord($row),
            $this->loadRawTokens(),
        );
    }

    public function revokeToken(string $id): bool
    {
        $tokens = $this->loadRawTokens();
        $changed = false;
        foreach ($tokens as $idx => $tok) {
            if (($tok['id'] ?? '') === $id) {
                $tokens[$idx]['is_active'] = false;
                $changed = true;
                break;
            }
        }

        if ($changed) {
            $this->saveRawTokens($tokens);
        }

        return $changed;
    }

    public function deleteToken(string $id): bool
    {
        $tokens = $this->loadRawTokens();
        $filtered = array_values(array_filter(
            $tokens,
            static fn(array $tok): bool => ($tok['id'] ?? '') !== $id,
        ));

        if (count($filtered) === count($tokens)) {
            return false;
        }

        $this->saveRawTokens($filtered);

        return true;
    }

    /**
     * Authenticates an incoming Request's `Authorization: Bearer ...` token using constant-time comparison.
     *
     * @return array<string, mixed>|null
     */
    public function authenticate(Request $request): ?array
    {
        $bearer = $request->bearerToken();
        if ($bearer === null || $bearer === '') {
            return null;
        }

        $candidateHash = hash('sha256', $bearer);
        $tokens = $this->loadRawTokens();
        $nowTs = time();

        foreach ($tokens as $idx => $tok) {
            $storedHash = (string) ($tok['hash'] ?? '');
            if ($storedHash === '' || !hash_equals($storedHash, $candidateHash)) {
                continue;
            }

            if (empty($tok['is_active'])) {
                return null;
            }

            $exp = is_string($tok['expires_at'] ?? null) ? strtotime($tok['expires_at']) : false;
            if ($exp !== false && $exp <= $nowTs) {
                return null;
            }

            // Throttle last_used_at DB updates to once per 60s
            $lastUsedTs = is_string($tok['last_used_at'] ?? null) ? (strtotime($tok['last_used_at']) ?: 0) : 0;
            if (($nowTs - $lastUsedTs) >= 60) {
                $tokens[$idx]['last_used_at'] = gmdate('Y-m-d H:i:s', $nowTs);
                $this->saveRawTokens($tokens);
                $tok = $tokens[$idx];
            }

            return self::sanitizeTokenRecord($tok);
        }

        return null;
    }

    /**
     * Returns the authenticated token metadata for the active API request (or null for public reads).
     *
     * @return array<string, mixed>|null
     */
    public function currentToken(): ?array
    {
        return $this->currentToken;
    }

    public function currentScope(): ?ApiScope
    {
        if ($this->currentToken === null) {
            return null;
        }

        return ApiScope::fromString((string) ($this->currentToken['scope'] ?? 'read'));
    }

    public function currentUserId(): int
    {
        return (int) ($this->currentToken['user_id'] ?? 0);
    }

    // ========================================================================
    // 2. Route Middlewares (CORS + Bearer Scope Guard)
    // ========================================================================

    /**
     * Route middleware enforcing API availability, CORS headers, rate limiting, and Bearer Token scope.
     *
     * @return callable(Request, callable(Request): Response): Response
     */
    public function requireScopeMiddleware(ApiScope $required): callable
    {
        return function (Request $request, callable $next) use ($required): Response {
            $this->currentToken = null;

            if (!$this->isEnabled) {
                return $this->applyCors(
                    Response::json(['ok' => false, 'error' => 'Headless REST API şu anda devre dışı.'], HttpStatus::SERVICE_UNAVAILABLE)->withNoCache(),
                    $request,
                );
            }

            if ($this->security !== null) {
                $rl = $this->security->checkRateLimit('api_auth', $request->ip);
                if (!$rl['allowed']) {
                    return $this->applyCors(
                        Response::json([
                            'ok' => false,
                            'error' => 'Çok fazla geçersiz API denemesi. Lütfen bekleyin.',
                            'retry_after' => $rl['retry_after'],
                        ], HttpStatus::TOO_MANY_REQUESTS)
                            ->withHeader('Retry-After', (string) $rl['retry_after'])
                            ->withNoCache(),
                        $request,
                    );
                }
            }

            $rawBearer = $request->bearerToken();
            $token = $this->authenticate($request);

            if ($token === null) {
                if ($rawBearer === null && $required === ApiScope::READ && $this->isPublicReadEnabled) {
                    return $this->applyCors($next($request), $request);
                }

                if ($rawBearer !== null && $this->security !== null) {
                    $this->security->hitRateLimit('api_auth', $request->ip);
                }

                return $this->applyCors(
                    Response::json([
                        'ok' => false,
                        'error' => $rawBearer === null
                            ? 'Authorization: Bearer <token> başlığı gereklidir.'
                            : 'Geçersiz, iptal edilmiş veya süresi dolmuş Bearer Token.',
                    ], HttpStatus::UNAUTHORIZED)
                        ->withHeader('WWW-Authenticate', 'Bearer realm="HiderBlog API v1"')
                        ->withNoCache(),
                    $request,
                );
            }

            $grantedScope = ApiScope::fromString((string) ($token['scope'] ?? 'read'));
            if (!$grantedScope->allows($required)) {
                return $this->applyCors(
                    Response::json([
                        'ok' => false,
                        'error' => sprintf('Yetersiz yetki. Bu uç nokta "%s" yetkisi gerektirir.', $required->value),
                    ], HttpStatus::FORBIDDEN)->withNoCache(),
                    $request,
                );
            }

            $this->currentToken = $token;
            try {
                $response = $next($request);

                return $this->applyCors($response->withNoCache(), $request);
            } finally {
                $this->currentToken = null;
            }
        };
    }

    public function applyCors(Response $response, Request $request): Response
    {
        $allowed = $this->corsOrigins;
        if ($allowed === '') {
            return $response;
        }

        $origin = trim($request->header('origin') ?? '');
        $allowValue = null;

        if ($allowed === '*') {
            $allowValue = '*';
        } elseif ($origin !== '') {
            $list = array_map('trim', explode(',', $allowed));
            if (in_array($origin, $list, true)) {
                $allowValue = $origin;
            }
        }

        if ($allowValue === null) {
            return $response;
        }

        $res = $response
            ->withHeader('Access-Control-Allow-Origin', $allowValue)
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE, OPTIONS')
            ->withHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Accept')
            ->withHeader('Access-Control-Max-Age', '86400');

        if ($allowValue !== '*') {
            $res = $res->withHeader('Vary', 'Origin');
        }

        return $res;
    }

    // ========================================================================
    // 3. Settings (`settings` table)
    // ========================================================================

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @return array{api_enabled: bool, api_public_read: bool, api_cors_origins: string}
     */
    public function settingsSummary(): array
    {
        return [
            'api_enabled' => $this->isEnabled,
            'api_public_read' => $this->isPublicReadEnabled,
            'api_cors_origins' => $this->corsOrigins,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $pairs = [
            'api_enabled' => !empty($input['api_enabled']) && (string) $input['api_enabled'] !== '0' ? '1' : '0',
            'api_public_read' => !empty($input['api_public_read']) && (string) $input['api_public_read'] !== '0' ? '1' : '0',
            'api_cors_origins' => mb_substr(trim((string) ($input['api_cors_origins'] ?? '')), 0, 500),
        ];

        foreach ($pairs as $key => $value) {
            $this->db->table('settings')->upsert(
                [
                    'setting_key' => $key,
                    'setting_value' => $value,
                    'autoload' => 0,
                ],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }

        $this->settingsCache = null;
    }

    // ========================================================================
    // Internal Storage Helpers
    // ========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    private function loadRawTokens(): array
    {
        $raw = $this->db->table('settings')
            ->where('setting_key', self::TOKENS_SETTING_KEY)
            ->value('setting_value');

        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }

    /**
     * @param list<array<string, mixed>> $tokens
     */
    private function saveRawTokens(array $tokens): void
    {
        $encoded = json_encode($tokens, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        $this->db->table('settings')->upsert(
            [
                'setting_key' => self::TOKENS_SETTING_KEY,
                'setting_value' => $encoded,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function sanitizeTokenRecord(array $record): array
    {
        unset($record['hash']);

        return $record;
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
                ->where('setting_key', 'LIKE', 'api_%')
                ->where('setting_key', '!=', self::TOKENS_SETTING_KEY)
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
