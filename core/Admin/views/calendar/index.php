<?php

declare(strict_types=1);

use Core\Enums\PostStatus;

/**
 * Admin view (CalendarAdminController::index).
 *
 * @var callable(mixed): string $e
 * @var string $adminBase
 * @var bool $canPublish
 * @var string $csrf
 * @var array<string, list<array<string, mixed>>> $days
 * @var string $monthKey
 * @var string $nextMonth
 * @var list<array<string, mixed>> $pendingRows
 * @var string $prevMonth
 * @var array{total: int, published: int, scheduled: int, pending_review: int, draft: int} $summary
 */
$statusBadge = static function (string $status): array {
    $st = PostStatus::tryFromString($status);
    return match ($st) {
        PostStatus::PUBLISHED => ['badge-ok', 'Yayında'],
        PostStatus::SCHEDULED => ['badge-warn', 'Zamanlandı'],
        PostStatus::PENDING_REVIEW => ['badge-warn', 'İncelemede'],
        default => ['badge-neutral', 'Taslak'],
    };
};
?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Seçili Ay Toplamı</span>
<span class="stat-value"><?= (int) $summary['total'] ?></span>
<span class="stat-sub"><?= $e($monthKey) ?> takvim dönemi</span>
</div>
<div class="stat-card">
<span class="stat-label">Yayınlanan</span>
<span class="stat-value"><?= (int) $summary['published'] ?></span>
<span class="stat-sub">Bu ay yayına alınan yazılar</span>
</div>
<div class="stat-card">
<span class="stat-label">Zamanlanmış</span>
<span class="stat-value"><?= (int) $summary['scheduled'] ?></span>
<span class="stat-sub">Cron ile sıradaki içerikler</span>
</div>
<div class="stat-card">
<span class="stat-label">İnceleme Bekleyen</span>
<span class="stat-value"><?= (int) $summary['pending_review'] ?></span>
<span class="stat-sub"><?= $summary['draft'] ?> taslak bu ayda</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<div>
<h2 class="card-title">İnceleme Bekleyen Yazılar (<?= count($pendingRows) ?>)</h2>
<p class="sub-path" style="margin:.2rem 0 0">Yazarların onaya gönderdiği içerikleri dahili editoryal notlarla birlikte inceleyip tek tıkla yayınlayın.</p>
</div>
</div>
<?php if ($pendingRows === []): ?>
<div class="empty-state">Şu anda inceleme bekleyen yazı bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap">
<table class="table-cards">
<thead>
<tr>
<th>Başlık</th>
<th>Yazar</th>
<th>Editoryal Not</th>
<th>Son Güncelleme</th>
<th>Hızlı İşlem</th>
</tr>
</thead>
<tbody>
<?php foreach ($pendingRows as $row): ?>
<?php
$pid = (int) $row['id'];
$note = trim((string) ($row['editorial_note'] ?? ''));
?>
<tr>
<td data-label="Başlık">
<a href="<?= $e($adminBase . '/posts/' . $pid . '/edit') ?>"><strong><?= $e((string) $row['title']) ?></strong></a>
<div class="sub-path"><?= $e(strtoupper((string) ($row['lang'] ?? 'tr'))) ?> &bull; /<?= $e((string) ($row['slug'] ?? '')) ?></div>
</td>
<td data-label="Yazar"><?= $e((string) ($row['author_name'] ?? 'Editör')) ?></td>
<td data-label="Editoryal Not"><?= $note !== '' ? $e($note) : '<span class="sub-path">—</span>' ?></td>
<td data-label="Son Güncelleme"><span class="sub-path"><?= $e((string) ($row['updated_local'] ?? substr((string) ($row['updated_at'] ?? ''), 0, 16))) ?></span></td>
<td data-label="Hızlı İşlem">
<div class="row-actions">
<a href="<?= $e($adminBase . '/posts/' . $pid . '/edit') ?>" class="btn btn-ghost btn-sm">Düzenle</a>
<?php if ($canPublish): ?>
<form method="post" action="<?= $e($adminBase . '/calendar/posts/' . $pid . '/status') ?>">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="status" value="published">
<input type="hidden" name="month" value="<?= $e($monthKey) ?>">
<button type="submit" class="btn btn-primary btn-sm">Tek Tıkla Yayınla</button>
</form>
<form method="post" action="<?= $e($adminBase . '/calendar/posts/' . $pid . '/status') ?>">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="status" value="draft">
<input type="hidden" name="month" value="<?= $e($monthKey) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Taslağa Al</button>
</form>
<?php endif; ?>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Aylık Yayın Zaman Çizelgesi — <?= $e($monthKey) ?></h2>
<div class="row-actions">
<a href="<?= $e($adminBase . '/calendar?month=' . $prevMonth) ?>" class="btn btn-ghost btn-sm">&larr; <?= $e($prevMonth) ?></a>
<a href="<?= $e($adminBase . '/calendar') ?>" class="btn btn-ghost btn-sm">Bu Ay</a>
<a href="<?= $e($adminBase . '/calendar?month=' . $nextMonth) ?>" class="btn btn-ghost btn-sm"><?= $e($nextMonth) ?> &rarr;</a>
</div>
</div>
<?php if ($days === []): ?>
<div class="empty-state">Seçili ayda planlanmış veya güncellenmiş yazı kaydı yok.</div>
<?php else: ?>
<div class="table-wrap">
<table class="table-cards">
<thead>
<tr>
<th>Tarih (UTC)</th>
<th>Yazı</th>
<th>Durum</th>
<th>Yazar</th>
<th>Not</th>
<th>İşlem</th>
</tr>
</thead>
<tbody>
<?php foreach ($days as $day => $items): ?>
<?php foreach ($items as $item): ?>
<?php
$iid = (int) $item['id'];
[$cls, $lbl] = $statusBadge((string) ($item['status'] ?? 'draft'));
$itemNote = trim((string) ($item['editorial_note'] ?? ''));
?>
<tr>
<td data-label="Tarih (UTC)"><code><?= $e($day) ?></code><div class="sub-path"><?= $e(substr((string) ($item['calendar_local'] ?? ''), 11, 5)) ?></div></td>
<td data-label="Yazı"><a href="<?= $e($adminBase . '/posts/' . $iid . '/edit') ?>"><strong><?= $e((string) $item['title']) ?></strong></a><div class="sub-path"><?= $e(strtoupper((string) ($item['lang'] ?? 'tr'))) ?></div></td>
<td data-label="Durum"><span class="badge <?= $e($cls) ?>"><?= $e($lbl) ?></span></td>
<td data-label="Yazar"><?= $e((string) ($item['author_name'] ?? 'Editör')) ?></td>
<td data-label="Not"><?= $itemNote !== '' ? $e($itemNote) : '<span class="sub-path">—</span>' ?></td>
<td data-label="İşlem"><a href="<?= $e($adminBase . '/posts/' . $iid . '/edit') ?>" class="btn btn-ghost btn-sm">Aç</a></td>
</tr>
<?php endforeach; ?>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</section>
