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
use Core\Security;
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
        private readonly ?Security $security = null,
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

    /**
     * @return ?array{stats: array<string, int>, recent: list<array<string, mixed>>}
     */
    private function queueSummary(): ?array
    {
        if ($this->jobs === null || $this->db === null || !$this->db->tableExists('jobs')) {
            return null;
        }

        $recent = [];
        foreach ($this->jobs->recent(null, 15) as $job) {
            $status = (string) $job['status'];
            $recent[] = [
                ...$job,
                'badge' => match ($status) {
                    JobQueue::DONE => 'badge-ok',
                    JobQueue::DEAD => 'badge-err',
                    JobQueue::RUNNING => 'badge-warn',
                    default => 'badge-neutral',
                },
                'status_label' => match ($status) {
                    JobQueue::DONE => 'Bitti',
                    JobQueue::DEAD => 'Başarısız',
                    JobQueue::RUNNING => 'Çalışıyor',
                    JobQueue::QUEUED => 'Sırada',
                    default => $status,
                },
                'retryable' => $status === JobQueue::DEAD,
            ];
        }
        $stats = $this->jobs->stats();

        return [
            'stats' => [
                'queued' => (int) ($stats[JobQueue::QUEUED] ?? 0),
                'running' => (int) ($stats[JobQueue::RUNNING] ?? 0),
                'dead' => (int) ($stats[JobQueue::DEAD] ?? 0),
            ],
            'recent' => $recent,
        ];
    }

    /**
     * Public secret HTTP Webhook (`GET|POST /_hb/cron` with `X-Cron-Token` header or `?token=...`).
     */
    public function webhook(Request $request): Response
    {
        $token = trim((string) ($request->header('x-cron-token') ?? ($request->queryParam('token') ?? '')));
        if (!$this->cron->verifyWebhookToken($token)) {
            $limit = $this->security?->consumeWindowLimit('cron_webhook_bad', $request->ip, 10, 300);
            if ($limit !== null && !($limit['allowed'] ?? true)) {
                return Response::json(['ok' => false, 'error' => 'Çok fazla hatalı deneme.'], HttpStatus::TOO_MANY_REQUESTS)
                    ->withHeader('Retry-After', (string) ($limit['retry_after'] ?? 300))
                    ->withNoCache();
            }

            return Response::json(['ok' => false, 'error' => 'Geçersiz veya eksik cron token.'], HttpStatus::FORBIDDEN)
                ->withNoCache();
        }

        $onlyJob = trim((string) ($request->queryParam('job') ?? ''));

        $report = $this->cron->runDue(
            trigger: 'webhook',
            force: false,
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

        $baseUrl = $this->config->adminPath . '/cron';
        $csrf = $this->session->csrfToken;

        $lastTickText = $status['last_tick_at'] > 0
            ? gmdate('Y-m-d H:i:s', $status['last_tick_at']) . ' UTC'
            : 'Henüz çalışmadı';
        $pseudoChecked = $status['pseudo_enabled'] ? ' checked' : '';

        $cliCommand = sprintf('* * * * * %s %s/cron.php >/dev/null 2>&1', PHP_BINARY ?: '/usr/bin/php', $this->config->basePath);
        $siteUrl = rtrim($this->config->string('app.url', ''), '/');
        $webhookUrl = sprintf('curl -fsS -X POST -H "X-Cron-Token: %s" %s/_hb/cron', $status['secret_token'], $siteUrl);

        $health = is_array($status['health'] ?? null) ? $status['health'] : ['status' => 'healthy', 'warnings' => []];
        $healthWarnings = is_array($health['warnings'] ?? null) ? $health['warnings'] : [];

        $jobs = [];
        foreach ($status['jobs'] as $job) {
            $st = (string) $job['last_status'];
            $jobs[] = [
                ...$job,
                'badge' => match ($st) {
                    'ok' => 'badge-ok',
                    'error' => 'badge-err',
                    default => 'badge-neutral',
                },
                'status_label' => match ($st) {
                    'ok' => 'Başarılı',
                    'error' => 'Hata',
                    'never' => 'Çalışmadı',
                    default => $st,
                },
                'last_run' => $job['last_run_at'] > 0 ? gmdate('Y-m-d H:i:s', (int) $job['last_run_at']) : '—',
                'interval_label' => $job['interval'] >= 3600
                    ? sprintf('%d saat', intdiv((int) $job['interval'], 3600))
                    : sprintf('%d dk', max(1, intdiv((int) $job['interval'], 60))),
            ];
        }

        $queue = $this->queueSummary();

        $content = $this->view->template('cron/index', compact('baseUrl', 'cliCommand', 'csrf', 'healthWarnings', 'jobs', 'lastTickText', 'pseudoChecked', 'queue', 'status', 'webhookUrl'));

        return $this->view->render('Zamanlanmış görevler', $content, $user, [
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
