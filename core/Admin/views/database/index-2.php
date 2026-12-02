<?php

declare(strict_types=1);

/**
 * Admin view (DatabaseAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $disableActions
 * @var mixed $fragPct
 * @var mixed $health
 * @var bool $isWal
 * @var bool $isMemory
 * @var bool $writable
 */
?>
<section class="stats-grid" aria-label="SQLite Özet Metrikleri">
<div class="stat-card">
<span class="stat-label">Veritabanı Dosyası</span>
<span class="stat-value"><?= $e((string) $health['db_size_human']) ?></span>
<span class="stat-sub"><?= $e((string) $health['table_count']) ?> tablo &bull; SQLite <?= $e((string) $health['sqlite_version']) ?></span>
</div>
<div class="stat-card">
<span class="stat-label">WAL Günlüğü (-wal)</span>
<span class="stat-value"><?= $e((string) $health['wal_size_human']) ?></span>
<span class="stat-sub">SHM: <?= $e((string) $health['shm_size_human']) ?> &bull; Toplam: <?= $e((string) $health['total_size_human']) ?></span>
</div>
<div class="stat-card">
<span class="stat-label">Sayfa Önbelleği (cache_size)</span>
<span class="stat-value"><?= $e((string) $health['cache_size_human']) ?></span>
<span class="stat-sub">temp_store: <?= $e((string) $health['temp_store']) ?> &bull; sync: <?= $e((string) $health['synchronous']) ?></span>
</div>
<div class="stat-card">
<span class="stat-label">Parçalanma (Freelist)</span>
<span class="stat-value"><?= $fragPct ?>%</span>
<span class="stat-sub"><?= $e((string) $health['freelist_count']) ?> / <?= $e((string) $health['page_count']) ?> sayfa (<?= $e((string) $health['page_size']) ?> B)</span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">SQLite Sıfır-Konfigürasyon &amp; PRAGMA Sağlığı</h2>
<div class="row-actions"><?php if ($isWal): ?><span class="badge badge-ok">WAL Modu Aktif</span><?php elseif ($isMemory): ?><span class="badge badge-neutral">Bellek İçi (:memory:)</span><?php else: ?><span class="badge badge-warn">Mod: <?= $e(strtoupper((string) $health['journal_mode'])) ?></span><?php endif ?><?php if ($writable): ?><span class="badge badge-ok">Okuma / Yazma Hazır</span><?php elseif ($isMemory): ?><span class="badge badge-neutral">Bellek</span><?php else: ?><span class="badge badge-err">Yazma İzni Sorunu</span><?php endif ?></div>
</div>
<div class="table-wrap">
<table>
<tbody>
<tr><th>Dosya Yolu</th><td><code><?= $e((string) $health['relative_path']) ?></code></td></tr>
<tr><th>Journal Modu</th><td><code><?= $e(strtoupper((string) $health['journal_mode'])) ?></code></td></tr>
<tr><th>Synchronous</th><td><code><?= $e((string) $health['synchronous']) ?></code></td></tr>
<tr><th>Busy Timeout</th><td><code><?= $e((string) $health['busy_timeout']) ?> ms</code></td></tr>
<tr><th>Foreign Keys</th><td><?php if (!empty($health['foreign_keys'])): ?><span class="badge badge-ok">ON</span><?php else: ?><span class="badge badge-warn">OFF</span><?php endif ?></td></tr>
<tr><th>WAL Autocheckpoint</th><td><code><?= $e((string) $health['wal_autocheckpoint']) ?> sayfa</code></td></tr>
<tr><th>Bu İstek Sorguları</th><td><code><?= $e((string) $health['query_count']) ?> sorgu (<?= $e(number_format((float) $health['total_query_time_ms'], 2)) ?> ms)</code></td></tr>
</tbody>
</table>
</div>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">WAL Bakım &amp; Tek Dosya Taşınabilirlik</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Write-Ahead Logging (WAL) modunda okuma istekleri yazma kilitlerine takılmaz. Periyodik checkpoint ve VACUUM işlemleri dosya boyutunu dengede tutar.</p>

<div class="stack-sm">
<form method="post" action="<?= $e($baseUrl . '/checkpoint') ?>" class="row-actions" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<input type="hidden" name="mode" value="TRUNCATE">
<button type="submit" class="btn btn-primary"<?= $disableActions ?>>WAL Checkpoint (TRUNCATE)</button>
</form>

<form method="post" action="<?= $e($baseUrl . '/vacuum') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost"<?= $disableActions ?>>VACUUM &amp; PRAGMA optimize Çalıştır</button>
</form>

<form method="post" action="<?= $e($baseUrl . '/optimize') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost">Sorgu Planlayıcıyı Optimize Et</button>
</form>

<form method="post" action="<?= $e($baseUrl . '/integrity') ?>" style="margin:0">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-ghost">Bütünlük Testi (integrity_check)</button>
</form>

<a href="<?= $e($baseUrl . '/export-sqlite') ?>" class="btn btn-ghost">Tutarlı Tek Dosya İndir (.sqlite)</a>
</div>
</article>
</section>
