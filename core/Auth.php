<?php

declare(strict_types=1);

namespace Core;

use Core\Auth\User;
use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Enums\UserRole;
use Core\Security\AuditLogger;
use Core\Security\SecretVault;
use Throwable;

/**
 * Authentication, role authorization, and audit-logging service for the Admin Panel.
 */
final class Auth
{
    /** Pre-computed dummy Bcrypt hash to equalize timing when user lookup fails. */
    private const string DUMMY_HASH = '$2y$12$eImiTXuWVxfM37uY4JANjQ.W/7T1xM5xG8o8V6J4w5o5R9s4m5L2S';

    private ?User $cachedUser = null;

    private bool $userResolved = false;

    public bool $isAuthenticated {
        get => $this->user() !== null;
    }

    private readonly AuditLogger $auditLogger;

    public function __construct(
        private readonly Database $db,
        private readonly Session $session,
        private readonly Config $config,
        ?AuditLogger $auditLogger = null,
    ) {
        $this->auditLogger = $auditLogger ?? new AuditLogger($this->db, $this->config);
    }

    /**
     * Returns the currently authenticated User or null if guest.
     */
    public function user(): ?User
    {
        if ($this->userResolved) {
            return $this->cachedUser;
        }

        $this->userResolved = true;
        $userId = $this->session->userId;

        if ($userId === null) {
            $this->cachedUser = null;
            return null;
        }

        $row = $this->db->table('users')
            ->select('id', 'username', 'email', 'display_name', 'role', 'bio', 'avatar_url', 'totp_enabled', 'last_login_at', 'created_at')
            ->where('id', $userId)
            ->first();

        if ($row === null) {
            $this->session->remove('_user_id');
            $this->cachedUser = null;
            return null;
        }

        // Enforce immediate session revocation when auth_epoch has been incremented (e.g. password reset, logout all, 2FA change)
        $sessionEpoch = $this->session->get('_auth_epoch');
        $currentEpoch = $this->userAuthEpoch($userId);
        if (($sessionEpoch === null && $currentEpoch > 1) || ($sessionEpoch !== null && (int) $sessionEpoch < $currentEpoch)) {
            $this->session->destroy();
            $this->cachedUser = null;
            return null;
        }

        $this->cachedUser = User::fromRow($row);

        return $this->cachedUser;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function resetCache(): void
    {
        $this->cachedUser = null;
        $this->userResolved = false;
    }

    /**
     * Verifies credentials against the users table using constant-time password checks.
     * When the user has TOTP 2FA enabled, stages a 5-minute 2FA challenge instead of logging in directly.
     *
     * @return array{ok: bool, requires_2fa?: bool, user?: User, error?: string}
     */
    public function attempt(string $identifier, string $password, string $ipAddress = '127.0.0.1'): array
    {
        $trimmed = trim($identifier);
        if ($trimmed === '' || $password === '') {
            return ['ok' => false, 'error' => 'Kullanıcı adı/e-posta ve şifre zorunludur.'];
        }

        $column = str_contains($trimmed, '@') ? 'email' : 'username';
        $lookup = $column === 'email' ? strtolower($trimmed) : $trimmed;

        $row = $this->db->table('users')
            ->where($column, $lookup)
            ->first();

        $hash = is_array($row) ? (string) ($row['password_hash'] ?? self::DUMMY_HASH) : self::DUMMY_HASH;
        $valid = password_verify($password, $hash);

        if ($row === null || !$valid) {
            $this->recordAudit(null, 'auth.login_failed', 'user', is_array($row) ? (int) $row['id'] : null, [
                'identifier' => $trimmed,
            ], $ipAddress);
            Event::dispatch('auth.login_failed', $trimmed, $ipAddress);

            return ['ok' => false, 'error' => 'Giriş bilgileri hatalı. Lütfen kontrol edip tekrar deneyin.'];
        }

        // Upgrade legacy password hashes automatically to Argon2id/Bcrypt
        $targetAlgo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $targetOptions = $targetAlgo === PASSWORD_BCRYPT ? ['cost' => 12] : [];
        if (password_needs_rehash($hash, $targetAlgo, $targetOptions)) {
            $newHash = password_hash($password, $targetAlgo, $targetOptions);
            $this->db->table('users')
                ->where('id', (int) $row['id'])
                ->update(['password_hash' => $newHash]);
        }

        $user = User::fromRow($row);

        // If 2FA is active, hold pending challenge in session until 6-digit TOTP code passes
        if ($user->totpEnabled) {
            $this->session->regenerateId();
            $this->session->set('_2fa_user_id', $user->id);
            $this->session->set('_2fa_expires', time() + 300);

            return ['ok' => false, 'requires_2fa' => true, 'user' => $user];
        }

        $this->finalizeAuthenticatedSession($user, $ipAddress, 'auth.login');

        return ['ok' => true, 'user' => $user];
    }

    /**
     * Completes a staged 2FA login after TOTP verification succeeds.
     */
    public function completeTwoFactorLogin(int $userId, string $ipAddress = '127.0.0.1'): ?User
    {
        $row = $this->db->table('users')
            ->select('id', 'username', 'email', 'display_name', 'role', 'bio', 'avatar_url', 'totp_enabled', 'last_login_at', 'created_at')
            ->where('id', $userId)
            ->first();

        if ($row === null) {
            return null;
        }

        $user = User::fromRow($row);
        $this->session->remove('_2fa_user_id');
        $this->session->remove('_2fa_expires');

        $this->finalizeAuthenticatedSession($user, $ipAddress, 'auth.login_2fa');

        return $user;
    }

    public function pendingTwoFactorUserId(): ?int
    {
        $uid = $this->session->get('_2fa_user_id');
        $expires = (int) $this->session->get('_2fa_expires', 0);

        if (!is_int($uid) || $uid <= 0 || $expires <= time()) {
            $this->session->remove('_2fa_user_id');
            $this->session->remove('_2fa_expires');
            return null;
        }

        return $uid;
    }

    private function finalizeAuthenticatedSession(User $user, string $ipAddress, string $auditAction): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('users')
            ->where('id', $user->id)
            ->update(['last_login_at' => $now]);

        // Rotate session ID to prevent session fixation attacks
        $this->session->regenerateId();
        $this->session->set('_user_id', $user->id);
        $this->session->set('_login_at', time());
        $this->session->set('_stepup_at', time());
        $this->session->set('_auth_epoch', $this->userAuthEpoch($user->id));

        $this->cachedUser = $user;
        $this->userResolved = true;

        $this->recordAudit($user->id, $auditAction, 'user', $user->id, [
            'username' => $user->username,
        ], $ipAddress);
        Event::dispatch('auth.login', $user);
    }

    /**
     * Returns the monotonic session revocation epoch for a user.
     */
    public function userAuthEpoch(int $userId): int
    {
        $raw = $this->db->table('settings')
            ->where('setting_key', 'auth_epoch_u_' . $userId)
            ->value('setting_value');

        return is_string($raw) && is_numeric($raw) ? max(1, (int) $raw) : 1;
    }

    /**
     * Revokes all active sessions for the given user across all devices.
     */
    public function revokeAllUserSessions(
        int $userId,
        string $ipAddress = '127.0.0.1',
        string $auditAction = 'auth.sessions_revoked',
        bool $keepCurrent = false,
    ): int {
        $keepId = ($keepCurrent && $this->session->userId === $userId) ? $this->session->id : null;
        $nextEpoch = $this->userAuthEpoch($userId) + 1;
        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'auth_epoch_u_' . $userId,
                'setting_value' => (string) $nextEpoch,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );

        $removedFiles = 0;
        $sessDir = $this->session->storageDir;
        if (is_dir($sessDir)) {
            $files = glob($sessDir . '/sess_*.json') ?: [];
            foreach ($files as $file) {
                $raw = @file_get_contents($file);
                if (!is_string($raw)) {
                    continue;
                }
                $decoded = json_decode($raw, true);
                if (!is_array($decoded) || !is_array($decoded['data'] ?? null)) {
                    continue;
                }
                $uid = (int) ($decoded['data']['_user_id'] ?? 0);
                $pendingUid = (int) ($decoded['data']['_2fa_user_id'] ?? 0);
                if ($keepId !== null && basename($file) === 'sess_' . $keepId . '.json') {
                    continue;
                }
                if ($uid === $userId || $pendingUid === $userId) {
                    if (@unlink($file)) {
                        $removedFiles++;
                    }
                }
            }
        }

        if ($keepId !== null) {
            // The caller just proved who they are (current password): keep this device signed in
            // under a fresh session id and the new epoch, every other device is signed out.
            $this->session->regenerateId();
            $this->session->set('_auth_epoch', $nextEpoch);
        } elseif ($this->session->userId === $userId) {
            $this->session->destroy();
            $this->cachedUser = null;
            $this->userResolved = true;
        }

        $this->recordAudit($userId, $auditAction, 'user', $userId, [
            'new_epoch' => $nextEpoch,
            'sessions_removed' => $removedFiles,
        ], $ipAddress);

        return $removedFiles;
    }

    public function hasRecentStepUp(int $maxAgeSeconds = 600): bool
    {
        $stepUpAt = (int) $this->session->get('_stepup_at', 0);
        if ($stepUpAt <= 0) {
            return false;
        }

        return (time() - $stepUpAt) <= max(30, $maxAgeSeconds);
    }

    public function invalidateStepUp(): void
    {
        $this->session->remove('_stepup_at');
    }

    /**
     * Re-authenticates a logged-in user via current password or active TOTP/recovery code
     * before critical security actions (2FA disable, backup, core update, API token creation).
     */
    public function confirmStepUp(
        User $user,
        string $credential,
        string $ipAddress = '127.0.0.1',
        ?Security $security = null,
    ): bool {
        $trimmed = trim($credential);
        if ($trimmed === '') {
            return false;
        }

        $row = $this->db->table('users')
            ->select('password_hash', 'totp_enabled')
            ->where('id', $user->id)
            ->first();

        if ($row === null) {
            return false;
        }

        $sec = $security ?? new Security($this->db, $this->config);
        $rateKey = 'u:' . $user->id . ':' . $ipAddress;
        $limit = $sec->checkRateLimit('admin_stepup', $rateKey);
        if (!$limit['allowed']) {
            $this->recordAudit($user->id, 'auth.step_up_throttled', 'user', $user->id, [
                'retry_after' => $limit['retry_after'],
            ], $ipAddress);
            return false;
        }

        $verified = false;
        $hash = (string) ($row['password_hash'] ?? '');
        if ($hash !== '' && password_verify($trimmed, $hash)) {
            $verified = true;
        } elseif (!empty($row['totp_enabled'])) {
            if ($sec->verifyUserTotp($user->id, $trimmed) || $sec->verifyAndConsumeRecoveryCode($user->id, $trimmed)) {
                $verified = true;
            }
        }

        if (!$verified) {
            $sec->hitRateLimit('admin_stepup', $rateKey);
            $this->recordAudit($user->id, 'auth.step_up_failed', 'user', $user->id, [], $ipAddress);
            return false;
        }

        $sec->clearRateLimit('admin_stepup', $rateKey);
        $this->session->set('_stepup_at', time());
        $this->recordAudit($user->id, 'auth.step_up_confirmed', 'user', $user->id, [], $ipAddress);

        return true;
    }

    /**
     * Enforces step-up re-authentication on sensitive administrative actions (backup, update, token ops).
     * Returns null when authorized, or a fail-closed 403/redirect Response otherwise.
     */
    public function enforceStepUp(Request $request, string $redirectPath, string $actionLabel): ?Response
    {
        if ($this->hasRecentStepUp(600)) {
            return null;
        }

        $user = $this->user();
        if ($user === null) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => 'Oturum gerekli.'], HttpStatus::UNAUTHORIZED);
            }
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $credential = trim((string) (
            $request->input('stepup_credential')
            ?? $request->input('confirm_password')
            ?? $request->input('code')
            ?? ''
        ));

        if ($credential !== '' && $this->confirmStepUp($user, $credential, $request->ip)) {
            return null;
        }

        $this->recordAudit($user->id, 'auth.step_up_required', 'security', $user->id, [
            'action' => $actionLabel,
        ], $request->ip);

        $msg = sprintf('%s işlemi için son 10 dakika içinde kimlik yeniden doğrulaması (şifre veya 2FA kodu) gereklidir.', $actionLabel);

        if ($request->wantsJson) {
            return Response::json([
                'ok' => false,
                'step_up_required' => true,
                'error' => $msg,
            ], HttpStatus::FORBIDDEN);
        }

        $this->session->flash('error', $msg);

        return Response::redirect($redirectPath, HttpStatus::SEE_OTHER);
    }

    /**
     * Logs out the current user, records an audit event, and destroys the session.
     */
    public function logout(string $ipAddress = '127.0.0.1'): void
    {
        $user = $this->user();

        if ($user !== null) {
            $this->recordAudit($user->id, 'auth.logout', 'user', $user->id, [
                'username' => $user->username,
            ], $ipAddress);
            Event::dispatch('auth.logout', $user);
        }

        $this->session->destroy();
        $this->cachedUser = null;
        $this->userResolved = true;
    }

    /**
     * Middleware that starts and commits the session cleanly around admin requests.
     *
     * @return callable(Request, callable(Request): Response): Response
     */
    public function sessionMiddleware(): callable
    {
        return function (Request $request, callable $next): Response {
            $this->resetCache();
            $this->session->start($request);

            $response = $next($request);

            return $this->session->commit($response, $request->isSecure);
        };
    }

    /**
     * Middleware that requires an authenticated admin/editor/author session.
     *
     * @return callable(Request, callable(Request): Response): Response
     */
    public function requireAuthMiddleware(): callable
    {
        return function (Request $request, callable $next): Response {
            if ($this->check()) {
                return $next($request);
            }

            if ($request->wantsJson) {
                return Response::error(
                    HttpStatus::UNAUTHORIZED,
                    'Bu işlem için oturum açmanız gerekiyor.',
                    true,
                );
            }

            $this->session->flash('error', 'Devam etmek için lütfen giriş yapın.');

            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        };
    }

    /**
     * Middleware that enforces CSRF token verification on all state-changing HTTP methods.
     *
     * @return callable(Request, callable(Request): Response): Response
     */
    public function requireCsrfMiddleware(): callable
    {
        return function (Request $request, callable $next): Response {
            if ($request->method->isSafe()) {
                return $next($request);
            }

            $submitted = (string) ($request->input('_csrf') ?? $request->header('x-csrf-token') ?? '');
            if ($this->session->verifyCsrf($submitted)) {
                return $next($request);
            }

            return Response::error(
                HttpStatus::FORBIDDEN,
                'Güvenlik doğrulaması (CSRF) başarısız. Sayfayı yenileyip tekrar deneyin.',
                $request->wantsJson,
            );
        };
    }

    /**
     * Middleware enforcing a minimum UserRole level.
     *
     * @return callable(Request, callable(Request): Response): Response
     */
    public function requireRoleMiddleware(UserRole $minimumRole): callable
    {
        return function (Request $request, callable $next) use ($minimumRole): Response {
            $user = $this->user();
            if ($user === null) {
                return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
            }

            if (!$user->role->isAtLeast($minimumRole)) {
                return Response::error(
                    HttpStatus::FORBIDDEN,
                    'Bu işlem için yetkiniz bulunmuyor.',
                    $request->wantsJson,
                );
            }

            return $next($request);
        };
    }

    /**
     * Writes an entry into audit_logs safely via AuditLogger (redacted + correlation ID)
     * without interrupting auth flows if DB is unavailable.
     *
     * @param array<string, mixed> $details
     */
    public function recordAudit(
        ?int $userId,
        string $action,
        ?string $entityType,
        ?int $entityId,
        array $details,
        string $ipAddress,
        ?string $correlationId = null,
    ): void {
        $this->auditLogger->record($userId, $action, $entityType, $entityId, $details, $ipAddress, $correlationId);
    }
}
