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

        $baseUrl = $this->config->adminPath . '/api-tokens';
        $csrf = $this->session->csrfToken;
        $siteUrl = rtrim($this->config->string('app.url', 'http://localhost:8080'), '/');

        $newlyCreated = $this->session->getFlash('new_api_token');
        $newToken = is_string($newlyCreated) ? $newlyCreated : '';

        $scopeChoices = [];
        foreach (ApiScope::cases() as $sc) {
            $scopeChoices[$sc->value] = $sc->label();
        }

        $enabledChecked = $settings['api_enabled'] ? ' checked' : '';
        $publicReadChecked = $settings['api_public_read'] ? ' checked' : '';
        $activeCount = count(array_filter($tokenList, static fn(array $t): bool => !empty($t['is_active'])));

        $tokenRows = [];
        foreach ($tokenList as $tok) {
            $scope = ApiScope::fromString((string) ($tok['scope'] ?? 'read'));
            $tokenRows[] = [...$tok, 'scope_class' => $scope->badgeClass(), 'scope_value' => $scope->value];
        }

        $curlExample = "curl -H \"Authorization: Bearer hb_live_...\" \\\n  {$siteUrl}/api/v1/posts?lang=tr";
        $stepupBanner = $this->view->stepupBanner($this->auth, $baseUrl, 'API token oluşturma, iptal etme ve silme işlemleri için');

        $content = $this->view->template('api/index', compact('activeCount', 'baseUrl', 'csrf', 'curlExample', 'enabledChecked', 'newToken', 'publicReadChecked', 'scopeChoices', 'settings', 'stepupBanner', 'tokenList', 'tokenRows'));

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
