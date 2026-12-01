<?php

declare(strict_types=1);

namespace Core;

use Core\Http\Cookie;
use Core\Support\FilesystemProbe;
use JsonException;

/**
 * Zero-dependency file-backed Session manager designed for shared hosting.
 *
 * Security guarantees:
 *  - Cryptographically secure 256-bit session IDs
 *  - Isolated storage under storage/sessions/ (0600 permissions, outside /tmp)
 *  - Strict HttpOnly + SameSite=Strict cookies via Core\Http\Cookie
 *  - Session fixation prevention via regenerateId()
 *  - Built-in CSRF token lifecycle and one-request flash messages
 */
final class Session
{
    public private(set) string $cookieName;

    public private(set) int $lifetime;

    public private(set) string $sameSite;

    public private(set) bool $httpOnly;

    public private(set) string $storageDir;

    public private(set) ?string $id = null;

    public private(set) bool $started = false;

    public string $csrfToken {
        get {
            $token = $this->data['_csrf'] ?? null;
            if (!is_string($token) || strlen($token) < 32) {
                $token = bin2hex(random_bytes(32));
                $this->data['_csrf'] = $token;
                $this->dirty = true;
            }
            return $token;
        }
    }

    public ?int $userId {
        get {
            $uid = $this->data['_user_id'] ?? null;
            return is_int($uid) && $uid > 0 ? $uid : null;
        }
    }

    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array<string, mixed> */
    private array $previousFlash = [];

    /** @var array<string, mixed> */
    private array $nextFlash = [];

    private bool $dirty = false;

    private bool $cookieNeedsUpdate = false;

    private bool $destroyed = false;

    public function __construct(Config $config)
    {
        $this->cookieName = $config->string('session.name', 'hb_session');
        $this->lifetime = max(300, $config->int('session.lifetime', 7200));
        $this->sameSite = $config->string('session.same_site', 'Strict');
        $this->httpOnly = $config->bool('session.http_only', true);
        $this->storageDir = rtrim($config->string('paths.storage', $config->basePath . '/storage'), '/') . '/sessions';
    }

    /**
     * Loads an existing session from the incoming Request cookie or initializes a fresh session.
     */
    public function start(Request $request): void
    {
        $this->resetState();
        $this->ensureStorageDir();

        $incomingId = $request->cookie($this->cookieName);
        if (is_string($incomingId) && $this->isValidId($incomingId)) {
            $loaded = $this->readSessionFile($incomingId);
            if ($loaded !== null) {
                $this->id = $incomingId;
                $this->data = $loaded['data'];
                /** @var array<string, mixed> $flash */
                $flash = is_array($loaded['flash'] ?? null) ? $loaded['flash'] : [];
                $this->previousFlash = $flash;
                if ($flash !== []) {
                    $this->dirty = true;
                }
                $this->started = true;
                $this->maybeGarbageCollect();
                return;
            }
        }

        $this->id = $this->generateId();
        $this->data = ['_created_at' => time()];
        $this->dirty = true;
        $this->cookieNeedsUpdate = true;
        $this->started = true;
        $this->maybeGarbageCollect();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
        $this->dirty = true;
    }

    public function remove(string $key): void
    {
        if (array_key_exists($key, $this->data)) {
            unset($this->data[$key]);
            $this->dirty = true;
        }
    }

    /**
     * Stores a flash message available only on the next request.
     */
    public function flash(string $key, mixed $value): void
    {
        $this->nextFlash[$key] = $value;
        $this->dirty = true;
    }

    /**
     * Retrieves a flash message carried over from the previous request.
     */
    public function getFlash(string $key, mixed $default = null): mixed
    {
        return $this->previousFlash[$key] ?? $default;
    }

    public function hasFlash(string $key): bool
    {
        return array_key_exists($key, $this->previousFlash);
    }

    /**
     * Verifies a submitted CSRF token against the active session token in constant time.
     */
    public function verifyCsrf(string $submittedToken): bool
    {
        if ($submittedToken === '') {
            return false;
        }

        return hash_equals($this->csrfToken, $submittedToken);
    }

    /**
     * Regenerates the session ID and deletes the old backing file (prevents session fixation).
     */
    public function regenerateId(): string
    {
        $oldId = $this->id;
        $newId = $this->generateId();

        if ($oldId !== null) {
            $this->deleteSessionFile($oldId);
        }

        $this->id = $newId;
        $this->data['_csrf'] = bin2hex(random_bytes(32));
        $this->data['_rotated_at'] = time();
        $this->dirty = true;
        $this->cookieNeedsUpdate = true;
        $this->destroyed = false;

        return $newId;
    }

    /**
     * Permanently destroys the session file and schedules cookie expiration.
     */
    public function destroy(): void
    {
        if ($this->id !== null) {
            $this->deleteSessionFile($this->id);
        }

        $this->data = [];
        $this->previousFlash = [];
        $this->nextFlash = [];
        $this->destroyed = true;
        $this->dirty = false;
        $this->cookieNeedsUpdate = true;
    }

    /**
     * Persists session changes to disk and attaches secure session cookie + no-cache headers to the Response.
     */
    public function commit(Response $response, bool $isSecure): Response
    {
        if (!$this->started) {
            return $response;
        }

        if ($this->destroyed) {
            $expired = new Cookie(
                name: $this->cookieName,
                value: '',
                expires: time() - 3600,
                path: '/',
                secure: $isSecure,
                httpOnly: $this->httpOnly,
                sameSite: $this->sameSite,
            );
            $this->started = false;
            return $response->withCookie($expired)->withNoCache();
        }

        if ($this->id !== null && ($this->dirty || $this->cookieNeedsUpdate)) {
            $this->writeSessionFile($this->id, [
                'expires_at' => time() + $this->lifetime,
                'updated_at' => time(),
                'data' => $this->data,
                'flash' => $this->nextFlash,
            ]);
            $this->dirty = false;
        }

        if ($this->id !== null) {
            $cookie = new Cookie(
                name: $this->cookieName,
                value: $this->id,
                expires: time() + $this->lifetime,
                path: '/',
                secure: $isSecure,
                httpOnly: $this->httpOnly,
                sameSite: $this->sameSite,
            );
            $response = $response->withCookie($cookie);
        }

        return $response->withNoCache();
    }

    /**
     * Removes expired session files from storage/sessions/.
     */
    public function garbageCollect(): int
    {
        if (!is_dir($this->storageDir)) {
            return 0;
        }

        $removed = 0;
        $now = time();
        $files = glob($this->storageDir . '/sess_*.json') ?: [];

        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            if (!is_string($raw)) {
                continue;
            }
            $decoded = json_decode($raw, true);
            $expiresAt = is_array($decoded) ? (int) ($decoded['expires_at'] ?? 0) : 0;
            if ($expiresAt <= $now && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    private function resetState(): void
    {
        $this->id = null;
        $this->data = [];
        $this->previousFlash = [];
        $this->nextFlash = [];
        $this->dirty = false;
        $this->cookieNeedsUpdate = false;
        $this->destroyed = false;
        $this->started = false;
    }

    private function generateId(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function isValidId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $id) === 1;
    }

    private function sessionFilePath(string $id): string
    {
        return $this->storageDir . '/sess_' . $id . '.json';
    }

    /**
     * @return array{data: array<string, mixed>, flash?: array<string, mixed>}|null
     */
    private function readSessionFile(string $id): ?array
    {
        $path = $this->sessionFilePath($id);
        if (!FilesystemProbe::isReadableFile($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            @unlink($path);
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        $expiresAt = (int) ($decoded['expires_at'] ?? 0);
        if ($expiresAt <= time()) {
            @unlink($path);
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        /** @var array<string, mixed> $flash */
        $flash = is_array($decoded['flash'] ?? null) ? $decoded['flash'] : [];

        return ['data' => $data, 'flash' => $flash];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeSessionFile(string $id, array $payload): void
    {
        $this->ensureStorageDir();
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return;
        }

        $target = $this->sessionFilePath($id);
        $tmp = $target . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
            @chmod($tmp, 0600);
            @rename($tmp, $target);
        }
    }

    private function deleteSessionFile(string $id): void
    {
        $path = $this->sessionFilePath($id);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function ensureStorageDir(): void
    {
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0750, true);
        }
    }

    private function maybeGarbageCollect(): void
    {
        if (random_int(1, 50) === 1) {
            $this->garbageCollect();
        }
    }
}
