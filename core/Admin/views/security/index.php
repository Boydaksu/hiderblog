<?php

declare(strict_types=1);

/**
 * Admin view (SecurityAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var string $adminPath
 * @var mixed $baseUrl
 * @var mixed $cspEnforceSel
 * @var mixed $cspOffSel
 * @var mixed $cspReportSel
 * @var mixed $csrf
 * @var mixed $denySel
 * @var mixed $headers
 * @var mixed $hstsChecked
 * @var mixed $hstsSubChecked
 * @var mixed $integrity
 * @var mixed $rlBackend
 * @var mixed $sameSel
 * @var mixed $totpHtml
 * @var mixed $user
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Çekirdek Dosya Bütünlük Monitörü (SHA-256)</h2>
<form method="post" action="<?= $e($baseUrl . '/integrity/refresh') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Referans Hash Listesini Güncelle</button>
</form>
</div>
<?php if ($integrity['status'] === 'alert'): ?>
<div class="alert alert-err" role="alert"><div><strong>KIRMIZI ALARM: core/ dizininde yetkisiz dosya değişikliği tespit edildi!</strong><ul style="margin:.45rem 0 0;padding-left:1.2rem"><?php foreach ($integrity['modified'] as $f): ?><li><strong>Değiştirilmiş:</strong> <code><?= $e($f) ?></code></li><?php endforeach ?><?php foreach ($integrity['added'] as $f): ?><li><strong>Yeni Eklenmiş:</strong> <code><?= $e($f) ?></code></li><?php endforeach ?><?php foreach ($integrity['removed'] as $f): ?><li><strong>Silinmiş:</strong> <code><?= $e($f) ?></code></li><?php endforeach ?></ul></div></div>
<?php else: ?>
<div class="alert alert-ok"><span>Tüm çekirdek PHP dosyaları (<?= (int) $integrity['total_files'] ?> dosya) SHA-256 referans listesiyle birebir eşleşiyor.</span></div>
<?php endif ?>
<div class="sub-path">Referans Zamanı: <?= $e((string) ($integrity['baseline_at'] ?? '-')) ?> &bull; Son Kontrol: <?= $e($integrity['checked_at']) ?></div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">İki Adımlı Doğrulama (2FA / TOTP)</h2>
<span class="badge <?= $e($user->totpEnabled ? 'badge-ok' : 'badge-warn') ?>"><?= $e($user->totpEnabled ? 'Aktif' : 'Pasif') ?></span>
</div>
<?= $totpHtml ?>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Güvenlik Başlıkları &amp; Kademeli Rate Limiting</h2>
<span class="badge badge-ok"><?= $e($rlBackend) ?></span>
</div>
<form method="post" action="<?= $e($baseUrl . '/headers') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="sec-xframe">X-Frame-Options (Clickjacking Koruması)</label>
<select id="sec-xframe" name="x_frame_options">
<option value="SAMEORIGIN"<?= $sameSel ?>>SAMEORIGIN (Önerilen)</option>
<option value="DENY"<?= $denySel ?>>DENY (Tam Engelleme)</option>
</select>
</div>
<div class="field">
<label for="sec-csp-mode">CSP Uygulama Modu (Geçiş Politikası)</label>
<select id="sec-csp-mode" name="csp_mode">
<option value="enforce"<?= $cspEnforceSel ?>>Enforce (Sıkı Engelleme — Önerilen)</option>
<option value="report-only"<?= $cspReportSel ?>>Report-Only (İzleme / Geçiş Modu)</option>
<option value="off"<?= $cspOffSel ?>>Devre Dışı</option>
</select>
</div>
<div class="field">
<label for="sec-csp">Content-Security-Policy (Özel Override — Boşsa Varsayılan Sıkı Politika)</label>
<textarea id="sec-csp" name="csp" rows="3" placeholder="Boş bırakıldığında Admin ve Public için ayrı sıkı nonce/hash politikası uygulanır."><?= $e($headers['csp']) ?></textarea>
</div>
<div class="field">
<label for="sec-csp-report">CSP Report URI (Opsiyonel)</label>
<input id="sec-csp-report" name="csp_report_uri" type="text" value="<?= $e($headers['csp_report_uri']) ?>" placeholder="/_hb/csp-report">
</div>
<label class="checkbox-item"><input type="checkbox" name="hsts_enabled" value="1"<?= $hstsChecked ?>><span>HTTPS üzerinde HSTS (<code>Strict-Transport-Security</code>) başlığını zorla</span></label>
<label class="checkbox-item"><input type="checkbox" name="hsts_include_subdomains" value="1"<?= $hstsSubChecked ?>><span>HSTS <code>includeSubDomains</code> bayrağını ekle (yalnızca tüm alt alanlar HTTPS ise)</span></label>
<div class="sub-path">Gizli Admin Yolu: <code><?= $e($adminPath) ?></code> &bull; Kademeli Engel: 5 hata → 15 dk, 10 hata → 1 saat.</div>
<button type="submit" class="btn btn-primary">Güvenlik Politikalarını Kaydet</button>
</form>
</article>
</section>

<article class="card stack-sm" style="margin-top:1rem">
<div class="card-header">
<h2 class="card-title">Oturum Güvenliği</h2>
</div>
<p class="sub-path">Hesabınızla açık olan diğer tüm tarayıcı ve cihaz oturumlarını anında sonlandırabilirsiniz.</p>
<form method="post" action="<?= $e($adminPath . '/security/sessions/revoke') ?>" data-confirm="Tüm cihazlardaki aktif oturumlarınız kapatılacak ve yeniden giriş yapmanız gerekecek. Devam edilsin mi?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-danger btn-sm">Tüm Cihazlarda Oturumu Kapat</button>
</form>
</article>
