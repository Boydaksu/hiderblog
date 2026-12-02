<?php

declare(strict_types=1);

/**
 * Admin view (AdsAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var bool $editing
 * @var mixed $csrf
 * @var array<string, string> $deviceChoices
 * @var string $slotDeviceValue
 * @var mixed $enabledChecked
 * @var mixed $formAction
 * @var mixed $formHeading
 * @var mixed $modeLabel
 * @var mixed $onPagesChecked
 * @var mixed $paraHiddenStyle
 * @var array<string, string> $positionChoices
 * @var string $slotPositionValue
 * @var mixed $responsiveSelected
 * @var mixed $serverSelected
 * @var mixed $settings
 * @var mixed $slotActiveChecked
 * @var mixed $slotHtml
 * @var mixed $slotName
 * @var mixed $slotParaIdx
 * @var mixed $slots
 * @var mixed $stats
 * @var mixed $submitLabel
 * @var list<array<string, mixed>> $slotRows
 */
?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Toplam Reklam Slotu</span>
<span class="stat-value"><?= $stats['total'] ?></span>
<span class="stat-sub"><?= $stats['active'] ?> aktif &bull; <?= $stats['inactive'] ?> pasif</span>
</div>
<div class="stat-card">
<span class="stat-label">Paragraf İçi Slotlar</span>
<span class="stat-value"><?= $stats['after_paragraph'] ?></span>
<span class="stat-sub">DOM/HTML5 güvenli enjeksiyon</span>
</div>
<div class="stat-card">
<span class="stat-label">Cihaz Bazlı Slotlar</span>
<span class="stat-value"><?= $stats['desktop_only'] ?> / <?= $stats['mobile_only'] ?></span>
<span class="stat-sub">Masaüstü / Mobil özel kod</span>
</div>
<div class="stat-card">
<span class="stat-label">Teslimat Modu</span>
<span class="stat-value"><?= $e($modeLabel) ?></span>
<span class="stat-sub"><?= $stats['sidebar'] ?> sidebar slotu</span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title"><?= $e($formHeading) ?></h2>
<?php if ($editing): ?><a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">Yeni Ekle</a><?php endif ?>
</div>
<form method="post" action="<?= $e($formAction) ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="ad-name">Slot Adı</label>
<input id="ad-name" name="name" type="text" maxlength="100" value="<?= $e($slotName) ?>" placeholder="Örn: Yazı İçi 2. Paragraf Banner" required>
</div>
<div class="grid-2">
<div class="field">
<label for="ad-position">Konum</label>
<select id="ad-position" name="position"><?php foreach ($positionChoices as $val => $label): ?><option value="<?= $e($val) ?>"<?= $val === $slotPositionValue ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select>
</div>
<div class="field">
<label for="ad-device">Hedef Cihaz</label>
<select id="ad-device" name="device"><?php foreach ($deviceChoices as $val => $label): ?><option value="<?= $e($val) ?>"<?= $val === $slotDeviceValue ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select>
</div>
</div>
<div class="field" id="ad-paragraph-wrap"<?= $paraHiddenStyle ?>>
<label for="ad-paragraph-index">Kaçıncı Paragraftan Sonra? (1–255)</label>
<input id="ad-paragraph-index" name="paragraph_index" type="number" min="1" max="255" value="<?= $slotParaIdx ?>">
</div>
<div class="field">
<label for="ad-html">Reklam HTML / AdSense / Banner Kodu</label>
<textarea id="ad-html" name="html_code" rows="6" style="font-family:var(--font-mono);font-size:.85rem" placeholder="&lt;div class=&quot;banner&quot;&gt;...&lt;/div&gt;" required><?= $e($slotHtml) ?></textarea>
</div>
<label class="checkbox-item">
<input type="checkbox" name="is_active" value="1"<?= $slotActiveChecked ?>>
<span>Bu reklam slotunu aktif olarak yayınla</span>
</label>
<button type="submit" class="btn btn-primary"><?= $e($submitLabel) ?></button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Genel Reklam &amp; Cihaz Teslimat Ayarları</h2>
<span class="badge <?= $e($settings['ads_enabled'] ? 'badge-ok' : 'badge-warn') ?>"><?= $e($settings['ads_enabled'] ? 'Aktif' : 'Duraklatıldı') ?></span>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item">
<input type="checkbox" name="ads_enabled" value="1"<?= $enabledChecked ?>>
<span>Site genelinde akıllı reklam enjeksiyonunu etkinleştir</span>
</label>
<div class="field">
<label for="ads-delivery-mode">Cihaz Ayrımı Modu</label>
<select id="ads-delivery-mode" name="ads_delivery_mode">
<option value="responsive"<?= $responsiveSelected ?>>CSS Medya Sorgusu — önerilen; sayfalar önbellekte kalır</option>
<option value="server"<?= $serverSelected ?>>Sunucu Tarafı (cihaz algılama) — cihaza özel alan varsa sayfalar önbelleğe alınmaz</option>
</select>
</div>
<div class="grid-2">
<div class="field">
<label for="ads-label">Reklam Etiketi (Boş = Gizli)</label>
<input id="ads-label" name="ads_label" type="text" maxlength="40" value="<?= $e($settings['ads_label']) ?>" placeholder="Reklam">
</div>
<div class="field">
<label for="ads-min-p">Min. Paragraf Sayısı</label>
<input id="ads-min-p" name="ads_min_paragraphs" type="number" min="1" max="50" value="<?= $settings['ads_min_paragraphs'] ?>">
</div>
</div>
<label class="checkbox-item">
<input type="checkbox" name="ads_on_pages" value="1"<?= $onPagesChecked ?>>
<span>Statik sayfalarda (<code>page</code>) da içerik içi reklam göster</span>
</label>
<div class="field">
<label for="ads-excluded-slugs">Hariç Tutulan Yazı / Kategori Slug'ları (virgül veya satırla)</label>
<textarea id="ads-excluded-slugs" name="ads_excluded_slugs" rows="2" maxlength="2000" placeholder="sponsorlu-yazi, duyurular"><?= $e((string) ($settings['ads_excluded_slugs'] ?? '')) ?></textarea>
</div>
<div class="field">
<label for="ads-head-code">AdSense Auto-Ads / <code>&lt;head&gt;</code> Reklam Kodu</label>
<textarea id="ads-head-code" name="ads_head_code" rows="3" maxlength="10000" style="font-family:var(--font-mono);font-size:.82rem" placeholder="&lt;script async src=&quot;...&quot;&gt;&lt;/script&gt;"><?= $e((string) ($settings['ads_head_code'] ?? '')) ?></textarea>
</div>
<?php if (!empty($customCsp)): ?>
<p class="alert alert-warn">Güvenlik ayarlarında özel bir Content-Security-Policy tanımlı. Reklam kodlarının script, iframe ve bağlantı kaynakları bu politikaya otomatik <strong>eklenmez</strong>; reklam ağının alan adlarını özel politikaya kendiniz eklemelisiniz.</p>
<?php else: ?>
<p class="help">Bu koddaki ve aktif slotlardaki script/iframe kaynakları ön yüzün güvenlik politikasına (CSP) otomatik eklenir. AdSense kodu algılanırsa Google reklam alan adlarına da izin verilir.</p>
<?php endif; ?>
<button type="submit" class="btn btn-primary">Reklam Ayarlarını Kaydet</button>
</form>
</article>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Tanımlı Reklam Slotları (<?= $e((string) count($slots)) ?>)</h2>
<div class="chip-row">
<a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">Tümü</a>
<a href="<?= $e($baseUrl . '?position=after_paragraph') ?>" class="btn btn-ghost btn-sm">Paragraf İçi</a>
<a href="<?= $e($baseUrl . '?position=before_content') ?>" class="btn btn-ghost btn-sm">İçerik Öncesi</a>
<a href="<?= $e($baseUrl . '?position=after_content') ?>" class="btn btn-ghost btn-sm">İçerik Sonrası</a>
<a href="<?= $e($baseUrl . '?position=sidebar') ?>" class="btn btn-ghost btn-sm">Sidebar</a>
<a href="<?= $e($baseUrl . '?device=desktop') ?>" class="btn btn-ghost btn-sm">Masaüstü</a>
<a href="<?= $e($baseUrl . '?device=mobile') ?>" class="btn btn-ghost btn-sm">Mobil</a>
</div>
</div>
<?php if ($slotRows === []): ?>
<div class="empty-state">Henüz tanımlı reklam slotu yok. Yukarıdaki formdan paragraf içi, içerik öncesi/sonrası veya sidebar reklamı ekleyebilirsiniz.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Slot Adı &amp; Kod Özeti</th><th>Konum</th><th>Cihaz</th><th>Durum</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($slotRows as $slot): ?>
<tr><td data-label="Slot Adı &amp; Kod Özeti"><strong><?= $e($slot['name']) ?></strong><div class="sub-path"><code><?= $e($slot['snippet']) ?></code></div></td><td data-label="Konum"><span class="badge <?= $e($slot['position_class']) ?>"><?= $e($slot['position_summary']) ?></span></td><td data-label="Cihaz"><span class="badge <?= $e($slot['device_class']) ?>"><?= $e($slot['device_label']) ?></span></td><td data-label="Durum"><?php if ($slot['active']): ?><span class="badge badge-ok">Aktif</span><?php else: ?><span class="badge badge-neutral">Pasif</span><?php endif ?></td><td data-label="İşlemler"><div class="row-actions"><a href="<?= $e($baseUrl . '?edit=' . $slot['id']) ?>" class="btn btn-ghost btn-sm">Düzenle</a><form method="post" action="<?= $e($baseUrl . '/' . $slot['id'] . '/toggle') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm"><?= $slot['active'] ? 'Pasifleştir' : 'Aktifleştir' ?></button></form><form method="post" action="<?= $e($baseUrl . '/' . $slot['id'] . '/delete') ?>" data-confirm="Bu reklam slotunu silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Canlı Paragraf &amp; Cihaz Enjeksiyon Testi</h2>
<div class="row-actions">
<select id="ad-preview-device" aria-label="Test cihazı" style="padding:.35rem .6rem;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--fg)">
<option value="desktop">Masaüstü Ziyaretçi</option>
<option value="mobile">Mobil Ziyaretçi</option>
</select>
<button type="button" id="ad-preview-btn" class="btn btn-primary btn-sm" data-preview-url="<?= $e($baseUrl . '/preview') ?>">Enjeksiyonu Test Et</button>
</div>
</div>
<pre id="ad-preview-output" style="margin:0;padding:1rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-family:var(--font-mono);font-size:.82rem;white-space:pre-wrap;overflow-x:auto">Aktif slotlarınızın 4 paragraflı + alıntılı örnek bir yazıya nasıl enjekte edildiğini görmek için "Enjeksiyonu Test Et" butonuna tıklayın.</pre>
</section>
<script<?= $view->nonceAttr() ?>>
document.addEventListener('DOMContentLoaded', () => {
    const posSelect = document.getElementById('ad-position');
    const paraWrap = document.getElementById('ad-paragraph-wrap');
    const paraInput = document.getElementById('ad-paragraph-index');
    const syncPara = () => {
        if (!posSelect || !paraWrap || !paraInput) return;
        const isPara = posSelect.value === 'after_paragraph';
        paraWrap.style.display = isPara ? '' : 'none';
        paraInput.required = isPara;
    };
    if (posSelect) {
        posSelect.addEventListener('change', syncPara);
        syncPara();
    }

    const previewBtn = document.getElementById('ad-preview-btn');
    const previewDevice = document.getElementById('ad-preview-device');
    const previewOutput = document.getElementById('ad-preview-output');
    if (previewBtn && previewDevice && previewOutput && window.HiderAdmin) {
        previewBtn.addEventListener('click', async () => {
            previewBtn.disabled = true;
            previewOutput.textContent = 'Enjeksiyon test ediliyor...';
            try {
                const res = await window.HiderAdmin.request(previewBtn.dataset.previewUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ device: previewDevice.value }),
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    previewOutput.textContent = data.error || 'Önizleme alınamadı.';
                } else {
                    previewOutput.textContent =
                        'Tespit Edilen Üst Düzey Paragraf: ' + data.paragraph_count
                        + ' | Mod: ' + data.delivery_mode
                        + ' | Cihaz: ' + data.device
                        + '\n\n--- İÇERİK HTML ÇIKTISI ---\n' + data.html
                        + (data.sidebar_html ? '\n\n--- SIDEBAR HTML ÇIKTISI ---\n' + data.sidebar_html : '');
                }
            } catch (err) {
                previewOutput.textContent = 'İstek sırasında hata oluştu.';
            } finally {
                previewBtn.disabled = false;
            }
        });
    }
});
</script>
