<?php

declare(strict_types=1);

/**
 * Admin view (MediaController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $__x0
 * @var mixed $avifBadge
 * @var mixed $baseUrl
 * @var mixed $cardsHtml
 * @var mixed $csrf
 * @var mixed $driverBadge
 * @var mixed $listing
 * @var mixed $orphanLinkHtml
 * @var mixed $paginationHtml
 * @var mixed $search
 * @var mixed $storageBadge
 * @var mixed $storagePanelHtml
 * @var mixed $webpBadge
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Görsel Yükle (Otomatik WebP / AVIF &amp; srcset)</h2>
<div class="chip-row"><?= $driverBadge ?><?= $webpBadge ?><?= $avifBadge ?><?= $storageBadge ?><?= $orphanLinkHtml ?></div>
</div>

<form method="post" action="<?= $e($baseUrl . '/upload') ?>" enctype="multipart/form-data" id="media-upload-form" class="dropzone">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="grid-2" style="width:100%">
<div class="field">
<label for="media-file">Görsel veya PDF Seçin (JPG, PNG, WebP, AVIF, GIF, PDF &mdash; maks. 12 MB)</label>
<input id="media-file" name="file" type="file" accept="image/jpeg,image/png,image/webp,image/avif,image/gif,application/pdf" required>
</div>
<div class="field">
<label for="media-alt">Alt Metni (SEO &amp; Erişilebilirlik)</label>
<input id="media-alt" name="alt_text" type="text" maxlength="255" placeholder="Görseli kısaca betimleyin...">
</div>
</div>
<div class="row-actions" style="justify-content:space-between;width:100%">
<span class="sub-path" id="upload-status" aria-live="polite">Mobil (480w), Tablet (800w) ve Masaüstü (1280w) srcset otomatik üretilir.</span>
<button type="submit" class="btn btn-primary">Yükle &amp; Optimize Et</button>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Medya Kütüphanesi (<?= $listing['total'] ?>)</h2>
<form method="get" action="<?= $e($baseUrl) ?>" class="row-actions">
<input type="search" name="q" value="<?= $e($search) ?>" placeholder="Dosya veya alt metin ara..." style="width:220px">
<button type="submit" class="btn btn-ghost btn-sm">Ara</button>
</form>
</div>
<?= $cardsHtml ?>
<?= $paginationHtml ?>
</section>

<?= $storagePanelHtml ?>

<script<?= $__x0 ?>>
(() => {
  document.querySelectorAll('[data-copy-text]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const val = btn.getAttribute('data-copy-text') || '';
      try {
        await navigator.clipboard.writeText(val);
        const orig = btn.textContent;
        btn.textContent = 'Kopyalandı!';
        setTimeout(() => { btn.textContent = orig; }, 1200);
      } catch {}
    });
  });
})();
</script>
