<?php

declare(strict_types=1);

/**
 * Admin view (AiAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $activeProvider
 * @var string $activeProviderLabel
 * @var mixed $baseUrl
 * @var mixed $configuredCount
 * @var mixed $csrf
 * @var mixed $enabledChecked
 * @var mixed $providerCards
 * @var array<string, string> $providerChoices
 * @var mixed $summary
 * @var mixed $tempVal
 * @var mixed $timeoutVal
 */
?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Aktif Sağlayıcı</span>
<span class="stat-value" style="font-size:1.15rem"><?= $e($activeProviderLabel) ?></span>
<span class="stat-sub">Model: <?= $e($summary['providers'][$activeProvider]['model']) ?></span>
</div>
<div class="stat-card">
<span class="stat-label">Kayıtlı API Anahtarı</span>
<span class="stat-value"><?= $configuredCount ?> / 3</span>
<span class="stat-sub">AES-256-GCM şifreli BYOK</span>
</div>
<div class="stat-card">
<span class="stat-label">Yetenekler</span>
<span class="stat-value">4 Araç</span>
<span class="stat-sub">SEO &bull; TL;DR &bull; FAQ JSON-LD &bull; Çeviri</span>
</div>
<div class="stat-card">
<span class="stat-label">Bağımlılık</span>
<span class="stat-value">0 Kütüphane</span>
<span class="stat-sub">Saf PHP cURL REST istemcisi</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">BYOK AI Sağlayıcı Ayarları (Gemini / OpenAI / Claude)</h2>
<div class="row-actions">
<?php if ($summary['is_configured']): ?><span class="badge badge-ok">Hazır (<?= $e($activeProviderLabel) ?>)</span><?php else: ?><span class="badge badge-warn">API Anahtarı Bekleniyor</span><?php endif ?>
<button type="button" id="ai-test-btn" class="btn btn-ghost btn-sm" data-test-url="<?= $e($baseUrl . '/test') ?>">Bağlantıyı Test Et</button>
</div>
</div>
<div id="ai-test-result" class="sub-path">Yazı editöründeki tek tıkla AI araçları burada seçtiğiniz aktif sağlayıcıyı kullanır.</div>

<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item">
<input type="checkbox" name="ai_enabled" value="1"<?= $enabledChecked ?>>
<span>Yazı editöründe BYOK AI Asistanı araçlarını etkinleştir</span>
</label>

<div class="grid-2">
<div class="field">
<label for="ai-provider">Aktif Sağlayıcı</label>
<select id="ai-provider" name="ai_provider"><?php foreach ($providerChoices as $val => $label): ?><option value="<?= $e($val) ?>"<?= $activeProvider === $val ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select>
</div>
<div class="grid-2">
<div class="field">
<label for="ai-temp">Temperature (0.0 – 1.0)</label>
<input id="ai-temp" name="ai_temperature" type="number" min="0" max="1" step="0.05" value="<?= $e($tempVal) ?>">
</div>
<div class="field">
<label for="ai-timeout">Zaman Aşımı (sn)</label>
<input id="ai-timeout" name="ai_timeout" type="number" min="10" max="120" value="<?= $timeoutVal ?>">
</div>
</div>
</div>

<div class="grid-2">
<?= $providerCards ?>
</div>

<div>
<button type="submit" class="btn btn-primary">AI Ayarlarını Şifreli Kaydet</button>
</div>
</form>
</section>
<script<?= $view->nonceAttr() ?>>
document.addEventListener('DOMContentLoaded', () => {
    const testBtn = document.getElementById('ai-test-btn');
    const testResult = document.getElementById('ai-test-result');
    const providerSel = document.getElementById('ai-provider');

    if (testBtn && testResult && window.HiderAdmin) {
        testBtn.addEventListener('click', async () => {
            testBtn.disabled = true;
            testResult.textContent = 'Bağlantı test ediliyor...';
            try {
                const res = await window.HiderAdmin.request(testBtn.dataset.testUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ provider: providerSel ? providerSel.value : '' }),
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    testResult.textContent = 'Hata: ' + (data.error || 'Bağlantı başarısız.');
                } else {
                    testResult.textContent = 'Başarılı! ' + data.provider + ' (' + data.model + ') → "' + data.reply + '" (' + data.latency_ms + ' ms)';
                }
            } catch {
                testResult.textContent = 'İstek sırasında ağ hatası oluştu.';
            } finally {
                testBtn.disabled = false;
            }
        });
    }
});
</script>
