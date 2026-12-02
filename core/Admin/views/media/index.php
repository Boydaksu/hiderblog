<?php

declare(strict_types=1);

/**
 * Admin view (MediaController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var bool $canManage
 * @var array{webp: bool, avif: bool, driver: string} $caps
 * @var string $driverLabel
 * @var array<int, string> $pageLinks
 * @var bool $remoteActive
 * @var mixed $csrf
 * @var mixed $listing
 * @var mixed $search
 * @var mixed $storagePanelHtml
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Görsel Yükle (Otomatik WebP / AVIF &amp; srcset)</h2>
<div class="chip-row"><span class="badge badge-neutral">Motor: <?= $e(strtoupper($caps['driver'])) ?></span><?php if ($caps['webp']): ?><span class="badge badge-ok">WebP Aktif</span><?php else: ?><span class="badge badge-warn">WebP Yok</span><?php endif ?><?php if ($caps['avif']): ?><span class="badge badge-ok">AVIF Aktif</span><?php else: ?><span class="badge badge-neutral">AVIF Desteksiz</span><?php endif ?><span class="badge <?= $remoteActive ? 'badge-ok' : 'badge-neutral' ?>"><?= $e($driverLabel) ?></span><?php if ($canManage): ?><a href="<?= $e($baseUrl . '/orphans') ?>" class="btn btn-ghost btn-sm">Yetim Medya Temizleyici</a><?php endif ?></div>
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
<?php if ($listing['items'] === []): ?>
<div class="empty-state">Medya kütüphanesi boş. Yukarıdan JPG/PNG/WebP görsel yükleyerek otomatik WebP &amp; srcset üretebilirsiniz.</div>
<?php else: ?>
<div class="media-grid"><?php foreach ($listing['items'] as $item):
    $mdSnippet = sprintf('![%s](%s)', $item->altText ?? pathinfo($item->filename, PATHINFO_FILENAME), $item->path);
    ?><article class="media-card"><div class="media-thumb"><?php if ($item->isImage()): ?><img src="<?= $e($item->path) ?>" alt="<?= $e($item->altText ?? $item->filename) ?>" loading="lazy" decoding="async"><?php else: ?><div class="media-doc-icon">PDF</div><?php endif ?></div><div class="media-meta"><strong class="media-name" title="<?= $e($item->filename) ?>"><?= $e($item->filename) ?></strong><div class="sub-path"><?= $e(($item->width !== null && $item->height !== null) ? $item->width . '×' . $item->height . ' • ' : '') ?><?= $e($item->humanSize()) ?></div><div class="chip-row"><span class="badge <?= $item->storageDriver === 'local' ? 'badge-neutral' : 'badge-ok' ?>"><?= $e(strtoupper($item->storageDriver)) ?></span><?php if (!empty($item->variants['webp'])): ?><span class="badge badge-ok" title="WebP srcset">WebP <?= $e(implode('/', array_keys($item->variants['webp']))) ?>w</span><?php endif ?><?php if (!empty($item->variants['avif'])): ?><span class="badge badge-ok">AVIF</span><?php endif ?></div><form method="post" action="<?= $e($baseUrl . '/' . $item->id) ?>" class="media-alt-form"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="text" name="alt_text" value="<?= $e($item->altText ?? '') ?>" placeholder="SEO alt metni..." aria-label="Alt metni"><button type="submit" class="btn btn-ghost btn-sm">Kaydet</button></form><div class="row-actions"><button type="button" class="btn btn-ghost btn-sm" data-copy-text="<?= $e($item->path) ?>">URL</button><button type="button" class="btn btn-ghost btn-sm" data-copy-text="<?= $e($mdSnippet) ?>">Markdown</button><form method="post" action="<?= $e($baseUrl . '/' . $item->id . '/delete') ?>" style="margin:0;margin-left:auto" data-confirm="Bu medya dosyasını diskten kalıcı olarak silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div></div></article><?php endforeach ?></div>
<?php endif ?>
<?php if ($pageLinks !== []): ?><div class="pagination"><?php foreach ($pageLinks as $p => $href): ?><a href="<?= $e($href) ?>" class="<?= $p === $listing['current_page'] ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm' ?>"><?= (int) $p ?></a><?php endforeach ?></div><?php endif ?>
</section>

<?= $storagePanelHtml ?>

<script<?= $view->nonceAttr() ?>>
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
