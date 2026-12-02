<?php

declare(strict_types=1);

/**
 * Contact Inbox admin template.
 *
 * @var callable(mixed): string $e
 * @var \Core\Admin\AdminView $view
 * @var string $baseUrl
 * @var string $csrf
 * @var string $activeStatus
 * @var string $search
 * @var array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int} $listing
 * @var array{all: int, new: int, read: int, replied: int, spam: int} $counts
 * @var array{notify_enabled: bool, notify_email: string} $settings
 * @var array{state: string, detail: string}|null $mailStatus
 * @var bool $canManageSettings
 */
$statusLabels = [
    'new' => ['label' => 'Yeni', 'badge' => 'badge-info'],
    'read' => ['label' => 'Okundu', 'badge' => 'badge-neutral'],
    'replied' => ['label' => 'Yanıtlandı', 'badge' => 'badge-ok'],
    'spam' => ['label' => 'Spam', 'badge' => 'badge-danger'],
];
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">İletişim Gelen Kutusu <span class="count">(<?= (int) $counts['all'] ?>)</span></h2>
<div class="chip-row">
<a href="<?= $e($baseUrl) ?>" class="badge <?= $activeStatus === '' ? 'badge-ok' : 'badge-neutral' ?>">Tümü (<?= (int) $counts['all'] ?>)</a>
<a href="<?= $e($baseUrl . '?status=new') ?>" class="badge <?= $activeStatus === 'new' ? 'badge-ok' : 'badge-info' ?>">Yeni (<?= (int) $counts['new'] ?>)</a>
<a href="<?= $e($baseUrl . '?status=read') ?>" class="badge <?= $activeStatus === 'read' ? 'badge-ok' : 'badge-neutral' ?>">Okundu (<?= (int) $counts['read'] ?>)</a>
<a href="<?= $e($baseUrl . '?status=replied') ?>" class="badge <?= $activeStatus === 'replied' ? 'badge-ok' : 'badge-neutral' ?>">Yanıtlandı (<?= (int) $counts['replied'] ?>)</a>
<a href="<?= $e($baseUrl . '?status=spam') ?>" class="badge <?= $activeStatus === 'spam' ? 'badge-ok' : 'badge-danger' ?>">Spam (<?= (int) $counts['spam'] ?>)</a>
</div>
</div>

<p class="sub-path" style="margin:0">Yazı veya sayfaların içine <code>:::contact-form</code> ya da <code>[contact-form]</code> ekleyerek ön yüz iletişim formunu gömebilirsiniz.</p>

<form method="get" action="<?= $e($baseUrl) ?>" class="filter-bar" role="search">
<?php if ($activeStatus !== ''): ?><input type="hidden" name="status" value="<?= $e($activeStatus) ?>"><?php endif; ?>
<label class="sr-only" for="contact-q">Mesajlarda ara</label>
<input id="contact-q" type="search" name="q" value="<?= $e($search) ?>" placeholder="Gönderen, e-posta, konu veya mesajda ara…">
<button type="submit" class="btn btn-ghost">Ara</button>
</form>

<?php if ($listing['items'] === []): ?>
<div class="empty-state">Gösterilecek iletişim mesajı bulunamadı.</div>
<?php else: ?>
<div class="table-wrap">
<table class="table-cards">
<thead><tr><th>Gönderen</th><th>Konu &amp; Mesaj</th><th>Durum</th><th>Tarih</th><th><span class="sr-only">İşlemler</span></th></tr></thead>
<tbody>
<?php foreach ($listing['items'] as $row): ?>
<?php
$id = (int) $row['id'];
$st = (string) ($row['status'] ?? 'new');
$meta = $statusLabels[$st] ?? ['label' => $st, 'badge' => 'badge-neutral'];
?>
<tr>
<td data-label="Gönderen">
<strong><?= $e((string) ($row['name'] ?? '')) ?></strong>
<div class="sub-path"><a href="mailto:<?= $e((string) ($row['email'] ?? '')) ?>"><?= $e((string) ($row['email'] ?? '')) ?></a></div>
</td>
<td data-label="Mesaj">
<strong><?= $e((string) (($row['subject'] ?? '') !== '' ? $row['subject'] : '(Konusuz)')) ?></strong>
<p style="margin:.25rem 0 0;white-space:pre-wrap;font-size:.88rem"><?= $e((string) ($row['message'] ?? '')) ?></p>
</td>
<td data-label="Durum"><span class="badge <?= $e($meta['badge']) ?>"><?= $e($meta['label']) ?></span></td>
<td data-label="Tarih"><?= $view->template('partials/date', ['value' => (string) ($row['created_at'] ?? '')]) ?></td>
<td data-label="İşlemler">
<div class="row-actions">
<form method="post" action="<?= $e($baseUrl . '/' . $id . '/status') ?>" class="inline-form">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<select name="status" aria-label="Durum değiştir" style="width:auto;padding:.25rem .45rem;font-size:.82rem">
<?php foreach ($statusLabels as $key => $info): ?>
<option value="<?= $e($key) ?>"<?= $st === $key ? ' selected' : '' ?>><?= $e($info['label']) ?></option>
<?php endforeach; ?>
</select>
<button type="submit" class="btn btn-ghost btn-sm">Güncelle</button>
</form>
<form method="post" action="<?= $e($baseUrl . '/' . $id . '/delete') ?>" class="inline-form" data-confirm="Bu mesajı kalıcı olarak silmek istediğinize emin misiniz?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button>
</form>
</div>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php if ($listing['total_pages'] > 1): ?>
<nav class="pagination" aria-label="Sayfalama">
<?php for ($p = 1; $p <= $listing['total_pages']; $p++): ?>
<?php
$qParams = array_filter([
    'status' => $activeStatus !== '' ? $activeStatus : null,
    'q' => $search !== '' ? $search : null,
    'page' => $p > 1 ? (string) $p : null,
]);
$href = $baseUrl . ($qParams !== [] ? '?' . http_build_query($qParams) : '');
?>
<a href="<?= $e($href) ?>" class="btn btn-sm <?= $p === $listing['page'] ? 'btn-primary' : 'btn-ghost' ?>"><?= $p ?></a>
<?php endfor; ?>
</nav>
<?php endif; ?>
<?php endif; ?>
</section>

<?php if ($canManageSettings): ?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">E-posta Bildirim Ayarları</h2>
</div>
<?php if (is_array($mailStatus ?? null) && in_array($mailStatus['state'], ['off', 'none'], true)): ?>
<p class="alert alert-warn">Bildirimler şu an gönderilemez. <?= $e($mailStatus['detail']) ?> Mesajlar yine de bu gelen kutusuna kaydedilir.</p>
<?php endif; ?>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item">
<input type="checkbox" name="contact_notify_enabled" value="1"<?= !empty($settings['notify_enabled']) ? ' checked' : '' ?>>
<span>Yeni iletişim mesajı geldiğinde e-posta ile bildirim gönder</span>
</label>
<label class="field">
<span>Bildirim Alıcısı E-posta</span>
<input type="email" name="contact_notify_email" value="<?= $e((string) ($settings['notify_email'] ?? '')) ?>" placeholder="admin@example.com">
</label>
<div><button type="submit" class="btn btn-primary">Ayarları Kaydet</button></div>
</form>
</section>
<?php endif; ?>
