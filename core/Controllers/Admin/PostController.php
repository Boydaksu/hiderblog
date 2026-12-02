<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Auth\User;
use Core\Config;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Content\PostVersionConflict;
use Core\Content\PublicationException;
use Core\Content\PublicationService;
use Core\Content\SeriesRepository;
use Core\Content\TaxonomyRepository;
use Core\Enums\HttpStatus;
use Core\Enums\LockType;
use Core\Modules\ModuleRegistry;
use Core\Enums\PostStatus;
use Core\Enums\PostType;
use Core\Enums\TaxonomyType;
use Core\MediaEngine;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationException;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyFlags;
use Core\SeoEngine;
use Core\Session;
use InvalidArgumentException;

/**
 * Admin CRUD controller for Posts & Pages with i18n translation pairing and 5-revision history.
 */
final class PostController
{
    private readonly AuthorizationPolicy $policy;

    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly PostRepository $posts,
        private readonly TaxonomyRepository $taxonomies,
        private readonly ContentRenderer $renderer,
        private readonly MediaEngine $media,
        private readonly SeriesRepository $series,
        ?AuthorizationPolicy $policy = null,
        private readonly ?PublicationService $publicationService = null,
        private readonly ?ModuleRegistry $modules = null,
        private readonly ?SeoEngine $seo = null,
    ) {
        $this->policy = $policy ?? new AuthorizationPolicy();
    }

    /**
     * Renders live server-side HTML + Zero-JS TOC preview for the Hybrid Editor.
     */
    public function preview(Request $request): Response
    {
        $content = (string) ($request->input('content') ?? '');
        $format = (string) ($request->input('content_format') ?? 'markdown');
        if (strtolower(trim($format)) === 'html' && !SafetyFlags::fromConfig($this->config)->rawHtmlPreviewAllowed()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_RAW_HTML_PREVIEW,
                true,
                'Ham HTML önizlemesi yalnızca güvenli HTML temizleyicisi etkinleştirildiğinde açılır.',
            );
        }

        $lang = strtolower(trim((string) ($request->input('lang') ?? 'tr')));
        $tocTitle = $lang === 'en' ? 'Table of Contents' : 'İçindekiler';

        $rendered = $this->renderer->render($content, $format, [
            'toc_title' => $tocTitle,
            'min_toc_headings' => 2,
        ]);

        return Response::json($rendered->toArray())->withNoCache();
    }

    public function indexPosts(Request $request): Response
    {
        return $this->renderIndex($request, PostType::POST);
    }

    public function indexPages(Request $request): Response
    {
        return $this->renderIndex($request, PostType::PAGE);
    }

    public function bulkPosts(Request $request): Response
    {
        return $this->handleBulk($request, PostType::POST);
    }

    public function bulkPages(Request $request): Response
    {
        return $this->handleBulk($request, PostType::PAGE);
    }

    public function createPost(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.create', PostType::POST->value);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        return $this->renderForm($request, PostType::POST, null);
    }

    public function createPage(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.create', PostType::PAGE->value);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        return $this->renderForm($request, PostType::PAGE, null);
    }

    public function storePost(Request $request): Response
    {
        return $this->handleStore($request, PostType::POST);
    }

    public function storePage(Request $request): Response
    {
        return $this->handleStore($request, PostType::PAGE);
    }

    public function edit(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $post = $this->posts->findById($id);

        if ($post === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'İçerik bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.edit', $post);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        $type = PostType::fromString((string) $post['type']);

        return $this->renderForm($request, $type, $post);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $existing = $this->posts->findById($id);

        if ($existing === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'İçerik bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.edit', $existing);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        $type = PostType::fromString((string) $existing['type']);
        $input = $request->allInput();
        $input['type'] = $type->value;
        $input['taxonomy_ids'] = $this->extractTaxonomyIds($request);

        $this->sanitizeTranslationInput($user, $input);

        try {
            if ($this->publicationService !== null) {
                $requestedStatus = isset($input['status']) ? (string) $input['status'] : null;
                $targetStatus = $this->publicationService->prepareStatusForUpdate(
                    $user,
                    PostStatus::fromString((string) $existing['status']),
                    $requestedStatus,
                    $existing,
                );
                $input['status'] = $targetStatus->value;
            }

            $expected = isset($input['expected_version']) && $input['expected_version'] !== '' ? (int) $input['expected_version'] : null;
            unset($input['expected_version']);
            $this->posts->update($id, $input, $user->id, $expected);
            $this->posts->clearAutosave($id, $user->id);
            $updated = $this->posts->findById($id);

            $this->auth->recordAudit($user->id, 'post.update', $type->value, $id, [
                'slug' => $updated['slug'] ?? '',
                'lang' => $updated['lang'] ?? '',
                'status' => $input['status'] ?? ($updated['status'] ?? ''),
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'post' => $this->sanitizePostForOutput($updated, $user)]);
            }

            $this->session->flash('success', $type->label() . ' güncellendi.');

            return Response::redirect($this->config->adminPath . '/' . $type->routeSegment() . '/' . $id . '/edit', HttpStatus::SEE_OTHER);
        } catch (PostVersionConflict $conflict) {
            $current = $conflict->current;
            if ($request->wantsJson) {
                return Response::json([
                    'ok' => false,
                    'conflict' => true,
                    'error' => $conflict->getMessage(),
                    'current_version' => (int) ($current['lock_version'] ?? 0),
                    'updated_at' => $current['updated_at'] ?? null,
                ], HttpStatus::CONFLICT);
            }

            // Keep the editor's text on screen; saving again now deliberately overwrites the newer
            // version (which stays recoverable in the revision history).
            $this->session->flash('error', sprintf(
                'Bu içerik siz düzenlerken %s (UTC) tarihinde başka biri tarafından kaydedildi. Sizin metniniz aşağıda duruyor. Yeniden kaydederseniz onların sürümü revizyon geçmişine alınır ve sizinki kaydedilir.',
                (string) ($current['updated_at'] ?? '?'),
            ));

            return $this->renderForm($request, $type, array_merge($existing, $input, ['lock_version' => (int) ($current['lock_version'] ?? 0)]), HttpStatus::CONFLICT);
        } catch (PublicationException | AuthorizationException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::FORBIDDEN);
            }

            $this->session->flash('error', $e->getMessage());

            return $this->renderForm($request, $type, array_merge($existing, $input), HttpStatus::FORBIDDEN);
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }

            $this->session->flash('error', $e->getMessage());

            return $this->renderForm($request, $type, array_merge($existing, $input), HttpStatus::UNPROCESSABLE_ENTITY);
        }
    }

    public function trash(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $post = $this->posts->findById($id);

        if ($post === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'İçerik bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.trash', $post);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        if ($this->publicationService !== null) {
            try {
                $this->publicationService->assertCanTransition(
                    $user,
                    PostStatus::fromString((string) $post['status']),
                    PostStatus::TRASH,
                    $post,
                );
            } catch (PublicationException $e) {
                return Response::error(HttpStatus::FORBIDDEN, $e->getMessage(), $request->wantsJson);
            }
        }

        $type = PostType::fromString((string) $post['type']);
        $this->posts->trash($id);

        $this->auth->recordAudit($user->id, $type->value . '.trash', $type->value, $id, [
            'slug' => $post['slug'] ?? '',
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'status' => PostStatus::TRASH->value]);
        }

        $this->session->flash('success', $type->label() . ' çöp kutusuna taşındı.');

        return Response::redirect($this->config->adminPath . '/' . $type->routeSegment(), HttpStatus::SEE_OTHER);
    }

    public function restore(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $post = $this->posts->findById($id);

        if ($post === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'İçerik bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.restore', $post);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        if ($this->publicationService !== null) {
            try {
                $this->publicationService->assertCanTransition(
                    $user,
                    PostStatus::fromString((string) $post['status']),
                    PostStatus::DRAFT,
                    $post,
                );
            } catch (PublicationException $e) {
                return Response::error(HttpStatus::FORBIDDEN, $e->getMessage(), $request->wantsJson);
            }
        }

        $type = PostType::fromString((string) $post['type']);
        $this->posts->restore($id);

        $this->auth->recordAudit($user->id, $type->value . '.restore', $type->value, $id, [
            'slug' => $post['slug'] ?? '',
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'status' => PostStatus::DRAFT->value]);
        }

        $this->session->flash('success', $type->label() . ' taslak olarak geri yüklendi.');

        return Response::redirect($this->config->adminPath . '/' . $type->routeSegment(), HttpStatus::SEE_OTHER);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $post = $this->posts->findById($id);

        if ($post === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'İçerik bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.delete', $post);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        $type = PostType::fromString((string) $post['type']);
        $this->posts->deletePermanently($id);

        $this->auth->recordAudit($user->id, 'post.delete', $type->value, $id, [
            'slug' => $post['slug'] ?? '',
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', $type->label() . ' kalıcı olarak silindi.');

        return Response::redirect($this->config->adminPath . '/' . $type->routeSegment() . '?status=trash', HttpStatus::SEE_OTHER);
    }

    /**
     * Saves (or with ?discard=1 removes) the editor's unsaved state. JSON only.
     */
    public function autosave(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $post = $this->posts->findById($id);
        $user = $this->auth->user();
        if ($post === null || $user === null) {
            return Response::json(['ok' => false, 'error' => 'İçerik bulunamadı.'], HttpStatus::NOT_FOUND);
        }
        if (!$this->policy->decide($user, 'post.edit', $post)->allowed) {
            return Response::json(['ok' => false, 'error' => 'Yetkiniz yok.'], HttpStatus::FORBIDDEN);
        }

        if ((string) ($request->input('discard') ?? '') === '1') {
            $this->posts->clearAutosave($id, $user->id);

            return Response::json(['ok' => true, 'discarded' => true])->withNoCache();
        }

        try {
            $saved = $this->posts->saveAutosave($id, $user->id, $request->allInput(), (int) ($post['lock_version'] ?? 0));
        } catch (InvalidArgumentException $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
        }

        return Response::json([
            'ok' => $saved,
            'saved_at' => gmdate('c'),
            // Tells the editor someone else saved in the meantime (its next real save will conflict).
            'stale' => isset($post['lock_version']) && (string) ($request->input('expected_version') ?? '') !== '' && (int) $request->input('expected_version') !== (int) $post['lock_version'],
        ])->withNoCache();
    }

    public function restoreRevision(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $revId = (int) $request->routeParam('revId', 0);
        $post = $this->posts->findById($id);

        if ($post === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'İçerik bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.edit', $post);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        $ok = $this->posts->restoreRevision($id, $revId, $user->id);
        $type = PostType::fromString((string) $post['type']);

        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Revizyon bulunamadı.', $request->wantsJson);
        }

        $this->auth->recordAudit($user->id, 'post.restore_revision', $type->value, $id, [
            'revision_id' => $revId,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'post' => $this->sanitizePostForOutput($this->posts->findById($id), $user)]);
        }

        $this->session->flash('success', 'Seçilen sürüm başarıyla geri yüklendi.');

        return Response::redirect($this->config->adminPath . '/' . $type->routeSegment() . '/' . $id . '/edit', HttpStatus::SEE_OTHER);
    }

    public function diffRevision(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $revId = (int) $request->routeParam('revId', 0);
        $post = $this->posts->findById($id);
        if ($post === null) {
            return Response::json(['ok' => false, 'error' => 'İçerik bulunamadı.'], HttpStatus::NOT_FOUND);
        }

        $user = $this->auth->user();
        if ($user === null) {
            return Response::json(['ok' => false, 'error' => 'Oturum gerekli.'], HttpStatus::UNAUTHORIZED);
        }

        $decision = $this->policy->decide($user, 'post.view', $post);
        if (!$decision->allowed) {
            return Response::json(['ok' => false, 'error' => $decision->reason], HttpStatus::FORBIDDEN);
        }

        $targetRev = null;
        foreach ($this->posts->revisions($id, 100) as $rev) {
            if ((int) ($rev['id'] ?? 0) === $revId) {
                $targetRev = $rev;
                break;
            }
        }
        if ($targetRev === null) {
            return Response::json(['ok' => false, 'error' => 'Revizyon bulunamadı.'], HttpStatus::NOT_FOUND);
        }

        $revTitle = (string) ($targetRev['title'] ?? '');
        $curTitle = (string) ($post['title'] ?? '');
        $lines = self::computeLineDiff((string) ($targetRev['content'] ?? ''), (string) ($post['content'] ?? ''));

        return Response::json([
            'ok' => true,
            'revision_id' => $revId,
            'revision_title' => $revTitle,
            'current_title' => $curTitle,
            'title_changed' => $revTitle !== $curTitle,
            'lines' => $lines,
        ])->withNoCache();
    }

    private function handleBulk(Request $request, PostType $type): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $action = strtolower(trim((string) ($request->input('bulk_action') ?? $request->input('action') ?? '')));
        $rawIds = $request->input('ids', []);
        $ids = is_array($rawIds) ? array_values(array_unique(array_filter(array_map('intval', $rawIds), static fn(int $v): bool => $v > 0))) : [];
        $ids = array_slice($ids, 0, 100);
        $allowedActions = ['publish', 'draft', 'trash', 'restore', 'delete'];
        $redirectUrl = $this->config->adminPath . '/' . $type->routeSegment();

        if (!in_array($action, $allowedActions, true) || $ids === []) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => 'Geçerli bir toplu işlem ve en az bir öğe seçin.'], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Lütfen geçerli bir toplu işlem ve en az bir öğe seçin.');
            return Response::redirect($redirectUrl, HttpStatus::SEE_OTHER);
        }

        $processed = 0;
        $skipped = 0;
        foreach ($ids as $id) {
            $post = $this->posts->findById($id);
            if ($post === null || (string) ($post['type'] ?? 'post') !== $type->value) {
                $skipped++;
                continue;
            }

            $currentStatus = PostStatus::fromString((string) ($post['status'] ?? 'draft'));
            $policyAction = match ($action) {
                'trash' => 'post.trash',
                'restore' => 'post.restore',
                'delete' => 'post.delete',
                default => 'post.edit',
            };
            if (!$this->policy->decide($user, $policyAction, $post)->allowed) {
                $skipped++;
                continue;
            }

            $targetStatus = match ($action) {
                'publish' => PostStatus::PUBLISHED,
                'draft', 'restore' => PostStatus::DRAFT,
                'trash' => PostStatus::TRASH,
                default => null,
            };
            if ($targetStatus !== null && $this->publicationService !== null) {
                try {
                    $this->publicationService->assertCanTransition($user, $currentStatus, $targetStatus, $post);
                } catch (PublicationException) {
                    $skipped++;
                    continue;
                }
            }

            match ($action) {
                'publish' => $this->posts->update($id, ['status' => PostStatus::PUBLISHED->value], $user->id),
                'draft' => $this->posts->update($id, ['status' => PostStatus::DRAFT->value], $user->id),
                'trash' => $this->posts->trash($id),
                'restore' => $this->posts->restore($id),
                'delete' => $this->posts->deletePermanently($id),
            };
            $processed++;
        }

        $this->auth->recordAudit($user->id, $type->value . '.bulk_action', $type->value, null, [
            'action' => $action,
            'processed' => $processed,
            'skipped' => $skipped,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'action' => $action, 'processed' => $processed, 'skipped' => $skipped]);
        }

        if ($processed > 0) {
            $this->session->flash('success', sprintf('%d öğe güncellendi%s.', $processed, $skipped > 0 ? sprintf(' (%d öğe yetki/durum nedeniyle atlandı)', $skipped) : ''));
        } else {
            $this->session->flash('warning', 'Seçili öğeler üzerinde işlem yapılamadı.');
        }

        return Response::redirect($redirectUrl, HttpStatus::SEE_OTHER);
    }

    /**
     * Line-by-line diff (revision -> current) bounded to protect memory on very large articles.
     *
     * @return list<array{type: string, text: string}>
     */
    private static function computeLineDiff(string $oldText, string $newText): array
    {
        $a = preg_split('/\r?\n/', $oldText) ?: [];
        $b = preg_split('/\r?\n/', $newText) ?: [];
        $n = count($a);
        $m = count($b);

        if ($n * $m > 40000) {
            $out = [];
            foreach (array_slice($a, 0, 200) as $line) {
                $out[] = ['type' => 'del', 'text' => $line];
            }
            foreach (array_slice($b, 0, 200) as $line) {
                $out[] = ['type' => 'add', 'text' => $line];
            }
            return $out;
        }

        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $dp[$i][$j] = $a[$i] === $b[$j]
                    ? $dp[$i + 1][$j + 1] + 1
                    : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }

        $out = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $out[] = ['type' => 'ctx', 'text' => $b[$j]];
                $i++;
                $j++;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $out[] = ['type' => 'del', 'text' => $a[$i]];
                $i++;
            } else {
                $out[] = ['type' => 'add', 'text' => $b[$j]];
                $j++;
            }
        }
        while ($i < $n) {
            $out[] = ['type' => 'del', 'text' => $a[$i++]];
        }
        while ($j < $m) {
            $out[] = ['type' => 'add', 'text' => $b[$j++]];
        }

        return array_slice($out, 0, 500);
    }

    private function handleStore(Request $request, PostType $type): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $decision = $this->policy->decide($user, 'post.create', $type->value);
        if (!$decision->allowed) {
            return Response::error(HttpStatus::FORBIDDEN, $decision->reason, $request->wantsJson);
        }

        $input = $request->allInput();
        $input['type'] = $type->value;
        $input['taxonomy_ids'] = $this->extractTaxonomyIds($request);

        $this->sanitizeTranslationInput($user, $input);

        try {
            if ($this->publicationService !== null) {
                $requestedStatus = isset($input['status']) ? (string) $input['status'] : null;
                $targetStatus = $this->publicationService->prepareStatusForCreation($user, $requestedStatus);
                $input['status'] = $targetStatus->value;
            }

            $newId = $this->posts->create($input, $user->id);
            $created = $this->posts->findById($newId);

            $this->auth->recordAudit($user->id, 'post.create', $type->value, $newId, [
                'slug' => $created['slug'] ?? '',
                'lang' => $created['lang'] ?? '',
                'status' => $input['status'] ?? ($created['status'] ?? ''),
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'id' => $newId, 'post' => $this->sanitizePostForOutput($created, $user)], HttpStatus::CREATED);
            }

            $this->session->flash('success', $type->label() . ' oluşturuldu.');

            return Response::redirect($this->config->adminPath . '/' . $type->routeSegment() . '/' . $newId . '/edit', HttpStatus::SEE_OTHER);
        } catch (PublicationException | AuthorizationException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::FORBIDDEN);
            }

            $this->session->flash('error', $e->getMessage());

            return $this->renderForm($request, $type, $input, HttpStatus::FORBIDDEN);
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }

            $this->session->flash('error', $e->getMessage());

            return $this->renderForm($request, $type, $input, HttpStatus::UNPROCESSABLE_ENTITY);
        }
    }

    private function renderIndex(Request $request, PostType $type): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $statusFilter = trim((string) ($request->queryParam('status') ?? ''));
        $langFilter = trim((string) ($request->queryParam('lang') ?? ''));
        $searchFilter = trim((string) ($request->queryParam('q') ?? ''));
        $page = max(1, (int) ($request->queryParam('page') ?? 1));

        $filters = [
            'type' => $type->value,
            'status' => $statusFilter,
            'lang' => $langFilter,
            'search' => $searchFilter,
        ];

        if (!$this->policy->can($user, 'content.manage_others')) {
            $filters['author_id'] = $user->id;
        }

        $listing = $this->posts->list($filters, $page, 20);

        if ($request->wantsJson) {
            foreach ($listing['items'] as &$item) {
                $item['translations'] = $this->filterVisibleTranslations($user, $item['translations'] ?? []);
            }
            unset($item);

            return Response::json($listing);
        }

        $segment = $type->routeSegment();
        $baseUrl = $this->config->adminPath . '/' . $segment;
        $locales = $this->configuredLocales();

        $rows = [];
        foreach ($listing['items'] as $item) {
            $id = (int) $item['id'];
            $st = PostStatus::fromString((string) $item['status']);
            $translations = $this->filterVisibleTranslations($user, $item['translations'] ?? []);
            $langs = [];
            foreach ($locales as $loc) {
                $langs[] = isset($translations[$loc])
                    ? ['code' => $loc, 'href' => $baseUrl . '/' . (int) $translations[$loc]['id'] . '/edit', 'state' => (int) $translations[$loc]['id'] === $id ? 'current' : 'exists']
                    : ['code' => $loc, 'href' => $baseUrl . '/create?translate_from=' . $id . '&lang=' . rawurlencode($loc), 'state' => 'missing'];
            }
            $rows[] = [
                'id' => $id,
                'title' => (string) $item['title'],
                'path' => '/' . (string) $item['lang'] . '/' . (string) $item['slug'],
                'status_label' => $st->label(),
                'status_class' => $st->badgeClass(),
                'author' => (string) ($item['author_name'] ?? '-'),
                'updated_at' => (string) ($item['updated_at'] ?? ''),
                'langs' => $langs,
                'edit_url' => $baseUrl . '/' . $id . '/edit',
                'can_edit' => $this->policy->can($user, 'post.edit', $item),
                'is_trash' => $st === PostStatus::TRASH,
                'can_restore' => $st === PostStatus::TRASH && $this->policy->can($user, 'post.restore', $item),
                'can_delete' => $st === PostStatus::TRASH && $this->policy->can($user, 'post.delete', $item),
                'can_trash' => $st !== PostStatus::TRASH && $this->policy->can($user, 'post.trash', $item),
            ];
        }

        $statuses = array_map(static fn(PostStatus $st): array => ['value' => $st->value, 'label' => $st->label()], PostStatus::cases());

        return $this->view->page($type->pluralLabel(), 'posts/index', [
            'type' => $type,
            'baseUrl' => $baseUrl,
            'csrf' => $this->session->csrfToken,
            'locales' => $locales,
            'statuses' => $statuses,
            'filters' => ['q' => $searchFilter, 'lang' => $langFilter, 'status' => $statusFilter],
            'total' => (int) $listing['total'],
            'rows' => $rows,
            'paginationHtml' => $this->renderPagination($baseUrl, $listing, ['status' => $statusFilter, 'lang' => $langFilter, 'q' => $searchFilter]),
        ], $user, ['activeNav' => $segment]);
    }

    /**
     * @param array<string, mixed>|null $post
     */
    private function renderForm(
        Request $request,
        PostType $type,
        ?array $post,
        HttpStatus $status = HttpStatus::OK,
    ): Response {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $isEdit = $post !== null && isset($post['id']) && (int) $post['id'] > 0;
        $postId = $isEdit ? (int) $post['id'] : 0;
        $segment = $type->routeSegment();
        $baseUrl = $this->config->adminPath . '/' . $segment;
        $csrf = $this->session->csrfToken;
        $locales = $this->configuredLocales();
        $e = static fn(string $v): string => Response::escape($v);

        // Translation pairing context when creating a sibling translation (?translate_from=ID&lang=en)
        $translateFromId = (int) ($request->queryParam('translate_from') ?? ($post['translate_from'] ?? 0));
        $sourcePost = null;
        if (!$isEdit && $translateFromId > 0) {
            $candidate = $this->posts->findById($translateFromId);
            if ($candidate !== null && $this->policy->can($user, 'post.view', $candidate)) {
                $targetGid = !empty($candidate['translation_group_id']) ? (int) $candidate['translation_group_id'] : (int) $candidate['id'];
                $sibs = $this->posts->findTranslationGroupSiblings($targetGid);
                $canViewAll = true;
                foreach ($sibs as $sib) {
                    if (!$this->policy->can($user, 'post.view', $sib)) {
                        $canViewAll = false;
                        break;
                    }
                }
                if ($canViewAll && (!empty($candidate['translation_group_id']) || $this->policy->can($user, 'post.edit', $candidate))) {
                    $sourcePost = $candidate;
                }
            }
        }

        $defaultLang = (string) ($post['lang'] ?? $request->queryParam('lang') ?? $this->config->defaultLocale);
        if (!in_array($defaultLang, $locales, true)) {
            $defaultLang = $locales[0] ?? 'tr';
        }

        $titleVal = (string) ($post['title'] ?? '');
        $slugVal = (string) ($post['slug'] ?? '');
        $contentVal = (string) ($post['content'] ?? '');
        $excerptVal = (string) ($post['excerpt'] ?? '');
        $tldrVal = (string) ($post['tldr_summary'] ?? '');
        $formatVal = (string) ($post['content_format'] ?? 'markdown');
        $statusVal = (string) ($post['status'] ?? PostStatus::DRAFT->value);
        $seoTitleVal = (string) ($post['seo_title'] ?? '');
        $seoDescVal = (string) ($post['seo_description'] ?? '');
        $canonicalVal = (string) ($post['canonical_url'] ?? '');
        $schemaVal = (string) ($post['schema_type'] ?? 'Article');
        $rawSchemaData = $post['schema_data'] ?? '';
        $schemaDataVal = is_array($rawSchemaData)
            ? (json_encode($rawSchemaData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '')
            : (string) $rawSchemaData;
        $lockTypeVal = LockType::fromString((string) ($post['lock_type'] ?? 'none'))->value;
        $publishedAtVal = $this->formatDateTimeLocal($post['published_at'] ?? null);
        $editorialNoteVal = (string) ($post['editorial_note'] ?? '');

        /** @var list<int> $selectedTaxIds */
        $selectedTaxIds = is_array($post['taxonomy_ids'] ?? null) ? array_map('intval', $post['taxonomy_ids']) : [];

        $formAction = $isEdit ? $baseUrl . '/' . $postId : $baseUrl;
        $heading = $isEdit ? $type->label() . ' Düzenle' : 'Yeni ' . $type->label();

        $langOptions = '';
        foreach ($locales as $loc) {
            $sel = $defaultLang === $loc ? ' selected' : '';
            $langOptions .= '<option value="' . $e($loc) . '"' . $sel . '>' . $e(strtoupper($loc)) . '</option>';
        }

        $statusOptions = '';
        foreach (PostStatus::cases() as $st) {
            if ($st === PostStatus::TRASH && !$isEdit) {
                continue;
            }
            if (!$this->policy->can($user, 'post.publish') && in_array($st, [PostStatus::PUBLISHED, PostStatus::SCHEDULED, PostStatus::TRASH], true)) {
                continue;
            }
            $sel = $statusVal === $st->value ? ' selected' : '';
            $statusOptions .= '<option value="' . $e($st->value) . '"' . $sel . '>' . $e($st->label()) . '</option>';
        }

        $formatOptions = '';
        foreach (['markdown' => 'Markdown', 'html' => 'Saf HTML', 'blocks' => 'Bloklar'] as $fk => $fl) {
            $sel = $formatVal === $fk ? ' selected' : '';
            $formatOptions .= '<option value="' . $e($fk) . '"' . $sel . '>' . $e($fl) . '</option>';
        }

        $schemaOptions = '';
        foreach (['Article', 'HowTo', 'FAQPage', 'NewsArticle'] as $sc) {
            $sel = $schemaVal === $sc ? ' selected' : '';
            $schemaOptions .= '<option value="' . $e($sc) . '"' . $sel . '>' . $e($sc) . '</option>';
        }

        $noindexChecked = (int) ($post['robots_noindex'] ?? 0) === 1 ? ' checked' : '';
        $lockOptions = '';
        foreach (LockType::cases() as $lt) {
            $sel = $lockTypeVal === $lt->value ? ' selected' : '';
            $lockOptions .= '<option value="' . $e($lt->value) . '"' . $sel . '>' . $e($lt->label()) . '</option>';
        }

        // Paywall module frozen: hide lock controls. Existing locks stay enforced (ContentAccessPolicy)
        // and are preserved on save because lock_type is simply not posted.
        $paywallOn = $this->modules?->enabled('paywall') ?? true;
        if ($paywallOn) {
            $paywallToolbarBtn = '<button type="button" data-md-action="paywall" title="İçerik kilidi kesim noktası ([paywall])">Kilit Kesimi</button>';
            $lockCardHtml = '<div class="card stack-md">'
                . '<h3 class="card-title">İçerik Kilidi (Lead &amp; Paywall)</h3>'
                . '<div class="field"><label for="post-lock-type">Erişim Kuralı</label>'
                . '<select id="post-lock-type" name="lock_type">' . $lockOptions . '</select></div>'
                . '<p style="margin:0;font-size:.82rem;color:var(--fg-muted)">İçerikte <code>[paywall]</code> satırı kullanarak kilidin başlayacağı noktayı belirleyebilir veya boş bırakarak otomatik paragraf kesimini kullanabilirsiniz.</p>'
                . '</div>';
        } else {
            $paywallToolbarBtn = '';
            $lockCardHtml = $lockTypeVal === LockType::NONE->value
                ? ''
                : '<div class="card stack-sm"><h3 class="card-title">İçerik Kilidi</h3>'
                    . '<p style="margin:0;font-size:.82rem;color:var(--fg-muted)">Bu içerikte bir erişim kilidi tanımlı (' . $e(LockType::fromString($lockTypeVal)->label()) . '). İçerik Kilidi modülü kapalı olduğu için buradan değiştirilemez; kilit korunmaya devam eder.</p></div>';
        }

        // Category & Tag checkboxes
        $allCategories = $this->taxonomies->list(TaxonomyType::CATEGORY);
        $allTags = $this->taxonomies->list(TaxonomyType::TAG);

        $catCheckboxes = $this->renderTaxonomyCheckboxes($allCategories, $selectedTaxIds, 'Henüz kategori yok.');
        $tagCheckboxes = $this->renderTaxonomyCheckboxes($allTags, $selectedTaxIds, 'Henüz etiket yok.');

        // Translation Banner / Panel
        $i18nCardHtml = '';
        if ($sourcePost !== null) {
            $i18nCardHtml = '<div class="card"><div class="card-header"><h3 class="card-title">Çoklu Dil Çeviri Bağlantısı</h3></div>'
                . '<p style="margin:0;font-size:.88rem;color:var(--fg-muted)">Bu ' . $e(mb_strtolower($type->label()))
                . ', <strong>' . $e((string) $sourcePost['title']) . '</strong> (<code>' . $e(strtoupper((string) $sourcePost['lang'])) . '</code>) içeriğinin çevirisi olarak eşleştirilecek.</p>'
                . '<input type="hidden" name="translate_from" value="' . (int) $sourcePost['id'] . '"></div>';
        } elseif ($isEdit) {
            $translations = $this->filterVisibleTranslations($user, $post['translations'] ?? []);
            $transList = '<div class="stack-sm">';
            foreach ($locales as $loc) {
                if (isset($translations[$loc])) {
                    $t = $translations[$loc];
                    $tId = (int) $t['id'];
                    $label = $tId === $postId ? ' (Mevcut)' : '';
                    $transList .= '<div class="rev-item"><span><strong>' . $e(strtoupper($loc)) . '</strong> &mdash; ' . $e((string) $t['title']) . $label . '</span>'
                        . '<a href="' . $e($baseUrl . '/' . $tId . '/edit') . '" class="btn btn-ghost btn-sm">Aç</a></div>';
                } else {
                    $transList .= '<div class="rev-item"><span><strong>' . $e(strtoupper($loc)) . '</strong> &mdash; Çeviri yok</span>'
                        . '<a href="' . $e($baseUrl . '/create?translate_from=' . $postId . '&lang=' . rawurlencode($loc)) . '" class="btn btn-primary btn-sm">+ Ekle</a></div>';
                }
            }
            $transList .= '</div>';
            $i18nCardHtml = '<div class="card"><div class="card-header"><h3 class="card-title">Çeviriler (i18n)</h3></div>' . $transList . '</div>';
        }

        // Revisions card (rendered outside main <form> to avoid nested <form> HTML error!)
        $revisionsHtml = '';
        if ($isEdit) {
            $revs = $this->posts->revisions($postId, 30);
            if ($revs === []) {
                $revsBody = '<div class="empty-state">Henüz revizyon yok. Her kayıtta önceki sürüm burada saklanır.</div>';
            } else {
                $revsBody = '<div class="stack-sm">';
                foreach ($revs as $rev) {
                    $revId = (int) $rev['id'];
                    $reasonLabel = match ((string) ($rev['reason'] ?? '')) {
                        'before_restore' => ' &bull; geri yüklemeden önceki hal',
                        default => '',
                    };
                    $revsBody .= sprintf(
                        '<div class="rev-item"><div><strong>%s</strong><div class="sub-path">%s &bull; %s' . $reasonLabel . '</div></div>'
                        . '<div class="row-actions">'
                        . '<button type="button" class="btn btn-ghost btn-sm" data-rev-diff-url="%s">Farkı Gör</button>'
                        . '<form method="post" action="%s" style="margin:0" data-confirm="Bu revizyonu geri yüklemek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s">'
                        . '<button type="submit" class="btn btn-ghost btn-sm">Geri Yükle</button></form>'
                        . '</div></div>',
                        $e((string) $rev['title']),
                        $e((string) ($rev['author_name'] ?? 'Sistem')),
                        $e((string) ($rev['created_at'] ?? '')),
                        $e($baseUrl . '/' . $postId . '/revisions/' . $revId . '/diff'),
                        $e($baseUrl . '/' . $postId . '/revisions/' . $revId . '/restore'),
                        $e($csrf),
                    );
                }
                $revsBody .= '</div>';
            }

            $revisionsHtml = '<section class="card"><div class="card-header"><h2 class="card-title">Revizyon Geçmişi</h2><span class="badge badge-neutral">' . count($revs) . '</span></div>' . $revsBody . '</section>';
        }

        // Optimistic locking + autosave wiring for the editor form
        $versionField = $isEdit && array_key_exists('lock_version', $post)
            ? '<input type="hidden" name="expected_version" value="' . (int) $post['lock_version'] . '">'
            : '';
        $autosaveAttrs = $isEdit
            ? ' data-autosave-url="' . $e($baseUrl . '/' . $postId . '/autosave') . '" data-autosave-key="hb-draft-' . $postId . '"'
            : ' data-autosave-key="hb-draft-new-' . $e($segment) . '"';
        $autosaveBanner = '';
        if ($isEdit) {
            $draft = $this->posts->findAutosave($postId, $user->id);
            if ($draft !== null && (string) $draft['updated_at'] > (string) ($post['updated_at'] ?? '')) {
                $autosaveBanner = '<div class="alert alert-warn" role="status" data-autosave-restore=\'' . $e((string) json_encode($draft['payload'], JSON_UNESCAPED_UNICODE)) . '\'>'
                    . '<span><strong>Kaydedilmemiş değişiklikler bulundu</strong> (' . $e((string) $draft['updated_at']) . ' UTC). '
                    . '<button type="button" class="btn btn-ghost btn-sm" data-autosave-apply>Geri yükle</button> '
                    . '<button type="button" class="btn btn-ghost btn-sm" data-autosave-discard>Yok say</button></span></div>';
            }
        }

        $taxonomyCards = '';
        if ($type === PostType::POST) {
            $selectedSeriesId = (int) ($post['series_id'] ?? 0);
            $seriesOrderVal = max(0, (int) ($post['series_order'] ?? 0));
            $seriesOptions = '<option value="">Seriye Dahil Değil</option>';
            foreach ($this->series->list() as $sRow) {
                $sid = (int) $sRow['id'];
                $sel = $selectedSeriesId === $sid ? ' selected' : '';
                $seriesOptions .= '<option value="' . $sid . '"' . $sel . '>' . $e((string) $sRow['title']) . '</option>';
            }

            $seriesCardHtml = '<div class="card stack-sm">'
                . '<div class="card-header"><h3 class="card-title">Yazı Serisi (Kılavuz)</h3>'
                . '<a href="' . $e($this->config->adminPath . '/series') . '" class="btn btn-ghost btn-sm">Yönet</a></div>'
                . '<div class="field"><label for="post-series">Seri Seçimi</label>'
                . '<select id="post-series" name="series_id">' . $seriesOptions . '</select></div>'
                . '<div class="field"><label for="post-series-order">Bölüm Sırası (1, 2, 3...)</label>'
                . '<input id="post-series-order" name="series_order" type="number" min="0" value="' . $seriesOrderVal . '"></div>'
                . '</div>';

            $taxonomyCards = $seriesCardHtml
                . '<div class="card"><div class="card-header"><h3 class="card-title">Kategoriler</h3></div>' . $catCheckboxes . '</div>'
                . '<div class="card"><div class="card-header"><h3 class="card-title">Etiketler</h3></div>' . $tagCheckboxes . '</div>';
        }

        $featuredId = (int) ($post['featured_image_id'] ?? 0);
        $recentMedia = $this->media->list(1, 50)['items'];
        $mediaOptions = '<option value="" data-path="">Öne Çıkan Görsel Yok</option>';
        $selectedMedia = null;
        $seenFeatured = false;
        foreach ($recentMedia as $m) {
            if (!$m->isImage()) {
                continue;
            }
            $sel = '';
            if ($featuredId === $m->id) {
                $sel = ' selected';
                $seenFeatured = true;
                $selectedMedia = $m;
            }
            $mediaOptions .= '<option value="' . $m->id . '" data-path="' . $e($m->path) . '"' . $sel . '>' . $e($m->filename) . '</option>';
        }
        if ($featuredId > 0 && !$seenFeatured) {
            $extraMedia = $this->media->findById($featuredId);
            if ($extraMedia !== null) {
                $selectedMedia = $extraMedia;
                $mediaOptions .= '<option value="' . $extraMedia->id . '" data-path="' . $e($extraMedia->path) . '" selected>' . $e($extraMedia->filename) . '</option>';
            }
        }
        $previewHtml = $selectedMedia !== null
            ? '<img src="' . $e($selectedMedia->path) . '" alt="' . $e((string) ($selectedMedia->altText ?? $selectedMedia->filename)) . '">'
            : '<span class="sub-path">Öne çıkan görsel seçilmedi</span>';
        $featuredCardHtml = '<div class="card stack-sm"><div class="card-header"><h3 class="card-title">Öne Çıkan Görsel</h3><div class="chip-row"><button type="button" class="btn btn-ghost btn-sm" data-open-media-picker="featured">Medya Seç</button><a href="' . $e($this->config->adminPath . '/media') . '" class="btn btn-ghost btn-sm">Kütüphane</a></div></div>'
            . '<div id="featured-preview" class="featured-preview">' . $previewHtml . '</div>'
            . '<div class="field"><select id="featured-image-select" name="featured_image_id" aria-label="Öne çıkan görsel">' . $mediaOptions . '</select></div></div>';

        $internalLinkCardHtml = '<div class="card stack-sm" id="internal-links-widget" data-links-url="' . $e($this->config->adminPath . '/editor/internal-links') . '" data-post-id="' . $postId . '">'
            . '<div class="card-header"><h3 class="card-title">Akıllı İç Link Asistanı</h3>'
            . '<button type="button" class="btn btn-ghost btn-sm" id="fetch-internal-links">Öneri Getir</button></div>'
            . '<div id="internal-links-list" class="stack-sm"><span class="sub-path">Yazınızdaki anahtar kelimelere göre ilgili eski yazılar önerilir.</span></div>'
            . '</div>';

        $targetLangOpts = '';
        foreach ($locales as $loc) {
            $sel = $loc !== $defaultLang ? ' selected' : '';
            $targetLangOpts .= '<option value="' . $e($loc) . '"' . $sel . '>' . $e(strtoupper($loc)) . '</option>';
        }
        $aiCardHtml = ($this->modules?->enabled('ai') ?? true) === false ? '' : '<div class="card stack-sm" id="ai-assistant-widget" data-ai-url="' . $e($this->config->adminPath . '/ai/generate') . '" data-post-id="' . $postId . '" data-post-type="' . $e($type->value) . '">'
            . '<div class="card-header"><h3 class="card-title">BYOK AI Asistanı</h3>'
            . '<a href="' . $e($this->config->adminPath . '/ai') . '" class="btn btn-ghost btn-sm">Ayarlar</a></div>'
            . '<div class="stack-sm">'
            . '<button type="button" class="btn btn-ghost btn-sm" data-ai-action="seo" style="width:100%;justify-content:center">SEO Başlık &amp; Meta Üret</button>'
            . '<button type="button" class="btn btn-ghost btn-sm" data-ai-action="tldr" style="width:100%;justify-content:center">30 sn Özet (TL;DR) Üret</button>'
            . '<button type="button" class="btn btn-ghost btn-sm" data-ai-action="faq" style="width:100%;justify-content:center">SSS (FAQ) JSON-LD Üret</button>'
            . '<div class="row-actions">'
            . '<select id="ai-target-lang" aria-label="Çeviri dili" style="padding:.3rem .45rem;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--fg)">' . $targetLangOpts . '</select>'
            . '<button type="button" class="btn btn-primary btn-sm" data-ai-action="translate_create" style="flex:1">Çevir &amp; Taslak Aç</button>'
            . '</div>'
            . '</div>'
            . '<div id="ai-assistant-status" class="sub-path">Gemini, OpenAI veya Claude API anahtarınızla tek tıkla üretin.</div>'
            . '</div>';

        $adminBase = $this->config->adminPath;
        $previewUrl = $adminBase . '/editor/preview';
        $seoSiteUrl = $this->seo?->siteUrl ?? rtrim($this->config->baseUrl, '/');
        $seoSiteName = $this->seo?->siteName ?? $this->config->appName;
        $content = $this->view->template('posts/form', compact('adminBase', 'seoSiteUrl', 'seoSiteName', 'aiCardHtml', 'autosaveAttrs', 'autosaveBanner', 'baseUrl', 'canonicalVal', 'contentVal', 'csrf', 'editorialNoteVal', 'excerptVal', 'featuredCardHtml', 'formAction', 'formatOptions', 'heading', 'i18nCardHtml', 'internalLinkCardHtml', 'isEdit', 'langOptions', 'lockCardHtml', 'noindexChecked', 'paywallToolbarBtn', 'previewUrl', 'publishedAtVal', 'revisionsHtml', 'schemaDataVal', 'schemaOptions', 'seoDescVal', 'seoTitleVal', 'slugVal', 'statusOptions', 'taxonomyCards', 'titleVal', 'tldrVal', 'type', 'versionField'));

        return $this->view->render($heading, $content, $user, [
            'activeNav' => $segment,
            'headExtra' => '<script src="' . Response::escape($this->view->asset('/assets/editor.js')) . '" defer></script><script src="' . Response::escape($this->view->asset('/assets/autosave.js')) . '" defer></script><script src="' . Response::escape($this->view->asset('/assets/seo-panel.js')) . '" defer></script>',
        ])->withStatus($status);
    }

    /**
     * @param array<string, mixed> $post
     */
    private function canModifyPost(array $post): bool
    {
        $user = $this->auth->user();
        if ($user === null) {
            return false;
        }

        return $this->policy->can($user, 'post.edit', $post);
    }

    /**
     * @return list<int>
     */
    private function extractTaxonomyIds(Request $request): array
    {
        $raw = $request->input('taxonomy_ids', []);
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(
            array_map('intval', $raw),
            static fn(int $id): bool => $id > 0,
        )));
    }

    /**
     * @return list<string>
     */
    private function configuredLocales(): array
    {
        $locales = array_values(array_filter(
            $this->config->array('app.locales', ['tr', 'en']),
            static fn(mixed $v): bool => is_string($v) && $v !== '',
        ));

        return $locales !== [] ? $locales : ['tr', 'en'];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<int> $selectedIds
     */
    private function renderTaxonomyCheckboxes(array $items, array $selectedIds, string $emptyText): string
    {
        if ($items === []) {
            return '<div class="empty-state" style="padding:.75rem">' . Response::escape($emptyText) . '</div>';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $html = '<div class="checkbox-list">';
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $checked = in_array($id, $selectedIds, true) ? ' checked' : '';
            $html .= sprintf(
                '<label class="checkbox-item"><input type="checkbox" name="taxonomy_ids[]" value="%d"%s><span>%s <small style="color:var(--fg-muted)">(%s)</small></span></label>',
                $id,
                $checked,
                $e((string) $item['name']),
                $e(strtoupper((string) $item['lang'])),
            );
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * @param array{total: int, per_page: int, current_page: int, last_page: int} $listing
     * @param array<string, string> $query
     */
    private function renderPagination(string $baseUrl, array $listing, array $query): string
    {
        if ($listing['last_page'] <= 1) {
            return '';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $links = '';
        for ($p = 1; $p <= $listing['last_page']; $p++) {
            $qs = http_build_query(array_filter(array_merge($query, ['page' => (string) $p]), static fn(string $v): bool => $v !== ''));
            $cls = $p === $listing['current_page'] ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm';
            $links .= '<a href="' . $e($baseUrl . '?' . $qs) . '" class="' . $cls . '">' . $p . '</a>';
        }

        return '<div class="pagination">' . $links . '</div>';
    }

    private function formatDateTimeLocal(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '';
        }
        $ts = strtotime($value);

        return $ts !== false ? gmdate('Y-m-d\TH:i', $ts) : '';
    }

    /**
     * Guards translation linking against IDOR, unpublished draft enumeration, and unauthorized source mutations.
     *
     * @param array<string, mixed> $input
     */
    private function sanitizeTranslationInput(User $user, array &$input): void
    {
        $hasTranslateFrom = isset($input['translate_from']) && is_numeric($input['translate_from']);
        $hasGroupId = isset($input['translation_group_id']) && is_numeric($input['translation_group_id']);

        // Authors cannot inject translation_group_id directly
        if ($hasGroupId && !$this->policy->can($user, 'content.manage_others')) {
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
            if ($sourcePost === null || !$this->policy->can($user, 'post.view', $sourcePost)) {
                unset($input['translate_from'], $input['translation_group_id']);
                return;
            }

            $targetGroupId = !empty($sourcePost['translation_group_id'])
                ? (int) $sourcePost['translation_group_id']
                : (int) $sourcePost['id'];

            // If source post does not yet have a translation_group_id, setting one mutates the source post.
            // Mutating the source post requires post.edit permission.
            if (empty($sourcePost['translation_group_id'])) {
                if (!$this->policy->can($user, 'post.edit', $sourcePost)) {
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

        // Verify that the user has post.view permission on EVERY sibling in the group
        foreach ($siblings as $sibling) {
            if (!$this->policy->can($user, 'post.view', $sibling)) {
                unset($input['translate_from'], $input['translation_group_id']);
                return;
            }
        }
    }

    /**
     * @param array<string, mixed>|null $post
     * @return array<string, mixed>|null
     */
    private function sanitizePostForOutput(?array $post, User $user): ?array
    {
        if ($post === null) {
            return null;
        }

        if (isset($post['translations']) && is_array($post['translations'])) {
            $post['translations'] = $this->filterVisibleTranslations($user, $post['translations']);
        }

        return $post;
    }

    /**
     * @param array<string, array<string, mixed>>|list<array<string, mixed>> $translations
     * @return array<string, array<string, mixed>>
     */
    private function filterVisibleTranslations(User $user, array $translations): array
    {
        $filtered = [];
        foreach ($translations as $key => $sibling) {
            if (($sibling['status'] ?? '') === PostStatus::PUBLISHED->value || $this->policy->can($user, 'post.view', $sibling)) {
                $filtered[$key] = $sibling;
            }
        }

        return $filtered;
    }
}
