<?php

declare(strict_types=1);

/**
 * Admin view (SecurityAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $qrSvg
 * @var string $secret
 */
?>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Google Authenticator, Authy veya 1Password ile yerel QR kodunu tarayın (hiçbir harici API'ye veri gönderilmez):</p>
<div style="display:flex;gap:1.25rem;flex-wrap:wrap;align-items:center">
<div style="padding:.5rem;background:#fff;border-radius:10px;border:1px solid var(--border)"><?= $qrSvg ?></div>
<div class="stack-sm" style="flex:1;min-width:210px">
<div class="field">
<label>Manuel Kurulum Anahtarı (Base32)</label>
<code style="word-break:break-all;padding:.45rem .6rem"><?= $e($secret) ?></code>
</div>
<form method="post" action="<?= $e($baseUrl . '/2fa/enable') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="enable-totp-code">Uygulamadaki 6 Haneli Kodu Doğrulayın</label>
<input id="enable-totp-code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="000000" required>
</div>
<button type="submit" class="btn btn-primary">2FA'yı Etkinleştir</button>
</form>
</div>
</div>
