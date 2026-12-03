<?php

declare(strict_types=1);

/**
 * @var array{id: int, slug: string, display_name: string, bio: string, avatar_url: string, social_links: array<string, string>} $author
 * @var array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int} $listing
 * @var array<int, string> $cardPictures
 * @var string $paginationBase
 * @var string $lang
 * @var callable $e
 * @var callable $partial
 */
$en = ($lang ?? 'tr') === 'en';
?>
<div class="wrap">
<section class="hero author-hero">
<?php if ($author['avatar_url'] !== ''): ?>
<img src="<?= $e($author['avatar_url']) ?>" alt="" width="96" height="96" class="author-avatar" loading="eager" decoding="async">
<?php endif; ?>
<div>
<h1><?= $e($author['display_name']) ?></h1>
<?php if (trim($author['bio']) !== ''): ?>
<p><?= nl2br($e($author['bio']), false) ?></p>
<?php endif; ?>
<?php if ($author['social_links'] !== []): ?>
<p class="author-links">
<?php foreach ($author['social_links'] as $name => $url): ?>
<a href="<?= $e($url) ?>" rel="me noopener" target="_blank"><?= $e(ucfirst((string) $name)) ?></a>
<?php endforeach; ?>
</p>
<?php endif; ?>
</div>
</section>

<?php if (($listing['items'] ?? []) === []): ?>
<p class="empty-note"><?= $en ? 'No posts yet.' : 'Henüz yazı yok.' ?></p>
<?php else: ?>
<h2 class="section-title"><?= $en ? 'Posts' : 'Yazıları' ?></h2>
<ol class="post-list">
<?php foreach ($listing['items'] as $item): ?>
<?= $partial('partials/post-card.php', ['post' => $item, 'pictureHtml' => $cardPictures[(int) $item['id']] ?? '', 'headingLevel' => 3]) ?>
<?php endforeach; ?>
</ol>
<?= $partial('partials/pagination.php', ['listing' => $listing, 'paginationBase' => $paginationBase]) ?>
<?php endif; ?>
</div>
