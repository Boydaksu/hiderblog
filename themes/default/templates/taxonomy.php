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
<section class="hero">
<h1><?= $e((string) $taxonomy['name']) ?></h1>
<?php if (!empty($taxonomy['description'])): ?>
<p><?= $e((string) $taxonomy['description']) ?></p>
<?php endif; ?>
</section>

<?php if ($hasSidebar): ?><div class="with-sidebar"><div class="archive-main"><?php endif; ?>
<?php if (($listing['items'] ?? []) === []): ?>
<p style="color:var(--muted)"><?= ($lang ?? 'tr') === 'en' ? 'No posts found in this archive.' : 'Bu arşivde henüz yazı bulunmuyor.' ?></p>
<?php else: ?>
<section class="post-grid">
<?php foreach ($listing['items'] as $item): ?>
<?= $partial('partials/post-card.php', [
    'post' => $item,
    'pictureHtml' => $cardPictures[(int) $item['id']] ?? '',
]) ?>
<?php endforeach; ?>
</section>
<?= $partial('partials/pagination.php', ['listing' => $listing, 'paginationBase' => $paginationBase ?? '?']) ?>
<?php endif; ?>
<?php if ($hasSidebar): ?></div><div class="sidebar-col"><?= $sidebarAdsHtml ?></div></div><?php endif; ?>
</div>
