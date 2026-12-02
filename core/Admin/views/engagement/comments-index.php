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
<?php
$curPage = (int) ($listing['current_page'] ?? 1);
$lastPage = (int) ($listing['last_page'] ?? 1);
$stQuery = isset($statusFilter) && $statusFilter !== '' ? ('status=' . rawurlencode((string) $statusFilter) . '&') : '';
if ($lastPage > 1): ?>
<div style="display:flex;justify-content:space-between;align-items:center;gap:.75rem;flex-wrap:wrap">
<span class="sub-path">Sayfa <?= $curPage ?> / <?= $lastPage ?></span>
<div class="chip-row">
<?php if ($curPage > 1): ?>
<a href="<?= $e($baseUrl . '?' . $stQuery . 'page=' . ($curPage - 1)) ?>" class="btn btn-ghost btn-sm">&larr; Önceki</a>
<?php endif; ?>
<?php if ($curPage < $lastPage): ?>
<a href="<?= $e($baseUrl . '?' . $stQuery . 'page=' . ($curPage + 1)) ?>" class="btn btn-ghost btn-sm">Sonraki &rarr;</a>
<?php endif; ?>
</div>
</div>
<?php endif; ?>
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
