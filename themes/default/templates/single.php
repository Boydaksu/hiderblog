<?php

declare(strict_types=1);

/**
 * @var array<string, mixed> $post
 * @var \Core\Content\RenderedContent $rendered
 * @var string $heroPicture
 * @var list<array<string, mixed>> $comments
 * @var string $commentFormHtml
 * @var bool $commentSubmitted
 * @var string $sidebarAdsHtml
 * @var string $lang
 * @var callable $e
 */
$tldr = trim((string) ($post['tldr_summary'] ?? ''));
/** @var list<array<string, mixed>> $taxonomies */
$taxonomies = is_array($post['taxonomies'] ?? null) ? $post['taxonomies'] : [];
/** @var array<string, array<string, mixed>> $translations */
$translations = is_array($post['translations'] ?? null) ? $post['translations'] : [];
$hasSidebar = trim((string) ($sidebarAdsHtml ?? '')) !== '';
?>
<?php
$en = ($lang ?? 'tr') === 'en';
$shareUrl = (string) ($canonicalUrl ?? '');
$shareText = (string) $post['title'];
$shareLinks = $shareUrl === '' ? [] : [
    'x' => ['X', 'https://x.com/intent/post?url=' . rawurlencode($shareUrl) . '&text=' . rawurlencode($shareText)],
    'linkedin' => ['LinkedIn', 'https://www.linkedin.com/sharing/share-offsite/?url=' . rawurlencode($shareUrl)],
    'whatsapp' => ['WhatsApp', 'https://wa.me/?text=' . rawurlencode($shareText . ' ' . $shareUrl)],
    'mail' => [$en ? 'E-mail' : 'E-posta', 'mailto:?subject=' . rawurlencode($shareText) . '&body=' . rawurlencode($shareUrl)],
];
$shareIcons = [
    'x' => '<path d="M4 4l16 16M20 4 4 20" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/>',
    'linkedin' => '<rect x="3.5" y="3.5" width="17" height="17" rx="3" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="M8 10.5V16M8 7.8v.1M11.5 16v-5.5M11.5 13c0-1.6 1-2.6 2.3-2.6S16 11.3 16 13v3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" fill="none"/>',
    'whatsapp' => '<path d="M20 12a8 8 0 0 1-11.8 7L4 20l1.1-4A8 8 0 1 1 20 12z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M9 9.5c.3 2.2 2.3 4.4 5 5l1-1.2-1.6-.8-.7.7c-.9-.4-1.7-1.2-2.1-2.1l.7-.7-.8-1.6z" fill="currentColor"/>',
    'mail' => '<rect x="3.5" y="5.5" width="17" height="13" rx="2" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="m4 7 8 6 8-6" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>',
];
?>
<div class="reading-progress" data-reading-progress aria-hidden="true"></div>
<article class="article">
<nav class="breadcrumb" aria-label="<?= $en ? 'Breadcrumb' : 'Gezinme' ?>">
<a href="/<?= $e($lang ?? 'tr') ?>"><?= ($lang ?? 'tr') === 'en' ? 'Home' : 'Ana Sayfa' ?></a>
<?php foreach ($taxonomies as $crumb): ?>
<?php if (($crumb['type'] ?? '') === 'category'): ?>
<span aria-hidden="true">/</span>
<a href="/<?= $e((string) $crumb['lang']) ?>/category/<?= $e((string) $crumb['slug']) ?>"><?= $e((string) $crumb['name']) ?></a>
<?php break; endif; ?>
<?php endforeach; ?>
</nav>

<header class="article-header">
<h1><?= $e((string) $post['title']) ?></h1>
<?php $authorInitial = mb_strtoupper(mb_substr(trim((string) ($post['author_name'] ?? '')) ?: 'E', 0, 1)); ?>
<div class="meta-row article-meta">
<span class="meta-avatar" aria-hidden="true"><?= $e($authorInitial) ?></span>
<?php if (($authorUrl ?? '') !== ''): ?>
<a href="<?= $e((string) $authorUrl) ?>" rel="author"><?= $e((string) ($post['author_name'] ?? 'Editör')) ?></a>
<?php else: ?>
<span><?= $e((string) ($post['author_name'] ?? 'Editör')) ?></span>
<?php endif; ?>
<?php if (!empty($post['published_at'])): ?>
<span class="meta-sep">·</span>
<?= $partial('partials/date.php', ['date' => (string) $post['published_at']]) ?>
<?php endif; ?>
<span class="meta-sep">·</span>
<span>~<?= (int) $rendered->readingTimeMinutes ?> <?= ($lang ?? 'tr') === 'en' ? 'min read' : 'dk okuma' ?></span>
<?php if (count($translations) > 1): ?>
<span class="meta-sep">·</span>
<?php foreach ($translations as $tLang => $tRow): ?>
<?php if ((string) $tLang !== (string) $post['lang'] && ($tRow['status'] ?? '') === 'published'): ?>
<a href="/<?= $e((string) $tLang) ?>/<?= $e((string) $tRow['slug']) ?>" class="lang-pill" hreflang="<?= $e((string) $tLang) ?>" lang="<?= $e((string) $tLang) ?>"><?= $e(strtoupper((string) $tLang)) ?></a>
<?php endif; ?>
<?php endforeach; ?>
<?php endif; ?>
</div>
<?php if ($shareLinks !== []): ?>
<p class="share-inline"><span><?= $en ? 'Share' : 'Paylaş' ?></span>
<?php foreach ($shareLinks as $key => [$label, $href]): ?>
<?php $shareLabel = $key === 'mail' ? ($en ? 'Share via email' : 'E-posta ile paylaş') : ($en ? 'Share on ' . $label : $label . ' üzerinde paylaş'); ?>
<a href="<?= $e($href) ?>"<?= $key === 'mail' ? '' : ' rel="noopener noreferrer nofollow" target="_blank"' ?> title="<?= $e($shareLabel) ?>" aria-label="<?= $e($shareLabel) ?>"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><?= $shareIcons[$key] ?></svg></a>
<?php endforeach; ?>
</p>
<?php endif; ?>
</header>

<?php if ($heroPicture !== ''): ?>
<div class="article-hero-media"><?= $heroPicture ?></div>
<?php endif; ?>

<?php $showRail = ($post['type'] ?? 'post') !== 'page' || trim((string) $rendered->tocHtml) !== '' || $hasSidebar; ?>
<div class="article-layout">
<?php if ($showRail): ?>
<aside class="article-rail" aria-label="<?= $en ? 'In this article' : 'Bu yazıda' ?>">
<?= $rendered->tocHtml ?>
<?php if (($post['type'] ?? 'post') === 'post'): ?>
<div class="rail-progress" aria-hidden="true">
<span class="rail-progress-label"><?= $en ? 'Read' : 'Okundu' ?> <b data-rail-progress-value>0%</b></span>
<span class="rail-progress-track"><span class="rail-progress-bar" data-rail-progress></span></span>
</div>
<?php endif; ?>
<?php if ($hasSidebar): ?><div class="rail-ads"><?= $sidebarAdsHtml ?></div><?php endif; ?>
</aside>
<?php endif; ?>
<div class="article-body">

<?php if (!empty($paywallUnlocked)): ?>
<div class="hb-paywall-unlocked-banner" role="status"><?= ($lang ?? 'tr') === 'en' ? 'Content unlocked! Enjoy the full article.' : 'İçerik kilidi açıldı! Yazının tamamını okuyabilirsiniz.' ?></div>
<?php endif; ?>

<?php if ($tldr !== ''): ?>
<aside class="tldr-box"><strong class="tldr-label"><?= $en ? 'In short' : 'Kısa cevap' ?></strong><?= $e($tldr) ?></aside>
<?php endif; ?>

<?php if (is_array($seriesNav ?? null) && !empty($seriesNav['top_html'])): ?>
<?= (string) $seriesNav['top_html'] ?>
<?php endif; ?>

<div class="prose">
<?= $rendered->html ?>
</div>

<?php if ($taxonomies !== []): ?>
<div class="tag-row">
<?php foreach ($taxonomies as $tax): ?>
<?php $seg = ($tax['type'] ?? 'category') === 'tag' ? 'tag' : 'category'; ?>
<a href="/<?= $e((string) $tax['lang']) ?>/<?= $seg ?>/<?= $e((string) $tax['slug']) ?>" class="tag-chip">#<?= $e((string) $tax['name']) ?></a>
<?php endforeach; ?>
</div>
<?php endif; ?>

<?= $reactionsHtml ?? '' ?>

<?php $authorBio = trim((string) ($post['author_bio'] ?? '')); ?>
<?php if (($post['type'] ?? 'post') === 'post' && ($authorBio !== '' || ($authorUrl ?? '') !== '')): ?>
<aside class="author-box" aria-label="<?= ($lang ?? 'tr') === 'en' ? 'About the author' : 'Yazar hakkında' ?>">
<?php $avatar = (string) ($post['author_avatar'] ?? ''); ?>
<?php if (preg_match('#^(https?://|/)#i', $avatar) === 1): ?><img src="<?= $e($avatar) ?>" alt="" width="56" height="56" loading="lazy"><?php else: ?><span class="author-initial" aria-hidden="true"><?= $e($authorInitial) ?></span><?php endif; ?>
<div>
<?php if (($authorUrl ?? '') !== ''): ?>
<a class="author-name" href="<?= $e((string) $authorUrl) ?>" rel="author"><?= $e((string) ($post['author_name'] ?? '')) ?></a>
<?php else: ?>
<span class="author-name"><?= $e((string) ($post['author_name'] ?? '')) ?></span>
<?php endif; ?>
<?php if ($authorBio !== ''): ?><p><?= $e($authorBio) ?></p><?php endif; ?>
</div>
</aside>
<?php endif; ?>

<?php if (is_array($seriesNav ?? null) && !empty($seriesNav['bottom_html'])): ?>
<?= (string) $seriesNav['bottom_html'] ?>
<?php endif; ?>

<?php
$prevPost = is_array($adjacent['previous'] ?? null) ? $adjacent['previous'] : null;
$nextPost = is_array($adjacent['next'] ?? null) ? $adjacent['next'] : null;
?>
<?php if ($prevPost !== null || $nextPost !== null): ?>
<nav class="post-nav" aria-label="<?= ($lang ?? 'tr') === 'en' ? 'More posts' : 'Diğer yazılar' ?>">
<?php if ($prevPost !== null): ?>
<a class="post-nav-prev" href="/<?= $e((string) $prevPost['lang']) ?>/<?= $e((string) $prevPost['slug']) ?>" rel="prev"><span><?= ($lang ?? 'tr') === 'en' ? '← Previous' : '← Önceki' ?></span><?= $e((string) $prevPost['title']) ?></a>
<?php endif; ?>
<?php if ($nextPost !== null): ?>
<a class="post-nav-next" href="/<?= $e((string) $nextPost['lang']) ?>/<?= $e((string) $nextPost['slug']) ?>" rel="next"><span><?= ($lang ?? 'tr') === 'en' ? 'Next →' : 'Sonraki →' ?></span><?= $e((string) $nextPost['title']) ?></a>
<?php endif; ?>
</nav>
<?php endif; ?>

</div>
</div>

<?= $partial('partials/newsletter-box.php', ['lang' => $lang, 'newsletterFormHtml' => $newsletterFormHtml ?? '']) ?>

<?php if (($relatedPosts ?? []) !== []): ?>
<section class="related" aria-labelledby="related-title">
<h2 class="section-title" id="related-title"><?= ($lang ?? 'tr') === 'en' ? 'Read next' : 'Bunları da okuyun' ?></h2>
<ol class="post-grid post-grid--3">
<?php foreach ($relatedPosts as $rel): ?>
<?= $partial('partials/post-card.php', [
    'post' => $rel,
    'pictureHtml' => $relatedPictures[(int) $rel['id']] ?? '',
    'category' => $relatedCategories[(int) $rel['id']] ?? null,
    'variant' => 'tile',
    'headingLevel' => 3,
]) ?>
<?php endforeach; ?>
</ol>
</section>
<?php endif; ?>

<?php if (($post['type'] ?? 'post') === 'post' && ($comments !== [] || $commentFormHtml !== '')):
    $isEnComments = ($lang ?? 'tr') === 'en';
    $allowReply = !empty($commentsEnabled);
    $countComments = static function (array $list) use (&$countComments): int {
        $total = 0;
        foreach ($list as $node) {
            $total++;
            if (!empty($node['replies']) && is_array($node['replies'])) {
                $total += $countComments($node['replies']);
            }
        }
        return $total;
    };
    $renderComments = static function (array $list, int $depth = 0) use (&$renderComments, $e, $isEnComments, $allowReply): string {
        $out = '';
        foreach ($list as $c) {
            $cid = (int) ($c['id'] ?? 0);
            $rawDate = (string) ($c['created_at'] ?? '');
            $ts = $rawDate !== '' ? strtotime($rawDate . ' UTC') : false;
            $dateHtml = $ts !== false
                ? '<time datetime="' . $e(gmdate('c', $ts)) . '">' . $e(gmdate($isEnComments ? 'M j, Y H:i' : 'd.m.Y H:i', $ts)) . '</time>'
                : $e(substr($rawDate, 0, 16));
            $replyLink = ($allowReply && $depth < 2 && $cid > 0)
                ? ' &middot; <a href="?reply_to=' . $cid . '#comment-form" rel="nofollow">' . ($isEnComments ? 'Reply' : 'Yanıtla') . '</a>'
                : '';
            $out .= '<div class="comment-item" id="comment-' . $cid . '">'
                . '<div class="meta-row"><strong>' . $e((string) ($c['author_name'] ?? '')) . '</strong><span>' . $dateHtml . $replyLink . '</span></div>'
                . '<p style="margin:.45rem 0 0">' . nl2br($e((string) ($c['content'] ?? '')), false) . '</p>';
            if (!empty($c['replies']) && is_array($c['replies'])) {
                if ($depth < 2) {
                    $out .= '<div class="comment-replies">' . $renderComments($c['replies'], $depth + 1) . '</div>';
                } else {
                    $out .= $renderComments($c['replies'], $depth + 1);
                }
            }
            $out .= '</div>';
        }
        return $out;
    };
?>
<section class="comments-section" id="comments">
<h2><?= $isEnComments ? 'Comments' : 'Yorumlar' ?> (<?= $countComments($comments) ?>)</h2>
<?php if (!empty($commentSubmitted)): ?>
<div class="tldr-box"><?= $isEnComments ? 'Your comment has been received and awaits moderation.' : 'Yorumunuz alındı, yönetici onayından sonra yayınlanacaktır.' ?></div>
<?php endif; ?>

<?= $renderComments($comments) ?>

<?= $commentFormHtml ?>
</section>
<?php endif; ?>
</article>
