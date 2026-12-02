<?php

declare(strict_types=1);

/**
 * Admin view (SecurityAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var list<string> $newCodes
 * @var mixed $recoveryCount
 */
?>
<?php if ($newCodes !== []): ?><div class="alert alert-ok" style="flex-direction:column;align-items:stretch;gap:.5rem"><strong>Tek Kullanımlık Kurtarma Kodlarınız (Yalnızca Bir Kez Gösterilir — Güvenle Saklayın):</strong><div style="display:flex;flex-wrap:wrap;gap:.5rem"><?= implode(' ', array_map(static fn(string $c): string => '<code>' . $e($c) . '</code>', $newCodes)) ?></div></div><?php endif ?>
<div class="alert alert-ok"><span>Google Authenticator (RFC 6238 TOTP) hesabınızda aktif. Kalan kurtarma kodu: <strong><?= $recoveryCount ?></strong>.</span></div>
<form method="post" action="<?= $e($baseUrl . '/2fa/recovery-codes') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="regen-cred">Kurtarma Kodlarını Yenilemek İçin Mevcut Şifreniz</label>
<input id="regen-cred" name="confirm_password" type="password" autocomplete="current-password" required placeholder="Mevcut şifre">
</div>
<button type="submit" class="btn btn-ghost btn-sm">Kurtarma Kodlarını Yenile</button>
</form>
<form method="post" action="<?= $e($baseUrl . '/2fa/disable') ?>" class="stack-sm">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="disable-cred">2FA'yı Kapatmak İçin Şifre veya TOTP Kodu</label>
<input id="disable-cred" name="confirm_password" type="password" autocomplete="current-password" required placeholder="Mevcut şifre veya TOTP kodu">
</div>
<button type="submit" class="btn btn-danger-ghost">2FA Korumasını Devre Dışı Bırak</button>
</form>
