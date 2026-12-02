<?php

declare(strict_types=1);

/**
 * Admin view (AuditAdminController::index). Values are prepared by the controller.
 *
 * @var callable(mixed): string $e
 * @var string $baseUrl
 * @var string $csrf
 * @var string $exportCsvHref
 * @var string $exportJsonHref
 * @var array<string, string> $filters
 * @var list<array<string, mixed>> $items
 * @var ?string $nextHref
 * @var array{statement: string} $policy
 * @var array<string, string> $prefixChoices
 * @var ?string $prevHref
 * @var array<string, mixed> $result
 * @var int $retentionDays
 * @var array<string, int> $summary
 */

$options = static function (array $choices, string $selected, bool $markEmpty = false) use ($e): string {
    $html = '';
    foreach ($choices as $value => $label) {
        $isSelected = $selected === (string) $value && ($markEmpty || (string) $value !== '');
        $html .= '<option value="' . $e((string) $value) . '"' . ($isSelected ? ' selected' : '') . '>' . $e($label) . '</option>';
    }

    return $html;
};
$actionChoices = ['' => 'Tüm Aksiyonlar'];
foreach ($result['distinct_actions'] as $act) {
    $actionChoices[$act] = $act;
}
$entityChoices = ['' => 'Tüm Varlıklar'];
foreach ($result['distinct_entities'] as $ent) {
    $entityChoices[$ent] = $ent;
}
$userChoices = ['' => 'Tüm Kullanıcılar', 'system' => 'Sistem / Misafir / API'];
foreach ($result['users'] as $actor) {
    $userChoices[(string) $actor['id']] = $actor['display_name'] . ' (@' . $actor['username'] . ')';
}
?>
<div class="alert alert-warn" role="status"><span><strong>Append-Only Politika (WORM Değildir):</strong> <?= $e($policy['statement']) ?></span></div>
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
<select id="audit-prefix" name="prefix"><?= $options($prefixChoices, $filters['prefix'], true) ?></select>
</div>
<div class="field">
<label for="audit-action">Tam Aksiyon</label>
<select id="audit-action" name="action"><?= $options($actionChoices, $filters['action']) ?></select>
</div>
</div>
<div class="stats-grid">
<div class="field">
<label for="audit-user">Kullanıcı</label>
<select id="audit-user" name="user_id"><?= $options($userChoices, $filters['user_id']) ?></select>
</div>
<div class="field">
<label for="audit-entity">Varlık Türü</label>
<select id="audit-entity" name="entity_type"><?= $options($entityChoices, $filters['entity_type']) ?></select>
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
<?php if ($items === []): ?>
<div class="empty-state">Seçilen kriterlere uygun denetim kaydı bulunamadı.</div>
<?php else: ?>
<div class="table-wrap"><table class="table-cards"><thead><tr><th>Tarih (UTC)</th><th>Yapan</th><th>Kategori &amp; İşlem</th><th>Varlık</th><th>Detaylar</th><th>IP Adresi</th></tr></thead><tbody>
<?php foreach ($items as $item): ?>
<tr>
<td data-label="Tarih (UTC)" style="white-space:nowrap;font-size:.82rem"><?= $e($item['created_at']) ?></td>
<td data-label="Yapan"><?php if ($item['actor_display_name'] !== null): ?><strong><?= $e($item['actor_display_name']) ?></strong><div class="text-muted" style="font-size:.76rem">@<?= $e($item['actor_username']) ?> &bull; <?= $e($item['actor_role'] ?? '') ?></div><?php elseif ($item['user_id'] !== null): ?><span>Kullanıcı #<?= (int) $item['user_id'] ?></span><?php else: ?><span class="text-muted">Sistem / API / Misafir</span><?php endif ?></td>
<td data-label="Kategori &amp; İşlem"><div class="chip-row" style="gap:.35rem"><span class="badge <?= $item['sev_class'] ?>"><?= $item['sev_label'] ?></span><span class="badge badge-neutral"><?= $e($item['category']) ?></span></div><div style="margin-top:.2rem"><strong><?= $e($item['label']) ?></strong> <code style="font-size:.75rem"><?= $e($item['action']) ?></code></div></td>
<td data-label="Varlık"><?php if ($item['entity_type'] !== null && $item['entity_type'] !== ''): ?><code><?= $e($item['entity_type']) ?><?= $item['entity_id'] !== null ? ' #' . (int) $item['entity_id'] : '' ?></code><?php else: ?><span class="text-muted">&mdash;</span><?php endif ?></td>
<td data-label="Detaylar"><?php if ($item['details'] === ''): ?><span class="text-muted">&mdash;</span><?php else: ?><details><summary style="cursor:pointer;font-size:.82rem">Detay (<?= mb_strlen($item['details']) ?> B)</summary><pre style="margin:.35rem 0 0;padding:.45rem;font-size:.74rem;max-width:340px;overflow:auto;background:var(--bg);border:1px solid var(--border);border-radius:6px"><?= $e($item['details']) ?></pre></details><?php endif ?><?php if ($item['correlation'] !== ''): ?><div class="text-muted" style="font-size:.73rem;margin-top:.15rem">CID: <code><?= $e($item['correlation']) ?></code></div><?php endif ?></td>
<td class="nowrap" data-label="IP Adresi"><code><?= $e($item['ip_address']) ?></code></td>
</tr>
<?php endforeach ?>
</tbody></table></div>
<?php endif ?>
<?php if ($result['total_pages'] > 1): ?>
<div class="chip-row" style="justify-content:space-between;align-items:center"><span class="text-muted">Sayfa <?= (int) $result['page'] ?> / <?= (int) $result['total_pages'] ?> (Toplam <?= (int) $result['total'] ?> kayıt)</span><div class="chip-row"><?php if ($prevHref !== null): ?><a href="<?= $e($prevHref) ?>" class="btn btn-ghost btn-sm">&larr; Önceki</a><?php endif ?><?php if ($nextHref !== null): ?><a href="<?= $e($nextHref) ?>" class="btn btn-ghost btn-sm">Sonraki &rarr;</a><?php endif ?></div></div>
<?php endif ?>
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
<p class="hint">Aktif politika olan <strong><?= $e((string) $retentionDays) ?></strong> günden eski denetim kayıtlarını hemen siler (0 ise temizlemez).</p>
<form method="post" action="<?= $e($baseUrl . '/purge') ?>" data-confirm="Süresi dolan tüm denetim günlükleri silinecek. Devam edilsin mi?">
<input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
<button type="submit" class="btn btn-danger-ghost">Süresi Dolan Kayıtları Şimdi Temizle</button>
</form>
</article>
</section>
