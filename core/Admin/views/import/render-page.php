<?php

declare(strict_types=1);

/**
 * Admin view (MigrationAdminController::renderPage). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $jobHtml
 * @var mixed $langOptions
 * @var bool $hasImports
 */
?>
<?= $jobHtml ?>
<?php if (!empty($hasImports) && $jobHtml === ''): ?>
<section class="card stack-sm">
<div class="card-header"><h2 class="card-title">Göç raporu</h2><a class="btn btn-ghost btn-sm" href="<?= $e($baseUrl . '/report') ?>">Raporu aç</a></div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Aktarılan her yazının eski adresinin yeni sitede doğru sayfaya gidip gitmediğini gösterir.</p>
</section>
<?php endif; ?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">WordPress WXR (.xml) Göç Motoru</h2>
<span class="badge badge-ok">XMLReader Stream &bull; Düşük RAM</span>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">WordPress yönetim panelinden (<em>Araçlar &rarr; Dışa Aktar</em>) indirdiğiniz <code>.xml</code> dosyasını yükleyin. Gutenberg blok yorumları temizlenir, <code>[caption]</code>/<code>[gallery]</code> shortcode'ları HTML5'e çevrilir, görseller WebP + srcset'e dönüştürülür ve değişen kalıcı bağlantılar için otomatik 301 yönlendirme oluşturulur. Türkçe karakterli adresler, kategori/etiket arşivleri, RSS, eski görsel adresleri ve <code>?p=123</code> kısa bağlantıları da yönlendirilir; yazılar arasındaki bağlantılar yeni adreslere çevrilir.</p>

<form method="post" action="<?= $e($baseUrl . '/wordpress') ?>" enctype="multipart/form-data" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="grid-2">
<div class="field">
<label for="wxr-file">WordPress WXR (.xml) Dosyası (maks. 32 MB)</label>
<input id="wxr-file" name="wxr_file" type="file" accept=".xml,application/xml,text/xml" required>
</div>
<div class="field">
<label for="wxr-lang">Hedef İçerik Dili</label>
<select id="wxr-lang" name="lang"><?= $langOptions ?></select>
</div>
</div>

<label class="checkbox-item"><input type="checkbox" name="download_images" value="1" checked><span>Eski domain görsellerini indirip otomatik WebP + srcset'e dönüştür</span></label>
<label class="checkbox-item"><input type="checkbox" name="create_redirects" value="1" checked><span>Değişen eski WordPress URL'leri için otomatik 301 kalıcı yönlendirme oluştur</span></label>
<label class="checkbox-item"><input type="checkbox" name="import_comments" value="1" checked><span>Yorumları aktar</span></label>

<div><button type="submit" class="btn btn-primary">WordPress Göçünü Başlat</button></div>
</form>
</section>
