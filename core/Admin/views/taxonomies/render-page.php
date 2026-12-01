<?php

declare(strict_types=1);

/**
 * Admin view (TaxonomyController::renderPage). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $cancelBtn
 * @var mixed $catSel
 * @var mixed $csrf
 * @var mixed $editing
 * @var mixed $formAction
 * @var mixed $formTitle
 * @var mixed $isEdit
 * @var mixed $items
 * @var mixed $langOptions
 * @var mixed $parentOptions
 * @var mixed $tableBody
 * @var mixed $tagSel
 */
?>
<div class="editor-grid">
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kategoriler &amp; Etiketler (<?= $e((string) count($items)) ?>)</h2>
<div class="chip-row">
<a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">Tümü</a>
<a href="<?= $e($baseUrl . '?type=category') ?>" class="btn btn-ghost btn-sm">Kategoriler</a>
<a href="<?= $e($baseUrl . '?type=tag') ?>" class="btn btn-ghost btn-sm">Etiketler</a>
</div>
</div>
<?= $tableBody ?>
</section>

<aside class="card stack-md">
<div class="card-header">
<h3 class="card-title"><?= $e($formTitle) ?></h3>
<?= $cancelBtn ?>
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
<select id="tax-lang" name="lang"><?= $langOptions ?></select>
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
<select id="tax-parent" name="parent_id"><?= $parentOptions ?></select>
</div>
<div class="field">
<label for="tax-desc">Açıklama</label>
<textarea id="tax-desc" name="description" rows="3"><?= $e((string) ($editing['description'] ?? '')) ?></textarea>
</div>
<button type="submit" class="btn btn-primary" style="width:100%"><?= $e($isEdit ? 'Güncelle' : 'Ekle') ?></button>
</form>
</aside>
</div>
