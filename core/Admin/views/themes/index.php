<?php

declare(strict_types=1);

/**
 * Admin view (ThemeAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $cards
 * @var mixed $discovered
 * @var string $colorMode
 * @var array<string, string> $colorModes
 * @var string $baseUrl
 * @var string $csrf
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Görünüm</h2>
</div>
<form method="post" action="<?= $e($baseUrl . '/appearance') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<fieldset class="stack-sm">
<legend>Sitenin renk modu</legend>
<?php foreach ($colorModes as $value => $label): ?>
<label class="checkbox-item"><input type="radio" name="color_mode" value="<?= $e($value) ?>"<?= $value === $colorMode ? ' checked' : '' ?>><span><?= $e($label) ?></span></label>
<?php endforeach; ?>
</fieldset>
<div><button type="submit" class="btn btn-primary">Kaydet</button></div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Temalar &amp; Child-Theme Motoru (<?= $e((string) count($discovered)) ?>)</h2>
<span class="badge badge-ok">Saf PHP &bull; 100/100 CWV</span>
</div>
<div class="grid-2"><?= $cards ?></div>
</section>
