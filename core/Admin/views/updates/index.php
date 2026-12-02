<?php

declare(strict_types=1);

/**
 * Admin view (UpdaterAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $autoChecked
 * @var mixed $baseUrl
 * @var mixed $clearTokenHtml
 * @var mixed $csrf
 * @var mixed $envBadges
 * @var mixed $historyHtml
 * @var mixed $preSelected
 * @var mixed $ready
 * @var mixed $releaseCardHtml
 * @var mixed $safetyBanner
 * @var mixed $settings
 * @var mixed $stableSelected
 * @var mixed $statusSub
 * @var mixed $statusText
 * @var mixed $stepupBanner
 * @var mixed $tokenStatus
 */
?>
<?= $stepupBanner ?? '' ?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Mevcut Çekirdek Sürümü</span>
<span class="stat-value" style="font-size:1.25rem">v<?= $e($settings['current_version']) ?></span>
<span class="stat-sub">PHP <?= $e(PHP_VERSION) ?></span>
</div>
<div class="stat-card">
<span class="stat-label">Güncelleme Durumu</span>
<span class="stat-value" style="font-size:1.1rem"><?= $e($statusText) ?></span>
<span class="stat-sub"><?= $e($statusSub) ?></span>
</div>
<div class="stat-card">
<span class="stat-label">Kaynak Depo</span>
<span class="stat-value" style="font-size:1.05rem"><code><?= $e($settings['repo']) ?></code></span>
<span class="stat-sub">Kanal: <?= $e($settings['channel'] === 'prerelease' ? 'Ön Sürüm' : 'Kararlı (Stable)') ?></span>
</div>
<div class="stat-card">
<span class="stat-label">Sunucu Hazırlığı</span>
<span class="stat-value" style="font-size:1.1rem"><?= $e($ready ? 'Hazır' : 'Eksik Var') ?></span>
<span class="stat-sub">Atomik core/ Değişimi</span>
</div>
</section>

<?= $safetyBanner ?>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">GitHub Releases Sürüm Kontrolü &amp; Tek Tık Güncelleme</h2>
<div class="row-actions">
<?= $envBadges ?>
<form method="post" action="<?= $e($baseUrl . '/check') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Şimdi Kontrol Et</button>
</form>
</div>
</div>
<?= $releaseCardHtml ?>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">GitHub Releases Ayarları</h2>
<?= $tokenStatus ?>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="upd-repo">GitHub Deposu (<code>sahip/depo</code>)</label>
<input id="upd-repo" name="updater_repo" type="text" value="<?= $e($settings['repo']) ?>" placeholder="hiderblog/hiderblog" required>
</div>
<div class="field">
<label for="upd-channel">Yayın Kanalı</label>
<select id="upd-channel" name="updater_channel">
<option value="stable"<?= $stableSelected ?>>Kararlı Sürümler (Stable / releases/latest)</option>
<option value="prerelease"<?= $preSelected ?>>Ön Sürümler Dahil (Beta / RC)</option>
</select>
</div>
<div class="field">
<label for="upd-token">GitHub Personal Access Token (İsteğe Bağlı &mdash; Özel Depo / Yüksek API Limiti)</label>
<input id="upd-token" name="updater_github_token" type="password" autocomplete="new-password" placeholder="github_pat_... (boş bırakılırsa mevcut korunur)">
</div>
<?= $clearTokenHtml ?>
<label class="checkbox-item"><input type="checkbox" name="updater_auto_check" value="1"<?= $autoChecked ?>><span>Periyodik sürüm kontrol önbelleğini etkinleştir</span></label>
<button type="submit" class="btn btn-primary">Güncelleyici Ayarlarını Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header"><h2 class="card-title">Güncelleme Geçmişi</h2></div>
<?= $historyHtml ?>
</article>
</section>
