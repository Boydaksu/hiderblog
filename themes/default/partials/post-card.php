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
<li class="post-item">
<article>
<div class="meta-row">
<?php if (!empty($post['published_at'])): ?>
<time datetime="<?= $e((string) $post['published_at']) ?>"><?= $e(substr((string) $post['published_at'], 0, 10)) ?></time>
<?php endif; ?>
<?php if (($post['type'] ?? 'post') === 'page'): ?><span class="meta-sep">·</span><span><?= ($post['lang'] ?? 'tr') === 'en' ? 'Page' : 'Sayfa' ?></span><?php endif; ?>
</div>
<h2><a href="<?= $e($postUrl) ?>"><?= $e((string) $post['title']) ?></a></h2>
<?php if ($summary !== ''): ?>
<p><?= $e($summary) ?></p>
<?php endif; ?>
<?php if (!empty($pictureHtml)): ?>
<a href="<?= $e($postUrl) ?>" class="post-thumb" tabindex="-1" aria-hidden="true"><?= $pictureHtml ?></a>
<?php endif; ?>
</article>
</li>
