<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Content\ContentDecayRadar;
use Core\Content\DecayCandidate;
use Core\Enums\HttpStatus;
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationPolicy;
use Core\Session;

/**
 * Admin Panel controller for Content Decay Radar (`v2.0 Faz 6.3`):
 *  - Reports published posts untouched for 6–12+ months and/or suffering traffic decline
 *  - Provides one-click "Mark as Refreshed" (`updated_at = now` + cache/sitemap refresh)
 *  - Configurable freshness & traffic-drop thresholds (Admin-only)
 */
final class DecayAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly ContentDecayRadar $radar,
        private readonly AuthorizationPolicy $authz,
        private readonly ?ModuleRegistry $modules = null,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $severity = trim((string) ($request->queryParam('severity') ?? ''));
        $minMonthsRaw = $request->queryParam('min_months');
        $minMonths = is_numeric($minMonthsRaw) ? (int) $minMonthsRaw : null;
        $onlyDrop = (string) ($request->queryParam('drop') ?? '') === '1';

        $report = $this->radar->scan([
            'severity' => $severity !== '' ? $severity : null,
            'min_months' => $minMonths,
            'only_traffic_drop' => $onlyDrop,
            'limit' => 100,
        ]);

        if ($request->wantsJson) {
            return Response::json([
                'summary' => $report['summary'],
                'settings' => $report['settings'],
                'items' => array_map(
                    static fn(DecayCandidate $c): array => $c->toArray(),
                    $report['items'],
                ),
            ]);
        }

        $adminBase = $this->config->adminPath;
        $baseUrl = $adminBase . '/content-decay';
        $csrf = $this->session->csrfToken;

        $summary = $report['summary'];
        $settings = $report['settings'];
        $urgentCount = $summary['critical_count'] + $summary['high_count'];

        $items = $report['items'];
        $windowDays = (int) $settings['decay_traffic_window_days'];

        $settingsCard = '';
        if ($this->authz->can($user, 'settings.manage')) {
            $settingsCard = $this->view->template('decay/index-settings-card', compact('baseUrl', 'csrf', 'settings'));
        }

        $analyticsEnabled = $this->modules?->enabled('analytics') ?? true;
        $content = $this->view->template('decay/index', compact('adminBase', 'analyticsEnabled', 'baseUrl', 'items', 'report', 'settings', 'settingsCard', 'summary', 'urgentCount', 'windowDays'));

        return $this->view->render('İçerik Tazeliği Radarı', $content, $user, [
            'activeNav' => 'decay',
        ]);
    }

    public function refreshPost(Request $request): Response
    {
        $postId = (int) $request->routeParam('id', 0);
        $ok = $this->radar->markAsRefreshed($postId);

        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Yazı bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'post.mark_refreshed', 'post', $postId, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'post_id' => $postId]);
        }

        $this->session->flash('success', 'Yazı güncel olarak işaretlendi; önbellek ve sitemap lastmod yenilendi.');

        return Response::redirect($this->config->adminPath . '/content-decay', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        $this->radar->saveSettings($request->allInput());

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'settings' => $this->radar->settingsSummary()]);
        }

        $this->session->flash('success', 'İçerik Tazeliği Radarı eşikleri güncellendi.');

        return Response::redirect($this->config->adminPath . '/content-decay', HttpStatus::SEE_OTHER);
    }
}
