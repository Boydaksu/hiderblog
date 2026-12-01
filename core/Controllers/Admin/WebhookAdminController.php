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
                    . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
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
            $epRows = '<div class="table-wrap"><table><thead><tr><th>Hedef</th><th>Olaylar</th><th>Durum</th><th>İşlemler</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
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
            $logRows = '<div class="table-wrap"><table><thead><tr><th>Uç Nokta</th><th>Olay</th><th>Sonuç</th><th>Süre</th><th>Tarih (UTC)</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        $content = <<<HTML
<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kayıtlı Webhook &amp; Sosyal Medya Otopilotları ({$e((string) count($endpoints))})</h2>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Yazı yayınlandığında (anında veya zamanlanmış cron ile), güncellendiğinde ya da silindiğinde yanıt gönderildikten sonra (<code>onTerminate</code>) asenkron JSON bildirimi fırlatılır.</p>
{$epRows}
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yeni Otopilot Uç Noktası Ekle</h2>
</div>
<form method="post" action="{$e($baseUrl)}" class="stack-md" id="webhook-create-form">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="wh-name">Bağlantı Adı</label>
<input id="wh-name" name="name" type="text" maxlength="100" placeholder="Örn: Discord Duyuru Kanalı" required>
</div>
<div class="field">
<label for="wh-provider">Sağlayıcı</label>
<select id="wh-provider" name="provider">
<option value="discord">Discord Webhook</option>
<option value="slack">Slack Incoming Webhook</option>
<option value="telegram">Telegram Bot API</option>
<option value="custom">Özel JSON Webhook (n8n / Make / Zapier)</option>
</select>
</div>
<div class="field" id="wh-url-field">
<label for="wh-url">Webhook URL</label>
<input id="wh-url" name="url" type="url" placeholder="https://discord.com/api/webhooks/...">
</div>
<div class="grid-2" id="wh-tg-fields" style="display:none">
<div class="field">
<label for="wh-tg-token">Telegram Bot Token (AES-256-GCM)</label>
<input id="wh-tg-token" name="bot_token" type="password" autocomplete="new-password" placeholder="123456:ABC...">
</div>
<div class="field">
<label for="wh-tg-chat">Chat ID / Kanal</label>
<input id="wh-tg-chat" name="chat_id" type="text" placeholder="@kanaladi veya -100123456">
</div>
</div>
<div class="field" id="wh-secret-field">
<label for="wh-secret">HMAC İmza Anahtarı (İsteğe bağlı — <code>X-HiderBlog-Signature</code>)</label>
<input id="wh-secret" name="secret" type="password" autocomplete="new-password" placeholder="Özel webhook doğrulaması için...">
</div>
<div class="field">
<label>Tetiklenecek Olaylar</label>
<div class="row-actions" style="gap:1rem">
<label class="checkbox-item"><input type="checkbox" name="events[]" value="post.published" checked><span>Yazı Yayınlandı</span></label>
<label class="checkbox-item"><input type="checkbox" name="events[]" value="post.updated"><span>Yazı Güncellendi</span></label>
<label class="checkbox-item"><input type="checkbox" name="events[]" value="post.deleted"><span>Yazı Silindi</span></label>
</div>
</div>
<button type="submit" class="btn btn-primary">Otopilot Uç Noktası Ekle</button>
</form>
</article>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Son Teslimat Günlüğü ({$e((string) count($logs))})</h2>
<form method="post" action="{$e($baseUrl . '/logs/clear')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm">Günlüğü Temizle</button>
</form>
</div>
{$logRows}
</section>

<script{$this->view->nonceAttr()}>
(() => {
  const providerEl = document.getElementById('wh-provider');
  const urlField = document.getElementById('wh-url-field');
  const tgFields = document.getElementById('wh-tg-fields');
  const secretField = document.getElementById('wh-secret-field');
  if (!providerEl) return;
  const sync = () => {
    const val = providerEl.value;
    const isTg = val === 'telegram';
    urlField.style.display = isTg ? 'none' : '';
    tgFields.style.display = isTg ? '' : 'none';
    secretField.style.display = val === 'custom' ? '' : 'none';
  };
  providerEl.addEventListener('change', sync);
  sync();
})();
</script>
HTML;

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
