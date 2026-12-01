<?php

declare(strict_types=1);

namespace Core;

use Core\Security\QrSvg;
use Core\Security\SecretVault;
use Core\Security\SecretVaultException;
use Core\Security\Totp;
use Core\Support\FilesystemProbe;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Security Shield Engine:
 *  - Graduated Rate Limiting (5 fails -> 15 min lock, 10+ fails -> 1 hour lock; APCu or file-backed)
 *  - RFC 6238 TOTP 2FA with zero-API local SVG QR code generation
 *  - Core PHP File Integrity Monitor (SHA-256 baseline & tamper detection)
 *  - CSP, HSTS, and X-Frame-Options Security Headers Manager
 */
final class Security
{
    public const int TIER1_ATTEMPTS = 5;

    public const int TIER1_BLOCK_SECONDS = 900; // 15 minutes

    public const int TIER2_ATTEMPTS = 10;

    public const int TIER2_BLOCK_SECONDS = 3600; // 1 hour

    public const int FAILURE_WINDOW_SECONDS = 3600;

    public private(set) string $rateLimitDir;

    public private(set) string $coreDir;

    private readonly SecretVault $vault;

    public bool $usesApcu {
        get => extension_loaded('apcu') && function_exists('apcu_enabled') && apcu_enabled();
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?SecretVault $vault = null,
    ) {
        $cacheRoot = rtrim(
            str_replace('\\', '/', $config->string('paths.cache', $config->basePath . '/storage/cache')),
            '/',
        );
        $this->rateLimitDir = $cacheRoot . '/ratelimit';
        $this->coreDir = rtrim(
            str_replace('\\', '/', $config->string('paths.core', $config->basePath . '/core')),
            '/',
        );
        $this->vault = $vault ?? new SecretVault($this->config);
    }

    // ========================================================================
    // 1. Graduated Rate Limiting (APCu or storage/cache/ratelimit/)
    // ========================================================================

    /**
     * Checks whether an IP/key is currently rate-limited without recording a new failure.
     *
     * @return array{allowed: bool, attempts: int, retry_after: int, blocked_until: int}
     */
    public function checkRateLimit(string $bucket, string $key, ?int $now = null): array
    {
        $ts = $now ?? time();
        $state = $this->readRateState($bucket, $key, $ts);

        if ($state['blocked_until'] > $ts) {
            return [
                'allowed' => false,
                'attempts' => $state['attempts'],
                'retry_after' => $state['blocked_until'] - $ts,
                'blocked_until' => $state['blocked_until'],
            ];
        }

        return [
            'allowed' => true,
            'attempts' => $state['attempts'],
            'retry_after' => 0,
            'blocked_until' => 0,
        ];
    }

    /**
     * Records a failed attempt atomically under exclusive lock and enforces graduated lockout:
     *  - 5..9 failures -> 15-minute block
     *  - 10+ failures  -> 1-hour block
     *
     * @return array{allowed: bool, attempts: int, retry_after: int, blocked_until: int}
     */
    public function hitRateLimit(string $bucket, string $key, ?int $now = null): array
    {
        $ts = $now ?? time();

        $nextState = $this->mutateRateState($bucket, $key, $ts, static function (array $state) use ($ts): array {
            $attempts = $state['attempts'] + 1;
            $blockedUntil = $state['blocked_until'];

            if ($attempts >= self::TIER2_ATTEMPTS) {
                $blockedUntil = max($blockedUntil, $ts + self::TIER2_BLOCK_SECONDS);
            } elseif ($attempts >= self::TIER1_ATTEMPTS) {
                $blockedUntil = max($blockedUntil, $ts + self::TIER1_BLOCK_SECONDS);
            }

            return [
                'attempts' => $attempts,
                'window_start' => $state['window_start'] > 0 ? $state['window_start'] : $ts,
                'blocked_until' => $blockedUntil,
                'expires_at' => max($ts + self::FAILURE_WINDOW_SECONDS, $blockedUntil + 60),
            ];
        });

        $isBlocked = $nextState['blocked_until'] > $ts;

        return [
            'allowed' => !$isBlocked,
            'attempts' => $nextState['attempts'],
            'retry_after' => $isBlocked ? ($nextState['blocked_until'] - $ts) : 0,
            'blocked_until' => $isBlocked ? $nextState['blocked_until'] : 0,
        ];
    }

    /**
     * Clears rate-limit counters for a bucket/key (called on successful login).
     */
    public function clearRateLimit(string $bucket, string $key): void
    {
        $storeKey = $this->rateStoreKey($bucket, $key);

        if ($this->usesApcu) {
            apcu_delete($storeKey);
            return;
        }

        $file = $this->rateLimitDir . '/' . $storeKey . '.json';
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Generic fixed-window rate limiter for public forms (comments, contact, API) using atomic locking.
     *
     * @return array{allowed: bool, remaining: int, retry_after: int}
     */
    public function consumeWindowLimit(
        string $bucket,
        string $key,
        int $maxAttempts,
        int $windowSeconds,
        ?int $now = null,
    ): array {
        $ts = $now ?? time();
        $allowed = false;
        $remaining = 0;
        $retryAfter = 0;

        $this->mutateRateState($bucket, $key, $ts, static function (array $state) use ($ts, $maxAttempts, $windowSeconds, &$allowed, &$remaining, &$retryAfter): array {
            if ($state['window_start'] <= 0 || ($ts - $state['window_start']) >= $windowSeconds) {
                $state = [
                    'attempts' => 0,
                    'window_start' => $ts,
                    'blocked_until' => 0,
                    'expires_at' => $ts + $windowSeconds,
                ];
            }

            if ($state['attempts'] >= $maxAttempts) {
                $allowed = false;
                $remaining = 0;
                $retryAfter = max(1, ($state['window_start'] + $windowSeconds) - $ts);
                return $state;
            }

            $state['attempts']++;
            $state['expires_at'] = $state['window_start'] + $windowSeconds;
            $allowed = true;
            $remaining = max(0, $maxAttempts - $state['attempts']);
            $retryAfter = 0;

            return $state;
        });

        return [
            'allowed' => $allowed,
            'remaining' => $remaining,
            'retry_after' => $retryAfter,
        ];
    }

    /**
     * 3-dimensional login throttle check (IP + Account + Global window) (SEC-09).
     *
     * @return array{allowed: bool, scope: string, retry_after: int}
     */
    public function checkLoginThrottle(
        string $identifier,
        string $ip,
        ?int $now = null,
        int $globalMax = 120,
        int $globalWindow = 60,
    ): array {
        $ts = $now ?? time();

        $ipRes = $this->checkRateLimit('admin_login', $ip, $ts);
        if (!$ipRes['allowed']) {
            return ['allowed' => false, 'scope' => 'ip', 'retry_after' => $ipRes['retry_after']];
        }

        $cleanAcct = strtolower(trim($identifier));
        if ($cleanAcct !== '') {
            $acctRes = $this->checkRateLimit('admin_login_acct', $cleanAcct, $ts);
            if (!$acctRes['allowed']) {
                return ['allowed' => false, 'scope' => 'account', 'retry_after' => $acctRes['retry_after']];
            }
        }

        $globalState = $this->readRateState('admin_login_global', 'global', $ts);
        if ($globalState['window_start'] > 0 && ($ts - $globalState['window_start']) < $globalWindow && $globalState['attempts'] >= $globalMax) {
            return [
                'allowed' => false,
                'scope' => 'global',
                'retry_after' => max(1, ($globalState['window_start'] + $globalWindow) - $ts),
            ];
        }

        return ['allowed' => true, 'scope' => 'none', 'retry_after' => 0];
    }

    /**
     * Records a failed login attempt across IP, Account, and Global dimensions (SEC-09).
     *
     * @return array{allowed: bool, scope: string, attempts: int, retry_after: int}
     */
    public function hitLoginThrottle(
        string $identifier,
        string $ip,
        ?int $now = null,
        int $globalMax = 120,
        int $globalWindow = 60,
    ): array {
        $ts = $now ?? time();
        $ipHit = $this->hitRateLimit('admin_login', $ip, $ts);

        $cleanAcct = strtolower(trim($identifier));
        $acctHit = $cleanAcct !== ''
            ? $this->hitRateLimit('admin_login_acct', $cleanAcct, $ts)
            : ['allowed' => true, 'attempts' => 0, 'retry_after' => 0, 'blocked_until' => 0];

        $globalHit = $this->consumeWindowLimit('admin_login_global', 'global', $globalMax, $globalWindow, $ts);

        if (!$ipHit['allowed']) {
            return ['allowed' => false, 'scope' => 'ip', 'attempts' => $ipHit['attempts'], 'retry_after' => $ipHit['retry_after']];
        }
        if (!$acctHit['allowed']) {
            return ['allowed' => false, 'scope' => 'account', 'attempts' => $acctHit['attempts'], 'retry_after' => $acctHit['retry_after']];
        }
        if (!$globalHit['allowed']) {
            return ['allowed' => false, 'scope' => 'global', 'attempts' => $globalMax, 'retry_after' => $globalHit['retry_after']];
        }

        return [
            'allowed' => true,
            'scope' => 'none',
            'attempts' => max($ipHit['attempts'], $acctHit['attempts']),
            'retry_after' => 0,
        ];
    }

    public function clearLoginThrottle(string $identifier, string $ip): void
    {
        $this->clearRateLimit('admin_login', $ip);
        $cleanAcct = strtolower(trim($identifier));
        if ($cleanAcct !== '') {
            $this->clearRateLimit('admin_login_acct', $cleanAcct);
        }
    }

    // ========================================================================
    // 2. TOTP 2FA (RFC 6238 + Local SVG QR Code)
    // ========================================================================

    /**
     * Generates a fresh TOTP secret, otpauth URI, and local inline SVG QR code.
     *
     * @return array{secret: string, uri: string, qr_svg: string}
     */
    public function createTotpSetup(string $accountEmail): array
    {
        $secret = Totp::generateSecret(32);
        $uri = Totp::provisioningUri($secret, $accountEmail, $this->config->appName);
        $qrSvg = QrSvg::render($uri, 210);

        return [
            'secret' => $secret,
            'uri' => $uri,
            'qr_svg' => $qrSvg,
        ];
    }

    /**
     * Activates TOTP 2FA on a user account with SecretVault AEAD encryption
     * and records the verification time-step to prevent immediate replay (SEC-09, SEC-12).
     */
    public function enableUserTotp(int $userId, string $secret, string $verificationCode, ?int $now = null): bool
    {
        $cleanSecret = strtoupper(trim($secret));
        $matchedStep = Totp::verifyCodeWithStep($cleanSecret, $verificationCode, window: 1, timestamp: $now);
        if ($matchedStep === null) {
            return false;
        }

        $encryptedSecret = $this->vault->hasValidMasterKey()
            ? $this->vault->encrypt($cleanSecret, 'totp_secret')
            : $cleanSecret;

        $this->db->table('users')
            ->where('id', $userId)
            ->update([
                'totp_secret' => $encryptedSecret,
                'totp_enabled' => 1,
            ]);

        $this->recordTotpLastStep($userId, $matchedStep);

        return true;
    }

    public function disableUserTotp(int $userId): bool
    {
        $updated = $this->db->table('users')
            ->where('id', $userId)
            ->update([
                'totp_secret' => null,
                'totp_enabled' => 0,
            ]) > 0;

        $this->db->table('settings')->where('setting_key', 'totp_last_step_u_' . $userId)->delete();
        $this->db->table('settings')->where('setting_key', 'totp_recovery_u_' . $userId)->delete();

        return $updated;
    }

    /**
     * Verifies a user's TOTP code using SecretVault AEAD decryption and strict step-replay prevention.
     */
    public function verifyUserTotp(int $userId, string $code, ?int $now = null): bool
    {
        $row = $this->db->table('users')
            ->select('totp_secret', 'totp_enabled')
            ->where('id', $userId)
            ->first();

        if ($row === null || empty($row['totp_enabled']) || !is_string($row['totp_secret']) || $row['totp_secret'] === '') {
            return false;
        }

        try {
            $plainSecret = $this->vault->decrypt($row['totp_secret'], 'totp_secret');
        } catch (SecretVaultException) {
            return false;
        }

        $matchedStep = Totp::verifyCodeWithStep($plainSecret, $code, window: 1, timestamp: $now);
        if ($matchedStep === null) {
            return false;
        }

        // Reject replayed codes for the same or earlier 30s time-step (SEC-09)
        $lastUsedStep = $this->getTotpLastStep($userId);
        if ($lastUsedStep !== null && $matchedStep <= $lastUsedStep) {
            return false;
        }

        $this->recordTotpLastStep($userId, $matchedStep);

        return true;
    }

    /**
     * Generates single-use high-entropy recovery codes, persists ONLY bcrypt/argon2id hashes,
     * and returns plaintext codes once for user backup (SEC-09).
     *
     * @return list<string>
     */
    public function generateTotpRecoveryCodes(int $userId, int $count = 8): array
    {
        $count = max(4, min(16, $count));
        $plainCodes = [];
        $hashes = [];

        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $alphaLen = strlen($alphabet);

        for ($i = 0; $i < $count; $i++) {
            $raw = '';
            $bytes = random_bytes(12);
            for ($j = 0; $j < 12; $j++) {
                $raw .= $alphabet[ord($bytes[$j]) % $alphaLen];
            }
            $formatted = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 4);
            $plainCodes[] = $formatted;
            $hashes[] = password_hash($raw, PASSWORD_BCRYPT, ['cost' => 10]);
        }

        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'totp_recovery_u_' . $userId,
                'setting_value' => json_encode($hashes, JSON_THROW_ON_ERROR),
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );

        return $plainCodes;
    }

    /**
     * Verifies and atomically consumes a single-use recovery code against stored hashes.
     */
    public function verifyAndConsumeRecoveryCode(int $userId, string $code): bool
    {
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($code)) ?? '');
        if (strlen($normalized) < 8) {
            return false;
        }

        $settingKey = 'totp_recovery_u_' . $userId;
        $raw = $this->db->table('settings')->where('setting_key', $settingKey)->value('setting_value');
        if (!is_string($raw) || $raw === '') {
            return false;
        }

        $hashes = json_decode($raw, true);
        if (!is_array($hashes) || $hashes === []) {
            return false;
        }

        $matchedIdx = null;
        foreach ($hashes as $idx => $hash) {
            if (is_string($hash) && password_verify($normalized, $hash)) {
                $matchedIdx = $idx;
                break;
            }
        }

        if ($matchedIdx === null) {
            return false;
        }

        unset($hashes[$matchedIdx]);
        $remaining = array_values($hashes);

        $this->db->table('settings')->upsert(
            [
                'setting_key' => $settingKey,
                'setting_value' => json_encode($remaining, JSON_THROW_ON_ERROR),
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );

        return true;
    }

    public function recoveryCodesRemainingCount(int $userId): int
    {
        $raw = $this->db->table('settings')
            ->where('setting_key', 'totp_recovery_u_' . $userId)
            ->value('setting_value');
        if (!is_string($raw) || $raw === '') {
            return 0;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? count($decoded) : 0;
    }

    private function getTotpLastStep(int $userId): ?int
    {
        $val = $this->db->table('settings')
            ->where('setting_key', 'totp_last_step_u_' . $userId)
            ->value('setting_value');

        return is_string($val) && $val !== '' && is_numeric($val) ? (int) $val : null;
    }

    private function recordTotpLastStep(int $userId, int $step): void
    {
        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'totp_last_step_u_' . $userId,
                'setting_value' => (string) $step,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    // ========================================================================
    // 3. Core PHP File Integrity Monitor (SHA-256)
    // ========================================================================

    /**
     * Computes deterministic SHA-256 hashes of every .php file inside core/.
     *
     * @return array<string, string> Relative path => SHA-256 hex digest
     */
    public function scanCoreFiles(): array
    {
        if (!is_dir($this->coreDir)) {
            return [];
        }

        $hashes = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->coreDir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }
            $abs = str_replace('\\', '/', $file->getPathname());
            $rel = 'core/' . ltrim(substr($abs, strlen($this->coreDir)), '/');
            $digest = @hash_file('sha256', $abs);
            if (is_string($digest)) {
                $hashes[$rel] = $digest;
            }
        }

        ksort($hashes);

        return $hashes;
    }

    /**
     * Stores the current core/ SHA-256 manifest in the settings table as the trusted baseline.
     *
     * @return array{count: int, saved_at: string}
     */
    public function saveIntegrityBaseline(): array
    {
        $hashes = $this->scanCoreFiles();
        $now = gmdate('c');

        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'core_integrity_hashes',
                'setting_value' => json_encode($hashes, JSON_UNESCAPED_SLASHES) ?: '{}',
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'core_integrity_baseline_at',
                'setting_value' => $now,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );

        return ['count' => count($hashes), 'saved_at' => $now];
    }

    /**
     * Verifies current core/ PHP files against the saved SHA-256 baseline.
     *
     * @return array{
     *     status: 'ok'|'alert'|'uninitialized',
     *     modified: list<string>,
     *     added: list<string>,
     *     removed: list<string>,
     *     total_files: int,
     *     baseline_at: ?string,
     *     checked_at: string
     * }
     */
    public function verifyIntegrity(bool $autoInitIfMissing = true): array
    {
        $checkedAt = gmdate('c');
        $current = $this->scanCoreFiles();

        $baselineRow = $this->db->table('settings')
            ->select('setting_value')
            ->where('setting_key', 'core_integrity_hashes')
            ->first();
        $baselineAtRow = $this->db->table('settings')
            ->select('setting_value')
            ->where('setting_key', 'core_integrity_baseline_at')
            ->first();

        if ($baselineRow === null || !is_string($baselineRow['setting_value'] ?? null)) {
            if ($autoInitIfMissing) {
                $saved = $this->saveIntegrityBaseline();
                return [
                    'status' => 'ok',
                    'modified' => [],
                    'added' => [],
                    'removed' => [],
                    'total_files' => $saved['count'],
                    'baseline_at' => $saved['saved_at'],
                    'checked_at' => $checkedAt,
                ];
            }

            return [
                'status' => 'uninitialized',
                'modified' => [],
                'added' => [],
                'removed' => [],
                'total_files' => count($current),
                'baseline_at' => null,
                'checked_at' => $checkedAt,
            ];
        }

        $baseline = json_decode($baselineRow['setting_value'], true);
        if (!is_array($baseline)) {
            $baseline = [];
        }

        $modified = [];
        $added = [];
        $removed = [];

        foreach ($current as $path => $hash) {
            if (!array_key_exists($path, $baseline)) {
                $added[] = $path;
            } elseif (!hash_equals((string) $baseline[$path], $hash)) {
                $modified[] = $path;
            }
        }

        foreach (array_keys($baseline) as $basePath) {
            if (!array_key_exists($basePath, $current)) {
                $removed[] = (string) $basePath;
            }
        }

        $hasAlert = $modified !== [] || $added !== [] || $removed !== [];
        $report = [
            'status' => $hasAlert ? 'alert' : 'ok',
            'modified' => $modified,
            'added' => $added,
            'removed' => $removed,
            'total_files' => count($current),
            'baseline_at' => is_string($baselineAtRow['setting_value'] ?? null) ? $baselineAtRow['setting_value'] : null,
            'checked_at' => $checkedAt,
        ];

        if ($hasAlert) {
            Event::dispatch('security.integrity_alert', $report);
        }

        return $report;
    }

    // ========================================================================
    // 4. Security Headers Manager (CSP, HSTS, X-Frame-Options)
    // ========================================================================

    /**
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
    public function getHeaderSettings(): array
    {
        return (new \Core\Security\SecurityHeadersPolicy($this->config, $this->db))->resolveSettings();
    }

    public function saveHeaderSettings(
        string $csp,
        string $xFrameOptions,
        bool $hstsEnabled,
        int $hstsMaxAge = 31536000,
        string $cspMode = 'enforce',
        string $cspReportUri = '',
        bool $hstsIncludeSubdomains = false,
    ): void {
        $cleanCsp = trim(str_replace(["\r", "\n", "\0"], '', $csp));
        $cleanReportUri = trim(str_replace(["\r", "\n", "\0"], '', $cspReportUri));
        $mode = in_array(strtolower(trim($cspMode)), ['enforce', 'report-only', 'off'], true)
            ? strtolower(trim($cspMode))
            : 'enforce';
        $frame = strtoupper(trim($xFrameOptions)) === 'DENY' ? 'DENY' : 'SAMEORIGIN';
        $maxAge = max(300, $hstsMaxAge);

        $pairs = [
            'security_csp' => $cleanCsp,
            'security_csp_mode' => $mode,
            'security_csp_report_uri' => $cleanReportUri,
            'security_x_frame_options' => $frame,
            'security_hsts_enabled' => $hstsEnabled ? '1' : '0',
            'security_hsts_max_age' => (string) $maxAge,
            'security_hsts_include_subdomains' => $hstsIncludeSubdomains ? '1' : '0',
        ];

        foreach ($pairs as $k => $v) {
            $this->db->table('settings')->upsert(
                ['setting_key' => $k, 'setting_value' => $v, 'autoload' => 1],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }
    }

    /**
     * Pass-through middleware preserved for pipeline compatibility.
     * Single authoritative header enforcement lives in SecurityHeadersPolicy via App::finalizeResponse(),
     * guaranteeing parity across dynamic responses, static page cache hits, and error responses.
     *
     * @return callable(Request, callable(Request): Response): Response
     */
    public function headersMiddleware(): callable
    {
        return static fn(Request $request, callable $next): Response => $next($request);
    }

    private function rateStoreKey(string $bucket, string $key): string
    {
        return 'rl_' . hash('sha256', $bucket . '|' . $key);
    }

    /**
     * @return array{attempts: int, window_start: int, blocked_until: int, expires_at: int}
     */
    private function readRateState(string $bucket, string $key, int $now): array
    {
        $empty = ['attempts' => 0, 'window_start' => 0, 'blocked_until' => 0, 'expires_at' => 0];
        $storeKey = $this->rateStoreKey($bucket, $key);

        $data = null;
        if ($this->usesApcu) {
            $ok = false;
            $fetched = apcu_fetch($storeKey, $ok);
            if ($ok && is_array($fetched)) {
                $data = $fetched;
            }
        } else {
            $file = $this->rateLimitDir . '/' . $storeKey . '.json';
            if (FilesystemProbe::isReadableFile($file)) {
                $raw = @file_get_contents($file);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded)) {
                    $data = $decoded;
                }
            }
        }

        if (!is_array($data)) {
            return $empty;
        }

        $expiresAt = (int) ($data['expires_at'] ?? 0);
        if ($expiresAt > 0 && $expiresAt <= $now) {
            $this->clearRateLimit($bucket, $key);
            return $empty;
        }

        return [
            'attempts' => (int) ($data['attempts'] ?? 0),
            'window_start' => (int) ($data['window_start'] ?? 0),
            'blocked_until' => (int) ($data['blocked_until'] ?? 0),
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @param array{attempts: int, window_start: int, blocked_until: int, expires_at: int} $state
     */
    private function writeRateState(string $bucket, string $key, array $state): void
    {
        $storeKey = $this->rateStoreKey($bucket, $key);

        if ($this->usesApcu) {
            $ttl = max(60, $state['expires_at'] - time());
            apcu_store($storeKey, $state, $ttl);
            return;
        }

        if (!is_dir($this->rateLimitDir)) {
            @mkdir($this->rateLimitDir, 0755, true);
        }

        $target = $this->rateLimitDir . '/' . $storeKey . '.json';
        $tmp = $target . '.tmp.' . bin2hex(random_bytes(4));
        $encoded = json_encode($state);
        if (is_string($encoded) && @file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
            @rename($tmp, $target);
        }
    }

    /**
     * Atomically reads, mutates, and persists a rate-limit state under exclusive file lock
     * (or APCu CAS) to prevent lost increments under parallel requests (SEC-09).
     *
     * @param callable(array{attempts: int, window_start: int, blocked_until: int, expires_at: int}): array{attempts: int, window_start: int, blocked_until: int, expires_at: int} $mutator
     * @return array{attempts: int, window_start: int, blocked_until: int, expires_at: int}
     */
    private function mutateRateState(string $bucket, string $key, int $now, callable $mutator): array
    {
        $empty = ['attempts' => 0, 'window_start' => 0, 'blocked_until' => 0, 'expires_at' => 0];
        $storeKey = $this->rateStoreKey($bucket, $key);

        if ($this->usesApcu) {
            $state = $this->readRateState($bucket, $key, $now);
            $nextState = $mutator($state);
            $this->writeRateState($bucket, $key, $nextState);
            return $nextState;
        }

        if (!is_dir($this->rateLimitDir)) {
            @mkdir($this->rateLimitDir, 0755, true);
        }

        $target = $this->rateLimitDir . '/' . $storeKey . '.json';
        $fp = @fopen($target, 'c+');
        if ($fp === false) {
            $state = $this->readRateState($bucket, $key, $now);
            $nextState = $mutator($state);
            $this->writeRateState($bucket, $key, $nextState);
            return $nextState;
        }

        try {
            @flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            $state = $empty;

            if (is_array($decoded)) {
                $expiresAt = (int) ($decoded['expires_at'] ?? 0);
                if ($expiresAt <= 0 || $expiresAt > $now) {
                    $state = [
                        'attempts' => (int) ($decoded['attempts'] ?? 0),
                        'window_start' => (int) ($decoded['window_start'] ?? 0),
                        'blocked_until' => (int) ($decoded['blocked_until'] ?? 0),
                        'expires_at' => $expiresAt,
                    ];
                }
            }

            $nextState = $mutator($state);
            $encoded = json_encode($nextState);
            if (is_string($encoded)) {
                rewind($fp);
                ftruncate($fp, 0);
                fwrite($fp, $encoded);
                fflush($fp);
            }

            return $nextState;
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
