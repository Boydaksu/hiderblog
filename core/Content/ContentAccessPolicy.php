<?php

declare(strict_types=1);

namespace Core\Content;

use Core\App;
use Core\Auth\User;
use Core\Config;
use Core\Enums\PostStatus;
use Core\Enums\UserRole;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyFlags;

/**
 * Unified Content Access Policy across all representations (SEC-03, SEC-14):
 *  - HTML (front presentation & gate cards)
 *  - Markdown (AI bot endpoints & Accept: text/markdown)
 *  - RSS / JSON Feeds (public feed summaries)
 *  - Schema / JSON-LD (Google Paywall schema annotation)
 *  - REST API detail & list representations
 *
 * Enforces strict cache boundaries: any authorized unlock, authenticated preview,
 * or user-tailored locked representation is strictly isolated with `Cache-Control: private, no-store`.
 */
final class ContentAccessPolicy
{
    public function __construct(
        private readonly ContentLocker $locker,
        private readonly AuthorizationPolicy $authPolicy,
        private readonly Config $config,
    ) {}

    /**
     * Resolves content access level and cache scope for a post under a specific representation.
     *
     * @param array<string, mixed> $post
     * @param array{request?: ?Request, app?: ?App, actor?: ?User} $context
     */
    public function resolve(
        ?User $actor,
        array $post,
        ContentRepresentation $representation,
        array $context = [],
    ): ContentAccessDecision {
        $statusStr = (string) ($post['status'] ?? PostStatus::DRAFT->value);
        $postStatus = PostStatus::tryFromString($statusStr) ?? PostStatus::DRAFT;
        $isPublished = $postStatus === PostStatus::PUBLISHED;

        // 1. Non-published posts require explicit post.view permission
        if (!$isPublished) {
            if ($actor === null) {
                return ContentAccessDecision::deny(
                    CacheScope::NONE,
                    'post_not_published_anonymous_denied',
                );
            }

            $viewDecision = $this->authPolicy->decide($actor, 'post.view', $post);
            if (!$viewDecision->allowed) {
                return ContentAccessDecision::deny(
                    CacheScope::NONE,
                    'post_not_published_actor_unauthorized: ' . $viewDecision->reason,
                );
            }

            // Authenticated preview of non-published content: always private no-store
            return ContentAccessDecision::full(
                CacheScope::PRIVATE_NO_STORE,
                'non_published_authorized_preview',
            );
        }

        // 2. Check if post has an active lock configured
        $isLocked = $this->locker->isPostLocked($post);
        if (!$isLocked) {
            // Unlocked, published post: public access across all representations
            return ContentAccessDecision::full(
                CacheScope::PUBLIC,
                'public_published_unlocked',
            );
        }

        // 3. Post is locked — determine whether the actor or request has access
        $safety = SafetyFlags::fromConfig($this->config);
        $lockedExportsAllowed = $safety->lockedPrivateExportsAllowed();

        // 3.1 Strict fail-closed safety gate:
        // When safety.allow_locked_private_exports is false, API detail exports of locked posts
        // are unconditionally denied (HTTP 403 + Cache-Control: private, no-store) to prevent data leakage.
        if ($representation === ContentRepresentation::API_DETAIL && !$lockedExportsAllowed) {
            return ContentAccessDecision::deny(
                CacheScope::PRIVATE_NO_STORE,
                'locked_api_blocked_by_safety',
            );
        }

        $canAccess = false;
        $accessReason = 'locked_unauthorized';

        // 3.2 Check actor role (Admin or Author of the post can view full body)
        if ($actor !== null) {
            if ($actor->role === UserRole::ADMIN) {
                $canAccess = true;
                $accessReason = 'admin_bypass';
            } elseif ((int) ($post['author_id'] ?? 0) === $actor->id) {
                $canAccess = true;
                $accessReason = 'author_ownership';
            }
        }

        // 3.3 Check request cookies / session / hook when actor role did not grant access
        if (!$canAccess && isset($context['request']) && $context['request'] instanceof Request) {
            $req = $context['request'];
            $app = ($context['app'] ?? null) instanceof App ? $context['app'] : null;
            if ($this->locker->canAccess($post, $req, $app)) {
                $canAccess = true;
                $accessReason = 'request_credentials_unlocked';
            }
        }

        // 3.4 Access granted to locked post: ALWAYS private no-store to prevent proxy/cache leakage
        if ($canAccess) {
            return ContentAccessDecision::full(
                CacheScope::PRIVATE_NO_STORE,
                $accessReason,
            );
        }

        // 4. Access NOT granted — apply representation-specific locked policy
        $safety = SafetyFlags::fromConfig($this->config);
        $lockedExportsAllowed = $safety->lockedPrivateExportsAllowed();

        return match ($representation) {
            ContentRepresentation::FEED => ContentAccessDecision::teaser(
                CacheScope::PUBLIC,
                'feed_public_summary_only',
            ),
            ContentRepresentation::SCHEMA => ContentAccessDecision::teaser(
                CacheScope::PUBLIC,
                'schema_metadata_teaser_only',
            ),
            ContentRepresentation::HTML => ContentAccessDecision::teaser(
                CacheScope::PUBLIC,
                'html_teaser_with_gate_card',
            ),
            ContentRepresentation::MARKDOWN => $lockedExportsAllowed
                ? ContentAccessDecision::teaser(CacheScope::PRIVATE_NO_STORE, 'markdown_teaser_restricted')
                : ContentAccessDecision::deny(CacheScope::PRIVATE_NO_STORE, 'locked_markdown_blocked_by_safety'),
            ContentRepresentation::API_DETAIL => $lockedExportsAllowed
                ? ContentAccessDecision::teaser(CacheScope::PRIVATE_NO_STORE, 'api_teaser_restricted')
                : ContentAccessDecision::deny(CacheScope::PRIVATE_NO_STORE, 'locked_api_blocked_by_safety'),
            ContentRepresentation::API_LIST => ContentAccessDecision::teaser(
                CacheScope::PUBLIC,
                'api_list_summary_only',
            ),
        };
    }

    /**
     * Applies cache control headers to a Response matching the resolved decision.
     */
    public function applyToResponse(Response $response, ContentAccessDecision $decision): Response
    {
        if ($decision->cacheScope->isPrivateNoStore()) {
            return $response
                ->withNoCache()
                ->withHeader('Pragma', 'no-cache')
                ->withHeader('X-LiteSpeed-Cache-Control', 'no-cache');
        }

        return $response;
    }
}
