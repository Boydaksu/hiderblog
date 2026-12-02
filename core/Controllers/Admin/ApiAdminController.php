<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Api\ApiScope;
use Core\Api\ApiTokenManager;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use InvalidArgumentException;

/**
 * Admin Panel controller for Headless REST API v1 Bearer Tokens & CORS settings.
 */
final class ApiAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly ApiTokenManager $tokens,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $tokenList = $this->tokens->listTokens();
        $settings = $this->tokens->settingsSummary();

        if ($request->wantsJson) {
            return Response::json([
                'settings' => $settings,
                'tokens' => $tokenList,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/api-tokens';
        $csrf = $this->session->csrfToken;
        $siteUrl = rtrim($this->config->string('app.url', 'http://localhost:8080'), '/');

        $newlyCreated = $this->session->getFlash('new_api_token');
        $newTokenBanner = '';
        if (is_string($newlyCreated) && $newlyCreated !== '') {
            $newTokenBanner = '<div class="alert alert-ok" role="alert" style="flex-direction:column;align-items:stretch;gap:.5rem">'
                . '<strong>Yeni Bearer Token Oluşturuldu (Yalnızca Bir Kez Gösterilir — Güvenle Kopyalayın!):</strong>'
                . '<pre style="margin:0;padding:.6rem .8rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-size:.86rem;user-select:all"><code>' . $e($newlyCreated) . '</code></pre>'
                . '</div>';
        }

        $scopeOptions = '';
        foreach (ApiScope::cases() as $sc) {
            $scopeOptions .= sprintf('<option value="%s">%s</option>', $e($sc->value), $e($sc->label()));
        }

        $enabledChecked = $settings['api_enabled'] ? ' checked' : '';
        $publicReadChecked = $settings['api_public_read'] ? ' checked' : '';
        $activeCount = count(array_filter($tokenList, static fn(array $t): bool => !empty($t['is_active'])));

        $tableHtml = '';
        if ($tokenList === []) {
            $tableHtml = '<div class="empty-state">Henüz oluşturulmuş Bearer Token yok. Mobil uygulama veya harici entegrasyonlar için yukarıdan ilk token\'ı üretebilirsiniz.</div>';
        } else {
            $rows = '';
            foreach ($tokenList as $tok) {
                $id = (string) ($tok['id'] ?? '');
                $scope = ApiScope::fromString((string) ($tok['scope'] ?? 'read'));
                $active = !empty($tok['is_active']);
                $statusBadge = $active
                    ? '<span class="badge badge-ok">Aktif</span>'
                    : '<span class="badge badge-err">İptal Edildi</span>';
                $revokeBtn = $active
                    ? sprintf('<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-ghost btn-sm">İptal Et</button></form>', $e($baseUrl . '/' . $id . '/revoke'), $e($csrf))
                    : '';

                $rows .= sprintf(
                    '<tr>'
                    . '<td><strong>%s</strong><div class="sub-path"><code>%s…</code></div></td>'
                    . '<td><span class="badge %s">%s</span></td>'
                    . '<td>%s</td>'
                    . '<td><div class="sub-path">Son: %s</div><div class="sub-path">Bitiş: %s</div></td>'
                    . '<td><div class="row-actions">%s'
                    . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                    . '</div></td></tr>',
                    $e((string) ($tok['name'] ?? '')),
                    $e((string) ($tok['prefix'] ?? 'hb_live_')),
                    $e($scope->badgeClass()),
                    $e($scope->value),
                    $statusBadge,
                    $e((string) ($tok['last_used_at'] ?? 'Hiç kullanılmadı')),
                    $e((string) ($tok['expires_at'] ?? 'Süresiz')),
                    $revokeBtn,
                    $e($baseUrl . '/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $tableHtml = '<div class="table-wrap"><table><thead><tr><th>Token Adı &amp; Önek</th><th>Yetki</th><th>Durum</th><th>Kullanım &amp; Bitiş</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        }

        $curlExample = "curl -H \"Authorization: Bearer hb_live_...\" \\\n  {$siteUrl}/api/v1/posts?lang=tr";
        $stepupBanner = $this->view->stepupBanner($this->auth, $baseUrl, 'API token oluşturma, iptal etme ve silme işlemleri için');

        $content = $this->view->template('api/index', compact('activeCount', 'baseUrl', 'csrf', 'curlExample', 'enabledChecked', 'newTokenBanner', 'publicReadChecked', 'scopeOptions', 'settings', 'stepupBanner', 'tableHtml', 'tokenList'));

        return $this->view->render('Headless REST API (/api/v1/)', $content, $user, [
            'activeNav' => 'api',
        ]);
    }

    public function createToken(Request $request): Response
    {
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/api-tokens', 'API token oluşturma')) !== null) {
            return $blocked;
        }

        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $name = (string) ($request->input('name') ?? '');
        $scope = ApiScope::fromString((string) ($request->input('scope') ?? 'read'));
        $expDays = (int) ($request->input('expires_days') ?? 0);

        try {
            $created = $this->tokens->createToken($name, $scope, $user->id, $expDays > 0 ? $expDays : null);
            $this->auth->recordAudit($user->id, 'api_token.create', 'api_token', null, [
                'token_id' => $created['record']['id'],
                'scope' => $scope->value,
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'token' => $created['token'],
                    'record' => $created['record'],
                ], HttpStatus::CREATED);
            }

            $this->session->flash('new_api_token', $created['token']);
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/api-tokens', HttpStatus::SEE_OTHER);
    }

    public function revokeToken(Request $request): Response
    {
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/api-tokens', 'API token iptali')) !== null) {
            return $blocked;
        }

        $id = (string) $request->routeParam('id', '');
        $ok = $this->tokens->revokeToken($id);
        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Token bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'api_token.revoke', 'api_token', null, ['token_id' => $id], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'revoked' => $id]);
        }

        $this->session->flash('success', 'Bearer Token iptal edildi.');

        return Response::redirect($this->config->adminPath . '/api-tokens', HttpStatus::SEE_OTHER);
    }

    public function deleteToken(Request $request): Response
    {
        if (($blocked = $this->auth->enforceStepUp($request, $this->config->adminPath . '/api-tokens', 'API token silme')) !== null) {
            return $blocked;
        }

        $id = (string) $request->routeParam('id', '');
        $ok = $this->tokens->deleteToken($id);
        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Token bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'api_token.delete', 'api_token', null, ['token_id' => $id], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Bearer Token kalıcı olarak silindi.');

        return Response::redirect($this->config->adminPath . '/api-tokens', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        $this->tokens->saveSettings($request->allInput());
        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'settings' => $this->tokens->settingsSummary()]);
        }

        $this->session->flash('success', 'Headless API & CORS ayarları kaydedildi.');

        return Response::redirect($this->config->adminPath . '/api-tokens', HttpStatus::SEE_OTHER);
    }
}
