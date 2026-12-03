<?php

declare(strict_types=1);

/**
 * Home page. Left: the lead story and a grid of cards (later pages: the grid only).
 * Right column (first page): most read this week, editor's picks, topics, newsletter, sidebar ads.
 *
 * @var string $siteName
 * @var string $siteDescription
 * @var string $lang
 * @var array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int} $listing
 * @var array<int, string> $cardPictures
 * @var array<int, array{name: string, slug: string, lang: string}> $cardCategories
 * @var bool $isFirstPage
 * @var list<array<string, mixed>> $topics
 * @var list<array<string, mixed>> $trending most read posts this week (analytics), may be empty
 * @var list<array<string, mixed>> $editorPicks posts marked "Editörün seçimi"
 * @var array<int, string> $pickPictures
 * @var string $sidebarAdsHtml
 * @var callable $e
 * @var callable $partial
 */
$en = ($lang ?? 'tr') === 'en';
$items = array_values($listing['items'] ?? []);
$lead = !empty($isFirstPage) && $items !== [] ? array_shift($items) : null;
$trending = array_values($trending ?? []);
$editorPicks = array_values($editorPicks ?? []);
$topics = array_values($topics ?? []);
$newsletterHtml = $partial('partials/newsletter-box.php', ['lang' => $lang, 'newsletterFormHtml' => $newsletterFormHtml ?? '']);
$adsHtml = trim((string) ($sidebarAdsHtml ?? ''));
$hasAside = $trending !== [] || $editorPicks !== [] || $topics !== [] || trim($newsletterHtml) !== '' || $adsHtml !== '';
$card = static fn(array $post, string $variant, int $level): string => $partial('partials/post-card.php', [
    'post' => $post,
    'pictureHtml' => $cardPictures[(int) $post['id']] ?? '',
    'category' => $cardCategories[(int) $post['id']] ?? null,
    'variant' => $variant,
    'headingLevel' => $level,
]);
$url = static fn(array $p): string => '/' . (string) $p['lang'] . '/' . (string) $p['slug'];
?>
<div class="wrap">
<h1 class="visually-hidden"><?= $e($siteName ?? 'HiderBlog') ?></h1>
<?php if (!empty($isFirstPage) && trim((string) ($siteDescription ?? '')) !== ''): ?>
<p class="home-tagline"><?= $e((string) $siteDescription) ?></p>
<?php endif; ?>

<div class="<?= $hasAside ? 'home-layout' : 'home-layout home-layout--single' ?>">
<div class="home-main">
<?php if (($listing['items'] ?? []) === []): ?>
<p class="empty-note"><?= $en ? 'No published posts yet.' : 'Henüz yayınlanmış yazı bulunmuyor.' ?></p>
<?php else: ?>

<?php if ($lead !== null): ?>
<ol class="post-list post-list--lead" aria-label="<?= $en ? 'Featured' : 'Öne çıkan' ?>">
<?= $card($lead, 'lead', 2) ?>
</ol>
<?php endif; ?>

<?php if ($items !== []): ?>
<section class="home-section" aria-labelledby="latest-title">
<h2 class="section-title" id="latest-title"><?= $en ? 'Latest posts' : 'Son yazılar' ?></h2>
<ol class="post-grid">
<?php foreach ($items as $item): ?>
<?= $card($item, 'tile', 3) ?>
<?php endforeach; ?>
</ol>
</section>
<?php endif; ?>
<?php endif; ?>

<?= $partial('partials/pagination.php', ['listing' => $listing, 'paginationBase' => $paginationBase ?? ('/' . ($lang ?? 'tr') . '?')]) ?>
</div>

<?php if ($hasAside): ?>
<aside class="home-aside" aria-label="<?= $en ? 'More to read' : 'Daha fazlası' ?>">
<?php if ($trending !== []): ?>
<section class="aside-block" aria-labelledby="trend-title">
<h2 class="section-title" id="trend-title"><?= $en ? 'Trending this week' : 'Bu hafta çok okunanlar' ?></h2>
<ol class="trend-list">
<?php foreach ($trending as $i => $tp): ?>
<li><span class="trend-rank" aria-hidden="true"><?= $i + 1 ?></span><a href="<?= $e($url($tp)) ?>"><?= $e((string) $tp['title']) ?></a></li>
<?php endforeach; ?>
</ol>
</section>
<?php endif; ?>

<?php if ($editorPicks !== []): ?>
<section class="aside-block" aria-labelledby="picks-title">
<h2 class="section-title" id="picks-title"><?= $en ? "Editor's picks" : 'Editörün seçimi' ?></h2>
<ul class="pick-list">
<?php foreach ($editorPicks as $pick): ?>
<li><a href="<?= $e($url($pick)) ?>">
<span class="pick-thumb"><?php if (($pickPictures[(int) $pick['id']] ?? '') !== ''): ?><?= $pickPictures[(int) $pick['id']] ?><?php else: ?><span class="post-cover cover-<?= abs(crc32((string) $pick['slug'])) % 6 ?>"><span><?= $e(mb_strtoupper(mb_substr(trim((string) $pick['title']) ?: '·', 0, 1))) ?></span></span><?php endif; ?></span>
<span class="pick-title"><?= $e((string) $pick['title']) ?></span>
</a></li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>

<?php if ($topics !== []): ?>
<section class="aside-block" aria-labelledby="topics-title">
<h2 class="section-title" id="topics-title"><?= $en ? 'Topics' : 'Konular' ?></h2>
<ul class="topic-list">
<?php foreach ($topics as $topic): ?>
<li><a href="/<?= $e((string) $topic['lang']) ?>/category/<?= $e((string) $topic['slug']) ?>"><?= $e((string) $topic['name']) ?> <span><?= (int) $topic['post_count'] ?></span></a></li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>

<?= $newsletterHtml ?>
<?php if ($adsHtml !== ''): ?><div class="aside-ads"><?= $adsHtml ?></div><?php endif; ?>
</aside>
<?php endif; ?>
</div>
</div>
