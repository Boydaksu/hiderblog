<?php

declare(strict_types=1);

/**
 * Step-up re-authentication banner shown when the 10-minute critical-action window has expired.
 *
 * @var callable(mixed): string $e
 * @var string $adminBase
 * @var string $csrf
 * @var string $returnTo
 * @var string $actionNote
 */
?>
<section class="alert alert-warn" role="status" style="flex-direction:column;align-items:stretch;gap:.65rem;margin-bottom:1rem">
<div><strong>Kimlik Yeniden Doğrulaması Gerekli:</strong> <?= $e($actionNote) ?> Son 10 dakika içinde doğrulama yapmadığınız için mevcut şifrenizi veya 2FA kodunuzu girerek 10 dakikalık yetki penceresini açabilirsiniz.</div>
<form method="post" action="<?= $e($adminBase . '/security/step-up') ?>" class="row-actions" style="margin:0;flex-wrap:wrap">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="return_to" value="<?= $e($returnTo) ?>">
<input type="password" name="stepup_credential" autocomplete="current-password" placeholder="Mevcut şifreniz veya 2FA kodunuz" required style="max-width:280px">
<button type="submit" class="btn btn-primary btn-sm">10 Dakikalığına Doğrula</button>
</form>
</section>
