<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security\AuditLogger;
use Core\Session;
use InvalidArgumentException;

/**
 * Admin controller for viewing, filtering, exporting, and managing the Audit Log (`audit_logs`).
 */
final class AuditAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $filters = self::extractFilters($request);
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $result = $this->audit->query($filters, $page, 35);
        $retentionDays = $this->audit->retentionDays;
        $policy = $this->audit->policyMetadata();

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'retention_days' => $retentionDays,
                'policy' => $policy,
                'filters' => $filters,
                ...$result,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/audit-logs';
        $csrf = $this->session->csrfToken;
        $summary = $result['summary'];

        $actionOptions = '<option value="">Tüm Aksiyonlar</option>';
        foreach ($result['distinct_actions'] as $act) {
            $sel = $filters['action'] === $act ? ' selected' : '';
            $actionOptions .= '<option value="' . $e($act) . '"' . $sel . '>' . $e($act) . '</option>';
        }

        $entityOptions = '<option value="">Tüm Varlıklar</option>';
        foreach ($result['distinct_entities'] as $ent) {
            $sel = $filters['entity_type'] === $ent ? ' selected' : '';
            $entityOptions .= '<option value="' . $e($ent) . '"' . $sel . '>' . $e($ent) . '</option>';
        }

        $userOptions = '<option value="">Tüm Kullanıcılar</option>';
        $sysSel = $filters['user_id'] === 'system' ? ' selected' : '';
        $userOptions .= '<option value="system"' . $sysSel . '>Sistem / Misafir / API</option>';
        foreach ($result['users'] as $actor) {
            $uidStr = (string) $actor['id'];
            $sel = $filters['user_id'] === $uidStr ? ' selected' : '';
            $userOptions .= '<option value="' . $e($uidStr) . '"' . $sel . '>'
                . $e($actor['display_name'] . ' (@' . $actor['username'] . ')')
                . '</option>';
        }

        $prefixChoices = [
            '' => 'Tüm Kategoriler',
            'auth,security' => 'Kimlik & Güvenlik',
            'post,page,taxonomy,series' => 'İçerik (Yazı/Sayfa/Seri)',
            'media' => 'Medya & S3/R2',
            'plugin,theme,updater,maintenance,cron,cache' => 'Sistem & Eklentiler',
            'seo' => 'SEO & Kırık Link',
            'ads,affiliate,paywall' => 'Gelir Motoru',
            'ai,newsletter,webhook,api_token,api' => 'Otomasyon & API',
            'sqlite,backup,migration' => 'Veritabanı & Yedek',
        ];
        $prefixOptions = '';
        foreach ($prefixChoices as $val => $label) {
            $sel = $filters['prefix'] === $val ? ' selected' : '';
            $prefixOptions .= '<option value="' . $e($val) . '"' . $sel . '>' . $e($label) . '</option>';
        }

        $rowsHtml = '<div class="empty-state">Seçilen kriterlere uygun denetim kaydı bulunamadı.</div>';
        if ($result['items'] !== []) {
            $tr = '';
            foreach ($result['items'] as $item) {
                $sevClass = match ($item['severity']) {
                    'critical' => 'badge-err',
                    'warning' => 'badge-warn',
                    default => 'badge-neutral',
                };
                $sevLabel = match ($item['severity']) {
                    'critical' => 'Kritik',
                    'warning' => 'Uyarı',
                    default => 'Bilgi',
                };

                $actorHtml = $item['actor_display_name'] !== null
                    ? '<strong>' . $e((string) $item['actor_display_name']) . '</strong><div class="muted" style="font-size:.76rem">@' . $e((string) $item['actor_username']) . ' &bull; ' . $e((string) ($item['actor_role'] ?? '')) . '</div>'
                    : ($item['user_id'] !== null
                        ? '<span>Kullanıcı #' . (int) $item['user_id'] . '</span>'
                        : '<span class="muted">Sistem / API / Misafir</span>');

                $entityHtml = $item['entity_type'] !== null && $item['entity_type'] !== ''
                    ? '<code>' . $e((string) $item['entity_type']) . ($item['entity_id'] !== null ? ' #' . (int) $item['entity_id'] : '') . '</code>'
                    : '<span class="muted">&mdash;</span>';

                $detailsJson = (string) $item['details_json'];
                $corrId = trim((string) ($item['correlation_id'] ?? ''));
                $corrBadge = $corrId !== ''
                    ? '<div class="muted" style="font-size:.73rem;margin-top:.15rem">CID: <code>' . $e($corrId) . '</code></div>'
                    : '';
                $detailsHtml = $detailsJson === '{}' || $detailsJson === '[]'
                    ? '<span class="muted">&mdash;</span>' . $corrBadge
                    : '<details><summary style="cursor:pointer;font-size:.82rem">Detay (' . mb_strlen($detailsJson) . ' B)</summary><pre style="margin:.35rem 0 0;padding:.45rem;font-size:.74rem;max-width:340px;overflow:auto;background:var(--bg);border:1px solid var(--border);border-radius:6px">' . $e($detailsJson) . '</pre></details>' . $corrBadge;

                $tr .= sprintf(
                    '<tr>'
                    . '<td style="white-space:nowrap;font-size:.82rem">%s</td>'
                    . '<td>%s</td>'
                    . '<td><div class="chip-row" style="gap:.35rem"><span class="badge %s">%s</span><span class="badge badge-neutral">%s</span></div><div style="margin-top:.2rem"><strong>%s</strong> <code style="font-size:.75rem">%s</code></div></td>'
                    . '<td>%s</td>'
                    . '<td>%s</td>'
                    . '<td style="white-space:nowrap"><code>%s</code></td>'
                    . '</tr>',
                    $e((string) $item['created_at']),
                    $actorHtml,
                    $sevClass,
                    $sevLabel,
                    $e((string) $item['category']),
                    $e((string) $item['label']),
                    $e((string) $item['action']),
                    $entityHtml,
                    $detailsHtml,
                    $e((string) $item['ip_address']),
                );
            }

            $rowsHtml = '<div class="table-wrap"><table><thead><tr><th>Tarih (UTC)</th><th>Yapan</th><th>Kategori &amp; İşlem</th><th>Varlık</th><th>Detaylar</th><th>IP Adresi</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        // Export & Pagination query params
        $activeQuery = array_filter($filters, static fn(string $v): bool => $v !== '');
        $exportCsvHref = $baseUrl . '/export?' . http_build_query([...$activeQuery, 'format' => 'csv']);
        $exportJsonHref = $baseUrl . '/export?' . http_build_query([...$activeQuery, 'format' => 'json']);

        $paginationHtml = '';
        if ($result['total_pages'] > 1) {
            $prevPage = max(1, $result['page'] - 1);
            $nextPage = min($result['total_pages'], $result['page'] + 1);
            $prevHref = $baseUrl . '?' . http_build_query([...$activeQuery, 'page' => $prevPage]);
            $nextHref = $baseUrl . '?' . http_build_query([...$activeQuery, 'page' => $nextPage]);
            $paginationHtml = '<div class="chip-row" style="justify-content:space-between;align-items:center">'
                . '<span class="muted">Sayfa ' . $result['page'] . ' / ' . $result['total_pages'] . ' (Toplam ' . $result['total'] . ' kayıt)</span>'
                . '<div class="chip-row">'
                . ($result['page'] > 1 ? '<a href="' . $e($prevHref) . '" class="btn btn-ghost btn-sm">&larr; Önceki</a>' : '')
                . ($result['page'] < $result['total_pages'] ? '<a href="' . $e($nextHref) . '" class="btn btn-ghost btn-sm">Sonraki &rarr;</a>' : '')
                . '</div></div>';
        }

        $policyNoteHtml = '<div class="alert alert-warn" role="status">'
            . '<strong>Append-Only Politika (WORM Değildir):</strong> '
            . $e($policy['statement'])
            . '</div>';

        $content = <<<HTML
{$policyNoteHtml}
<section class="stats-grid">
<article class="card stat-card"><span class="stat-label">Toplam Denetim Kaydı</span><strong class="stat-value">{$e((string) $summary['total_all'])}</strong></article>
<article class="card stat-card"><span class="stat-label">Son 24 Saat</span><strong class="stat-value">{$e((string) $summary['last_24h'])}</strong></article>
<article class="card stat-card"><span class="stat-label">Başarısız Giriş (24s)</span><strong class="stat-value">{$e((string) $summary['failed_logins_24h'])}</strong></article>
<article class="card stat-card"><span class="stat-label">Kritik İşlem (7 Gün)</span><strong class="stat-value">{$e((string) $summary['critical_7d'])}</strong></article>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Denetim Günlüğü Filtreleri</h2>
<div class="chip-row">
<a href="{$e($exportCsvHref)}" class="btn btn-ghost btn-sm">CSV İndir</a>
<a href="{$e($exportJsonHref)}" class="btn btn-ghost btn-sm">JSON İndir</a>
</div>
</div>
<form method="get" action="{$e($baseUrl)}" class="stack-md">
<div class="stats-grid">
<div class="field">
<label for="audit-q">Arama (IP, detay, aksiyon, kullanıcı)</label>
<input id="audit-q" name="q" type="search" value="{$e($filters['q'])}" placeholder="plugin.activate, 127.0.0.1, slug...">
</div>
<div class="field">
<label for="audit-prefix">Kategori</label>
<select id="audit-prefix" name="prefix">{$prefixOptions}</select>
</div>
<div class="field">
<label for="audit-action">Tam Aksiyon</label>
<select id="audit-action" name="action">{$actionOptions}</select>
</div>
</div>
<div class="stats-grid">
<div class="field">
<label for="audit-user">Kullanıcı</label>
<select id="audit-user" name="user_id">{$userOptions}</select>
</div>
<div class="field">
<label for="audit-entity">Varlık Türü</label>
<select id="audit-entity" name="entity_type">{$entityOptions}</select>
</div>
<div class="field">
<label for="audit-cid">Correlation ID</label>
<input id="audit-cid" name="correlation_id" type="text" value="{$e($filters['correlation_id'])}" placeholder="İstek correlation id...">
</div>
<div class="field">
<label for="audit-from">Başlangıç Tarihi</label>
<input id="audit-from" name="date_from" type="date" value="{$e($filters['date_from'])}">
</div>
<div class="field">
<label for="audit-to">Bitiş Tarihi</label>
<input id="audit-to" name="date_to" type="date" value="{$e($filters['date_to'])}">
</div>
</div>
<div class="chip-row">
<button type="submit" class="btn btn-primary btn-sm">Filtrele</button>
<a href="{$e($baseUrl)}" class="btn btn-ghost btn-sm">Filtreleri Sıfırla</a>
</div>
</form>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kayıtlı Yönetici &amp; Sistem İşlemleri ({$e((string) $result['total'])})</h2>
</div>
{$rowsHtml}
{$paginationHtml}
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Saklama Politikası (Otomatik Cron Temizliği)</h2>
</div>
<form method="post" action="{$e($baseUrl . '/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="audit-retention">Kayıt Saklama Süresi (Gün — 0 = Sınırsız)</label>
<input id="audit-retention" name="retention_days" type="number" min="0" max="3650" value="{$e((string) $retentionDays)}" required>
</div>
<button type="submit" class="btn btn-primary">Saklama Süresini Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Manuel Eski Kayıt Temizliği</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Aktif politika olan <strong>{$e((string) $retentionDays)}</strong> günden eski denetim kayıtlarını hemen siler (0 ise temizlemez).</p>
<form method="post" action="{$e($baseUrl . '/purge')}">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-danger-ghost">Süresi Dolan Kayıtları Şimdi Temizle</button>
</form>
</article>
</section>
HTML;

        return $this->view->render('Denetim Günlüğü (Audit Log)', $content, $user, [
            'activeNav' => 'audit',
        ]);
    }

    public function export(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $filters = self::extractFilters($request);
        $format = strtolower(trim((string) ($request->queryParam('format') ?? 'csv')));
        $stamp = gmdate('Ymd-His');

        $this->audit->record($user->id, 'security.audit_exported', 'audit_logs', null, [
            'format' => $format,
            'filters' => array_filter($filters, static fn(string $v): bool => $v !== ''),
        ], $request->ip);

        if ($format === 'json') {
            $json = $this->audit->exportJson($filters);

            return (new Response($json, HttpStatus::OK, [
                'Content-Type' => 'application/json; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="audit-logs-' . $stamp . '.json"',
            ]))->withNoCache();
        }

        $csv = $this->audit->exportCsv($filters);

        return (new Response($csv, HttpStatus::OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="audit-logs-' . $stamp . '.csv"',
        ]))->withNoCache();
    }

    public function saveSettings(Request $request): Response
    {
        $user = $this->auth->user();
        $days = (int) ($request->input('retention_days') ?? AuditLogger::DEFAULT_RETENTION_DAYS);

        try {
            $saved = $this->audit->saveRetentionDays($days);
            $this->audit->record($user?->id, 'security.audit_retention_updated', 'settings', null, [
                'retention_days' => $saved,
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'retention_days' => $saved]);
            }

            $this->session->flash('success', sprintf('Denetim günlüğü saklama süresi %d gün olarak güncellendi.', $saved));
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/audit-logs', HttpStatus::SEE_OTHER);
    }

    public function purge(Request $request): Response
    {
        $user = $this->auth->user();
        $days = $request->input('retention_days') !== null && is_numeric($request->input('retention_days'))
            ? max(1, min(3650, (int) $request->input('retention_days')))
            : null;

        $deleted = $this->audit->purgeExpired($days);
        $this->audit->record($user?->id, 'security.audit_purged', 'audit_logs', null, [
            'deleted' => $deleted,
            'retention_days' => $days ?? $this->audit->retentionDays,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $deleted]);
        }

        $this->session->flash(
            'success',
            $deleted > 0
                ? sprintf('%d adet eski denetim kaydı temizlendi.', $deleted)
                : 'Silinecek süresi dolmuş denetim kaydı bulunamadı.',
        );

        return Response::redirect($this->config->adminPath . '/audit-logs', HttpStatus::SEE_OTHER);
    }

    /**
     * @return array{action: string, prefix: string, entity_type: string, user_id: string, ip: string, correlation_id: string, date_from: string, date_to: string, q: string}
     */
    private static function extractFilters(Request $request): array
    {
        return [
            'action' => trim((string) ($request->queryParam('action') ?? '')),
            'prefix' => trim((string) ($request->queryParam('prefix') ?? '')),
            'entity_type' => trim((string) ($request->queryParam('entity_type') ?? '')),
            'user_id' => trim((string) ($request->queryParam('user_id') ?? '')),
            'ip' => trim((string) ($request->queryParam('ip') ?? '')),
            'correlation_id' => trim((string) ($request->queryParam('correlation_id') ?? '')),
            'date_from' => trim((string) ($request->queryParam('date_from') ?? '')),
            'date_to' => trim((string) ($request->queryParam('date_to') ?? '')),
            'q' => trim((string) ($request->queryParam('q') ?? '')),
        ];
    }
}
