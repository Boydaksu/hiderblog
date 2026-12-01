<?php

declare(strict_types=1);

namespace Core\Auth;

use Core\Enums\UserRole;

/**
 * Immutable authenticated User DTO (never carries password_hash or totp_secret).
 */
final readonly class User
{
    public function __construct(
        public int $id,
        public string $username,
        public string $email,
        public string $displayName,
        public UserRole $role,
        public ?string $bio = null,
        public ?string $avatarUrl = null,
        public bool $totpEnabled = false,
        public ?string $lastLoginAt = null,
        public ?string $createdAt = null,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            username: (string) ($row['username'] ?? ''),
            email: (string) ($row['email'] ?? ''),
            displayName: (string) ($row['display_name'] ?? ''),
            role: UserRole::fromString((string) ($row['role'] ?? 'author')),
            bio: is_string($row['bio'] ?? null) ? $row['bio'] : null,
            avatarUrl: is_string($row['avatar_url'] ?? null) ? $row['avatar_url'] : null,
            totpEnabled: (bool) ($row['totp_enabled'] ?? false),
            lastLoginAt: is_string($row['last_login_at'] ?? null) ? $row['last_login_at'] : null,
            createdAt: is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
        );
    }

    public function initials(): string
    {
        $source = trim($this->displayName !== '' ? $this->displayName : $this->username);
        $parts = preg_split('/\s+/u', $source) ?: [$source];
        $first = mb_substr($parts[0] ?? 'U', 0, 1);
        $second = isset($parts[1]) ? mb_substr($parts[1], 0, 1) : '';

        return mb_strtoupper($first . $second);
    }
}
