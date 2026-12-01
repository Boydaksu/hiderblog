<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Cron;
use Core\Database;
use Core\Enums\HttpStatus;
use Core\Jobs\JobQueue;
use Core\Request;
use Core\Response;
use Core\Session;

/**
 * Admin Panel & Secret Webhook controller for the Hybrid Cron Engine (`v2.0 Faz 7.2`).
 */
final class CronAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Cron $cron,
        private readonly ?JobQueue $jobs = null,
        private readonly ?Database $db = null,
    ) {}

    /**
     * Puts a permanently failed ("dead") background job back in the queue.
     */
    public function retryJob(Request $request): Response
    {
        $id = (int) $request->routeParam('id', '0');
        $ok = $this->jobs?->retry($id) ?? false;
        $user = $this->auth->user();
        if ($ok) {
            $this->auth->recordAudit($user?->id, 'job.retry', 'job', $id, [], $request->ip);
        }

        if ($request->wantsJson) {
            return Response::json(['ok' => $ok], $ok ? HttpStatus::OK : HttpStatus::NOT_FOUND);
        }
        $this->session->flash($ok ? 'success' : 'error', $ok ? 'İş yeniden kuyruğa alındı.' : 'İş bulunamadı ya da yeniden denenebilir durumda değil.');

        return Response::redirect($this->config->adminPath . '/cron#jobs', HttpStatus::SEE_OTHER);
    }

    private function jobsCard(string $csrf): string
    {
        if ($this->jobs === null || $this->db === null || !$this->db->tableExists('jobs')) {
            return '';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $st = $this->jobs->stats();
        $rows = '';
        foreach ($this->jobs->recent(null, 15) as $job) {
            $status = (string) $job['status'];
            $badge = match ($status) {
                JobQueue::DONE => 'badge-ok',
                JobQueue::DEAD => 'badge-err',
                JobQueue::RUNNING => 'badge-warn',
                default => 'badge-neutral',
            };
            $retry = $status === JobQueue::DEAD
                ? '<form method="post" action="' . $e($this->config->adminPath . '/cron/jobs/' . (int) $job['id'] . '/retry') . '" style="margin:0"><input type="hidden" name="_csrf" value="' . $e($csrf) . '"><button type="submit" class="btn btn-ghost btn-sm">Tekrar dene</button></form>'
                : '';
            $rows .= sprintf(
                '<tr><td>#%d</td><td><code>%s</code></td><td><span class="badge %s">%s</span></td><td>%d/%d</td><td>%s</td><td style="max-width:28ch;overflow:hidden;text-overflow:ellipsis">%s</td><td>%s</td></tr>',
                (int) $job['id'],
                $e((string) $job['type']),
                $badge,
                $e($status),
                (int) $job['attempts'],
                (int) $job['max_attempts'],
                $e(substr((string) $job['created_at'], 0, 16)),
                $e((string) ($job['last_error'] ?? '')),
                $retry,
            );
        }
        $table = $rows === ''
            ? '<div class="empty-state">Kuyrukta iş yok.</div>'
            : '<div class="table-wrap"><table><thead><tr><th>#</th><th>Tür</th><th>Durum</th><th>Deneme</th><th>Oluşturma (UTC)</th><th>Son hata</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>';

        return sprintf(
            '<section class="card stack-md" id="jobs"><div class="card-header"><h2 class="card-title">Arka Plan İşleri</h2>'
            . '<div class="chip-row"><span class="badge badge-neutral">%d bekliyor</span><span class="badge badge-warn">%d çalışıyor</span><span class="badge badge-err">%d kalıcı hata</span></div></div>'
            . '<p style="margin:0;color:var(--fg-muted);font-size:.88rem">İşler <code>process_jobs</code> cron görevi ile çalışır. Gerçek bir CLI cron tanımlıysa büyük işler çok daha hızlı biter.</p>%s</section>',
            $st[JobQueue::QUEUED] ?? 0,
            $st[JobQueue::RUNNING] ?? 0,
            $st[JobQueue::DEAD] ?? 0,
            $table,
        );
    }

    /**
     * Public secret HTTP Webhook (`GET|POST /_hb/cron?token=...`) for shared hosts without CLI crontab.
     */
    public function webhook(Request $request): Response
    {
        $token = trim((string) ($request->queryParam('token') ?? ($request->header('x-cron-token') ?? '')));
        if (!$this->cron->verifyWebhookToken($token)) {
            return Response::json(['ok' => false, 'error' => 'Geçersiz veya eksik cron token.'], HttpStatus::FORBIDDEN)
                ->withNoCache();
        }

        $force = (string) ($request->queryParam('force') ?? '') === '1';
        $onlyJob = trim((string) ($request->queryParam('job') ?? ''));

        $report = $this->cron->runDue(
            trigger: 'webhook',
            force: $force,
            onlyJob: $onlyJob !== '' ? $onlyJob : null,
        );

        return Response::json($report, $report['ok'] ? HttpStatus::OK : HttpStatus::INTERNAL_SERVER_ERROR)
            ->withNoCache();
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $status = $this->cron->status();
        if ($request->wantsJson) {
            return Response::json($status);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/cron';
        $csrf = $this->session->csrfToken;

        $lastTickText = $status['last_tick_at'] > 0
            ? gmdate('Y-m-d H:i:s', $status['last_tick_at']) . ' UTC'
            : 'Henüz çalışmadı';
        $pseudoChecked = $status['pseudo_enabled'] ? ' checked' : '';
        $pseudoBadge = $status['pseudo_enabled']
            ? '<span class="badge badge-ok">Aktif (' . (int) $status['pseudo_interval'] . ' sn)</span>'
            : '<span class="badge badge-neutral">Kapalı (Sadece CLI/Webhook)</span>';

        $cliCommand = sprintf('* * * * * %s %s/cron.php >/dev/null 2>&1', PHP_BINARY ?: '/usr/bin/php', $this->config->basePath);
        $siteUrl = rtrim($this->config->string('app.url', ''), '/');
        $webhookUrl = $siteUrl . '/_hb/cron?token=' . $status['secret_token'];

        $health = is_array($status['health'] ?? null) ? $status['health'] : ['status' => 'healthy', 'warnings' => []];
        $healthWarnings = is_array($health['warnings'] ?? null) ? $health['warnings'] : [];
        $healthBannerHtml = '';
        if ($healthWarnings !== []) {
            $itemsHtml = implode('', array_map(static fn(string $w): string => '<li>' . $e($w) . '</li>', $healthWarnings));
            $healthBannerHtml = '<div class="alert alert-warn" role="status"><div><strong>Cron Sağlık Uyarısı (Trafiksiz Garanti Yok):</strong><ul style="margin:.35rem 0 0;padding-left:1.2rem">' . $itemsHtml . '</ul></div></div>';
        } else {
            $healthBannerHtml = '<div class="alert alert-ok" role="status"><strong>Cron Sağlık Durumu Sağlıklı:</strong> Gerçek CLI / Webhook cron aktif çalışıyor.</div>';
        }

        $jobRows = '';
        foreach ($status['jobs'] as $job) {
            $st = (string) $job['last_status'];
            $badgeCls = match ($st) {
                'ok' => 'badge-ok',
                'error' => 'badge-err',
                default => 'badge-neutral',
            };
            $lastRun = $job['last_run_at'] > 0 ? gmdate('Y-m-d H:i:s', (int) $job['last_run_at']) : '—';
            $intervalLabel = $job['interval'] >= 3600
                ? sprintf('%d saat', intdiv((int) $job['interval'], 3600))
                : sprintf('%d dk', max(1, intdiv((int) $job['interval'], 60)));

            $detail = $job['last_error'] !== null
                ? '<span style="color:var(--err)">' . $e((string) $job['last_error']) . '</span>'
                : $e((string) $job['last_summary']);

            $jobRows .= sprintf(
                '<tr>'
                . '<td><strong>%s</strong><div class="sub-path"><code>%s</code> &bull; %s</div></td>'
                . '<td>%s</td>'
                . '<td><span class="badge %s">%s</span><div class="sub-path">%s (%.1f ms)</div></td>'
                . '<td>%s</td>'
                . '<td><form method="post" action="%s" style="margin:0">'
                . '<input type="hidden" name="_csrf" value="%s">'
                . '<input type="hidden" name="job" value="%s">'
                . '<input type="hidden" name="force" value="1">'
                . '<button type="submit" class="btn btn-ghost btn-sm">Çalıştır</button>'
                . '</form></td></tr>',
                $e((string) $job['label']),
                $e((string) $job['name']),
                $e((string) $job['description']),
                $e($intervalLabel),
                $badgeCls,
                $e($st),
                $e($lastRun),
                (float) $job['last_duration_ms'],
                $detail,
                $e($baseUrl . '/run'),
                $e($csrf),
                $e((string) $job['name']),
            );
        }

        $content = <<<HTML
{$healthBannerHtml}
<section class="stats-grid">
<div class="stat-card">
<span class="stat-label">Kayıtlı Cron Görevleri</span>
<span class="stat-value">{$e((string) count($status['jobs']))}</span>
<span class="stat-sub">flock() çakışma korumalı</span>
</div>
<div class="stat-card">
<span class="stat-label">Zamanlanmış Yazılar</span>
<span class="stat-value">{$status['scheduled_posts_pending']}</span>
<span class="stat-sub">Yayın saatini bekleyen</span>
</div>
<div class="stat-card">
<span class="stat-label">Son Tetiklenme</span>
<span class="stat-value" style="font-size:1rem">{$e($lastTickText)}</span>
<span class="stat-sub">Kaynak: {$e($status['last_trigger'])}</span>
</div>
<div class="stat-card">
<span class="stat-label">Pseudo-Cron Modu</span>
<span class="stat-value" style="font-size:1.1rem">{$e($status['pseudo_enabled'] ? 'Aktif' : 'Kapalı')}</span>
<span class="stat-sub">Aralık: {$status['pseudo_interval']} sn (0 ms gecikme)</span>
</div>
</section>

<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Zamanlanmış Görevler</h2>
<div class="row-actions">
<form method="post" action="{$e($baseUrl . '/run')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm">Zamanı Gelenleri Çalıştır</button>
</form>
<form method="post" action="{$e($baseUrl . '/run')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<input type="hidden" name="force" value="1">
<button type="submit" class="btn btn-primary btn-sm">Tümünü Zorla Çalıştır</button>
</form>
</div>
</div>
<div class="table-wrap">
<table>
<thead><tr><th>Görev</th><th>Aralık</th><th>Son Durum</th><th>Sonuç Özeti</th><th>İşlem</th></tr></thead>
<tbody>{$jobRows}</tbody>
</table>
</div>
</section>

<section class="grid-2">
<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Hibrit Pseudo-Cron Ayarları</h2>
{$pseudoBadge}
</div>
<form method="post" action="{$e($baseUrl . '/settings')}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<label class="checkbox-item">
<input type="checkbox" name="cron_pseudo_enabled" value="1"{$pseudoChecked}>
<span>Ziyaretçi yanıtı gönderildikten sonra (<code>onTerminate</code>) hafif Pseudo-Cron çalıştır</span>
</label>
<div class="field">
<label for="cron-interval">Pseudo-Cron Kontrol Aralığı (Saniye — Min 30)</label>
<input id="cron-interval" name="cron_pseudo_interval" type="number" min="30" max="3600" value="{$status['pseudo_interval']}">
</div>
<p style="margin:0;font-size:.82rem;color:var(--fg-muted)">Gerçek sunucu CLI Crontab kurduysanız Pseudo-Cron'u kapatabilirsiniz.</p>
<button type="submit" class="btn btn-primary">Cron Ayarlarını Kaydet</button>
</form>
</article>

<article class="card stack-md">
<div class="card-header">
<h2 class="card-title">Gerçek Sunucu Crontab &amp; Webhook URL</h2>
<form method="post" action="{$e($baseUrl . '/rotate-token')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<button type="submit" class="btn btn-ghost btn-sm">Token Yenile</button>
</form>
</div>
<div class="field">
<label>1. Sunucu CLI Crontab (Önerilen — cPanel / SSH)</label>
<pre style="margin:0;padding:.75rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-size:.8rem;overflow-x:auto"><code>{$e($cliCommand)}</code></pre>
</div>
<div class="field">
<label>2. Gizli HTTP Webhook (Harici Cron / Cloudflare Trigger)</label>
<pre style="margin:0;padding:.75rem;border-radius:8px;background:var(--bg);border:1px solid var(--border);font-size:.8rem;overflow-x:auto"><code>{$e($webhookUrl)}</code></pre>
</div>
</article>
</section>
HTML;

        $content .= $this->jobsCard($this->session->csrfToken);

        return $this->view->render('Hibrit Cron Sistemi', $content, $user, [
            'activeNav' => 'cron',
        ]);
    }

    public function runNow(Request $request): Response
    {
        $force = !empty($request->input('force')) && (string) $request->input('force') !== '0';
        $onlyJob = trim((string) ($request->input('job') ?? ''));

        $report = $this->cron->runDue(
            trigger: 'manual',
            force: $force,
            onlyJob: $onlyJob !== '' ? $onlyJob : null,
        );

        if ($request->wantsJson) {
            return Response::json($report);
        }

        if ($report['locked']) {
            $this->session->flash('warning', 'Başka bir cron işlemi çalışıyor; kısa süre sonra tekrar deneyin.');
        } elseif ($report['failed'] > 0) {
            $this->session->flash('error', sprintf('Cron çalıştı: %d başarılı, %d hatalı, %d atlandı.', $report['ran'], $report['failed'], $report['skipped']));
        } else {
            $this->session->flash('success', sprintf('Cron başarıyla çalıştı: %d görev yürütüldü, %d atlandı.', $report['ran'], $report['skipped']));
        }

        return Response::redirect($this->config->adminPath . '/cron', HttpStatus::SEE_OTHER);
    }

    public function saveSettings(Request $request): Response
    {
        $this->cron->saveSettings($request->allInput());

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'cron.settings', 'settings', null, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'status' => $this->cron->status()]);
        }

        $this->session->flash('success', 'Hibrit Cron ayarları kaydedildi.');

        return Response::redirect($this->config->adminPath . '/cron', HttpStatus::SEE_OTHER);
    }

    public function rotateToken(Request $request): Response
    {
        $token = $this->cron->rotateSecretToken();

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'cron.rotate_token', 'settings', null, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'secret_token' => $token]);
        }

        $this->session->flash('success', 'Yeni Cron Webhook token\'ı oluşturuldu.');

        return Response::redirect($this->config->adminPath . '/cron', HttpStatus::SEE_OTHER);
    }
}
