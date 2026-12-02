<?php

declare(strict_types=1);

/**
 * Admin view (EngagementAdminController::analyticsIndex). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var int $maxViews
 * @var list<array{stat_date: string, views: int, unique_visitors: int}> $series
 * @var mixed $days
 * @var mixed $summary
 * @var list<array<string, mixed>> $topPages
 */
?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Toplam Görüntülenme (<?= $days ?>g)</span>
<span class="stat-value"><?= $summary['total_views'] ?></span>
<span class="stat-sub">KVKK/GDPR çerezsiz ölçüm</span>
</div>
<div class="stat-card">
<span class="stat-label">Tekil Ziyaretçi (<?= $days ?>g)</span>
<span class="stat-value"><?= $summary['unique_visitors'] ?></span>
<span class="stat-sub">Günlük döngülü anonim hash</span>
</div>
<div class="stat-card">
<span class="stat-label">Ortalama Okuma Süresi</span>
<span class="stat-value"><?= $summary['avg_read_seconds'] ?> sn</span>
<span class="stat-sub">Aktif sekme süresi</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Son 14 Günlük Görüntülenme Trendi (Sıfır JS Grafik)</h2>
<span class="badge badge-ok">0 Çerez &bull; 0 Harici İzleyici</span>
</div>
<div class="chart-bars" role="img" aria-label="Günlük görüntülenme grafiği"><?php foreach ($series as $point): ?><div class="chart-col" title="<?= $e($point['stat_date']) ?>: <?= (int) $point['views'] ?> görüntülenme, <?= (int) $point['unique_visitors'] ?> tekil"><div class="chart-track"><div class="chart-fill" style="height:<?= (int) round(($point['views'] / $maxViews) * 100) ?>%"></div></div><span class="chart-label"><?= $e(substr($point['stat_date'], 5)) ?></span></div><?php endforeach ?></div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">En Çok Okunan İçerikler</h2>
</div>
<?php if ($topPages === []): ?>
<div class="empty-state">Seçilen dönemde henüz okuma verisi yok.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Sayfa / Yazı</th><th>Görüntülenme</th><th>Tekil</th><th>Ort. Okuma</th></tr></thead><tbody>
<?php foreach ($topPages as $p): ?>
<tr><td data-label="Sayfa / Yazı"><strong><?php if ($p['post_title'] !== null): ?><?= $e($p['post_title']) ?><?php else: ?><code><?= $e($p['path']) ?></code><?php endif ?></strong><div class="sub-path"><?= $e($p['path']) ?></div></td><td data-label="Görüntülenme"><strong><?= (int) $p['views'] ?></strong></td><td data-label="Tekil"><?= (int) $p['unique_visitors'] ?></td><td data-label="Ort. Okuma"><?= (int) $p['avg_read_seconds'] ?> sn</td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>
