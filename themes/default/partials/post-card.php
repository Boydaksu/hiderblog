<?php

declare(strict_types=1);

/**
 * One post in a list.
 *
 * @var array<string, mixed> $post
 * @var string $pictureHtml featured image, or '' for the typographic cover
 * @var array{name: string, slug: string, lang: string}|null $category shown as a kicker
 * @var string $variant 'row' (default list row), 'lead' (home page top story) or 'tile' (image on top)
 * @var int $headingLevel 2 or 3
 * @var callable $e
 * @var callable $partial
 */
$postUrl = '/' . (string) $post['lang'] . '/' . (string) $post['slug'];
$summary = trim((string) ($post['tldr_summary'] ?? ($post['excerpt'] ?? '')));
$variant = in_array($variant ?? 'row', ['row', 'lead', 'tile'], true) ? ($variant ?? 'row') : 'row';
$h = ($headingLevel ?? 2) === 3 ? 'h3' : 'h2';
$cat = is_array($category ?? null) ? $category : null;
$title = (string) $post['title'];
// Posts without an image get a typographic cover; the tint is stable per post.
$tint = abs(crc32((string) $post['slug'])) % 6;
$initial = mb_strtoupper(mb_substr(trim($title) !== '' ? trim($title) : '·', 0, 1));
?>
<li class="post-item post-item--<?= $e($variant) ?>">
<article>
<a href="<?= $e($postUrl) ?>" class="post-thumb" tabindex="-1" aria-hidden="true">
<?php if (($pictureHtml ?? '') !== ''): ?>
<?= $pictureHtml ?>
<?php else: ?>
<span class="post-cover cover-<?= $tint ?>"><span><?= $e($initial) ?></span></span>
<?php endif; ?>
</a>
<div class="post-body">
<div class="meta-row">
<?php if ($cat !== null): ?>
<a class="kicker" href="/<?= $e($cat['lang']) ?>/category/<?= $e($cat['slug']) ?>"><?= $e($cat['name']) ?></a>
<?php endif; ?>
<?php if (($post['type'] ?? 'post') === 'page'): ?><span class="kicker"><?= ($post['lang'] ?? 'tr') === 'en' ? 'Page' : 'Sayfa' ?></span><?php endif; ?>
<?php if (!empty($post['published_at'])): ?>
<?= $partial('partials/date.php', ['date' => (string) $post['published_at'], 'lang' => (string) ($post['lang'] ?? 'tr')]) ?>
<?php endif; ?>
</div>
<<?= $h ?> class="post-title"><a href="<?= $e($postUrl) ?>"><?= $e($title) ?></a></<?= $h ?>>
<?php if (!empty($post['search_snippet'])): ?>
<p class="search-snippet"><?= (string) $post['search_snippet'] ?></p>
<?php elseif ($summary !== ''): ?>
<p><?= $e($summary) ?></p>
<?php endif; ?>
</div>
</article>
</li>
