<?php

declare(strict_types=1);

/**
 * Admin view (SeoAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $brokenCount
 * @var array<string, mixed> $brokenReport
 * @var list<array{url: string, status_label: string, error: string, edit_url: string, post_title: string, extra_posts: int}> $brokenRows
 * @var mixed $csrf
 * @var string $hiddenChecked
 * @var mixed $indexNowKey
 * @var mixed $llmsChecked
 * @var array<int, string> $logoChoices
 * @var int $ogLogoId
 * @var mixed $logs404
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
 * @var mixed $redirects
 * @var mixed $siteDesc
 * @var mixed $spec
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
<button type="button" id="tab-seo-general" class="admin-tab is-active" role="tab" aria-selected="true" aria-controls="panel-seo-general" data-tab-btn="seo-general">Genel</button>
<button type="button" id="tab-seo-redirects" class="admin-tab" role="tab" aria-selected="false" aria-controls="panel-seo-redirects" tabindex="-1" data-tab-btn="seo-redirects">Yönlendirmeler (<?= $e((string) count($redirects)) ?>)</button>
<button type="button" id="tab-seo-404" class="admin-tab" role="tab" aria-selected="false" aria-controls="panel-seo-404" tabindex="-1" data-tab-btn="seo-404">Bulunamayan sayfalar (<?= $e((string) count($logs404)) ?>)</button>
<button type="button" id="tab-broken-links" class="admin-tab" role="tab" aria-selected="false" aria-controls="panel-broken-links" tabindex="-1" data-tab-btn="broken-links">Kırık Bağlantılar (<?= $e((string) $brokenCount) ?>)</button>
</div>

<div id="panel-seo-general" class="stack-md" role="tabpanel" aria-labelledby="tab-seo-general" data-tab-panel="seo-general">
<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Arama motorları ve yapay zekâ</h2>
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
<label class="checkbox-item"><input type="checkbox" name="seo_hide_from_search" value="1"<?= $hiddenChecked ?>><span><strong>Siteyi arama motorlarından gizle</strong> (lansman öncesi): <code>robots.txt</code> her şeyi kapatır, sayfalar <code>noindex</code> alır, site haritası boşalır. Yayına çıkarken kapatın.</span></label>
<label class="checkbox-item"><input type="checkbox" name="llms_txt_enabled" value="1"<?= $llmsChecked ?>><span>Dinamik <code>/llms.txt</code> uç noktasını etkinleştir</span></label>
<label class="checkbox-item"><input type="checkbox" name="markdown_endpoint" value="1"<?= $mdChecked ?>><span>AI botları için <code>.md</code> / <code>Accept: text/markdown</code> çıktısını etkinleştir</span></label>
<div class="field">
<label for="seo-indexnow">IndexNow API Anahtarı (Doğrulama: <code>/<?= $e($indexNowKey) ?>.txt</code>)</label>
<input id="seo-indexnow" name="indexnow_key" type="text" value="<?= $e($indexNowKey) ?>" pattern="[a-fA-F0-9]{16,64}">
</div>
<button type="submit" class="btn btn-primary">Kaydet</button>
</form>
</article>
</section>

<?php if (!empty($ogEnabled)): ?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Sosyal medya görseli</h2>
<div class="row-actions">
<span class="badge <?= $e($ogStats['gd_available'] ? 'badge-ok' : 'badge-err') ?>"><?= $e($ogStats['gd_available'] ? 'PHP GD Aktif' : 'GD Eksik') ?></span>
<span class="badge badge-neutral"><?= $ogStats['files'] ?> önbellek (<?= $e($ogCacheKb) ?> KB)</span>
<form method="post" action="<?= $e($baseUrl . '/og-purge') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">OG Önbelleği Temizle</button></form>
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
<select id="og-logo" name="og_logo_media_id"><option value="0">Varsayılan Site Monogramı</option><?php foreach ($logoChoices as $mid => $fname): ?><option value="<?= (int) $mid ?>"<?= $ogLogoId === $mid ? ' selected' : '' ?>><?= $e($fname) ?></option><?php endforeach ?></select>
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
<h2 class="card-title">Sayfa ön yükleme</h2>
<?php if ($spec['enabled']): ?><span class="badge badge-ok">Aktif (<?= $e($spec['mode'] . ' / ' . $spec['eagerness']) ?>)</span><?php else: ?><span class="badge badge-neutral">Kapalı</span><?php endif ?>
</div>
<p class="hint">Modern tarayıcılarda fare linkin üzerine geldiğinde arka planda anlık ön yükleme/ön oluşturma (<code>&lt;script type="speculationrules"&gt;</code>) yapar. Admin, <code>/go/</code> affiliate ve API yolları otomatik hariç tutulur.</p>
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
<pre class="code-block scroll-box"><code><?= $e($specPreviewJson) ?></code></pre>
</div>
</div>
</section>
<?php endif; ?>
</div>

<div id="panel-seo-redirects" class="stack-md" role="tabpanel" aria-labelledby="tab-seo-redirects" data-tab-panel="seo-redirects" hidden>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yönlendirme ekle</h2>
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
<button type="submit" class="btn btn-primary">Yönlendirme ekle</button>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yönlendirmeler (<?= $e((string) count($redirects)) ?>)</h2>
</div>
<?php if ($redirects === []): ?>
<div class="empty-state">Henüz tanımlı 301/410 yönlendirme yok. Yayınlanmış bir yazının slug'ı değiştiğinde otomatik 301 oluşturulur.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Kaynak Yol</th><th>Hedef URL</th><th>Kod</th><th>Hit</th><th>İşlem</th></tr></thead><tbody>
<?php foreach ($redirects as $r): ?>
<tr><td data-label="Kaynak Yol"><code><?= $e($r['source_path']) ?></code></td><td data-label="Hedef URL"><?php if ($r['target_url'] !== null): ?><code><?= $e($r['target_url']) ?></code><?php else: ?><span class="sub-path">Kalıcı Kaldırıldı</span><?php endif ?></td><td data-label="Kod"><span class="badge <?= (int) $r['status_code'] === 410 ? 'badge-err' : 'badge-ok' ?>"><?= (int) $r['status_code'] ?></span></td><td data-label="Hit"><?= (int) ($r['hits'] ?? 0) ?></td><td data-label="İşlem"><form method="post" action="<?= $e($baseUrl . '/redirects/' . (int) $r['id'] . '/delete') ?>" data-confirm="Bu yönlendirmeyi silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>
</div>

<div id="panel-seo-404" class="stack-md" role="tabpanel" aria-labelledby="tab-seo-404" data-tab-panel="seo-404" hidden>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Bulunamayan sayfalar (<?= $e((string) count($logs404)) ?>)</h2>
</div>
<?php if ($logs404 === []): ?>
<div class="empty-state">Henüz bulunamayan sayfa kaydı yok.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Kırık Yol / Referrer</th><th>Hit</th><th>Son Görülme</th><th>Hızlı 301 Dönüştür</th><th>Sil</th></tr></thead><tbody>
<?php foreach ($logs404 as $log): ?>
<tr><td data-label="Kırık Yol / Referrer"><code><?= $e($log['path']) ?></code><div class="sub-path"><?= $e($log['referrer'] ?? 'Doğrudan') ?></div></td><td data-label="Hit"><strong><?= (int) ($log['hits'] ?? 0) ?></strong></td><td data-label="Son Görülme"><?= $e($log['last_seen_at'] ?? '') ?></td><td data-label="Hızlı 301 Dönüştür"><form method="post" action="<?= $e($baseUrl . '/404/' . (int) $log['id'] . '/redirect') ?>" class="row-actions"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input class="input-sm" type="text" name="target_url" placeholder="/tr/hedef-yazi" style="width:170px"><button type="submit" class="btn btn-primary btn-sm">301 Yap</button></form></td><td data-label="Sil"><form method="post" action="<?= $e($baseUrl . '/404/' . (int) $log['id'] . '/delete') ?>" data-confirm="Bu 404 kaydını silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>
</div>

<div id="panel-broken-links" class="stack-md" role="tabpanel" aria-labelledby="tab-broken-links" data-tab-panel="broken-links" hidden>
<section class="card stack-md" id="broken-links">
<div class="card-header">
<h2 class="card-title">Kırık dış bağlantılar (<?= $e((string) $brokenCount) ?>)</h2>
<div class="chip-row">
<?php if ($brokenReport['scanned_at'] === null): ?><span class="badge badge-info">Henüz taranmadı</span><?php elseif ($brokenCount > 0): ?><span class="badge badge-err"><?= (int) $brokenCount ?> kırık link</span><?php else: ?><span class="badge badge-ok">Tüm linkler sağlıklı</span><?php endif ?>
<form method="post" action="<?= $e($baseUrl . '/broken-links/scan') ?>">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-primary btn-sm">Dış Linkleri Şimdi Tara</button>
</form>
</div>
</div>
<p class="hint"><?php if ($brokenReport['scanned_at'] !== null): ?>Son tarama: <?= $e($brokenReport['scanned_at']) ?> — <?= (int) $brokenReport['posts_scanned'] ?> yazı, <?= (int) $brokenReport['unique_urls_checked'] ?>/<?= (int) $brokenReport['unique_urls_total'] ?> benzersiz dış URL denetlendi.<?php else: ?>Yayımlanmış yazılardaki dış bağlantılar HTTP HEAD / Range GET ile taranır (yerel/özel ağ adresleri hariç tutulur).<?php endif ?></p>
<?php if ($brokenRows === []): ?>
<p class="empty-state">Kırık dış bağlantı tespit edilmedi.</p>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Kırık Dış URL</th><th>Durum</th><th>Bulunduğu Yazı</th><th>URL Değiştir</th><th>Yoksay</th></tr></thead><tbody>
<?php foreach ($brokenRows as $b): ?>
<tr><td data-label="Kırık Dış URL"><code class="break-anywhere"><?= $e($b['url']) ?></code><?php if ($b['error'] !== ''): ?><div class="text-muted" style="font-size:.76rem"><?= $e($b['error']) ?></div><?php endif ?></td><td data-label="Durum"><span class="badge badge-err"><?= $e($b['status_label']) ?></span></td><td data-label="Bulunduğu Yazı"><a href="<?= $e($b['edit_url']) ?>"><?= $e($b['post_title']) ?></a><?php if ($b['extra_posts'] > 0): ?> <span class="text-muted">(+<?= (int) $b['extra_posts'] ?> yazı)</span><?php endif ?></td><td data-label="URL Değiştir"><form method="post" action="<?= $e($baseUrl . '/broken-links/replace') ?>" class="inline-form"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="post_id" value="0"><input type="hidden" name="old_url" value="<?= $e($b['url']) ?>"><input type="url" name="new_url" placeholder="https://yeni-adres..." required style="min-width:190px"><button type="submit" class="btn btn-primary btn-sm">Güncelle</button></form></td><td data-label="Yoksay"><form method="post" action="<?= $e($baseUrl . '/broken-links/dismiss') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="url" value="<?= $e($b['url']) ?>"><button type="submit" class="btn btn-ghost btn-sm">Yoksay</button></form></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>
</div>
</div>
