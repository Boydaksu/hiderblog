<?php

declare(strict_types=1);

/**
 * Admin view (SeriesController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $items
 * @var mixed $rowsHtml
 */
?>
<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yazı Serileri / Kılavuzlar (<?= $e((string) count($items)) ?>)</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Çok bölümlü eğitim ve rehber yazılarını tek seride toplayın. Üye yazılarda otomatik üst bölüm listesi ve alt Önceki/Sonraki bölüm navigasyonu gösterilir.</p>
<?= $rowsHtml ?>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yeni Seri Oluştur</h2>
</div>
<form method="post" action="<?= $e($baseUrl) ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="series-title">Seri Başlığı</label>
<input id="series-title" name="title" type="text" maxlength="255" placeholder="Örn: Sıfırdan PHP 8.4 Rehberi" required>
</div>
<div class="field">
<label for="series-slug">Kalıcı Bağlantı (Slug)</label>
<input id="series-slug" name="slug" type="text" placeholder="Otomatik üretilir">
</div>
<div class="field">
<label for="series-desc">Açıklama</label>
<textarea id="series-desc" name="description" rows="3" placeholder="Bu kılavuz serisi neleri kapsıyor?"></textarea>
</div>
<button type="submit" class="btn btn-primary">Seri Oluştur</button>
</form>
</article>
</section>
