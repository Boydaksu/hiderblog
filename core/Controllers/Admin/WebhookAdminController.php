<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use Core\Session;
use InvalidArgumentException;
use Modules\Webhooks\WebhookDispatcher;
use Throwable;

/**
 * Admin Panel controller for Webhook & Social Media Autopilot (`v3.0 Faz 10.1`).
 */
final class WebhookAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly WebhookDispatcher $webhooks,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $endpoints = $this->webhooks->listEndpoints();
        $logs = $this->webhooks->recentLogs();

        if ($request->wantsJson) {
            return Response::json([
                'ok' => true,
                'endpoints' => $endpoints,
                'logs' => $logs,
            ]);
        }

        $baseUrl = $this->config->adminPath . '/webhooks';
        $csrf = $this->session->csrfToken;

        $content = $this->view->template('webhooks/index', compact('baseUrl', 'csrf', 'endpoints', 'logs'));

        return $this->view->render('Webhook & Sosyal Medya Otopilotu', $content, $user, [
            'activeNav' => 'webhooks',
        ]);
    }

    public function store(Request $request): Response
    {
        try {
            $created = $this->webhooks->createEndpoint($request->allInput());
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'webhook.created', 'webhook', null, $created, $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'endpoint' => $created], HttpStatus::CREATED);
            }

            $this->session->flash('success', 'Yeni webhook / sosyal medya otopilotu eklendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/webhooks', HttpStatus::SEE_OTHER);
    }

    public function toggle(Request $request): Response
    {
        $id = (string) $request->routeParam('id', '');
        $active = $this->webhooks->toggleEndpoint($id);
        if ($active === null) {
            return Response::error(HttpStatus::NOT_FOUND, 'Webhook uç noktası bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'webhook.toggled', 'webhook', null, ['id' => $id, 'active' => $active], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'id' => $id, 'active' => $active]);
        }

        $this->session->flash('success', $active ? 'Webhook aktifleştirildi.' : 'Webhook durduruldu.');

        return Response::redirect($this->config->adminPath . '/webhooks', HttpStatus::SEE_OTHER);
    }

    public function test(Request $request): Response
    {
        $id = (string) $request->routeParam('id', '');
        try {
            $res = $this->webhooks->sendTest($id);
            if ($request->wantsJson) {
                return Response::json($res, $res['ok'] ? HttpStatus::OK : HttpStatus::UNPROCESSABLE_ENTITY);
            }

            if ($res['ok']) {
                $this->session->flash('success', sprintf('Test webhook başarıyla iletildi (HTTP %d, %.1f ms).', $res['status'], $res['latency_ms']));
            } else {
                $this->session->flash('error', 'Test webhook başarısız: ' . (string) ($res['error'] ?? 'Bilinmeyen hata'));
            }
        } catch (SafetyDisabledException $e) {
            return SafetyFlags::responseForException($e, $request->wantsJson);
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::NOT_FOUND);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/webhooks', HttpStatus::SEE_OTHER);
    }

    public function destroy(Request $request): Response
    {
        $id = (string) $request->routeParam('id', '');
        if (!$this->webhooks->deleteEndpoint($id)) {
            return Response::error(HttpStatus::NOT_FOUND, 'Webhook uç noktası bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'webhook.deleted', 'webhook', null, ['id' => $id], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Webhook uç noktası silindi.');

        return Response::redirect($this->config->adminPath . '/webhooks', HttpStatus::SEE_OTHER);
    }

    public function clearLogs(Request $request): Response
    {
        $this->webhooks->clearLogs();

        if ($request->wantsJson) {
            return Response::json(['ok' => true]);
        }

        $this->session->flash('success', 'Webhook teslimat günlüğü temizlendi.');

        return Response::redirect($this->config->adminPath . '/webhooks', HttpStatus::SEE_OTHER);
    }
}
