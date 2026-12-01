<?php

declare(strict_types=1);

/**
 * Admin view (EngagementAdminController::analyticsIndex). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $barsHtml
 * @var mixed $days
 * @var mixed $summary
 * @var mixed $topHtml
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
<?= $barsHtml ?>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">En Çok Okunan İçerikler</h2>
</div>
<?= $topHtml ?>
</section>
