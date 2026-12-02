<?php

declare(strict_types=1);

/**
 * Admin view (UpdaterAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $autoChecked
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var string $backupsUrl
 * @var list<array<string, mixed>> $history
 * @var mixed $preSelected
 * @var mixed $ready
 * @var mixed $releaseCardHtml
 * @var bool $safetyLocked
 * @var mixed $settings
 * @var mixed $stableSelected
 * @var mixed $statusSub
 * @var mixed $statusText
 * @var mixed $stepupBanner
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

<?php if ($safetyLocked): ?><div class="alert alert-warn"><span><strong>Güvenlik Kısıtı (R00.03):</strong> İmzasız tek tık çekirdek güncellemesi (<code>R02.04 / SEC-08</code> Ed25519 imza doğrulaması eklenene kadar) ve dış ağ sürüm kontrolü (<code>R02.01 / SEC-12</code>) geçici olarak kapalıdır. Geçmiş ve depo ayarları korunmaktadır.</span></div><?php endif ?>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">GitHub Releases Sürüm Kontrolü &amp; Tek Tık Güncelleme</h2>
<div class="row-actions">
<div class="row-actions"><span class="badge <?= $settings['zip_supported'] ? 'badge-ok' : 'badge-err' ?>">ZipArchive</span><span class="badge <?= $settings['curl_supported'] ? 'badge-ok' : 'badge-err' ?>">cURL</span><span class="badge <?= $settings['core_writable'] ? 'badge-ok' : 'badge-err' ?>">core/ Yazılabilir</span></div>
<form method="post" action="<?= $e($baseUrl . '/check') ?>">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Şimdi Kontrol Et</button>
</form>
</div>
</div>
<?php if ($releaseCardHtml === ''): ?><div class="empty-state">Henüz sürüm kontrolü yapılmadı. Güncel GitHub Releases sürümünü sorgulamak için <strong>Şimdi Kontrol Et</strong> butonuna tıklayın.</div><?php else: ?><?= $releaseCardHtml ?><?php endif ?>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">GitHub Releases Ayarları</h2>
<?php if ($settings['has_token']): ?><span class="badge badge-ok">Kayıtlı (AES-256-GCM Şifreli)</span><?php else: ?><span class="badge badge-neutral">Tanımlı Değil (Anonim 60 istek/saat)</span><?php endif ?>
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
<?php if ($settings['has_token']): ?><label class="checkbox-item"><input type="checkbox" name="clear_github_token" value="1"><span>Kayıtlı GitHub erişim anahtarını temizle</span></label><?php endif ?>
<label class="checkbox-item"><input type="checkbox" name="updater_auto_check" value="1"<?= $autoChecked ?>><span>Periyodik sürüm kontrol önbelleğini etkinleştir</span></label>
<button type="submit" class="btn btn-primary">Güncelleyici Ayarlarını Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header"><h2 class="card-title">Güncelleme Geçmişi</h2></div>
<?php if ($history === []): ?>
<div class="empty-state">Henüz kaydedilmiş bir güncelleme geçmişi bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Sürüm Geçişi</th><th>Durum</th><th>Güncellenen</th><th>Ön Yedek</th><th>Tarih (UTC)</th></tr></thead><tbody>
<?php foreach ($history as $item): $backupFile = is_string($item['backup_filename'] ?? null) ? $item['backup_filename'] : ''; ?>
<tr><td data-label="Sürüm Geçişi"><code>v<?= $e($item['previous_version'] ?? '') ?></code> &rarr; <code>v<?= $e($item['target_version'] ?? '') ?></code></td><td data-label="Durum"><?php if (!empty($item['success'])): ?><span class="badge badge-ok">Başarılı</span><?php elseif (!empty($item['rolled_back'])): ?><span class="badge badge-warn">Geri Alındı</span><?php else: ?><span class="badge badge-err">Hata</span><?php endif ?></td><td data-label="Güncellenen"><?= (int) ($item['files_updated'] ?? 0) ?> dosya</td><td data-label="Ön Yedek"><?php if ($backupFile !== ''): ?><a href="<?= $e($backupsUrl . '/' . $backupFile . '/download') ?>"><code><?= $e($backupFile) ?></code></a><?php else: ?>&mdash;<?php endif ?></td><td data-label="Tarih (UTC)"><?= $e(substr((string) ($item['completed_at'] ?? ''), 0, 19)) ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</article>
</section>
