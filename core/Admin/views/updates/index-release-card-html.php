<?php

declare(strict_types=1);

/**
 * Admin view (UpdaterAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $applyForm
 * @var mixed $notesPreview
 * @var mixed $preBadge
 * @var mixed $release
 * @var mixed $releaseBadge
 * @var mixed $releaseLink
 * @var mixed $shaBadge
 */
?>
<div class="stack-md">
<div class="row-actions" style="justify-content:space-between;flex-wrap:wrap">
<div>
<strong><?= $e($release->name) ?></strong> <code><?= $e($release->tagName) ?></code>
<div class="sub-path">Yayın Tarihi: <?= $e(substr($release->publishedAt, 0, 19)) ?> UTC</div>
</div>
<div class="row-actions"><?= $releaseBadge ?><?= $preBadge ?><?= $shaBadge ?></div>
</div>
<?= $notesPreview ?>
<div class="alert alert-ok" style="margin:0">
<span><strong>Güvenli Güncelleme Garantisi:</strong> Güncelleme öncesi otomatik tam <code>.zip</code> yedeği alınır. Yalnızca <code>core/</code> dizini atomik olarak yenilenir; <code>config.php</code>, <code>storage/</code>, <code>public/uploads/</code>, <code>themes/</code> ve <code>plugins/</code> korunur.</span>
</div>
<div class="row-actions"><?= $applyForm ?><?= $releaseLink ?></div>
</div>
