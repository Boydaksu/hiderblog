<?php

declare(strict_types=1);

/**
 * Admin view (ThemeAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $cards
 * @var mixed $discovered
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Temalar &amp; Child-Theme Motoru (<?= $e((string) count($discovered)) ?>)</h2>
<span class="badge badge-ok">Saf PHP &bull; 100/100 CWV</span>
</div>
<div class="grid-2"><?= $cards ?></div>
</section>
