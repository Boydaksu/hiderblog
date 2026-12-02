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
<h2 class="card-title">Şimdi yedek al</h2>
<?php if (!$zipSupported): ?><span class="badge badge-err">ZIP desteği yok</span><?php endif ?>
</div>
<p class="hint">Veritabanı ve isterseniz yüklenen dosyalar tek bir <code>.zip</code> dosyasına konur. Yedekler dışarıdan erişilemeyen <code>storage/backups/</code> klasöründe saklanır; bir kopyasını bilgisayarınıza indirmeniz önerilir.</p>

<form method="post" action="<?= $e($baseUrl . '/create') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="include_uploads" value="1" checked><span>Yüklenen dosyaları (görseller, PDF) dahil et</span></label>
<label class="checkbox-item"><input type="checkbox" name="encrypt" value="1"><span>Yedeği şifrele (<code>.hbenc</code>; yalnızca bu sitenin anahtarıyla açılır)</span></label>
<div class="row-actions">
<button type="submit" name="download_now" value="0" class="btn btn-primary"<?= $disabledAttr ?>>Yedek al</button>
<button type="submit" name="download_now" value="1" class="btn btn-ghost"<?= $disabledAttr ?>>Yedek al ve indir</button>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Otomatik yedekleme</h2>
</div>
<?php $sched = is_array($schedule ?? null) ? $schedule : ['enabled' => false, 'interval' => 86400, 'include_uploads' => true, 'encrypt' => false, 'retention_count' => 7, 'retention_days' => 30]; ?>
<form method="post" action="<?= $e($baseUrl . '/schedule') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="backup_schedule_enabled" value="1"<?= !empty($sched['enabled']) ? ' checked' : '' ?>><span>Otomatik yedek al</span></label>
<div class="grid-2">
<label class="field">
<span>Sıklık</span>
<select name="backup_schedule_interval">
<option value="21600"<?= (int) ($sched['interval'] ?? 86400) === 21600 ? ' selected' : '' ?>>6 saatte bir</option>
<option value="86400"<?= (int) ($sched['interval'] ?? 86400) === 86400 ? ' selected' : '' ?>>Günde bir</option>
<option value="604800"<?= (int) ($sched['interval'] ?? 86400) === 604800 ? ' selected' : '' ?>>Haftada bir</option>
</select>
</label>
<label class="field">
<span>En çok kaç yedek saklansın</span>
<input type="number" name="backup_retention_count" min="1" max="100" value="<?= (int) ($sched['retention_count'] ?? 7) ?>">
</label>
<label class="field">
<span>En çok kaç gün saklansın (0 = sınırsız)</span>
<input type="number" name="backup_retention_days" min="0" max="3650" value="<?= (int) ($sched['retention_days'] ?? 30) ?>">
</label>
</div>
<label class="checkbox-item"><input type="checkbox" name="backup_schedule_uploads" value="1"<?= !empty($sched['include_uploads']) ? ' checked' : '' ?>><span>Yüklenen dosyaları dahil et</span></label>
<label class="checkbox-item"><input type="checkbox" name="backup_schedule_encrypt" value="1"<?= !empty($sched['encrypt']) ? ' checked' : '' ?>><span>Yedekleri şifrele</span></label>
<div><button type="submit" class="btn btn-ghost">Kaydet</button></div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yedek dosyası yükle</h2>
</div>
<p class="hint">Taşınma ya da kurtarma için daha önce indirdiğiniz <code>.zip</code> yedeğini yükleyin. Arşiv yüklenirken doğrulanır; geri yükleme ayrı bir adımdır.</p>
<form method="post" action="<?= $e($baseUrl . '/upload') ?>" enctype="multipart/form-data" class="row-actions">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="file" name="archive" accept=".zip,application/zip" required>
<button type="submit" class="btn btn-ghost">Yükle</button>
</form>
</section>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yedekler (<?= $e((string) count($items)) ?>)</h2>
</div>
<?php if ($items === []): ?>
<div class="empty-state">Henüz oluşturulmuş yedek arşivi bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Arşiv Dosyası</th><th>Boyut</th><th>Tarih (UTC)</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($items as $item): $itemUrl = $baseUrl . '/' . $item->filename; ?>
<tr><td data-label="Arşiv Dosyası"><code><?= $e($item->filename) ?></code><div class="sub-path"><?php if ($item->encrypted): ?><span class="badge badge-info">Şifreli (.hbenc)</span><?php else: ?><?= (int) $item->tableCount ?> tablo &bull; <?= (int) $item->uploadFilesCount ?> medya dosyası<?php endif ?></div></td><td data-label="Boyut"><?= $e($item->humanSize()) ?></td><td data-label="Tarih (UTC)"><?= $e(substr($item->createdAt, 0, 19)) ?></td><td data-label="İşlemler">
<?php if ($item->encrypted): ?>
<div class="row-actions"><a href="<?= $e($itemUrl . '/download') ?>" class="btn btn-primary btn-sm">İndir (.hbenc)</a><form method="post" action="<?= $e($itemUrl . '/delete') ?>" data-confirm="Bu şifreli yedeği silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div>
<?php else: ?>
<div class="row-actions"><a href="<?= $e($itemUrl . '/download') ?>" class="btn btn-primary btn-sm">İndir (.zip)</a><form method="post" action="<?= $e($itemUrl . '/verify') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">Doğrula</button></form><form method="post" action="<?= $e($itemUrl . '/delete') ?>" data-confirm="Bu yedek arşivini kalıcı olarak silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div>
<details style="margin-top:.4rem"><summary style="cursor:pointer;font-size:.85rem">Bu yedeğe geri dön…</summary><form method="post" action="<?= $e($itemUrl . '/restore') ?>" class="stack-sm" style="margin-top:.4rem"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><p class="hint hint-sm">Veritabanının tamamı bu yedekle değiştirilir. Önce mevcut durumun yedeği otomatik alınır.</p><label class="checkbox-item"><input type="checkbox" name="with_uploads" value="1" checked><span>Medya dosyalarını da geri yükle (mevcut dosyalar silinmez)</span></label><input name="confirm" placeholder="Onay için: GERİ YÜKLE" autocomplete="off" aria-label="Onay ifadesi"><button type="submit" class="btn btn-danger-ghost btn-sm">Geri yükle</button></form></details>
<?php endif ?>
</td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>
