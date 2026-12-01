<?php

declare(strict_types=1);

/**
 * Admin view (DecayAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $settings
 */
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Radar Eşik Ayarları</h2>
<span class="badge badge-neutral">Analitik + Güncelleme Yaşı</span>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="grid-2">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="dec-stale">Bayatlama Eşiği (Ay — Varsayılan: 6)</label>
<input id="dec-stale" name="decay_stale_months" type="number" min="1" max="36" value="<?= $settings['decay_stale_months'] ?>">
</div>
<div class="field">
<label for="dec-crit">Kritik Yaş Eşiği (Ay — Varsayılan: 12)</label>
<input id="dec-crit" name="decay_critical_months" type="number" min="2" max="48" value="<?= $settings['decay_critical_months'] ?>">
</div>
<div class="field">
<label for="dec-win">Trafik Karşılaştırma Penceresi (Gün)</label>
<input id="dec-win" name="decay_traffic_window_days" type="number" min="7" max="180" value="<?= $settings['decay_traffic_window_days'] ?>">
</div>
<div class="field">
<label for="dec-drop">Trafik Düşüş Alarm Eşiği (%)</label>
<input id="dec-drop" name="decay_drop_threshold_percent" type="number" min="5" max="90" value="<?= $settings['decay_drop_threshold_percent'] ?>">
</div>
<div style="grid-column:1/-1">
<button type="submit" class="btn btn-primary">Radar Eşiklerini Kaydet</button>
</div>
</form>
</section>
