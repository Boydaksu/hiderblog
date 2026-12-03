<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationPolicy;
use Core\Security\TransactionalMailer;
use Core\Session;
use Modules\Contact\ContactManager;

/**
 * Admin panel inbox and notification settings for the Contact module.
 */
final class ContactAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly ContactManager $contacts,
        private readonly AuthorizationPolicy $authz,
        private readonly ?TransactionalMailer $mailer = null,
        private readonly ?Cache $cache = null,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $status = trim((string) $request->queryParam('status', ''));
        $activeStatus = in_array($status, ContactManager::ALLOWED_STATUSES, true) ? $status : null;
        $search = trim((string) $request->queryParam('q', ''));
        $page = max(1, (int) $request->queryParam('page', 1));

        $listing = $this->contacts->list($activeStatus, $search, $page, 25);
        $counts = $this->contacts->countsByStatus();
        $settings = $this->contacts->settings();

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'counts' => $counts,
                'listing' => $listing,
                'settings' => $settings,
            ]);
        }

        return $this->view->page('İletişim mesajları', 'contact/index', [
            'baseUrl' => $this->config->adminPath . '/contact',
            'csrf' => $this->session->csrfToken,
            'activeStatus' => $activeStatus ?? '',
            'search' => $search,
            'listing' => $listing,
            'counts' => $counts,
            'settings' => $settings,
            'canManageSettings' => $this->authz->can($user, 'settings.manage'),
            'mailStatus' => $this->mailer?->deliveryStatus(),
        ], $user, ['activeNav' => 'contact']);
    }

    public function updateStatus(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $status = trim((string) $request->input('status', ''));

        if (!$this->contacts->updateStatus($id, $status)) {
            $this->session->flash('error', 'Geçersiz durum veya mesaj bulunamadı.');
        } else {
            $actor = $this->auth->user();
            $this->auth->recordAudit($actor?->id, 'contact.status', 'contact_message', $id, ['status' => $status], $request->ip);
            $this->session->flash('success', 'Mesaj durumu güncellendi.');
        }

        return Response::redirect($this->config->adminPath . '/contact', HttpStatus::SEE_OTHER);
    }

    public function destroy(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        if ($this->contacts->delete($id)) {
            $actor = $this->auth->user();
            $this->auth->recordAudit($actor?->id, 'contact.delete', 'contact_message', $id, [], $request->ip);
            $this->session->flash('success', 'İletişim mesajı silindi.');
        } else {
            $this->session->flash('error', 'Mesaj bulunamadı.');
        }

        return Response::redirect($this->config->adminPath . '/contact', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        $this->contacts->saveSettings($request->allInput());
        $this->cache?->purgeAll();
        $actor = $this->auth->user();
        $this->auth->recordAudit($actor?->id, 'contact.settings', 'settings', null, [], $request->ip);
        $this->session->flash('success', 'İletişim bildirim ayarları kaydedildi.');

        return Response::redirect($this->config->adminPath . '/contact', HttpStatus::SEE_OTHER);
    }
}
