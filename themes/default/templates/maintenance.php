<?php

declare(strict_types=1);

/**
 * Standalone 503 Maintenance Mode template rendered with `layout: null`.
 *
 * @var string $lang
 * @var string $siteName
 * @var string $title
 * @var string $message
 * @var string $etaLabel
 * @var string $colorMode
 * @var callable $e
 * @var callable $t
 * @var callable $asset
 */
$mode = in_array($colorMode ?? 'light', ['light', 'dark', 'auto'], true) ? $colorMode : 'light';
?>
<!DOCTYPE html>
<html lang="<?= $e($lang ?? 'tr') ?>" data-theme="<?= $e($mode) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title><?= $e($title) ?> &mdash; <?= $e($siteName) ?></title>
<link rel="stylesheet" href="<?= $e($asset('style.css')) ?>">
</head>
<body class="maintenance-body">
<main class="maintenance-card">
<span class="kicker"><?= $e($t('maintenance_badge', [], '503 • BAKIM MODU')) ?></span>
<h1><?= $e($title) ?></h1>
<p><?= $e($message) ?></p>
<div class="meta-row" style="justify-content:center;border-top:1px solid var(--border);padding-top:1rem">
<span><?= $e($siteName) ?></span>
<span>&bull;</span>
<span><?= $e($etaLabel) ?></span>
</div>
</main>
</body>
</html>
