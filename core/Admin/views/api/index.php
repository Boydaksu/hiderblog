<?php

declare(strict_types=1);

/**
 * Admin view (ApiAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $activeCount
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $curlExample
 * @var mixed $enabledChecked
 * @var mixed $newTokenBanner
 * @var mixed $publicReadChecked
 * @var mixed $scopeOptions
 * @var mixed $settings
 * @var mixed $stepupBanner
 * @var mixed $tableHtml
 * @var mixed $tokenList
 */
?>
<?= $stepupBanner ?? '' ?>
<?= $newTokenBanner ?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">API Durumu</span>
<span class="stat-value" style="font-size:1.15rem"><?= $e($settings['api_enabled'] ? 'Aktif (/api/v1/)' : 'Devre Dışı') ?></span>
<span class="stat-sub">JSON &bull; Bearer Auth</span>
</div>
<div class="stat-card">
<span class="stat-label">Aktif Token</span>
<span class="stat-value"><?= $activeCount ?></span>
<span class="stat-sub">Toplam <?= $e((string) count($tokenList)) ?> kayıt (SHA-256 hash)</span>
</div>
<div class="stat-card">
<span class="stat-label">Herkese Açık GET</span>
<span class="stat-value" style="font-size:1.15rem"><?= $e($settings['api_public_read'] ? 'Açık' : 'Token Zorunlu') ?></span>
<span class="stat-sub">Yazma işlemleri daima token ister</span>
</div>
<div class="stat-card">
<span class="stat-label">CORS Politikası</span>
<span class="stat-value" style="font-size:1rem"><?= $e($settings['api_cors_origins'] !== '' ? $settings['api_cors_origins'] : 'Aynı Köken') ?></span>
<span class="stat-sub">Preflight OPTIONS destekli</span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header"><h2 class="card-title">Yeni Bearer Token Üret</h2></div>
<form method="post" action="<?= $e($baseUrl) ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="tok-name">Uygulama / Entegrasyon Adı</label>
<input id="tok-name" name="name" type="text" maxlength="80" placeholder="Örn: Mobil Uygulama veya Next.js Frontend" required>
</div>
<div class="grid-2">
<div class="field">
<label for="tok-scope">Yetki Kapsamı (Scope)</label>
<select id="tok-scope" name="scope"><?= $scopeOptions ?></select>
</div>
<div class="field">
<label for="tok-exp">Geçerlilik Süresi</label>
<select id="tok-exp" name="expires_days">
<option value="0">Süresiz</option>
<option value="30">30 Gün</option>
<option value="90" selected>90 Gün</option>
<option value="365">1 Yıl</option>
</select>
</div>
</div>
<button type="submit" class="btn btn-primary">Bearer Token Oluştur</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header"><h2 class="card-title">Headless API &amp; CORS Ayarları</h2></div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="api_enabled" value="1"<?= $enabledChecked ?>><span><code>/api/v1/</code> Headless REST API uç noktalarını etkinleştir</span></label>
<label class="checkbox-item"><input type="checkbox" name="api_public_read" value="1"<?= $publicReadChecked ?>><span>Yalnızca <code>GET</code> isteklerinde tokensız okuma erişimine izin ver</span></label>
<div class="field">
<label for="api-cors">İzin Verilen CORS Kökenleri (virgülle ayrılmış veya <code>*</code>)</label>
<input id="api-cors" name="api_cors_origins" type="text" value="<?= $e($settings['api_cors_origins']) ?>" placeholder="https://app.ornek.com, https://mobil.ornek.com">
</div>
<button type="submit" class="btn btn-primary">API Ayarlarını Kaydet</button>
</form>
</article>
</section>

<section class="card stack-md">
<div class="card-header"><h2 class="card-title">API Bearer Token'ları</h2></div>
<?= $tableHtml ?>
</section>

<section class="card stack-md">
<div class="card-header"><h2 class="card-title">Hızlı Uç Nokta Referansı (<code>/api/v1/</code>)</h2></div>
<pre style="margin:0;padding:.85rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-size:.82rem;overflow-x:auto"><code><?= $e($curlExample) ?></code></pre>
<div class="sub-path"><code>GET /api/v1/health</code> &bull; <code>GET /api/v1/posts</code> &bull; <code>GET /api/v1/posts/by-slug/{lang}/{slug}</code> &bull; <code>POST/PUT/DELETE /api/v1/posts</code> &bull; <code>GET/POST /api/v1/taxonomies</code> &bull; <code>GET/POST /api/v1/posts/{id}/comments</code> &bull; <code>GET /api/v1/stats</code></div>
</section>
