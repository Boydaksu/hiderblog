<?php

declare(strict_types=1);

/**
 * @var string $siteName
 * @var string $lang
 * @var list<string> $locales
 * @var list<array<string, mixed>> $navCategories
 * @var list<array{label: string, href: string}> $navItems menu from the admin panel (falls back to categories)
 * @var array<string, string> $langSwitchUrls optional per-locale URL overrides for translated posts/pages
 * @var array{logo_url?: string} $appearance
 * @var callable $e
 * @var string $activeNavPath optional: the menu link to mark as current (e.g. "/tr/category/php")
 * @var callable $t
 */
$navLinks = $navItems ?? array_map(
    static fn(array $c): array => ['label' => (string) $c['name'], 'href' => '/' . (string) $c['lang'] . '/category/' . (string) $c['slug']],
    $navCategories ?? [],
);
$logoUrl = is_array($appearance ?? null) ? trim((string) ($appearance['logo_url'] ?? '')) : '';
$switchMap = is_array($langSwitchUrls ?? null) ? $langSwitchUrls : [];
?>
<header class="site-header">
<input type="checkbox" id="nav-toggle" class="nav-toggle visually-hidden" aria-controls="site-nav">
<div class="wrap header-inner">
<a href="/<?= $e($lang ?? 'tr') ?>" class="site-brand">
<?php if ($logoUrl !== ''): ?>
<img class="site-logo" src="<?= $e($logoUrl) ?>" alt="" width="28" height="28">
<?php else: ?>
<span class="brand-mark" aria-hidden="true"><?= $e(mb_strtoupper(mb_substr(trim((string) ($siteName ?? 'H')) ?: 'H', 0, 1))) ?></span>
<?php endif; ?>
<span><?= $e($siteName ?? 'HiderBlog') ?></span>
</a>
<form method="get" action="/<?= $e($lang ?? 'tr') ?>/ara" class="search-form" role="search">
<label for="site-search" class="visually-hidden"><?= $e($t('search', [], ($lang ?? 'tr') === 'en' ? 'Search' : 'Ara')) ?></label>
<svg class="search-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="6.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="m20 20-4.2-4.2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
<input id="site-search" type="search" name="q" minlength="2" maxlength="100" placeholder="<?= $e($t('search_placeholder', [], ($lang ?? 'tr') === 'en' ? 'Search articles…' : 'Yazılarda ara…')) ?>">
</form>
<div class="header-tools">
<?php if (count($locales ?? []) > 1): ?>
<span class="lang-switch">
<?php foreach (($locales ?? ['tr', 'en']) as $loc):
    $href = $switchMap[$loc] ?? ('/' . $loc);
?>
<a href="<?= $e($href) ?>" class="lang-pill<?= ($lang ?? 'tr') === $loc ? ' active' : '' ?>" hreflang="<?= $e($loc) ?>"<?= ($lang ?? 'tr') === $loc ? ' aria-current="true"' : '' ?>><?= $e(strtoupper($loc)) ?></a>
<?php endforeach; ?>
</span>
<?php endif; ?>
<button type="button" class="theme-toggle" data-theme-toggle aria-pressed="false" aria-label="<?= $e($t('dark_mode', [], ($lang ?? 'tr') === 'en' ? 'Dark mode' : 'Koyu tema')) ?>" title="<?= $e($t('light_dark', [], ($lang ?? 'tr') === 'en' ? 'Light / dark' : 'Açık / koyu')) ?>" hidden>
<svg class="icon-moon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M20.5 14.2A8.5 8.5 0 0 1 9.8 3.5a8.5 8.5 0 1 0 10.7 10.7Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
<svg class="icon-sun" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="4.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 2.5v2.2M12 19.3v2.2M2.5 12h2.2M19.3 12h2.2M5.3 5.3l1.6 1.6M17.1 17.1l1.6 1.6M5.3 18.7l1.6-1.6M17.1 6.9l1.6-1.6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
</button>
<label for="nav-toggle" class="nav-toggle-label"><?= $e($t('menu', [], ($lang ?? 'tr') === 'en' ? 'Menu' : 'Menü')) ?></label>
</div>
</div>
<nav class="site-nav" id="site-nav" aria-label="<?= $e($t('main_menu', [], ($lang ?? 'tr') === 'en' ? 'Main menu' : 'Ana menü')) ?>">
<div class="wrap site-nav-inner">
<?php if (!in_array('/' . ($lang ?? 'tr'), array_map(static fn(array $l): string => (string) $l['href'], $navLinks), true)): ?>
<a href="/<?= $e($lang ?? 'tr') ?>"<?= ($activeNavPath ?? '') === '/' . ($lang ?? 'tr') ? ' aria-current="page"' : '' ?>><?= $e(($lang ?? 'tr') === 'en' ? 'Home' : 'Ana sayfa') ?></a>
<?php endif; ?>
<?php foreach ($navLinks as $link): ?>
<a href="<?= $e((string) $link['href']) ?>"<?= ($activeNavPath ?? '') === (string) $link['href'] ? ' aria-current="page"' : '' ?>><?= $e((string) $link['label']) ?></a>
<?php endforeach; ?>
</div>
</nav>
</header>
