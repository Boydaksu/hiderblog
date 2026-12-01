<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\MaintenanceMode;
use Core\Request;
use Core\Response;
use Core\Session;

/**
 * Admin Panel controller for SEO-Friendly Maintenance Mode (`503` + `Retry-After`)
 * and timed / single-use Secret Preview Links (`v3.0 Faz 9.3`).
 */
final class MaintenanceAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly MaintenanceMode $maintenance,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $status = $this->maintenance->status();

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'maintenance' => $status]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/maintenance';
        $csrf = $this->session->csrfToken;

        $isEnabled = (bool) $status['enabled'];
        $statusBadge = $isEnabled
            ? '<span class="badge badge-warn">Bakım Modu Aktif (503)</span>'
            : '<span class="badge badge-ok">Site Yayında (200)</span>';
        $enabledChecked = $isEnabled ? ' checked' : '';
        $allowAdminsChecked = !empty($status['allow_admins']) ? ' checked' : '';

        $previewStateBadge = match ($status['preview_state']) {
            'active' => '<span class="badge badge-ok">' . (!empty($status['preview_single_use']) ? 'Tek Kullanımlık Link Hazır' : 'Süreli Link Aktif') . '</span>',
            'consumed' => '<span class="badge badge-warn">Tek Kullanımlık Link Kullanıldı</span>',
            'expired' => '<span class="badge badge-err">Önizleme Süresi Doldu</span>',
            default => '<span class="badge badge-neutral">Aktif Önizleme Linki Yok</span>',
        };

        $previewBoxHtml = '';
        if (!empty($status['preview_active']) && is_string($status['preview_url']) && $status['preview_url'] !== '') {
            $expiresText = gmdate('Y-m-d H:i:s', (int) $status['preview_expires_at']) . ' UTC';
            $previewBoxHtml = $this->view->template('maintenance/index-preview-box-html', compact('expiresText', 'status'));
        }

        $__x0 = $this->view->nonceAttr();
        $content = $this->view->template('maintenance/index', compact('__x0', 'allowAdminsChecked', 'baseUrl', 'csrf', 'enabledChecked', 'previewBoxHtml', 'previewStateBadge', 'status', 'statusBadge'));

        return $this->view->render('Bakım Modu (503)', $content, $user, [
            'activeNav' => 'maintenance',
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        $this->maintenance->saveSettings($request->allInput());
        $status = $this->maintenance->status();

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'maintenance.settings', 'settings', null, [
            'enabled' => $status['enabled'],
            'retry_after' => $status['retry_after'],
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'maintenance' => $status]);
        }

        $this->session->flash(
            $status['enabled'] ? 'warning' : 'success',
            $status['enabled']
                ? 'Bakım modu etkinleştirildi (503 Service Unavailable) ve sayfa önbelleği temizlendi.'
                : 'Bakım modu kapatıldı, site normal yayına döndü.',
        );

        return Response::redirect($this->config->adminPath . '/maintenance', HttpStatus::SEE_OTHER);
    }

    public function toggle(Request $request): Response
    {
        $targetRaw = $request->input('enabled');
        $nextState = $targetRaw !== null
            ? ($targetRaw === '1' || $targetRaw === 'true' || $targetRaw === true)
            : !$this->maintenance->isEnabled;

        $this->maintenance->setEnabled($nextState);
        $status = $this->maintenance->status();

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'maintenance.toggle', 'settings', null, [
            'enabled' => $status['enabled'],
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'maintenance' => $status]);
        }

        $this->session->flash(
            $status['enabled'] ? 'warning' : 'success',
            $status['enabled'] ? 'Bakım modu açıldı (503).' : 'Bakım modu kapatıldı (200).',
        );

        return Response::redirect($this->config->adminPath . '/maintenance', HttpStatus::SEE_OTHER);
    }

    public function createPreviewToken(Request $request): Response
    {
        $ttl = (int) ($request->input('ttl_seconds') ?? 3600);
        $singleUse = !empty($request->input('single_use')) && (string) $request->input('single_use') !== '0';

        $created = $this->maintenance->createPreviewLink($ttl, $singleUse);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'maintenance.preview_created', 'settings', null, [
            'expires_at' => $created['expires_at'],
            'single_use' => $created['single_use'],
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'preview_url' => $created['url'],
                'expires_at' => $created['expires_at'],
                'single_use' => $created['single_use'],
                'maintenance' => $this->maintenance->status(),
            ]);
        }

        $this->session->flash('success', 'Yeni gizli önizleme linki oluşturuldu.');

        return Response::redirect($this->config->adminPath . '/maintenance', HttpStatus::SEE_OTHER);
    }

    public function revokePreview(Request $request): Response
    {
        $epoch = $this->maintenance->revokePreviewLinks();

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'maintenance.preview_revoked', 'settings', null, [
            'epoch' => $epoch,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'epoch' => $epoch, 'maintenance' => $this->maintenance->status()]);
        }

        $this->session->flash('success', 'Tüm gizli önizleme linkleri ve aktif önizleme oturumları iptal edildi.');

        return Response::redirect($this->config->adminPath . '/maintenance', HttpStatus::SEE_OTHER);
    }
}
