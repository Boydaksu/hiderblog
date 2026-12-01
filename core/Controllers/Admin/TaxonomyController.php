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

        $e = static fn(string $v): string => Response::escape($v);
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

        $langOptions = '';
        foreach ($locales as $loc) {
            $sel = $selLang === $loc ? ' selected' : '';
            $langOptions .= '<option value="' . $e($loc) . '"' . $sel . '>' . $e(strtoupper($loc)) . '</option>';
        }

        $parentOptions = '<option value="">Üst Kategori Yok</option>';
        foreach ($categories as $cat) {
            $cid = (int) $cat['id'];
            if ($isEdit && $cid === (int) $editing['id']) {
                continue;
            }
            $sel = $selParent === $cid ? ' selected' : '';
            $parentOptions .= '<option value="' . $cid . '"' . $sel . '>' . $e((string) $cat['name']) . ' (' . $e(strtoupper((string) $cat['lang'])) . ')</option>';
        }

        $tableBody = '';
        if ($items === []) {
            $tableBody = '<div class="empty-state">Henüz kategori veya etiket eklenmemiş.</div>';
        } else {
            $rows = '';
            foreach ($items as $item) {
                $id = (int) $item['id'];
                $t = TaxonomyType::fromString((string) $item['type']);
                $badgeCls = $t === TaxonomyType::CATEGORY ? 'badge-ok' : 'badge-neutral';
                $rows .= sprintf(
                    '<tr><td><strong>%s</strong><div class="sub-path">/%s/%s</div></td><td><span class="badge %s">%s</span></td><td><code>%s</code></td><td>%s</td><td>%d</td><td><div class="row-actions"><a href="%s" class="btn btn-ghost btn-sm">Düzenle</a><form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div></td></tr>',
                    $e((string) $item['name']),
                    $e((string) $item['lang']),
                    $e((string) $item['slug']),
                    $badgeCls,
                    $e($t->label()),
                    $e(strtoupper((string) $item['lang'])),
                    $e((string) ($item['parent_name'] ?? '-')),
                    (int) ($item['post_count'] ?? 0),
                    $e($baseUrl . '?edit=' . $id),
                    $e($baseUrl . '/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $tableBody = '<div class="table-wrap"><table><thead><tr><th>Ad</th><th>Tür</th><th>Dil</th><th>Üst</th><th>Yazı</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $catSel = $selType === 'category' ? ' selected' : '';
        $tagSel = $selType === 'tag' ? ' selected' : '';
        $cancelBtn = $isEdit ? '<a href="' . $e($baseUrl) . '" class="btn btn-ghost btn-sm">İptal</a>' : '';

        $content = <<<HTML
<div class="editor-grid">
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kategoriler &amp; Etiketler ({$e((string) count($items))})</h2>
<div class="chip-row">
<a href="{$e($baseUrl)}" class="btn btn-ghost btn-sm">Tümü</a>
<a href="{$e($baseUrl . '?type=category')}" class="btn btn-ghost btn-sm">Kategoriler</a>
<a href="{$e($baseUrl . '?type=tag')}" class="btn btn-ghost btn-sm">Etiketler</a>
</div>
</div>
{$tableBody}
</section>

<aside class="card stack-md">
<div class="card-header">
<h3 class="card-title">{$e($formTitle)}</h3>
{$cancelBtn}
</div>

<form method="post" action="{$e($formAction)}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="tax-type">Tür</label>
<select id="tax-type" name="type">
<option value="category"{$catSel}>Kategori</option>
<option value="tag"{$tagSel}>Etiket</option>
</select>
</div>
<div class="field">
<label for="tax-lang">Dil</label>
<select id="tax-lang" name="lang">{$langOptions}</select>
</div>
<div class="field">
<label for="tax-name">Ad</label>
<input id="tax-name" name="name" type="text" value="{$e((string) ($editing['name'] ?? ''))}" maxlength="150" required>
</div>
<div class="field">
<label for="tax-slug">Slug (Opsiyonel)</label>
<input id="tax-slug" name="slug" type="text" value="{$e((string) ($editing['slug'] ?? ''))}" placeholder="Otomatik üretilir">
</div>
<div class="field">
<label for="tax-parent">Üst Kategori</label>
<select id="tax-parent" name="parent_id">{$parentOptions}</select>
</div>
<div class="field">
<label for="tax-desc">Açıklama</label>
<textarea id="tax-desc" name="description" rows="3">{$e((string) ($editing['description'] ?? ''))}</textarea>
</div>
<button type="submit" class="btn btn-primary" style="width:100%">{$e($isEdit ? 'Güncelle' : 'Ekle')}</button>
</form>
</aside>
</div>
HTML;

        return $this->view->render('Kategoriler & Etiketler', $content, $user, [
            'activeNav' => 'taxonomies',
        ])->withStatus($status);
    }
}
