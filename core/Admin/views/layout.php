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
 * @var string $navHtml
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
<div class="admin-shell">
<aside class="admin-sidebar" id="admin-sidebar" aria-label="Yönetim Menüsü">
<div class="sidebar-brand">
<a href="<?= $e($adminBase) ?>" class="brand-link">
<span class="brand-mark">H</span>
<span><?= $e($siteName) ?></span>
</a>
</div>
<nav class="sidebar-nav"><?= $navHtml ?></nav>
<div class="sidebar-footer">
<span>v<?= $e(App::VERSION) ?></span>
<span>PHP <?= $e(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) ?></span>
</div>
</aside>
<div class="sidebar-backdrop" id="sidebar-backdrop" aria-hidden="true"></div>

<div class="admin-main-wrap">
<header class="admin-topbar">
<div class="topbar-left">
<button type="button" id="mobile-menu-btn" class="btn btn-ghost btn-icon mobile-menu-btn" aria-label="Menüyü aç/kapat" aria-controls="admin-sidebar" aria-expanded="false">&#9776;</button>
<h1 class="topbar-title"><?= $e($title) ?></h1>
</div>
<div class="topbar-right">
<button type="button" class="btn btn-ghost cmdk-trigger" id="cmdk-trigger" aria-haspopup="dialog" aria-controls="cmdk-dialog" title="Komut Paleti (Ctrl+K)">
<span>Hızlı Ara / Komutlar</span>
<kbd class="cmdk-kbd" id="cmdk-shortcut-hint">Ctrl+K</kbd>
</button>
<a href="/" target="_blank" rel="noopener" class="btn btn-ghost topbar-optional">Siteyi Gör</a>
<button type="button" class="btn btn-ghost btn-sm" data-theme-toggle aria-pressed="false">Karanlık</button>
<a href="<?= $e($adminBase . '/profile') ?>" class="user-pill topbar-compact" title="Profilim ve hesap güvenliği">
<span class="user-avatar" aria-hidden="true"><?= $e($user->initials()) ?></span>
<span class="user-meta">
<strong><?= $e($user->displayName) ?></strong>
<span class="user-role"><?= $e($user->role->label()) ?></span>
</span>
</a>
<form method="post" action="<?= $e($adminBase . '/logout') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrfToken) ?>">
<button type="submit" class="btn btn-danger-ghost">Çıkış</button>
</form>
</div>
</header>

<main class="admin-content">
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
<input type="search" id="cmdk-input" class="cmdk-input" placeholder="Komut çalıştır, yazı veya sayfa ara..." autocomplete="off" spellcheck="false" aria-label="Komut Paleti Arama">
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
