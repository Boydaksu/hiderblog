<?php

declare(strict_types=1);

/**
 * Admin view (MaintenanceAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $expiresText
 * @var mixed $status
 */
?>
<div class="stack-sm" style="padding:.85rem;border:1px solid var(--border);border-radius:10px;background:var(--bg)">
<strong style="font-size:.86rem">Aktif Gizli Önizleme Linki (Son geçerlilik: <?= $e($expiresText) ?>)</strong>
<code style="word-break:break-all;padding:.5rem .65rem"><?= $e((string) $status['preview_url']) ?></code>
<div class="row-actions">
<button type="button" class="btn btn-ghost btn-sm" data-copy-preview="<?= $e((string) $status['preview_url']) ?>">Linki Kopyala</button>
<a href="<?= $e((string) $status['preview_url']) ?>" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Yeni Sekmede Önizle</a>
</div>
</div>
