<?php

declare(strict_types=1);

/**
 * Admin view (DatabaseAdminController::schemaCard). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var string $applied
 * @var string $baseUrl
 * @var bool $canMigrate
 * @var string $csrf
 * @var string $pending
 * @var int $pendingCount
 * @var list<string> $problems
 */
?>
<section class="card stack-md" id="schema-migrations">
<div class="card-header">
<h2 class="card-title">Şema Güncellemesi</h2>
<?php if ($problems !== []): ?><span class="badge badge-err">Sorun var</span><?php elseif ($pendingCount > 0): ?><span class="badge badge-warn"><?= $pendingCount ?> bekleyen</span><?php else: ?><span class="badge badge-ok">Güncel</span><?php endif ?>
</div>
<?php foreach ($problems as $p): ?><div class="alert alert-err" role="alert"><?= $e($p) ?></div><?php endforeach ?>
<dl class="stack-sm" style="margin:0;font-size:.9rem">
<div><dt style="color:var(--fg-muted)">Uygulanmış</dt><dd style="margin:0"><code><?= $e($applied) ?></code></dd></div>
<div><dt style="color:var(--fg-muted)">Bekleyen</dt><dd style="margin:0"><code><?= $e($pending) ?></code></dd></div>
</dl>
<p style="margin:0;color:var(--fg-muted);font-size:.85rem">Yeni sürüm yükledikten sonra çalıştırın. Site güncelleme süresince bakım moduna alınır ve önce veritabanı yedeği oluşturulur. CLI karşılığı: <code>php migrate.php</code></p>
<?php if ($canMigrate): ?><form method="post" action="<?= $e($baseUrl . '/migrate') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-primary">Yedek al ve güncelle</button></form><?php endif ?>
</section>
