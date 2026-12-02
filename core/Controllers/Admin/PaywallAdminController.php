<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Content\ContentLocker;
use Core\Enums\HttpStatus;
use Core\Enums\LockType;
use Core\Request;
use Core\Response;
use Core\Session;
use InvalidArgumentException;

/**
 * Admin Panel controller for Content Lock (Lead Capture & Paywall) settings,
 * locked posts overview, and captured email leads.
 */
final class PaywallAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly ContentLocker $locker,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $stats = $this->locker->stats();
        $settings = $this->locker->settingsSummary();
        $lockedPosts = $this->locker->listLockedPosts(50);
        $leads = $this->locker->listLeads(50);

        if ($request->wantsJson) {
            return Response::json([
                'stats' => $stats,
                'settings' => $settings,
                'locked_posts' => $lockedPosts,
                'leads' => $leads,
            ]);
        }

        $adminBase = $this->config->adminPath;
        $baseUrl = $adminBase . '/paywall';
        $csrf = $this->session->csrfToken;

        $enabledChecked = !empty($settings['paywall_enabled']) ? ' checked' : '';
        $previewPara = (int) $settings['paywall_preview_paragraphs'];
        $cookieDays = (int) $settings['paywall_cookie_days'];

        $lockedRows = [];
        foreach ($lockedPosts as $p) {
            $lt = LockType::fromString((string) ($p['lock_type'] ?? 'none'));
            $seg = (($p['type'] ?? 'post') === 'page') ? 'pages' : 'posts';
            $lockedRows[] = [
                'title' => (string) $p['title'],
                'public_url' => '/' . (string) $p['lang'] . '/' . (string) $p['slug'],
                'lock_class' => $lt->badgeClass(),
                'lock_label' => $lt->shortLabel(),
                'status' => (string) ($p['status'] ?? 'draft'),
                'edit_url' => $adminBase . '/' . $seg . '/' . (int) $p['id'] . '/edit',
            ];
        }

        $content = $this->view->template('paywall/index', compact('baseUrl', 'cookieDays', 'csrf', 'enabledChecked', 'leads', 'lockedPosts', 'lockedRows', 'previewPara', 'settings', 'stats'));

        return $this->view->render('İçerik Kilidi (Lead & Paywall)', $content, $user, [
            'activeNav' => 'paywall',
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        try {
            $this->locker->saveSettings($request->allInput());
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'paywall.settings', 'settings', null, $this->locker->settingsSummary(), $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'settings' => $this->locker->settingsSummary()]);
            }

            $this->session->flash('success', 'İçerik kilidi (Paywall) ayarları kaydedildi ve önbellek temizlendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/paywall', HttpStatus::SEE_OTHER);
    }

    public function deleteLead(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $deleted = $this->locker->deleteLead($id);

        if (!$deleted) {
            return Response::error(HttpStatus::NOT_FOUND, 'Abone kaydı bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'paywall.lead_delete', 'newsletter_subscriber', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'E-posta kaydı silindi.');

        return Response::redirect($this->config->adminPath . '/paywall', HttpStatus::SEE_OTHER);
    }
}
