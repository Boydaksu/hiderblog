<?php

declare(strict_types=1);

/**
 * Admin view (DatabaseAdminController::schemaCard). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $applied
 * @var mixed $badge
 * @var mixed $button
 * @var mixed $pending
 * @var mixed $problems
 */
?>
<section class="card stack-md" id="schema-migrations">
<div class="card-header">
<h2 class="card-title">Şema Güncellemesi</h2>
<?= $badge ?>
</div>
<?= $problems ?>
<dl class="stack-sm" style="margin:0;font-size:.9rem">
<div><dt style="color:var(--fg-muted)">Uygulanmış</dt><dd style="margin:0"><code><?= $applied ?></code></dd></div>
<div><dt style="color:var(--fg-muted)">Bekleyen</dt><dd style="margin:0"><code><?= $pending ?></code></dd></div>
</dl>
<p style="margin:0;color:var(--fg-muted);font-size:.85rem">Yeni sürüm yükledikten sonra çalıştırın. Site güncelleme süresince bakım moduna alınır ve önce veritabanı yedeği oluşturulur. CLI karşılığı: <code>php migrate.php</code></p>
<?= $button ?>
</section>
