<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Auth\User;
use Core\Database;
use Core\Enums\PostStatus;
use Core\Enums\UserRole;

/**
 * Result object for authorization evaluation.
 */
final readonly class AuthorizationResult
{
    public function __construct(
        public bool $allowed,
        public string $reason = '',
        public string $code = 'OK',
    ) {}

    public static function allow(string $reason = 'İşleme izin verildi.'): self
    {
        return new self(true, $reason, 'OK');
    }

    public static function deny(string $reason, string $code = 'FORBIDDEN'): self
    {
        return new self(false, $reason, $code);
    }
}

/**
 * Exception thrown when an action violates authorization policy.
 */
class AuthorizationException extends \RuntimeException
{
    public function __construct(
        string $message = 'Bu işlem için yetkiniz bulunmuyor.',
        public readonly string $errorCode = 'FORBIDDEN',
        int $statusCode = 403,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}

/**
 * Centralized Role-Based Access Control and Ownership Policy.
 * Contract: AuthorizationPolicy::decide(actor, action, resource, context) -> AuthorizationResult
 */
final class AuthorizationPolicy
{
    public function __construct(
        private readonly ?Database $db = null,
    ) {}

    /**
     * Decides whether an actor is authorized to perform an action on a given resource.
     *
     * @param User|array<string, mixed>|int|null $actor
     * @param array<string, mixed> $context
     */
    public function decide(
        User|array|int|null $actor,
        string $action,
        mixed $resource = null,
        array $context = [],
    ): AuthorizationResult {
        $user = $this->resolveActor($actor);

        // Publicly accessible action: reading published posts
        if ($action === 'post.view' && is_array($resource) && (($resource['status'] ?? '') === PostStatus::PUBLISHED->value)) {
            return AuthorizationResult::allow('Yayındaki içerikler herkese açıktır.');
        }

        if ($user === null) {
            return AuthorizationResult::deny('İşlem için geçerli bir oturum veya token gereklidir.', 'UNAUTHENTICATED');
        }

        // Admins hold unrestricted authority across administrative actions
        if ($user->role === UserRole::ADMIN) {
            return AuthorizationResult::allow('Yönetici tam yetkilidir.');
        }

        return match ($action) {
            'post.create' => $this->decidePostCreate($user, $resource, $context),
            'post.view' => $this->decidePostView($user, $resource, $context),
            'post.edit' => $this->decidePostEdit($user, $resource, $context),
            'post.publish' => $this->decidePostPublish($user, $resource, $context),
            'post.schedule' => $this->decidePostSchedule($user, $resource, $context),
            'post.trash' => $this->decidePostTrash($user, $resource, $context),
            'post.restore' => $this->decidePostRestore($user, $resource, $context),
            'post.delete' => $this->decidePostDelete($user, $resource, $context),
            'content.manage_others' => $user->role->canPublish()
                ? AuthorizationResult::allow('Editörler tüm yazarların içeriğini görebilir ve yönetebilir.')
                : AuthorizationResult::deny('Yazarlar yalnızca kendi içeriklerini görebilir.', 'OWN_CONTENT_ONLY'),
            'post.bypass_lock' => $this->decidePostBypassLock($user, $resource),
            'media.manage' => $user->role->canPublish()
                ? AuthorizationResult::allow('Editörler medya kitaplığını düzenleyebilir.')
                : AuthorizationResult::deny('Medya düzenleme ve silme editör yetkisi gerektirir.', 'EDITOR_REQUIRED'),
            'taxonomy.manage' => $user->role->canPublish()
                ? AuthorizationResult::allow('Editörler kategori ve etiket yönetebilir.')
                : AuthorizationResult::deny('Kategori ve etiket yönetimi editör yetkisi gerektirir.', 'EDITOR_REQUIRED'),
            'settings.manage' => AuthorizationResult::deny('Yalnızca yöneticiler sistem ayarlarını yönetebilir.', 'ADMIN_REQUIRED'),
            'users.manage' => AuthorizationResult::deny('Yalnızca yöneticiler kullanıcıları yönetebilir.', 'ADMIN_REQUIRED'),
            default => AuthorizationResult::deny(sprintf('Bilinmeyen veya yetkilendirilmemiş işlem: %s', $action), 'ACTION_UNKNOWN'),
        };
    }

    /**
     * Convenience method returning boolean allow/deny.
     *
     * @param User|array<string, mixed>|int|null $actor
     * @param array<string, mixed> $context
     */
    public function can(User|array|int|null $actor, string $action, mixed $resource = null, array $context = []): bool
    {
        return $this->decide($actor, $action, $resource, $context)->allowed;
    }

    /**
     * Asserts permission and throws AuthorizationException on deny.
     *
     * @param User|array<string, mixed>|int|null $actor
     * @param array<string, mixed> $context
     * @throws AuthorizationException
     */
    public function assertCan(User|array|int|null $actor, string $action, mixed $resource = null, array $context = []): void
    {
        $result = $this->decide($actor, $action, $resource, $context);
        if (!$result->allowed) {
            throw new AuthorizationException($result->reason, $result->code);
        }
    }

    /**
     * Reading a locked (paywalled) post in full: its own author (admins are allowed earlier).
     */
    private function decidePostBypassLock(User $user, mixed $resource): AuthorizationResult
    {
        if (is_array($resource) && (int) ($resource['author_id'] ?? 0) === $user->id && $user->id > 0) {
            return AuthorizationResult::allow('Yazar kendi kilitli içeriğini görebilir.');
        }

        return AuthorizationResult::deny('Kilitli içeriği yalnızca yazarı veya yönetici görebilir.', 'LOCKED_CONTENT');
    }

    /**
     * @param mixed $resource Post type ('post'|'page') or post array
     * @param array<string, mixed> $context
     */
    private function decidePostCreate(User $user, mixed $resource, array $context): AuthorizationResult
    {
        $rawType = is_string($resource) ? $resource : (is_array($resource) ? (string) ($resource['type'] ?? 'post') : 'post');
        $postType = \Core\Enums\PostType::fromString($rawType);

        if ($user->role === UserRole::AUTHOR && $postType === \Core\Enums\PostType::PAGE) {
            return AuthorizationResult::deny(
                'Yazarlar statik sayfa oluşturamaz; bu işlem editör veya yönetici yetkisi gerektirir.',
                'PAGE_CREATION_RESTRICTED',
            );
        }

        return AuthorizationResult::allow('İçerik oluşturma izni verildi.');
    }

    /**
     * @param mixed $resource Post data array or null
     * @param array<string, mixed> $context
     */
    private function decidePostView(User $user, mixed $resource, array $context): AuthorizationResult
    {
        if ($resource === null) {
            return AuthorizationResult::allow('Liste görünümü izinli.');
        }

        if (!is_array($resource)) {
            return AuthorizationResult::allow('İçerik görünümü izinli.');
        }

        $status = (string) ($resource['status'] ?? PostStatus::DRAFT->value);
        if ($status === PostStatus::PUBLISHED->value) {
            return AuthorizationResult::allow('Yayındaki içerikler görüntülenebilir.');
        }

        if ($user->role->isAtLeast(UserRole::EDITOR)) {
            return AuthorizationResult::allow('Editör tüm taslak ve inceleme içeriklerini görüntüleyebilir.');
        }

        $authorId = (int) ($resource['author_id'] ?? 0);
        if ($authorId === $user->id) {
            return AuthorizationResult::allow('Yazar kendi taslak içeriğini görüntüleyebilir.');
        }

        return AuthorizationResult::deny(
            'Başka bir yazarın yayında olmayan taslak içeriğine erişim yetkiniz yok.',
            'IDOR_POST_VIEW',
        );
    }

    /**
     * @param mixed $resource Post data array
     * @param array<string, mixed> $context
     */
    private function decidePostEdit(User $user, mixed $resource, array $context): AuthorizationResult
    {
        if (!is_array($resource)) {
            return AuthorizationResult::deny('Düzenlenecek içerik bulunamadı.', 'RESOURCE_INVALID');
        }

        if ($user->role->isAtLeast(UserRole::EDITOR)) {
            return AuthorizationResult::allow('Editör tüm içerikleri düzenleyebilir.');
        }

        $authorId = (int) ($resource['author_id'] ?? 0);
        if ($authorId !== $user->id) {
            return AuthorizationResult::deny(
                'Başka bir yazarın içeriğini düzenleme yetkiniz yok.',
                'IDOR_POST_EDIT',
            );
        }

        $status = (string) ($resource['status'] ?? PostStatus::DRAFT->value);
        if ($status === PostStatus::TRASH->value) {
            return AuthorizationResult::deny(
                'Çöp kutusundaki içerikler doğrudan düzenlenemez; önce geri yüklenmelidir.',
                'POST_IN_TRASH',
            );
        }

        if ($user->role === UserRole::AUTHOR && ($status === PostStatus::PUBLISHED->value || $status === PostStatus::SCHEDULED->value)) {
            return AuthorizationResult::deny(
                'Yazarlar yayındaki veya zamanlanmış içerikleri doğrudan düzenleyemez; değişiklik için editör onayı gereklidir.',
                'AUTHOR_EDIT_PUBLISHED_FORBIDDEN',
            );
        }

        return AuthorizationResult::allow('Yazar kendi içeriğini düzenleyebilir.');
    }

    /**
     * @param mixed $resource Post data array or null
     * @param array<string, mixed> $context
     */
    private function decidePostPublish(User $user, mixed $resource, array $context): AuthorizationResult
    {
        if ($user->role->canPublish()) {
            return AuthorizationResult::allow('İçerik yayınlama yetkisi onaylandı.');
        }

        return AuthorizationResult::deny(
            'Yazarlar doğrudan içerik yayınlayamaz; editör veya yönetici onayı gereklidir.',
            'PUBLISH_FORBIDDEN',
        );
    }

    /**
     * @param mixed $resource Post data array or null
     * @param array<string, mixed> $context
     */
    private function decidePostSchedule(User $user, mixed $resource, array $context): AuthorizationResult
    {
        if ($user->role->canPublish()) {
            return AuthorizationResult::allow('İçerik zamanlama yetkisi onaylandı.');
        }

        return AuthorizationResult::deny(
            'Yazarlar içerik zamanlayamaz; editör veya yönetici yetkisi gereklidir.',
            'SCHEDULE_FORBIDDEN',
        );
    }

    /**
     * @param mixed $resource Post data array
     * @param array<string, mixed> $context
     */
    private function decidePostTrash(User $user, mixed $resource, array $context): AuthorizationResult
    {
        if (!is_array($resource)) {
            return AuthorizationResult::deny('İçerik bilgisi bulunamadı.', 'RESOURCE_INVALID');
        }

        if ($user->role->isAtLeast(UserRole::EDITOR)) {
            return AuthorizationResult::allow('Editör içerikleri çöpe taşıyabilir.');
        }

        $authorId = (int) ($resource['author_id'] ?? 0);
        if ($authorId !== $user->id) {
            return AuthorizationResult::deny(
                'Başka bir yazarın içeriğini çöpe taşıma yetkiniz yok.',
                'IDOR_POST_TRASH',
            );
        }

        $status = (string) ($resource['status'] ?? PostStatus::DRAFT->value);
        if ($status === PostStatus::PUBLISHED->value || $status === PostStatus::SCHEDULED->value) {
            return AuthorizationResult::deny(
                'Yazarlar yayındaki veya zamanlanmış içerikleri çöpe taşıyamaz; bu işlem için editör yetkisi gerekir.',
                'TRASH_PUBLISHED_FORBIDDEN',
            );
        }

        return AuthorizationResult::allow('Yazar kendi taslağını çöpe taşıyabilir.');
    }

    /**
     * @param mixed $resource Post data array
     * @param array<string, mixed> $context
     */
    private function decidePostRestore(User $user, mixed $resource, array $context): AuthorizationResult
    {
        if (!is_array($resource)) {
            return AuthorizationResult::deny('İçerik bilgisi bulunamadı.', 'RESOURCE_INVALID');
        }

        if ($user->role->isAtLeast(UserRole::EDITOR)) {
            return AuthorizationResult::allow('Editör içerikleri geri yükleyebilir.');
        }

        $authorId = (int) ($resource['author_id'] ?? 0);
        if ($authorId !== $user->id) {
            return AuthorizationResult::deny(
                'Başka bir yazarın çöp kutusundaki içeriğini geri yükleme yetkiniz yok.',
                'IDOR_POST_RESTORE',
            );
        }

        return AuthorizationResult::allow('Yazar kendi çöp kutusundaki taslağını geri yükleyebilir.');
    }

    /**
     * @param mixed $resource Post data array or null
     * @param array<string, mixed> $context
     */
    private function decidePostDelete(User $user, mixed $resource, array $context): AuthorizationResult
    {
        if ($user->role === UserRole::ADMIN) {
            return AuthorizationResult::allow('Yönetici kalıcı olarak silebilir.');
        }

        return AuthorizationResult::deny(
            'Kalıcı silme işlemi yalnızca yönetici (admin) tarafından yapılabilir.',
            'DELETE_ADMIN_ONLY',
        );
    }

    /**
     * @param User|array<string, mixed>|int|null $actor
     */
    private function resolveActor(User|array|int|null $actor): ?User
    {
        if ($actor instanceof User) {
            return $actor;
        }

        if (is_array($actor)) {
            return User::fromRow($actor);
        }

        if (is_int($actor) && $actor > 0 && $this->db !== null) {
            $row = $this->db->table('users')
                ->select('id', 'username', 'email', 'display_name', 'role', 'bio', 'avatar_url', 'totp_enabled', 'last_login_at', 'created_at')
                ->where('id', $actor)
                ->first();

            return $row !== null ? User::fromRow($row) : null;
        }

        return null;
    }
}
