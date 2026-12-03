<?php

declare(strict_types=1);

namespace Core;

use Core\Support\Bytes;
use Core\Content\PostRepository;
use Core\Database\SqliteManager;
use Core\Enums\DatabaseDriver;
use Core\Enums\PostStatus;
use Core\Jobs\JobQueue;
use Core\Security\AuditLogger;
use Core\Security\SafetyFlags;
use Core\Seo\BrokenLinkChecker;
use Core\Support\FilesystemProbe;
use FilesystemIterator;
use Modules\Newsletter\NewsletterManager;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Hybrid Cron Engine (`v2.0 Faz 7.2`):
 *  - Supports real server CLI Cron (`php cron.php`), secret HTTP Webhook (`/_hb/cron`),
 *    and zero-latency visitor-triggered Pseudo-Cron (via `App::onTerminate()` after response flush).
 *  - Non-blocking `flock()` mutex prevents overlapping concurrent runs on busy shared hosts.
 *  - Built-in jobs: scheduled post publishing, hourly-batched newsletter queue, and session/cache GC.
 */
final class Cron
{
    private const array DEFAULT_SETTINGS = [
        'cron_pseudo_enabled' => '1',
        'cron_pseudo_interval' => '60',
        'cron_secret_token' => '',
    ];

    public private(set) string $lockFile;

    public private(set) string $stateFile;

    /** @var array<string, array{name: string, label: string, description: string, interval: int, handler: callable(int): array<string, mixed>}> */
    private array $jobs = [];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    public bool $isPseudoCronEnabled {
        get => $this->setting('cron_pseudo_enabled', '1') === '1';
    }

    public int $pseudoIntervalSeconds {
        get => max(30, min(3600, (int) $this->setting('cron_pseudo_interval', '60')));
    }

    public string $secretToken {
        get {
            $token = trim($this->setting('cron_secret_token', ''));
            if ($token === '') {
                $token = $this->rotateSecretToken();
            }

            return $token;
        }
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {
        $cacheRoot = rtrim(
            str_replace('\\', '/', $config->string('paths.cache', $config->basePath . '/storage/cache')),
            '/',
        );
        $this->lockFile = $cacheRoot . '/cron.lock';
        $this->stateFile = $cacheRoot . '/cron_state.json';
    }

    // ========================================================================
    // 1. Job Registration & Built-In Core Tasks
    // ========================================================================

    /**
     * Registers a named recurring cron task.
     *
     * @param callable(int): array<string, mixed> $handler Receives UTC timestamp, returns summary array
     */
    public function registerJob(
        string $name,
        string $label,
        string $description,
        int $intervalSeconds,
        callable $handler,
    ): self {
        $cleanName = preg_replace('/[^a-z0-9_\-]/', '', strtolower(trim($name))) ?? '';
        if ($cleanName === '') {
            return $this;
        }

        $this->jobs[$cleanName] = [
            'name' => $cleanName,
            'label' => $label,
            'description' => $description,
            'interval' => max(30, $intervalSeconds),
            'handler' => $handler,
        ];

        return $this;
    }

    /**
     * Registers HiderBlog's core recurring tasks and allows plugins to attach custom cron jobs.
     */
    public function registerDefaultJobs(App $app): void
    {
        if (isset($this->jobs['publish_scheduled_posts'])) {
            return;
        }

        $this->registerJob(
            name: 'publish_scheduled_posts',
            label: 'Zamanlanmış Yazıları Yayınla',
            description: 'Yayın tarihi gelmiş (scheduled) yazı ve sayfaları otomatik olarak yayına alır ve önbelleği yeniler.',
            intervalSeconds: 60,
            handler: fn(int $nowTs): array => $this->publishDueScheduledPosts($app, $nowTs),
        );

        if ($app->make(\Core\Modules\ModuleRegistry::class)->enabled('newsletter')) {
            $this->registerJob(
                name: 'process_mail_queue',
                label: 'E-Bülten Kuyruğunu İşle',
                description: 'Bekleyen e-bülten partisini saatlik hosting limitini aşmadan gönderir.',
                intervalSeconds: 300,
                handler: static function (int $nowTs) use ($app): array {
                    /** @var NewsletterManager $nl */
                    $nl = $app->make(NewsletterManager::class);
                    $report = $nl->processQueueBatch(null, $nowTs);

                    $summary = match (true) {
                        !empty($report['blocked']) => '[DURAKLATILDI] Otomatik e-bülten gönderimi güvenlik kilidiyle duraklatıldı (kuyruk korundu)',
                        $report['throttled'] => sprintf('Saatlik limit dolu (%d/%d)', $report['sent_last_hour'], $nl->hourlyLimit),
                        default => sprintf('%d gönderildi, %d yeniden denenecek, %d hatalı', $report['sent'], $report['retried'], $report['failed']),
                    };

                    return [
                        'summary' => $summary,
                        'report' => $report,
                    ];
                },
            );

            $this->registerJob(
                name: 'weekly_newsletter_digest',
                label: 'Haftalık E-Bülten Özeti Oluştur',
                description: 'Ayarlanan gün aralığındaki yeni yazılardan otomatik haftalık e-bülten özeti hazırlar ve kuyruğa ekler.',
                intervalSeconds: 86400,
                handler: static function (int $nowTs) use ($app): array {
                    /** @var NewsletterManager $nl */
                    $nl = $app->make(NewsletterManager::class);
                    $res = $nl->enqueueWeeklyDigest($nowTs, false);

                    $summary = match ($res['skipped']) {
                        'disabled' => 'Otomatik haftalık özet kapalı',
                        'not_due' => 'Henüz gönderim periyodu dolmadı',
                        'no_posts' => 'Dönem içinde yeni yayınlanmış yazı yok',
                        'no_subscribers' => 'Aktif abone olmadığı için özet atlandı',
                        default => sprintf('%d yazı derlendi, %d abone kuyruğa eklendi', $res['posts_count'], $res['queued']),
                    };

                    return [
                        'summary' => $summary,
                        'digest' => $res,
                    ];
                },
            );
        }

        $this->registerJob(
            name: 'process_jobs',
            label: 'Arka Plan İşlerini Çalıştır',
            description: 'Kuyruktaki işleri (ör. WordPress içe aktarma) çalıştırır. Trafikle tetiklenen çalışmada en fazla ~1 sn kullanır.',
            intervalSeconds: 60,
            handler: function (int $nowTs) use ($app): array {
                /** @var Database $db */
                $db = $app->make(Database::class);
                if (!$db->tableExists('jobs')) {
                    return ['summary' => 'Kuyruk tablosu yok: veritabanı güncellemesi bekliyor (php migrate.php)'];
                }
                /** @var JobQueue $queue */
                $queue = $app->make(JobQueue::class);
                $pseudo = $this->activeTrigger === 'pseudo';
                $stats = $queue->work(maxJobs: $pseudo ? 3 : 50, timeBudgetMs: $pseudo ? 900.0 : 45_000.0);
                $purged = $queue->purgeFinished();

                return [
                    'summary' => sprintf('%d iş çalıştı (%d bitti, %d devam ediyor, %d hatalı, %d kalıcı hata)%s', $stats['ran'], $stats['done'], $stats['continued'], $stats['failed'], $stats['dead'], $purged > 0 ? sprintf(', %d eski kayıt silindi', $purged) : ''),
                    'stats' => $stats,
                ];
            },
        );

        $this->registerJob(
            name: 'cleanup_expired_storage',
            label: 'Oturum & Süresi Dolan Önbellek Temizliği',
            description: 'Süresi dolmuş oturum dosyalarını ve zaman aşımına uğramış statik önbellek parçalarını temizler.',
            intervalSeconds: 3600,
            handler: fn(int $nowTs): array => $this->cleanupExpiredStorage($app, $nowTs),
        );

        $this->registerJob(
            name: 'check_broken_external_links',
            label: 'Kırık Dış Link Taraması (HTTP HEAD)',
            description: 'Yayınlanmış yazılardaki dış bağlantıları HTTP HEAD ile tarayıp 404/kırık linkleri SEO panelinde listeler.',
            intervalSeconds: 43200,
            handler: function () use ($app): array {
                if ($this->activeTrigger === 'pseudo') {
                    return ['summary' => 'Pseudo-cron modunda dış link taraması atlandı (gerçek cron/panel kullanın)'];
                }
                if (!SafetyFlags::fromConfig($app->config)->outboundHttpAllowed()) {
                    return [
                        'summary' => '[DURAKLATILDI] SSRF koruması nedeniyle otomatik dış link taraması duraklatıldı',
                        'report' => [
                            'checked' => 0,
                            'broken' => 0,
                            'blocked' => true,
                        ],
                    ];
                }

                /** @var BrokenLinkChecker $checker */
                $checker = $app->make(BrokenLinkChecker::class);
                $report = $checker->scanBatch(25);

                return [
                    'summary' => sprintf(
                        '%d dış link tarandı, %d kırık bağlantı tespit edildi',
                        $report['unique_urls_checked'],
                        $report['broken_count'],
                    ),
                    'report' => [
                        'checked' => $report['unique_urls_checked'],
                        'broken' => $report['broken_count'],
                    ],
                ];
            },
        );

        $this->registerJob(
            name: 'cleanup_audit_logs',
            label: 'Denetim Günlüğü Saklama Politikası (Retention)',
            description: 'Yapılandırılan saklama süresini (varsayılan 90 gün) aşan eski denetim kayıtlarını temizler.',
            intervalSeconds: 86400,
            handler: static function () use ($app): array {
                /** @var AuditLogger $audit */
                $audit = $app->make(AuditLogger::class);
                $days = $audit->retentionDays;
                $deleted = $audit->purgeExpired();

                return [
                    'summary' => $days <= 0
                        ? 'Sınırsız saklama politikası aktif (0 kayıt silindi)'
                        : sprintf('%d günden eski %d denetim kaydı temizlendi', $days, $deleted),
                    'report' => [
                        'retention_days' => $days,
                        'deleted' => $deleted,
                    ],
                ];
            },
        );

        if ($this->db->driver === DatabaseDriver::SQLITE) {
            $this->registerJob(
                name: 'sqlite_maintenance',
                label: 'SQLite WAL Checkpoint & Optimize',
                description: 'SQLite WAL günlüğünü ana veritabanına işler ve sorgu planlayıcı istatistiklerini (PRAGMA optimize) günceller.',
                intervalSeconds: 21600,
                handler: static function () use ($app): array {
                    /** @var SqliteManager $sqlite */
                    $sqlite = $app->make(SqliteManager::class);
                    $health = $sqlite->health();
                    $walBytes = (int) ($health['wal_size_bytes'] ?? 0);
                    $mode = $walBytes > 4 * 1024 * 1024 ? 'TRUNCATE' : 'PASSIVE';
                    $cp = $sqlite->checkpoint($mode);
                    $opt = $sqlite->optimize();

                    return [
                        'summary' => sprintf(
                            'WAL %s (%d/%d frame, WAL %s → %s), optimize %.1f ms',
                            $cp['mode'],
                            $cp['checkpointed_frames'],
                            $cp['log_frames'],
                            Bytes::human($cp['wal_size_before']),
                            Bytes::human($cp['wal_size_after']),
                            $opt['duration_ms'],
                        ),
                        'checkpoint' => $cp,
                        'optimize' => $opt,
                    ];
                },
            );
        }

        if ($app->make(\Core\Modules\ModuleRegistry::class)->enabled('reactions')) {
            $this->registerJob(
                name: 'cleanup_reaction_flags',
                label: 'Tepki İşaretleri Temizliği',
                description: 'Günlük tekrar-oy kontrolü için tutulan, artık gereksiz eski tepki işaret dosyalarını siler.',
                intervalSeconds: 86400,
                handler: static function (int $nowTs) use ($app): array {
                    /** @var \Modules\Reactions\ReactionManager $reactions */
                    $reactions = $app->make(\Modules\Reactions\ReactionManager::class);
                    $removed = $reactions->purgeOldFlags($nowTs);

                    return [
                        'summary' => sprintf('%d eski tepki işareti silindi', $removed),
                        'removed' => $removed,
                    ];
                },
            );
        }

        if ($app->make(\Core\Modules\ModuleRegistry::class)->enabled('og_image')) {
            $this->registerJob(
                name: 'cleanup_og_cache',
                label: 'Dinamik OG Görseli Önbellek Temizliği',
                description: '30 günden eski dinamik OG PNG önbellek dosyalarını temizler.',
                intervalSeconds: 86400,
                handler: static function () use ($app): array {
                    /** @var \Core\Media\OgImageGenerator $og */
                    $og = $app->make(\Core\Media\OgImageGenerator::class);
                    $removed = $og->purgeExpired(30);

                    return [
                        'summary' => sprintf('%d eski OG görseli önbellekten temizlendi', $removed),
                        'removed' => $removed,
                    ];
                },
            );
        }

        $this->registerJob(
            name: 'scheduled_backup',
            label: 'Zamanlanmış Otomatik Yedek & Saklama Politikası',
            description: 'Yapılandırılan aralıklarla yedek (opsiyonel AEAD şifreli) alır ve eski arşivleri saklama politikasına göre temizler.',
            intervalSeconds: 3600,
            handler: function () use ($app): array {
                if ($this->activeTrigger === 'pseudo') {
                    return ['summary' => 'Pseudo-cron modunda zamanlanmış yedek atlandı (gerçek CLI cron kullanın)'];
                }
                /** @var BackupManager $backups */
                $backups = $app->make(BackupManager::class);
                $cfg = $backups->scheduleSettings();
                if (!$cfg['enabled']) {
                    return ['summary' => 'Zamanlanmış yedekleme devre dışı'];
                }

                $existing = $backups->list();
                if ($existing !== []) {
                    $latestTs = @filemtime($existing[0]->path) ?: 0;
                    if ($latestTs > 0 && (time() - $latestTs) < $cfg['interval']) {
                        return ['summary' => 'Son yedek henüz güncel (aralık dolmadı)'];
                    }
                }

                if ($cfg['encrypt']) {
                    $res = $backups->createEncryptedBackup($cfg['include_uploads']);
                    $createdName = basename($res['encrypted_path']);
                } else {
                    $createdName = $backups->createBackup($cfg['include_uploads'])->filename;
                }

                $pruned = $backups->pruneOldBackups($cfg['retention_count'], $cfg['retention_days']);

                return [
                    'summary' => sprintf(
                        'Yedek alındı (%s); %d eski arşiv silindi (%d korundu)',
                        $createdName,
                        count($pruned['deleted']),
                        $pruned['kept'],
                    ),
                    'created' => $createdName,
                    'pruned' => $pruned,
                ];
            },
        );

        Event::dispatch('cron.register', $this, $app);
    }

    /**
     * Attaches lightweight Pseudo-Cron execution to `App::onTerminate()` (executes AFTER client response flush).
     */
    public function registerPseudoCronHook(App $app): void
    {
        $app->onTerminate(function (Request $request) use ($app): void {
            if (PHP_SAPI === 'cli' || !$this->isPseudoCronEnabled) {
                return;
            }

            // Skip admin/asset/cron/speculative-prefetch paths to keep pseudo-cron triggers strictly lightweight
            $path = $request->path;
            $secPurpose = strtolower((string) ($request->header('sec-purpose') ?? ''));
            if (
                str_contains($secPurpose, 'prefetch')
                || str_starts_with($path, '/_hb/')
                || str_starts_with($path, '/assets/')
                || str_starts_with($path, '/theme-assets/')
            ) {
                return;
            }

            $this->maybeRunPseudoCron();
        });
    }

    // ========================================================================
    // 2. Execution Engine (Mutex-Protected Due Runner & Pseudo-Cron Gate)
    // ========================================================================

    /**
     * Lightweight visitor-triggered Pseudo-Cron check: returns immediately if interval hasn't elapsed.
     *
     * @return array<string, mixed>|null Null when skipped before interval; execution report when triggered
     */
    public function maybeRunPseudoCron(?int $nowTs = null): ?array
    {
        if (!$this->isPseudoCronEnabled) {
            return null;
        }

        $ts = $nowTs ?? time();
        $state = $this->readState();
        $lastTick = (int) ($state['last_tick_at'] ?? 0);

        if (($ts - $lastTick) < $this->pseudoIntervalSeconds) {
            return null;
        }

        return $this->runDue(trigger: 'pseudo', force: false, onlyJob: null, nowTs: $ts);
    }

    /**
     * Runs all due registered cron jobs under a non-blocking exclusive `flock()` mutex.
     *
     * @return array{
     *     ok: bool,
     *     locked: bool,
     *     trigger: string,
     *     ran: int,
     *     skipped: int,
     *     failed: int,
     *     jobs: array<string, array<string, mixed>>
     * }
     */
    /** Trigger of the run in progress ('cli', 'pseudo', 'webhook'); lets jobs size their work. */
    public private(set) string $activeTrigger = 'cli';

    public function runDue(
        string $trigger = 'cli',
        bool $force = false,
        ?string $onlyJob = null,
        ?int $nowTs = null,
        ?int $maxJobs = null,
        ?float $timeBudgetMs = null,
    ): array {
        $ts = $nowTs ?? time();
        $this->activeTrigger = $trigger;
        $isPseudo = $trigger === 'pseudo';
        $effectiveMaxJobs = $maxJobs ?? ($isPseudo ? 2 : 0);
        $effectiveBudgetMs = $timeBudgetMs ?? ($isPseudo ? 1500.0 : 0.0);
        $runStartNs = hrtime(true);

        $this->ensureCacheDir();

        $lockFp = @fopen($this->lockFile, 'c+');
        if (!is_resource($lockFp)) {
            return [
                'ok' => false,
                'locked' => true,
                'trigger' => $trigger,
                'ran' => 0,
                'skipped' => count($this->jobs),
                'failed' => 0,
                'bounded_stopped' => false,
                'jobs' => [],
            ];
        }

        if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
            fclose($lockFp);

            return [
                'ok' => true,
                'locked' => true,
                'trigger' => $trigger,
                'ran' => 0,
                'skipped' => count($this->jobs),
                'failed' => 0,
                'bounded_stopped' => false,
                'jobs' => [],
            ];
        }

        try {
            $state = $this->readState();
            $jobStates = is_array($state['jobs'] ?? null) ? $state['jobs'] : [];

            $ran = 0;
            $skipped = 0;
            $failed = 0;
            $boundedStopped = false;
            $results = [];

            // A bounded run (pseudo-cron: at most N jobs per request) takes the most overdue jobs first.
            // In registration order the two every-minute jobs would take both slots on every request and
            // daily jobs (cleanup, backups, link scan) would never run on hosts without a real cron.
            $order = array_keys($this->jobs);
            if (!$force && ($effectiveMaxJobs > 0 || $effectiveBudgetMs > 0.0)) {
                $overdue = [];
                foreach ($order as $name) {
                    $last = (int) ((is_array($jobStates[$name] ?? null) ? $jobStates[$name] : [])['last_run_at'] ?? 0);
                    $overdue[$name] = ($ts - $last) / max(1, (int) $this->jobs[$name]['interval']);
                }
                usort($order, static fn(string $a, string $b): int => $overdue[$b] <=> $overdue[$a]);
            }

            foreach ($order as $name) {
                $job = $this->jobs[$name];
                if ($onlyJob !== null && $onlyJob !== '' && $onlyJob !== $name) {
                    continue;
                }

                $prevJobState = is_array($jobStates[$name] ?? null) ? $jobStates[$name] : [];
                $lastRunAt = (int) ($prevJobState['last_run_at'] ?? 0);
                $isDue = $force || ($ts - $lastRunAt) >= $job['interval'];

                if (!$isDue) {
                    $skipped++;
                    $results[$name] = ['status' => 'skipped', 'next_in_seconds' => $job['interval'] - ($ts - $lastRunAt)];
                    continue;
                }

                if ($effectiveMaxJobs > 0 && $ran >= $effectiveMaxJobs) {
                    $boundedStopped = true;
                    $skipped++;
                    $results[$name] = ['status' => 'deferred_budget', 'reason' => 'max_jobs_reached'];
                    continue;
                }

                if ($effectiveBudgetMs > 0.0 && $ran > 0) {
                    $totalElapsedMs = (hrtime(true) - $runStartNs) / 1_000_000;
                    if ($totalElapsedMs >= $effectiveBudgetMs) {
                        $boundedStopped = true;
                        $skipped++;
                        $results[$name] = ['status' => 'deferred_budget', 'reason' => 'time_budget_exceeded'];
                        continue;
                    }
                }

                $startNs = hrtime(true);
                try {
                    $out = ($job['handler'])($ts);
                    $durationMs = round((hrtime(true) - $startNs) / 1_000_000, 1);
                    $summary = is_string($out['summary'] ?? null) ? $out['summary'] : 'Tamamlandı';

                    $jobStates[$name] = [
                        'last_run_at' => $ts,
                        'last_duration_ms' => $durationMs,
                        'last_status' => 'ok',
                        'last_summary' => $summary,
                        'last_error' => null,
                        'run_count' => ((int) ($prevJobState['run_count'] ?? 0)) + 1,
                    ];

                    $results[$name] = array_merge(['status' => 'ok', 'duration_ms' => $durationMs, 'summary' => $summary], $out);
                    $ran++;
                } catch (Throwable $e) {
                    $durationMs = round((hrtime(true) - $startNs) / 1_000_000, 1);
                    $jobStates[$name] = [
                        'last_run_at' => $ts,
                        'last_duration_ms' => $durationMs,
                        'last_status' => 'error',
                        'last_summary' => 'Hata oluştu',
                        'last_error' => $e->getMessage(),
                        'run_count' => ((int) ($prevJobState['run_count'] ?? 0)) + 1,
                    ];

                    $results[$name] = ['status' => 'error', 'duration_ms' => $durationMs, 'error' => $e->getMessage()];
                    $failed++;
                }
            }

            // Report in registration order, whatever order the jobs ran in.
            $results = array_replace(array_intersect_key(array_fill_keys(array_keys($this->jobs), null), $results), $results);

            $state['last_tick_at'] = $ts;
            $state['last_trigger'] = $trigger;
            if ($trigger === 'cli') {
                $state['last_cli_tick_at'] = $ts;
                $state['cli_runs_total'] = ((int) ($state['cli_runs_total'] ?? 0)) + 1;
            } elseif ($trigger === 'webhook') {
                $state['last_webhook_tick_at'] = $ts;
                $state['webhook_runs_total'] = ((int) ($state['webhook_runs_total'] ?? 0)) + 1;
            } elseif ($trigger === 'pseudo') {
                $state['last_pseudo_tick_at'] = $ts;
                $state['pseudo_runs_total'] = ((int) ($state['pseudo_runs_total'] ?? 0)) + 1;
            }
            $state['jobs'] = $jobStates;
            $this->writeState($state);

            $report = [
                'ok' => $failed === 0,
                'locked' => false,
                'trigger' => $trigger,
                'ran' => $ran,
                'skipped' => $skipped,
                'failed' => $failed,
                'bounded_stopped' => $boundedStopped,
                'jobs' => $results,
            ];

            Event::dispatch('cron.after_run', $report);

            return $report;
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    // ========================================================================
    // 3. Built-In Task Implementations
    // ========================================================================

    /**
     * Publishes all `scheduled` posts/pages whose `published_at <= now`.
     *
     * @return array{summary: string, published_count: int, published_ids: list<int>}
     */
    private function publishDueScheduledPosts(App $app, int $nowTs): array
    {
        $nowSql = gmdate('Y-m-d H:i:s', $nowTs);
        $dueRows = $this->db->table('posts')
            ->select('id')
            ->where('status', PostStatus::SCHEDULED->value)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', $nowSql)
            ->orderBy('published_at', 'ASC')
            ->limit(50)
            ->get();

        if ($dueRows === []) {
            return ['summary' => 'Zamanı gelen yazı yok', 'published_count' => 0, 'published_ids' => []];
        }

        /** @var PostRepository $posts */
        $posts = $app->make(PostRepository::class);
        $publishedIds = [];

        foreach ($dueRows as $row) {
            $id = (int) $row['id'];
            $affected = $this->db->table('posts')
                ->where('id', $id)
                ->where('status', PostStatus::SCHEDULED->value)
                ->update([
                    'status' => PostStatus::PUBLISHED->value,
                    'updated_at' => $nowSql,
                ]);

            if ($affected > 0) {
                $publishedIds[] = $id;
                $updated = $posts->findById($id);
                if ($updated !== null) {
                    Event::dispatch('post.published', $updated, 'scheduled_publish');
                    Event::dispatch('post.after_save', $updated, 'scheduled_publish');
                }
            }
        }

        return [
            'summary' => sprintf('%d zamanlanmış yazı yayınlandı', count($publishedIds)),
            'published_count' => count($publishedIds),
            'published_ids' => $publishedIds,
        ];
    }

    /**
     * Purges expired sessions and expired static cache files.
     *
     * @return array{summary: string, sessions_removed: int, cache_removed: int}
     */
    private function cleanupExpiredStorage(App $app, int $nowTs): array
    {
        $sessionsRemoved = 0;
        if ($app->has(Session::class)) {
            /** @var Session $session */
            $session = $app->make(Session::class);
            $sessionsRemoved = $session->garbageCollect();
        }

        $cacheRemoved = 0;
        if ($app->has(Cache::class)) {
            /** @var Cache $cache */
            $cache = $app->make(Cache::class);
            $cacheRemoved = $this->pruneExpiredCachePages($cache, $nowTs);
        }

        $rateLimitRemoved = $this->pruneExpiredRateLimits($app, $nowTs);
        $analyticsRemoved = $this->pruneOldAnalyticsDirs($app, gmdate('Y-m-d', $nowTs));

        return [
            'summary' => sprintf(
                '%d oturum, %d önbellek, %d oran-sınırı ve %d eski analitik klasörü temizlendi',
                $sessionsRemoved,
                $cacheRemoved,
                $rateLimitRemoved,
                $analyticsRemoved,
            ),
            'sessions_removed' => $sessionsRemoved,
            'cache_removed' => $cacheRemoved,
            'ratelimits_removed' => $rateLimitRemoved,
            'analytics_dirs_removed' => $analyticsRemoved,
        ];
    }

    private function pruneExpiredRateLimits(App $app, int $nowTs): int
    {
        $dir = $app->storagePath('ratelimit');
        if (!is_dir($dir)) {
            return 0;
        }

        $removed = 0;
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $raw = @file_get_contents($file);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            $expiresAt = is_array($decoded) ? (int) ($decoded['expires_at'] ?? 0) : 0;
            $blockedUntil = is_array($decoded) ? (int) ($decoded['blocked_until'] ?? 0) : 0;
            $deadline = max($expiresAt, $blockedUntil);
            $mtime = @filemtime($file) ?: 0;
            if (($deadline > 0 && $deadline <= $nowTs) || ($deadline === 0 && $mtime > 0 && ($nowTs - $mtime) >= 86400)) {
                if (@unlink($file)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    private function pruneOldAnalyticsDirs(App $app, string $currentDate): int
    {
        $baseDir = $app->storagePath('cache/analytics');
        if (!is_dir($baseDir)) {
            return 0;
        }

        $removed = 0;
        foreach (@scandir($baseDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === $currentDate) {
                continue;
            }
            $dir = $baseDir . '/' . $entry;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.u') ?: [] as $f) {
                @unlink($f);
            }
            if (@rmdir($dir)) {
                $removed++;
            }
        }

        return $removed;
    }

    private function pruneExpiredCachePages(Cache $cache, int $nowTs): int
    {
        $removed = 0;
        if (is_dir($cache->pagesDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($cache->pagesDir, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $file) {
                $path = $file->getPathname();
                if (!str_ends_with($path, '.meta.json')) {
                    continue;
                }
                $raw = @file_get_contents($path);
                $meta = is_string($raw) ? json_decode($raw, true) : null;
                $expiresAt = is_array($meta) ? (int) ($meta['expires_at'] ?? 0) : 0;
                $urlPath = is_array($meta) ? (string) ($meta['path'] ?? '') : '';
                if ($expiresAt > 0 && $expiresAt <= $nowTs && $urlPath !== '' && $cache->purgePath($urlPath)) {
                    $removed++;
                }
            }
        }

        if (is_dir($cache->fragmentsDir)) {
            foreach (glob($cache->fragmentsDir . '/*.json') ?: [] as $frag) {
                $raw = @file_get_contents($frag);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                $expiresAt = is_array($decoded) ? (int) ($decoded['expires_at'] ?? 0) : 0;
                if ($expiresAt > 0 && $expiresAt <= $nowTs && @unlink($frag)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    // ========================================================================
    // 4. Status Inspection, Webhook Token & Settings
    // ========================================================================

    /**
     * Computes explicit scheduler health & zero-traffic SLA warnings.
     *
     * @return array{
     *     status: string,
     *     traffic_dependent: bool,
     *     cli_cron_recommended: bool,
     *     last_real_cron_at: int,
     *     last_pseudo_tick_at: int,
     *     overdue_scheduled_posts: int,
     *     warnings: list<string>
     * }
     */
    public function healthStatus(?int $nowTs = null): array
    {
        $ts = $nowTs ?? time();
        $state = $this->readState();
        $lastCliAt = (int) ($state['last_cli_tick_at'] ?? 0);
        $lastWebhookAt = (int) ($state['last_webhook_tick_at'] ?? 0);
        $lastPseudoAt = (int) ($state['last_pseudo_tick_at'] ?? 0);
        $lastRealAt = max($lastCliAt, $lastWebhookAt);
        $lastAnyAt = max($lastRealAt, (int) ($state['last_tick_at'] ?? 0));

        $overdueCount = 0;
        try {
            $nowSql = gmdate('Y-m-d H:i:s', $ts);
            $overdueRow = $this->db->fetchOne(
                "SELECT COUNT(*) AS c FROM posts WHERE status = ? AND published_at IS NOT NULL AND published_at <= ?",
                [PostStatus::SCHEDULED->value, $nowSql],
            );
            $overdueCount = (int) ($overdueRow['c'] ?? 0);
        } catch (Throwable) {
            // Pre-install or DB unavailable.
        }

        $warnings = [];
        $hasRecentRealCron = $lastRealAt > 0 && ($ts - $lastRealAt) <= 7200;
        if (!$hasRecentRealCron) {
            $warnings[] = $this->isPseudoCronEnabled
                ? 'Gerçek CLI/Webhook cron son 2 saatte tespit edilmedi; yalnızca Pseudo-Cron ziyaretçi trafiğine bağımlıdır ve trafik yokken zamanlanmış görevler garanti edilmez.'
                : 'Hem Pseudo-Cron kapalı hem gerçek CLI/Webhook cron sinyali yok; zamanlanmış görevler ve önbellek temizliği çalışmayacaktır.';
        }

        if ($overdueCount > 0) {
            $warnings[] = sprintf('%d adet yayın saati geçmiş ancak henüz yayınlanmamış zamanlanmış yazı bekliyor.', $overdueCount);
        }

        if ($lastAnyAt > 0 && ($ts - $lastAnyAt) > max(600, $this->pseudoIntervalSeconds * 4)) {
            $warnings[] = 'Cron uzun süredir tetiklenmedi (trafik yok veya crontab durmuş olabilir).';
        }

        return [
            'status' => $warnings === [] ? 'healthy' : 'warning',
            'traffic_dependent' => !$hasRecentRealCron,
            'cli_cron_recommended' => !$hasRecentRealCron,
            'last_real_cron_at' => $lastRealAt,
            'last_pseudo_tick_at' => $lastPseudoAt,
            'overdue_scheduled_posts' => $overdueCount,
            'warnings' => $warnings,
        ];
    }

    /**
     * Returns live status of all registered cron jobs & recent execution metadata for the Admin Panel.
     *
     * @return array{
     *     last_tick_at: int,
     *     last_trigger: string,
     *     last_cli_tick_at: int,
     *     last_webhook_tick_at: int,
     *     last_pseudo_tick_at: int,
     *     scheduled_posts_pending: int,
     *     pseudo_enabled: bool,
     *     pseudo_interval: int,
     *     secret_token: string,
     *     health: array<string, mixed>,
     *     jobs: list<array<string, mixed>>
     * }
     */
    public function status(): array
    {
        $state = $this->readState();
        $jobStates = is_array($state['jobs'] ?? null) ? $state['jobs'] : [];

        $jobsList = [];
        foreach ($this->jobs as $name => $job) {
            $st = is_array($jobStates[$name] ?? null) ? $jobStates[$name] : [];
            $jobsList[] = [
                'name' => $name,
                'label' => $job['label'],
                'description' => $job['description'],
                'interval' => $job['interval'],
                'last_run_at' => (int) ($st['last_run_at'] ?? 0),
                'last_duration_ms' => (float) ($st['last_duration_ms'] ?? 0.0),
                'last_status' => (string) ($st['last_status'] ?? 'never'),
                'last_summary' => (string) ($st['last_summary'] ?? 'Henüz çalışmadı'),
                'last_error' => is_string($st['last_error'] ?? null) ? $st['last_error'] : null,
                'run_count' => (int) ($st['run_count'] ?? 0),
            ];
        }

        $scheduledCount = $this->db->table('posts')
            ->where('status', PostStatus::SCHEDULED->value)
            ->count();

        return [
            'last_tick_at' => (int) ($state['last_tick_at'] ?? 0),
            'last_trigger' => (string) ($state['last_trigger'] ?? '—'),
            'last_cli_tick_at' => (int) ($state['last_cli_tick_at'] ?? 0),
            'last_webhook_tick_at' => (int) ($state['last_webhook_tick_at'] ?? 0),
            'last_pseudo_tick_at' => (int) ($state['last_pseudo_tick_at'] ?? 0),
            'scheduled_posts_pending' => $scheduledCount,
            'pseudo_enabled' => $this->isPseudoCronEnabled,
            'pseudo_interval' => $this->pseudoIntervalSeconds,
            'secret_token' => $this->secretToken,
            'health' => $this->healthStatus(),
            'jobs' => $jobsList,
        ];
    }

    public function verifyWebhookToken(string $candidate): bool
    {
        $expected = $this->secretToken;

        return $expected !== '' && $candidate !== '' && hash_equals($expected, trim($candidate));
    }

    public function rotateSecretToken(): string
    {
        $newToken = bin2hex(random_bytes(24));
        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'cron_secret_token',
                'setting_value' => $newToken,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
        $this->settingsCache = null;

        return $newToken;
    }

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $pairs = [
            'cron_pseudo_enabled' => !empty($input['cron_pseudo_enabled']) && (string) $input['cron_pseudo_enabled'] !== '0' ? '1' : '0',
            'cron_pseudo_interval' => (string) max(30, min(3600, (int) ($input['cron_pseudo_interval'] ?? 60))),
        ];

        foreach ($pairs as $key => $value) {
            $this->db->table('settings')->upsert(
                [
                    'setting_key' => $key,
                    'setting_value' => $value,
                    'autoload' => 1,
                ],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }

        $this->settingsCache = null;
    }

    // ========================================================================
    // Internal State & Settings Helpers
    // ========================================================================

    /**
     * @return array<string, mixed>
     */
    private function readState(): array
    {
        if (!FilesystemProbe::isReadableFile($this->stateFile)) {
            return [];
        }

        $raw = @file_get_contents($this->stateFile);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function writeState(array $state): void
    {
        $this->ensureCacheDir();
        $encoded = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($encoded)) {
            return;
        }

        $tmp = $this->stateFile . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
            if (!@rename($tmp, $this->stateFile)) {
                @unlink($tmp);
            }
        }
    }

    private function ensureCacheDir(): void
    {
        $dir = dirname($this->stateFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }

    /**
     * @return array<string, string>
     */
    private function loadSettings(): array
    {
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }

        $loaded = self::DEFAULT_SETTINGS;

        try {
            $rows = $this->db->table('settings')
                ->where('setting_key', 'LIKE', 'cron_%')
                ->get();

            foreach ($rows as $row) {
                $k = (string) ($row['setting_key'] ?? '');
                if ($k !== '' && array_key_exists('setting_value', $row) && $row['setting_value'] !== null) {
                    $loaded[$k] = (string) $row['setting_value'];
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to defaults during early bootstrap.
        }

        $this->settingsCache = $loaded;

        return $this->settingsCache;
    }
}
