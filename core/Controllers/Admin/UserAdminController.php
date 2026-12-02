<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Auth\UserRepository;
use Core\Cache;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Enums\UserRole;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Security\QrSvg;
use Core\Security\Totp;
use Core\Session;

/**
 * Admin kullanıcı & rol yönetimi (/users/*) ile tüm oturum açmış kullanıcılar için profil (/profile/*).
 */
final class UserAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Security $security,
        private readonly UserRepository $users,
        private readonly Cache $cache,
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $items = $this->users->list();
        if ($request->wantsJson) {
            return Response::json(['items' => $items, 'total' => count($items)]);
        }

        return $this->view->page('Kullanıcılar & Roller', 'users/index', [
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'currentUser' => $user,
            'defaultLocale' => $this->config->defaultLocale,
            'items' => $items,
            'roles' => UserRole::cases(),
        ], $user, [
            'activeNav' => 'users',
            'pageLead' => 'Yönetici, editör ve yazar hesaplarını yönetin; iki adımlı doğrulama durumunu izleyin.',
            'actions' => '<a href="' . Response::escape($this->config->adminPath . '/users/create') . '" class="btn btn-primary">+ Yeni Kullanıcı</a>',
        ]);
    }

    public function createForm(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        return $this->view->page('Yeni Kullanıcı', 'users/form', [
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'currentUser' => $user,
            'item' => null,
            'isEdit' => false,
            'roles' => UserRole::cases(),
            'socialText' => '',
        ], $user, [
            'activeNav' => 'users',
            'pageLead' => 'Yeni yazar, editör veya yönetici hesabı oluşturun.',
            'actions' => '<a href="' . Response::escape($this->config->adminPath . '/users') . '" class="btn btn-ghost">&larr; Kullanıcılara Dön</a>',
        ]);
    }

    public function store(Request $request): Response
    {
        $actor = $this->auth->user();
        if ($actor === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $adminBase = $this->config->adminPath;

        try {
            $newId = $this->users->create([
                'username' => (string) ($request->input('username') ?? ''),
                'email' => (string) ($request->input('email') ?? ''),
                'password' => (string) ($request->input('password') ?? ''),
                'display_name' => (string) ($request->input('display_name') ?? ''),
                'role' => (string) ($request->input('role') ?? 'author'),
                'author_slug' => (string) ($request->input('author_slug') ?? ''),
                'avatar_url' => (string) ($request->input('avatar_url') ?? ''),
                'bio' => (string) ($request->input('bio') ?? ''),
                'social_links' => (string) ($request->input('social_links') ?? ''),
            ]);

            $this->auth->recordAudit($actor->id, 'user.created', 'user', $newId, [
                'role' => (string) ($request->input('role') ?? 'author'),
            ], $request->ip);

            $this->session->flash('success', 'Kullanıcı hesabı oluşturuldu.');
            return Response::redirect($adminBase . '/users', HttpStatus::SEE_OTHER);
        } catch (\Throwable $e) {
            $this->session->flash('error', $e->getMessage());
            return Response::redirect($adminBase . '/users/create', HttpStatus::SEE_OTHER);
        }
    }

    /**
     * @param array<string, string> $params
     */
    public function editForm(Request $request, array $params): Response
    {
        $actor = $this->auth->user();
        if ($actor === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $id = (int) ($params['id'] ?? 0);
        $item = $this->users->findById($id);
        if ($item === null) {
            $this->session->flash('error', 'Kullanıcı bulunamadı.');
            return Response::redirect($this->config->adminPath . '/users', HttpStatus::SEE_OTHER);
        }

        return $this->view->page('Kullanıcı Düzenle', 'users/form', [
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'currentUser' => $actor,
            'defaultLocale' => $this->config->defaultLocale,
            'item' => $item,
            'isEdit' => true,
            'roles' => UserRole::cases(),
            'socialText' => UserRepository::formatSocialLinksForTextarea((string) ($item['social_links'] ?? '')),
        ], $actor, [
            'activeNav' => 'users',
            'pageLead' => '@' . (string) ($item['username'] ?? '') . ' hesabını ve yazar profilini düzenleyin.',
            'actions' => '<a href="' . Response::escape($this->config->adminPath . '/users') . '" class="btn btn-ghost">&larr; Kullanıcılara Dön</a>',
        ]);
    }

    /**
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params): Response
    {
        $actor = $this->auth->user();
        if ($actor === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $id = (int) ($params['id'] ?? 0);
        $adminBase = $this->config->adminPath;

        try {
            $payload = [
                'username' => (string) ($request->input('username') ?? ''),
                'email' => (string) ($request->input('email') ?? ''),
                'display_name' => (string) ($request->input('display_name') ?? ''),
                'role' => (string) ($request->input('role') ?? 'author'),
                'author_slug' => (string) ($request->input('author_slug') ?? ''),
                'avatar_url' => (string) ($request->input('avatar_url') ?? ''),
                'bio' => (string) ($request->input('bio') ?? ''),
                'social_links' => (string) ($request->input('social_links') ?? ''),
            ];
            $newPassword = (string) ($request->input('password') ?? '');
            if ($newPassword !== '') {
                $payload['password'] = $newPassword;
            }

            $this->users->update($id, $payload);
            $this->cache->purgeTags(['author:' . $id]);
            if ($id === $actor->id) {
                $this->auth->resetCache();
            }

            $this->auth->recordAudit($actor->id, 'user.updated', 'user', $id, [
                'role' => $payload['role'],
                'password_changed' => $newPassword !== '',
            ], $request->ip);

            $this->session->flash('success', 'Kullanıcı bilgileri güncellendi.');
            return Response::redirect($adminBase . '/users/' . $id . '/edit', HttpStatus::SEE_OTHER);
        } catch (\Throwable $e) {
            $this->session->flash('error', $e->getMessage());
            return Response::redirect($adminBase . '/users/' . $id . '/edit', HttpStatus::SEE_OTHER);
        }
    }

    /**
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $actor = $this->auth->user();
        if ($actor === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $id = (int) ($params['id'] ?? 0);
        $adminBase = $this->config->adminPath;

        if ($id === $actor->id) {
            $this->session->flash('error', 'Aktif oturumdaki kendi hesabınızı silemezsiniz.');
            return Response::redirect($adminBase . '/users', HttpStatus::SEE_OTHER);
        }

        try {
            $this->auth->revokeAllUserSessions($id, $request->ip, 'user.deleted_sessions_revoked');
            $this->users->delete($id, $actor->id);
            $this->cache->purgeTags(['author:' . $id]);
            $this->auth->recordAudit($actor->id, 'user.deleted', 'user', $id, [
                'reassigned_posts_to' => $actor->id,
            ], $request->ip);
            $this->session->flash('success', 'Kullanıcı silindi ve yazıları hesabınıza aktarıldı.');
        } catch (\Throwable $e) {
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($adminBase . '/users', HttpStatus::SEE_OTHER);
    }

    public function profileIndex(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $record = $this->users->findById($user->id) ?? [];
        $totpSetup = null;
        if (!$user->totpEnabled) {
            $pendingSecret = $this->session->get('_pending_totp_secret');
            if (!is_string($pendingSecret) || strlen($pendingSecret) < 16) {
                $pendingSecret = Totp::generateSecret(32);
                $this->session->set('_pending_totp_secret', $pendingSecret);
            }
            $uri = Totp::provisioningUri($pendingSecret, $user->email, $this->config->appName);
            $totpSetup = [
                'secret' => $pendingSecret,
                'qr_svg' => QrSvg::render($uri, 180),
            ];
        }

        $recoveryCount = $user->totpEnabled ? $this->security->recoveryCodesRemainingCount($user->id) : 0;
        $newRecoveryCodes = $this->session->getFlash('new_recovery_codes');
        if (!is_array($newRecoveryCodes)) {
            $newRecoveryCodes = [];
        }

        return $this->view->page('Profilim & Hesap Güvenliği', 'profile/index', [
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'defaultLocale' => $this->config->defaultLocale,
            'user' => $user,
            'record' => $record,
            'socialText' => UserRepository::formatSocialLinksForTextarea((string) ($record['social_links'] ?? '')),
            'totpSetup' => $totpSetup,
            'recoveryCount' => $recoveryCount,
            'newRecoveryCodes' => $newRecoveryCodes,
        ], $user, [
            'activeNav' => 'profile',
            'pageLead' => 'Yazar biyografinizi, şifrenizi, 2FA kurulumunuzu ve aktif oturumlarınızı yönetin.',
        ]);
    }

    public function profileUpdate(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $adminBase = $this->config->adminPath;

        try {
            $this->users->update($user->id, [
                'email' => (string) ($request->input('email') ?? ''),
                'display_name' => (string) ($request->input('display_name') ?? ''),
                'author_slug' => (string) ($request->input('author_slug') ?? ''),
                'avatar_url' => (string) ($request->input('avatar_url') ?? ''),
                'bio' => (string) ($request->input('bio') ?? ''),
                'social_links' => (string) ($request->input('social_links') ?? ''),
            ]);

            $this->cache->purgeTags(['author:' . $user->id]);
            $this->auth->resetCache();
            $this->auth->recordAudit($user->id, 'profile.updated', 'user', $user->id, [], $request->ip);
            $this->session->flash('success', 'Profil bilgileriniz güncellendi.');
        } catch (\Throwable $e) {
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($adminBase . '/profile', HttpStatus::SEE_OTHER);
    }

    public function profilePassword(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $adminBase = $this->config->adminPath;
        $currentPassword = (string) ($request->input('current_password') ?? '');
        $newPassword = (string) ($request->input('new_password') ?? '');
        $confirmPassword = (string) ($request->input('new_password_confirm') ?? '');

        if (!$this->users->verifyPassword($user->id, $currentPassword)) {
            $this->session->flash('error', 'Mevcut şifreniz doğrulanamadı.');
            return Response::redirect($adminBase . '/profile', HttpStatus::SEE_OTHER);
        }

        if ($newPassword === '' || $newPassword !== $confirmPassword) {
            $this->session->flash('error', 'Yeni şifre ve tekrarı eşleşmiyor.');
            return Response::redirect($adminBase . '/profile', HttpStatus::SEE_OTHER);
        }

        try {
            $this->users->update($user->id, ['password' => $newPassword]);
            $this->auth->recordAudit($user->id, 'profile.password_changed', 'user', $user->id, [], $request->ip);
            $this->session->flash('success', 'Şifreniz başarıyla güncellendi.');
        } catch (\Throwable $e) {
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($adminBase . '/profile', HttpStatus::SEE_OTHER);
    }

    public function profileEnableTotp(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $secret = (string) $this->session->get('_pending_totp_secret', '');
        $code = trim((string) ($request->input('code') ?? ''));

        if ($secret === '' || !$this->security->enableUserTotp($user->id, $secret, $code)) {
            $this->session->flash('error', '6 haneli TOTP doğrulama kodu eşleşmedi. Lütfen tekrar deneyin.');
            return Response::redirect($this->config->adminPath . '/profile', HttpStatus::SEE_OTHER);
        }

        $this->session->remove('_pending_totp_secret');
        $recoveryCodes = $this->security->generateTotpRecoveryCodes($user->id, 8);
        $this->auth->recordAudit($user->id, 'profile.2fa_enabled', 'user', $user->id, [
            'recovery_codes_generated' => count($recoveryCodes),
        ], $request->ip);
        $this->session->flash('new_recovery_codes', $recoveryCodes);
        $this->session->flash('success', 'İki Adımlı Doğrulama (2FA) hesabınızda etkinleştirildi.');

        return Response::redirect($this->config->adminPath . '/profile', HttpStatus::SEE_OTHER);
    }

    public function profileDisableTotp(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $credential = trim((string) ($request->input('confirm_password') ?? $request->input('code') ?? ''));
        if ($credential === '' || !$this->auth->confirmStepUp($user, $credential, $request->ip, $this->security)) {
            $this->session->flash('error', '2FA korumasını kapatmak için mevcut şifrenizi veya aktif TOTP kodunuzu doğru girmelisiniz.');
            return Response::redirect($this->config->adminPath . '/profile', HttpStatus::SEE_OTHER);
        }

        $this->security->disableUserTotp($user->id);
        $this->auth->recordAudit($user->id, 'profile.2fa_disabled', 'user', $user->id, [], $request->ip);
        $this->session->flash('warning', 'İki Adımlı Doğrulama (2FA) hesabınızda devre dışı bırakıldı.');

        return Response::redirect($this->config->adminPath . '/profile', HttpStatus::SEE_OTHER);
    }

    public function profileRegenerateRecoveryCodes(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $credential = trim((string) ($request->input('confirm_password') ?? ''));
        if ($credential === '' || !$this->auth->confirmStepUp($user, $credential, $request->ip, $this->security)) {
            $this->session->flash('error', 'Kurtarma kodlarını yenilemek için mevcut şifreniz gereklidir.');
            return Response::redirect($this->config->adminPath . '/profile', HttpStatus::SEE_OTHER);
        }

        $codes = $this->security->generateTotpRecoveryCodes($user->id, 8);
        $this->auth->recordAudit($user->id, 'profile.2fa_recovery_regenerated', 'user', $user->id, ['count' => count($codes)], $request->ip);
        $this->session->flash('new_recovery_codes', $codes);
        $this->session->flash('success', 'Yeni 2FA kurtarma kodları oluşturuldu.');

        return Response::redirect($this->config->adminPath . '/profile', HttpStatus::SEE_OTHER);
    }
}
