<?php

declare(strict_types=1);

/**
 * Short, readable UTC timestamp ("01.12.2026 18:58") with the full value in a <time> element.
 *
 * @var callable(mixed): string $e
 * @var string $value Y-m-d H:i:s (UTC)
 */
$ts = strtotime($value . ' UTC');
?>
<?php if ($value === '' || $ts === false): ?>—<?php else: ?><time datetime="<?= $e(gmdate('c', $ts)) ?>" title="<?= $e($value) ?> UTC"><?= $e(gmdate('d.m.Y H:i', $ts)) ?></time><?php endif; ?>
