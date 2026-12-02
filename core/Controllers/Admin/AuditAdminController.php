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

            $rowsHtml = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Tarih (UTC)</th><th>Yapan</th><th>Kategori &amp; İşlem</th><th>Varlık</th><th>Detaylar</th><th>IP Adresi</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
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

        $content = $this->view->template('audit/index', compact('actionOptions', 'baseUrl', 'csrf', 'entityOptions', 'exportCsvHref', 'exportJsonHref', 'filters', 'paginationHtml', 'policyNoteHtml', 'prefixOptions', 'result', 'retentionDays', 'rowsHtml', 'summary', 'userOptions'));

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
