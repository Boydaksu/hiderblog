<?php

declare(strict_types=1);

/**
 * @var string $siteName
 * @var string $siteDescription
 * @var string $lang
 * @var array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int} $listing
 * @var array<int, string> $cardPictures
 * @var string $sidebarAdsHtml
 * @var callable $e
 * @var callable $partial
 */
$hasSidebar = trim((string) ($sidebarAdsHtml ?? '')) !== '';
?>
<div class="wrap">
<section class="hero">
<h1><?= $e($siteName ?? 'HiderBlog') ?></h1>
<p><?= $e($siteDescription ?? '') ?></p>
</section>

<?php if ($hasSidebar): ?><div class="with-sidebar"><div class="archive-main"><?php endif; ?>
<?php if (($listing['items'] ?? []) === []): ?>
<p style="color:var(--muted)"><?= ($lang ?? 'tr') === 'en' ? 'No published posts yet.' : 'Henüz yayınlanmış yazı bulunmuyor.' ?></p>
<?php else: ?>
<section class="post-grid" aria-label="Yazılar">
<?php foreach ($listing['items'] as $item): ?>
<?= $partial('partials/post-card.php', [
    'post' => $item,
    'pictureHtml' => $cardPictures[(int) $item['id']] ?? '',
]) ?>
<?php endforeach; ?>
</section>
<?php endif; ?>

<?= $partial('partials/pagination.php', ['listing' => $listing, 'paginationBase' => $paginationBase ?? ('/' . ($lang ?? 'tr') . '?')]) ?>
<?php if ($hasSidebar): ?></div><div class="sidebar-col"><?= $sidebarAdsHtml ?></div></div><?php endif; ?>
</div>
