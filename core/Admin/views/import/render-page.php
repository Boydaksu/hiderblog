<?php

declare(strict_types=1);

/**
 * Admin view (MigrationAdminController::renderPage). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var ?array<string, mixed> $importJob
 * @var list<string> $locales
 * @var string $defaultLocale
 * @var bool $hasImports
 */
?>
<?php if ($importJob !== null): $r = $importJob['report']; ?>
<section class="card stack-md"<?php if (!$importJob['finished']): ?> data-job-runner data-step-url="<?= $e($importJob['step_url']) ?>" data-csrf="<?= $e($csrf) ?>"<?php endif ?>><div class="card-header"><h2 class="card-title">İçe Aktarma #<?= (int) $importJob['id'] ?></h2><span class="badge badge-neutral" data-job-status><?= $e($importJob['status_label']) ?></span></div><progress max="100" value="<?= (int) $importJob['percent'] ?>" style="width:100%" data-job-progress aria-label="İlerleme"></progress><p style="margin:0;font-size:.9rem" data-job-text><?= (int) $importJob['handled'] ?> / <?= (int) $importJob['total'] ?> öğe işlendi</p><p style="margin:0;font-size:.85rem;color:var(--fg-muted)" data-job-counts>Yazı <?= (int) ($r['posts_imported'] ?? 0) ?> &bull; Sayfa <?= (int) ($r['pages_imported'] ?? 0) ?> &bull; Görsel <?= (int) ($r['media_migrated'] ?? 0) ?> &bull; Yönlendirme <?= (int) ($r['redirects_created'] ?? 0) ?> &bull; Yorum <?= (int) ($r['comments_imported'] ?? 0) ?> &bull; Atlanan <?= (int) ($r['skipped'] ?? 0) ?> &bull; Düzeltilen iç bağlantı <?= (int) ($r['links_rewritten'] ?? 0) ?></p><?php if ($importJob['error'] !== null): ?><div class="alert alert-err" role="alert"><?= $e($importJob['error']) ?></div><?php endif ?><?php if (!$importJob['finished']): ?><form method="post" action="<?= $e($importJob['step_url']) ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">Sonraki adımı çalıştır</button></form><?php endif ?><?php if ($importJob['done']): ?><p style="margin:0"><a class="btn btn-primary btn-sm" href="<?= $e($baseUrl . '/report') ?>">Göç raporunu aç: eski adresler yeni sitede çalışıyor mu?</a></p><?php endif ?></section>
<?php endif ?>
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
<select id="wxr-lang" name="lang"><?php foreach ($locales as $loc): ?><option value="<?= $e($loc) ?>"<?= $loc === $defaultLocale ? ' selected' : '' ?>><?= $e(strtoupper($loc)) ?></option><?php endforeach ?></select>
</div>
</div>

<label class="checkbox-item"><input type="checkbox" name="download_images" value="1" checked><span>Eski domain görsellerini indirip otomatik WebP + srcset'e dönüştür</span></label>
<label class="checkbox-item"><input type="checkbox" name="create_redirects" value="1" checked><span>Değişen eski WordPress URL'leri için otomatik 301 kalıcı yönlendirme oluştur</span></label>
<label class="checkbox-item"><input type="checkbox" name="import_comments" value="1" checked><span>Yorumları aktar</span></label>

<div><button type="submit" class="btn btn-primary">WordPress Göçünü Başlat</button></div>
</form>
</section>
