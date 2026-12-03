<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Config;
use Core\Enums\HttpStatus;
use Core\Installer;
use Core\Request;
use Core\Response;
use Core\Support\FilesystemProbe;
use RuntimeException;

/**
 * Resolves deployment topology (standard public/ or cPanel sibling private/)
 * and guards against web-root exposure of internal files or upload script execution.
 */
final class InstallProfile
{
    public const string PROFILE_STANDARD_PUBLIC = 'standard_public';
    public const string PROFILE_CPANEL_SIBLING = 'cpanel_sibling';
    public const string PROFILE_ENV_OVERRIDE = 'env_override';

    /**
     * Resolves the private application base path from a public entry directory.
     *
     * Resolution order:
     *  1. Explicit override / HIDERBLOG_PRIVATE_ROOT env var containing core/Autoloader.php
     *  2. Parent directory (standard <project>/public layout)
     *  3. Sibling "../private" directory (cPanel fixed public_html/ + ../private layout)
     *
     * @return array{base_path: string, public_path: string, profile: string}
     */
    public static function resolveBasePath(string $publicDir, ?string $explicitPrivateRoot = null): array
    {
        $normPublic = rtrim(str_replace('\\', '/', $publicDir), '/');

        $envRoot = $explicitPrivateRoot ?? self::readEnvPrivateRoot();
        if ($envRoot !== null && $envRoot !== '') {
            $candidate = rtrim(str_replace('\\', '/', $envRoot), '/');
            if (is_file($candidate . '/core/Autoloader.php')) {
                return [
                    'base_path' => $candidate,
                    'public_path' => $normPublic,
                    'profile' => self::PROFILE_ENV_OVERRIDE,
                ];
            }
        }

        $parent = rtrim(str_replace('\\', '/', dirname($normPublic)), '/');
        if (is_file($parent . '/core/Autoloader.php')) {
            return [
                'base_path' => $parent,
                'public_path' => $normPublic,
                'profile' => self::PROFILE_STANDARD_PUBLIC,
            ];
        }

        $siblingPrivate = $parent . '/private';
        if (is_file($siblingPrivate . '/core/Autoloader.php')) {
            return [
                'base_path' => $siblingPrivate,
                'public_path' => $normPublic,
                'profile' => self::PROFILE_CPANEL_SIBLING,
            ];
        }

        throw new RuntimeException(
            'HiderBlog core/Autoloader.php could not be located. Set HIDERBLOG_PRIVATE_ROOT or place private files in parent or ../private.',
        );
    }

    /**
     * Resolves configured private root and detects whether the system is already installed
     * via config.php or storage/.installed.lock without running heavy bootstrap logic.
     */
    public static function isInstalledAt(string $basePath): bool
    {
        $root = rtrim(str_replace('\\', '/', $basePath), '/');

        return is_file($root . '/config.php')
            || is_file($root . '/storage/.installed.lock');
    }

    /**
     * Generates and persists a single-use setup token in storage/.install_token (0600).
     */
    public static function provisionSetupToken(string $basePath): string
    {
        $root = rtrim(str_replace('\\', '/', $basePath), '/');
        $storageDir = $root . '/storage';
        if (!is_dir($storageDir)) {
            @mkdir($storageDir, 0750, true);
        }

        $token = bin2hex(random_bytes(24));
        $tokenFile = $storageDir . '/.install_token';
        $payload = json_encode([
            'token_hash' => hash('sha256', $token),
            'created_at' => gmdate('c'),
            'expires_at' => time() + 7200,
        ], JSON_UNESCAPED_SLASHES);

        if (!is_string($payload) || file_put_contents($tokenFile, $payload, LOCK_EX) === false) {
            throw new RuntimeException('Setup token file could not be written.');
        }

        @chmod($tokenFile, 0600);

        return $token;
    }

    /** Plain-text copy of the auto-generated setup token, for the owner to read in the file manager. */
    public const string SETUP_TOKEN_NOTE = 'storage/kurulum-anahtari.txt';

    /**
     * Makes sure a not-yet-installed site asks for a setup token. Without one, whoever opens
     * install.php first (bots scan for fresh installs) could install the site and own it.
     * The token is written to storage/kurulum-anahtari.txt, which only someone with access to
     * the files can read; storage/ is never served. An expired token is replaced. Returns false
     * when storage/ is not writable (the installer then works without a token, as before).
     */
    public static function ensureSetupToken(string $basePath): bool
    {
        $envToken = self::readEnvInstallToken();
        if ($envToken !== null && $envToken !== '') {
            return true;
        }

        $root = rtrim(str_replace('\\', '/', $basePath), '/');
        $tokenFile = $root . '/storage/.install_token';
        $note = $root . '/' . self::SETUP_TOKEN_NOTE;
        if (is_file($tokenFile)) {
            $decoded = json_decode((string) @file_get_contents($tokenFile), true);
            $expiresAt = is_array($decoded) ? (int) ($decoded['expires_at'] ?? 0) : 0;
            // A hand-made token file (plain text, no expiry) or a live generated one stays.
            if (!is_array($decoded) || $expiresAt === 0 || $expiresAt > time() + 60) {
                return true;
            }
        }

        try {
            $token = self::provisionSetupToken($root);
        } catch (\Throwable) {
            return false;
        }

        $text = "HiderBlog kurulum anahtarı\n"
            . "==========================\n\n"
            . $token . "\n\n"
            . "Kurulum sihirbazındaki \"Kurulum anahtarı\" alanına yapıştırın.\n"
            . 'Geçerlilik: ' . gmdate('Y-m-d H:i', time() + 7200) . " UTC'ye kadar. Süresi dolarsa kurulum sayfasını yenileyin; yeni anahtar bu dosyaya yazılır.\n"
            . "Kurulum bitince bu dosya kendiliğinden silinir.\n";
        if (@file_put_contents($note, $text, LOCK_EX) === false) {
            @unlink($tokenFile);

            return false;
        }
        @chmod($note, 0600);

        return true;
    }

    /**
     * Checks whether a setup token requirement is active via HIDERBLOG_INSTALL_TOKEN
     * or an explicit pre-provisioned storage/.install_token file.
     */
    public static function hasActiveSetupTokenRequirement(string $basePath): bool
    {
        $envToken = self::readEnvInstallToken();
        if ($envToken !== null && $envToken !== '') {
            return true;
        }

        $root = rtrim(str_replace('\\', '/', $basePath), '/');

        return is_file($root . '/storage/.install_token');
    }

    /**
     * Constant-time verification of a one-time setup token against env or storage/.install_token.
     */
    public static function verifySetupToken(string $basePath, string $submittedToken): bool
    {
        $candidate = trim($submittedToken);
        if ($candidate === '' || strlen($candidate) < 12) {
            return false;
        }

        $envToken = self::readEnvInstallToken();
        if ($envToken !== null && $envToken !== '') {
            return hash_equals($envToken, $candidate);
        }

        $root = rtrim(str_replace('\\', '/', $basePath), '/');
        $tokenFile = $root . '/storage/.install_token';
        if (!FilesystemProbe::isReadableFile($tokenFile)) {
            return false;
        }

        $raw = trim((string) @file_get_contents($tokenFile));
        if ($raw === '') {
            return false;
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['token_hash']) && is_string($decoded['token_hash'])) {
            $expiresAt = (int) ($decoded['expires_at'] ?? 0);
            if ($expiresAt > 0 && time() > $expiresAt) {
                return false;
            }

            return hash_equals($decoded['token_hash'], hash('sha256', $candidate));
        }

        // Support plain pre-seeded token files created manually by hosting administrators
        return hash_equals($raw, $candidate);
    }

    /**
     * Returns true when a request path targets non-public internal directories, config files,
     * hidden dotfiles, or executable script extensions inside /uploads/.
     */
    public static function isSensitiveProbePath(string $requestPath): bool
    {
        $decoded = rawurldecode($requestPath);
        if (str_contains($decoded, "\0")) {
            return true;
        }

        $path = '/' . ltrim(str_replace('\\', '/', $decoded), '/');
        $lower = strtolower($path);

        if (str_contains($lower, '/../') || str_ends_with($lower, '/..')) {
            return true;
        }

        // Executable script / config extensions inside public uploads directory
        if (preg_match('#^/uploads/.*\.(?:php[0-9]?|pht|phtml|phps|phar|cgi|pl|py|rb|sh|asp|aspx|jsp|shtml|user\.ini)(?:/.*)?$#i', $lower) === 1) {
            return true;
        }

        // Hidden dotfiles at any depth (allow /.well-known/ for RFC 8615 / ACME / WebFinger)
        if (preg_match('#(^|/)\.(?!well-known(?:/|$))#i', $lower) === 1) {
            return true;
        }

        // Private directories & entry/config artifacts that must never be served directly over HTTP
        $blockedPrefixes = [
            '/core/',
            '/core',
            '/storage/',
            '/storage',
            '/modules/',
            '/modules',
            '/plugins/',
            '/plugins',
            '/themes/',
            '/themes',
            '/cache/',
            '/cache',
            '/build/',
            '/tools/',
            '/tests/',
            '/deploy/',
            '/config.php',
            '/config.example.php',
            '/cron.php',
            '/backup.php',
            '/migrate.php',
            '/doctor.php',
            '/user.php',
        ];

        foreach ($blockedPrefixes as $prefix) {
            if ($lower === $prefix || (str_ends_with($prefix, '/') && str_starts_with($lower, $prefix))) {
                return true;
            }
        }

        // Direct sensitive file extensions
        if (preg_match('/\.(?:sqlite|sqlite3|sqlite-wal|sqlite-shm|db|sql|log|bak|env|key|pem|hbenc|swp|dist|lock)$/i', $lower) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Unified HTTP entrypoint handler for install.php / public/install.php enforcing
     * setup lock, trusted-proxy capture, host allowlist, HTTPS requirement, and CSP headers.
     */
    public static function handleHttpEntrypoint(string $basePath, ?string $publicPath = null): Response
    {
        $root = rtrim(str_replace('\\', '/', $basePath), '/');
        $resolvedPublic = $publicPath !== null && trim($publicPath) !== ''
            ? rtrim(str_replace('\\', '/', $publicPath), '/')
            : $root . '/public';

        $config = Config::fromFile($root);
        if ($resolvedPublic !== $root . '/public') {
            $config->set('paths.public', $resolvedPublic);
            $config->set('paths.uploads', $resolvedPublic . '/uploads');
        }

        /** @var list<string> $trustedProxies */
        $trustedProxies = array_values(array_unique(array_filter(
            array_merge(
                $config->array('security.trusted_proxies', []),
                self::readEnvTrustedProxies(),
            ),
            static fn(mixed $item): bool => is_string($item) && trim($item) !== '',
        )));

        $request = Request::capture($trustedProxies);
        $policy = new SecurityHeadersPolicy($config);
        $policy->bindRequest($request);

        if (self::isInstalledAt($root)) {
            return $policy->apply(
                Response::error(
                    HttpStatus::FORBIDDEN,
                    'Sistem zaten kurulu. Güvenlik nedeniyle kurulum sihirbazı kilitlenmiştir; install.php dosyasını silin.',
                    $request->wantsJson,
                )->withNoCache(),
                $request,
            );
        }

        if (!$policy->isHostAllowed($request)) {
            return $policy->apply(
                Response::error(
                    HttpStatus::BAD_REQUEST,
                    'Güvenilmeyen veya geçersiz Host başlığı.',
                    $request->wantsJson,
                )->withNoCache(),
                $request,
            );
        }

        if ($policy->requiresHttpsForAdmin($request)) {
            return $policy->apply(
                Response::error(
                    HttpStatus::FORBIDDEN,
                    'Kurulum sihirbazı üretim ortamında yalnızca HTTPS üzerinden erişilebilir.',
                    $request->wantsJson,
                )->withNoCache(),
                $request,
            );
        }

        self::ensureSetupToken($root);

        $installer = new Installer($root, $resolvedPublic);
        $response = $installer->handle($request);

        return $policy->apply($response, $request);
    }

    private static function readEnvPrivateRoot(): ?string
    {
        $val = getenv('HIDERBLOG_PRIVATE_ROOT');
        if (is_string($val) && trim($val) !== '') {
            return trim($val);
        }

        $serverVal = $_SERVER['HIDERBLOG_PRIVATE_ROOT'] ?? null;

        return is_string($serverVal) && trim($serverVal) !== '' ? trim($serverVal) : null;
    }

    private static function readEnvInstallToken(): ?string
    {
        $val = getenv('HIDERBLOG_INSTALL_TOKEN');
        if (is_string($val) && trim($val) !== '') {
            return trim($val);
        }

        $serverVal = $_SERVER['HIDERBLOG_INSTALL_TOKEN'] ?? null;

        return is_string($serverVal) && trim($serverVal) !== '' ? trim($serverVal) : null;
    }

    /**
     * @return list<string>
     */
    private static function readEnvTrustedProxies(): array
    {
        $val = getenv('HIDERBLOG_TRUSTED_PROXIES');
        if (!is_string($val) || trim($val) === '') {
            $val = $_SERVER['HIDERBLOG_TRUSTED_PROXIES'] ?? '';
        }

        if (!is_string($val) || trim($val) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $val)),
            static fn(string $item): bool => $item !== '',
        ));
    }
}
