<?php

declare(strict_types=1);

/**
 * Admin view (BackupAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $disabledAttr
 * @var mixed $items
 * @var mixed $stepupBanner
 * @var mixed $tableHtml
 * @var mixed $zipBadge
 */
?>
<?= $stepupBanner ?? '' ?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Tek Tıkla Yedekleme (.sql + uploads/ &rarr; .zip)</h2>
<?= $zipBadge ?>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Saf PDO ile tüm veritabanı tabloları (<code>database.sql</code>) ve <code>public/uploads/</code> medya klasörü tek bir <code>.zip</code> arşivinde paketlenir. Yedekler web erişimine kapalı <code>storage/backups/</code> dizininde saklanır.</p>

<form method="post" action="<?= $e($baseUrl . '/create') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="include_uploads" value="1" checked><span><code>public/uploads/</code> medya dosyalarını yedeğe dahil et</span></label>
<div class="row-actions">
<button type="submit" name="download_now" value="0" class="btn btn-primary"<?= $disabledAttr ?>>Sunucuda Yedek Oluştur</button>
<button type="submit" name="download_now" value="1" class="btn btn-ghost"<?= $disabledAttr ?>>Oluştur ve Hemen İndir (.zip)</button>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Başka Sunucudan Yedek Yükle</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Taşınma ya da kurtarma için daha önce indirdiğiniz <code>.zip</code> yedeğini yükleyin. Arşiv yüklenirken doğrulanır; geri yükleme ayrı bir adımdır.</p>
<form method="post" action="<?= $e($baseUrl . '/upload') ?>" enctype="multipart/form-data" class="row-actions">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="file" name="archive" accept=".zip,application/zip" required>
<button type="submit" class="btn btn-ghost">Yükle</button>
</form>
</section>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Mevcut Yedekler (<?= $e((string) count($items)) ?>)</h2>
</div>
<?= $tableHtml ?>
</section>
