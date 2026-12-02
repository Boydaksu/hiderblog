<?php

declare(strict_types=1);

/**
 * Admin view (MediaController::orphans). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $danglingCount
 * @var mixed $danglingRows
 * @var mixed $orphanRecordsCount
 * @var mixed $orphanRows
 * @var mixed $purgeDisabled
 * @var mixed $report
 */
?>
<section class="stats-grid" aria-label="Yetim Medya Özeti">
<div class="stat-card">
<span class="stat-label">Taranan Medya</span>
<span class="stat-value"><?= $report['scanned_media_count'] ?></span>
<span class="stat-sub"><?= $report['scanned_disk_files'] ?> disk dosyası tarandı</span>
</div>
<div class="stat-card">
<span class="stat-label">Yetim DB Kaydı</span>
<span class="stat-value"><?= $orphanRecordsCount ?></span>
<span class="stat-sub">Yazı, ayar veya reklamda kullanılmayan</span>
</div>
<div class="stat-card">
<span class="stat-label">Sahipsiz Disk Dosyası</span>
<span class="stat-value"><?= $danglingCount ?></span>
<span class="stat-sub">Veritabanı kaydı olmayan artıklar</span>
</div>
<div class="stat-card">
<span class="stat-label">Kazanılacak Alan</span>
<span class="stat-value"><?= $e($report['reclaimable_human']) ?></span>
<span class="stat-sub">Tek tıkla temizlenebilir</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yetim Medya (Orphan Media) Temizleyici</h2>
<div class="row-actions">
<a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">&larr; Medya Kütüphanesi</a>
<form method="post" action="<?= $e($baseUrl . '/orphans/purge') ?>" style="margin:0" data-confirm="Tespit edilen tüm yetim medya dosyaları diskten kalıcı olarak silinecek. Devam edilsin mi?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="mode" value="all">
<button type="submit" class="btn btn-danger-ghost btn-sm"<?= $purgeDisabled ?>>Tüm Yetim Medyayı Temizle (<?= $report['total_orphan_count'] ?>)</button>
</form>
</div>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Öne çıkan görseller, yazı içerikleri, kullanıcı avatarları, OG logosu, reklam slotları ve sistem ayarları taranarak hiçbir yerde referans verilmeyen medya dosyaları tespit edilir.</p>

<form method="post" action="<?= $e($baseUrl . '/orphans/purge') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="mode" value="selected">

<div class="stack-sm">
<h3 style="margin:0;font-size:.95rem">1. Referanssız Veritabanı Kayıtları (<?= $orphanRecordsCount ?>)</h3>
<?= $orphanRows ?>
</div>

<div class="stack-sm">
<h3 style="margin:0;font-size:.95rem">2. Sahipsiz Disk Dosyaları (<?= $danglingCount ?>)</h3>
<?= $danglingRows ?>
</div>

<div class="row-actions">
<button type="submit" class="btn btn-primary"<?= $purgeDisabled ?>>Seçilen Yetim Medyayı Sil</button>
</div>
</form>
</section>
