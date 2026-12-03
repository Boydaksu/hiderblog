<?php

declare(strict_types=1);

/**
 * @var array<string, mixed> $taxonomy
 * @var array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int} $listing
 * @var array<int, string> $cardPictures
 * @var string $sidebarAdsHtml
 * @var string $lang
 * @var callable $e
 * @var callable $partial
 */
$hasSidebar = trim((string) ($sidebarAdsHtml ?? '')) !== '';
?>
<div class="wrap">
<?php
$isTag = ($taxonomy['type'] ?? 'category') === 'tag';
$total = (int) ($listing['total'] ?? 0);
$kind = ($lang ?? 'tr') === 'en' ? ($isTag ? 'Tag' : 'Category') : ($isTag ? 'Etiket' : 'Kategori');
$countLabel = ($lang ?? 'tr') === 'en' ? $total . ' ' . ($total === 1 ? 'article' : 'articles') : $total . ' yazı';
?>
<section class="hero archive-hero">
<p class="archive-kicker"><?= $e($kind) ?> · <?= $e($countLabel) ?></p>
<h1><?= $e($isTag ? '#' . (string) $taxonomy['name'] : (string) $taxonomy['name']) ?></h1>
<?php if (!empty($taxonomy['description'])): ?>
<p><?= $e((string) $taxonomy['description']) ?></p>
<?php endif; ?>
</section>

<?php if ($hasSidebar): ?><div class="with-sidebar"><div class="archive-main"><?php endif; ?>
<?php if (($listing['items'] ?? []) === []): ?>
<p class="empty-note"><?= ($lang ?? 'tr') === 'en' ? 'No posts found in this archive.' : 'Bu arşivde henüz yazı bulunmuyor.' ?></p>
<?php else: ?>
<ol class="post-grid post-grid--archive">
<?php foreach ($listing['items'] as $item): ?>
<?= $partial('partials/post-card.php', [
    'post' => $item,
    'pictureHtml' => $cardPictures[(int) $item['id']] ?? '',
    'variant' => 'tile',
]) ?>
<?php endforeach; ?>
</ol>
<?= $partial('partials/pagination.php', ['listing' => $listing, 'paginationBase' => $paginationBase ?? '?']) ?>
<?php endif; ?>
<?php if ($hasSidebar): ?></div><div class="sidebar-col"><?= $sidebarAdsHtml ?></div></div><?php endif; ?>
</div>
