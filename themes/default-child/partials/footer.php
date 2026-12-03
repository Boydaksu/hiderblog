<?php

declare(strict_types=1);

/**
 * Child-Theme override example: overrides ONLY partials/footer.php while inheriting
 * all layouts, templates, and CSS assets from themes/default.
 *
 * @var string $siteName
 * @var callable $e
 */
?>
<footer class="site-footer" data-theme-layer="default-child">
<div class="wrap footer-inner">
<span>&copy; <?= gmdate('Y') ?> <?= $e($siteName ?? 'HiderBlog') ?> &mdash; Child Theme</span>
<div class="meta-row">
<a href="/sitemap.xml">Sitemap</a>
<?php if ($llmsEnabled ?? true): ?><a href="/llms.txt">llms.txt</a><?php endif ?>
</div>
</div>
</footer>
