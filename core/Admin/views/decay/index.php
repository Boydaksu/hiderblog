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
 * @var mixed $tableHtml
 * @var mixed $urgentCount
 */
?>
<?= $analyticsNotice ?? '' ?>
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
<?= $tableHtml ?>
</section>

<?= $settingsCard ?>
