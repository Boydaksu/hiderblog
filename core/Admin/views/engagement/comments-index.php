<?php

declare(strict_types=1);

/**
 * Admin view (EngagementAdminController::commentsIndex). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var \Core\Admin\AdminView $view
 * @var string $baseUrl
 * @var mixed $csrf
 * @var mixed $listing
 * @var mixed $siteKey
 * @var string $statusFilter
 * @var bool $turnstileEnabled
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yorumlar <span class="count">(<?= $listing['total'] ?>)</span></h2>
<?php $filterUrl = static fn(string $st): string => $st === '' ? $baseUrl : $baseUrl . '?status=' . $st; ?>
<?= $view->template('partials/filters', ['links' => ['Tümü' => $filterUrl(''), 'Onay bekleyen' => $filterUrl('pending'), 'Onaylı' => $filterUrl('approved'), 'Spam' => $filterUrl('spam')], 'current' => $filterUrl($statusFilter)]) ?>
</div>
<?php if ($listing['items'] === []): ?>
<div class="empty-state">Bu filtrede yorum bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Yazar</th><th>Yorum</th><th>Durum</th><th><span class="sr-only">İşlemler</span></th></tr></thead><tbody>
<?php
$statusLabels = ['pending' => ['Onay bekliyor', 'badge-warn'], 'approved' => ['Onaylı', 'badge-ok'], 'spam' => ['Spam', 'badge-err']];
$actions = ['approved' => 'Onayla', 'pending' => 'Beklemeye al', 'spam' => 'Spam'];
foreach ($listing['items'] as $c):
    $st = (string) ($c['status'] ?? 'pending');
    [$stLabel, $stClass] = $statusLabels[$st] ?? $statusLabels['pending'];
    $statusUrl = $baseUrl . '/' . (int) $c['id'] . '/status';
    $postTitle = (string) ($c['post_title'] ?? ('Yazı #' . $c['post_id']));
    $postUrl = ($c['post_slug'] ?? '') !== '' ? '/' . $c['post_lang'] . '/' . $c['post_slug'] : '';
    ?>
<tr><td data-label="Yazar"><strong><?= $e($c['author_name']) ?></strong><div class="sub-path"><?= $e($c['author_email']) ?></div><div class="help"><?= $view->template('partials/date', ['value' => (string) ($c['created_at'] ?? '')]) ?></div></td><td data-label="Yorum"><div><?= nl2br($e($c['content']), false) ?></div><div class="help"><?php if ($postUrl !== ''): ?><a href="<?= $e($postUrl) ?>" target="_blank" rel="noopener"><?= $e($postTitle) ?></a><?php else: ?><?= $e($postTitle) ?><?php endif ?></div></td><td data-label="Durum"><span class="badge <?= $stClass ?>"><?= $e($stLabel) ?></span></td><td data-label=""><div class="row-actions"><?php foreach ($actions as $to => $label): if ($to === $st) { continue; } ?><form method="post" action="<?= $e($statusUrl) ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="status" value="<?= $to ?>"><button type="submit" class="btn btn-sm <?= $to === 'approved' ? 'btn-primary' : 'btn-ghost' ?>"><?= $label ?></button></form><?php endforeach ?><form method="post" action="<?= $e($baseUrl . '/' . (int) $c['id'] . '/delete') ?>" data-confirm="Bu yorumu kalıcı olarak silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
<?php
$curPage = (int) ($listing['current_page'] ?? 1);
$lastPage = (int) ($listing['last_page'] ?? 1);
$stQuery = isset($statusFilter) && $statusFilter !== '' ? ('status=' . rawurlencode((string) $statusFilter) . '&') : '';
if ($lastPage > 1): ?>
<div class="split-row">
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
<h2 class="card-title">Spam koruması</h2>
<?php if ($turnstileEnabled): ?><span class="badge badge-ok">Turnstile açık</span><?php else: ?><span class="badge badge-neutral">Temel koruma</span><?php endif ?>
</div>
<p class="help">Gizli alan ve süre kontrolü her zaman açıktır. Daha güçlü koruma için Cloudflare Turnstile anahtarlarını girin (isteğe bağlı).</p>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="grid-2">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="ts-site">Turnstile site anahtarı</label>
<input id="ts-site" name="turnstile_site_key" type="text" value="<?= $e($siteKey) ?>" autocomplete="off">
</div>
<div class="field">
<label for="ts-secret">Turnstile gizli anahtarı</label>
<input id="ts-secret" name="turnstile_secret_key" type="password" value="" placeholder="Değiştirmek için girin" autocomplete="new-password">
</div>
<div class="span-all">
<button type="submit" class="btn btn-primary">Kaydet</button>
</div>
</form>
</section>
