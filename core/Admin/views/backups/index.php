<?php

declare(strict_types=1);

/**
 * Admin view (BackupAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $disabledAttr
 * @var mixed $items
 * @var mixed $stepupBanner
 * @var bool $zipSupported
 */
?>
<?= $stepupBanner ?? '' ?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Tek Tıkla Yedekleme (.sql + uploads/ &rarr; .zip)</h2>
<?php if ($zipSupported): ?><span class="badge badge-ok">ZipArchive Aktif</span><?php else: ?><span class="badge badge-err">ZipArchive Eksik</span><?php endif ?>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Saf PDO ile tüm veritabanı tabloları (<code>database.sql</code>) ve <code>public/uploads/</code> medya klasörü tek bir <code>.zip</code> arşivinde paketlenir. Yedekler web erişimine kapalı <code>storage/backups/</code> dizininde saklanır.</p>

<form method="post" action="<?= $e($baseUrl . '/create') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="include_uploads" value="1" checked><span><code>public/uploads/</code> medya dosyalarını yedeğe dahil et</span></label>
<label class="checkbox-item"><input type="checkbox" name="encrypt" value="1"><span>SecretVault (AEAD <code>.hbenc</code>) ile şifreli yedek oluştur</span></label>
<div class="row-actions">
<button type="submit" name="download_now" value="0" class="btn btn-primary"<?= $disabledAttr ?>>Sunucuda Yedek Oluştur</button>
<button type="submit" name="download_now" value="1" class="btn btn-ghost"<?= $disabledAttr ?>>Oluştur ve Hemen İndir</button>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Zamanlanmış Yedekleme &amp; Saklama Politikası</h2>
</div>
<?php $sched = is_array($schedule ?? null) ? $schedule : ['enabled' => false, 'interval' => 86400, 'include_uploads' => true, 'encrypt' => false, 'retention_count' => 7, 'retention_days' => 30]; ?>
<form method="post" action="<?= $e($baseUrl . '/schedule') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="backup_schedule_enabled" value="1"<?= !empty($sched['enabled']) ? ' checked' : '' ?>><span>Hibrit Cron üzerinden otomatik zamanlanmış yedeklemeyi etkinleştir</span></label>
<div class="grid-2">
<label class="field">
<span>Yedekleme Sıklığı</span>
<select name="backup_schedule_interval">
<option value="21600"<?= (int) ($sched['interval'] ?? 86400) === 21600 ? ' selected' : '' ?>>6 Saatte Bir</option>
<option value="86400"<?= (int) ($sched['interval'] ?? 86400) === 86400 ? ' selected' : '' ?>>Günlük (24 saat)</option>
<option value="604800"<?= (int) ($sched['interval'] ?? 86400) === 604800 ? ' selected' : '' ?>>Haftalık (7 gün)</option>
</select>
</label>
<label class="field">
<span>Saklanacak Maksimum Arşiv Sayısı</span>
<input type="number" name="backup_retention_count" min="1" max="100" value="<?= (int) ($sched['retention_count'] ?? 7) ?>">
</label>
<label class="field">
<span>Maksimum Saklama Süresi (gün, 0 = sınırsız)</span>
<input type="number" name="backup_retention_days" min="0" max="3650" value="<?= (int) ($sched['retention_days'] ?? 30) ?>">
</label>
</div>
<label class="checkbox-item"><input type="checkbox" name="backup_schedule_uploads" value="1"<?= !empty($sched['include_uploads']) ? ' checked' : '' ?>><span>Zamanlanmış yedeklere <code>public/uploads/</code> klasörünü dahil et</span></label>
<label class="checkbox-item"><input type="checkbox" name="backup_schedule_encrypt" value="1"<?= !empty($sched['encrypt']) ? ' checked' : '' ?>><span>Zamanlanmış yedekleri AEAD (<code>.hbenc</code>) ile şifrele</span></label>
<div><button type="submit" class="btn btn-ghost">Zamanlama Ayarlarını Kaydet</button></div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Başka Sunucudan Yedek Yükle</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Taşınma ya da kurtarma için daha önce indirdiğiniz <code>.zip</code> yedeğini yükleyin. Arşiv yüklenirken doğrulanır; geri yükleme ayrı bir adımdır.</p>
<form method="post" action="<?= $e($baseUrl . '/upload') ?>" enctype="multipart/form-data" class="row-actions">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="file" name="archive" accept=".zip,application/zip" required>
<button type="submit" class="btn btn-ghost">Yükle</button>
</form>
</section>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Mevcut Yedekler (<?= $e((string) count($items)) ?>)</h2>
</div>
<?php if ($items === []): ?>
<div class="empty-state">Henüz oluşturulmuş yedek arşivi bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Arşiv Dosyası</th><th>Boyut</th><th>Tarih (UTC)</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($items as $item): $itemUrl = $baseUrl . '/' . $item->filename; ?>
<tr><td><code><?= $e($item->filename) ?></code><div class="sub-path"><?php if ($item->encrypted): ?><span class="badge badge-info">Şifreli (.hbenc)</span><?php else: ?><?= (int) $item->tableCount ?> tablo &bull; <?= (int) $item->uploadFilesCount ?> medya dosyası<?php endif ?></div></td><td><?= $e($item->humanSize()) ?></td><td><?= $e(substr($item->createdAt, 0, 19)) ?></td><td>
<?php if ($item->encrypted): ?>
<div class="row-actions"><a href="<?= $e($itemUrl . '/download') ?>" class="btn btn-primary btn-sm">İndir (.hbenc)</a><form method="post" action="<?= $e($itemUrl . '/delete') ?>" style="margin:0" data-confirm="Bu şifreli yedeği silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div>
<?php else: ?>
<div class="row-actions"><a href="<?= $e($itemUrl . '/download') ?>" class="btn btn-primary btn-sm">İndir (.zip)</a><form method="post" action="<?= $e($itemUrl . '/verify') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">Doğrula</button></form><form method="post" action="<?= $e($itemUrl . '/delete') ?>" style="margin:0" data-confirm="Bu yedek arşivini kalıcı olarak silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div>
<details style="margin-top:.4rem"><summary style="cursor:pointer;font-size:.85rem">Bu yedeğe geri dön…</summary><form method="post" action="<?= $e($itemUrl . '/restore') ?>" class="stack-sm" style="margin-top:.4rem"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><p style="margin:0;font-size:.82rem;color:var(--fg-muted)">Veritabanının tamamı bu yedekle değiştirilir. Önce mevcut durumun yedeği otomatik alınır.</p><label class="checkbox-item"><input type="checkbox" name="with_uploads" value="1" checked><span>Medya dosyalarını da geri yükle (mevcut dosyalar silinmez)</span></label><input name="confirm" placeholder="Onay için: GERİ YÜKLE" autocomplete="off" aria-label="Onay ifadesi"><button type="submit" class="btn btn-danger-ghost btn-sm">Geri yükle</button></form></details>
<?php endif ?>
</td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>
