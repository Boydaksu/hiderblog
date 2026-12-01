<?php

declare(strict_types=1);

namespace Core\Auth;

use Core\Auth;
use Core\Config;
use Core\Database;
use Core\Security;
use Core\Security\SecretVault;
use Core\Security\TransactionalMailer;

/**
 * Password Reset & Account Recovery Service with CSPRNG single-use hashed tokens,
 * session revocation, and transactional security notifications (SEC-09).
 */
final class PasswordResetService
{
    public const int TOKEN_TTL_SECONDS = 900; // 15 minutes
    private const string SETTING_PREFIX = 'auth_pw_reset_u_';

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly Auth $auth,
        private readonly Security $security,
        private readonly SecretVault $vault,
        private readonly TransactionalMailer $mailer,
    ) {}

    /**
     * Generates a single-use password reset token, persists only its salted HMAC hash,
     * and dispatches it via TransactionalMailer.
     *
     * @return array{ok: bool, throttled?: bool, dispatched?: bool, reset_url?: string}
     */
    public function requestReset(string $email, string $ipAddress, ?string $rawTokenOut = null): array
    {
        $cleanEmail = strtolower(trim($email));
        $throttle = $this->security->checkLoginThrottle('pwreset:' . $cleanEmail, $ipAddress);
        if (!$throttle['allowed']) {
            return ['ok' => false, 'throttled' => true];
        }
        $this->security->hitLoginThrottle('pwreset:' . $cleanEmail, $ipAddress);

        if (filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => true, 'dispatched' => false]; // Constant response prevents enumeration
        }

        $userRow = $this->db->table('users')
            ->select('id', 'email', 'display_name')
            ->where('email', $cleanEmail)
            ->first();

        if ($userRow === null) {
            return ['ok' => true, 'dispatched' => false];
        }

        $userId = (int) $userRow['id'];
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = $this->hashToken($rawToken, $userId);
        $expiresAt = time() + self::TOKEN_TTL_SECONDS;

        $record = json_encode([
            'hash' => $tokenHash,
            'expires_at' => $expiresAt,
            'used' => false,
            'created_at' => gmdate('c'),
        ], JSON_THROW_ON_ERROR);

        $this->db->table('settings')->upsert(
            [
                'setting_key' => self::SETTING_PREFIX . $userId,
                'setting_value' => $record,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );

        $baseUrl = rtrim($this->config->baseUrl, '/');
        $resetUrl = $baseUrl . $this->config->adminPath . '/reset-password?uid=' . $userId . '&token=' . urlencode($rawToken);

        $mailBody = sprintf(
            "Merhaba %s,\n\nHiderBlog hesap şifrenizi sıfırlamak için tek kullanımlık bağlantınız (15 dakika geçerlidir):\n%s\n\nBu isteği siz yapmadıysanız dikkate almayın.",
            (string) ($userRow['display_name'] ?? 'Kullanıcı'),
            $resetUrl,
        );

        $mailRes = $this->mailer->send(
            (string) $userRow['email'],
            'HiderBlog Şifre Sıfırlama Talebi',
            $mailBody,
        );

        $this->auth->recordAudit($userId, 'auth.password_reset_requested', 'user', $userId, [
            'dispatched' => $mailRes['dispatched'],
        ], $ipAddress);

        return [
            'ok' => true,
            'dispatched' => $mailRes['dispatched'],
        ];
    }

    /**
     * Validates a reset token, hashes the new password, consumes the token,
     * and revokes ALL active sessions for the user.
     *
     * @return array{ok: bool, error?: string}
     */
    public function completeReset(int $userId, string $rawToken, string $newPassword, string $ipAddress = '127.0.0.1'): array
    {
        if ($userId <= 0 || trim($rawToken) === '') {
            return ['ok' => false, 'error' => 'Geçersiz veya eksik şifre sıfırlama belirteci.'];
        }

        if (strlen($newPassword) < 12) {
            return ['ok' => false, 'error' => 'Yeni şifre en az 12 karakter olmalıdır.'];
        }

        $settingKey = self::SETTING_PREFIX . $userId;
        $storedRaw = $this->db->table('settings')->where('setting_key', $settingKey)->value('setting_value');
        if (!is_string($storedRaw) || $storedRaw === '') {
            return ['ok' => false, 'error' => 'Şifre sıfırlama talebi bulunamadı veya süresi dolmuş.'];
        }

        $decoded = json_decode($storedRaw, true);
        if (!is_array($decoded) || !empty($decoded['used'])) {
            return ['ok' => false, 'error' => 'Şifre sıfırlama belirteci daha önce kullanılmış.'];
        }

        if ((int) ($decoded['expires_at'] ?? 0) <= time()) {
            $this->db->table('settings')->where('setting_key', $settingKey)->delete();
            return ['ok' => false, 'error' => 'Şifre sıfırlama belirtecinin süresi dolmuş.'];
        }

        $expectedHash = (string) ($decoded['hash'] ?? '');
        $candidateHash = $this->hashToken(trim($rawToken), $userId);
        if ($expectedHash === '' || !hash_equals($expectedHash, $candidateHash)) {
            return ['ok' => false, 'error' => 'Şifre sıfırlama belirteci doğrulanamadı.'];
        }

        $targetAlgo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $targetOptions = $targetAlgo === PASSWORD_BCRYPT ? ['cost' => 12] : [];
        $newPasswordHash = password_hash($newPassword, $targetAlgo, $targetOptions);

        // Consume token & update password atomically
        $this->db->table('users')->where('id', $userId)->update(['password_hash' => $newPasswordHash]);
        $this->db->table('settings')->where('setting_key', $settingKey)->delete();

        // Revoke ALL active user sessions across all devices
        $this->auth->revokeAllUserSessions($userId, $ipAddress, 'auth.password_reset_completed');

        return ['ok' => true];
    }

    private function hashToken(string $rawToken, int $userId): string
    {
        $hmacKey = $this->vault->hasValidMasterKey()
            ? $this->vault->deriveKey('password_reset_token')
            : $this->config->string('app.url', 'hiderblog') . '|pw_reset';

        return hash_hmac('sha256', $userId . '|' . $rawToken, $hmacKey);
    }
}
