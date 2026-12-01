<?php

declare(strict_types=1);

/**
 * @var array<string, mixed> $post
 * @var string $pictureHtml
 * @var callable $e
 */
$postUrl = '/' . (string) $post['lang'] . '/' . (string) $post['slug'];
$summary = trim((string) ($post['tldr_summary'] ?? ($post['excerpt'] ?? '')));
?>
<article class="post-card">
<?php if (!empty($pictureHtml)): ?>
<a href="<?= $e($postUrl) ?>"><?= $pictureHtml ?></a>
<?php endif; ?>
<div class="meta-row">
<span><?= $e(strtoupper((string) $post['lang'])) ?></span>
<?php if (!empty($post['published_at'])): ?>
<time datetime="<?= $e((string) $post['published_at']) ?>"><?= $e(substr((string) $post['published_at'], 0, 10)) ?></time>
<?php endif; ?>
</div>
<h2><a href="<?= $e($postUrl) ?>"><?= $e((string) $post['title']) ?></a></h2>
<?php if ($summary !== ''): ?>
<p><?= $e($summary) ?></p>
<?php endif; ?>
</article>
