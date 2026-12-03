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

        return $this->view->page('Kullanıcılar', 'users/index', [
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'currentUser' => $user,
            'defaultLocale' => $this->config->defaultLocale,
            'items' => $items,
            'roles' => UserRole::cases(),
        ], $user, [
            'activeNav' => 'users',
            'pageLead' => 'Yönetici, editör ve yazar hesaplarını yönetin; iki adımlı doğrulama durumunu izleyin.',
        ]);
    }

    public function createForm(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        return $this->view->page('Yeni kullanıcı', 'users/form', [
            'stepupBanner' => $this->view->stepupBanner($this->auth, $this->config->adminPath . '/users/create', 'Kullanıcı oluşturmak için'),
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
        ]);
    }

    public function store(Request $request): Response
    {
        $actor = $this->auth->user();
        if ($actor === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        // Creating an account or changing a role/password hands out access: re-authenticate first.
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/users/create', 'Kullanıcı oluşturma')) !== null) {
            return $blocked;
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

    public function editForm(Request $request): Response
    {
        $actor = $this->auth->user();
        if ($actor === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $id = (int) $request->routeParam('id', 0);
        $item = $this->users->findById($id);
        if ($item === null) {
            $this->session->flash('error', 'Kullanıcı bulunamadı.');
            return Response::redirect($this->config->adminPath . '/users', HttpStatus::SEE_OTHER);
        }

        return $this->view->page('Kullanıcıyı düzenle', 'users/form', [
            'stepupBanner' => $this->view->stepupBanner($this->auth, $this->config->adminPath . '/users/' . $id . '/edit', 'Kullanıcı bilgilerini kaydetmek için'),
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
        ]);
    }

    public function update(Request $request): Response
    {
        $actor = $this->auth->user();
        if ($actor === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        // Creating an account or changing a role/password hands out access: re-authenticate first.
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/users/' . (int) $request->routeParam('id', 0) . '/edit', 'Kullanıcı düzenleme')) !== null) {
            return $blocked;
        }

        $id = (int) $request->routeParam('id', 0);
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
            $this->cache->purgeTags(['author:' . $id, 'posts', 'sitemap']);
            if ($id === $actor->id) {
                $this->auth->resetCache();
            }

            $this->auth->recordAudit($actor->id, 'user.updated', 'user', $id, [
                'role' => $payload['role'],
                'password_changed' => $newPassword !== '',
            ], $request->ip);
            if ($newPassword !== '') {
                $this->auth->revokeAllUserSessions($id, $request->ip, 'auth.sessions_revoked_password_change', keepCurrent: $id === $actor->id);
            }

            $this->session->flash('success', 'Kullanıcı bilgileri güncellendi.');
            return Response::redirect($adminBase . '/users/' . $id . '/edit', HttpStatus::SEE_OTHER);
        } catch (\Throwable $e) {
            $this->session->flash('error', $e->getMessage());
            return Response::redirect($adminBase . '/users/' . $id . '/edit', HttpStatus::SEE_OTHER);
        }
    }

    public function delete(Request $request): Response
    {
        $actor = $this->auth->user();
        if ($actor === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        if (($stepUp = $this->auth->enforceStepUp($request, $this->config->adminPath . '/users', 'Kullanıcı silme')) !== null) {
            return $stepUp;
        }

        $id = (int) $request->routeParam('id', 0);
        $adminBase = $this->config->adminPath;

        if ($id === $actor->id) {
            $this->session->flash('error', 'Aktif oturumdaki kendi hesabınızı silemezsiniz.');
            return Response::redirect($adminBase . '/users', HttpStatus::SEE_OTHER);
        }

        try {
            $this->auth->revokeAllUserSessions($id, $request->ip, 'user.deleted_sessions_revoked');
            $this->users->delete($id, $actor->id);
            $this->cache->purgeTags(['author:' . $id, 'posts', 'sitemap']);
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

        return $this->view->page('Profilim', 'profile/index', [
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
        $newEmail = trim((string) ($request->input('email') ?? ''));
        $currentEmail = trim((string) ($this->users->findById($user->id)['email'] ?? ''));
        $emailChanged = mb_strtolower($newEmail) !== mb_strtolower($currentEmail);

        // A new e-mail address takes over password resets, so it needs the current password
        // (or a 2FA code): a stolen session alone must not be enough to take the account.
        if ($emailChanged) {
            $denied = $this->auth->enforceStepUp($request, $adminBase . '/profile', 'E-posta adresi değişikliği');
            if ($denied !== null) {
                return $denied;
            }
        }

        try {
            $this->users->update($user->id, [
                'email' => $newEmail,
                'display_name' => (string) ($request->input('display_name') ?? ''),
                'author_slug' => (string) ($request->input('author_slug') ?? ''),
                'avatar_url' => (string) ($request->input('avatar_url') ?? ''),
                'bio' => (string) ($request->input('bio') ?? ''),
                'social_links' => (string) ($request->input('social_links') ?? ''),
            ]);

            $this->cache->purgeTags(['author:' . $user->id, 'posts', 'sitemap']);
            $this->auth->resetCache();
            $this->auth->recordAudit($user->id, 'profile.updated', 'user', $user->id, $emailChanged ? [
                'email_changed' => true,
                'previous_email' => $currentEmail,
            ] : [], $request->ip);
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
            $this->auth->revokeAllUserSessions($user->id, $request->ip, 'auth.sessions_revoked_password_change', keepCurrent: true);
            $this->session->flash('success', 'Şifreniz güncellendi; diğer cihazlardaki oturumlar kapatıldı.');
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
