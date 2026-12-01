<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Content\CommentEngine;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use Modules\Analytics\AnalyticsEngine;

/**
 * Admin controllers for Cookieless Analytics Dashboard and Spam-Protected Comment Moderation.
 */
final class EngagementAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly AnalyticsEngine $analytics,
        private readonly CommentEngine $comments,
    ) {}

    public function analyticsIndex(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $rawDays = (int) ($request->queryParam('days') ?? 30);
        $days = in_array($rawDays, [7, 14, 30, 90], true) ? $rawDays : 30;

        $summary = $this->analytics->summary($days);
        $series = $this->analytics->dailySeries(min(14, $days));
        $topPages = $this->analytics->topPages($days, 12);

        if ($request->wantsJson) {
            return Response::json([
                'summary' => $summary,
                'daily_series' => $series,
                'top_pages' => $topPages,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $viewCounts = array_map(static fn(array $d): int => $d['views'], $series);
        $maxViews = $viewCounts !== [] ? max(1, ...$viewCounts) : 1;

        $barsHtml = '<div class="chart-bars" role="img" aria-label="Günlük görüntülenme grafiği">';
        foreach ($series as $point) {
            $pct = (int) round(($point['views'] / $maxViews) * 100);
            $label = substr($point['stat_date'], 5);
            $barsHtml .= sprintf(
                '<div class="chart-col" title="%s: %d görüntülenme, %d tekil">'
                . '<div class="chart-track"><div class="chart-fill" style="height:%d%%"></div></div>'
                . '<span class="chart-label">%s</span>'
                . '</div>',
                $e($point['stat_date']),
                $point['views'],
                $point['unique_visitors'],
                $pct,
                $e($label),
            );
        }
        $barsHtml .= '</div>';

        $topHtml = '';
        if ($topPages === []) {
            $topHtml = '<div class="empty-state">Seçilen dönemde henüz okuma verisi yok.</div>';
        } else {
            $rows = '';
            foreach ($topPages as $p) {
                $title = $p['post_title'] !== null ? $e($p['post_title']) : '<code>' . $e($p['path']) . '</code>';
                $rows .= sprintf(
                    '<tr><td><strong>%s</strong><div class="sub-path">%s</div></td><td><strong>%d</strong></td><td>%d</td><td>%d sn</td></tr>',
                    $title,
                    $e($p['path']),
                    $p['views'],
                    $p['unique_visitors'],
                    $p['avg_read_seconds'],
                );
            }
            $topHtml = '<div class="table-wrap"><table><thead><tr><th>Sayfa / Yazı</th><th>Görüntülenme</th><th>Tekil</th><th>Ort. Okuma</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $content = <<<HTML
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Toplam Görüntülenme ({$days}g)</span>
<span class="stat-value">{$summary['total_views']}</span>
<span class="stat-sub">KVKK/GDPR çerezsiz ölçüm</span>
</div>
<div class="stat-card">
<span class="stat-label">Tekil Ziyaretçi ({$days}g)</span>
<span class="stat-value">{$summary['unique_visitors']}</span>
<span class="stat-sub">Günlük döngülü anonim hash</span>
</div>
<div class="stat-card">
<span class="stat-label">Ortalama Okuma Süresi</span>
<span class="stat-value">{$summary['avg_read_seconds']} sn</span>
<span class="stat-sub">Aktif sekme süresi</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Son 14 Günlük Görüntülenme Trendi (Sıfır JS Grafik)</h2>
<span class="badge badge-ok">0 Çerez &bull; 0 Harici İzleyici</span>
</div>
{$barsHtml}
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">En Çok Okunan İçerikler</h2>
</div>
{$topHtml}
</section>
HTML;

        return $this->view->render('Çerezsiz Analitik', $content, $user, [
            'activeNav' => 'analytics',
        ]);
    }

    public function commentsIndex(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $statusFilter = trim((string) ($request->queryParam('status') ?? ''));
        $page = max(1, (int) ($request->queryParam('page') ?? 1));
        $listing = $this->comments->listModeration($statusFilter !== '' ? $statusFilter : null, $page, 25);

        if ($request->wantsJson) {
            return Response::json([
                'comments' => $listing,
                'turnstile_enabled' => $this->comments->isTurnstileEnabled,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/comments';
        $csrf = $this->session->csrfToken;

        $tableHtml = '';
        if ($listing['items'] === []) {
            $tableHtml = '<div class="empty-state">Bu filtrede yorum bulunmuyor.</div>';
        } else {
            $rows = '';
            foreach ($listing['items'] as $c) {
                $id = (int) $c['id'];
                $st = (string) ($c['status'] ?? 'pending');
                $badgeCls = match ($st) {
                    'approved' => 'badge-ok',
                    'spam' => 'badge-err',
                    default => 'badge-warn',
                };
                $rows .= sprintf(
                    '<tr><td><strong>%s</strong><div class="sub-path">%s</div></td>'
                    . '<td><div>%s</div><div class="sub-path">%s</div></td>'
                    . '<td><span class="badge %s">%s</span></td>'
                    . '<td><div class="row-actions">'
                    . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><input type="hidden" name="status" value="approved"><button type="submit" class="btn btn-ghost btn-sm">Onayla</button></form>'
                    . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><input type="hidden" name="status" value="spam"><button type="submit" class="btn btn-ghost btn-sm">Spam</button></form>'
                    . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                    . '</div></td></tr>',
                    $e((string) $c['author_name']),
                    $e((string) $c['author_email']),
                    nl2br($e((string) $c['content']), false),
                    $e((string) ($c['post_title'] ?? ('Yazı #' . $c['post_id']))),
                    $badgeCls,
                    $e($st),
                    $e($baseUrl . '/' . $id . '/status'),
                    $e($csrf),
                    $e($baseUrl . '/' . $id . '/status'),
                    $e($csrf),
                    $e($baseUrl . '/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $tableHtml = '<div class="table-wrap"><table><thead><tr><th>Yazar</th><th>Yorum &amp; Yazı</th><th>Durum</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $siteKey = $this->comments->turnstileSiteKey;
        $tsBadge = $this->comments->isTurnstileEnabled
            ? '<span class="badge badge-ok">Turnstile Aktif</span>'
            : '<span class="badge badge-neutral">Honeypot + Zamanlayıcı Aktif</span>';

        $content = <<<HTML
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yorum Moderasyonu ({$listing['total']})</h2>
<div class="chip-row">
<a href="{$e($baseUrl)}" class="btn btn-ghost btn-sm">Tümü</a>
<a href="{$e($baseUrl . '?status=pending')}" class="btn btn-ghost btn-sm">Bekleyen</a>
<a href="{$e($baseUrl . '?status=approved')}" class="btn btn-ghost btn-sm">Onaylı</a>
<a href="{$e($baseUrl . '?status=spam')}" class="btn btn-ghost btn-sm">Spam</a>
</div>
</div>
{$tableHtml}
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Cloudflare Turnstile &amp; Anti-Spam Kalkanı</h2>
{$tsBadge}
</div>
<form method="post" action="{$e($baseUrl . '/settings')}" class="grid-2">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="ts-site">Turnstile Site Key (Opsiyonel)</label>
<input id="ts-site" name="turnstile_site_key" type="text" value="{$e($siteKey)}" autocomplete="off">
</div>
<div class="field">
<label for="ts-secret">Turnstile Secret Key</label>
<input id="ts-secret" name="turnstile_secret_key" type="password" value="" placeholder="Değiştirmek için girin" autocomplete="new-password">
</div>
<div style="grid-column:1/-1">
<button type="submit" class="btn btn-primary">Anti-Spam Ayarlarını Kaydet</button>
</div>
</form>
</section>
HTML;

        return $this->view->render('Yorumlar', $content, $user, [
            'activeNav' => 'comments',
        ]);
    }

    public function updateCommentStatus(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $status = trim((string) ($request->input('status') ?? ''));

        $ok = $this->comments->setStatus($id, $status);
        if (!$ok) {
            return Response::error(HttpStatus::UNPROCESSABLE_ENTITY, 'Geçersiz yorum veya durum.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'comment.status_changed', 'comment', $id, ['status' => $status], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'id' => $id, 'status' => $status]);
        }

        $this->session->flash('success', 'Yorum durumu güncellendi.');

        return Response::redirect($this->config->adminPath . '/comments', HttpStatus::SEE_OTHER);
    }

    public function deleteComment(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $this->comments->delete($id);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'comment.delete', 'comment', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Yorum silindi.');

        return Response::redirect($this->config->adminPath . '/comments', HttpStatus::SEE_OTHER);
    }

    public function saveCommentSettings(Request $request): Response
    {
        $siteKey = trim((string) ($request->input('turnstile_site_key') ?? ''));
        $secretKey = trim((string) ($request->input('turnstile_secret_key') ?? ''));
        if ($secretKey === '' && $siteKey !== '') {
            $secretKey = $this->comments->turnstileSecretKey;
        }

        $this->comments->saveTurnstileSettings($siteKey, $secretKey);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'comment.settings', 'settings', null, [
            'turnstile_enabled' => $this->comments->isTurnstileEnabled,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'turnstile_enabled' => $this->comments->isTurnstileEnabled]);
        }

        $this->session->flash('success', 'Yorum anti-spam (Turnstile) ayarları güncellendi.');

        return Response::redirect($this->config->adminPath . '/comments', HttpStatus::SEE_OTHER);
    }
}
