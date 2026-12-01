<?php

declare(strict_types=1);

/**
 * @var string $siteName
 * @var callable $e
 */
?>
<footer class="site-footer">
<div class="wrap footer-inner">
<span>&copy; <?= gmdate('Y') ?> <?= $e($siteName ?? 'HiderBlog') ?></span>
<div class="meta-row">
<a href="/sitemap.xml">Sitemap</a>
<a href="/llms.txt">llms.txt</a>
</div>
</div>
</footer>
