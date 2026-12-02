<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Auth\PasswordResetService;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Session;

/**
 * Handles Admin Panel login, graduated IP rate limiting, RFC 6238 2FA verification, and logout.
 */
final class AuthController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Security $security,
        private readonly ?PasswordResetService $passwordReset = null,
    ) {}

    public function showLogin(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect($this->config->adminPath, HttpStatus::FOUND);
        }

        if ($request->queryParam('logged_out') === '1' && !$this->session->hasFlash('success')) {
            $this->session->flash('success', 'Oturumunuz güvenle kapatıldı.');
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::SEE_OTHER);
        }

        return $this->view->renderLogin();
    }

    public function login(Request $request): Response
    {
        if ($this->auth->check()) {
            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'redirect' => $this->config->adminPath]);
            }
            return Response::redirect($this->config->adminPath, HttpStatus::SEE_OTHER);
        }

        $ip = $request->ip;
        $identifier = trim((string) ($request->input('identifier') ?? ''));
        $limit = $this->security->checkLoginThrottle($identifier, $ip);
        if (!$limit['allowed']) {
            $mins = max(1, (int) ceil($limit['retry_after'] / 60));
            $msg = sprintf('Çok fazla hatalı giriş denemesi. Lütfen %d dakika sonra tekrar deneyin.', $mins);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => false,
                    'error' => $msg,
                    'retry_after' => $limit['retry_after'],
                    'scope' => $limit['scope'],
                ], HttpStatus::TOO_MANY_REQUESTS)->withHeader('Retry-After', (string) $limit['retry_after']);
            }

            return $this->view->renderLogin($identifier, $msg)
                ->withStatus(HttpStatus::TOO_MANY_REQUESTS)
                ->withHeader('Retry-After', (string) $limit['retry_after']);
        }

        $password = (string) ($request->input('password') ?? '');

        $result = $this->auth->attempt($identifier, $password, $ip);

        if (!empty($result['requires_2fa'])) {
            $this->session->set('_2fa_identifier', $identifier);
            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'requires_2fa' => true,
                    'redirect' => $this->config->adminPath . '/2fa',
                ]);
            }

            return Response::redirect($this->config->adminPath . '/2fa', HttpStatus::SEE_OTHER);
        }

        if ($result['ok']) {
            $this->security->clearLoginThrottle($identifier, $ip);
            $user = $result['user'];
            $this->session->flash('success', sprintf('Hoş geldiniz, %s.', $user->displayName));

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'redirect' => $this->config->adminPath,
                    'user' => [
                        'id' => $user->id,
                        'username' => $user->username,
                        'display_name' => $user->displayName,
                        'role' => $user->role->value,
                    ],
                ]);
            }

            return Response::redirect($this->config->adminPath, HttpStatus::SEE_OTHER);
        }

        $hit = $this->security->hitLoginThrottle($identifier, $ip);
        $errorMsg = $result['error'] ?? 'Giriş başarısız.';

        if (!$hit['allowed']) {
            $mins = max(1, (int) ceil($hit['retry_after'] / 60));
            $errorMsg = sprintf('Çok fazla hatalı giriş denemesi (%s). Lütfen %d dakika bekleyin.', $hit['scope'], $mins);
            $status = HttpStatus::TOO_MANY_REQUESTS;
        } else {
            $status = HttpStatus::UNPROCESSABLE_ENTITY;
        }

        if ($request->wantsJson) {
            $res = Response::json(['ok' => false, 'error' => $errorMsg], $status);
            return $hit['retry_after'] > 0 ? $res->withHeader('Retry-After', (string) $hit['retry_after']) : $res;
        }

        $res = $this->view->renderLogin($identifier, $errorMsg)->withStatus($status);

        return $hit['retry_after'] > 0 ? $res->withHeader('Retry-After', (string) $hit['retry_after']) : $res;
    }

    public function showTwoFactor(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect($this->config->adminPath, HttpStatus::FOUND);
        }

        if ($this->auth->pendingTwoFactorUserId() === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        return $this->view->renderTwoFactorChallenge();
    }

    public function verifyTwoFactor(Request $request): Response
    {
        $pendingUserId = $this->auth->pendingTwoFactorUserId();
        if ($pendingUserId === null) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => '2FA oturumu süresi doldu.'], HttpStatus::UNAUTHORIZED);
            }
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $ip = $request->ip;
        $accountKey = 'uid:' . $pendingUserId;
        $limit = $this->security->checkLoginThrottle($accountKey, $ip);
        if (!$limit['allowed']) {
            $msg = 'Çok fazla hatalı 2FA denemesi. Lütfen daha sonra tekrar deneyin.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $msg], HttpStatus::TOO_MANY_REQUESTS)
                    ->withHeader('Retry-After', (string) $limit['retry_after']);
            }
            return $this->view->renderTwoFactorChallenge($msg)
                ->withStatus(HttpStatus::TOO_MANY_REQUESTS)
                ->withHeader('Retry-After', (string) $limit['retry_after']);
        }

        $code = trim((string) ($request->input('code') ?? ''));
        $totpPassed = $this->security->verifyUserTotp($pendingUserId, $code);
        $usedRecovery = false;
        if (!$totpPassed) {
            $usedRecovery = $this->security->verifyAndConsumeRecoveryCode($pendingUserId, $code);
        }

        if (!$totpPassed && !$usedRecovery) {
            $hit = $this->security->hitLoginThrottle($accountKey, $ip);
            $this->auth->recordAudit($pendingUserId, 'auth.2fa_failed', 'user', $pendingUserId, [], $ip);
            $err = 'Doğrulama veya kurtarma kodu geçersiz. Lütfen kontrol edip tekrar deneyin.';
            $status = HttpStatus::UNPROCESSABLE_ENTITY;

            if (!$hit['allowed']) {
                $mins = max(1, (int) ceil($hit['retry_after'] / 60));
                $err = sprintf('Çok fazla hatalı 2FA denemesi (%s). Lütfen %d dakika bekleyin.', $hit['scope'], $mins);
                $status = HttpStatus::TOO_MANY_REQUESTS;
            }

            if ($request->wantsJson) {
                $res = Response::json(['ok' => false, 'error' => $err], $status);
                return $hit['retry_after'] > 0 ? $res->withHeader('Retry-After', (string) $hit['retry_after']) : $res;
            }

            $res = $this->view->renderTwoFactorChallenge($err)->withStatus($status);
            return $hit['retry_after'] > 0 ? $res->withHeader('Retry-After', (string) $hit['retry_after']) : $res;
        }

        $storedIdentifier = (string) $this->session->get('_2fa_identifier', '');
        $this->session->remove('_2fa_identifier');
        $user = $this->auth->completeTwoFactorLogin($pendingUserId, $ip);
        $this->security->clearLoginThrottle($accountKey, $ip);
        if ($storedIdentifier !== '') {
            $this->security->clearLoginThrottle($storedIdentifier, $ip);
        }
        if ($usedRecovery && $user !== null) {
            $this->auth->recordAudit($user->id, 'auth.2fa_recovery_used', 'user', $user->id, [], $ip);
        }

        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $this->session->flash('success', sprintf('2FA doğrulandı. Hoş geldiniz, %s.', $user->displayName));

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'redirect' => $this->config->adminPath]);
        }

        return Response::redirect($this->config->adminPath, HttpStatus::SEE_OTHER);
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout($request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'redirect' => $this->config->adminPath . '/login']);
        }

        return Response::redirect($this->config->adminPath . '/login?logged_out=1', HttpStatus::SEE_OTHER);
    }

    public function showForgotPassword(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect($this->config->adminPath, HttpStatus::FOUND);
        }

        return $this->view->renderForgotPassword();
    }

    public function requestPasswordReset(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect($this->config->adminPath, HttpStatus::FOUND);
        }

        $email = strtolower(trim((string) ($request->input('email') ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $msg = 'Lütfen geçerli bir e-posta adresi girin.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $msg], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            return $this->view->renderForgotPassword(null, $msg)->withStatus(HttpStatus::UNPROCESSABLE_ENTITY);
        }

        $limit = $this->security->consumeWindowLimit('pw_reset_req', $request->ip, 5, 900);
        if (!$limit['allowed']) {
            $msg = 'Çok fazla şifre sıfırlama isteği gönderildi. Lütfen biraz bekleyin.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $msg], HttpStatus::TOO_MANY_REQUESTS)
                    ->withHeader('Retry-After', (string) max(60, $limit['retry_after']));
            }
            return $this->view->renderForgotPassword(null, $msg)->withStatus(HttpStatus::TOO_MANY_REQUESTS);
        }

        if ($this->passwordReset !== null) {
            $this->passwordReset->requestReset($email, $request->ip);
        }

        // Hesap varlığını sızdırmamak için her zaman aynı genel onay mesajını göster
        $notice = 'Eğer bu e-posta adresine kayıtlı bir hesap varsa, tek kullanımlık şifre sıfırlama bağlantısı gönderildi.';
        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'message' => $notice]);
        }

        return $this->view->renderForgotPassword($notice);
    }

    public function showResetPassword(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect($this->config->adminPath, HttpStatus::FOUND);
        }

        $uid = (int) ($request->queryParam('uid') ?? 0);
        $token = trim((string) ($request->queryParam('token') ?? ''));
        $error = ($uid <= 0 || $token === '') ? 'Geçersiz veya eksik şifre sıfırlama bağlantısı.' : null;

        return $this->view->renderResetPassword($uid, $token, $error);
    }

    public function completePasswordReset(Request $request): Response
    {
        if ($this->auth->check()) {
            return Response::redirect($this->config->adminPath, HttpStatus::FOUND);
        }

        $uid = (int) ($request->input('uid') ?? 0);
        $token = trim((string) ($request->input('token') ?? ''));
        $password = (string) ($request->input('password') ?? '');
        $confirm = (string) ($request->input('password_confirm') ?? '');

        if ($uid <= 0 || $token === '') {
            $err = 'Geçersiz veya eksik şifre sıfırlama belirteci.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            return $this->view->renderResetPassword($uid, $token, $err)->withStatus(HttpStatus::UNPROCESSABLE_ENTITY);
        }

        if ($password === '' || $password !== $confirm) {
            $err = 'Yeni şifre ve tekrarı eşleşmiyor.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            return $this->view->renderResetPassword($uid, $token, $err)->withStatus(HttpStatus::UNPROCESSABLE_ENTITY);
        }

        if ($this->passwordReset === null) {
            $err = 'Şifre sıfırlama servisi şu anda kullanılamıyor.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::SERVICE_UNAVAILABLE);
            }
            return $this->view->renderResetPassword($uid, $token, $err)->withStatus(HttpStatus::SERVICE_UNAVAILABLE);
        }

        $res = $this->passwordReset->completeReset($uid, $token, $password, $request->ip);
        if (!$res['ok']) {
            $err = (string) ($res['error'] ?? 'Şifre sıfırlama başarısız.');
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            return $this->view->renderResetPassword($uid, $token, $err)->withStatus(HttpStatus::UNPROCESSABLE_ENTITY);
        }

        $this->session->flash('success', 'Şifreniz başarıyla güncellendi. Yeni şifrenizle giriş yapabilirsiniz.');
        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'redirect' => $this->config->adminPath . '/login']);
        }

        return Response::redirect($this->config->adminPath . '/login', HttpStatus::SEE_OTHER);
    }
}
