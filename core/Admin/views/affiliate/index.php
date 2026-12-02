<?php

declare(strict_types=1);

/**
 * Admin view (AffiliateAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var bool $isEditing
 * @var mixed $csrf
 * @var mixed $formAction
 * @var mixed $formTitle
 * @var array{checked?: int, total?: int}|null $healthProgress
 * @var array{finished_at: string, checked: int, healthy: int, total: int, blocked: bool, broken: list<array<string, mixed>>}|null $healthReport
 * @var bool $healthRunning
 * @var mixed $listing
 * @var array<int, string> $pageLinks
 * @var mixed $prefix
 * @var mixed $search
 * @var mixed $settings
 * @var mixed $settingsCard
 * @var mixed $slugVal
 * @var mixed $sort
 * @var mixed $stats
 * @var mixed $submitLabel
 * @var list<array<string, mixed>> $linkRows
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
<?php if ($isEditing): ?><a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">Yeni Ekle</a><?php endif ?>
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
<form method="post" action="<?= $e($baseUrl . '/check-health') ?>">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm"><?= $healthRunning ? 'Taramaya Devam Et' : 'Kırık Hedefleri Tara' ?></button>
</form>
<form method="get" action="<?= $e($baseUrl) ?>" class="row-actions">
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
<?php if ($linkRows === []): ?>
<div class="empty-state">Henüz maskelenmiş affiliate link yok. Yukarıdaki formdan ilk <code>/go/</code> linkinizi oluşturabilirsiniz.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Maskelenmiş Link</th><th>Hedef URL</th><th>Tıklama</th><th>Oluşturulma</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($linkRows as $link): ?>
<tr><td data-label="Maskelenmiş Link"><a href="<?= $e($link['cloaked_path']) ?>" target="_blank" rel="sponsored nofollow noopener"><code><?= $e($link['cloaked_path']) ?></code></a><div class="sub-path"><button type="button" class="btn btn-ghost btn-sm" data-copy-text="<?= $e($link['full_url']) ?>" style="margin-top:.3rem;padding:.15rem .5rem;font-size:.75rem">URL Kopyala</button></div></td><td data-label="Hedef URL" title="<?= $e($link['target_url']) ?>"><strong><?= $e($link['target_host']) ?></strong><div class="sub-path"><?= $e($link['short_target']) ?></div></td><td data-label="Tıklama"><span class="badge <?= $link['clicks'] > 0 ? 'badge-ok' : 'badge-neutral' ?>"><?= (int) $link['clicks'] ?></span></td><td data-label="Oluşturulma"><span class="sub-path"><?= $e($link['created']) ?></span></td><td data-label="İşlemler"><div class="row-actions"><a href="<?= $e($baseUrl . '?edit=' . $link['id']) ?>" class="btn btn-ghost btn-sm">Düzenle</a><form method="post" action="<?= $e($baseUrl . '/' . $link['id'] . '/reset') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">Sıfırla</button></form><form method="post" action="<?= $e($baseUrl . '/' . $link['id'] . '/delete') ?>" data-confirm="Bu affiliate bağlantısını silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
<?php if ($pageLinks !== []): ?>
<nav class="chip-row" aria-label="Sayfalama"><?php foreach ($pageLinks as $p => $href): ?><a href="<?= $e($href) ?>" class="<?= $p === $listing['current_page'] ? 'btn btn-primary btn-sm' : 'btn btn-ghost btn-sm' ?>"><?= (int) $p ?></a><?php endforeach ?></nav>
<?php endif ?>
</section>
<script<?= $view->nonceAttr() ?>>
document.addEventListener('DOMContentLoaded', () => {
    const slugInput = document.getElementById('aff-slug');
    const previewEl = document.getElementById('aff-slug-preview');
    if (slugInput && previewEl) {
        const prefix = previewEl.dataset.prefix || 'go';
        const sync = () => {
            const val = slugInput.value.trim().toLowerCase().replace(/\s+/g, '-') || 'urun-adi';
            previewEl.textContent = '/' + prefix + '/' + val;
        };
        slugInput.addEventListener('input', sync);
        sync();
    }

    document.querySelectorAll('[data-copy-text]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const text = btn.getAttribute('data-copy-text') || '';
            if (!text) return;
            try {
                await navigator.clipboard.writeText(text);
                const prev = btn.textContent;
                btn.textContent = 'Kopyalandı!';
                setTimeout(() => { btn.textContent = prev; }, 1400);
            } catch (err) {
                window.prompt('Linki kopyalayın:', text);
            }
        });
    });
});
</script>
