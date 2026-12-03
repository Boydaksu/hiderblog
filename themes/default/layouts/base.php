<?php

declare(strict_types=1);

/**
 * Base HTML5 layout for HiderBlog Default Theme (100/100 CWV, zero jQuery, zero external fonts).
 *
 * @var string $lang
 * @var string $siteName
 * @var string $headTags
 * @var string $content
 * @var string $analyticsBeacon
 * @var callable $e
 * @var callable $partial
 * @var callable $asset
 * @var callable $t
 * @var string $colorMode light|dark|auto (admin: Temalar → Görünüm)
 * @var array{color_mode?: string, logo_url?: string, favicon_url?: string, accent_color?: string, footer_text?: string, footer_links?: list<array{label: string, href: string}>} $appearance
 */
$mode = in_array($colorMode ?? 'light', ['light', 'dark', 'auto'], true) ? $colorMode : 'light';
$appCfg = is_array($appearance ?? null) ? $appearance : [];
$faviconUrl = trim((string) ($appCfg['favicon_url'] ?? ''));
$accentColor = trim((string) ($appCfg['accent_color'] ?? ''));
?>
<!DOCTYPE html>
<html lang="<?= $e($lang ?? 'tr') ?>" data-theme="<?= $e($mode) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="<?= $mode === 'auto' ? 'light dark' : $e($mode) ?>">
<?= $headTags ?? ('<title>' . $e($siteName ?? 'HiderBlog') . '</title>') ?>
<?php if ($faviconUrl !== ''): ?>
<link rel="icon" href="<?= $e($faviconUrl) ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?= $e($asset('style.css')) ?>">
<?php if ($accentColor !== '' && preg_match('/^#[0-9a-fA-F]{6}$/', $accentColor) === 1): ?>
<style>:root[data-theme="light"]{--accent:<?= $e($accentColor) ?>}@media (prefers-color-scheme:light){:root[data-theme="auto"]{--accent:<?= $e($accentColor) ?>}}</style>
<?php endif; ?>
<script data-theme-init><?= \Core\ThemeManager::THEME_INIT_SCRIPT ?></script>
<script src="<?= $e($asset('theme-mode.js')) ?>" defer></script>
<?= (string) \Core\Event::apply('theme.head', '', $lang ?? 'tr') ?>
</head>
<body>
<a class="skip-link" href="#main"><?= $e($t('skip_to_content', [], ($lang ?? 'tr') === 'en' ? 'Skip to content' : 'İçeriğe geç')) ?></a>
<?= $partial('partials/header.php') ?>
<main class="site-main" id="main">
<?= $content ?? '' ?>
</main>
<?= $partial('partials/footer.php') ?>
<?= $analyticsBeacon ?? '' ?>
<?= (string) \Core\Event::apply('theme.footer', '', $lang ?? 'tr') ?>
</body>
</html>
