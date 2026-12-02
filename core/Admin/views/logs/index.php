<?php

declare(strict_types=1);

/**
 * Operational & Panic Log Viewer template.
 *
 * @var callable(mixed): string $e
 * @var string $baseUrl
 * @var string $csrf
 * @var list<string> $channels
 * @var string $activeChannel
 * @var string $levelFilter
 * @var string $search
 * @var list<array{timestamp: string, level: string, message: string, correlation_id: string, context_json: string}> $entries
 */
$levelBadge = static fn(string $lvl): string => match ($lvl) {
    'emergency', 'alert', 'critical', 'error' => 'badge-danger',
    'warning' => 'badge-warn',
    default => 'badge-neutral',
};
?>
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Sistem Günlükleri (<?= $e($activeChannel . '.log') ?>)</h2>
<div class="row-actions">
<?php foreach ($channels as $ch): ?>
<a href="<?= $e($baseUrl . '?channel=' . rawurlencode($ch)) ?>" class="badge <?= $ch === $activeChannel ? 'badge-ok' : 'badge-neutral' ?>"><?= $e($ch) ?></a>
<?php endforeach; ?>
<form method="post" action="<?= $e($baseUrl . '/clear') ?>" class="inline-form" data-confirm="Seçili günlük dosyasını sıfırlamak istediğinize emin misiniz?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="channel" value="<?= $e($activeChannel) ?>">
<button type="submit" class="btn btn-danger-ghost btn-sm">Günlüğü Temizle</button>
</form>
</div>
</div>

<form method="get" action="<?= $e($baseUrl) ?>" class="filter-bar" role="search">
<input type="hidden" name="channel" value="<?= $e($activeChannel) ?>">
<label class="sr-only" for="logs-level">Seviye</label>
<select id="logs-level" name="level">
<option value="">Tüm seviyeler</option>
<?php foreach (['emergency', 'critical', 'error', 'warning', 'info', 'debug'] as $lvl): ?>
<option value="<?= $e($lvl) ?>"<?= $levelFilter === $lvl ? ' selected' : '' ?>><?= $e(strtoupper($lvl)) ?></option>
<?php endforeach; ?>
</select>
<label class="sr-only" for="logs-q">Günlükte ara</label>
<input id="logs-q" type="search" name="q" value="<?= $e($search) ?>" placeholder="Mesaj, bağlam veya correlation ID ara…">
<button type="submit" class="btn btn-ghost">Filtrele</button>
</form>

<?php if ($entries === []): ?>
<div class="empty-state">Seçili kanal ve filtrelere uyan günlük kaydı bulunmuyor.</div>
<?php else: ?>
<div class="table-wrap">
<table class="table-cards">
<thead><tr><th>Tarih</th><th>Seviye</th><th>Mesaj &amp; Bağlam</th></tr></thead>
<tbody>
<?php foreach ($entries as $entry): ?>
<tr>
<td data-label="Tarih" style="white-space:nowrap">
<code><?= $e($entry['timestamp'] !== '' ? substr($entry['timestamp'], 0, 19) : '-') ?></code>
<?php if ($entry['correlation_id'] !== ''): ?>
<div class="sub-path"><code><?= $e(substr($entry['correlation_id'], 0, 16)) ?></code></div>
<?php endif; ?>
</td>
<td data-label="Seviye"><span class="badge <?= $e($levelBadge($entry['level'])) ?>"><?= $e(strtoupper($entry['level'])) ?></span></td>
<td data-label="Mesaj">
<div><strong><?= $e($entry['message']) ?></strong></div>
<?php if ($entry['context_json'] !== ''): ?>
<div class="sub-path" style="word-break:break-word"><code><?= $e($entry['context_json']) ?></code></div>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</section>
