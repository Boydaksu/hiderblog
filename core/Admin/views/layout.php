<?php

declare(strict_types=1);

/**
 * Admin shell: sidebar, top bar, banners and the command palette.
 *
 * @var callable(string): string $e
 * @var \Core\Auth\User $user
 * @var string $title
 * @var string $siteName
 * @var string $adminBase
 * @var string $csrfToken
 * @var list<array{id: string, label: string, icon: string, current: bool, items: list<array{label: string, href: string, section: string, active: bool, disabled: bool, badge: string}>}> $navGroups
 * @var string $currentGroup label of the group the open page belongs to ('' if none)
 * @var list<string> $scripts versioned script URLs
 * @var string $themeInitScript
 * @var string $panicBannerHtml
 * @var string $maintenanceBannerHtml
 * @var string $flashHtml
 * @var string $contentHtml
 */

use Core\App;
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf-token" content="<?= $e($csrfToken) ?>">
<meta name="admin-base" content="<?= $e($adminBase) ?>">
<title><?= $e($title) ?> &mdash; <?= $e($siteName) ?></title>
<?= $themeInitScript ?>
<link rel="stylesheet" href="<?= $e($view->asset('/assets/admin.css')) ?>">
<?php foreach ($scripts as $src): ?><script src="<?= $e($src) ?>" defer></script><?php endforeach ?>
</head>
<body>
<a class="skip-link" href="#admin-main">İçeriğe geç</a>
<div class="admin-shell">
<aside class="admin-sidebar" id="admin-sidebar" aria-label="Yönetim menüsü">
<a href="<?= $e($adminBase) ?>" class="rail-brand" title="<?= $e($siteName) ?> · Kontrol Paneli">
<span class="brand-mark">H</span>
<span class="rail-brand-name"><?= $e($siteName) ?></span>
</a>
<nav class="rail-nav" aria-label="Bölümler">
<?php foreach ($navGroups as $group): ?>
<div class="rail-group<?= $group['current'] ? ' is-current' : '' ?>" data-rail-group>
<button type="button" class="rail-btn" aria-expanded="false" aria-controls="rail-<?= $e($group['id']) ?>">
<?= $view->template('partials/icon', ['name' => $group['icon']]) ?>
<span class="rail-label"><?= $e($group['label']) ?></span>
</button>
<div class="rail-panel" id="rail-<?= $e($group['id']) ?>">
<div class="rail-panel-title"><?= $e($group['label']) ?></div>
<?php $lastSection = ''; ?>
<?php foreach ($group['items'] as $item): ?>
<?php if ($item['section'] !== '' && $item['section'] !== $lastSection): $lastSection = $item['section']; ?>
<div class="nav-section"><?= $e($item['section']) ?></div>
<?php endif ?>
<a href="<?= $e($item['href']) ?>" class="nav-item<?= $item['active'] ? ' active' : '' ?><?= $item['disabled'] ? ' disabled' : '' ?>"<?= $item['active'] ? ' aria-current="page"' : '' ?>><span class="nav-label"><?= $e($item['label']) ?></span><?php if ($item['badge'] !== ''): ?><span class="badge badge-neutral"><?= $e($item['badge']) ?></span><?php endif ?></a>
<?php endforeach ?>
</div>
</div>
<?php endforeach ?>
</nav>
<div class="rail-foot" title="HiderBlog <?= $e(App::VERSION) ?> · PHP <?= $e(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) ?>">v<?= $e(App::VERSION) ?></div>
</aside>
<div class="sidebar-backdrop" id="sidebar-backdrop" aria-hidden="true"></div>

<div class="admin-main-wrap">
<header class="admin-topbar">
<div class="topbar-left">
<button type="button" id="mobile-menu-btn" class="btn btn-ghost btn-icon mobile-menu-btn" aria-label="Menüyü aç/kapat" aria-controls="admin-sidebar" aria-expanded="false"><?= $view->template('partials/icon', ['name' => 'menu']) ?></button>
<div class="topbar-heading">
<?php if ($currentGroup !== ''): ?><span class="topbar-kicker"><?= $e($currentGroup) ?></span><?php endif ?>
<h1 class="topbar-title"><?= $e($title) ?></h1>
</div>
</div>
<button type="button" class="cmdk-trigger" id="cmdk-trigger" aria-haspopup="dialog" aria-controls="cmdk-dialog" title="Ara, git, komut çalıştır (Ctrl+K)">
<?= $view->template('partials/icon', ['name' => 'search']) ?>
<span>Ara, git, komut çalıştır…</span>
<kbd class="cmdk-kbd" id="cmdk-shortcut-hint">Ctrl+K</kbd>
</button>
<div class="topbar-right">
<a href="/" target="_blank" rel="noopener" class="btn btn-ghost btn-icon topbar-optional" title="Siteyi yeni sekmede aç" aria-label="Siteyi gör"><?= $view->template('partials/icon', ['name' => 'external']) ?></a>
<button type="button" class="btn btn-ghost btn-sm" data-theme-toggle aria-pressed="true">Aydınlık</button>
<a href="<?= $e($adminBase . '/profile') ?>" class="user-pill topbar-compact" title="Profilim ve hesap güvenliği">
<span class="user-avatar" aria-hidden="true"><?= $e($user->initials()) ?></span>
<span class="user-meta">
<strong><?= $e($user->displayName) ?></strong>
<span class="user-role"><?= $e($user->role->label()) ?></span>
</span>
</a>
<form method="post" action="<?= $e($adminBase . '/logout') ?>">
<input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
<button type="submit" class="btn btn-ghost btn-icon btn-logout" title="Çıkış yap" aria-label="Çıkış yap"><?= $view->template('partials/icon', ['name' => 'logout']) ?></button>
</form>
</div>
</header>

<main class="admin-content" id="admin-main" tabindex="-1">
<?= $panicBannerHtml ?>
<?= $maintenanceBannerHtml ?>
<?= $flashHtml ?>
<?= $contentHtml ?>
</main>
</div>
</div>
<script src="<?= $e($view->asset('/assets/admin.js')) ?>" defer></script>
<dialog class="cmdk-dialog" id="cmdk-dialog" aria-labelledby="cmdk-title">
<div class="cmdk-head">
<span class="cmdk-icon" aria-hidden="true">&#8984;</span>
<input type="search" id="cmdk-input" class="cmdk-input" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="cmdk-list" placeholder="Komut çalıştır, yazı veya sayfa ara..." autocomplete="off" spellcheck="false" aria-label="Komut Paleti Arama">
<kbd class="cmdk-kbd">Esc</kbd>
</div>
<h2 id="cmdk-title" class="sr-only">Hızlı Komut Paleti</h2>
<div class="cmdk-list" id="cmdk-list" role="listbox" aria-label="Komut Sonuçları"></div>
<div class="cmdk-foot">
<span><kbd class="cmdk-kbd">&uarr;&darr;</kbd> Gezin</span>
<span><kbd class="cmdk-kbd">Enter</kbd> Çalıştır</span>
<span><kbd class="cmdk-kbd">Esc</kbd> Kapat</span>
</div>
</dialog>
<div class="cmdk-toast-region" id="cmdk-toast-region" aria-live="polite"></div>
</body>
</html>
