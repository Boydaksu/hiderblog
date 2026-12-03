<?php

declare(strict_types=1);

/**
 * Theme 404 Not Found template.
 *
 * @var string $lang
 * @var string $requestPath
 * @var list<array<string, mixed>> $recentPosts
 * @var callable $e
 * @var callable $t
 */
$en = ($lang ?? 'tr') === 'en';
?>
<div class="wrap">
<section class="hero error-404">
<h1><?= $e($t('not_found_title', [], $en ? 'Page Not Found (404)' : 'Sayfa Bulunamadı (404)')) ?></h1>
<p><?= $e($t('not_found_body', [], $en ? 'The page you are looking for could not be found.' : 'Aradığınız sayfa taşınmış veya silinmiş olabilir.')) ?></p>
<?php if (($requestPath ?? '') !== ''): ?>
<p class="meta-row"><code><?= $e($requestPath) ?></code></p>
<?php endif; ?>

<form method="get" action="/<?= $e($lang ?? 'tr') ?>/ara" class="search-form search-form-large" role="search">
<label for="notfound-search" class="visually-hidden"><?= $e($t('search_site', [], $en ? 'Search the site' : 'Sitede ara')) ?></label>
<input id="notfound-search" type="search" name="q" minlength="2" maxlength="100" placeholder="<?= $e($t('search_posts', [], $en ? 'Search posts…' : 'Yazılarda ara…')) ?>" required>
<button type="submit"><?= $e($t('search', [], $en ? 'Search' : 'Ara')) ?></button>
</form>

<p class="back-home"><a href="/<?= $e($lang ?? 'tr') ?>">&larr; <?= $e($t('back_home', [], $en ? 'Back to Home' : 'Ana Sayfaya Dön')) ?></a></p>
</section>

<?php if (($recentPosts ?? []) !== []): ?>
<section class="related stack">
<h2><?= $e($t('not_found_recent', [], $en ? 'Recent Articles' : 'Son Yazılar')) ?></h2>
<ul class="post-list">
<?php foreach ($recentPosts as $item): ?>
<li class="post-item post-item--row">
<div class="post-body">
<h3 class="post-title"><a href="/<?= $e((string) $item['lang']) ?>/<?= $e((string) $item['slug']) ?>"><?= $e((string) $item['title']) ?></a></h3>
<?php if (!empty($item['excerpt'])): ?>
<p><?= $e((string) $item['excerpt']) ?></p>
<?php endif; ?>
</div>
</li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>
</div>
