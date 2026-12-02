<?php

declare(strict_types=1);

/**
 * Admin view (AuditAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var mixed $actionOptions
 * @var mixed $baseUrl
 * @var mixed $csrf
 * @var mixed $entityOptions
 * @var mixed $exportCsvHref
 * @var mixed $exportJsonHref
 * @var mixed $filters
 * @var mixed $paginationHtml
 * @var mixed $policyNoteHtml
 * @var mixed $prefixOptions
 * @var mixed $result
 * @var mixed $retentionDays
 * @var mixed $rowsHtml
 * @var mixed $summary
 * @var mixed $userOptions
 */
?>
<?= $policyNoteHtml ?>
<section class="stats-grid">
<article class="card stat-card"><span class="stat-label">Toplam Denetim Kaydı</span><strong class="stat-value"><?= $e((string) $summary['total_all']) ?></strong></article>
<article class="card stat-card"><span class="stat-label">Son 24 Saat</span><strong class="stat-value"><?= $e((string) $summary['last_24h']) ?></strong></article>
<article class="card stat-card"><span class="stat-label">Başarısız Giriş (24s)</span><strong class="stat-value"><?= $e((string) $summary['failed_logins_24h']) ?></strong></article>
<article class="card stat-card"><span class="stat-label">Kritik İşlem (7 Gün)</span><strong class="stat-value"><?= $e((string) $summary['critical_7d']) ?></strong></article>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Denetim Günlüğü Filtreleri</h2>
<div class="chip-row">
<a href="<?= $e($exportCsvHref) ?>" class="btn btn-ghost btn-sm">CSV İndir</a>
<a href="<?= $e($exportJsonHref) ?>" class="btn btn-ghost btn-sm">JSON İndir</a>
</div>
</div>
<form method="get" action="<?= $e($baseUrl) ?>" class="stack-md">
<div class="stats-grid">
<div class="field">
<label for="audit-q">Arama (IP, detay, aksiyon, kullanıcı)</label>
<input id="audit-q" name="q" type="search" value="<?= $e($filters['q']) ?>" placeholder="plugin.activate, 127.0.0.1, slug...">
</div>
<div class="field">
<label for="audit-prefix">Kategori</label>
<select id="audit-prefix" name="prefix"><?= $prefixOptions ?></select>
</div>
<div class="field">
<label for="audit-action">Tam Aksiyon</label>
<select id="audit-action" name="action"><?= $actionOptions ?></select>
</div>
</div>
<div class="stats-grid">
<div class="field">
<label for="audit-user">Kullanıcı</label>
<select id="audit-user" name="user_id"><?= $userOptions ?></select>
</div>
<div class="field">
<label for="audit-entity">Varlık Türü</label>
<select id="audit-entity" name="entity_type"><?= $entityOptions ?></select>
</div>
<div class="field">
<label for="audit-cid">Correlation ID</label>
<input id="audit-cid" name="correlation_id" type="text" value="<?= $e($filters['correlation_id']) ?>" placeholder="İstek correlation id...">
</div>
<div class="field">
<label for="audit-from">Başlangıç Tarihi</label>
<input id="audit-from" name="date_from" type="date" value="<?= $e($filters['date_from']) ?>">
</div>
<div class="field">
<label for="audit-to">Bitiş Tarihi</label>
<input id="audit-to" name="date_to" type="date" value="<?= $e($filters['date_to']) ?>">
</div>
</div>
<div class="chip-row">
<button type="submit" class="btn btn-primary btn-sm">Filtrele</button>
<a href="<?= $e($baseUrl) ?>" class="btn btn-ghost btn-sm">Filtreleri Sıfırla</a>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kayıtlı Yönetici &amp; Sistem İşlemleri (<?= $e((string) $result['total']) ?>)</h2>
</div>
<?= $rowsHtml ?>
<?= $paginationHtml ?>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Saklama Politikası (Otomatik Cron Temizliği)</h2>
</div>
<form method="post" action="<?= $e($baseUrl . '/settings') ?>" class="stack-md">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<div class="field">
<label for="audit-retention">Kayıt Saklama Süresi (Gün — 0 = Sınırsız)</label>
<input id="audit-retention" name="retention_days" type="number" min="0" max="3650" value="<?= $e((string) $retentionDays) ?>" required>
</div>
<button type="submit" class="btn btn-primary">Saklama Süresini Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Manuel Eski Kayıt Temizliği</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Aktif politika olan <strong><?= $e((string) $retentionDays) ?></strong> günden eski denetim kayıtlarını hemen siler (0 ise temizlemez).</p>
<form method="post" action="<?= $e($baseUrl . '/purge') ?>" data-confirm="Süresi dolan tüm denetim günlükleri silinecek. Devam edilsin mi?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-danger-ghost">Süresi Dolan Kayıtları Şimdi Temizle</button>
</form>
</article>
</section>
