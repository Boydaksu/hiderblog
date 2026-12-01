<?php

declare(strict_types=1);

/**
 * Admin view (MigrationAdminController::report): old WordPress address → new address check.
 *
 * @var callable(mixed): string $e
 * @var array<string, int> $summary status => count
 * @var int $okCount
 * @var int $problemCount
 * @var int $total
 * @var list<array<string, mixed>> $rows problems first, at most 500
 * @var array<string, string> $statusLabels
 * @var array<string, bool> $statusOk
 * @var string $baseUrl
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Göç raporu</h2>
<div class="row-actions">
<a class="btn btn-ghost btn-sm" href="<?= $e($baseUrl) ?>">← İçe aktarma</a>
<?php if ($total > 0): ?><a class="btn btn-primary btn-sm" href="<?= $e($baseUrl . '/report?format=csv') ?>">CSV indir</a><?php endif; ?>
</div>
</div>

<?php if ($total === 0): ?>
<p style="margin:0">Henüz WordPress'ten aktarılmış içerik yok.</p>
<?php else: ?>
<p style="margin:0;font-size:1.05rem">
<?php if ($problemCount === 0): ?>
<strong><?= $e((string) $total) ?></strong> eski adresin hepsi yeni sitede doğru sayfaya gidiyor.
<?php else: ?>
<strong><?= $e((string) $total) ?></strong> adresten <strong><?= $e((string) $okCount) ?></strong> tanesi doğru sayfaya gidiyor, <strong><?= $e((string) $problemCount) ?></strong> tanesine bakmak gerekiyor.
<?php endif; ?>
</p>
<div class="chip-row">
<?php foreach ($summary as $status => $count): ?>
<span class="badge <?= !empty($statusOk[$status]) ? 'badge-ok' : 'badge-warn' ?>"><?= $e($statusLabels[$status] ?? $status) ?>: <?= $e((string) $count) ?></span>
<?php endforeach; ?>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.88rem">
Alan adını taşıdıktan sonra CSV'deki eski adresleri bir tarayıcıda ya da tarama aracında açarak 301 ile yeni adrese gittiğini kontrol edin. "Yönlendirme yok" satırları için <a href="<?= $e(preg_replace('#/import$#', '/seo', $baseUrl) ?? '') ?>">SEO → Yönlendirmeler</a> ekranından kural ekleyebilirsiniz.
</p>

<table class="table-cards">
<thead><tr><th>Durum</th><th>Eski adres</th><th>Yeni adres</th></tr></thead>
<tbody>
<?php foreach ($rows as $row): ?>
<tr>
<td data-label="Durum"><span class="badge <?= $row['ok'] ? 'badge-ok' : 'badge-warn' ?>"><?= $e((string) $row['label']) ?></span></td>
<td data-label="Eski adres"><div class="row-title"><?= $e((string) $row['title']) ?></div><div class="sub-path" style="overflow-wrap:anywhere"><?= $e($row['old_url'] !== '' ? rawurldecode((string) $row['old_url']) : '—') ?></div></td>
<td data-label="Yeni adres"><?php if ($row['new_url'] !== ''): ?><a href="<?= $e((string) $row['new_url']) ?>" target="_blank" rel="noopener" style="overflow-wrap:anywhere"><?= $e((string) $row['new_url']) ?></a><?php else: ?>—<?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<?php if ($total > count($rows)): ?>
<p class="sub-path">İlk <?= $e((string) count($rows)) ?> satır gösteriliyor; tamamı CSV'de.</p>
<?php endif; ?>
<?php endif; ?>
</section>
