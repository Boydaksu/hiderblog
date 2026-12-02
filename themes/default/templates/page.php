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
<article class="wrap article page-article">
<header class="article-header">
<h1><?= $e((string) ($post['title'] ?? '')) ?></h1>
<?php if (!empty($post['excerpt'])): ?>
<p class="lead"><?= $e((string) $post['excerpt']) ?></p>
<?php endif; ?>
<?php if (($heroPicture ?? '') !== ''): ?>
<figure class="hero-media"><?= $heroPicture ?></figure>
<?php endif; ?>
</header>

<div class="article-body">
<?php if ($rendered->tocHtml !== ''): ?>
<aside class="article-aside"><?= $rendered->tocHtml ?></aside>
<?php endif; ?>
<div class="prose"><?= $rendered->html ?></div>
</div>
</article>
