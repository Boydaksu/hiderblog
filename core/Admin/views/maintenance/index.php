<?php

declare(strict_types=1);

/**
 * Admin view (MaintenanceAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $allowAdminsChecked
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $enabledChecked
 * @var mixed $previewBoxHtml
 * @var mixed $status
 * @var bool $isEnabled
 */
?>
<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">SEO Dostu Bakım Modu (503 Service Unavailable)</h2>
<?php if ($isEnabled): ?><span class="badge badge-warn">Bakım Modu Aktif (503)</span><?php else: ?><span class="badge badge-ok">Site Yayında (200)</span><?php endif ?>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Bakım modu açıldığında tüm statik sayfa önbelleği temizlenir; ziyaretçilere ve arama motorlarına <code>HTTP 503</code> + <code>Retry-After</code> + <code>X-Robots-Tag: noindex, nofollow</code> döndürülür.</p>

<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item"><input type="checkbox" name="maintenance_enabled" value="1"<?= $enabledChecked ?>><span>Bakım modunu etkinleştir (<code>503</code>)</span></label>
<div class="field">
<label for="maint-title">Bakım Sayfası Başlığı</label>
<input id="maint-title" name="maintenance_title" type="text" maxlength="160" value="<?= $e((string) $status['title']) ?>" required>
</div>
<div class="field">
<label for="maint-msg">Ziyaretçi Mesajı</label>
<textarea id="maint-msg" name="maintenance_message" rows="3" maxlength="1000" required><?= $e((string) $status['message']) ?></textarea>
</div>
<div class="field">
<label for="maint-retry"><code>Retry-After</code> Süresi (Saniye — örn. 3600 = 1 saat)</label>
<input id="maint-retry" name="maintenance_retry_after" type="number" min="60" max="604800" value="<?= $e((string) $status['retry_after']) ?>" required>
</div>
<label class="checkbox-item"><input type="checkbox" name="maintenance_allow_admins" value="1"<?= $allowAdminsChecked ?>><span>Giriş yapmış yöneticiler/editörler siteyi ön yüzünde doğrudan görebilsin</span></label>
<button type="submit" class="btn btn-primary">Bakım Ayarlarını Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Gizli Önizleme Linki</h2>
<?php switch ($status['preview_state']):
    case 'active': ?><span class="badge badge-ok"><?= !empty($status['preview_single_use']) ? 'Tek Kullanımlık Link Hazır' : 'Süreli Link Aktif' ?></span><?php break;
    case 'consumed': ?><span class="badge badge-warn">Tek Kullanımlık Link Kullanıldı</span><?php break;
    case 'expired': ?><span class="badge badge-err">Önizleme Süresi Doldu</span><?php break;
    default: ?><span class="badge badge-neutral">Aktif Önizleme Linki Yok</span><?php
endswitch ?>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Müşterilerinize veya ekip arkadaşlarınıza giriş yapmadan bakımdayken siteyi gösterebilmek için süreli veya tek kullanımlık gizli bir bağlantı üretin.</p>

<?= $previewBoxHtml ?>

<form method="post" action="<?= $e($baseUrl . '/preview-token') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="prev-ttl">Bağlantı Geçerlilik Süresi</label>
<select id="prev-ttl" name="ttl_seconds">
<option value="3600">1 Saat</option>
<option value="21600">6 Saat</option>
<option value="86400">24 Saat</option>
<option value="604800">7 Gün</option>
</select>
</div>
<label class="checkbox-item"><input type="checkbox" name="single_use" value="1"><span>Tek kullanımlık link (ilk açılışta URL token'ı tüketilir)</span></label>
<button type="submit" class="btn btn-primary">Yeni Gizli Önizleme Linki Üret</button>
</form>

<form method="post" action="<?= $e($baseUrl . '/revoke-preview') ?>" style="margin:0;padding-top:.5rem;border-top:1px solid var(--border)">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-danger-ghost btn-sm">Tüm Önizleme Linklerini &amp; Çerezlerini İptal Et</button>
</form>
</article>
</section>

<script<?= $view->nonceAttr() ?>>
(() => {
  const copyBtn = document.querySelector('[data-copy-preview]');
  if (!copyBtn) return;
  copyBtn.addEventListener('click', async () => {
    const val = copyBtn.getAttribute('data-copy-preview') || '';
    try {
      await navigator.clipboard.writeText(val);
      const orig = copyBtn.textContent;
      copyBtn.textContent = 'Kopyalandı!';
      setTimeout(() => { copyBtn.textContent = orig; }, 1400);
    } catch {}
  });
})();
</script>
