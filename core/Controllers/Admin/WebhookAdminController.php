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

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/webhooks';
        $csrf = $this->session->csrfToken;

        $epRows = '';
        if ($endpoints === []) {
            $epRows = '<div class="empty-state">Henüz tanımlı Webhook veya sosyal medya otopilotu yok. Sağdaki formdan Discord, Slack, Telegram veya n8n/Make uç noktası ekleyin.</div>';
        } else {
            $tr = '';
            foreach ($endpoints as $ep) {
                $id = (string) $ep['id'];
                $active = !empty($ep['active']);
                $statusBadge = $active
                    ? '<span class="badge badge-ok">Aktif</span>'
                    : '<span class="badge badge-neutral">Pasif</span>';
                $eventsText = implode(', ', $ep['events'] ?? []);
                $secretBadge = !empty($ep['has_secret'])
                    ? ' <span class="badge badge-neutral">HMAC</span>'
                    : '';

                $tr .= sprintf(
                    '<tr>'
                    . '<td><strong>%s</strong><div class="sub-path">%s &bull; %s%s</div></td>'
                    . '<td><code>%s</code></td>'
                    . '<td>%s</td>'
                    . '<td><div class="row-actions">'
                    . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-ghost btn-sm">Test</button></form>'
                    . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-ghost btn-sm">%s</button></form>'
                    . '<form method="post" action="%s" style="margin:0" data-confirm="Bu webhook uç noktasını silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                    . '</div></td></tr>',
                    $e((string) $ep['name']),
                    $e((string) $ep['provider_label']),
                    $e((string) $ep['masked_target']),
                    $secretBadge,
                    $e($eventsText),
                    $statusBadge,
                    $e($baseUrl . '/' . $id . '/test'),
                    $e($csrf),
                    $e($baseUrl . '/' . $id . '/toggle'),
                    $e($csrf),
                    $active ? 'Durdur' : 'Aktifleştir',
                    $e($baseUrl . '/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $epRows = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Hedef</th><th>Olaylar</th><th>Durum</th><th>İşlemler</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        $logRows = '';
        if ($logs === []) {
            $logRows = '<div class="empty-state">Henüz gönderilmiş webhook kaydı bulunmuyor.</div>';
        } else {
            $tr = '';
            foreach ($logs as $log) {
                $ok = !empty($log['ok']);
                $badge = $ok
                    ? '<span class="badge badge-ok">HTTP ' . (int) ($log['status'] ?? 200) . '</span>'
                    : '<span class="badge badge-err">' . $e((string) ($log['error'] ?? 'Hata')) . '</span>';
                $tr .= sprintf(
                    '<tr><td><strong>%s</strong> <span class="sub-path">(%s)</span></td><td><code>%s</code></td><td>%s</td><td>%.1f ms</td><td>%s</td></tr>',
                    $e((string) ($log['name'] ?? '')),
                    $e((string) ($log['provider'] ?? '')),
                    $e((string) ($log['event'] ?? '')),
                    $badge,
                    (float) ($log['latency_ms'] ?? 0.0),
                    $e(substr((string) ($log['sent_at'] ?? ''), 0, 19)),
                );
            }
            $logRows = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Uç Nokta</th><th>Olay</th><th>Sonuç</th><th>Süre</th><th>Tarih (UTC)</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        $__x0 = $this->view->nonceAttr();
        $content = $this->view->template('webhooks/index', compact('__x0', 'baseUrl', 'csrf', 'endpoints', 'epRows', 'logRows', 'logs'));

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
