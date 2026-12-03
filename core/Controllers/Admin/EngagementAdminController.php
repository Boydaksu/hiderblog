<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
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
        private readonly ?Cache $cache = null,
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

        $viewCounts = array_map(static fn(array $d): int => $d['views'], $series);
        $maxViews = $viewCounts !== [] ? max(1, ...$viewCounts) : 1;

        $content = $this->view->template('engagement/analytics-index', compact('days', 'maxViews', 'series', 'summary', 'topPages'));

        return $this->view->render('İstatistikler', $content, $user, [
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

        $baseUrl = $this->config->adminPath . '/comments';
        $csrf = $this->session->csrfToken;
        $siteKey = $this->comments->turnstileSiteKey;
        $turnstileEnabled = $this->comments->isTurnstileEnabled;

        $content = $this->view->template('engagement/comments-index', compact('baseUrl', 'csrf', 'listing', 'siteKey', 'statusFilter', 'turnstileEnabled'));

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
        $this->cache?->purgeAll();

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
