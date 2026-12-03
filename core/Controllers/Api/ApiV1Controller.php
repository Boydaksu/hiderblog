<?php

declare(strict_types=1);

namespace Core\Controllers\Api;

use Core\Api\ApiScope;
use Core\Api\ApiTokenManager;
use Core\App;
use Core\Auth\User;
use Core\Cache;
use Core\Config;
use Core\Content\CommentEngine;
use Core\Content\ContentAccessPolicy;
use Core\Content\ContentLocker;
use Core\Content\ContentRenderer;
use Core\Content\ContentRepresentation;
use Core\Content\PostRepository;
use Core\Content\PublicationException;
use Core\Content\PublicationService;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Enums\PostType;
use Core\Enums\TaxonomyType;
use Core\Event;
use Core\Media\OgImageGenerator;
use Core\MediaEngine;
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Security\AuditLogger;
use Core\Security\AuthorizationException;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyFlags;
use InvalidArgumentException;
use Modules\Analytics\AnalyticsEngine;

/**
 * Core Headless REST API v1 Controller (`/api/v1/`) — v2.0 Faz 7.3:
 *  - Bearer Token protected GET/POST/PUT/PATCH/DELETE endpoints for mobile apps & headless frontends
 *  - Respects Content Lock (`ContentLocker`) so read-only API clients never leak locked bodies
 */
final class ApiV1Controller
{
    private readonly AuthorizationPolicy $policy;

    private readonly PublicationService $publicationService;

    private readonly ContentAccessPolicy $accessPolicy;

    private readonly AuditLogger $audit;

    private readonly Security $security;

    public function __construct(
        private readonly ApiTokenManager $tokens,
        private readonly PostRepository $posts,
        private readonly TaxonomyRepository $taxonomies,
        private readonly ContentRenderer $renderer,
        private readonly ContentLocker $locker,
        private readonly MediaEngine $media,
        private readonly OgImageGenerator $og,
        private readonly CommentEngine $comments,
        private readonly AnalyticsEngine $analytics,
        private readonly Database $db,
        private readonly Config $config,
        ?AuthorizationPolicy $policy = null,
        ?PublicationService $publicationService = null,
        ?ContentAccessPolicy $accessPolicy = null,
        ?AuditLogger $audit = null,
        ?Security $security = null,
        private readonly ?Cache $cache = null,
        private readonly ?ModuleRegistry $modules = null,
    ) {
        $this->policy = $policy ?? new AuthorizationPolicy($this->db);
        $this->publicationService = $publicationService ?? new PublicationService($this->db, $this->posts, $this->policy);
        $this->accessPolicy = $accessPolicy ?? new ContentAccessPolicy($this->locker, $this->policy, $this->config);
        $this->audit = $audit ?? new AuditLogger($this->db, $this->config);
        $this->security = $security ?? new Security($this->db, $this->config);
    }

    public function preflight(Request $request): Response
    {
        return $this->tokens->applyCors(new Response('', HttpStatus::NO_CONTENT), $request);
    }

    public function health(Request $request): Response
    {
        return Response::json([
            'ok' => true,
            'data' => [
                'engine' => 'HiderBlog',
                'version' => App::VERSION,
                'api_version' => 'v1',
                'site_name' => $this->config->appName,
                'site_url' => rtrim($this->config->string('app.url', ''), '/'),
                'default_locale' => $this->config->defaultLocale,
                'locales' => $this->config->array('app.locales', ['tr', 'en']),
                'timestamp_utc' => gmdate('c'),
                'scope' => $this->tokens->currentScope()?->value ?? 'public_read',
            ],
        ]);
    }

    public function listPosts(Request $request): Response
    {
        $actor = $this->resolveApiUser();
        $scope = $this->tokens->currentScope();
        $hasWriteScope = $scope?->allows(ApiScope::WRITE) ?? false;

        $type = strtolower(trim((string) ($request->queryParam('type') ?? 'post')));
        if (!in_array($type, ['post', 'page'], true)) {
            $type = 'post';
        }

        $requestedStatus = strtolower(trim((string) ($request->queryParam('status') ?? PostStatus::PUBLISHED->value)));

        // Fail-closed status and IDOR scoping:
        // Public reads or read-only tokens can NEVER view non-published content.
        // An author token with write scope can ONLY view their own non-published content.
        // Only editors and admins with write scope can view non-published content across all authors.
        $filters = ['type' => $type];

        if ($actor === null || !$hasWriteScope) {
            $filters['status'] = PostStatus::PUBLISHED->value;
        } else {
            if (!$this->policy->can($actor, 'content.manage_others')) {
                if ($requestedStatus === PostStatus::PUBLISHED->value) {
                    $filters['status'] = PostStatus::PUBLISHED->value;
                } else {
                    $filters['status'] = $requestedStatus === 'all' ? '' : PostStatus::fromString($requestedStatus)->value;
                    $filters['author_id'] = $actor->id; // Enforce strict author ownership for non-published queries
                }
            } else {
                // Editor or Admin
                $status = $requestedStatus === 'all' ? '' : PostStatus::fromString($requestedStatus)->value;
                if ($status !== '') {
                    $filters['status'] = $status;
                }
            }
        }

        $lang = strtolower(trim((string) ($request->queryParam('lang') ?? '')));
        $search = trim((string) ($request->queryParam('q') ?? ''));
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $perPage = max(1, min(50, (int) ($request->queryParam('per_page') ?? 15)));

        if ($lang !== '') {
            $filters['lang'] = $lang;
        }
        if ($search !== '') {
            $filters['search'] = $search;
        }

        $listing = $this->posts->list($filters, $page, $perPage);
        $items = array_map(
            fn(array $row): array => $this->serializePostSummary($row),
            $listing['items'],
        );

        return Response::json([
            'ok' => true,
            'data' => $items,
            'meta' => [
                'total' => $listing['total'],
                'per_page' => $listing['per_page'],
                'current_page' => $listing['current_page'],
                'last_page' => $listing['last_page'],
            ],
        ]);
    }

    public function showPost(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $post = $this->posts->findById($id);

        if ($post === null) {
            return Response::json(['ok' => false, 'error' => 'İçerik bulunamadı.'], HttpStatus::NOT_FOUND)->withNoCache();
        }

        $actor = $this->resolveApiUser();
        $scope = $this->tokens->currentScope();
        $status = (string) ($post['status'] ?? PostStatus::DRAFT->value);

        if ($status !== PostStatus::PUBLISHED->value) {
            if ($actor === null || !($scope?->allows(ApiScope::WRITE) ?? false)) {
                return Response::json(['ok' => false, 'error' => 'İçerik bulunamadı.'], HttpStatus::NOT_FOUND)->withNoCache();
            }
            $decision = $this->policy->decide($actor, 'post.view', $post);
            if (!$decision->allowed) {
                return Response::json(['ok' => false, 'error' => 'İçerik bulunamadı.'], HttpStatus::NOT_FOUND)->withNoCache();
            }
        }

        return $this->respondPostDetail($post, $actor);
    }

    public function showPostBySlug(Request $request): Response
    {
        $lang = strtolower(trim((string) $request->routeParam('lang', $this->config->defaultLocale)));
        $slug = strtolower(trim((string) $request->routeParam('slug', '')));
        $actor = $this->resolveApiUser();
        $scope = $this->tokens->currentScope();
        $canReadNonPublished = $actor !== null && ($scope?->allows(ApiScope::WRITE) ?? false);

        $post = $this->posts->findBySlug(
            $lang,
            $slug,
            $canReadNonPublished ? null : PostStatus::PUBLISHED,
        );

        if ($post === null) {
            return Response::json(['ok' => false, 'error' => 'İçerik bulunamadı.'], HttpStatus::NOT_FOUND)->withNoCache();
        }

        $status = (string) ($post['status'] ?? PostStatus::DRAFT->value);
        if ($status !== PostStatus::PUBLISHED->value) {
            if ($actor === null || !($scope?->allows(ApiScope::WRITE) ?? false)) {
                return Response::json(['ok' => false, 'error' => 'İçerik bulunamadı.'], HttpStatus::NOT_FOUND)->withNoCache();
            }
            $decision = $this->policy->decide($actor, 'post.view', $post);
            if (!$decision->allowed) {
                return Response::json(['ok' => false, 'error' => 'İçerik bulunamadı.'], HttpStatus::NOT_FOUND)->withNoCache();
            }
        }

        return $this->respondPostDetail($post, $actor);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function respondPostDetail(array $post, ?User $actor): Response
    {
        $decision = $this->accessPolicy->resolve($actor, $post, ContentRepresentation::API_DETAIL);

        if ($decision->level->isDeny()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_LOCKED_PRIVATE_EXPORTS,
                true,
                'Korumalı/kilitli içerik detayı API üzerinden geçici olarak kapalıdır.',
            );
        }

        $canBypassLock = $decision->hasAccess;

        $response = Response::json([
            'ok' => true,
            'data' => $this->serializePostDetail($post, $canBypassLock, $actor),
        ]);

        return $this->accessPolicy->applyToResponse($response, $decision);
    }

    public function createPost(Request $request): Response
    {
        $actor = $this->resolveApiUser();
        if ($actor === null) {
            return Response::json(['ok' => false, 'error' => 'Geçersiz token kullanıcı kimliği.'], HttpStatus::FORBIDDEN);
        }

        $input = $request->allInput();
        $rawType = (string) ($input['type'] ?? 'post');
        $postType = PostType::fromString($rawType);
        $input['type'] = $postType->value;

        $decision = $this->policy->decide($actor, 'post.create', $postType->value);
        if (!$decision->allowed) {
            return Response::json(['ok' => false, 'error' => $decision->reason], HttpStatus::FORBIDDEN);
        }

        // Validate translate_from and translation_group_id against IDOR
        $this->sanitizeEditorialAndLockInput($actor, $input);
        $this->sanitizeTranslationInput($actor, $input);

        try {
            $requestedStatus = isset($input['status']) ? (string) $input['status'] : null;
            $targetStatus = $this->publicationService->prepareStatusForCreation($actor, $requestedStatus);
            $input['status'] = $targetStatus->value;

            $newId = $this->posts->create($input, $actor->id);
            $created = $this->posts->findById($newId);
            $this->recordApiAudit($actor->id, 'api.post.create', 'post', $newId, $request->ip, $request->correlationId);

            $canBypassLock = $created !== null && $this->policy->can($actor, 'post.bypass_lock', $created);

            return Response::json([
                'ok' => true,
                'data' => $created !== null ? $this->serializePostDetail($created, $canBypassLock, $actor) : ['id' => $newId],
            ], HttpStatus::CREATED);
        } catch (PublicationException | AuthorizationException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::FORBIDDEN);
        } catch (InvalidArgumentException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
        }
    }

    public function updatePost(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $actor = $this->resolveApiUser();
        if ($actor === null) {
            return Response::json(['ok' => false, 'error' => 'Geçersiz token kullanıcı kimliği.'], HttpStatus::FORBIDDEN);
        }

        $existing = $this->posts->findById($id);
        if ($existing === null) {
            return Response::json(['ok' => false, 'error' => 'Güncellenecek içerik bulunamadı.'], HttpStatus::NOT_FOUND);
        }

        $decision = $this->policy->decide($actor, 'post.edit', $existing);
        if (!$decision->allowed) {
            return Response::json(['ok' => false, 'error' => $decision->reason], HttpStatus::FORBIDDEN);
        }

        $input = $request->allInput();
        // Lock type so it cannot be converted post <-> page
        $input['type'] = PostType::fromString((string) ($existing['type'] ?? 'post'))->value;

        // Validate translate_from and translation_group_id against IDOR
        $this->sanitizeEditorialAndLockInput($actor, $input);
        $this->sanitizeTranslationInput($actor, $input);

        try {
            $requestedStatus = isset($input['status']) ? (string) $input['status'] : null;
            $targetStatus = $this->publicationService->prepareStatusForUpdate(
                $actor,
                PostStatus::fromString((string) $existing['status']),
                $requestedStatus,
                $existing,
            );
            $input['status'] = $targetStatus->value;

            $this->posts->update($id, $input, $actor->id);
            $updated = $this->posts->findById($id);
            $this->recordApiAudit($actor->id, 'api.post.update', 'post', $id, $request->ip, $request->correlationId);

            $canBypassLock = $updated !== null && $this->policy->can($actor, 'post.bypass_lock', $updated);

            return Response::json([
                'ok' => true,
                'data' => $updated !== null ? $this->serializePostDetail($updated, $canBypassLock, $actor) : ['id' => $id],
            ]);
        } catch (PublicationException | AuthorizationException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::FORBIDDEN);
        } catch (InvalidArgumentException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
        }
    }

    public function deletePost(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $actor = $this->resolveApiUser();
        if ($actor === null) {
            return Response::json(['ok' => false, 'error' => 'Geçersiz token kullanıcı kimliği.'], HttpStatus::FORBIDDEN);
        }

        $existing = $this->posts->findById($id);
        if ($existing === null) {
            return Response::json(['ok' => false, 'error' => 'Silinecek içerik bulunamadı.'], HttpStatus::NOT_FOUND);
        }

        $force = (string) ($request->queryParam('force') ?? '') === '1';

        if ($force) {
            $decision = $this->policy->decide($actor, 'post.delete', $existing);
            if (!$decision->allowed) {
                return Response::json(['ok' => false, 'error' => $decision->reason], HttpStatus::FORBIDDEN);
            }
            $ok = $this->posts->deletePermanently($id);
            $action = 'deleted';
        } else {
            $decision = $this->policy->decide($actor, 'post.trash', $existing);
            if (!$decision->allowed) {
                return Response::json(['ok' => false, 'error' => $decision->reason], HttpStatus::FORBIDDEN);
            }
            try {
                $this->publicationService->assertCanTransition(
                    $actor,
                    PostStatus::fromString((string) $existing['status']),
                    PostStatus::TRASH,
                    $existing,
                );
            } catch (PublicationException $e) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::FORBIDDEN);
            }
            $ok = $this->posts->trash($id);
            $action = 'trashed';
        }

        $this->recordApiAudit($actor->id, $force ? 'api.post.delete' : 'api.post.trash', 'post', $id, $request->ip, $request->correlationId);

        return Response::json([
            'ok' => $ok,
            'data' => [
                'id' => $id,
                'action' => $action,
            ],
        ]);
    }

    private function resolveApiUser(): ?User
    {
        $userId = $this->tokens->currentUserId();
        if ($userId <= 0) {
            return null;
        }

        $row = $this->db->table('users')
            ->select('id', 'username', 'email', 'display_name', 'role', 'bio', 'avatar_url', 'totp_enabled', 'last_login_at', 'created_at')
            ->where('id', $userId)
            ->first();

        return $row !== null ? User::fromRow($row) : null;
    }

    public function listTaxonomies(Request $request): Response
    {
        $rawType = strtolower(trim((string) ($request->queryParam('type') ?? '')));
        $lang = strtolower(trim((string) ($request->queryParam('lang') ?? '')));
        $langArg = $lang !== '' ? $lang : null;

        if ($rawType === TaxonomyType::CATEGORY->value) {
            $items = $this->taxonomies->list(TaxonomyType::CATEGORY, $langArg);
        } elseif ($rawType === TaxonomyType::TAG->value) {
            $items = $this->taxonomies->list(TaxonomyType::TAG, $langArg);
        } else {
            $items = array_merge(
                $this->taxonomies->list(TaxonomyType::CATEGORY, $langArg),
                $this->taxonomies->list(TaxonomyType::TAG, $langArg),
            );
        }

        return Response::json([
            'ok' => true,
            'data' => $items,
            'meta' => ['count' => count($items)],
        ]);
    }

    public function createTaxonomy(Request $request): Response
    {
        $actor = $this->resolveApiUser();
        if ($actor === null || !$this->policy->can($actor, 'taxonomy.manage')) {
            return Response::json([
                'ok' => false,
                'error' => 'Kategori ve etiket oluşturma yetkiniz bulunmuyor (Editör yetkisi gereklidir).',
            ], HttpStatus::FORBIDDEN);
        }

        $type = TaxonomyType::fromString((string) ($request->input('type') ?? 'category'));
        $name = (string) ($request->input('name') ?? '');
        $lang = strtolower(trim((string) ($request->input('lang') ?? $this->config->defaultLocale)));
        $slug = (string) ($request->input('slug') ?? '');
        $desc = (string) ($request->input('description') ?? '');
        $parentId = is_numeric($request->input('parent_id')) ? (int) $request->input('parent_id') : null;

        try {
            $id = $this->taxonomies->create([
                'type' => $type->value,
                'lang' => $lang,
                'name' => $name,
                'slug' => $slug,
                'description' => $desc,
                'parent_id' => $parentId,
            ]);

            return Response::json([
                'ok' => true,
                'data' => $this->taxonomies->findById($id) ?? ['id' => $id],
            ], HttpStatus::CREATED);
        } catch (InvalidArgumentException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
        }
    }

    public function listComments(Request $request): Response
    {
        $postId = (int) $request->routeParam('id', 0);
        $post = $this->posts->findById($postId);
        if ($post === null) {
            return Response::json(['ok' => false, 'error' => 'Yazı bulunamadı.'], HttpStatus::NOT_FOUND);
        }

        $status = (string) ($post['status'] ?? PostStatus::DRAFT->value);
        if ($status !== PostStatus::PUBLISHED->value) {
            $actor = $this->resolveApiUser();
            if ($actor === null || !$this->policy->can($actor, 'post.view', $post)) {
                return Response::json(['ok' => false, 'error' => 'Yazı bulunamadı.'], HttpStatus::NOT_FOUND);
            }
        }

        $items = $this->comments->approvedForPost($postId);

        return Response::json([
            'ok' => true,
            'data' => $items,
            'meta' => ['count' => count($items)],
        ]);
    }

    public function createComment(Request $request): Response
    {
        $rl = $this->security->consumeWindowLimit('api_comment', $request->ip, 15, 600);
        if (!$rl['allowed']) {
            return Response::json([
                'ok' => false,
                'error' => 'Çok fazla yorum isteği gönderildi. Lütfen daha sonra tekrar deneyin.',
            ], HttpStatus::TOO_MANY_REQUESTS);
        }

        $postId = (int) $request->routeParam('id', 0);
        $post = $this->posts->findById($postId);
        if ($post === null) {
            return Response::json(['ok' => false, 'error' => 'Yazı bulunamadı.'], HttpStatus::NOT_FOUND);
        }

        $status = (string) ($post['status'] ?? PostStatus::DRAFT->value);
        if ($status !== PostStatus::PUBLISHED->value) {
            $actor = $this->resolveApiUser();
            if ($actor === null || !$this->policy->can($actor, 'post.view', $post)) {
                return Response::json(['ok' => false, 'error' => 'Yazı bulunamadı.'], HttpStatus::NOT_FOUND);
            }
        }

        $authorName = trim((string) ($request->input('author_name') ?? ''));
        $authorEmail = strtolower(trim((string) ($request->input('author_email') ?? '')));
        $content = trim((string) ($request->input('content') ?? ''));
        $rawParentId = is_numeric($request->input('parent_id')) && (int) $request->input('parent_id') > 0
            ? (int) $request->input('parent_id')
            : null;
        $parentId = null;
        if ($rawParentId !== null) {
            $parentExists = $this->db->table('comments')
                ->select('id')
                ->where('id', $rawParentId)
                ->where('post_id', $postId)
                ->first();
            if ($parentExists !== null) {
                $parentId = $rawParentId;
            }
        }

        $autoApprove = ($this->tokens->currentScope()?->allows(ApiScope::ADMIN) ?? false)
            && !empty($request->input('approve'));

        if ($authorName === '' || mb_strlen($authorName) > 100) {
            return Response::json(['ok' => false, 'error' => 'author_name 1-100 karakter olmalıdır.'], HttpStatus::UNPROCESSABLE_ENTITY);
        }
        if ($authorEmail === '' || filter_var($authorEmail, FILTER_VALIDATE_EMAIL) === false) {
            return Response::json(['ok' => false, 'error' => 'Geçerli bir author_email girin.'], HttpStatus::UNPROCESSABLE_ENTITY);
        }
        if (mb_strlen($content) < 2 || mb_strlen($content) > 5000) {
            return Response::json(['ok' => false, 'error' => 'Yorum metni 2-5000 karakter arasında olmalıdır.'], HttpStatus::UNPROCESSABLE_ENTITY);
        }

        $salt = $this->config->string('security.app_key', 'hiderblog-api');
        $commentStatus = $autoApprove ? 'approved' : 'pending';
        $commentId = $this->db->insert('comments', [
            'post_id' => $postId,
            'parent_id' => $parentId,
            'author_name' => $authorName,
            'author_email' => $authorEmail,
            'content' => $content,
            'status' => $commentStatus,
            'ip_hash' => hash_hmac('sha256', $request->ip, $salt),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        Event::dispatch('comment.created', [
            'id' => $commentId,
            'post_id' => $postId,
            'author_name' => $authorName,
            'status' => $commentStatus,
        ]);

        if ($autoApprove && $this->cache !== null) {
            $this->cache->purgeTags(['post:' . $postId]);
        }

        return Response::json([
            'ok' => true,
            'data' => [
                'id' => $commentId,
                'post_id' => $postId,
                'parent_id' => $parentId,
                'status' => $commentStatus,
            ],
        ], HttpStatus::CREATED);
    }

    public function stats(Request $request): Response
    {
        return Response::json([
            'ok' => true,
            'data' => [
                'posts_published' => $this->db->table('posts')->where('type', 'post')->where('status', 'published')->count(),
                'posts_draft' => $this->db->table('posts')->where('type', 'post')->where('status', 'draft')->count(),
                'posts_scheduled' => $this->db->table('posts')->where('type', 'post')->where('status', 'scheduled')->count(),
                'pages_published' => $this->db->table('posts')->where('type', 'page')->where('status', 'published')->count(),
                'taxonomies_total' => $this->db->table('taxonomies')->count(),
                'comments_approved' => $this->db->table('comments')->where('status', 'approved')->count(),
                'comments_pending' => $this->db->table('comments')->where('status', 'pending')->count(),
                'subscribers_active' => $this->db->table('newsletter_subscribers')->where('status', 'active')->count(),
                'analytics_30d' => $this->analytics->summary(30),
            ],
        ]);
    }

    // ========================================================================
    // Serializers & Audit Helpers
    // ========================================================================

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function serializePostSummary(array $post): array
    {
        $siteUrl = rtrim($this->config->string('app.url', ''), '/');
        $lang = (string) ($post['lang'] ?? 'tr');
        $slug = (string) ($post['slug'] ?? '');
        $featuredId = (int) ($post['featured_image_id'] ?? 0);
        $featured = $featuredId > 0 ? $this->media->findById($featuredId) : null;
        $ogUrl = $this->og->shouldUseForPost($featured !== null)
            ? $siteUrl . $this->og->urlForPost($post)
            : ($featured !== null ? $siteUrl . $featured->path : null);

        return [
            'id' => (int) $post['id'],
            'type' => (string) ($post['type'] ?? 'post'),
            'status' => (string) ($post['status'] ?? 'draft'),
            'lang' => $lang,
            'slug' => $slug,
            'url' => $siteUrl . '/' . $lang . '/' . $slug,
            'title' => (string) ($post['title'] ?? ''),
            'excerpt' => $post['excerpt'] ?? null,
            'tldr_summary' => $post['tldr_summary'] ?? null,
            'is_locked' => ((int) ($post['is_locked'] ?? 0)) === 1,
            'lock_type' => (string) ($post['lock_type'] ?? 'none'),
            'author_name' => (string) ($post['author_name'] ?? 'Editör'),
            'featured_image' => $featured !== null ? $siteUrl . $featured->path : null,
            'og_image' => $ogUrl,
            'published_at' => $post['published_at'] ?? null,
            'updated_at' => $post['updated_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function serializePostDetail(array $post, bool $canBypassLock, ?User $actor = null): array
    {
        $summary = $this->serializePostSummary($post);
        $rawContent = (string) ($post['content'] ?? '');
        $format = (string) ($post['content_format'] ?? 'markdown');

        $rendered = $this->renderer->render($rawContent, $format, [
            'apply_filters' => true,
            'context' => ['surface' => 'api', 'inject_ads' => false],
        ]);
        $markdown = $this->renderer->toMarkdown($rawContent, $format);

        $isLocked = $this->locker->isPostLocked($post);
        $contentHtml = $rendered->html;
        $tocItems = array_map(static fn($i): array => $i->toArray(), $rendered->tocItems);

        if ($isLocked && !$canBypassLock) {
            $contentHtml = $this->locker->extractTeaserHtml($rendered->html, $this->locker->previewParagraphs);
            $markdown = $this->locker->extractMarkdownTeaser($markdown, $post);
            $tocItems = [];
        } else {
            $contentHtml = $this->locker->stripMarker($contentHtml);
        }

        $rawTranslations = is_array($post['translations'] ?? null) ? $post['translations'] : [];
        $visibleTranslations = [];
        foreach ($rawTranslations as $sibling) {
            if (($sibling['status'] ?? '') === PostStatus::PUBLISHED->value || ($actor !== null && $this->policy->can($actor, 'post.view', $sibling))) {
                $visibleTranslations[] = $sibling;
            }
        }

        return array_merge($summary, [
            'content_format' => $format,
            'content_html' => $contentHtml,
            'content_markdown' => $markdown,
            'toc' => $tocItems,
            'word_count' => $rendered->wordCount,
            'reading_time_minutes' => $rendered->readingTimeMinutes,
            'seo' => [
                'title' => $post['seo_title'] ?? null,
                'description' => $post['seo_description'] ?? null,
                'canonical_url' => $post['canonical_url'] ?? null,
                'schema_type' => (string) ($post['schema_type'] ?? 'Article'),
            ],
            'taxonomies' => $post['taxonomies'] ?? [],
            'translations' => array_values($visibleTranslations),
        ]);
    }

    /**
     * Guards translation linking against IDOR, unpublished draft enumeration, and unauthorized source mutations.
     *
     * @param array<string, mixed> $input
     */
    private function sanitizeTranslationInput(User $actor, array &$input): void
    {
        $hasTranslateFrom = isset($input['translate_from']) && is_numeric($input['translate_from']);
        $hasGroupId = isset($input['translation_group_id']) && is_numeric($input['translation_group_id']);

        // Authors cannot inject translation_group_id directly
        if ($hasGroupId && !$this->policy->can($actor, 'content.manage_others')) {
            unset($input['translation_group_id']);
            $hasGroupId = false;
        }

        if (!$hasTranslateFrom && !$hasGroupId) {
            return;
        }

        $targetGroupId = null;

        if ($hasTranslateFrom) {
            $sourceId = (int) $input['translate_from'];
            $sourcePost = $this->posts->findById($sourceId);
            if ($sourcePost === null || !$this->policy->can($actor, 'post.view', $sourcePost)) {
                unset($input['translate_from'], $input['translation_group_id']);
                return;
            }

            $targetGroupId = !empty($sourcePost['translation_group_id'])
                ? (int) $sourcePost['translation_group_id']
                : (int) $sourcePost['id'];

            // If source post does not yet have a translation_group_id, setting one mutates the source post.
            // Mutating the source post requires post.edit permission.
            if (empty($sourcePost['translation_group_id'])) {
                if (!$this->policy->can($actor, 'post.edit', $sourcePost)) {
                    unset($input['translate_from'], $input['translation_group_id']);
                    return;
                }
                $input['can_edit_source'] = true;
            }
        } elseif ($hasGroupId) {
            $targetGroupId = (int) $input['translation_group_id'];
        }

        if ($targetGroupId === null || $targetGroupId <= 0) {
            unset($input['translate_from'], $input['translation_group_id']);
            return;
        }

        // Query ALL siblings belonging to this translation group
        $siblings = $this->posts->findTranslationGroupSiblings($targetGroupId);
        if ($siblings === []) {
            unset($input['translate_from'], $input['translation_group_id']);
            return;
        }

        // Verify that the actor has post.view permission on EVERY sibling in the group
        foreach ($siblings as $sibling) {
            if (!$this->policy->can($actor, 'post.view', $sibling)) {
                unset($input['translate_from'], $input['translation_group_id']);
                return;
            }
        }
    }

    /**
     * Strips paywall lock fields when paywall is disabled and restricts editorial/SEO override fields to editors/admins.
     *
     * @param array<string, mixed> $input
     */
    private function sanitizeEditorialAndLockInput(User $actor, array &$input): void
    {
        if ($this->modules !== null && !$this->modules->enabled('paywall')) {
            unset($input['lock_type'], $input['is_locked']);
        }

        if (!$this->policy->can($actor, 'content.manage_others')) {
            unset(
                $input['is_featured'],
                $input['robots_noindex'],
                $input['canonical_url'],
                $input['lock_type'],
                $input['is_locked'],
            );
        }
    }

    private function recordApiAudit(int $userId, string $action, string $entityType, int $entityId, string $ip, ?string $correlationId = null): void
    {
        $this->audit->record(
            $userId > 0 ? $userId : null,
            $action,
            $entityType,
            $entityId,
            ['token_id' => $this->tokens->currentToken()['id'] ?? null],
            $ip,
            $correlationId,
        );
    }
}
