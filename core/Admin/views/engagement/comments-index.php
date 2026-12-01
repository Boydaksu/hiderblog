<?php

declare(strict_types=1);

/**
 * Admin view (EngagementAdminController::commentsIndex). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $listing
 * @var mixed $siteKey
 * @var mixed $tableHtml
 * @var mixed $tsBadge
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yorum Moderasyonu (<?= $listing['total'] ?>)</h2>
<div class="chip-row">
<a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">Tümü</a>
<a href="<?= $e($baseUrl . '?status=pending') ?>" class="btn btn-ghost btn-sm">Bekleyen</a>
<a href="<?= $e($baseUrl . '?status=approved') ?>" class="btn btn-ghost btn-sm">Onaylı</a>
<a href="<?= $e($baseUrl . '?status=spam') ?>" class="btn btn-ghost btn-sm">Spam</a>
</div>
</div>
<?= $tableHtml ?>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Cloudflare Turnstile &amp; Anti-Spam Kalkanı</h2>
<?= $tsBadge ?>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="grid-2">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="ts-site">Turnstile Site Key (Opsiyonel)</label>
<input id="ts-site" name="turnstile_site_key" type="text" value="<?= $e($siteKey) ?>" autocomplete="off">
</div>
<div class="field">
<label for="ts-secret">Turnstile Secret Key</label>
<input id="ts-secret" name="turnstile_secret_key" type="password" value="" placeholder="Değiştirmek için girin" autocomplete="new-password">
</div>
<div style="grid-column:1/-1">
<button type="submit" class="btn btn-primary">Anti-Spam Ayarlarını Kaydet</button>
</div>
</form>
</section>
