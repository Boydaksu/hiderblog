<?php

declare(strict_types=1);

/**
 * Admin view (MenuAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $action
 * @var mixed $csrf
 * @var mixed $items
 * @var list<string> $locales
 * @var list<array{label: string, url: string, lang: string}> $rows
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Ana Menü</h2>
<span class="badge badge-neutral"><?= $e((string) count($items)) ?> öğe</span>
</div>
<p class="hint">Sitenin üst menüsünde görünen bağlantılar, yukarıdan aşağıya sırayla gösterilir. Menü boşsa ilk 6 kategori otomatik gösterilir. Bir satırı silmek için adını ve bağlantısını boşaltın.</p>
<form method="post" action="<?= $e($action) ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="table-wrap"><table class="table-cards">
<thead><tr><th>#</th><th>Ad</th><th>Bağlantı</th><th>Dil</th></tr></thead>
<tbody><?php foreach ($rows as $i => $item): $n = $i + 1; ?>
<tr><td data-label="#"><?= $n ?></td><td data-label="Ad"><input name="items[<?= $i ?>][label]" value="<?= $e($item['label']) ?>" maxlength="60" aria-label="Ad <?= $n ?>"></td><td data-label="Bağlantı"><input name="items[<?= $i ?>][url]" value="<?= $e($item['url']) ?>" placeholder="/tr/category/php veya https://…" aria-label="Bağlantı <?= $n ?>"></td><td data-label="Dil"><select name="items[<?= $i ?>][lang]" aria-label="Dil <?= $n ?>"><option value="">Tüm diller</option><?php foreach ($locales as $loc): ?><option value="<?= $e($loc) ?>"<?= $item['lang'] === $loc ? ' selected' : '' ?>><?= $e(strtoupper($loc)) ?></option><?php endforeach ?></select></td></tr>
<?php endforeach ?></tbody>
</table></div>
<div><button type="submit" class="btn btn-primary">Menüyü Kaydet</button></div>
</form>
</section>
