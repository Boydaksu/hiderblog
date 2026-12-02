<?php

declare(strict_types=1);

/**
 * Admin view (PaywallAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $cookieDays
 * @var mixed $csrf
 * @var mixed $enabledChecked
 * @var mixed $leads
 * @var list<array<string, string>> $lockedRows
 * @var mixed $lockedPosts
 * @var mixed $previewPara
 * @var mixed $settings
 * @var mixed $stats
 */
?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Kilitli İçerik</span>
<span class="stat-value"><?= $stats['locked_total'] ?></span>
<span class="stat-sub"><?= $stats['email_locked'] ?> e-posta &bull; <?= $stats['member_locked'] ?> üyelik</span>
</div>
<div class="stat-card">
<span class="stat-label">Toplanan E-Posta (Lead)</span>
<span class="stat-value"><?= $stats['leads_active'] ?></span>
<span class="stat-sub">Toplam <?= $stats['leads_total'] ?> kayıt</span>
</div>
<div class="stat-card">
<span class="stat-label">Varsayılan Önizleme</span>
<span class="stat-value"><?= $previewPara ?> paragraf</span>
<span class="stat-sub">Veya yazı içi [paywall] kesimi</span>
</div>
<div class="stat-card">
<span class="stat-label">Kilit Açma Çerezi</span>
<span class="stat-value"><?= $cookieDays ?> gün</span>
<span class="stat-sub">HMAC-SHA256 &bull; HttpOnly</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">İçerik Kilidi &amp; Paywall Ayarları</h2>
<span class="badge <?= $e(!empty($settings['paywall_enabled']) ? 'badge-ok' : 'badge-warn') ?>"><?= $e(!empty($settings['paywall_enabled']) ? 'Aktif' : 'Duraklatıldı') ?></span>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item">
<input type="checkbox" name="paywall_enabled" value="1"<?= $enabledChecked ?>>
<span>İçerik kilidi (Lead Capture &amp; Paywall) motorunu site genelinde etkinleştir</span>
</label>
<div class="grid-2">
<div class="field">
<label for="pw-preview-p">Otomatik Önizleme Paragraf Sayısı (<code>[paywall]</code> yoksa)</label>
<input id="pw-preview-p" name="paywall_preview_paragraphs" type="number" min="1" max="20" value="<?= $previewPara ?>">
</div>
<div class="field">
<label for="pw-cookie-days">Kilit Açma Çerez Süresi (Gün)</label>
<input id="pw-cookie-days" name="paywall_cookie_days" type="number" min="1" max="365" value="<?= $cookieDays ?>">
</div>
</div>
<div class="grid-2">
<div class="stack-md">
<div class="field">
<label for="pw-email-title">E-Posta Kilidi Başlığı</label>
<input id="pw-email-title" name="paywall_email_title" type="text" maxlength="160" value="<?= $e((string) $settings['paywall_email_title']) ?>">
</div>
<div class="field">
<label for="pw-email-desc">E-Posta Kilidi Açıklaması</label>
<textarea id="pw-email-desc" name="paywall_email_desc" rows="2" maxlength="400"><?= $e((string) $settings['paywall_email_desc']) ?></textarea>
</div>
<div class="field">
<label for="pw-email-cta">E-Posta Buton Metni</label>
<input id="pw-email-cta" name="paywall_email_cta" type="text" maxlength="60" value="<?= $e((string) $settings['paywall_email_cta']) ?>">
</div>
</div>
<div class="stack-md">
<div class="field">
<label for="pw-member-title">Üyelik Duvarı Başlığı</label>
<input id="pw-member-title" name="paywall_member_title" type="text" maxlength="160" value="<?= $e((string) $settings['paywall_member_title']) ?>">
</div>
<div class="field">
<label for="pw-member-desc">Üyelik Duvarı Açıklaması</label>
<textarea id="pw-member-desc" name="paywall_member_desc" rows="2" maxlength="400"><?= $e((string) $settings['paywall_member_desc']) ?></textarea>
</div>
<div class="grid-2">
<div class="field">
<label for="pw-member-cta">Üyelik Buton Metni</label>
<input id="pw-member-cta" name="paywall_member_cta_text" type="text" maxlength="60" value="<?= $e((string) $settings['paywall_member_cta_text']) ?>">
</div>
<div class="field">
<label for="pw-member-url">Üyelik / Ödeme URL (Opsiyonel)</label>
<input id="pw-member-url" name="paywall_member_cta_url" type="text" maxlength="255" value="<?= $e((string) $settings['paywall_member_cta_url']) ?>" placeholder="/uyelik veya https://...">
</div>
</div>
</div>
</div>
<div>
<button type="submit" class="btn btn-primary">Paywall Ayarlarını Kaydet</button>
</div>
</form>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kilitli Yazılar &amp; Sayfalar (<?= $e((string) count($lockedPosts)) ?>)</h2>
</div>
<?php if ($lockedRows === []): ?>
<div class="empty-state">Henüz kilitli yazı veya sayfa yok. Herhangi bir yazıyı düzenlerken sağ panelden <strong>E-Posta Kilidi</strong> veya <strong>Üyelik Duvarı</strong> seçebilirsiniz.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Başlık</th><th>Kilit Türü</th><th>Durum</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($lockedRows as $lp): ?>
<tr><td data-label="Başlık"><strong><?= $e($lp['title']) ?></strong><div class="sub-path"><code><?= $e($lp['public_url']) ?></code></div></td><td data-label="Kilit Türü"><span class="badge <?= $e($lp['lock_class']) ?>"><?= $e($lp['lock_label']) ?></span></td><td data-label="Durum"><span class="badge badge-neutral"><?= $e($lp['status']) ?></span></td><td data-label="İşlemler"><div class="row-actions"><a href="<?= $e($lp['edit_url']) ?>" class="btn btn-ghost btn-sm">Düzenle</a><a href="<?= $e($lp['public_url']) ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Görüntüle</a></div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kazanılan E-Posta Lead'leri (<?= $e((string) count($leads)) ?>)</h2>
</div>
<?php if ($leads === []): ?>
<div class="empty-state">Henüz kilit açarak kayıt olan e-posta adresi bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>E-Posta</th><th>Durum</th><th>Kayıt Tarihi</th><th>İşlem</th></tr></thead><tbody>
<?php foreach ($leads as $lead): $leadStatus = (string) ($lead['status'] ?? 'active'); ?>
<tr><td data-label="E-Posta"><strong><?= $e($lead['email']) ?></strong></td><td data-label="Durum"><span class="badge <?= match ($leadStatus) { 'active' => 'badge-ok', 'unsubscribed' => 'badge-err', default => 'badge-warn' } ?>"><?= $e($leadStatus) ?></span></td><td data-label="Kayıt Tarihi"><span class="sub-path"><?= $e(substr((string) ($lead['created_at'] ?? ''), 0, 16)) ?></span></td><td data-label="İşlem"><form method="post" action="<?= $e($baseUrl . '/leads/' . (int) $lead['id'] . '/delete') ?>" data-confirm="Bu lead kaydını silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</article>
</section>
