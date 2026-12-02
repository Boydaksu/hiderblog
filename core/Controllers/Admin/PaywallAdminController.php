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

        $e = static fn(string $v): string => Response::escape($v);
        $adminBase = $this->config->adminPath;
        $baseUrl = $adminBase . '/paywall';
        $csrf = $this->session->csrfToken;

        $enabledChecked = !empty($settings['paywall_enabled']) ? ' checked' : '';
        $previewPara = (int) $settings['paywall_preview_paragraphs'];
        $cookieDays = (int) $settings['paywall_cookie_days'];

        $lockedHtml = '';
        if ($lockedPosts === []) {
            $lockedHtml = '<div class="empty-state">Henüz kilitli yazı veya sayfa yok. Herhangi bir yazıyı düzenlerken sağ panelden <strong>E-Posta Kilidi</strong> veya <strong>Üyelik Duvarı</strong> seçebilirsiniz.</div>';
        } else {
            $rows = '';
            foreach ($lockedPosts as $p) {
                $lt = LockType::fromString((string) ($p['lock_type'] ?? 'none'));
                $seg = (($p['type'] ?? 'post') === 'page') ? 'pages' : 'posts';
                $publicUrl = '/' . (string) $p['lang'] . '/' . (string) $p['slug'];
                $rows .= sprintf(
                    '<tr>'
                    . '<td><strong>%s</strong><div class="sub-path"><code>%s</code></div></td>'
                    . '<td><span class="badge %s">%s</span></td>'
                    . '<td><span class="badge badge-neutral">%s</span></td>'
                    . '<td><div class="row-actions">'
                    . '<a href="%s" class="btn btn-ghost btn-sm">Düzenle</a>'
                    . '<a href="%s" target="_blank" rel="noopener" class="btn btn-ghost btn-sm">Görüntüle</a>'
                    . '</div></td></tr>',
                    $e((string) $p['title']),
                    $e($publicUrl),
                    $e($lt->badgeClass()),
                    $e($lt->shortLabel()),
                    $e((string) ($p['status'] ?? 'draft')),
                    $e($adminBase . '/' . $seg . '/' . (int) $p['id'] . '/edit'),
                    $e($publicUrl),
                );
            }
            $lockedHtml = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Başlık</th><th>Kilit Türü</th><th>Durum</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $leadsHtml = '';
        if ($leads === []) {
            $leadsHtml = '<div class="empty-state">Henüz kilit açarak kayıt olan e-posta adresi bulunmuyor.</div>';
        } else {
            $rows = '';
            foreach ($leads as $lead) {
                $id = (int) $lead['id'];
                $status = (string) ($lead['status'] ?? 'active');
                $badgeCls = match ($status) {
                    'active' => 'badge-ok',
                    'unsubscribed' => 'badge-err',
                    default => 'badge-warn',
                };
                $rows .= sprintf(
                    '<tr>'
                    . '<td><strong>%s</strong></td>'
                    . '<td><span class="badge %s">%s</span></td>'
                    . '<td><span class="sub-path">%s</span></td>'
                    . '<td><form method="post" action="%s" style="margin:0" data-confirm="Bu lead kaydını silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></td>'
                    . '</tr>',
                    $e((string) $lead['email']),
                    $badgeCls,
                    $e($status),
                    $e(substr((string) ($lead['created_at'] ?? ''), 0, 16)),
                    $e($baseUrl . '/leads/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $leadsHtml = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>E-Posta</th><th>Durum</th><th>Kayıt Tarihi</th><th>İşlem</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $content = $this->view->template('paywall/index', compact('baseUrl', 'cookieDays', 'csrf', 'enabledChecked', 'leads', 'leadsHtml', 'lockedHtml', 'lockedPosts', 'previewPara', 'settings', 'stats'));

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
