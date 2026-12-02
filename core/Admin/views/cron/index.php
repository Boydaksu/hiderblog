<?php

declare(strict_types=1);

/**
 * Admin view (CronAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $cliCommand
 * @var mixed $csrf
 * @var list<string> $healthWarnings
 * @var list<array<string, mixed>> $jobs
 * @var mixed $lastTickText
 * @var ?array{stats: array{queued: int, running: int, dead: int}, recent: list<array<string, mixed>>} $queue
 * @var mixed $pseudoChecked
 * @var mixed $status
 * @var mixed $webhookUrl
 */
?>
<?php if ($healthWarnings !== []): ?>
<div class="alert alert-warn" role="status"><div><strong>Cron Sağlık Uyarısı (Trafiksiz Garanti Yok):</strong><ul style="margin:.35rem 0 0;padding-left:1.2rem"><?php foreach ($healthWarnings as $w): ?><li><?= $e($w) ?></li><?php endforeach ?></ul></div></div>
<?php else: ?>
<div class="alert alert-ok" role="status"><strong>Cron Sağlık Durumu Sağlıklı:</strong> Gerçek CLI / Webhook cron aktif çalışıyor.</div>
<?php endif ?>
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
<tbody><?php foreach ($jobs as $job): ?>
<tr><td><strong><?= $e($job['label']) ?></strong><div class="sub-path"><code><?= $e($job['name']) ?></code> &bull; <?= $e($job['description']) ?></div></td><td><?= $e($job['interval_label']) ?></td><td><span class="badge <?= $job['badge'] ?>"><?= $e($job['last_status']) ?></span><div class="sub-path"><?= $e($job['last_run']) ?> (<?= sprintf('%.1f', (float) $job['last_duration_ms']) ?> ms)</div></td><td><?php if ($job['last_error'] !== null): ?><span style="color:var(--err)"><?= $e($job['last_error']) ?></span><?php else: ?><?= $e($job['last_summary']) ?><?php endif ?></td><td><form method="post" action="<?= $e($baseUrl . '/run') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><input type="hidden" name="job" value="<?= $e($job['name']) ?>"><input type="hidden" name="force" value="1"><button type="submit" class="btn btn-ghost btn-sm">Çalıştır</button></form></td></tr>
<?php endforeach ?></tbody>
</table>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Hibrit Pseudo-Cron Ayarları</h2>
<?php if ($status['pseudo_enabled']): ?><span class="badge badge-ok">Aktif (<?= (int) $status['pseudo_interval'] ?> sn)</span><?php else: ?><span class="badge badge-neutral">Kapalı (Sadece CLI/Webhook)</span><?php endif ?>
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
<?php if ($queue !== null): ?>
<section class="card stack-md" id="jobs"><div class="card-header"><h2 class="card-title">Arka Plan İşleri</h2><div class="chip-row"><span class="badge badge-neutral"><?= $queue['stats']['queued'] ?> bekliyor</span><span class="badge badge-warn"><?= $queue['stats']['running'] ?> çalışıyor</span><span class="badge badge-err"><?= $queue['stats']['dead'] ?> kalıcı hata</span></div></div>
<p style="margin:0;color:var(--fg-muted);font-size:.88rem">İşler <code>process_jobs</code> cron görevi ile çalışır. Gerçek bir CLI cron tanımlıysa büyük işler çok daha hızlı biter.</p>
<?php if ($queue['recent'] === []): ?>
<div class="empty-state">Kuyrukta iş yok.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>#</th><th>Tür</th><th>Durum</th><th>Deneme</th><th>Oluşturma (UTC)</th><th>Son hata</th><th></th></tr></thead><tbody>
<?php foreach ($queue['recent'] as $job): ?>
<tr><td>#<?= (int) $job['id'] ?></td><td><code><?= $e($job['type']) ?></code></td><td><span class="badge <?= $job['badge'] ?>"><?= $e($job['status']) ?></span></td><td><?= (int) $job['attempts'] ?>/<?= (int) $job['max_attempts'] ?></td><td><?= $e(substr((string) $job['created_at'], 0, 16)) ?></td><td style="max-width:28ch;overflow:hidden;text-overflow:ellipsis"><?= $e($job['last_error'] ?? '') ?></td><td><?php if ($job['retryable']): ?><form method="post" action="<?= $e($baseUrl . '/jobs/' . (int) $job['id'] . '/retry') ?>" style="margin:0"><input type="hidden" name="_csrf" value="<?= $e($csrf) ?>"><button type="submit" class="btn btn-ghost btn-sm">Tekrar dene</button></form><?php endif ?></td></tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
</section>
<?php endif ?>
