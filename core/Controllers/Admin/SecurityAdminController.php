<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Security\QrSvg;
use Core\Security\Totp;
use Core\Session;

/**
 * Admin Security Shield panel: TOTP 2FA (local SVG QR), Core File Integrity Monitor,
 * CSP/HSTS/X-Frame-Options headers, and Rate Limiting diagnostics.
 */
final class SecurityAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Security $security,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $integrity = $this->security->verifyIntegrity(autoInitIfMissing: true);
        $headers = $this->security->getHeaderSettings();

        // Prepare or reuse staged TOTP secret for 2FA enrollment when not yet enabled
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
                'uri' => $uri,
                'qr_svg' => QrSvg::render($uri, 196),
            ];
        }

        if ($request->wantsJson) {
            return Response::json([
                'totp_enabled' => $user->totpEnabled,
                'integrity' => $integrity,
                'headers' => $headers,
                'rate_limiter_backend' => $this->security->usesApcu ? 'apcu' : 'file',
                'admin_path' => $this->config->adminPath,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/security';
        $csrf = $this->session->csrfToken;

        // 1. 2FA Card HTML
        if ($user->totpEnabled) {
            $recoveryCount = $this->security->recoveryCodesRemainingCount($user->id);
            $newCodes = $this->session->getFlash('new_recovery_codes');
            $recoveryBanner = '';
            if (is_array($newCodes) && $newCodes !== []) {
                $codeItems = array_map(static fn(string $c): string => '<code>' . $e($c) . '</code>', $newCodes);
                $recoveryBanner = '<div class="alert alert-ok" style="flex-direction:column;align-items:stretch;gap:.5rem">'
                    . '<strong>Tek Kullanımlık Kurtarma Kodlarınız (Yalnızca Bir Kez Gösterilir — Güvenle Saklayın):</strong>'
                    . '<div style="display:flex;flex-wrap:wrap;gap:.5rem">' . implode(' ', $codeItems) . '</div></div>';
            }

            $totpHtml = $this->view->template('security/index-totp-html', compact('baseUrl', 'csrf', 'recoveryBanner', 'recoveryCount'));
        } else {
            $qrSvg = $totpSetup['qr_svg'] ?? '';
            $secret = $e((string) ($totpSetup['secret'] ?? ''));
            $totpHtml = $this->view->template('security/index-totp-html-2', compact('baseUrl', 'csrf', 'qrSvg', 'secret'));
        }

        // 2. Integrity Monitor Card HTML
        $integrityAlertHtml = '';
        if ($integrity['status'] === 'alert') {
            $details = [];
            foreach ($integrity['modified'] as $f) {
                $details[] = '<li><strong>Değiştirilmiş:</strong> <code>' . $e($f) . '</code></li>';
            }
            foreach ($integrity['added'] as $f) {
                $details[] = '<li><strong>Yeni Eklenmiş:</strong> <code>' . $e($f) . '</code></li>';
            }
            foreach ($integrity['removed'] as $f) {
                $details[] = '<li><strong>Silinmiş:</strong> <code>' . $e($f) . '</code></li>';
            }
            $integrityAlertHtml = '<div class="alert alert-err" role="alert"><div><strong>KIRMIZI ALARM: core/ dizininde yetkisiz dosya değişikliği tespit edildi!</strong><ul style="margin:.45rem 0 0;padding-left:1.2rem">' . implode('', $details) . '</ul></div></div>';
        } else {
            $integrityAlertHtml = sprintf(
                '<div class="alert alert-ok"><span>Tüm çekirdek PHP dosyaları (%d dosya) SHA-256 referans listesiyle birebir eşleşiyor.</span></div>',
                $integrity['total_files'],
            );
        }

        // 3. Headers Form HTML
        $sameSel = $headers['x_frame_options'] === 'SAMEORIGIN' ? ' selected' : '';
        $denySel = $headers['x_frame_options'] === 'DENY' ? ' selected' : '';
        $cspEnforceSel = $headers['csp_mode'] === 'enforce' ? ' selected' : '';
        $cspReportSel = $headers['csp_mode'] === 'report-only' ? ' selected' : '';
        $cspOffSel = $headers['csp_mode'] === 'off' ? ' selected' : '';
        $hstsChecked = $headers['hsts_enabled'] ? ' checked' : '';
        $hstsSubChecked = $headers['hsts_include_subdomains'] ? ' checked' : '';
        $rlBackend = $this->security->usesApcu ? 'APCu RAM (Ultra Hızlı)' : 'Dosya Tabanlı (storage/cache/ratelimit/)';

        $__x0 = $this->config->adminPath;
        $content = $this->view->template('security/index', compact('__x0', 'baseUrl', 'cspEnforceSel', 'cspOffSel', 'cspReportSel', 'csrf', 'denySel', 'headers', 'hstsChecked', 'hstsSubChecked', 'integrity', 'integrityAlertHtml', 'rlBackend', 'sameSel', 'totpHtml', 'user'));

        return $this->view->render('Güvenlik Kalkanı & 2FA', $content, $user, [
            'activeNav' => 'security',
        ]);
    }

    public function enableTotp(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $secret = (string) $this->session->get('_pending_totp_secret', '');
        $code = trim((string) ($request->input('code') ?? ''));

        if ($secret === '' || !$this->security->enableUserTotp($user->id, $secret, $code)) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => 'Geçersiz 6 haneli doğrulama kodu.'], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', '6 haneli TOTP doğrulama kodu eşleşmedi. Lütfen tekrar deneyin.');
            return Response::redirect($this->config->adminPath . '/security', HttpStatus::SEE_OTHER);
        }

        $this->session->remove('_pending_totp_secret');
        $recoveryCodes = $this->security->generateTotpRecoveryCodes($user->id, 8);
        $this->auth->recordAudit($user->id, 'security.2fa_enabled', 'user', $user->id, [
            'recovery_codes_generated' => count($recoveryCodes),
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'totp_enabled' => true,
                'recovery_codes' => $recoveryCodes,
            ]);
        }

        $this->session->flash('new_recovery_codes', $recoveryCodes);
        $this->session->flash('success', 'İki Adımlı Doğrulama (2FA) hesabınızda başarıyla etkinleştirildi.');

        return Response::redirect($this->config->adminPath . '/security', HttpStatus::SEE_OTHER);
    }

    public function disableTotp(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        // SEC-09: Mandatory fresh credential verification (password, TOTP, or recovery code) before disabling 2FA
        $credential = trim((string) ($request->input('confirm_password') ?? $request->input('code') ?? $request->input('stepup_credential') ?? ''));
        if ($credential === '' || !$this->auth->confirmStepUp($user, $credential, $request->ip, $this->security)) {
            $this->auth->recordAudit($user->id, 'security.2fa_disable_denied', 'user', $user->id, [], $request->ip);
            if ($request->wantsJson) {
                return Response::json([
                    'ok' => false,
                    'step_up_required' => true,
                    'error' => '2FA korumasını kapatmak için mevcut şifrenizi veya aktif 2FA kodunuzu yeniden doğrulamalısınız.',
                ], HttpStatus::FORBIDDEN);
            }
            $this->session->flash('error', '2FA korumasını kapatmak için mevcut şifrenizi doğru girmelisiniz.');
            return Response::redirect($this->config->adminPath . '/security', HttpStatus::SEE_OTHER);
        }

        $this->security->disableUserTotp($user->id);
        $this->auth->recordAudit($user->id, 'security.2fa_disabled', 'user', $user->id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'totp_enabled' => false]);
        }

        $this->session->flash('warning', 'İki Adımlı Doğrulama (2FA) devre dışı bırakıldı.');

        return Response::redirect($this->config->adminPath . '/security', HttpStatus::SEE_OTHER);
    }

    public function regenerateRecoveryCodes(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $credential = trim((string) ($request->input('confirm_password') ?? $request->input('stepup_credential') ?? ''));
        if (!$this->auth->confirmStepUp($user, $credential, $request->ip, $this->security)) {
            if ($request->wantsJson) {
                return Response::json([
                    'ok' => false,
                    'step_up_required' => true,
                    'error' => 'Kurtarma kodlarını yenilemek için yeniden kimlik doğrulama gereklidir.',
                ], HttpStatus::FORBIDDEN);
            }
            $this->session->flash('error', 'Kurtarma kodlarını yenilemek için mevcut şifreniz gereklidir.');
            return Response::redirect($this->config->adminPath . '/security', HttpStatus::SEE_OTHER);
        }

        $codes = $this->security->generateTotpRecoveryCodes($user->id, 8);
        $this->auth->recordAudit($user->id, 'security.2fa_recovery_regenerated', 'user', $user->id, [
            'count' => count($codes),
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'recovery_codes' => $codes]);
        }

        $this->session->flash('new_recovery_codes', $codes);
        $this->session->flash('success', 'Yeni 2FA kurtarma kodları oluşturuldu.');

        return Response::redirect($this->config->adminPath . '/security', HttpStatus::SEE_OTHER);
    }

    public function revokeSessions(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $removed = $this->auth->revokeAllUserSessions($user->id, $request->ip, 'security.sessions_revoked_all');

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'sessions_revoked' => $removed]);
        }

        return Response::redirect($this->config->adminPath . '/login?logged_out=1', HttpStatus::SEE_OTHER);
    }

    public function confirmStepUp(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $adminBase = $this->config->adminPath;
        $returnTo = trim((string) ($request->input('return_to') ?? ''));
        if (
            $returnTo === ''
            || !str_starts_with($returnTo, $adminBase)
            || str_starts_with($returnTo, '//')
            || str_contains($returnTo, '://')
            || preg_match('/[\r\n]/', $returnTo) === 1
        ) {
            $returnTo = $adminBase . '/security';
        }

        $credential = trim((string) (
            $request->input('stepup_credential')
            ?? $request->input('confirm_password')
            ?? $request->input('code')
            ?? ''
        ));

        $ok = $this->auth->confirmStepUp($user, $credential, $request->ip, $this->security);

        if ($request->wantsJson) {
            return Response::json([
                'ok' => $ok,
                'error' => $ok ? null : 'Kimlik doğrulaması başarısız. Şifrenizi veya 2FA kodunuzu kontrol edin.',
            ], $ok ? HttpStatus::OK : HttpStatus::FORBIDDEN);
        }

        if ($ok) {
            $this->session->flash('success', 'Kimlik doğrulandı. Kritik işlemler 10 dakika boyunca yetkilendirildi.');
        } else {
            $this->session->flash('error', 'Kimlik doğrulaması başarısız. Şifrenizi veya 2FA kodunuzu kontrol edin (çok fazla deneme geçici kilide neden olur).');
        }

        return Response::redirect($returnTo, HttpStatus::SEE_OTHER);
    }

    public function refreshIntegrity(Request $request): Response
    {
        $saved = $this->security->saveIntegrityBaseline();
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'security.integrity_baseline_updated', 'core', null, $saved, $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'baseline' => $saved]);
        }

        $this->session->flash('success', sprintf('Çekirdek dosya bütünlük referansı güncellendi (%d PHP dosyası).', $saved['count']));

        return Response::redirect($this->config->adminPath . '/security', HttpStatus::SEE_OTHER);
    }

    public function saveHeaders(Request $request): Response
    {
        $csp = (string) ($request->input('csp') ?? '');
        $cspMode = (string) ($request->input('csp_mode') ?? 'enforce');
        $cspReportUri = (string) ($request->input('csp_report_uri') ?? '');
        $frame = (string) ($request->input('x_frame_options') ?? 'SAMEORIGIN');
        $hsts = (bool) $request->input('hsts_enabled');
        $hstsSubdomains = (bool) $request->input('hsts_include_subdomains');

        $this->security->saveHeaderSettings($csp, $frame, $hsts, 31536000, $cspMode, $cspReportUri, $hstsSubdomains);
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'security.headers_updated', 'settings', null, [
            'x_frame_options' => $frame,
            'csp_mode' => $cspMode,
            'hsts_enabled' => $hsts,
            'hsts_include_subdomains' => $hstsSubdomains,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true]);
        }

        $this->session->flash('success', 'Güvenlik başlıkları (CSP/HSTS/X-Frame-Options) güncellendi.');

        return Response::redirect($this->config->adminPath . '/security', HttpStatus::SEE_OTHER);
    }
}
