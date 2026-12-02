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
 * @var string $statusFilter
 * @var bool $turnstileEnabled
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
<?php if ($listing['items'] === []): ?>
<div class="empty-state">Bu filtrede yorum bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Yazar</th><th>Yorum &amp; Yazı</th><th>Durum</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($listing['items'] as $c):
    $st = (string) ($c['status'] ?? 'pending');
    $statusUrl = $baseUrl . '/' . (int) $c['id'] . '/status';
    ?>
<tr><td><strong><?= $e($c['author_name']) ?></strong><div class="sub-path"><?= $e($c['author_email']) ?></div></td><td><div><?= nl2br($e($c['content']), false) ?></div><div class="sub-path"><?= $e($c['post_title'] ?? ('Yazı #' . $c['post_id'])) ?></div></td><td><span class="badge <?= match ($st) { 'approved' => 'badge-ok', 'spam' => 'badge-err', default => 'badge-warn' } ?>"><?= $e($st) ?></span></td><td><div class="row-actions"><form method="post" action="<?= $e($statusUrl) ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="status" value="approved"><button type="submit" class="btn btn-ghost btn-sm">Onayla</button></form><?php if ($st !== 'pending'): ?><form method="post" action="<?= $e($statusUrl) ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="status" value="pending"><button type="submit" class="btn btn-ghost btn-sm">Bekleyen</button></form><?php endif ?><form method="post" action="<?= $e($statusUrl) ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="status" value="spam"><button type="submit" class="btn btn-ghost btn-sm">Spam</button></form><form method="post" action="<?= $e($baseUrl . '/' . (int) $c['id'] . '/delete') ?>" style="margin:0" data-confirm="Bu yorumu kalıcı olarak silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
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
<?php if ($turnstileEnabled): ?><span class="badge badge-ok">Turnstile Aktif</span><?php else: ?><span class="badge badge-neutral">Honeypot + Zamanlayıcı Aktif</span><?php endif ?>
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
