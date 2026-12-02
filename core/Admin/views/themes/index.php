<?php

declare(strict_types=1);

/**
 * Admin view (ThemeAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var array{color_mode: string, logo_url: string, favicon_url: string, accent_color: string, footer_text: string, footer_links: list<array{label: string, href: string}>} $appearance
 * @var list<array{slug: string, name: string, version: string, description: string, parent: ?string, is_child: bool, active: bool}> $themes
 * @var mixed $discovered
 * @var string $colorMode
 * @var array<string, string> $colorModes
 * @var string $footerLinksText
 * @var string $baseUrl
 * @var string $csrf
 */
$accentValue = $appearance['accent_color'] !== '' ? $appearance['accent_color'] : '#a8361a';
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Görünüm &amp; Tema Özelleştirici</h2>
<span class="badge badge-neutral">100/100 CWV Uyumlu</span>
</div>
<form method="post" action="<?= $e($baseUrl . '/appearance') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<fieldset class="stack-sm">
<legend>Sitenin renk modu</legend>
<?php foreach ($colorModes as $value => $label): ?>
<label class="checkbox-item"><input type="radio" name="color_mode" value="<?= $e($value) ?>"<?= $value === $colorMode ? ' checked' : '' ?>><span><?= $e($label) ?></span></label>
<?php endforeach; ?>
</fieldset>

<div class="grid-2">
<div class="field">
<label for="th-logo">Site Logosu URL (Opsiyonel)</label>
<input id="th-logo" name="logo_url" type="text" value="<?= $e($appearance['logo_url']) ?>" placeholder="/uploads/logo.webp veya https://...">
<small class="help">Doldurulursa üst başlıkta site adının yanında logo gösterilir.</small>
</div>
<div class="field">
<label for="th-favicon">Favicon URL (Opsiyonel)</label>
<input id="th-favicon" name="favicon_url" type="text" value="<?= $e($appearance['favicon_url']) ?>" placeholder="/uploads/favicon.png veya https://...">
</div>
</div>

<div class="grid-2">
<div class="field">
<label for="th-accent">Vurgu Rengi (<code>--accent</code>)</label>
<div class="row-actions">
<input id="th-accent" name="accent_color" type="color" value="<?= $e($accentValue) ?>" style="width:3.25rem;height:2.4rem;padding:2px">
<label class="checkbox-item"><input type="checkbox" name="accent_reset" value="1"<?= $appearance['accent_color'] === '' ? ' checked' : '' ?>><span>Varsayılan tema rengini kullan</span></label>
</div>
</div>
<div class="field">
<label for="th-footer-text">Altbilgi Telif Metni (Opsiyonel)</label>
<input id="th-footer-text" name="footer_text" type="text" maxlength="200" value="<?= $e($appearance['footer_text']) ?>" placeholder="© 2026 Site Adı. Tüm hakları saklıdır.">
</div>
</div>

<div class="field">
<label for="th-footer-links">Altbilgi Ek Bağlantıları (Her satıra bir tane)</label>
<textarea id="th-footer-links" name="footer_links" rows="3" placeholder="Hakkında | /tr/hakkinda&#10;Gizlilik | /tr/gizlilik"><?= $e($footerLinksText) ?></textarea>
<small class="help">Biçim: <code>Etiket | /yol</code> veya <code>Etiket | https://...</code></small>
</div>

<div><button type="submit" class="btn btn-primary">Görünüm Ayarlarını Kaydet</button></div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Temalar &amp; Child-Theme Motoru (<?= $e((string) count($discovered)) ?>)</h2>
<span class="badge badge-ok">Saf PHP &bull; 100/100 CWV</span>
</div>
<div class="grid-2"><?php foreach ($themes as $t): ?>
<article class="card stack-sm"><div class="card-header"><h3 class="card-title"><?= $e($t['name']) ?> <span class="sub-path">v<?= $e($t['version']) ?></span></h3><?php if ($t['active']): ?><span class="badge badge-ok">Aktif Tema</span><?php elseif ($t['is_child']): ?><span class="badge badge-neutral">Alt Tema (Child)</span><?php else: ?><span class="badge badge-neutral">Ana Tema</span><?php endif ?></div><p style="margin:0;color:var(--fg-muted);font-size:.88rem"><?= $e($t['description']) ?></p><?php if ($t['parent'] !== null): ?><div class="sub-path">Ebeveyn Tema: <code><?= $e($t['parent']) ?></code></div><?php endif ?><div class="row-actions" style="justify-content:space-between;margin-top:.5rem"><span class="sub-path">themes/<?= $e($t['slug']) ?></span><?php if ($t['active']): ?><span class="sub-path">Şu anda yayında</span><?php else: ?><form method="post" action="<?= $e($baseUrl . '/' . $t['slug'] . '/activate') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-primary btn-sm">Etkinleştir</button></form><?php endif ?></div></article>
<?php endforeach ?></div>
</section>