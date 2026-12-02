<?php

declare(strict_types=1);

/**
 * Admin view (AffiliateAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $cancelBtn
 * @var mixed $csrf
 * @var mixed $formAction
 * @var mixed $formTitle
 * @var array{checked?: int, total?: int}|null $healthProgress
 * @var array{finished_at: string, checked: int, healthy: int, total: int, blocked: bool, broken: list<array<string, mixed>>}|null $healthReport
 * @var bool $healthRunning
 * @var mixed $inlineScript
 * @var mixed $listing
 * @var mixed $paginationHtml
 * @var mixed $prefix
 * @var mixed $search
 * @var mixed $settings
 * @var mixed $settingsCard
 * @var mixed $slugVal
 * @var mixed $sort
 * @var mixed $stats
 * @var mixed $submitLabel
 * @var mixed $tableHtml
 * @var mixed $targetVal
 * @var mixed $topLinkText
 */
?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Toplam Affiliate Link</span>
<span class="stat-value"><?= $stats['total_links'] ?></span>
<span class="stat-sub">Önek: /<?= $e($prefix) ?>/</span>
</div>
<div class="stat-card">
<span class="stat-label">Toplam Tıklama</span>
<span class="stat-value"><?= $stats['total_clicks'] ?></span>
<span class="stat-sub"><?= $e($settings['affiliate_ignore_bots'] ? 'Bot korumalı gerçek tıklamalar' : 'Tüm istekler') ?></span>
</div>
<div class="stat-card">
<span class="stat-label">En Çok Tıklanan</span>
<span class="stat-value" style="font-size:1.05rem"><?= $e($topLinkText) ?></span>
<span class="stat-sub">En yüksek dönüşüm</span>
</div>
<div class="stat-card">
<span class="stat-label">Yönlendirme &amp; SEO</span>
<span class="stat-value"><?= $settings['affiliate_redirect_code'] ?></span>
<span class="stat-sub">sponsored + nofollow + noindex</span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title"><?= $e($formTitle) ?></h2>
<?= $cancelBtn ?>
</div>
<form method="post" action="<?= $e($formAction) ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="aff-slug">Kısa Yol (Slug) &mdash; Önizleme: <code id="aff-slug-preview" data-prefix="<?= $e($prefix) ?>">/<?= $e($prefix) ?>/<?= $e($slugVal !== '' ? $slugVal : 'urun-adi') ?></code></label>
<input id="aff-slug" name="slug" type="text" maxlength="120" value="<?= $e($slugVal) ?>" placeholder="hosting-kampanya" required>
</div>
<div class="field">
<label for="aff-target">Hedef Affiliate URL (<code>https://...</code>)</label>
<input id="aff-target" name="target_url" type="url" maxlength="2000" value="<?= $e($targetVal) ?>" placeholder="https://partner.example.com/?ref=hiderblog" required>
</div>
<button type="submit" class="btn btn-primary"><?= $e($submitLabel) ?></button>
</form>
</article>

<?= $settingsCard ?>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Affiliate Linkleri (<?= $listing['total'] ?>)</h2>
<div class="row-actions" style="flex-wrap:wrap">
<a href="<?= $e($baseUrl . '/export') ?>" class="btn btn-ghost btn-sm">CSV İndir</a>
<form method="post" action="<?= $e($baseUrl . '/check-health') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm"><?= $healthRunning ? 'Taramaya Devam Et' : 'Kırık Hedefleri Tara' ?></button>
</form>
<form method="get" action="<?= $e($baseUrl) ?>" class="row-actions" style="margin:0">
<input type="search" name="q" value="<?= $e($search) ?>" placeholder="Slug veya hedef URL ara..." style="width:210px;padding:.35rem .6rem;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--fg)">
<select name="sort" aria-label="Sıralama" style="padding:.35rem .6rem;border-radius:8px;border:1px solid var(--border);background:var(--surface);color:var(--fg)">
<option value="clicks"<?= $e($sort === 'clicks' ? ' selected' : '') ?>>En Çok Tıklanan</option>
<option value="newest"<?= $e($sort === 'newest' ? ' selected' : '') ?>>En Yeni</option>
<option value="slug"<?= $e($sort === 'slug' ? ' selected' : '') ?>>Alfabetik (Slug)</option>
</select>
<button type="submit" class="btn btn-ghost btn-sm">Filtrele</button>
</form>
</div>
</div>
<?php if ($healthRunning): ?>
<p class="alert alert-warn">Kırık hedef taraması sürüyor: <?= (int) ($healthProgress['checked'] ?? 0) ?> / <?= (int) ($healthProgress['total'] ?? 0) ?> link kontrol edildi. Cron kuruluysa kendiliğinden tamamlanır.</p>
<?php elseif ($healthReport !== null): ?>
<div class="help">
<p>Son tarama <?= $view->template('partials/date', ['value' => $healthReport['finished_at']]) ?>: <?= $healthReport['checked'] ?> link, <?= count($healthReport['broken']) ?> kırık.</p>
<?php if ($healthReport['broken'] !== []): ?>
<ul>
<?php foreach (array_slice($healthReport['broken'], 0, 20) as $b): ?>
<li><code><?= $e((string) ($b['slug'] ?? '')) ?></code> — <?= $e((string) ($b['error'] ?? '')) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
</div>
<?php endif; ?>
<?= $tableHtml ?>
<?= $paginationHtml ?>
</section>
<?= $inlineScript ?>
