<?php

declare(strict_types=1);

/**
 * Admin view (MenuAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $action
 * @var mixed $csrf
 * @var mixed $items
 * @var mixed $rows
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Ana Menü</h2>
<span class="badge badge-neutral"><?= $e((string) count($items)) ?> öğe</span>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Sitenin üst menüsünde görünen bağlantılar, yukarıdan aşağıya sırayla gösterilir. Menü boşsa ilk 6 kategori otomatik gösterilir. Bir satırı silmek için adını ve bağlantısını boşaltın.</p>
<form method="post" action="<?= $e($action) ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="table-wrap"><table>
<thead><tr><th>#</th><th>Ad</th><th>Bağlantı</th><th>Dil</th></tr></thead>
<tbody><?= $rows ?></tbody>
</table></div>
<div><button type="submit" class="btn btn-primary">Menüyü Kaydet</button></div>
</form>
</section>
