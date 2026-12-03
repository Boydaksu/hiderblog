<?php

declare(strict_types=1);

/**
 * Clean static page template (`type === 'page'`): no author card, comments, related posts or newsletter box.
 *
 * @var array<string, mixed> $post
 * @var \Core\Content\RenderedContent $rendered
 * @var string $heroPicture
 * @var string $lang
 * @var callable $e
 */
?>
<article class="article page-article">
<header class="article-header">
<h1><?= $e((string) ($post['title'] ?? '')) ?></h1>
<?php if (!empty($post['excerpt'])): ?>
<p class="article-lead"><?= $e((string) $post['excerpt']) ?></p>
<?php endif; ?>
<?php if (($heroPicture ?? '') !== ''): ?>
<figure class="article-hero-media"><?= $heroPicture ?></figure>
<?php endif; ?>
</header>

<div class="article-layout">
<?php if ($rendered->tocHtml !== ''): ?>
<aside class="article-rail" aria-label="<?= ($lang ?? 'tr') === 'en' ? 'In this page' : 'Bu sayfada' ?>"><?= $rendered->tocHtml ?></aside>
<?php endif; ?>
<div class="article-body">
<div class="prose"><?= $rendered->html ?></div>
</div>
</div>
</article>
