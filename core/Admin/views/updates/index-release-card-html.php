<?php

declare(strict_types=1);

/**
 * Admin view (UpdaterAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var string $applyDisabled
 * @var string $baseUrl
 * @var string $csrf
 * @var object $release
 * @var bool $updateAvailable
 */
?>
<div class="stack-md">
<div class="row-actions" style="justify-content:space-between;flex-wrap:wrap">
<div>
<strong><?= $e($release->name) ?></strong> <code><?= $e($release->tagName) ?></code>
<div class="sub-path">Yayın Tarihi: <?= $e(substr($release->publishedAt, 0, 19)) ?> UTC</div>
</div>
<div class="row-actions"><?php if ($updateAvailable): ?><span class="badge badge-warn">Güncelleme Mevcut</span><?php else: ?><span class="badge badge-ok">En Güncel Sürüm</span><?php endif ?><?php if ($release->prerelease): ?><span class="badge badge-warn">Ön Sürüm (Pre-release)</span><?php endif ?><?php if ($release->sha256 !== null): ?><span class="badge badge-ok">SHA-256 Doğrulamalı</span><?php else: ?><span class="badge badge-neutral">SHA-256 İsteğe Bağlı</span><?php endif ?></div>
</div>
<?php if (trim($release->body) !== ''): ?><pre style="margin:0;padding:.85rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-size:.84rem;white-space:pre-wrap;max-height:240px;overflow:auto"><?= $e($release->body) ?></pre><?php else: ?><p style="margin:0;color:var(--fg-muted);font-size:.88rem">Bu sürüm için sürüm notu girilmemiş.</p><?php endif ?>
<div class="alert alert-ok" style="margin:0">
<span><strong>Güvenli Güncelleme Garantisi:</strong> Güncelleme öncesi otomatik tam <code>.zip</code> yedeği alınır. Yalnızca <code>core/</code> dizini atomik olarak yenilenir; <code>config.php</code>, <code>storage/</code>, <code>public/uploads/</code>, <code>themes/</code> ve <code>plugins/</code> korunur.</span>
</div>
<div class="row-actions"><form id="updater-apply-form" method="post" action="<?= $e($baseUrl . '/apply') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-primary"<?= $applyDisabled ?>>Yedekle ve v<?= $e($release->version) ?> Sürümüne Güncelle</button></form><script<?= $view->nonceAttr() ?>>document.getElementById("updater-apply-form")?.addEventListener("submit",function(e){if(!window.confirm("Önce otomatik tam yedek alınacak ve yalnızca core/ dizini güncellenecek. Devam edilsin mi?")){e.preventDefault();}});</script><?php if ($release->htmlUrl !== ''): ?><a href="<?= $e($release->htmlUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-ghost btn-sm">GitHub Sürüm Sayfası &rarr;</a><?php endif ?></div>
</div>
