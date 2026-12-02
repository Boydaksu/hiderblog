<?php

declare(strict_types=1);

/**
 * Admin view (NewsletterAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $driverEnum
 * @var list<array<string, mixed>> $queue
 * @var mixed $settings
 * @var mixed $settingsCard
 * @var mixed $stats
 * @var list<array<string, mixed>> $subscriberRows
 * @var mixed $subscribers
 * @var mixed $user
 */
?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Aktif Abone</span>
<span class="stat-value"><?= $stats['subscribers_active'] ?></span>
<span class="stat-sub"><?= $stats['subscribers_pending'] ?> onay bekliyor &bull; <?= $stats['subscribers_unsubscribed'] ?> çıkmış</span>
</div>
<div class="stat-card">
<span class="stat-label">Kuyrukta Bekleyen</span>
<span class="stat-value"><?= $stats['queue_pending'] ?></span>
<span class="stat-sub"><?= $stats['queue_sent'] ?> gönderildi &bull; <?= $stats['queue_failed'] ?> hatalı</span>
</div>
<div class="stat-card">
<span class="stat-label">Saatlik Gönderim</span>
<span class="stat-value"><?= $stats['sent_last_hour'] ?> / <?= $stats['hourly_limit'] ?></span>
<span class="stat-sub">Parti boyutu: <?= $stats['batch_size'] ?> / çalışma</span>
</div>
<div class="stat-card">
<span class="stat-label">Gönderim Sürücüsü</span>
<span class="stat-value" style="font-size:1.15rem"><?= $e($driverEnum->shortLabel()) ?></span>
<span class="stat-sub"><?= $e((string) $settings['nl_from_email']) ?></span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yeni E-Bülten Kampanyası Kuyruğa Ekle</h2>
<span class="badge badge-ok">Saatlik Partili Dağıtım</span>
</div>
<form method="post" action="<?= $e($baseUrl . '/campaign') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="nl-subject">E-Posta Konusu</label>
<input id="nl-subject" name="subject" type="text" maxlength="255" placeholder="Haftalık Teknoloji &amp; PHP 8.4 Özeti" required>
</div>
<div class="field">
<label for="nl-body">İçerik (Markdown desteklenir — Abonelikten çıkış linki otomatik eklenir)</label>
<textarea id="nl-body" name="body" rows="7" placeholder="## Bu Haftanın Öne Çıkanları&#10;&#10;Yeni rehberlerimiz yayında..." required></textarea>
</div>
<button type="submit" class="btn btn-primary">Aktif Abonelere Kuyruğa Ekle (<?= $stats['subscribers_active'] ?> kişi)</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kuyruk Kontrolü &amp; Canlı Test</h2>
<span class="badge badge-neutral">Paylaşımlı Hosting Dostu</span>
</div>
<div class="stack-sm">
<form method="post" action="<?= $e($baseUrl . '/process') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-primary" style="width:100%">Bekleyen Partiyi Şimdi İşle (Maks. <?= $stats['batch_size'] ?>)</button>
</form>
<form method="post" action="<?= $e($baseUrl . '/digest') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm" style="width:100%">Haftalık Özeti Kuyruğa Ekle (Son <?= (int) ($settings['nl_digest_days'] ?? 7) ?> gün)</button>
</form>
<div class="row-actions">
<form method="post" action="<?= $e($baseUrl . '/retry-failed') ?>" style="margin:0;flex:1">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm" style="width:100%">Hatalıları Tekrar Dene (<?= $stats['queue_failed'] ?>)</button>
</form>
<form method="post" action="<?= $e($baseUrl . '/purge-sent') ?>" style="margin:0;flex:1" data-confirm="Gönderilmiş tüm kuyruk kayıtları temizlenecek. Emin misiniz?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm" style="width:100%">Gönderilenleri Temizle (<?= $stats['queue_sent'] ?>)</button>
</form>
</div>
</div>

<hr style="border:none;border-top:1px solid var(--border);margin:.25rem 0">

<form method="post" action="<?= $e($baseUrl . '/test') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="nl-test-email">Canlı Sürücü Test E-Postası</label>
<div class="row-actions">
<input id="nl-test-email" name="test_email" type="email" placeholder="test@ornek.com" value="<?= $e($user->email) ?>" required style="flex:1">
<button type="submit" class="btn btn-ghost btn-sm">Test Gönder</button>
</div>
</div>
</form>

<hr style="border:none;border-top:1px solid var(--border);margin:.25rem 0">

<form method="post" action="<?= $e($baseUrl . '/subscribers') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="nl-add-sub">Manuel Aktif Abone Ekle</label>
<div class="row-actions">
<input id="nl-add-sub" name="email" type="email" placeholder="abone@ornek.com" required style="flex:1">
<button type="submit" class="btn btn-ghost btn-sm">+ Ekle</button>
</div>
</div>
</form>
</article>
</section>

<section class="card stack-md">
<div class="card-header" style="flex-wrap:wrap;gap:.75rem">
<h2 class="card-title">Abone Listesi (<?= $subscribers['total'] ?>)</h2>
<form method="get" action="<?= $e($baseUrl) ?>" class="row-actions" style="margin:0;flex:1;max-width:22rem">
<?php if (!empty($subStatus)): ?><input type="hidden" name="status" value="<?= $e((string) $subStatus) ?>"><?php endif; ?>
<input type="search" name="q" value="<?= $e((string) ($search ?? '')) ?>" placeholder="E-posta ara..." aria-label="E-posta ara" style="flex:1">
<button type="submit" class="btn btn-ghost btn-sm">Ara</button>
</form>
<?php $qParam = !empty($search) ? ('q=' . rawurlencode((string) $search)) : ''; ?>
<div class="chip-row">
<a href="<?= $e($baseUrl . ($qParam !== '' ? '?' . $qParam : '')) ?>" class="btn btn-ghost btn-sm">Tümü</a>
<a href="<?= $e($baseUrl . '?status=active' . ($qParam !== '' ? '&' . $qParam : '')) ?>" class="btn btn-ghost btn-sm">Aktif</a>
<a href="<?= $e($baseUrl . '?status=pending' . ($qParam !== '' ? '&' . $qParam : '')) ?>" class="btn btn-ghost btn-sm">Onay Bekleyen</a>
<a href="<?= $e($baseUrl . '?status=unsubscribed' . ($qParam !== '' ? '&' . $qParam : '')) ?>" class="btn btn-ghost btn-sm">Çıkmış</a>
</div>
</div>
<?php if ($subscriberRows === []): ?>
<div class="empty-state">Bu filtrede abone bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>E-Posta</th><th>Durum</th><th>Kayıt Tarihi</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($subscriberRows as $sub): $subUrl = $baseUrl . '/subscribers/' . $sub['id']; ?>
<tr><td><strong><?= $e($sub['email']) ?></strong></td><td><span class="badge <?= $e($sub['badge']) ?>"><?= $e($sub['label']) ?></span></td><td><span class="sub-path"><?= $e($sub['created']) ?></span></td><td><div class="row-actions"><form method="post" action="<?= $e($subUrl . '/status') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="status" value="active"><button type="submit" class="btn btn-ghost btn-sm">Aktifleştir</button></form><form method="post" action="<?= $e($subUrl . '/status') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="status" value="unsubscribed"><button type="submit" class="btn btn-ghost btn-sm">Çıkar</button></form><form method="post" action="<?= $e($subUrl . '/delete') ?>" style="margin:0" data-confirm="Bu aboneyi kalıcı olarak silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
<?php
$curSubPage = (int) ($subscribers['current_page'] ?? 1);
$lastSubPage = (int) ($subscribers['last_page'] ?? 1);
if ($lastSubPage > 1):
    $subQueryParts = [];
    if (!empty($subStatus)) {
        $subQueryParts[] = 'status=' . rawurlencode((string) $subStatus);
    }
    if (!empty($search)) {
        $subQueryParts[] = 'q=' . rawurlencode((string) $search);
    }
    $subQueryPrefix = $subQueryParts !== [] ? (implode('&', $subQueryParts) . '&') : '';
?>
<div style="display:flex;justify-content:space-between;align-items:center;gap:.75rem;flex-wrap:wrap">
<span class="sub-path">Sayfa <?= $curSubPage ?> / <?= $lastSubPage ?></span>
<div class="chip-row">
<?php if ($curSubPage > 1): ?>
<a href="<?= $e($baseUrl . '?' . $subQueryPrefix . 'page=' . ($curSubPage - 1)) ?>" class="btn btn-ghost btn-sm">&larr; Önceki</a>
<?php endif; ?>
<?php if ($curSubPage < $lastSubPage): ?>
<a href="<?= $e($baseUrl . '?' . $subQueryPrefix . 'page=' . ($curSubPage + 1)) ?>" class="btn btn-ghost btn-sm">Sonraki &rarr;</a>
<?php endif; ?>
</div>
</div>
<?php endif; ?>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Partili E-Posta Kuyruğu (Son 40 Kayıt)</h2>
</div>
<?php if ($queue === []): ?>
<div class="empty-state">Kuyrukta henüz e-posta kaydı yok.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Alıcı</th><th>Konu</th><th>Durum</th><th>Deneme</th><th>Planlanan (UTC)</th><th>Gönderim</th></tr></thead><tbody>
<?php foreach ($queue as $row): $st = (string) ($row['status'] ?? 'pending'); ?>
<tr><td><code><?= $e($row['to_email']) ?></code></td><td><?= $e($row['subject']) ?></td><td><span class="badge <?= match ($st) { 'sent' => 'badge-ok', 'failed' => 'badge-err', default => 'badge-warn' } ?>"><?= $e($st) ?></span></td><td><?= (int) ($row['attempts'] ?? 0) ?></td><td><span class="sub-path"><?= $e($row['scheduled_at'] ?? '') ?></span></td><td><span class="sub-path"><?= $e($row['sent_at'] ?? '—') ?></span></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>

<?= $settingsCard ?>
