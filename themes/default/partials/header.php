<?php

declare(strict_types=1);

/**
 * @var string $siteName
 * @var string $lang
 * @var list<string> $locales
 * @var list<array<string, mixed>> $navCategories
 * @var callable $e
 */
?>
<header class="site-header">
<div class="wrap header-inner">
<a href="/<?= $e($lang ?? 'tr') ?>" class="site-brand"><?= $e($siteName ?? 'HiderBlog') ?></a>
<nav class="site-nav" aria-label="Ana Menü">
<a href="/<?= $e($lang ?? 'tr') ?>"><?= ($lang ?? 'tr') === 'en' ? 'Home' : 'Ana Sayfa' ?></a>
<?php foreach (($navCategories ?? []) as $cat): ?>
<a href="/<?= $e((string) $cat['lang']) ?>/category/<?= $e((string) $cat['slug']) ?>"><?= $e((string) $cat['name']) ?></a>
<?php endforeach; ?>
<?php foreach (($locales ?? ['tr', 'en']) as $loc): ?>
<a href="/<?= $e($loc) ?>" class="lang-pill<?= ($lang ?? 'tr') === $loc ? ' active' : '' ?>"><?= $e(strtoupper($loc)) ?></a>
<?php endforeach; ?>
</nav>
</div>
</header>
