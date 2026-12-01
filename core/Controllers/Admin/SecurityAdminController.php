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

            $totpHtml = <<<HTML
{$recoveryBanner}
<div class="alert alert-ok"><span>Google Authenticator (RFC 6238 TOTP) hesabınızda aktif. Kalan kurtarma kodu: <strong>{$recoveryCount}</strong>.</span></div>
<form method="post" action="{$e($baseUrl . '/2fa/recovery-codes')}" class="stack-sm">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="regen-cred">Kurtarma Kodlarını Yenilemek İçin Mevcut Şifreniz</label>
<input id="regen-cred" name="confirm_password" type="password" autocomplete="current-password" required placeholder="Mevcut şifre">
</div>
<button type="submit" class="btn btn-ghost btn-sm">Kurtarma Kodlarını Yenile</button>
</form>
<form method="post" action="{$e($baseUrl . '/2fa/disable')}" class="stack-sm">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="disable-cred">2FA'yı Kapatmak İçin Şifre veya TOTP Kodu</label>
<input id="disable-cred" name="confirm_password" type="password" autocomplete="current-password" required placeholder="Mevcut şifre veya TOTP kodu">
</div>
<button type="submit" class="btn btn-danger-ghost">2FA Korumasını Devre Dışı Bırak</button>
</form>
HTML;
        } else {
            $qrSvg = $totpSetup['qr_svg'] ?? '';
            $secret = $e((string) ($totpSetup['secret'] ?? ''));
            $totpHtml = <<<HTML
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Google Authenticator, Authy veya 1Password ile yerel QR kodunu tarayın (hiçbir harici API'ye veri gönderilmez):</p>
<div style="display:flex;gap:1.25rem;flex-wrap:wrap;align-items:center">
<div style="padding:.5rem;background:#fff;border-radius:10px;border:1px solid var(--border)">{$qrSvg}</div>
<div class="stack-sm" style="flex:1;min-width:210px">
<div class="field">
<label>Manuel Kurulum Anahtarı (Base32)</label>
<code style="word-break:break-all;padding:.45rem .6rem">{$secret}</code>
</div>
<form method="post" action="{$e($baseUrl . '/2fa/enable')}" class="stack-sm">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="enable-totp-code">Uygulamadaki 6 Haneli Kodu Doğrulayın</label>
<input id="enable-totp-code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="000000" required>
</div>
<button type="submit" class="btn btn-primary">2FA'yı Etkinleştir</button>
</form>
</div>
</div>
HTML;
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

        $content = <<<HTML
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Çekirdek Dosya Bütünlük Monitörü (SHA-256)</h2>
<form method="post" action="{$e($baseUrl . '/integrity/refresh')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm">Referans Hash Listesini Güncelle</button>
</form>
</div>
{$integrityAlertHtml}
<div class="sub-path">Referans Zamanı: {$e((string) ($integrity['baseline_at'] ?? '-'))} &bull; Son Kontrol: {$e($integrity['checked_at'])}</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">İki Adımlı Doğrulama (2FA / TOTP)</h2>
<span class="badge {$e($user->totpEnabled ? 'badge-ok' : 'badge-warn')}">{$e($user->totpEnabled ? 'Aktif' : 'Pasif')}</span>
</div>
{$totpHtml}
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Güvenlik Başlıkları &amp; Kademeli Rate Limiting</h2>
<span class="badge badge-ok">{$e($rlBackend)}</span>
</div>
<form method="post" action="{$e($baseUrl . '/headers')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="sec-xframe">X-Frame-Options (Clickjacking Koruması)</label>
<select id="sec-xframe" name="x_frame_options">
<option value="SAMEORIGIN"{$sameSel}>SAMEORIGIN (Önerilen)</option>
<option value="DENY"{$denySel}>DENY (Tam Engelleme)</option>
</select>
</div>
<div class="field">
<label for="sec-csp-mode">CSP Uygulama Modu (Geçiş Politikası)</label>
<select id="sec-csp-mode" name="csp_mode">
<option value="enforce"{$cspEnforceSel}>Enforce (Sıkı Engelleme — Önerilen)</option>
<option value="report-only"{$cspReportSel}>Report-Only (İzleme / Geçiş Modu)</option>
<option value="off"{$cspOffSel}>Devre Dışı</option>
</select>
</div>
<div class="field">
<label for="sec-csp">Content-Security-Policy (Özel Override — Boşsa Varsayılan Sıkı Politika)</label>
<textarea id="sec-csp" name="csp" rows="3" placeholder="Boş bırakıldığında Admin ve Public için ayrı sıkı nonce/hash politikası uygulanır.">{$e($headers['csp'])}</textarea>
</div>
<div class="field">
<label for="sec-csp-report">CSP Report URI (Opsiyonel)</label>
<input id="sec-csp-report" name="csp_report_uri" type="text" value="{$e($headers['csp_report_uri'])}" placeholder="/_hb/csp-report">
</div>
<label class="checkbox-item"><input type="checkbox" name="hsts_enabled" value="1"{$hstsChecked}><span>HTTPS üzerinde HSTS (<code>Strict-Transport-Security</code>) başlığını zorla</span></label>
<label class="checkbox-item"><input type="checkbox" name="hsts_include_subdomains" value="1"{$hstsSubChecked}><span>HSTS <code>includeSubDomains</code> bayrağını ekle (yalnızca tüm alt alanlar HTTPS ise)</span></label>
<div class="sub-path">Gizli Admin Yolu: <code>{$e($this->config->adminPath)}</code> &bull; Kademeli Engel: 5 hata → 15 dk, 10 hata → 1 saat.</div>
<button type="submit" class="btn btn-primary">Güvenlik Politikalarını Kaydet</button>
</form>
</article>
</section>
HTML;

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
