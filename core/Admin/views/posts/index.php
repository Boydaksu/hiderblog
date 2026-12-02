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
 * @var array<int, string> $pageLinks
 * @var int $currentPage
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
<div data-bulk-root>
<form id="posts-bulk-form" method="post" action="<?= $e($baseUrl . '/bulk') ?>" class="bulk-bar">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<select name="bulk_action" aria-label="Toplu işlem" style="width:auto;min-width:11rem">
<option value="">Toplu işlem seçin...</option>
<option value="publish">Yayınla</option>
<option value="draft">Taslağa al</option>
<option value="trash">Çöpe taşı</option>
<option value="restore">Çöpten geri al</option>
<option value="delete">Kalıcı olarak sil</option>
</select>
<button type="submit" class="btn btn-ghost btn-sm" data-bulk-submit disabled data-confirm="Seçili öğelere toplu işlem uygulamak istediğinize emin misiniz?">Uygula</button>
<span class="sub-path" data-bulk-count>0 seçili</span>
</form>

<div class="table-wrap">
<table class="table-cards">
<thead><tr><th style="width:2rem"><input type="checkbox" aria-label="Tümünü seç" data-bulk-select-all></th><th>Başlık</th><th>Diller</th><th>Durum</th><th>Yazar</th><th>Güncelleme</th><th><span class="sr-only">İşlemler</span></th></tr></thead>
<tbody>
<?php foreach ($rows as $row): ?>
<tr>
<td data-label="Seç"><input type="checkbox" form="posts-bulk-form" name="ids[]" value="<?= (int) $row['id'] ?>" aria-label="<?= $e($row['title']) ?> seç" data-bulk-checkbox></td>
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
<form method="post" action="<?= $e($baseUrl . '/' . $row['id'] . '/delete') ?>" data-confirm="Bu içerik kalıcı olarak silinecek. Emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Kalıcı sil</button></form>
<?php endif; ?>
<?php if ($row['can_trash']): ?>
<form method="post" action="<?= $e($baseUrl . '/' . $row['id'] . '/trash') ?>" data-confirm="Bu içeriği çöp kutusuna taşımak istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Çöpe at</button></form>
<?php endif; ?>
</div></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
</div>
<?php endif; ?>
<?php if ($pageLinks !== []): ?><div class="pagination"><?php foreach ($pageLinks as $p => $href): ?><a href="<?= $e($href) ?>" class="<?= $p === $currentPage ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm' ?>"><?= (int) $p ?></a><?php endforeach ?></div><?php endif ?>
</section>
