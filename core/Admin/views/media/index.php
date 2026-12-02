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
<label for="media-file">Görsel veya PDF Seçin / Sürükle-Bırak (Çoklu destekli, maks. 12 MB)</label>
<input id="media-file" name="file" type="file" accept="image/jpeg,image/png,image/webp,image/avif,image/gif,application/pdf" multiple required>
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

  const form = document.getElementById('media-upload-form');
  const fileInput = document.getElementById('media-file');
  const altInput = document.getElementById('media-alt');
  const statusEl = document.getElementById('upload-status');
  if (form && fileInput && window.HiderAdmin) {
    const uploadFiles = async (files) => {
      const list = Array.from(files || []);
      if (list.length === 0) return;
      let okCount = 0;
      const errors = [];
      for (let i = 0; i < list.length; i++) {
        if (statusEl) {
          statusEl.textContent = `${i + 1}/${list.length} yükleniyor (${list[i].name})...`;
        }
        const fd = new FormData();
        fd.append('file', list[i]);
        if (altInput && altInput.value.trim()) {
          fd.append('alt_text', altInput.value.trim());
        }
        try {
          const res = await window.HiderAdmin.request(form.action, { method: 'POST', body: fd });
          const data = await res.json();
          if (res.ok && data.ok) {
            okCount++;
          } else {
            errors.push(`${list[i].name}: ${data.error || 'Hata'}`);
          }
        } catch {
          errors.push(`${list[i].name}: Bağlantı hatası`);
        }
      }
      if (statusEl) {
        statusEl.textContent = errors.length
          ? `${okCount}/${list.length} yüklendi. Hata: ${errors.join('; ')}`
          : `${okCount}/${list.length} dosya başarıyla yüklendi! Yenileniyor...`;
      }
      if (okCount > 0) {
        setTimeout(() => window.location.reload(), 400);
      }
    };

    form.addEventListener('submit', (event) => {
      if (fileInput.files && fileInput.files.length > 0) {
        event.preventDefault();
        uploadFiles(fileInput.files);
      }
    });
    form.addEventListener('dragover', (event) => {
      if (event.dataTransfer && Array.from(event.dataTransfer.types || []).includes('Files')) {
        event.preventDefault();
        form.classList.add('drop-active');
      }
    });
    form.addEventListener('dragleave', () => form.classList.remove('drop-active'));
    form.addEventListener('drop', (event) => {
      form.classList.remove('drop-active');
      const files = event.dataTransfer && event.dataTransfer.files;
      if (files && files.length > 0) {
        event.preventDefault();
        uploadFiles(files);
      }
    });
  }
})();
</script>
