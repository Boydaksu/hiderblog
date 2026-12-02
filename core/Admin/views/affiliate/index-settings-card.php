<?php

declare(strict_types=1);

/**
 * Admin view (AffiliateAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $autoCloakChecked
 * @var mixed $baseUrl
 * @var array<int, string> $codeChoices
 * @var int $selectedCode
 * @var mixed $csrf
 * @var mixed $disclosureChecked
 * @var mixed $enabledChecked
 * @var mixed $ignoreBotsChecked
 * @var mixed $newTabChecked
 * @var mixed $prefix
 * @var mixed $settings
 */
?>
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Maskeleme &amp; SEO Ayarları</h2>
<span class="badge <?= $e($settings['affiliate_enabled'] ? 'badge-ok' : 'badge-warn') ?>"><?= $e($settings['affiliate_enabled'] ? 'Aktif' : 'Duraklatıldı') ?></span>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item">
<input type="checkbox" name="affiliate_enabled" value="1"<?= $enabledChecked ?>>
<span>Affiliate yönlendiriciyi ve otomatik <code>rel="sponsored nofollow"</code> filtresini etkinleştir</span>
</label>
<div class="grid-2">
<div class="field">
<label for="aff-prefix">URL Öneki (Varsayılan: <code>go</code>)</label>
<input id="aff-prefix" name="affiliate_prefix" type="text" value="<?= $e($prefix) ?>" pattern="[a-z][a-z0-9\-]{1,20}" required>
</div>
<div class="field">
<label for="aff-code">HTTP Yönlendirme Kodu</label>
<select id="aff-code" name="affiliate_redirect_code"><?php foreach ($codeChoices as $val => $label): ?><option value="<?= (int) $val ?>"<?= $val === $selectedCode ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select>
</div>
</div>
<label class="checkbox-item">
<input type="checkbox" name="affiliate_open_new_tab" value="1"<?= $newTabChecked ?>>
<span>İçerik içindeki affiliate linklerine otomatik <code>target="_blank"</code> ekle</span>
</label>
<label class="checkbox-item">
<input type="checkbox" name="affiliate_auto_cloak_urls" value="1"<?= $autoCloakChecked ?>>
<span>Yazılarda geçen ham hedef URL'leri otomatik <code>/<?= $e($prefix) ?>/slug</code> adresine maskele</span>
</label>
<label class="checkbox-item">
<input type="checkbox" name="affiliate_ignore_bots" value="1"<?= $ignoreBotsChecked ?>>
<span>Arama / AI bot ziyaretlerini tıklama sayacından hariç tut</span>
</label>
<label class="checkbox-item">
<input type="checkbox" name="affiliate_disclosure_enabled" value="1"<?= $disclosureChecked ?? '' ?>>
<span>Affiliate bağlantısı içeren yazıların başına yasal bilgilendirme kutusu ekle</span>
</label>
<div class="field">
<label for="aff-disclosure-text">Bilgilendirme Kutusu Metni</label>
<textarea id="aff-disclosure-text" name="affiliate_disclosure_text" rows="2" maxlength="500"><?= $e((string) ($settings['affiliate_disclosure_text'] ?? '')) ?></textarea>
</div>
<button type="submit" class="btn btn-primary">Affiliate Ayarlarını Kaydet</button>
</form>
</article>
