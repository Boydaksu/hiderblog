<?php

declare(strict_types=1);

/**
 * Admin view (NewsletterAdminController::renderSettingsCard). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $digestChecked
 * @var array<string, string> $driverChoices
 * @var mixed $enabledChecked
 * @var array<string, string> $encChoices
 * @var mixed $optInChecked
 * @var mixed $s
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">SMTP / Amazon SES / Resend &amp; Saatlik Parti Limit Ayarları</h2>
<span class="badge badge-ok">AES-256-GCM Şifreli</span>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="grid-2">
<label class="checkbox-item"><input type="checkbox" name="nl_enabled" value="1"<?= $enabledChecked ?>><span>E-Bülten abonelik ve gönderim motorunu etkinleştir</span></label>
<label class="checkbox-item"><input type="checkbox" name="nl_double_optin" value="1"<?= $optInChecked ?>><span>Çift Onaylı Abonelik (Double Opt-In) iste</span></label>
</div>
<div class="grid-2">
<div class="field"><label for="nl-driver">Gönderim Sürücüsü</label><select id="nl-driver" name="nl_driver"><?php foreach ($driverChoices as $val => $label): ?><option value="<?= $e($val) ?>"<?= $s['nl_driver'] === $val ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select></div>
<div class="grid-2">
<div class="field"><label for="nl-batch">Parti Boyutu</label><input id="nl-batch" name="nl_batch_size" type="number" min="1" max="500" value="<?= $e((string) $s['nl_batch_size']) ?>"></div>
<div class="field"><label for="nl-hourly">Saatlik Üst Limit</label><input id="nl-hourly" name="nl_hourly_limit" type="number" min="1" max="10000" value="<?= $e((string) $s['nl_hourly_limit']) ?>"></div>
</div>
</div>
<div class="grid-2">
<div class="field"><label for="nl-from-name">Gönderen Adı</label><input id="nl-from-name" name="nl_from_name" type="text" value="<?= $e((string) $s['nl_from_name']) ?>"></div>
<div class="field"><label for="nl-from-email">Gönderen E-Posta</label><input id="nl-from-email" name="nl_from_email" type="email" value="<?= $e((string) $s['nl_from_email']) ?>"></div>
</div>

<div class="grid-2">
<div class="card stack-sm" style="background:var(--bg)">
<strong>SMTP Ayarları</strong>
<div class="grid-2">
<div class="field"><label for="nl-smtp-host">SMTP Host</label><input id="nl-smtp-host" name="nl_smtp_host" type="text" value="<?= $e((string) $s['nl_smtp_host']) ?>" placeholder="smtp.example.com"></div>
<div class="field"><label for="nl-smtp-port">Port</label><input id="nl-smtp-port" name="nl_smtp_port" type="number" value="<?= $e((string) $s['nl_smtp_port']) ?>"></div>
</div>
<div class="field"><label for="nl-smtp-enc">Şifreleme</label><select id="nl-smtp-enc" name="nl_smtp_encryption"><?php foreach ($encChoices as $val => $label): ?><option value="<?= $e($val) ?>"<?= $s['nl_smtp_encryption'] === $val ? ' selected' : '' ?>><?= $e($label) ?></option><?php endforeach ?></select></div>
<div class="field"><label for="nl-smtp-user">Kullanıcı Adı</label><input id="nl-smtp-user" name="nl_smtp_user" type="text" value="<?= $e((string) $s['nl_smtp_user']) ?>" autocomplete="off"></div>
<div class="field"><label for="nl-smtp-pass">Şifre (<?= $e(!empty($s['has_smtp_pass']) ? 'Kayıtlı' : 'Girilmedi') ?>)</label><input id="nl-smtp-pass" name="nl_smtp_pass" type="password" placeholder="Değiştirmek için girin" autocomplete="new-password"></div>
</div>

<div class="card stack-sm" style="background:var(--bg)">
<strong>Resend &amp; Amazon SES API Ayarları</strong>
<div class="field"><label for="nl-resend">Resend API Anahtarı (<?= $e(!empty($s['has_resend_key']) ? 'Kayıtlı' : 'Girilmedi') ?>)</label><input id="nl-resend" name="nl_resend_key" type="password" placeholder="re_..." autocomplete="new-password"></div>
<div class="field"><label for="nl-ses-reg">Amazon SES Bölgesi</label><input id="nl-ses-reg" name="nl_ses_region" type="text" value="<?= $e((string) $s['nl_ses_region']) ?>" placeholder="eu-central-1"></div>
<div class="field"><label for="nl-ses-ak">SES Access Key ID</label><input id="nl-ses-ak" name="nl_ses_access_key" type="text" value="<?= $e((string) $s['nl_ses_access_key']) ?>" autocomplete="off"></div>
<div class="field"><label for="nl-ses-sk">SES Secret Access Key (<?= $e(!empty($s['has_ses_secret_key']) ? 'Kayıtlı' : 'Girilmedi') ?>)</label><input id="nl-ses-sk" name="nl_ses_secret_key" type="password" placeholder="Değiştirmek için girin" autocomplete="new-password"></div>
</div>
</div>
<div class="card stack-sm" style="background:var(--bg)">
<strong>Otomatik Haftalık E-Bülten Özeti (Autopilot)</strong>
<label class="checkbox-item"><input type="checkbox" name="nl_digest_enabled" value="1"<?= $digestChecked ?? '' ?>><span>Cron aracılığıyla yeni yazılardan otomatik bülten özeti kuyruğa ekle</span></label>
<div class="grid-2">
<div class="field"><label for="nl-digest-days">Dönem (Gün: 1–30)</label><input id="nl-digest-days" name="nl_digest_days" type="number" min="1" max="30" value="<?= $e((string) ($s['nl_digest_days'] ?? 7)) ?>"></div>
<div class="field"><label for="nl-digest-subject">Özet Konu Başlığı</label><input id="nl-digest-subject" name="nl_digest_subject" type="text" maxlength="180" value="<?= $e((string) ($s['nl_digest_subject'] ?? 'Haftalık Yeni Yazılar Özeti')) ?>"></div>
</div>
</div>
<div><button type="submit" class="btn btn-primary">E-Bülten &amp; Sürücü Ayarlarını Kaydet</button></div>
</form>
</section>
