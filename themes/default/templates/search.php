<?php

declare(strict_types=1);

/**
 * @var string $query
 * @var array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int} $listing
 * @var array<int, string> $cardPictures
 * @var string $paginationBase
 * @var string $lang
 * @var callable $e
 * @var callable $partial
 */
$en = ($lang ?? 'tr') === 'en';
?>
<div class="wrap">
<section class="hero">
<h1><?= $en ? 'Search' : 'Arama' ?></h1>
<form method="get" action="/<?= $e($lang) ?>/ara" class="search-form search-form-large" role="search">
<label for="search-q" class="visually-hidden"><?= $en ? 'Search the site' : 'Sitede ara' ?></label>
<input id="search-q" type="search" name="q" value="<?= $e($query) ?>" minlength="2" maxlength="100" placeholder="<?= $en ? 'Search posts…' : 'Yazılarda ara…' ?>" required>
<button type="submit"><?= $en ? 'Search' : 'Ara' ?></button>
</form>
<?php if ($query !== '' && mb_strlen($query) >= 2): ?>
<p><?= $en
    ? sprintf('%d result(s) for “%s”', (int) $listing['total'], $e($query))
    : sprintf('“%s” için %d sonuç', $e($query), (int) $listing['total']) ?></p>
<?php endif; ?>
</section>

<?php if ($query !== '' && ($listing['items'] ?? []) === []): ?>
<p style="color:var(--muted)"><?= $en ? 'Nothing found. Try a shorter or different word.' : 'Sonuç bulunamadı. Daha kısa ya da farklı bir kelime deneyin.' ?></p>
<?php elseif (($listing['items'] ?? []) !== []): ?>
<section class="post-grid">
<?php foreach ($listing['items'] as $item): ?>
<?= $partial('partials/post-card.php', ['post' => $item, 'pictureHtml' => $cardPictures[(int) $item['id']] ?? '']) ?>
<?php endforeach; ?>
</section>
<?= $partial('partials/pagination.php', ['listing' => $listing, 'paginationBase' => $paginationBase]) ?>
<?php endif; ?>
</div>
