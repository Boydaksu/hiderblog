<?php

declare(strict_types=1);

/**
 * Admin view (SeoAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $brokenBadge
 * @var mixed $brokenCount
 * @var mixed $brokenMeta
 * @var mixed $brokenRows
 * @var mixed $csrf
 * @var mixed $indexNowKey
 * @var mixed $llmsChecked
 * @var mixed $logoOptions
 * @var mixed $logs404
 * @var mixed $logs404Rows
 * @var mixed $mdChecked
 * @var mixed $ogAccent
 * @var mixed $ogCacheKb
 * @var mixed $ogEnabledChecked
 * @var mixed $ogModeAlwaysSel
 * @var mixed $ogModeFallbackSel
 * @var mixed $ogPreviewUrl
 * @var mixed $ogStats
 * @var mixed $ogThemeLightSel
 * @var mixed $ogThemeMidnightSel
 * @var mixed $ogThemeOceanSel
 * @var mixed $redirectRows
 * @var mixed $redirects
 * @var mixed $siteDesc
 * @var mixed $spec
 * @var mixed $specBadge
 * @var mixed $specEagConservative
 * @var mixed $specEagEager
 * @var mixed $specEagModerate
 * @var mixed $specEnabledChecked
 * @var mixed $specModeBoth
 * @var mixed $specModePrefetch
 * @var mixed $specModePrerender
 * @var mixed $specPreviewJson
 */
?>
<div data-tab-group="seo">
<div class="admin-tabs" role="tablist" aria-label="SEO ve GEO bölümleri">
<button type="button" class="admin-tab is-active" role="tab" aria-selected="true" data-tab-btn="seo-general">Genel SEO &amp; GEO</button>
<button type="button" class="admin-tab" role="tab" aria-selected="false" data-tab-btn="seo-redirects">301 / 410 Yönlendirmeler (<?= $e((string) count($redirects)) ?>)</button>
<button type="button" class="admin-tab" role="tab" aria-selected="false" data-tab-btn="seo-404">404 Avcısı (<?= $e((string) count($logs404)) ?>)</button>
<button type="button" class="admin-tab" role="tab" aria-selected="false" data-tab-btn="broken-links">Kırık Bağlantılar (<?= $e((string) $brokenCount) ?>)</button>
</div>

<div class="stack-md" data-tab-panel="seo-general">
<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">2026 GEO &amp; IndexNow Ayarları</h2>
<div class="chip-row">
<a href="/llms.txt" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">/llms.txt</a>
<a href="/sitemap.xml" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">/sitemap.xml</a>
<a href="/feed.json" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">/feed.json</a>
<a href="/feed.xml" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">/feed.xml</a>
</div>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="seo-site-desc">Site Açıklaması (llms.txt &amp; Schema)</label>
<textarea id="seo-site-desc" name="site_description" rows="2" maxlength="320"><?= $e($siteDesc) ?></textarea>
</div>
<label class="checkbox-item"><input type="checkbox" name="llms_txt_enabled" value="1"<?= $llmsChecked ?>><span>Dinamik <code>/llms.txt</code> uç noktasını etkinleştir</span></label>
<label class="checkbox-item"><input type="checkbox" name="markdown_endpoint" value="1"<?= $mdChecked ?>><span>AI botları için <code>.md</code> / <code>Accept: text/markdown</code> çıktısını etkinleştir</span></label>
<div class="field">
<label for="seo-indexnow">IndexNow API Anahtarı (Doğrulama: <code>/<?= $e($indexNowKey) ?>.txt</code>)</label>
<input id="seo-indexnow" name="indexnow_key" type="text" value="<?= $e($indexNowKey) ?>" pattern="[a-fA-F0-9]{16,64}">
</div>
<button type="submit" class="btn btn-primary">SEO / GEO Ayarlarını Kaydet</button>
</form>
</article>
</section>

<?php if (!empty($ogEnabled)): ?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Dinamik OG (1200&times;630) Sosyal Medya Görsel Üreticisi</h2>
<div class="row-actions">
<span class="badge <?= $e($ogStats['gd_available'] ? 'badge-ok' : 'badge-err') ?>"><?= $e($ogStats['gd_available'] ? 'PHP GD Aktif' : 'GD Eksik') ?></span>
<span class="badge badge-neutral"><?= $ogStats['files'] ?> önbellek (<?= $e($ogCacheKb) ?> KB)</span>
<form method="post" action="<?= $e($baseUrl . '/og-purge') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">OG Önbelleği Temizle</button></form>
</div>
</div>
<div class="grid-2">
<form method="post" action="<?= $e($baseUrl . '/og-settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="og_enabled" value="1"<?= $ogEnabledChecked ?>><span>Dinamik 1200&times;630 PNG OG görsel üreticisini etkinleştir (<code>/og/{lang}/{slug}.png</code>)</span></label>
<div class="grid-2">
<div class="field">
<label for="og-mode">Kullanım Modu</label>
<select id="og-mode" name="og_mode">
<option value="fallback"<?= $ogModeFallbackSel ?>>Öne Çıkan Görsel Yoksa Üret</option>
<option value="always"<?= $ogModeAlwaysSel ?>>Tüm Yazılarda Dinamik OG Kullan</option>
</select>
</div>
<div class="field">
<label for="og-theme">Şablon Teması</label>
<select id="og-theme" name="og_theme">
<option value="midnight"<?= $ogThemeMidnightSel ?>>Midnight (Koyu)</option>
<option value="ocean"<?= $ogThemeOceanSel ?>>Ocean (Lacivert)</option>
<option value="light"<?= $ogThemeLightSel ?>>Light (Açık)</option>
</select>
</div>
</div>
<div class="grid-2">
<div class="field">
<label for="og-accent">Vurgu Rengi</label>
<input id="og-accent" name="og_accent_color" type="color" value="<?= $e($ogAccent) ?>" style="height:40px;padding:2px">
</div>
<div class="field">
<label for="og-logo">Logo (Medya Kütüphanesi)</label>
<select id="og-logo" name="og_logo_media_id"><?= $logoOptions ?></select>
</div>
</div>
<button type="submit" class="btn btn-primary">OG Şablon Ayarlarını Kaydet</button>
</form>
<div class="stack-sm">
<strong style="font-size:.88rem">Canlı 1200&times;630 Önizleme</strong>
<img src="<?= $e($ogPreviewUrl) ?>" alt="Dinamik 1200x630 OG Önizleme" width="1200" height="630" style="width:100%;height:auto;border-radius:10px;border:1px solid var(--border)">
</div>
</div>
</section>
<?php endif; ?>

<?php if (!empty($speculationEnabled)): ?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Speculation Rules API (0ms Sayfa Geçişi)</h2>
<?= $specBadge ?>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Modern tarayıcılarda fare linkin üzerine geldiğinde arka planda anlık ön yükleme/ön oluşturma (<code>&lt;script type="speculationrules"&gt;</code>) yapar. Admin, <code>/go/</code> affiliate ve API yolları otomatik hariç tutulur.</p>
<div class="grid-2">
<form method="post" action="<?= $e($baseUrl . '/speculation-settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="speculation_enabled" value="1"<?= $specEnabledChecked ?>><span>Speculation Rules ön yüklemeyi etkinleştir</span></label>
<div class="grid-2">
<div class="field">
<label for="spec-mode">Yükleme Modu</label>
<select id="spec-mode" name="speculation_mode">
<option value="prerender"<?= $specModePrerender ?>>Prerender (0ms Tam Ön Oluşturma)</option>
<option value="prefetch"<?= $specModePrefetch ?>>Prefetch (Hafif HTML Ön Yükleme)</option>
<option value="both"<?= $specModeBoth ?>>Hibrit (Prerender + Conservative Prefetch)</option>
</select>
</div>
<div class="field">
<label for="spec-eagerness">Tetikleme Hassasiyeti (Eagerness)</label>
<select id="spec-eagerness" name="speculation_eagerness">
<option value="moderate"<?= $specEagModerate ?>>Moderate (Hover / 200ms — Önerilen)</option>
<option value="conservative"<?= $specEagConservative ?>>Conservative (Tıklama Başlangıcı)</option>
<option value="eager"<?= $specEagEager ?>>Eager (Görünür Linkler)</option>
</select>
</div>
</div>
<div class="field">
<label for="spec-excludes">Ek Hariç Tutulacak Yollar (Her satıra bir kalıp)</label>
<textarea id="spec-excludes" name="speculation_exclude_paths" rows="3" placeholder="/uyelik/*&#10;/sepet/*"><?= $e($spec['exclude_paths']) ?></textarea>
</div>
<button type="submit" class="btn btn-primary">Speculation Rules Ayarlarını Kaydet</button>
</form>
<div class="stack-sm">
<strong style="font-size:.88rem">Üretilen <code>&lt;script type="speculationrules"&gt;</code> Çıktısı</strong>
<pre style="margin:0;padding:.8rem;border-radius:10px;background:var(--bg);border:1px solid var(--border);font-size:.78rem;max-height:260px;overflow:auto"><code><?= $e($specPreviewJson) ?></code></pre>
</div>
</div>
</section>
<?php endif; ?>
</div>

<div class="stack-md" data-tab-panel="seo-redirects" hidden>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yeni 301 / 410 Yönlendirme Ekle</h2>
</div>
<form method="post" action="<?= $e($baseUrl . '/redirects') ?>" class="grid-2">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="red-source">Kaynak Yol</label>
<input id="red-source" name="source_path" type="text" placeholder="/eski-yazi-linki" required>
</div>
<div class="field">
<label for="red-target">Hedef URL (410 için boş bırakın)</label>
<input id="red-target" name="target_url" type="text" placeholder="/tr/yeni-yazi-linki">
</div>
<div class="field">
<label for="red-code">HTTP Durum Kodu</label>
<select id="red-code" name="status_code">
<option value="301">301 Kalıcı Yönlendirme</option>
<option value="302">302 Geçici Yönlendirme</option>
<option value="410">410 Kalıcı Olarak Kaldırıldı (Gone)</option>
</select>
</div>
<div style="display:flex;align-items:flex-end">
<button type="submit" class="btn btn-primary">Yönlendirme Kaydet</button>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Aktif Yönlendirmeler (<?= $e((string) count($redirects)) ?>)</h2>
</div>
<?= $redirectRows ?>
</section>
</div>

<div class="stack-md" data-tab-panel="seo-404" hidden>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">404 Avcısı (<?= $e((string) count($logs404)) ?>)</h2>
</div>
<?= $logs404Rows ?>
</section>
</div>

<div class="stack-md" data-tab-panel="broken-links" hidden>
<section class="card stack-md" id="broken-links">
<div class="card-header">
<h2 class="card-title">Kırık Dış Link Avcısı (<?= $e((string) $brokenCount) ?>)</h2>
<div class="chip-row">
<?= $brokenBadge ?>
<form method="post" action="<?= $e($baseUrl . '/broken-links/scan') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-primary btn-sm">Dış Linkleri Şimdi Tara</button>
</form>
</div>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.88rem"><?= $brokenMeta ?></p>
<?= $brokenRows ?>
</section>
</div>
</div>
