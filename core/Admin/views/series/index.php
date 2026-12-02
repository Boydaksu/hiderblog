<?php

declare(strict_types=1);

/**
 * Admin view (SeriesController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $items
 * @var string $defaultLang
 */
?>
<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yazı Serileri / Kılavuzlar (<?= $e((string) count($items)) ?>)</h2>
</div>
<p class="hint">Çok bölümlü eğitim ve rehber yazılarını tek seride toplayın. Üye yazılarda otomatik üst bölüm listesi ve alt Önceki/Sonraki bölüm navigasyonu gösterilir.</p>
<?php if ($items === []): ?>
<div class="empty-state">Henüz tanımlı yazı serisi yok. Sağdaki formdan ilk eğitim/kılavuz serinizi oluşturabilirsiniz.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Seri / Kılavuz</th><th>Bölümler</th><th>İşlem</th></tr></thead><tbody>
<?php foreach ($items as $s): $id = (int) $s['id']; $publicUrl = '/' . $defaultLang . '/series/' . $s['slug']; ?>
<tr><td data-label="Seri / Kılavuz"><strong><?= $e($s['title']) ?></strong><div class="sub-path"><a href="<?= $e($publicUrl) ?>" target="_blank" rel="noopener"><?= $e($publicUrl) ?></a></div><details style="margin-top:.35rem"><summary class="sub-path" style="cursor:pointer">Düzenle</summary><form method="post" action="<?= $e($baseUrl . '/' . $id) ?>" class="stack-sm" style="margin-top:.5rem"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="text" name="title" value="<?= $e($s['title']) ?>" required><input type="text" name="slug" value="<?= $e($s['slug']) ?>" placeholder="slug"><textarea name="description" rows="2" placeholder="Açıklama"><?= $e($s['description'] ?? '') ?></textarea><button type="submit" class="btn btn-primary btn-sm">Güncelle</button></form></details></td><td data-label="Bölümler"><span class="badge badge-ok"><?= (int) ($s['published_count'] ?? 0) ?> yayında</span> <span class="sub-path">(<?= (int) ($s['post_count'] ?? 0) ?> toplam)</span></td><td data-label="İşlem"><form method="post" action="<?= $e($baseUrl . '/' . $id . '/delete') ?>" data-confirm="Bu yazı serisini silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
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
