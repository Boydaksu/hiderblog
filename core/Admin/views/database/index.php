<?php

declare(strict_types=1);

/**
 * Admin view (DatabaseAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $driver
 * @var mixed $schemaCard
 * @var mixed $version
 */
?>
<?= $schemaCard ?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Veritabanı Altyapısı</h2>
<span class="badge badge-neutral"><?= $e($driver) ?> <?= $e($version) ?></span>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.92rem">Bu kurulum şu anda <strong><?= $e($driver) ?></strong> sürücüsü ile çalışıyor. SQLite Sıfır-Konfigürasyon (WAL) bakım araçları yalnızca <code>db.driver = 'sqlite'</code> modunda aktiftir.</p>
</section>
