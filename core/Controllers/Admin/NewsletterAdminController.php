<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use Core\Session;
use InvalidArgumentException;
use Modules\Newsletter\MailDriver;
use Modules\Newsletter\NewsletterManager;
use Modules\Newsletter\SubscriberStatus;
use RuntimeException;

/**
 * Admin Panel controller for Built-in Newsletter & Hourly-Batched SMTP/SES/Resend Queue.
 */
final class NewsletterAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly NewsletterManager $newsletter,
        private readonly AuthorizationPolicy $authz,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $subStatus = trim((string) ($request->queryParam('status') ?? ''));
        $search = trim((string) ($request->queryParam('q') ?? ''));
        $page = max(1, (int) ($request->queryParam('page') ?? 1));

        $stats = $this->newsletter->stats();
        $settings = $this->newsletter->settingsSummary();
        $subscribers = $this->newsletter->listSubscribers($subStatus !== '' ? $subStatus : null, $search !== '' ? $search : null, $page, 25);
        $queue = $this->newsletter->listQueue(null, 40);

        if ($request->wantsJson) {
            return Response::json([
                'stats' => $stats,
                'settings' => $settings,
                'subscribers' => $subscribers,
                'queue' => $queue,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/newsletter';
        $csrf = $this->session->csrfToken;

        $driverEnum = MailDriver::fromString((string) $settings['nl_driver']);
        $subTableHtml = $this->renderSubscribersTable($subscribers['items'], $baseUrl, $csrf);
        $queueTableHtml = $this->renderQueueTable($queue);
        $settingsCard = $this->authz->can($user, 'settings.manage')
            ? $this->renderSettingsCard($settings, $baseUrl, $csrf)
            : '';

        $content = $this->view->template('newsletter/index', compact('baseUrl', 'csrf', 'driverEnum', 'queueTableHtml', 'search', 'settings', 'settingsCard', 'stats', 'subStatus', 'subTableHtml', 'subscribers', 'user'));

        return $this->view->render('E-Bülten & Partili SMTP Kuyruğu', $content, $user, [
            'activeNav' => 'newsletter',
        ]);
    }

    public function enqueueCampaign(Request $request): Response
    {
        $subject = (string) ($request->input('subject') ?? '');
        $body = (string) ($request->input('body') ?? '');
        $isMarkdown = ($request->input('format') ?? 'markdown') !== 'html';

        try {
            $res = $this->newsletter->enqueueCampaign($subject, $body, $isMarkdown);

            if ($request->wantsJson) {
                return Response::json(array_merge(['ok' => true], $res), HttpStatus::CREATED);
            }

            $this->session->flash(
                'success',
                sprintf('%d aktif abone %d saatlik dalga halinde kuyruğa eklendi (saatlik limit: %d).', $res['queued'], $res['waves'], $res['hourly_limit']),
            );
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function enqueueDigest(Request $request): Response
    {
        try {
            $res = $this->newsletter->enqueueWeeklyDigest(null, true);
            if ($request->wantsJson) {
                return Response::json($res, HttpStatus::OK);
            }

            if ($res['posts_count'] === 0) {
                $this->session->flash('error', sprintf('Son %d gün içinde yayınlanmış açık yazı bulunamadı.', $this->newsletter->digestDays));
            } elseif (($res['skipped'] ?? null) === 'no_subscribers') {
                $this->session->flash('error', 'Gönderim yapılacak aktif abone bulunmuyor.');
            } else {
                $this->session->flash('success', sprintf('Haftalık özet (%d yazı) %d aktif abone için kuyruğa eklendi.', $res['posts_count'], $res['queued']));
            }
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function processBatch(Request $request): Response
    {
        if (!SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                $request->wantsJson,
                'E-bülten kuyruk gönderimi dış ağ güvenlik kilidi nedeniyle duraklatıldı.',
            );
        }

        $limit = is_numeric($request->input('limit')) ? (int) $request->input('limit') : null;
        $report = $this->newsletter->processQueueBatch($limit);

        if ($request->wantsJson) {
            return Response::json(array_merge(['ok' => true], $report));
        }

        if ($report['throttled']) {
            $this->session->flash('warning', sprintf('Saatlik gönderim limitine ulaşıldı (%d / %d). Sonraki saatte devam edilecek.', $report['sent_last_hour'], $this->newsletter->hourlyLimit));
        } else {
            $this->session->flash('success', sprintf('Parti işlendi: %d gönderildi, %d yeniden denenecek, %d hatalı.', $report['sent'], $report['retried'], $report['failed']));
        }

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function retryFailed(Request $request): Response
    {
        $count = $this->newsletter->retryFailed();
        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'retried' => $count]);
        }
        $this->session->flash('success', sprintf('%d hatalı e-posta yeniden kuyruğa alındı.', $count));

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function purgeSent(Request $request): Response
    {
        $count = $this->newsletter->purgeSent();
        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'purged' => $count]);
        }
        $this->session->flash('success', sprintf('%d gönderilmiş kuyruk kaydı temizlendi.', $count));

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function sendTest(Request $request): Response
    {
        $to = (string) ($request->input('test_email') ?? '');

        try {
            $this->newsletter->sendTestEmail($to);
            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'to' => $to]);
            }
            $this->session->flash('success', 'Test e-postası başarıyla gönderildi: ' . $to);
        } catch (SafetyDisabledException $e) {
            return SafetyFlags::responseForException($e, $request->wantsJson);
        } catch (InvalidArgumentException|RuntimeException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'Test gönderimi başarısız: ' . $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function addSubscriber(Request $request): Response
    {
        $email = (string) ($request->input('email') ?? '');
        $status = SubscriberStatus::fromString((string) ($request->input('status') ?? 'active'));

        try {
            $id = $this->newsletter->addSubscriberAdmin($email, $status);
            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'id' => $id], HttpStatus::CREATED);
            }
            $this->session->flash('success', 'Abone eklendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function updateSubscriberStatus(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $status = SubscriberStatus::tryFromString((string) ($request->input('status') ?? ''));
        if ($status === null) {
            return Response::error(HttpStatus::UNPROCESSABLE_ENTITY, 'Geçersiz abone durumu.', $request->wantsJson);
        }

        $ok = $this->newsletter->updateSubscriberStatus($id, $status);
        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Abone bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'newsletter.subscriber_status', 'newsletter_subscriber', $id, ['status' => $status->value], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'id' => $id, 'status' => $status->value]);
        }

        $this->session->flash('success', 'Abone durumu güncellendi.');

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function deleteSubscriber(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $ok = $this->newsletter->deleteSubscriber($id);

        if (!$ok) {
            return Response::error(HttpStatus::NOT_FOUND, 'Abone bulunamadı.', $request->wantsJson);
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'newsletter.subscriber_delete', 'newsletter_subscriber', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Abone silindi.');

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        try {
            $this->newsletter->saveSettings($request->allInput());
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'newsletter.settings', 'settings', null, $this->newsletter->settingsSummary(), $request->ip);
            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'settings' => $this->newsletter->settingsSummary()]);
            }
            $this->session->flash('success', 'E-Bülten & SMTP/API ayarları şifreli olarak kaydedildi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/newsletter', HttpStatus::SEE_OTHER);
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function renderSubscribersTable(array $items, string $baseUrl, string $csrf): string
    {
        if ($items === []) {
            return '<div class="empty-state">Bu filtrede abone bulunmuyor.</div>';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $rows = '';

        foreach ($items as $sub) {
            $id = (int) $sub['id'];
            $st = SubscriberStatus::fromString((string) ($sub['status'] ?? 'pending'));
            $rows .= sprintf(
                '<tr><td><strong>%s</strong></td><td><span class="badge %s">%s</span></td><td><span class="sub-path">%s</span></td>'
                . '<td><div class="row-actions">'
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><input type="hidden" name="status" value="active"><button type="submit" class="btn btn-ghost btn-sm">Aktifleştir</button></form>'
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><input type="hidden" name="status" value="unsubscribed"><button type="submit" class="btn btn-ghost btn-sm">Çıkar</button></form>'
                . '<form method="post" action="%s" style="margin:0" data-confirm="Bu aboneyi kalıcı olarak silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                . '</div></td></tr>',
                $e((string) $sub['email']),
                $e($st->badgeClass()),
                $e($st->label()),
                $e(substr((string) ($sub['created_at'] ?? ''), 0, 16)),
                $e($baseUrl . '/subscribers/' . $id . '/status'),
                $e($csrf),
                $e($baseUrl . '/subscribers/' . $id . '/status'),
                $e($csrf),
                $e($baseUrl . '/subscribers/' . $id . '/delete'),
                $e($csrf),
            );
        }

        return '<div class="table-wrap"><table class="table-cards"><thead><tr><th>E-Posta</th><th>Durum</th><th>Kayıt Tarihi</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    /**
     * @param list<array<string, mixed>> $queue
     */
    private function renderQueueTable(array $queue): string
    {
        if ($queue === []) {
            return '<div class="empty-state">Kuyrukta henüz e-posta kaydı yok.</div>';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $rows = '';
        foreach ($queue as $row) {
            $st = (string) ($row['status'] ?? 'pending');
            $cls = match ($st) {
                'sent' => 'badge-ok',
                'failed' => 'badge-err',
                default => 'badge-warn',
            };
            $rows .= sprintf(
                '<tr><td><code>%s</code></td><td>%s</td><td><span class="badge %s">%s</span></td><td>%d</td><td><span class="sub-path">%s</span></td><td><span class="sub-path">%s</span></td></tr>',
                $e((string) $row['to_email']),
                $e((string) $row['subject']),
                $cls,
                $e($st),
                (int) ($row['attempts'] ?? 0),
                $e((string) ($row['scheduled_at'] ?? '')),
                $e((string) ($row['sent_at'] ?? '—')),
            );
        }

        return '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Alıcı</th><th>Konu</th><th>Durum</th><th>Deneme</th><th>Planlanan (UTC)</th><th>Gönderim</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderSettingsCard(array $s, string $baseUrl, string $csrf): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $enabledChecked = !empty($s['nl_enabled']) ? ' checked' : '';
        $optInChecked = !empty($s['nl_double_optin']) ? ' checked' : '';
        $digestChecked = !empty($s['nl_digest_enabled']) ? ' checked' : '';

        $driverOptions = '';
        foreach (MailDriver::cases() as $drv) {
            $sel = $s['nl_driver'] === $drv->value ? ' selected' : '';
            $driverOptions .= sprintf('<option value="%s"%s>%s</option>', $e($drv->value), $sel, $e($drv->label()));
        }

        $encOptions = '';
        foreach (['tls' => 'STARTTLS (Port 587)', 'ssl' => 'SSL/TLS (Port 465)', 'none' => 'Şifresiz (Port 25)'] as $ek => $el) {
            $sel = $s['nl_smtp_encryption'] === $ek ? ' selected' : '';
            $encOptions .= sprintf('<option value="%s"%s>%s</option>', $e($ek), $sel, $e($el));
        }

        return $this->view->template('newsletter/render-settings-card', compact('baseUrl', 'csrf', 'digestChecked', 'driverOptions', 'enabledChecked', 'encOptions', 'optInChecked', 's'));
    }
}
