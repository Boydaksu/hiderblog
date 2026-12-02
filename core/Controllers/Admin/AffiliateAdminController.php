<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Jobs\JobQueue;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyFlags;
use Core\Session;
use InvalidArgumentException;
use Modules\Affiliate\AffiliateHealthJob;
use Modules\Affiliate\AffiliateLink;
use Modules\Affiliate\AffiliateManager;
use Modules\Affiliate\AffiliateRedirectCode;

/**
 * Admin Panel controller for Affiliate Link Cloaking (`/go/{slug}`), click analytics,
 * automatic `rel="sponsored nofollow"` injection, and settings.
 */
final class AffiliateAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly AffiliateManager $affiliate,
        private readonly JobQueue $jobs,
        private readonly AuthorizationPolicy $authz,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $search = trim((string) ($request->queryParam('q') ?? ''));
        $sort = trim((string) ($request->queryParam('sort') ?? 'clicks'));
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $editId = max(0, (int) ($request->queryParam('edit') ?? 0));

        $listing = $this->affiliate->list($search !== '' ? $search : null, $sort, $page, 25);
        $editing = $editId > 0 ? $this->affiliate->findById($editId) : null;
        $stats = $this->affiliate->stats();
        $settings = $this->affiliate->settingsSummary();
        $siteUrl = $this->affiliate->siteUrl;

        if ($request->wantsJson) {
            return Response::json([
                'stats' => [
                    'total_links' => $stats['total_links'],
                    'total_clicks' => $stats['total_clicks'],
                    'top_link' => $stats['top_link']?->toArray($siteUrl),
                ],
                'settings' => $settings,
                'links' => array_map(
                    static fn(AffiliateLink $link): array => $link->toArray($siteUrl),
                    $listing['items'],
                ),
                'pagination' => [
                    'total' => $listing['total'],
                    'per_page' => $listing['per_page'],
                    'current_page' => $listing['current_page'],
                    'last_page' => $listing['last_page'],
                ],
            ]);
        }

        $baseUrl = $this->config->adminPath . '/affiliate';
        $csrf = $this->session->csrfToken;
        $prefix = $settings['affiliate_prefix'];

        $formAction = $editing !== null ? $baseUrl . '/' . $editing->id : $baseUrl;
        $formTitle = $editing !== null ? 'Affiliate Linki Düzenle (#' . $editing->id . ')' : 'Yeni Affiliate Linki Ekle';
        $submitLabel = $editing !== null ? 'Linki Güncelle' : 'Maskelenmiş Link Oluştur';
        $isEditing = $editing !== null;

        $slugVal = $editing?->slug ?? '';
        $targetVal = $editing?->targetUrl ?? '';

        $topLinkText = $stats['top_link'] !== null
            ? '/' . $prefix . '/' . $stats['top_link']->slug . ' (' . $stats['top_link']->clicks . ')'
            : 'Henüz tıklama yok';

        $settingsCard = '';
        if ($this->authz->can($user, 'settings.manage')) {
            $enabledChecked = $settings['affiliate_enabled'] ? ' checked' : '';
            $newTabChecked = $settings['affiliate_open_new_tab'] ? ' checked' : '';
            $autoCloakChecked = $settings['affiliate_auto_cloak_urls'] ? ' checked' : '';
            $ignoreBotsChecked = $settings['affiliate_ignore_bots'] ? ' checked' : '';
            $disclosureChecked = !empty($settings['affiliate_disclosure_enabled']) ? ' checked' : '';

            $codeChoices = [];
            foreach (AffiliateRedirectCode::cases() as $code) {
                $codeChoices[$code->value] = $code->label();
            }
            $selectedCode = (int) $settings['affiliate_redirect_code'];

            $settingsCard = $this->view->template('affiliate/index-settings-card', compact('autoCloakChecked', 'baseUrl', 'codeChoices', 'csrf', 'disclosureChecked', 'enabledChecked', 'ignoreBotsChecked', 'newTabChecked', 'prefix', 'selectedCode', 'settings'));
        } else {
            $settingsCard = $this->view->template('affiliate/index-settings-card-2', compact('prefix'));
        }

        $linkRows = [];
        foreach ($listing['items'] as $link) {
            $linkRows[] = [
                'id' => $link->id,
                'cloaked_path' => $link->cloakedPath,
                'full_url' => $link->fullCloakedUrl($siteUrl),
                'target_url' => $link->targetUrl,
                'target_host' => $link->targetHost !== '' ? $link->targetHost : 'Harici Bağlantı',
                'short_target' => mb_strlen($link->targetUrl) > 65 ? mb_substr($link->targetUrl, 0, 65) . '…' : $link->targetUrl,
                'clicks' => $link->clicks,
                'created' => substr($link->createdAt, 0, 16),
            ];
        }

        $pageLinks = [];
        if ($listing['last_page'] > 1) {
            for ($p = 1; $p <= $listing['last_page']; $p++) {
                $pageLinks[$p] = $baseUrl . '?' . http_build_query(array_filter([
                    'q' => $search !== '' ? $search : null,
                    'sort' => $sort !== 'clicks' ? $sort : null,
                    'page' => $p,
                ], static fn(mixed $v): bool => $v !== null));
            }
        }

        $healthReport = $this->affiliate->lastHealthReport();
        $activeScan = $this->jobs->activeOfType(AffiliateHealthJob::TYPE);
        $healthProgress = $activeScan !== null && is_array($activeScan['progress'] ?? null) ? $activeScan['progress'] : null;
        $healthRunning = $activeScan !== null;

        $content = $this->view->template('affiliate/index', compact('baseUrl', 'csrf', 'formAction', 'formTitle', 'healthProgress', 'healthReport', 'healthRunning', 'isEditing', 'linkRows', 'listing', 'pageLinks', 'prefix', 'search', 'settings', 'settingsCard', 'slugVal', 'sort', 'stats', 'submitLabel', 'targetVal', 'topLinkText'));

        return $this->view->render('Affiliate Link Maskeleme', $content, $user, [
            'activeNav' => 'affiliate',
        ]);
    }

    public function store(Request $request): Response
    {
        $slug = (string) ($request->input('slug') ?? '');
        $targetUrl = (string) ($request->input('target_url') ?? '');

        try {
            $id = $this->affiliate->create($slug, $targetUrl);
            $link = $this->affiliate->findById($id);

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'affiliate.create', 'affiliate', $id, ['slug' => $slug], $request->ip);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'id' => $id,
                    'link' => $link?->toArray($this->affiliate->siteUrl),
                ], HttpStatus::CREATED);
            }

            $this->session->flash('success', 'Affiliate link oluşturuldu: ' . ($link?->cloakedPath ?? ''));
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function update(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $slug = (string) ($request->input('slug') ?? '');
        $targetUrl = (string) ($request->input('target_url') ?? '');

        try {
            $ok = $this->affiliate->update($id, $slug, $targetUrl);
            if (!$ok) {
                return Response::error(HttpStatus::NOT_FOUND, 'Affiliate link bulunamadı.', $request->wantsJson);
            }

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'affiliate.update', 'affiliate', $id, ['slug' => $slug], $request->ip);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'link' => $this->affiliate->findById($id)?->toArray($this->affiliate->siteUrl),
                ]);
            }

            $this->session->flash('success', 'Affiliate link güncellendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());

            return Response::redirect($this->config->adminPath . '/affiliate?edit=' . $id, HttpStatus::SEE_OTHER);
        }

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function resetClicks(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $ok = $this->affiliate->resetClicks($id);

        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Affiliate link bulunamadı.', $request->wantsJson);
        }

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'id' => $id, 'clicks' => 0]);
        }

        $this->session->flash('success', 'Tıklama sayacı sıfırlandı.');

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $deleted = $this->affiliate->delete($id);

        if (!$deleted) {
            return Response::error(HttpStatus::NOT_FOUND, 'Affiliate link bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'affiliate.delete', 'affiliate', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Affiliate link silindi.');

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        try {
            $this->affiliate->saveSettings([
                'affiliate_enabled' => $request->input('affiliate_enabled') ? '1' : '0',
                'affiliate_prefix' => (string) ($request->input('affiliate_prefix') ?? AffiliateManager::DEFAULT_PREFIX),
                'affiliate_redirect_code' => (int) ($request->input('affiliate_redirect_code') ?? 302),
                'affiliate_open_new_tab' => $request->input('affiliate_open_new_tab') ? '1' : '0',
                'affiliate_auto_cloak_urls' => $request->input('affiliate_auto_cloak_urls') ? '1' : '0',
                'affiliate_ignore_bots' => $request->input('affiliate_ignore_bots') ? '1' : '0',
                'affiliate_disclosure_enabled' => $request->input('affiliate_disclosure_enabled') ? '1' : '0',
                'affiliate_disclosure_text' => (string) ($request->input('affiliate_disclosure_text') ?? ''),
            ]);

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'affiliate.settings', 'settings', null, $this->affiliate->settingsSummary(), $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'settings' => $this->affiliate->settingsSummary()]);
            }

            $this->session->flash('success', 'Affiliate ayarları kaydedildi ve önbellek temizlendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);
    }

    public function export(Request $request): Response
    {
        $csv = $this->affiliate->exportCsv();
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'affiliate.export', 'affiliate', null, [], $request->ip);

        return new Response(
            body: $csv,
            status: HttpStatus::OK,
            headers: [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="affiliate-links.csv"',
                'Cache-Control' => 'no-store, private',
            ],
        );
    }

    /**
     * Starts (or resumes) the queued broken-target scan and runs one bounded step of it now.
     * The rest continues on the next click or on cron, so the request never hits the PHP time limit.
     */
    public function checkHealth(Request $request): Response
    {
        $user = $this->auth->user();
        $redirect = Response::redirect($this->config->adminPath . '/affiliate', HttpStatus::SEE_OTHER);

        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'blocked' => true, 'done' => true], HttpStatus::SERVICE_UNAVAILABLE);
            }
            $this->session->flash('error', 'Dış ağ güvenlik kilidi (allow_outbound_http) kapalı olduğu için hedef URL taraması yapılamıyor.');

            return $redirect;
        }

        $active = $this->jobs->activeOfType(AffiliateHealthJob::TYPE);
        $jobId = $active !== null
            ? (int) $active['id']
            : $this->jobs->enqueue(AffiliateHealthJob::TYPE, [], maxAttempts: 3);
        if ($active === null) {
            $this->auth->recordAudit($user?->id, 'affiliate.health_check', 'affiliate', null, ['job_id' => $jobId], $request->ip);
        }

        $run = $this->jobs->runOne($jobId, 8_000.0);
        $job = $run['job'] ?? null;
        $done = is_array($job) && ($job['status'] ?? '') === JobQueue::DONE;
        $progress = is_array($job) && is_array($job['progress'] ?? null) ? $job['progress'] : [];

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'done' => $done,
                'job_id' => $jobId,
                'progress' => $progress,
                'report' => $done ? $this->affiliate->lastHealthReport() : null,
            ]);
        }

        if (!$done) {
            $this->session->flash('warning', sprintf(
                'Tarama sürüyor: %d / %d link kontrol edildi. Devam etmek için "Kırık Hedefleri Tara" düğmesine tekrar basın; cron kuruluysa kendiliğinden tamamlanır.',
                (int) ($progress['checked'] ?? 0),
                (int) ($progress['total'] ?? 0),
            ));

            return $redirect;
        }

        $report = $this->affiliate->lastHealthReport();
        if ($report === null || $report['broken'] === []) {
            $this->session->flash('success', sprintf('%d affiliate hedefi tarandı, kırık link bulunmadı.', (int) ($report['checked'] ?? 0)));
        } else {
            $brokenSlugs = array_map(
                static fn(array $b): string => (string) ($b['slug'] ?? '') . ' (' . (string) ($b['error'] ?? '') . ')',
                array_slice($report['broken'], 0, 5),
            );
            $this->session->flash('error', sprintf('%d hedeften %d kırık bulundu: %s', $report['checked'], count($report['broken']), implode(', ', $brokenSlugs)));
        }

        return $redirect;
    }
}
