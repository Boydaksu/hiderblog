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

        $baseUrl = $this->config->adminPath . '/audit-logs';
        $csrf = $this->session->csrfToken;
        $summary = $result['summary'];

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

        $items = [];
        foreach ($result['items'] as $item) {
            $detailsJson = (string) $item['details_json'];
            $items[] = [
                ...$item,
                'sev_class' => match ($item['severity']) {
                    'critical' => 'badge-err',
                    'warning' => 'badge-warn',
                    default => 'badge-neutral',
                },
                'sev_label' => match ($item['severity']) {
                    'critical' => 'Kritik',
                    'warning' => 'Uyarı',
                    default => 'Bilgi',
                },
                'details' => $detailsJson === '{}' || $detailsJson === '[]' ? '' : $detailsJson,
                'correlation' => trim((string) ($item['correlation_id'] ?? '')),
            ];
        }

        $activeQuery = array_filter($filters, static fn(string $v): bool => $v !== '');
        $exportCsvHref = $baseUrl . '/export?' . http_build_query([...$activeQuery, 'format' => 'csv']);
        $exportJsonHref = $baseUrl . '/export?' . http_build_query([...$activeQuery, 'format' => 'json']);
        $prevHref = $result['page'] > 1 ? $baseUrl . '?' . http_build_query([...$activeQuery, 'page' => $result['page'] - 1]) : null;
        $nextHref = $result['page'] < $result['total_pages'] ? $baseUrl . '?' . http_build_query([...$activeQuery, 'page' => $result['page'] + 1]) : null;

        $content = $this->view->template('audit/index', compact('baseUrl', 'csrf', 'exportCsvHref', 'exportJsonHref', 'filters', 'items', 'nextHref', 'policy', 'prefixChoices', 'prevHref', 'result', 'retentionDays', 'summary'));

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
