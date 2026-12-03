<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Auth;
use Core\Auth\User;
use Core\Database;
use Core\Enums\PostStatus;
use Core\Enums\UserRole;
use Core\Event;
use Core\Security\AuthorizationPolicy;
use InvalidArgumentException;

/**
 * Exception thrown when a requested post status transition is forbidden or invalid.
 */
class PublicationException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode = 'PUBLICATION_ERROR',
        int $statusCode = 403,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}

/**
 * Editorial Workflow & Publication State Machine Service.
 * Contract: PublicationService::transition(actor, id, expectedVersion, target)
 */
final class PublicationService
{
    public function __construct(
        private readonly Database $db,
        private readonly PostRepository $posts,
        private readonly AuthorizationPolicy $policy,
        private readonly ?Auth $auth = null,
    ) {}

    /**
     * Checks if a post status transition is permitted for the given actor.
     *
     * @param User|array<string, mixed>|int|null $actor
     * @param array<string, mixed>|null $post
     */
    public function canTransition(
        User|array|int|null $actor,
        PostStatus|string $from,
        PostStatus|string $to,
        ?array $post = null,
    ): bool {
        try {
            $this->assertCanTransition($actor, $from, $to, $post);
            return true;
        } catch (PublicationException) {
            return false;
        }
    }

    /**
     * Enforces the status transition rules and throws PublicationException on violation.
     *
     * @param User|array<string, mixed>|int|null $actor
     * @param array<string, mixed>|null $post
     * @throws PublicationException
     */
    public function assertCanTransition(
        User|array|int|null $actor,
        PostStatus|string $from,
        PostStatus|string $to,
        ?array $post = null,
    ): void {
        $user = $this->resolveActor($actor);
        if ($user === null) {
            throw new PublicationException('Durum geçişi için kimlik doğrulaması zorunludur.', 'UNAUTHENTICATED');
        }

        $fromStatus = is_string($from) ? PostStatus::fromString($from) : $from;
        $toStatus = is_string($to) ? PostStatus::fromString($to) : $to;

        // Authors cannot modify, unpublish, or tamper with live published or scheduled content
        if ($user->role === UserRole::AUTHOR && ($fromStatus === PostStatus::PUBLISHED || $fromStatus === PostStatus::SCHEDULED)) {
            throw new PublicationException(
                'Yazarlar yayındaki veya zamanlanmış içerikler üzerinde doğrudan değişiklik yapamaz.',
                'AUTHOR_CANNOT_MODIFY_PUBLISHED',
            );
        }

        if ($fromStatus === $toStatus) {
            return;
        }

        // Author status transition rules
        if ($user->role === UserRole::AUTHOR) {
            // Authors cannot target PUBLISHED or SCHEDULED
            if ($toStatus === PostStatus::PUBLISHED) {
                throw new PublicationException(
                    'Yazarlar doğrudan içerik yayınlayamaz. İncelemeye göndermek için durumu "İnceleme Bekliyor" (pending_review) yapınız.',
                    'AUTHOR_CANNOT_PUBLISH',
                );
            }

            if ($toStatus === PostStatus::SCHEDULED) {
                throw new PublicationException(
                    'Yazarlar içerik zamanlayamaz; bu işlem editör veya yönetici onayı gerektirir.',
                    'AUTHOR_CANNOT_SCHEDULE',
                );
            }

            // Authors cannot unpublish or modify already published or scheduled content
            if ($fromStatus === PostStatus::PUBLISHED) {
                throw new PublicationException(
                    'Yazarlar yayındaki bir içeriğin durumunu değiştiremez; geri çekme işlemi için editör ile iletişime geçiniz.',
                    'AUTHOR_CANNOT_UNPUBLISH',
                );
            }

            if ($fromStatus === PostStatus::SCHEDULED) {
                throw new PublicationException(
                    'Yazarlar zamanlanmış bir içeriğin durumunu değiştiremez.',
                    'AUTHOR_CANNOT_MODIFY_SCHEDULED',
                );
            }

            // Permitted author transitions:
            // DRAFT -> PENDING_REVIEW, TRASH
            // PENDING_REVIEW -> DRAFT, TRASH
            // TRASH -> DRAFT
            $allowedForAuthor = match ($fromStatus) {
                PostStatus::DRAFT => in_array($toStatus, [PostStatus::PENDING_REVIEW, PostStatus::TRASH], true),
                PostStatus::PENDING_REVIEW => in_array($toStatus, [PostStatus::DRAFT, PostStatus::TRASH], true),
                PostStatus::TRASH => $toStatus === PostStatus::DRAFT,
                default => false,
            };

            if (!$allowedForAuthor) {
                throw new PublicationException(
                    sprintf('Yazarlar için "%s" durumundan "%s" durumuna geçişe izin verilmez.', $fromStatus->label(), $toStatus->label()),
                    'INVALID_AUTHOR_TRANSITION',
                );
            }

            // Author ownership check
            if ($post !== null && (int) ($post['author_id'] ?? 0) !== $user->id) {
                throw new PublicationException('Yalnızca kendi içeriklerinizin durumunu değiştirebilirsiniz.', 'IDOR_VIOLATION');
            }

            return;
        }

        // Editor and Admin have authority across all editorial status transitions
        if ($user->role->isAtLeast(UserRole::EDITOR)) {
            return;
        }

        throw new PublicationException('Yetkisiz durum geçişi.', 'FORBIDDEN');
    }

    /**
     * Determines and validates the target status when creating a new post.
     *
     * @param User|array<string, mixed>|int|null $actor
     * @throws PublicationException|InvalidArgumentException
     */
    public function prepareStatusForCreation(User|array|int|null $actor, ?string $requestedStatus): PostStatus
    {
        $user = $this->resolveActor($actor);
        if ($user === null) {
            throw new PublicationException('İçerik oluşturmak için oturum açmalısınız.', 'UNAUTHENTICATED');
        }

        if ($requestedStatus === null || trim($requestedStatus) === '') {
            return PostStatus::DRAFT;
        }

        $target = PostStatus::tryFromString($requestedStatus);
        if ($target === null) {
            throw new InvalidArgumentException(
                sprintf('Geçersiz içerik durumu: "%s". Geçerli durumlar: draft, pending_review, published, scheduled, trash.', $requestedStatus),
                422,
            );
        }

        if ($target === PostStatus::TRASH) {
            throw new PublicationException('Yeni içerik doğrudan çöp kutusunda oluşturulamaz.', 'INVALID_INITIAL_STATUS');
        }

        if ($user->role === UserRole::AUTHOR) {
            if ($target === PostStatus::PUBLISHED) {
                throw new PublicationException(
                    'Yazarlar doğrudan içerik yayınlayamaz; "draft" veya "pending_review" seçilmelidir.',
                    'AUTHOR_CANNOT_PUBLISH',
                );
            }
            if ($target === PostStatus::SCHEDULED) {
                throw new PublicationException(
                    'Yazarlar içerik zamanlayamaz; "draft" veya "pending_review" seçilmelidir.',
                    'AUTHOR_CANNOT_SCHEDULE',
                );
            }
        }

        return $target;
    }

    /**
     * Validates and normalizes the target status when updating an existing post.
     *
     * @param User|array<string, mixed>|int|null $actor
     * @param array<string, mixed>|null $post
     * @throws PublicationException|InvalidArgumentException
     */
    public function prepareStatusForUpdate(
        User|array|int|null $actor,
        PostStatus|string $currentStatus,
        ?string $requestedStatus,
        ?array $post = null,
    ): PostStatus {
        $from = is_string($currentStatus) ? PostStatus::fromString($currentStatus) : $currentStatus;

        if ($requestedStatus === null || trim($requestedStatus) === '') {
            $to = $from;
        } else {
            $to = PostStatus::tryFromString($requestedStatus);
            if ($to === null) {
                throw new InvalidArgumentException(
                    sprintf('Geçersiz içerik durumu: "%s". Geçerli durumlar: draft, pending_review, published, scheduled, trash.', $requestedStatus),
                    422,
                );
            }
        }

        $this->assertCanTransition($actor, $from, $to, $post);

        return $to;
    }

    /**
     * Performs a state machine transition on a post with optional optimistic concurrency version check.
     * Contract: PublicationService::transition(actor, id, expectedVersion, target)
     * Supports both (actor, id, target, expectedVersion) and (actor, id, expectedVersion, target).
     *
     * @param User|array<string, mixed>|int|null $actor
     * @return array<string, mixed> The updated post record
     * @throws PublicationException|InvalidArgumentException
     */
    public function transition(
        User|array|int|null $actor,
        int $postId,
        PostStatus|string|null $param3,
        PostStatus|string|null $param4 = null,
        string $ipAddress = '127.0.0.1',
    ): array {
        $user = $this->resolveActor($actor);
        if ($user === null) {
            throw new PublicationException('Durum geçişi için kimlik doğrulaması zorunludur.', 'UNAUTHENTICATED');
        }

        // Support both transition(actor, id, target, expectedVersion) and transition(actor, id, expectedVersion, target)
        $targetCandidate = null;
        $expectedVersion = null;

        if ($param3 instanceof PostStatus || ($param3 !== null && PostStatus::tryFromString((string) $param3) !== null && ($param4 === null || PostStatus::tryFromString((string) $param4) === null))) {
            $targetCandidate = $param3;
            $expectedVersion = is_string($param4) ? $param4 : null;
        } elseif ($param4 instanceof PostStatus || ($param4 !== null && PostStatus::tryFromString((string) $param4) !== null)) {
            $targetCandidate = $param4;
            $expectedVersion = is_string($param3) ? $param3 : null;
        } else {
            $targetCandidate = $param3;
            $expectedVersion = is_string($param4) ? $param4 : null;
        }

        $post = $this->posts->findById($postId);
        if ($post === null) {
            throw new InvalidArgumentException(sprintf('Post #%d bulunamadı.', $postId));
        }

        if ($expectedVersion !== null && trim($expectedVersion) !== '') {
            $currentVersion = (string) ($post['updated_at'] ?? '');
            if ($currentVersion !== '' && $currentVersion !== $expectedVersion) {
                throw new PublicationException(
                    'İçerik başka bir oturumda güncellenmiş (sürüm çakışması). Lütfen sayfayı yenileyip tekrar deneyin.',
                    'CONCURRENCY_CONFLICT',
                );
            }
        }

        $from = PostStatus::fromString((string) $post['status']);
        $to = $targetCandidate instanceof PostStatus ? $targetCandidate : PostStatus::tryFromString((string) $targetCandidate);
        if ($to === null) {
            throw new InvalidArgumentException(sprintf('Geçersiz hedef durum: "%s".', (string) $targetCandidate), 422);
        }

        $this->assertCanTransition($user, $from, $to, $post);

        $now = gmdate('Y-m-d H:i:s');
        $updates = [
            'status' => $to->value,
            'updated_at' => $now,
        ];

        if ($to === PostStatus::PUBLISHED && empty($post['published_at'])) {
            $updates['published_at'] = $now;
        }

        $this->db->table('posts')->where('id', $postId)->update($updates);
        $updated = $this->posts->findById($postId) ?? array_merge($post, $updates);

        if ($this->auth !== null) {
            $this->auth->recordAudit(
                $user->id,
                'post.transition',
                (string) ($post['type'] ?? 'post'),
                $postId,
                [
                    'from' => $from->value,
                    'to' => $to->value,
                    'slug' => $updated['slug'] ?? '',
                ],
                $ipAddress !== '' ? $ipAddress : '127.0.0.1',
            );
        }

        Event::dispatch('post.status_changed', $updated, $from->value, $to->value);

        if ($from !== PostStatus::PUBLISHED && $to === PostStatus::PUBLISHED) {
            Event::dispatch('post.published', $updated, 'transition');
        }

        return $updated;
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

        if (is_int($actor) && $actor > 0) {
            $row = $this->db->table('users')
                ->select('id', 'username', 'email', 'display_name', 'role', 'bio', 'avatar_url', 'totp_enabled', 'last_login_at', 'created_at')
                ->where('id', $actor)
                ->first();

            return $row !== null ? User::fromRow($row) : null;
        }

        return null;
    }
}
