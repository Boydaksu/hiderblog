<?php

declare(strict_types=1);

/**
 * Home page. Page 1: lead story, two tiles, the latest list and the topics; later pages: the list.
 *
 * @var string $siteName
 * @var string $siteDescription
 * @var string $lang
 * @var array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int} $listing
 * @var array<int, string> $cardPictures
 * @var array<int, array{name: string, slug: string, lang: string}> $cardCategories
 * @var bool $isFirstPage
 * @var list<array<string, mixed>> $topics
 * @var string $sidebarAdsHtml
 * @var callable $e
 * @var callable $partial
 */
$hasSidebar = trim((string) ($sidebarAdsHtml ?? '')) !== '';
$en = ($lang ?? 'tr') === 'en';
$items = array_values($listing['items'] ?? []);
$lead = null;
$tiles = [];
if (!empty($isFirstPage) && $items !== []) {
    $lead = array_shift($items);
    // Tiles only when the list below still has posts; otherwise everything stays in one list.
    if (count($items) >= 3) {
        $tiles = array_splice($items, 0, 2);
    }
}
$card = static fn(array $post, string $variant, int $level): string => $partial('partials/post-card.php', [
    'post' => $post,
    'pictureHtml' => $cardPictures[(int) $post['id']] ?? '',
    'category' => $cardCategories[(int) $post['id']] ?? null,
    'variant' => $variant,
    'headingLevel' => $level,
]);
?>
<div class="wrap">
<section class="home-intro">
<h1 class="visually-hidden"><?= $e($siteName ?? 'HiderBlog') ?></h1>
<?php if (trim((string) ($siteDescription ?? '')) !== ''): ?>
<p><?= $e((string) $siteDescription) ?></p>
<?php endif; ?>
</section>

<?php if ($hasSidebar): ?><div class="with-sidebar"><div class="archive-main"><?php endif; ?>
<?php if (($listing['items'] ?? []) === []): ?>
<p class="empty-note"><?= $en ? 'No published posts yet.' : 'Henüz yayınlanmış yazı bulunmuyor.' ?></p>
<?php else: ?>

<?php if ($lead !== null): ?>
<ol class="post-list post-list--lead" aria-label="<?= $en ? 'Featured' : 'Öne çıkan' ?>">
<?= $card($lead, 'lead', 2) ?>
</ol>
<?php endif; ?>

<?php if ($tiles !== []): ?>
<ol class="post-grid" aria-label="<?= $en ? 'Also new' : 'Yeni' ?>">
<?php foreach ($tiles as $tile): ?>
<?= $card($tile, 'tile', 2) ?>
<?php endforeach; ?>
</ol>
<?php endif; ?>

<?php if ($items !== []): ?>
<section class="home-section" aria-labelledby="latest-title">
<?php if ($lead !== null): ?><h2 class="section-title" id="latest-title"><?= $en ? 'Latest posts' : 'Son yazılar' ?></h2><?php endif; ?>
<ol class="post-list">
<?php foreach ($items as $item): ?>
<?= $card($item, 'row', $lead !== null ? 3 : 2) ?>
<?php endforeach; ?>
</ol>
</section>
<?php endif; ?>
<?php endif; ?>

<?= $partial('partials/pagination.php', ['listing' => $listing, 'paginationBase' => $paginationBase ?? ('/' . ($lang ?? 'tr') . '?')]) ?>

<?php if (($topics ?? []) !== []): ?>
<section class="home-section topics" aria-labelledby="topics-title">
<h2 class="section-title" id="topics-title"><?= $en ? 'Topics' : 'Konular' ?></h2>
<ul class="topic-list">
<?php foreach ($topics as $topic): ?>
<li><a href="/<?= $e((string) $topic['lang']) ?>/category/<?= $e((string) $topic['slug']) ?>"><?= $e((string) $topic['name']) ?> <span><?= (int) $topic['post_count'] ?></span></a></li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>
<?= $partial('partials/newsletter-box.php', ['lang' => $lang, 'newsletterFormHtml' => $newsletterFormHtml ?? '']) ?>
<?php if ($hasSidebar): ?></div><div class="sidebar-col"><?= $sidebarAdsHtml ?></div></div><?php endif; ?>
</div>
