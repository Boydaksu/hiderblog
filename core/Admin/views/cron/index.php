<?php

declare(strict_types=1);

/**
 * Admin view (CronAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $cliCommand
 * @var mixed $csrf
 * @var mixed $healthBannerHtml
 * @var mixed $jobRows
 * @var mixed $lastTickText
 * @var mixed $pseudoBadge
 * @var mixed $pseudoChecked
 * @var mixed $status
 * @var mixed $webhookUrl
 */
?>
<?= $healthBannerHtml ?>
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Kayıtlı Cron Görevleri</span>
<span class="stat-value"><?= $e((string) count($status['jobs'])) ?></span>
<span class="stat-sub">flock() çakışma korumalı</span>
</div>
<div class="stat-card">
<span class="stat-label">Zamanlanmış Yazılar</span>
<span class="stat-value"><?= $status['scheduled_posts_pending'] ?></span>
<span class="stat-sub">Yayın saatini bekleyen</span>
</div>
<div class="stat-card">
<span class="stat-label">Son Tetiklenme</span>
<span class="stat-value" style="font-size:1rem"><?= $e($lastTickText) ?></span>
<span class="stat-sub">Kaynak: <?= $e($status['last_trigger']) ?></span>
</div>
<div class="stat-card">
<span class="stat-label">Pseudo-Cron Modu</span>
<span class="stat-value" style="font-size:1.1rem"><?= $e($status['pseudo_enabled'] ? 'Aktif' : 'Kapalı') ?></span>
<span class="stat-sub">Aralık: <?= $status['pseudo_interval'] ?> sn (0 ms gecikme)</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Zamanlanmış Görevler</h2>
<div class="row-actions">
<form method="post" action="<?= $e($baseUrl . '/run') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Zamanı Gelenleri Çalıştır</button>
</form>
<form method="post" action="<?= $e($baseUrl . '/run') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="force" value="1">
<button type="submit" class="btn btn-primary btn-sm">Tümünü Zorla Çalıştır</button>
</form>
</div>
</div>
<div class="table-wrap">
<table>
<thead><tr><th>Görev</th><th>Aralık</th><th>Son Durum</th><th>Sonuç Özeti</th><th>İşlem</th></tr></thead>
<tbody><?= $jobRows ?></tbody>
</table>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Hibrit Pseudo-Cron Ayarları</h2>
<?= $pseudoBadge ?>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<label class="checkbox-item">
<input type="checkbox" name="cron_pseudo_enabled" value="1"<?= $pseudoChecked ?>>
<span>Ziyaretçi yanıtı gönderildikten sonra (<code>onTerminate</code>) hafif Pseudo-Cron çalıştır</span>
</label>
<div class="field">
<label for="cron-interval">Pseudo-Cron Kontrol Aralığı (Saniye — Min 30)</label>
<input id="cron-interval" name="cron_pseudo_interval" type="number" min="30" max="3600" value="<?= $status['pseudo_interval'] ?>">
</div>
<p style="margin:0;font-size:.82rem;color:var(--fg-muted)">Gerçek sunucu CLI Crontab kurduysanız Pseudo-Cron'u kapatabilirsiniz.</p>
<button type="submit" class="btn btn-primary">Cron Ayarlarını Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Gerçek Sunucu Crontab &amp; Webhook URL</h2>
<form method="post" action="<?= $e($baseUrl . '/rotate-token') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost btn-sm">Token Yenile</button>
</form>
</div>
<div class="field">
<label>1. Sunucu CLI Crontab (Önerilen — cPanel / SSH)</label>
<pre style="margin:0;padding:.75rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-size:.8rem;overflow-x:auto"><code><?= $e($cliCommand) ?></code></pre>
</div>
<div class="field">
<label>2. Gizli HTTP Webhook (Harici Cron / Cloudflare Trigger)</label>
<pre style="margin:0;padding:.75rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-size:.8rem;overflow-x:auto"><code><?= $e($webhookUrl) ?></code></pre>
</div>
</article>
</section>
