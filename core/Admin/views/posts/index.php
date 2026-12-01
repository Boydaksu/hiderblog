<?php

declare(strict_types=1);

/**
 * Posts / pages list.
 *
 * @var callable(mixed): string $e
 * @var \Core\Admin\AdminView $view
 * @var \Core\Enums\PostType $type
 * @var string $baseUrl
 * @var string $csrf
 * @var list<string> $locales
 * @var list<array{value: string, label: string}> $statuses
 * @var array{q: string, lang: string, status: string} $filters
 * @var int $total
 * @var list<array<string, mixed>> $rows
 * @var string $paginationHtml
 */
?>
<section class="card">
<div class="card-header">
<h2 class="card-title"><?= $e($type->pluralLabel()) ?> <span class="count">(<?= $total ?>)</span></h2>
<a href="<?= $e($baseUrl . '/create') ?>" class="btn btn-primary">+ Yeni <?= $e($type->label()) ?></a>
</div>

<form method="get" action="<?= $e($baseUrl) ?>" class="filter-bar" role="search">
<label class="sr-only" for="posts-q">Başlıkta ara</label>
<input id="posts-q" type="search" name="q" value="<?= $e($filters['q']) ?>" placeholder="Başlıkta ara…">
<label class="sr-only" for="posts-lang">Dil</label>
<select id="posts-lang" name="lang">
<option value="">Tüm diller</option>
<?php foreach ($locales as $loc): ?>
<option value="<?= $e($loc) ?>"<?= $filters['lang'] === $loc ? ' selected' : '' ?>><?= $e(strtoupper($loc)) ?></option>
<?php endforeach; ?>
</select>
<label class="sr-only" for="posts-status">Durum</label>
<select id="posts-status" name="status">
<option value="">Aktif (çöp hariç)</option>
<?php foreach ($statuses as $st): ?>
<option value="<?= $e($st['value']) ?>"<?= $filters['status'] === $st['value'] ? ' selected' : '' ?>><?= $e($st['label']) ?></option>
<?php endforeach; ?>
</select>
<button type="submit" class="btn btn-ghost">Filtrele</button>
</form>

<?php if ($rows === []): ?>
<div class="empty-state">Bu filtreye uyan <?= $e(mb_strtolower($type->label())) ?> yok.</div>
<?php else: ?>
<div class="table-wrap">
<table class="table-cards">
<thead><tr><th>Başlık</th><th>Diller</th><th>Durum</th><th>Yazar</th><th>Güncelleme</th><th><span class="sr-only">İşlemler</span></th></tr></thead>
<tbody>
<?php foreach ($rows as $row): ?>
<tr>
<td data-label="Başlık"><a href="<?= $e($row['edit_url']) ?>" class="row-title"><?= $e($row['title']) ?></a><div class="sub-path"><?= $e($row['path']) ?></div></td>
<td data-label="Diller"><div class="chip-row">
<?php foreach ($row['langs'] as $l): ?>
<?php if ($l['state'] === 'missing'): ?>
<a href="<?= $e($l['href']) ?>" class="badge badge-warn" title="<?= $e(strtoupper($l['code'])) ?> çevirisi ekle">+<?= $e(strtoupper($l['code'])) ?></a>
<?php else: ?>
<a href="<?= $e($l['href']) ?>" class="badge <?= $l['state'] === 'current' ? 'badge-ok' : 'badge-neutral' ?>"><?= $e(strtoupper($l['code'])) ?></a>
<?php endif; ?>
<?php endforeach; ?>
</div></td>
<td data-label="Durum"><span class="badge <?= $e($row['status_class']) ?>"><?= $e($row['status_label']) ?></span></td>
<td data-label="Yazar"><?= $e($row['author']) ?></td>
<td data-label="Güncelleme"><?= $view->template('partials/date', ['value' => $row['updated_at']]) ?></td>
<td data-label="İşlemler"><div class="row-actions">
<?php if ($row['can_edit']): ?><a href="<?= $e($row['edit_url']) ?>" class="btn btn-ghost btn-sm">Düzenle</a><?php endif; ?>
<?php if ($row['can_restore']): ?>
<form method="post" action="<?= $e($baseUrl . '/' . $row['id'] . '/restore') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">Geri al</button></form>
<?php endif; ?>
<?php if ($row['can_delete']): ?>
<form method="post" action="<?= $e($baseUrl . '/' . $row['id'] . '/delete') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Kalıcı sil</button></form>
<?php endif; ?>
<?php if ($row['can_trash']): ?>
<form method="post" action="<?= $e($baseUrl . '/' . $row['id'] . '/trash') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Çöpe at</button></form>
<?php endif; ?>
</div></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
<?= $paginationHtml ?>
</section>
