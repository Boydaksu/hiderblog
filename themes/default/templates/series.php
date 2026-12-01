<?php

declare(strict_types=1);

namespace Themes\DefaultTheme;

/**
 * Series / Guide Landing Archive Template (`v3.0 Faz 10.2`).
 *
 * @var array<string, mixed> $series
 * @var list<array<string, mixed>> $chapters
 * @var array<int, string> $cardPictures
 * @var string $sidebarAdsHtml
 * @var string $lang
 * @var callable $e
 * @var callable $partial
 */
$hasSidebar = trim((string) ($sidebarAdsHtml ?? '')) !== '';
$chapterCount = count($chapters ?? []);
?>
<div class="wrap">
<section class="hero">
<span class="series-kicker" style="display:inline-block;margin-bottom:.45rem"><?= ($lang ?? 'tr') === 'en' ? 'Guide Series' : 'Kılavuz Serisi' ?> &bull; <?= $chapterCount ?> <?= ($lang ?? 'tr') === 'en' ? 'Parts' : 'Bölüm' ?></span>
<h1><?= $e((string) $series['title']) ?></h1>
<?php if (!empty($series['description'])): ?>
<p><?= $e((string) $series['description']) ?></p>
<?php endif; ?>
</section>

<?php if ($hasSidebar): ?><div class="with-sidebar"><div class="archive-main"><?php endif; ?>
<?php if (($chapters ?? []) === []): ?>
<p style="color:var(--muted)"><?= ($lang ?? 'tr') === 'en' ? 'No published chapters in this series yet.' : 'Bu seride henüz yayınlanmış bölüm bulunmuyor.' ?></p>
<?php else: ?>
<ol class="series-archive-list">
<?php foreach ($chapters as $idx => $item): ?>
<?php
$postLang = (string) ($item['lang'] ?? ($lang ?? 'tr'));
$postUrl = '/' . $postLang . '/' . (string) $item['slug'];
$summary = trim((string) ($item['tldr_summary'] ?? ($item['excerpt'] ?? '')));
$picHtml = $cardPictures[(int) $item['id']] ?? '';
?>
<li class="series-chapter-card">
<div class="series-chapter-badge"><?= ($lang ?? 'tr') === 'en' ? 'Part' : 'Bölüm' ?> <?= $idx + 1 ?></div>
<?php if ($picHtml !== ''): ?>
<a href="<?= $e($postUrl) ?>" class="series-chapter-thumb"><?= $picHtml ?></a>
<?php endif; ?>
<div class="series-chapter-body">
<h2><a href="<?= $e($postUrl) ?>"><?= $e((string) $item['title']) ?></a></h2>
<?php if ($summary !== ''): ?>
<p><?= $e($summary) ?></p>
<?php endif; ?>
</div>
</li>
<?php endforeach; ?>
</ol>
<?php endif; ?>
<?php if ($hasSidebar): ?></div><div class="sidebar-col"><?= $sidebarAdsHtml ?></div></div><?php endif; ?>
</div>
