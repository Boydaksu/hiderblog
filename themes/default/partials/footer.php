<?php

declare(strict_types=1);

/**
 * @var string $siteName
 * @var array{footer_text?: string, footer_links?: list<array{label: string, href: string}>} $appearance
 * @var callable $e
 */
$appCfg = is_array($appearance ?? null) ? $appearance : [];
$customText = trim((string) ($appCfg['footer_text'] ?? ''));
$footerText = $customText !== '' ? $customText : ('© ' . gmdate('Y') . ' ' . ($siteName ?? 'HiderBlog'));
$footerLinks = is_array($appCfg['footer_links'] ?? null) ? $appCfg['footer_links'] : [];
?>
<footer class="site-footer">
<div class="wrap footer-inner">
<span><?= $e($footerText) ?></span>
<div class="meta-row">
<?php foreach ($footerLinks as $fl): ?>
<a href="<?= $e((string) $fl['href']) ?>"><?= $e((string) $fl['label']) ?></a>
<?php endforeach; ?>
<a href="/sitemap.xml">Sitemap</a>
<?php if ($llmsEnabled ?? true): ?><a href="/llms.txt">llms.txt</a><?php endif ?>
</div>
</div>
</footer>
