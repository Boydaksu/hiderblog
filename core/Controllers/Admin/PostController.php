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
use Core\Enums\UserRole;
use Core\MediaEngine;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationException;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyFlags;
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

        if (!$user->role->canPublish()) {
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

        $e = static fn(string $v): string => Response::escape($v);
        $adminBase = $this->config->adminPath;
        $segment = $type->routeSegment();
        $baseUrl = $adminBase . '/' . $segment;
        $csrf = $this->session->csrfToken;
        $locales = $this->configuredLocales();

        $langOptions = '<option value="">Tüm Diller</option>';
        foreach ($locales as $loc) {
            $sel = $langFilter === $loc ? ' selected' : '';
            $langOptions .= '<option value="' . $e($loc) . '"' . $sel . '>' . $e(strtoupper($loc)) . '</option>';
        }

        $statusOptions = '<option value="">Aktif (Çöp Hariç)</option>';
        foreach (PostStatus::cases() as $st) {
            $sel = $statusFilter === $st->value ? ' selected' : '';
            $statusOptions .= '<option value="' . $e($st->value) . '"' . $sel . '>' . $e($st->label()) . '</option>';
        }

        $rowsHtml = '';
        if ($listing['items'] === []) {
            $rowsHtml = '<div class="empty-state">Bu filtreye uyan ' . $e(mb_strtolower($type->label())) . ' bulunamadı.</div>';
        } else {
            $tbody = '';
            foreach ($listing['items'] as $item) {
                $id = (int) $item['id'];
                $st = PostStatus::fromString((string) $item['status']);
                $lang = (string) $item['lang'];
                $editUrl = $baseUrl . '/' . $id . '/edit';

                // Translation pills (e.g. TR | +EN)
                $translations = $this->filterVisibleTranslations($user, $item['translations'] ?? []);
                $i18nHtml = '<div class="chip-row">';
                foreach ($locales as $loc) {
                    if (isset($translations[$loc])) {
                        $tId = (int) $translations[$loc]['id'];
                        $activeCls = $tId === $id ? 'badge-ok' : 'badge-neutral';
                        $i18nHtml .= '<a href="' . $e($baseUrl . '/' . $tId . '/edit') . '" class="badge ' . $activeCls . '">' . $e(strtoupper($loc)) . '</a>';
                    } else {
                        $addTransUrl = $baseUrl . '/create?translate_from=' . $id . '&lang=' . rawurlencode($loc);
                        $i18nHtml .= '<a href="' . $e($addTransUrl) . '" class="badge badge-warn" title="' . $e(strtoupper($loc)) . ' çevirisi ekle">+' . $e(strtoupper($loc)) . '</a>';
                    }
                }
                $i18nHtml .= '</div>';

                $actionsHtml = '<div class="row-actions">';
                if ($this->policy->can($user, 'post.edit', $item)) {
                    $actionsHtml .= '<a href="' . $e($editUrl) . '" class="btn btn-ghost btn-sm">Düzenle</a>';
                }

                if ($st === PostStatus::TRASH) {
                    if ($this->policy->can($user, 'post.restore', $item)) {
                        $actionsHtml .= '<form method="post" action="' . $e($baseUrl . '/' . $id . '/restore') . '" style="margin:0">'
                            . '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">'
                            . '<button type="submit" class="btn btn-ghost btn-sm">Geri Al</button></form>';
                    }
                    if ($this->policy->can($user, 'post.delete', $item)) {
                        $actionsHtml .= '<form method="post" action="' . $e($baseUrl . '/' . $id . '/delete') . '" style="margin:0">'
                            . '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">'
                            . '<button type="submit" class="btn btn-danger-ghost btn-sm">Kalıcı Sil</button></form>';
                    }
                } else {
                    if ($this->policy->can($user, 'post.trash', $item)) {
                        $actionsHtml .= '<form method="post" action="' . $e($baseUrl . '/' . $id . '/trash') . '" style="margin:0">'
                            . '<input type="hidden" name="_csrf" value="' . $e($csrf) . '">'
                            . '<button type="submit" class="btn btn-danger-ghost btn-sm">Çöp</button></form>';
                    }
                }
                $actionsHtml .= '</div>';

                $tbody .= sprintf(
                    '<tr><td><a href="%s"><strong>%s</strong></a><div class="sub-path">/%s/%s</div></td><td>%s</td><td><span class="badge %s">%s</span></td><td>%s</td><td>%s</td><td>%s</td></tr>',
                    $e($editUrl),
                    $e((string) $item['title']),
                    $e($lang),
                    $e((string) $item['slug']),
                    $i18nHtml,
                    $st->badgeClass(),
                    $e($st->label()),
                    $e((string) ($item['author_name'] ?? '-')),
                    $e((string) ($item['updated_at'] ?? '')),
                    $actionsHtml,
                );
            }

            $rowsHtml = '<div class="table-wrap"><table><thead><tr><th>Başlık</th><th>Diller (i18n)</th><th>Durum</th><th>Yazar</th><th>Güncelleme</th><th>İşlemler</th></tr></thead><tbody>' . $tbody . '</tbody></table></div>';
        }

        $paginationHtml = $this->renderPagination($baseUrl, $listing, [
            'status' => $statusFilter,
            'lang' => $langFilter,
            'q' => $searchFilter,
        ]);

        $content = <<<HTML
<section class="card">
<div class="card-header">
<h2 class="card-title">{$e($type->pluralLabel())} ({$listing['total']})</h2>
<a href="{$e($baseUrl . '/create')}" class="btn btn-primary">+ Yeni {$e($type->label())}</a>
</div>

<form method="get" action="{$e($baseUrl)}" class="filter-bar">
<input type="search" name="q" value="{$e($searchFilter)}" placeholder="Başlık ara...">
<select name="lang">{$langOptions}</select>
<select name="status">{$statusOptions}</select>
<button type="submit" class="btn btn-ghost">Filtrele</button>
</form>

{$rowsHtml}
{$paginationHtml}
</section>
HTML;

        return $this->view->render($type->pluralLabel(), $content, $user, [
            'activeNav' => $segment,
        ]);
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
            if ($user->role === UserRole::AUTHOR && in_array($st, [PostStatus::PUBLISHED, PostStatus::SCHEDULED, PostStatus::TRASH], true)) {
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
                        . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s">'
                        . '<button type="submit" class="btn btn-ghost btn-sm">Geri Yükle</button></form></div>',
                        $e((string) $rev['title']),
                        $e((string) ($rev['author_name'] ?? 'Sistem')),
                        $e((string) ($rev['created_at'] ?? '')),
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
        $mediaOptions = '<option value="">Öne Çıkan Görsel Yok</option>';
        foreach ($recentMedia as $m) {
            if (!$m->isImage()) {
                continue;
            }
            $sel = $featuredId === $m->id ? ' selected' : '';
            $mediaOptions .= '<option value="' . $m->id . '"' . $sel . '>' . $e($m->filename) . '</option>';
        }
        $featuredCardHtml = '<div class="card stack-sm"><div class="card-header"><h3 class="card-title">Öne Çıkan Görsel</h3><a href="' . $e($this->config->adminPath . '/media') . '" class="btn btn-ghost btn-sm">Medya</a></div>'
            . '<div class="field"><select name="featured_image_id" aria-label="Öne çıkan görsel">' . $mediaOptions . '</select></div></div>';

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

        $content = <<<HTML
{$autosaveBanner}
<form method="post" action="{$e($formAction)}" class="editor-grid" data-editor-form{$autosaveAttrs}>
<input type="hidden" name="_csrf" value="{$e($csrf)}">
{$versionField}

<div class="stack-md">
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">{$e($heading)}</h2>
<a href="{$e($baseUrl)}" class="btn btn-ghost btn-sm">&larr; Listeye Dön</a>
</div>

<div class="field">
<label for="post-title">Başlık</label>
<input id="post-title" name="title" type="text" value="{$e($titleVal)}" maxlength="255" required>
</div>

<div class="grid-2">
<div class="field">
<label for="post-slug">Kalıcı Bağlantı (Slug)</label>
<input id="post-slug" name="slug" type="text" value="{$e($slugVal)}" placeholder="Otomatik üretilir">
</div>
<div class="field">
<label for="post-format">İçerik Formatı</label>
<select id="post-format" name="content_format">{$formatOptions}</select>
</div>
</div>

<div class="field">
<label for="post-content">İçerik (Hibrit Editör &amp; Sıfır JS TOC)</label>
<div id="hybrid-editor-root" class="hybrid-editor" data-preview-url="{$e($this->config->adminPath . '/editor/preview')}">
<div class="editor-header">
<div class="editor-tabs" role="tablist">
<button type="button" class="editor-tab active" data-editor-tab="write">Düzenle</button>
<button type="button" class="editor-tab" data-editor-tab="preview">Önizleme &amp; Otomatik TOC</button>
</div>
<span class="sub-path" data-editor-stats>0 kelime &bull; ~1 dk okuma</span>
</div>

<div data-editor-pane="write">
<div class="editor-toolbar" data-md-toolbar role="toolbar" aria-label="Markdown biçimlendirme">
<button type="button" data-md-action="h2" title="Bölüm Başlığı (TOC'a eklenir)">H2</button>
<button type="button" data-md-action="h3" title="Alt Başlık (TOC'a eklenir)">H3</button>
<button type="button" data-md-action="bold" title="Kalın (Ctrl+B)"><strong>B</strong></button>
<button type="button" data-md-action="italic" title="İtalik (Ctrl+I)"><em>I</em></button>
<button type="button" data-md-action="code" title="Satır içi kod">Kod</button>
<button type="button" data-md-action="codeblock" title="Kod bloğu">Kod Bloğu</button>
<button type="button" data-md-action="ul" title="Madde listesi">Liste</button>
<button type="button" data-md-action="ol" title="Numaralı liste">1. Liste</button>
<button type="button" data-md-action="quote" title="Alıntı">Alıntı</button>
<button type="button" data-md-action="callout" title="İpucu kutusu (:::tip)">İpucu</button>
<button type="button" data-md-action="warning" title="Uyarı kutusu (:::warning)">Uyarı</button>
<button type="button" data-md-action="summary" title="Özet kutusu (:::summary)">Özet</button>
<button type="button" data-md-action="faq" title="Sıkça sorulan sorular (:::faq)">SSS</button>
<button type="button" data-md-action="steps" title="Adım adım (:::steps)">Adımlar</button>
<button type="button" data-md-action="proscons" title="Artılar / eksiler (:::pros / :::cons)">Artı/Eksi</button>
<button type="button" data-md-action="link" title="Bağlantı (Ctrl+K)">Link</button>
<button type="button" data-md-action="image" title="Görsel">Görsel</button>
<button type="button" data-md-action="table" title="Tablo">Tablo</button>
<button type="button" data-md-action="hr" title="Ayırıcı çizgi">&mdash;</button>
{$paywallToolbarBtn}
</div>

<textarea id="post-content" name="content" rows="16" placeholder="Markdown veya HTML içeriğinizi yazın... H2 ve H3 başlıkları otomatik TOC oluşturur.">{$e($contentVal)}</textarea>

<div class="block-canvas" data-block-canvas hidden>
<div class="block-list" data-block-list></div>
<div class="block-palette">
<button type="button" class="btn btn-ghost btn-sm" data-add-block="heading">+ Başlık</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="paragraph">+ Paragraf</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="callout">+ Bilgi Kutusu</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="list">+ Liste</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="code">+ Kod</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="quote">+ Alıntı</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="image">+ Görsel</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="faq">+ SSS (FAQ)</button>
<button type="button" class="btn btn-ghost btn-sm" data-add-block="divider">+ Ayırıcı</button>
</div>
</div>
</div>

<div class="editor-preview" data-editor-pane="preview" hidden>
<div data-preview-toc></div>
<article class="prose" data-preview-body></article>
</div>

<div class="editor-statusbar">
<span>Kısayollar: Ctrl+B Kalın &bull; Ctrl+I İtalik &bull; Ctrl+K Link</span>
<span>Sıfır JS TOC sunucuda H2/H3 başlıklardan üretilir</span>
</div>
</div>
</div>

<div class="field">
<label for="post-excerpt">Kısa Özet (Excerpt)</label>
<textarea id="post-excerpt" name="excerpt" rows="3">{$e($excerptVal)}</textarea>
</div>

<div class="field">
<label for="post-tldr">AI / GEO TL;DR Özeti</label>
<textarea id="post-tldr" name="tldr_summary" rows="2" placeholder="Arama motorları ve LLM özetleri için 1-2 cümlelik özet...">{$e($tldrVal)}</textarea>
</div>
</section>

<section class="card stack-md">
<h3 class="card-title">SEO &amp; Yapısal Veri (JSON-LD)</h3>
<div class="grid-2">
<div class="field">
<label for="seo-title">SEO Başlığı</label>
<input id="seo-title" name="seo_title" type="text" value="{$e($seoTitleVal)}" maxlength="255">
</div>
<div class="field">
<label for="schema-type">Schema.org Tipi</label>
<select id="schema-type" name="schema_type">{$schemaOptions}</select>
</div>
</div>
<div class="field">
<label for="seo-desc">Meta Açıklama</label>
<textarea id="seo-desc" name="seo_description" rows="2" maxlength="320">{$e($seoDescVal)}</textarea>
</div>
<div class="field">
<label for="canonical-url">Canonical URL (Opsiyonel)</label>
<input id="canonical-url" name="canonical_url" type="url" value="{$e($canonicalVal)}">
</div>
<input type="hidden" name="robots_noindex" value="0">
<label class="checkbox-item"><input type="checkbox" name="robots_noindex" value="1"{$noindexChecked}><span>Arama motorlarından gizle (noindex; site haritasına da girmez)</span></label>
<div class="field">
<label for="schema-data">Yapısal Veri JSON (FAQ / HowTo <code>schema_data</code>)</label>
<textarea id="schema-data" name="schema_data" rows="3" style="font-family:var(--font-mono);font-size:.8rem" placeholder='{"faq":[{"question":"...","answer":"..."}]}'>{$e($schemaDataVal)}</textarea>
</div>
</section>
</div>

<aside class="stack-md">
<div class="card stack-md">
<h3 class="card-title">Yayın Ayarları</h3>
<div class="field">
<label for="post-status">Durum</label>
<select id="post-status" name="status">{$statusOptions}</select>
</div>
<div class="field">
<label for="post-lang">Dil</label>
<select id="post-lang" name="lang">{$langOptions}</select>
</div>
<div class="field">
<label for="published-at">Yayın Tarihi (UTC)</label>
<input id="published-at" name="published_at" type="datetime-local" value="{$e($publishedAtVal)}">
</div>
<button type="submit" class="btn btn-primary" style="width:100%">{$e($isEdit ? 'Değişiklikleri Kaydet' : $type->label() . ' Oluştur')}</button>
</div>

{$lockCardHtml}

{$aiCardHtml}
{$i18nCardHtml}
{$internalLinkCardHtml}
{$featuredCardHtml}
{$taxonomyCards}
</aside>
</form>

{$revisionsHtml}
HTML;

        return $this->view->render($heading, $content, $user, [
            'activeNav' => $segment,
            'headExtra' => '<script src="/assets/editor.js" defer></script><script src="/assets/autosave.js" defer></script>',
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
        if ($hasGroupId && $user->role === UserRole::AUTHOR) {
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
