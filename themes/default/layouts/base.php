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
 * @var string $colorMode light|dark|auto (admin: Temalar → Görünüm)
 */
$mode = in_array($colorMode ?? 'light', ['light', 'dark', 'auto'], true) ? $colorMode : 'light';
?>
<!DOCTYPE html>
<html lang="<?= $e($lang ?? 'tr') ?>" data-theme="<?= $e($mode) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="color-scheme" content="<?= $mode === 'auto' ? 'light dark' : $e($mode) ?>">
<?= $headTags ?? ('<title>' . $e($siteName ?? 'HiderBlog') . '</title>') ?>
<link rel="stylesheet" href="<?= $e($asset('style.css')) ?>">
<script src="<?= $e($asset('theme-mode.js')) ?>"></script>
</head>
<body>
<a class="skip-link" href="#main"><?= ($lang ?? 'tr') === 'en' ? 'Skip to content' : 'İçeriğe geç' ?></a>
<?= $partial('partials/header.php') ?>
<main class="site-main" id="main">
<?= $content ?? '' ?>
</main>
<?= $partial('partials/footer.php') ?>
<?= $analyticsBeacon ?? '' ?>
</body>
</html>
