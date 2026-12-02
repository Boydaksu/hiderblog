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

        $e = static fn(string $v): string => Response::escape($v);
        $adminBase = $this->config->adminPath;
        $baseUrl = $adminBase . '/content-decay';
        $csrf = $this->session->csrfToken;

        $summary = $report['summary'];
        $settings = $report['settings'];
        $urgentCount = $summary['critical_count'] + $summary['high_count'];

        $tableHtml = $this->renderRadarTable($report['items'], $adminBase, $baseUrl, $csrf, $settings['decay_traffic_window_days']);

        $settingsCard = '';
        if ($this->authz->can($user, 'settings.manage')) {
            $settingsCard = $this->view->template('decay/index-settings-card', compact('baseUrl', 'csrf', 'settings'));
        }

        $analyticsEnabled = $this->modules?->enabled('analytics') ?? true;
        $analyticsNotice = $analyticsEnabled
            ? ''
            : '<div class="alert alert-warn" role="status"><span><strong>Bilgi:</strong> Çerezsiz Analitik modülü kapalı olduğu için trafik düşüşü sinyalleri hesaplanamıyor; tarama yalnızca içerik yaşına göre çalışır.</span></div>';

        $content = $this->view->template('decay/index', compact('analyticsNotice', 'baseUrl', 'report', 'settings', 'settingsCard', 'summary', 'tableHtml', 'urgentCount'));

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

    /**
     * @param list<DecayCandidate> $items
     */
    private function renderRadarTable(
        array $items,
        string $adminBase,
        string $baseUrl,
        string $csrf,
        int $windowDays,
    ): string {
        if ($items === []) {
            return '<div class="empty-state">Harika! Seçilen kriterlerde tazelik kaybı veya trafik düşüşü gösteren yazı bulunmuyor.</div>';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $rows = '';

        foreach ($items as $item) {
            $trendBadge = $item->isTrafficDropping
                ? 'badge-err'
                : ($item->trafficDeltaPercent !== null && $item->trafficDeltaPercent > 0 ? 'badge-ok' : 'badge-neutral');

            $reasonsHtml = '<ul style="margin:.3rem 0 0;padding-left:1.1rem;font-size:.82rem;color:var(--fg-muted)">';
            foreach ($item->reasons as $reason) {
                $reasonsHtml .= '<li>' . $e($reason) . '</li>';
            }
            $reasonsHtml .= '</ul>';

            $ageText = $item->monthsSinceUpdate >= 1
                ? $item->monthsSinceUpdate . ' ay (' . $item->daysSinceUpdate . ' gün)'
                : $item->daysSinceUpdate . ' gün';

            $rows .= sprintf(
                '<tr>'
                . '<td><a href="%s"><strong>%s</strong></a><div class="sub-path"><code>%s</code> &bull; %s</div>%s</td>'
                . '<td><strong>%s</strong><div class="sub-path">%s</div></td>'
                . '<td><span class="badge %s">%s</span><div class="sub-path">%d &rarr; %d (%dg)</div></td>'
                . '<td><span class="badge %s">%d / 100</span><div class="sub-path">%s</div></td>'
                . '<td><div class="row-actions">'
                . '<a href="%s" class="btn btn-primary btn-sm">Güncelle</a>'
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-ghost btn-sm">Güncel İşaretle</button></form>'
                . '</div></td>'
                . '</tr>',
                $e($adminBase . '/posts/' . $item->postId . '/edit'),
                $e($item->title),
                $e($item->publicPath),
                $e($item->authorName),
                $reasonsHtml,
                $e($ageText),
                $e(substr($item->updatedAt, 0, 10)),
                $trendBadge,
                $e($item->trafficTrendLabel),
                $item->previousViews,
                $item->recentViews,
                $windowDays,
                $e($item->severity->badgeClass()),
                $item->decayScore,
                $e($item->severity->label()),
                $e($adminBase . '/posts/' . $item->postId . '/edit'),
                $e($baseUrl . '/' . $item->postId . '/refresh'),
                $e($csrf),
            );
        }

        return '<div class="table-wrap"><table><thead><tr>'
            . '<th>Yazı &amp; Tespit Nedenleri</th><th>Son Güncelleme</th><th>Trafik Trendi</th><th>Risk Skoru</th><th>İşlemler</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }
}
