<?php

declare(strict_types=1);

/**
 * Admin view (NewsletterAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $driverEnum
 * @var mixed $queueTableHtml
 * @var mixed $settings
 * @var mixed $settingsCard
 * @var mixed $stats
 * @var mixed $subTableHtml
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
<div class="row-actions">
<form method="post" action="<?= $e($baseUrl . '/retry-failed') ?>" style="margin:0;flex:1">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm" style="width:100%">Hatalıları Tekrar Dene (<?= $stats['queue_failed'] ?>)</button>
</form>
<form method="post" action="<?= $e($baseUrl . '/purge-sent') ?>" style="margin:0;flex:1">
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
<div class="card-header">
<h2 class="card-title">Abone Listesi (<?= $subscribers['total'] ?>)</h2>
<div class="chip-row">
<a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">Tümü</a>
<a href="<?= $e($baseUrl . '?status=active') ?>" class="btn btn-ghost btn-sm">Aktif</a>
<a href="<?= $e($baseUrl . '?status=pending') ?>" class="btn btn-ghost btn-sm">Onay Bekleyen</a>
<a href="<?= $e($baseUrl . '?status=unsubscribed') ?>" class="btn btn-ghost btn-sm">Çıkmış</a>
</div>
</div>
<?= $subTableHtml ?>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Partili E-Posta Kuyruğu (Son 40 Kayıt)</h2>
</div>
<?= $queueTableHtml ?>
</section>

<?= $settingsCard ?>
