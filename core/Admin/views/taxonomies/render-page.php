<?php

declare(strict_types=1);

/**
 * Admin view (TaxonomyController::renderPage). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var \Core\Admin\AdminView $view
 * @var string $baseUrl
 * @var string $typeFilterValue
 * @var mixed $catSel
 * @var mixed $csrf
 * @var mixed $editing
 * @var mixed $formAction
 * @var mixed $formTitle
 * @var mixed $isEdit
 * @var mixed $items
 * @var list<string> $locales
 * @var string $selLang
 * @var array<int, string> $parentChoices
 * @var int $selParent
 * @var list<array<string, mixed>> $rows
 * @var mixed $tagSel
 */
?>
<div class="editor-grid">
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kategoriler &amp; Etiketler (<?= $e((string) count($items)) ?>)</h2>
<?php $typeUrl = static fn(string $t): string => $t === '' ? $baseUrl : $baseUrl . '?type=' . $t; ?>
<?= $view->template('partials/filters', ['links' => ['Tümü' => $typeUrl(''), 'Kategoriler' => $typeUrl('category'), 'Etiketler' => $typeUrl('tag')], 'current' => $typeUrl($typeFilterValue)]) ?>
</div>
<?php if ($rows === []): ?>
<div class="empty-state">Henüz kategori veya etiket eklenmemiş.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Ad</th><th>Tür</th><th>Dil</th><th>Üst</th><th>Yazı</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($rows as $item): $id = (int) $item['id']; ?>
<tr><td data-label="Ad"><strong><?= $e($item['name']) ?></strong><div class="sub-path">/<?= $e($item['lang']) ?>/<?= $e($item['slug']) ?></div></td><td data-label="Tür"><span class="badge <?= $item['badge'] ?>"><?= $e($item['type_label']) ?></span></td><td data-label="Dil"><code><?= $e(strtoupper((string) $item['lang'])) ?></code></td><td data-label="Üst"><?= $e($item['parent_name'] ?? '-') ?></td><td data-label="Yazı"><?= (int) ($item['post_count'] ?? 0) ?></td><td data-label="İşlemler"><div class="row-actions"><a href="<?= $e($baseUrl . '?edit=' . $id) ?>" class="btn btn-ghost btn-sm">Düzenle</a><form method="post" action="<?= $e($baseUrl . '/' . $id . '/delete') ?>" data-confirm="Bu taksonomiyi silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>

<aside class="card stack-md">
<div class="card-header">
<h3 class="card-title"><?= $e($formTitle) ?></h3>
<?php if ($isEdit): ?><a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">İptal</a><?php endif ?>
</div>

<form method="post" action="<?= $e($formAction) ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="tax-type">Tür</label>
<select id="tax-type" name="type">
<option value="category"<?= $catSel ?>>Kategori</option>
<option value="tag"<?= $tagSel ?>>Etiket</option>
</select>
</div>
<div class="field">
<label for="tax-lang">Dil</label>
<select id="tax-lang" name="lang"><?php foreach ($locales as $loc): ?><option value="<?= $e($loc) ?>"<?= $selLang === $loc ? ' selected' : '' ?>><?= $e(strtoupper($loc)) ?></option><?php endforeach ?></select>
</div>
<div class="field">
<label for="tax-name">Ad</label>
<input id="tax-name" name="name" type="text" value="<?= $e((string) ($editing['name'] ?? '')) ?>" maxlength="150" required>
</div>
<div class="field">
<label for="tax-slug">Slug (Opsiyonel)</label>
<input id="tax-slug" name="slug" type="text" value="<?= $e((string) ($editing['slug'] ?? '')) ?>" placeholder="Otomatik üretilir">
</div>
<div class="field">
<label for="tax-parent">Üst Kategori</label>
<select id="tax-parent" name="parent_id"><option value="">Üst Kategori Yok</option><?php foreach ($parentChoices as $cid => $label): ?><option value="<?= (int) $cid ?>"<?= $selParent === $cid ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select>
</div>
<div class="field">
<label for="tax-desc">Açıklama</label>
<textarea id="tax-desc" name="description" rows="3"><?= $e((string) ($editing['description'] ?? '')) ?></textarea>
</div>
<button type="submit" class="btn btn-primary w-full"><?= $e($isEdit ? 'Güncelle' : 'Ekle') ?></button>
</form>
</aside>
</div>
