<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Jobs\JobQueue;
use Core\Request;
use Core\Response;
use Core\Session;
use Modules\WpImporter\MigrationReport;
use Modules\WpImporter\WpImportJob;
use Modules\WpImporter\WpWxrImporter;
use Throwable;

/**
 * Admin panel controller for WordPress WXR (.xml) migration.
 */
final class MigrationAdminController
{
    private const int MAX_XML_BYTES = 32 * 1024 * 1024; // 32 MB

    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly WpWxrImporter $importer,
        private readonly ?JobQueue $jobs = null,
        private readonly ?MigrationReport $report = null,
    ) {}

    /**
     * Old address → new address check for everything imported; ?format=csv downloads it.
     */
    public function report(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $data = $this->report?->build() ?? ['rows' => [], 'summary' => [], 'ok' => 0, 'problems' => 0];
        if ($request->queryParam('format') === 'csv') {
            return (new Response(MigrationReport::toCsv($data['rows']), HttpStatus::OK, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="goc-raporu-' . gmdate('Y-m-d') . '.csv"',
            ]))->withNoCache();
        }

        $statusLabels = array_map(static fn(array $s): string => $s[0], MigrationReport::STATUSES);
        $statusOk = array_map(static fn(array $s): bool => $s[1], MigrationReport::STATUSES);
        $baseUrl = $this->config->adminPath . '/import';
        $shown = array_slice($data['rows'], 0, 500);

        return $this->view->page('Göç Raporu', 'import/report', [
            'summary' => $data['summary'],
            'okCount' => $data['ok'],
            'problemCount' => $data['problems'],
            'total' => count($data['rows']),
            'rows' => $shown,
            'statusLabels' => $statusLabels,
            'statusOk' => $statusOk,
            'baseUrl' => $baseUrl,
        ], $user, ['activeNav' => 'import']);
    }

    public function index(Request $request): Response
    {
        $jobId = (int) ($request->queryParam('job') ?? 0);

        return $this->renderPage($jobId > 0 ? $jobId : null);
    }

    /**
     * Runs the next bounded step of an import job and reports progress (polled by the import page).
     */
    public function step(Request $request): Response
    {
        $id = (int) $request->routeParam('id', '0');
        $job = $this->jobs?->find($id);
        if ($this->jobs === null || $job === null || $job['type'] !== WpImportJob::TYPE) {
            return Response::error(HttpStatus::NOT_FOUND, 'İçe aktarma işi bulunamadı.', $request->wantsJson);
        }

        if (in_array($job['status'], [JobQueue::QUEUED, JobQueue::RUNNING], true)) {
            $job = $this->jobs->runOne($id, 8_000.0)['job'] ?? $job;
        }

        if (!$request->wantsJson) {
            return Response::redirect($this->config->adminPath . '/import?job=' . $id, HttpStatus::SEE_OTHER);
        }

        return Response::json(self::jobView($job))->withNoCache();
    }

    public function importWordpress(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $file = $request->file('wxr_file');
        if ($file === null || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $err = 'Lütfen geçerli bir WordPress dışa aktarım (.xml) dosyası seçin.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $err);
            return Response::redirect($this->config->adminPath . '/import', HttpStatus::SEE_OTHER);
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $size = is_file($tmpPath) ? (int) filesize($tmpPath) : 0;
        if ($size <= 0 || $size > self::MAX_XML_BYTES) {
            $err = 'XML dosyası boş veya 32 MB sınırını aşıyor.';
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $err);
            return Response::redirect($this->config->adminPath . '/import', HttpStatus::SEE_OTHER);
        }

        $options = [
            'lang' => trim((string) ($request->input('lang') ?? $this->config->defaultLocale)),
            'download_images' => (bool) $request->input('download_images'),
            'create_redirects' => (bool) $request->input('create_redirects'),
            'import_comments' => (bool) $request->input('import_comments'),
        ];

        try {
            if ($this->jobs === null) {
                throw new \RuntimeException('İş kuyruğu kullanılamıyor.');
            }

            // Keep a private copy of the XML for the background job (storage/ is not web-accessible).
            $dir = $this->config->string('paths.storage', $this->config->basePath . '/storage') . '/imports';
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new \RuntimeException('storage/imports dizini oluşturulamadı.');
            }
            $stored = $dir . '/wxr-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.xml';
            $moved = is_uploaded_file($tmpPath) ? @move_uploaded_file($tmpPath, $stored) : (PHP_SAPI === 'cli' && @copy($tmpPath, $stored));
            if (!$moved) {
                throw new \RuntimeException('Yüklenen dosya saklanamadı.');
            }

            $jobId = $this->jobs->enqueue(WpImportJob::TYPE, [
                'file' => $stored,
                'author_id' => $user->id,
                'options' => $options,
                'state' => WpWxrImporter::newState(),
            ], maxAttempts: 3);
            $this->auth->recordAudit($user->id, 'migration.wordpress_wxr.queued', 'job', $jobId, ['options' => $options, 'bytes' => $size], $request->ip);

            if ($request->wantsJson) {
                return Response::json([
                    'ok' => true,
                    'job_id' => $jobId,
                    'step_url' => $this->config->adminPath . '/import/jobs/' . $jobId . '/step',
                ], HttpStatus::ACCEPTED);
            }

            $this->session->flash('success', 'İçe aktarma kuyruğa alındı. Bu sayfa açıkken parça parça ilerler; kapatırsanız cron ile devam eder.');

            return Response::redirect($this->config->adminPath . '/import?job=' . $jobId, HttpStatus::SEE_OTHER);
        } catch (Throwable $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'İçe aktarma başlatılamadı: ' . $e->getMessage());

            return Response::redirect($this->config->adminPath . '/import', HttpStatus::SEE_OTHER);
        }
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private static function jobView(array $job): array
    {
        $progress = is_array($job['progress'] ?? null) ? $job['progress'] : [];
        $total = (int) ($progress['total'] ?? 0);
        $handled = (int) ($progress['handled'] ?? 0);

        return [
            'id' => (int) $job['id'],
            'status' => (string) $job['status'],
            'finished' => in_array($job['status'], [JobQueue::DONE, JobQueue::DEAD], true),
            'total' => $total,
            'handled' => $handled,
            'percent' => $total > 0 ? min(100, (int) floor($handled * 100 / $total)) : ($job['status'] === JobQueue::DONE ? 100 : 0),
            'report' => $progress['report'] ?? null,
            'error' => $job['last_error'] ?? null,
            'attempts' => (int) ($job['attempts'] ?? 0),
        ];
    }

    private function renderPage(?int $jobId = null): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/import';
        $csrf = $this->session->csrfToken;

        $locales = array_values(array_filter(
            $this->config->array('app.locales', ['tr', 'en']),
            static fn(mixed $v): bool => is_string($v) && $v !== '',
        ));
        if ($locales === []) {
            $locales = ['tr', 'en'];
        }

        $langOptions = '';
        foreach ($locales as $loc) {
            $sel = $loc === $this->config->defaultLocale ? ' selected' : '';
            $langOptions .= '<option value="' . $e($loc) . '"' . $sel . '>' . $e(strtoupper($loc)) . '</option>';
        }


        $jobHtml = '';
        $job = $jobId !== null ? $this->jobs?->find($jobId) : null;
        if ($job !== null && $job['type'] === WpImportJob::TYPE) {
            $view = self::jobView($job);
            $stepUrl = $baseUrl . '/jobs/' . $view['id'] . '/step';
            $statusLabel = match ($view['status']) {
                JobQueue::DONE => 'Tamamlandı',
                JobQueue::DEAD => 'Başarısız',
                default => 'Devam ediyor',
            };
            $r = is_array($view['report']) ? $view['report'] : [];
            $errorHtml = $view['error'] !== null ? '<div class="alert alert-err" role="alert">' . $e((string) $view['error']) . '</div>' : '';
            $runner = $view['finished'] ? '' : ' data-job-runner data-step-url="' . $e($stepUrl) . '" data-csrf="' . $e($csrf) . '"';
            $continueBtn = $view['finished'] ? '' : '<form method="post" action="' . $e($stepUrl) . '"><input type="hidden" name="_csrf" value="' . $e($csrf) . '"><button type="submit" class="btn btn-ghost btn-sm">Sonraki adımı çalıştır</button></form>';
            $jobHtml = '<section class="card stack-md"' . $runner . '>'
                . '<div class="card-header"><h2 class="card-title">İçe Aktarma #' . $view['id'] . '</h2><span class="badge badge-neutral" data-job-status>' . $e($statusLabel) . '</span></div>'
                . '<progress max="100" value="' . $view['percent'] . '" style="width:100%" data-job-progress aria-label="İlerleme"></progress>'
                . '<p style="margin:0;font-size:.9rem" data-job-text>' . sprintf('%d / %d öğe işlendi', $view['handled'], $view['total']) . '</p>'
                . sprintf(
                    '<p style="margin:0;font-size:.85rem;color:var(--fg-muted)" data-job-counts>Yazı %d &bull; Sayfa %d &bull; Görsel %d &bull; Yönlendirme %d &bull; Yorum %d &bull; Atlanan %d &bull; Düzeltilen iç bağlantı %d</p>',
                    (int) ($r['posts_imported'] ?? 0),
                    (int) ($r['pages_imported'] ?? 0),
                    (int) ($r['media_migrated'] ?? 0),
                    (int) ($r['redirects_created'] ?? 0),
                    (int) ($r['comments_imported'] ?? 0),
                    (int) ($r['skipped'] ?? 0),
                    (int) ($r['links_rewritten'] ?? 0),
                )
                . $errorHtml
                . $continueBtn
                . ($view['status'] === JobQueue::DONE ? '<p style="margin:0"><a class="btn btn-primary btn-sm" href="' . $e($baseUrl . '/report') . '">Göç raporunu aç: eski adresler yeni sitede çalışıyor mu?</a></p>' : '')
                . '</section>';
        }

        $hasImports = $this->report?->hasItems() ?? false;
        $content = $this->view->template('import/render-page', compact('baseUrl', 'csrf', 'jobHtml', 'langOptions', 'hasImports'));

        return $this->view->render('WordPress Göç Motoru', $content, $user, [
            'activeNav' => 'import',
        ]);
    }
}
