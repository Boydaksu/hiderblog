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
        $settingsCard = $user->role->canManageSettings()
            ? $this->renderSettingsCard($settings, $baseUrl, $csrf)
            : '';

        $content = <<<HTML
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Aktif Abone</span>
<span class="stat-value">{$stats['subscribers_active']}</span>
<span class="stat-sub">{$stats['subscribers_pending']} onay bekliyor &bull; {$stats['subscribers_unsubscribed']} çıkmış</span>
</div>
<div class="stat-card">
<span class="stat-label">Kuyrukta Bekleyen</span>
<span class="stat-value">{$stats['queue_pending']}</span>
<span class="stat-sub">{$stats['queue_sent']} gönderildi &bull; {$stats['queue_failed']} hatalı</span>
</div>
<div class="stat-card">
<span class="stat-label">Saatlik Gönderim</span>
<span class="stat-value">{$stats['sent_last_hour']} / {$stats['hourly_limit']}</span>
<span class="stat-sub">Parti boyutu: {$stats['batch_size']} / çalışma</span>
</div>
<div class="stat-card">
<span class="stat-label">Gönderim Sürücüsü</span>
<span class="stat-value" style="font-size:1.15rem">{$e($driverEnum->shortLabel())}</span>
<span class="stat-sub">{$e((string) $settings['nl_from_email'])}</span>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Yeni E-Bülten Kampanyası Kuyruğa Ekle</h2>
<span class="badge badge-ok">Saatlik Partili Dağıtım</span>
</div>
<form method="post" action="{$e($baseUrl . '/campaign')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="nl-subject">E-Posta Konusu</label>
<input id="nl-subject" name="subject" type="text" maxlength="255" placeholder="Haftalık Teknoloji &amp; PHP 8.4 Özeti" required>
</div>
<div class="field">
<label for="nl-body">İçerik (Markdown desteklenir — Abonelikten çıkış linki otomatik eklenir)</label>
<textarea id="nl-body" name="body" rows="7" placeholder="## Bu Haftanın Öne Çıkanları&#10;&#10;Yeni rehberlerimiz yayında..." required></textarea>
</div>
<button type="submit" class="btn btn-primary">Aktif Abonelere Kuyruğa Ekle ({$stats['subscribers_active']} kişi)</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Kuyruk Kontrolü &amp; Canlı Test</h2>
<span class="badge badge-neutral">Paylaşımlı Hosting Dostu</span>
</div>
<div class="stack-sm">
<form method="post" action="{$e($baseUrl . '/process')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-primary" style="width:100%">Bekleyen Partiyi Şimdi İşle (Maks. {$stats['batch_size']})</button>
</form>
<div class="row-actions">
<form method="post" action="{$e($baseUrl . '/retry-failed')}" style="margin:0;flex:1">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm" style="width:100%">Hatalıları Tekrar Dene ({$stats['queue_failed']})</button>
</form>
<form method="post" action="{$e($baseUrl . '/purge-sent')}" style="margin:0;flex:1">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm" style="width:100%">Gönderilenleri Temizle ({$stats['queue_sent']})</button>
</form>
</div>
</div>

<hr style="border:none;border-top:1px solid var(--border);margin:.25rem 0">

<form method="post" action="{$e($baseUrl . '/test')}" class="stack-sm">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="nl-test-email">Canlı Sürücü Test E-Postası</label>
<div class="row-actions">
<input id="nl-test-email" name="test_email" type="email" placeholder="test@ornek.com" value="{$e($user->email)}" required style="flex:1">
<button type="submit" class="btn btn-ghost btn-sm">Test Gönder</button>
</div>
</div>
</form>

<hr style="border:none;border-top:1px solid var(--border);margin:.25rem 0">

<form method="post" action="{$e($baseUrl . '/subscribers')}" class="stack-sm">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="field">
<label for="nl-add-sub">Manuel Aktif Abone Ekle</label>
<div class="row-actions">
<input id="nl-add-sub" name="email" type="email" placeholder="abone@ornek.com" required style="flex:1">
<button type="submit" class="btn btn-ghost btn-sm">+ Ekle</button>
</div>
</div>
</form>
</article>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Abone Listesi ({$subscribers['total']})</h2>
<div class="chip-row">
<a href="{$e($baseUrl)}" class="btn btn-ghost btn-sm">Tümü</a>
<a href="{$e($baseUrl . '?status=active')}" class="btn btn-ghost btn-sm">Aktif</a>
<a href="{$e($baseUrl . '?status=pending')}" class="btn btn-ghost btn-sm">Onay Bekleyen</a>
<a href="{$e($baseUrl . '?status=unsubscribed')}" class="btn btn-ghost btn-sm">Çıkmış</a>
</div>
</div>
{$subTableHtml}
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Partili E-Posta Kuyruğu (Son 40 Kayıt)</h2>
</div>
{$queueTableHtml}
</section>

{$settingsCard}
HTML;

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
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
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

        return '<div class="table-wrap"><table><thead><tr><th>E-Posta</th><th>Durum</th><th>Kayıt Tarihi</th><th>İşlemler</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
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

        return '<div class="table-wrap"><table><thead><tr><th>Alıcı</th><th>Konu</th><th>Durum</th><th>Deneme</th><th>Planlanan (UTC)</th><th>Gönderim</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderSettingsCard(array $s, string $baseUrl, string $csrf): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $enabledChecked = !empty($s['nl_enabled']) ? ' checked' : '';
        $optInChecked = !empty($s['nl_double_optin']) ? ' checked' : '';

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

        return <<<HTML
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">SMTP / Amazon SES / Resend &amp; Saatlik Parti Limit Ayarları</h2>
<span class="badge badge-ok">AES-256-GCM Şifreli</span>
</div>
<form method="post" action="{$e($baseUrl . '/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="grid-2">
<label class="checkbox-item"><input type="checkbox" name="nl_enabled" value="1"{$enabledChecked}><span>E-Bülten abonelik ve gönderim motorunu etkinleştir</span></label>
<label class="checkbox-item"><input type="checkbox" name="nl_double_optin" value="1"{$optInChecked}><span>Çift Onaylı Abonelik (Double Opt-In) iste</span></label>
</div>
<div class="grid-2">
<div class="field"><label for="nl-driver">Gönderim Sürücüsü</label><select id="nl-driver" name="nl_driver">{$driverOptions}</select></div>
<div class="grid-2">
<div class="field"><label for="nl-batch">Parti Boyutu</label><input id="nl-batch" name="nl_batch_size" type="number" min="1" max="500" value="{$e((string) $s['nl_batch_size'])}"></div>
<div class="field"><label for="nl-hourly">Saatlik Üst Limit</label><input id="nl-hourly" name="nl_hourly_limit" type="number" min="1" max="10000" value="{$e((string) $s['nl_hourly_limit'])}"></div>
</div>
</div>
<div class="grid-2">
<div class="field"><label for="nl-from-name">Gönderen Adı</label><input id="nl-from-name" name="nl_from_name" type="text" value="{$e((string) $s['nl_from_name'])}"></div>
<div class="field"><label for="nl-from-email">Gönderen E-Posta</label><input id="nl-from-email" name="nl_from_email" type="email" value="{$e((string) $s['nl_from_email'])}"></div>
</div>

<div class="grid-2">
<div class="card stack-sm" style="background:var(--bg)">
<strong>SMTP Ayarları</strong>
<div class="grid-2">
<div class="field"><label for="nl-smtp-host">SMTP Host</label><input id="nl-smtp-host" name="nl_smtp_host" type="text" value="{$e((string) $s['nl_smtp_host'])}" placeholder="smtp.example.com"></div>
<div class="field"><label for="nl-smtp-port">Port</label><input id="nl-smtp-port" name="nl_smtp_port" type="number" value="{$e((string) $s['nl_smtp_port'])}"></div>
</div>
<div class="field"><label for="nl-smtp-enc">Şifreleme</label><select id="nl-smtp-enc" name="nl_smtp_encryption">{$encOptions}</select></div>
<div class="field"><label for="nl-smtp-user">Kullanıcı Adı</label><input id="nl-smtp-user" name="nl_smtp_user" type="text" value="{$e((string) $s['nl_smtp_user'])}" autocomplete="off"></div>
<div class="field"><label for="nl-smtp-pass">Şifre ({$e(!empty($s['has_smtp_pass']) ? 'Kayıtlı' : 'Girilmedi')})</label><input id="nl-smtp-pass" name="nl_smtp_pass" type="password" placeholder="Değiştirmek için girin" autocomplete="new-password"></div>
</div>

<div class="card stack-sm" style="background:var(--bg)">
<strong>Resend &amp; Amazon SES API Ayarları</strong>
<div class="field"><label for="nl-resend">Resend API Anahtarı ({$e(!empty($s['has_resend_key']) ? 'Kayıtlı' : 'Girilmedi')})</label><input id="nl-resend" name="nl_resend_key" type="password" placeholder="re_..." autocomplete="new-password"></div>
<div class="field"><label for="nl-ses-reg">Amazon SES Bölgesi</label><input id="nl-ses-reg" name="nl_ses_region" type="text" value="{$e((string) $s['nl_ses_region'])}" placeholder="eu-central-1"></div>
<div class="field"><label for="nl-ses-ak">SES Access Key ID</label><input id="nl-ses-ak" name="nl_ses_access_key" type="text" value="{$e((string) $s['nl_ses_access_key'])}" autocomplete="off"></div>
<div class="field"><label for="nl-ses-sk">SES Secret Access Key ({$e(!empty($s['has_ses_secret_key']) ? 'Kayıtlı' : 'Girilmedi')})</label><input id="nl-ses-sk" name="nl_ses_secret_key" type="password" placeholder="Değiştirmek için girin" autocomplete="new-password"></div>
</div>
</div>
<div><button type="submit" class="btn btn-primary">E-Bülten &amp; Sürücü Ayarlarını Kaydet</button></div>
</form>
</section>
HTML;
    }
}
