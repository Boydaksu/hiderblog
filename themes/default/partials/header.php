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
<button type="button" class="theme-toggle" data-theme-toggle aria-pressed="false" aria-label="<?= ($lang ?? 'tr') === 'en' ? 'Dark mode' : 'Koyu tema' ?>" title="<?= ($lang ?? 'tr') === 'en' ? 'Light / dark' : 'Açık / koyu' ?>" hidden>
<svg class="icon-moon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5a8.5 8.5 0 1 0 10.7 10.7Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
<svg class="icon-sun" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 2.5v2.2M12 19.3v2.2M2.5 12h2.2M19.3 12h2.2M5.3 5.3l1.6 1.6M17.1 17.1l1.6 1.6M5.3 18.7l1.6-1.6M17.1 6.9l1.6-1.6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
</button>
</div>
</header>
