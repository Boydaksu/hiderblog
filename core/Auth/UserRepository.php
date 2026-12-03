<?php

declare(strict_types=1);

namespace Core\Auth;

use Core\Database;
use Core\Enums\UserRole;
use Core\Installer;
use Core\Support\Slugger;

/**
 * Kullanıcı hesapları, rol güncellemeleri ve yazar profili veritabanı deposu.
 */
final class UserRepository
{
    public const int MIN_PASSWORD_LENGTH = 12;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        return $this->db->fetchAll(
            'SELECT id, username, email, display_name, role, bio, avatar_url, social_links, author_slug, totp_enabled, last_login_at, created_at
             FROM users
             ORDER BY id ASC'
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        return $this->db->fetchOne(
            'SELECT id, username, email, display_name, role, bio, avatar_url, social_links, author_slug, totp_enabled, last_login_at, created_at
             FROM users
             WHERE id = ?
             LIMIT 1',
            [$id]
        );
    }

    public function countAdmins(): int
    {
        return (int) $this->db->fetchColumn("SELECT COUNT(*) FROM users WHERE role = 'admin'");
    }

    public function verifyPassword(int $id, string $password): bool
    {
        if ($id <= 0 || $password === '') {
            return false;
        }
        $hash = $this->db->fetchColumn('SELECT password_hash FROM users WHERE id = ? LIMIT 1', [$id]);
        if (!is_string($hash) || $hash === '') {
            return false;
        }

        return password_verify($password, $hash);
    }

    public function existsByUsername(string $username, ?int $excludeId = null): bool
    {
        if ($excludeId !== null) {
            return (int) $this->db->fetchColumn(
                'SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?) AND id != ?',
                [$username, $excludeId]
            ) > 0;
        }

        return (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM users WHERE LOWER(username) = LOWER(?)',
            [$username]
        ) > 0;
    }

    public function existsByEmail(string $email, ?int $excludeId = null): bool
    {
        if ($excludeId !== null) {
            return (int) $this->db->fetchColumn(
                'SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(?) AND id != ?',
                [$email, $excludeId]
            ) > 0;
        }

        return (int) $this->db->fetchColumn(
            'SELECT COUNT(*) FROM users WHERE LOWER(email) = LOWER(?)',
            [$email]
        ) > 0;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $username = $this->validateUsername((string) ($data['username'] ?? ''));
        $email = $this->validateEmail((string) ($data['email'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $this->validatePassword($password);

        if ($this->existsByUsername($username)) {
            throw new \InvalidArgumentException('Bu kullanıcı adı zaten kullanılıyor.');
        }
        if ($this->existsByEmail($email)) {
            throw new \InvalidArgumentException('Bu e-posta adresi zaten kayıtlı.');
        }

        $displayName = trim((string) ($data['display_name'] ?? ''));
        $displayName = $displayName !== '' ? mb_substr($displayName, 0, 120) : $username;

        $role = UserRole::fromString((string) ($data['role'] ?? 'author'));
        $bio = $this->sanitizeBio((string) ($data['bio'] ?? ''));
        $avatarUrl = self::sanitizeAvatarUrl((string) ($data['avatar_url'] ?? ''));
        $socialJson = self::parseSocialLinks((string) ($data['social_links'] ?? ''));
        $authorSlug = $this->uniqueAuthorSlug((string) ($data['author_slug'] ?? ''), $displayName ?: $username);

        return $this->db->insert('users', [
            'username' => $username,
            'email' => $email,
            'password_hash' => Installer::hashPassword($password),
            'display_name' => $displayName,
            'role' => $role->value,
            'bio' => $bio,
            'avatar_url' => $avatarUrl,
            'social_links' => $socialJson,
            'author_slug' => $authorSlug,
            'totp_enabled' => 0,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            throw new \RuntimeException('Kullanıcı bulunamadı.');
        }

        $fields = [];

        if (array_key_exists('username', $data)) {
            $username = $this->validateUsername((string) $data['username']);
            if ($this->existsByUsername($username, $id)) {
                throw new \InvalidArgumentException('Bu kullanıcı adı başka bir hesapta kullanılıyor.');
            }
            $fields['username'] = $username;
        }

        if (array_key_exists('email', $data)) {
            $email = $this->validateEmail((string) $data['email']);
            if ($this->existsByEmail($email, $id)) {
                throw new \InvalidArgumentException('Bu e-posta adresi başka bir hesapta kayıtlı.');
            }
            $fields['email'] = $email;
        }

        if (array_key_exists('display_name', $data)) {
            $displayName = trim((string) $data['display_name']);
            $fields['display_name'] = $displayName !== '' ? mb_substr($displayName, 0, 120) : (string) ($fields['username'] ?? $existing['username']);
        }

        if (array_key_exists('role', $data)) {
            $newRole = UserRole::fromString((string) $data['role']);
            if ((string) ($existing['role'] ?? '') === UserRole::ADMIN->value && $newRole !== UserRole::ADMIN && $this->countAdmins() <= 1) {
                throw new \InvalidArgumentException('Sistemdeki son yöneticinin rolü düşürülemez.');
            }
            $fields['role'] = $newRole->value;
        }

        if (array_key_exists('bio', $data)) {
            $fields['bio'] = $this->sanitizeBio((string) $data['bio']);
        }

        if (array_key_exists('avatar_url', $data)) {
            $fields['avatar_url'] = self::sanitizeAvatarUrl((string) $data['avatar_url']);
        }

        if (array_key_exists('social_links', $data)) {
            $fields['social_links'] = self::parseSocialLinks((string) $data['social_links']);
        }

        if (array_key_exists('author_slug', $data)) {
            $seed = (string) ($fields['display_name'] ?? $existing['display_name'] ?? $existing['username']);
            $fields['author_slug'] = $this->uniqueAuthorSlug((string) $data['author_slug'], $seed, $id);
        }

        if (isset($data['password']) && (string) $data['password'] !== '') {
            $password = (string) $data['password'];
            $this->validatePassword($password);
            $fields['password_hash'] = Installer::hashPassword($password);
        }

        if ($fields === []) {
            return;
        }

        $sets = [];
        $params = [];
        foreach ($fields as $col => $val) {
            $sets[] = "{$col} = ?";
            $params[] = $val;
        }
        $params[] = $id;

        $this->db->execute('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    }

    public function delete(int $id, ?int $reassignPostsToId = null): void
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            throw new \RuntimeException('Kullanıcı bulunamadı.');
        }

        if ((string) ($existing['role'] ?? '') === UserRole::ADMIN->value && $this->countAdmins() <= 1) {
            throw new \InvalidArgumentException('Sistemdeki son yönetici hesabı silinemez.');
        }

        $this->db->transaction(function () use ($id, $reassignPostsToId): void {
            if ($reassignPostsToId !== null && $reassignPostsToId > 0 && $reassignPostsToId !== $id) {
                $this->db->execute('UPDATE posts SET author_id = ? WHERE author_id = ?', [$reassignPostsToId, $id]);
            }
            $this->db->execute(
                'DELETE FROM settings WHERE setting_key IN (?, ?, ?, ?)',
                [
                    'totp_recovery_u_' . $id,
                    'totp_last_step_u_' . $id,
                    'auth_pw_reset_u_' . $id,
                    'auth_epoch_u_' . $id,
                ]
            );
            $this->db->execute('DELETE FROM users WHERE id = ?', [$id]);
        });
    }

    /**
     * Satır bazlı ("Etiket | https://..." veya "https://...") veya JSON sosyal bağlantı listesini güvenli JSON'a çevirir.
     */
    public static function parseSocialLinks(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '[]';
        }

        if (str_starts_with($raw, '[')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $clean = [];
                foreach ($decoded as $item) {
                    if (is_string($item) && self::isSafeHttpUrl($item)) {
                        $host = (string) (parse_url($item, PHP_URL_HOST) ?? 'Bağlantı');
                        $clean[] = ['label' => $host, 'url' => $item];
                    } elseif (is_array($item) && isset($item['url']) && is_string($item['url']) && self::isSafeHttpUrl($item['url'])) {
                        $label = trim((string) ($item['label'] ?? ''));
                        if ($label === '') {
                            $label = (string) (parse_url($item['url'], PHP_URL_HOST) ?? 'Bağlantı');
                        }
                        $clean[] = ['label' => mb_substr($label, 0, 50), 'url' => $item['url']];
                    }
                    if (count($clean) >= 10) {
                        break;
                    }
                }
                return (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        $lines = preg_split('/\r?\n/', $raw) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $label = '';
            $url = $line;
            if (str_contains($line, '|')) {
                [$left, $right] = explode('|', $line, 2);
                $label = trim($left);
                $url = trim($right);
            }
            if (!self::isSafeHttpUrl($url)) {
                continue;
            }
            if ($label === '') {
                $label = (string) (parse_url($url, PHP_URL_HOST) ?? 'Bağlantı');
            }
            $out[] = ['label' => mb_substr($label, 0, 50), 'url' => $url];
            if (count($out) >= 10) {
                break;
            }
        }

        return (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function formatSocialLinksForTextarea(?string $json): string
    {
        if ($json === null || trim($json) === '') {
            return '';
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return '';
        }
        $lines = [];
        foreach ($decoded as $item) {
            if (is_string($item) && self::isSafeHttpUrl($item)) {
                $lines[] = $item;
            } elseif (is_array($item) && isset($item['url']) && is_string($item['url']) && self::isSafeHttpUrl($item['url'])) {
                $label = trim((string) ($item['label'] ?? ''));
                $lines[] = $label !== '' ? ($label . ' | ' . $item['url']) : $item['url'];
            }
        }

        return implode("\n", $lines);
    }

    public static function sanitizeAvatarUrl(string $raw): ?string
    {
        $url = trim($raw);
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return mb_substr($url, 0, 255);
        }
        if (self::isSafeHttpUrl($url)) {
            return mb_substr($url, 0, 255);
        }

        throw new \InvalidArgumentException('Avatar URL yalnızca http(s):// veya / ile başlayan yerel yol olabilir.');
    }

    private static function isSafeHttpUrl(string $url): bool
    {
        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }
        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private function validateUsername(string $raw): string
    {
        $username = strtolower(trim($raw));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,59}$/', $username)) {
            throw new \InvalidArgumentException('Kullanıcı adı 3-60 karakter olmalı ve yalnızca küçük harf, rakam, ., _, - içerebilir.');
        }

        return $username;
    }

    private function validateEmail(string $raw): string
    {
        $email = strtolower(trim($raw));
        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Geçerli ve en fazla 190 karakterlik bir e-posta adresi girin.');
        }

        return $email;
    }

    private function validatePassword(string $password): void
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Parola en az %d karakter olmalıdır.', self::MIN_PASSWORD_LENGTH));
        }
    }

    private function sanitizeBio(string $raw): ?string
    {
        $bio = trim(strip_tags($raw));
        return $bio === '' ? null : mb_substr($bio, 0, 1000);
    }

    private function uniqueAuthorSlug(string $requested, string $fallbackSeed, ?int $excludeId = null): string
    {
        $raw = trim($requested) !== '' ? trim($requested) : $fallbackSeed;

        return Slugger::unique($raw, function (string $candidate) use ($excludeId): bool {
            if ($excludeId !== null) {
                return (int) $this->db->fetchColumn(
                    'SELECT COUNT(*) FROM users WHERE author_slug = ? AND id != ?',
                    [$candidate, $excludeId]
                ) > 0;
            }

            return (int) $this->db->fetchColumn(
                'SELECT COUNT(*) FROM users WHERE author_slug = ?',
                [$candidate]
            ) > 0;
        }, 'yazar', 80);
    }
}
