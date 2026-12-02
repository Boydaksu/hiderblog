<?php

declare(strict_types=1);

/**
 * Filter links shown as a chip row; the current one is highlighted and marked aria-current.
 *
 * @var callable(mixed): string $e
 * @var array<string, string> $links label => URL
 * @var string $current URL of the active filter
 */
?>
<nav class="chip-row" aria-label="Filtre">
<?php foreach ($links as $label => $href): $on = $href === $current; ?>
<a href="<?= $e($href) ?>" class="btn btn-sm <?= $on ? 'btn-primary' : 'btn-ghost' ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= $e($label) ?></a>
<?php endforeach ?>
</nav>
