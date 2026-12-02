<?php

declare(strict_types=1);

/**
 * Admin view (MediaController::orphans). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $danglingCount
 * @var mixed $orphanRecordsCount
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
<form method="post" action="<?= $e($baseUrl . '/orphans/purge') ?>" data-confirm="Tespit edilen tüm yetim medya dosyaları diskten kalıcı olarak silinecek. Devam edilsin mi?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="mode" value="all">
<button type="submit" class="btn btn-danger-ghost btn-sm"<?= $purgeDisabled ?>>Tüm Yetim Medyayı Temizle (<?= $report['total_orphan_count'] ?>)</button>
</form>
</div>
</div>
<p class="hint">Öne çıkan görseller, yazı içerikleri, kullanıcı avatarları, OG logosu, reklam slotları ve sistem ayarları taranarak hiçbir yerde referans verilmeyen medya dosyaları tespit edilir.</p>

<form method="post" action="<?= $e($baseUrl . '/orphans/purge') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="mode" value="selected">

<div class="stack-sm">
<h3 style="margin:0;font-size:.95rem">1. Referanssız Veritabanı Kayıtları (<?= $orphanRecordsCount ?>)</h3>
<?php if ($report['orphan_records'] === []): ?>
<div class="empty-state">Veritabanında referanssız yetim medya kaydı bulunmadı.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th style="width:36px">Seç</th><th>Medya Kaydı</th><th>Depo</th><th>Boyut</th></tr></thead><tbody>
<?php foreach ($report['orphan_records'] as $entry): $item = $entry['item']; ?>
<tr><td data-label="Seç"><input type="checkbox" name="orphan_ids[]" value="<?= (int) $item->id ?>" checked aria-label="<?= $e($item->filename) ?> seç"></td><td data-label="Medya Kaydı"><div class="row-actions"><?php if ($item->isImage()): ?><img src="<?= $e($item->path) ?>" alt="" width="48" height="32" style="object-fit:cover;border-radius:6px"><?php else: ?><span class="badge badge-neutral">PDF</span><?php endif ?><div><strong><?= $e($item->filename) ?></strong><div class="sub-path"><?= $e($item->path) ?></div></div></div></td><td data-label="Depo"><span class="badge badge-neutral"><?= $e(strtoupper($item->storageDriver)) ?></span></td><td data-label="Boyut"><?= (int) $entry['file_count'] ?> dosya &bull; <?= $e($entry['human_size']) ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</div>

<div class="stack-sm">
<h3 style="margin:0;font-size:.95rem">2. Sahipsiz Disk Dosyaları (<?= $danglingCount ?>)</h3>
<?php if ($report['dangling_files'] === []): ?>
<div class="empty-state"><code>public/uploads/</code> dizininde veritabanı dışı sahipsiz dosya bulunmadı.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th style="width:36px">Seç</th><th>Disk Dosyası</th><th>Boyut</th><th>Değiştirilme (UTC)</th></tr></thead><tbody>
<?php foreach ($report['dangling_files'] as $file): ?>
<tr><td data-label="Seç"><input type="checkbox" name="dangling_paths[]" value="<?= $e($file['relative_path']) ?>" checked aria-label="<?= $e($file['relative_path']) ?> seç"></td><td data-label="Disk Dosyası"><code><?= $e($file['public_path']) ?></code></td><td data-label="Boyut"><?= $e($file['human_size']) ?></td><td data-label="Değiştirilme (UTC)"><?= $e($file['modified_at']) ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</div>

<div class="row-actions">
<button type="submit" class="btn btn-primary"<?= $purgeDisabled ?>>Seçilen Yetim Medyayı Sil</button>
</div>
</form>
</section>
