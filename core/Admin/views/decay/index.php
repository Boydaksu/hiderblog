<?php

declare(strict_types=1);

/**
 * Admin view (DecayAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $report
 * @var mixed $settings
 * @var mixed $settingsCard
 * @var mixed $summary
 * @var string $adminBase
 * @var bool $analyticsEnabled
 * @var list<object> $items
 * @var int $windowDays
 * @var mixed $urgentCount
 */
?>
<?php if (!$analyticsEnabled): ?><div class="alert alert-warn" role="status"><span><strong>Bilgi:</strong> Çerezsiz Analitik modülü kapalı olduğu için trafik düşüşü sinyalleri hesaplanamıyor; tarama yalnızca içerik yaşına göre çalışır.</span></div><?php endif ?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Tazelik Riski Taşıyan</span>
<span class="stat-value"><?= $summary['total_flagged'] ?></span>
<span class="stat-sub"><?= $summary['scanned_posts'] ?> yayındaki yazı tarandı</span>
</div>
<div class="stat-card">
<span class="stat-label">Kritik / Yüksek Öncelik</span>
<span class="stat-value"><?= $urgentCount ?></span>
<span class="stat-sub"><?= $summary['critical_count'] ?> kritik &bull; <?= $summary['high_count'] ?> yüksek</span>
</div>
<div class="stat-card">
<span class="stat-label">Trafiği Düşen Yazılar</span>
<span class="stat-value"><?= $summary['traffic_drop_count'] ?></span>
<span class="stat-sub">Son <?= $settings['decay_traffic_window_days'] ?>g vs önceki <?= $settings['decay_traffic_window_days'] ?>g</span>
</div>
<div class="stat-card">
<span class="stat-label">6–12+ Ay Güncellenmeyen</span>
<span class="stat-value"><?= $summary['stale_6m_count'] ?> / <?= $summary['stale_12m_count'] ?></span>
<span class="stat-sub"><?= $settings['decay_stale_months'] ?>+ ay / <?= $settings['decay_critical_months'] ?>+ ay</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">İçerik Tazeliği (Content Decay) Raporu (<?= $e((string) count($report['items'])) ?>)</h2>
<div class="chip-row">
<a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">Tümü</a>
<a href="<?= $e($baseUrl . '?severity=critical') ?>" class="btn btn-ghost btn-sm">Kritik</a>
<a href="<?= $e($baseUrl . '?severity=high') ?>" class="btn btn-ghost btn-sm">Yüksek</a>
<a href="<?= $e($baseUrl . '?drop=1') ?>" class="btn btn-ghost btn-sm">Trafiği Düşenler</a>
<a href="<?= $e($baseUrl . '?min_months=' . $settings['decay_stale_months']) ?>" class="btn btn-ghost btn-sm"><?= $settings['decay_stale_months'] ?>+ Ay</a>
<a href="<?= $e($baseUrl . '?min_months=' . $settings['decay_critical_months']) ?>" class="btn btn-ghost btn-sm"><?= $settings['decay_critical_months'] ?>+ Ay</a>
</div>
</div>
<?php if ($items === []): ?>
<div class="empty-state">Harika! Seçilen kriterlerde tazelik kaybı veya trafik düşüşü gösteren yazı bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Yazı &amp; Tespit Nedenleri</th><th>Son Güncelleme</th><th>Trafik Trendi</th><th>Risk Skoru</th><th>İşlemler</th></tr></thead><tbody>
<?php foreach ($items as $item):
    $editUrl = $adminBase . '/posts/' . $item->postId . '/edit';
    $trendBadge = $item->isTrafficDropping ? 'badge-err' : ($item->trafficDeltaPercent !== null && $item->trafficDeltaPercent > 0 ? 'badge-ok' : 'badge-neutral');
    ?>
<tr><td data-label="Yazı &amp; Tespit Nedenleri"><a href="<?= $e($editUrl) ?>"><strong><?= $e($item->title) ?></strong></a><div class="sub-path"><code><?= $e($item->publicPath) ?></code> &bull; <?= $e($item->authorName) ?></div><ul style="margin:.3rem 0 0;padding-left:1.1rem;font-size:.82rem;color:var(--fg-muted)"><?php foreach ($item->reasons as $reason): ?><li><?= $e($reason) ?></li><?php endforeach ?></ul></td><td data-label="Son Güncelleme"><strong><?= $e($item->monthsSinceUpdate >= 1 ? $item->monthsSinceUpdate . ' ay (' . $item->daysSinceUpdate . ' gün)' : $item->daysSinceUpdate . ' gün') ?></strong><div class="sub-path"><?= $e(substr($item->updatedAt, 0, 10)) ?></div></td><td data-label="Trafik Trendi"><span class="badge <?= $trendBadge ?>"><?= $e($item->trafficTrendLabel) ?></span><div class="sub-path"><?= (int) $item->previousViews ?> &rarr; <?= (int) $item->recentViews ?> (<?= $windowDays ?>g)</div></td><td data-label="Risk Skoru"><span class="badge <?= $e($item->severity->badgeClass()) ?>"><?= (int) $item->decayScore ?> / 100</span><div class="sub-path"><?= $e($item->severity->label()) ?></div></td><td data-label="İşlemler"><div class="row-actions"><a href="<?= $e($editUrl) ?>" class="btn btn-primary btn-sm">Güncelle</a><form method="post" action="<?= $e($baseUrl . '/' . $item->postId . '/refresh') ?>"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">Güncel İşaretle</button></form></div></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>

<?= $settingsCard ?>
