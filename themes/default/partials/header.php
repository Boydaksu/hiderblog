<?php

declare(strict_types=1);

/**
 * @var string $siteName
 * @var string $lang
 * @var list<string> $locales
 * @var list<array<string, mixed>> $navCategories
 * @var list<array{label: string, href: string}> $navItems menu from the admin panel (falls back to categories)
 * @var callable $e
 */
$navLinks = $navItems ?? array_map(
    static fn(array $c): array => ['label' => (string) $c['name'], 'href' => '/' . (string) $c['lang'] . '/category/' . (string) $c['slug']],
    $navCategories ?? [],
);
?>
<header class="site-header">
<div class="wrap header-inner">
<a href="/<?= $e($lang ?? 'tr') ?>" class="site-brand"><?= $e($siteName ?? 'HiderBlog') ?></a>
<input type="checkbox" id="nav-toggle" class="nav-toggle visually-hidden" aria-controls="site-nav">
<label for="nav-toggle" class="nav-toggle-label"><?= ($lang ?? 'tr') === 'en' ? 'Menu' : 'Menü' ?></label>
<nav class="site-nav" id="site-nav" aria-label="<?= ($lang ?? 'tr') === 'en' ? 'Main menu' : 'Ana menü' ?>">
<?php foreach ($navLinks as $link): ?>
<a href="<?= $e((string) $link['href']) ?>"><?= $e((string) $link['label']) ?></a>
<?php endforeach; ?>
<form method="get" action="/<?= $e($lang ?? 'tr') ?>/ara" class="search-form" role="search">
<label for="site-search" class="visually-hidden"><?= ($lang ?? 'tr') === 'en' ? 'Search' : 'Ara' ?></label>
<input id="site-search" type="search" name="q" minlength="2" maxlength="100" placeholder="<?= ($lang ?? 'tr') === 'en' ? 'Search…' : 'Ara…' ?>">
</form>
<?php if (count($locales ?? []) > 1): ?>
<span class="lang-switch">
<?php foreach (($locales ?? ['tr', 'en']) as $loc): ?>
<a href="/<?= $e($loc) ?>" class="lang-pill<?= ($lang ?? 'tr') === $loc ? ' active' : '' ?>" hreflang="<?= $e($loc) ?>"<?= ($lang ?? 'tr') === $loc ? ' aria-current="true"' : '' ?>><?= $e(strtoupper($loc)) ?></a>
<?php endforeach; ?>
</span>
<?php endif; ?>
</nav>
</div>
</header>
