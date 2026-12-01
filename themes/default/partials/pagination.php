<?php

declare(strict_types=1);

/**
 * Prev/next + numbered page links for archive listings.
 *
 * @var array{current_page: int, last_page: int} $listing
 * @var string $paginationBase URL ending in "?" or "&", e.g. "/tr/category/php?"
 * @var string $lang
 * @var callable $e
 */
$current = (int) ($listing['current_page'] ?? 1);
$last = (int) ($listing['last_page'] ?? 1);
if ($last <= 1) {
    return;
}
$href = static fn(int $p): string => $p > 1 ? $paginationBase . 'page=' . $p : rtrim($paginationBase, '?&');
$en = ($lang ?? 'tr') === 'en';
$window = array_unique(array_filter([1, $current - 1, $current, $current + 1, $last], static fn(int $p): bool => $p >= 1 && $p <= $last));
sort($window);
?>
<nav class="pagination" aria-label="<?= $en ? 'Pages' : 'Sayfalar' ?>">
<?php if ($current > 1): ?><a href="<?= $e($href($current - 1)) ?>" rel="prev">&larr; <?= $en ? 'Previous' : 'Önceki' ?></a><?php endif; ?>
<?php $prev = 0; foreach ($window as $p): ?>
<?php if ($prev && $p > $prev + 1): ?><span aria-hidden="true">&hellip;</span><?php endif; ?>
<?php if ($p === $current): ?><span aria-current="page" class="current"><?= $p ?></span><?php else: ?><a href="<?= $e($href($p)) ?>"><?= $p ?></a><?php endif; ?>
<?php $prev = $p; endforeach; ?>
<?php if ($current < $last): ?><a href="<?= $e($href($current + 1)) ?>" rel="next"><?= $en ? 'Next' : 'Sonraki' ?> &rarr;</a><?php endif; ?>
</nav>
