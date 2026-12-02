<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Content\TaxonomyRepository;
use Core\Enums\HttpStatus;
use Core\Enums\TaxonomyType;
use Core\Request;
use Core\Response;
use Core\Session;
use InvalidArgumentException;

/**
 * Admin CRUD controller for multilingual Categories and Tags.
 */
final class TaxonomyController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly TaxonomyRepository $taxonomies,
    ) {}

    public function index(Request $request): Response
    {
        $editId = (int) ($request->queryParam('edit') ?? 0);
        $editing = $editId > 0 ? $this->taxonomies->findById($editId) : null;

        return $this->renderPage($request, $editing);
    }

    public function store(Request $request): Response
    {
        $input = $request->allInput();

        try {
            $id = $this->taxonomies->create($input);
            $created = $this->taxonomies->findById($id);

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'taxonomy.create', 'taxonomy', $id, [
                'name' => $created['name'] ?? ($input['name'] ?? ''),
                'slug' => $created['slug'] ?? ($input['slug'] ?? ''),
                'type' => $created['type'] ?? ($input['type'] ?? ''),
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'id' => $id, 'taxonomy' => $created], HttpStatus::CREATED);
            }

            $this->session->flash('success', 'Taksonomi başarıyla eklendi.');

            return Response::redirect($this->config->adminPath . '/taxonomies', HttpStatus::SEE_OTHER);
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }

            $this->session->flash('error', $e->getMessage());

            return $this->renderPage($request, null, HttpStatus::UNPROCESSABLE_ENTITY);
        }
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $existing = $this->taxonomies->findById($id);

        if ($existing === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'Taksonomi bulunamadı.', $request->wantsJson);
        }

        try {
            $this->taxonomies->update($id, $request->allInput());
            $updated = $this->taxonomies->findById($id);

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'taxonomy.update', 'taxonomy', $id, [
                'name' => $updated['name'] ?? '',
                'slug' => $updated['slug'] ?? '',
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'taxonomy' => $updated]);
            }

            $this->session->flash('success', 'Taksonomi güncellendi.');

            return Response::redirect($this->config->adminPath . '/taxonomies', HttpStatus::SEE_OTHER);
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }

            $this->session->flash('error', $e->getMessage());

            return $this->renderPage($request, $existing, HttpStatus::UNPROCESSABLE_ENTITY);
        }
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $deleted = $this->taxonomies->delete($id);

        if (!$deleted) {
            return Response::error(HttpStatus::NOT_FOUND, 'Taksonomi bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'taxonomy.delete', 'taxonomy', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Taksonomi silindi.');

        return Response::redirect($this->config->adminPath . '/taxonomies', HttpStatus::SEE_OTHER);
    }

    /**
     * @param array<string, mixed>|null $editing
     */
    private function renderPage(Request $request, ?array $editing, HttpStatus $status = HttpStatus::OK): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $typeParam = trim((string) ($request->queryParam('type') ?? ''));
        $langParam = trim((string) ($request->queryParam('lang') ?? ''));
        $typeFilter = in_array($typeParam, ['category', 'tag'], true) ? TaxonomyType::fromString($typeParam) : null;

        $items = $this->taxonomies->list($typeFilter, $langParam !== '' ? $langParam : null);
        $categories = $this->taxonomies->list(TaxonomyType::CATEGORY);

        if ($request->wantsJson) {
            return Response::json(['items' => $items]);
        }

        $baseUrl = $this->config->adminPath . '/taxonomies';
        $csrf = $this->session->csrfToken;

        $locales = array_values(array_filter(
            $this->config->array('app.locales', ['tr', 'en']),
            static fn(mixed $v): bool => is_string($v) && $v !== '',
        ));
        if ($locales === []) {
            $locales = ['tr', 'en'];
        }

        $isEdit = $editing !== null;
        $formAction = $isEdit ? $baseUrl . '/' . (int) $editing['id'] : $baseUrl;
        $formTitle = $isEdit ? 'Taksonomi Düzenle' : 'Yeni Kategori / Etiket';

        $selType = (string) ($editing['type'] ?? 'category');
        $selLang = (string) ($editing['lang'] ?? $this->config->defaultLocale);
        $selParent = (int) ($editing['parent_id'] ?? 0);

        $parentChoices = [];
        foreach ($categories as $cat) {
            $cid = (int) $cat['id'];
            if (!$isEdit || $cid !== (int) $editing['id']) {
                $parentChoices[$cid] = (string) $cat['name'] . ' (' . strtoupper((string) $cat['lang']) . ')';
            }
        }

        $rows = [];
        foreach ($items as $item) {
            $t = TaxonomyType::fromString((string) $item['type']);
            $rows[] = [...$item, 'badge' => $t === TaxonomyType::CATEGORY ? 'badge-ok' : 'badge-neutral', 'type_label' => $t->label()];
        }

        $catSel = $selType === 'category' ? ' selected' : '';
        $tagSel = $selType === 'tag' ? ' selected' : '';

        $typeFilterValue = $typeFilter !== null ? $typeParam : '';
        $content = $this->view->template('taxonomies/render-page', compact('baseUrl', 'catSel', 'csrf', 'editing', 'formAction', 'formTitle', 'isEdit', 'items', 'locales', 'parentChoices', 'rows', 'selLang', 'selParent', 'tagSel', 'typeFilterValue'));

        return $this->view->render('Kategoriler & Etiketler', $content, $user, [
            'activeNav' => 'taxonomies',
        ])->withStatus($status);
    }
}
