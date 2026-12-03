<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\BackupManager;
use Core\Cache;
use Core\Config;
use Core\Cron;
use Core\Content\ContentDecayRadar;
use Core\Database;
use Core\Database\SchemaUpdater;
use Core\Database\SqliteManager;
use Core\Enums\DatabaseDriver;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Event;
use Core\MaintenanceMode;
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Security\AuthorizationPolicy;
use Core\Security\TransactionalMailer;
use Core\SeoEngine;
use Core\Session;
use Modules\Analytics\AnalyticsEngine;

/**
 * The panel's home ("üs"): greeting, system status lights, today's traffic, what is waiting, recent work.
 */
final class DashboardController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Database $db,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Cache $cache,
        private readonly Session $session,
        private readonly Security $security,
        private readonly ContentDecayRadar $decay,
        private readonly SqliteManager $sqlite,
        private readonly MaintenanceMode $maintenance,
        private readonly AuthorizationPolicy $authz,
        private readonly ?ModuleRegistry $modules = null,
        private readonly ?SchemaUpdater $schema = null,
        private readonly ?TransactionalMailer $mailer = null,
        private readonly ?Cron $cron = null,
        private readonly ?BackupManager $backups = null,
        private readonly ?SeoEngine $seo = null,
        private readonly ?AnalyticsEngine $analytics = null,
    ) {}

    public function purgeCache(Request $request): Response
    {
        $cleared = $this->cache->purgeAll();
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'cache.purge_all', 'cache', null, $cleared, $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'cleared' => $cleared]);
        }

        $this->session->flash(
            'success',
            sprintf('Önbellek temizlendi (%d statik sayfa, %d parça + LiteSpeed Purge).', $cleared['pages'], $cleared['fragments']),
        );

        return Response::redirect($this->config->adminPath, HttpStatus::SEE_OTHER);
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $postCounts = [];
        foreach ($this->db->fetchAll('SELECT type, status, COUNT(*) AS cnt FROM posts GROUP BY type, status') as $row) {
            $postCounts[(string) ($row['type'] ?? '')][(string) ($row['status'] ?? '')] = (int) ($row['cnt'] ?? 0);
        }
        $publishedPosts = $postCounts['post']['published'] ?? 0;
        $draftPosts = $postCounts['post']['draft'] ?? 0;
        $totalPages = array_sum($postCounts['page'] ?? []);
        $pendingReviewCount = $postCounts['post'][PostStatus::PENDING_REVIEW->value] ?? 0;
        $scheduledCount = $postCounts['post'][PostStatus::SCHEDULED->value] ?? 0;
        $totalMedia = $this->db->table('media')->count();
        $pendingComments = $this->db->table('comments')->where('status', 'pending')->count();
        $totalTaxonomies = $this->db->table('taxonomies')->count();

        $recentPosts = $this->db->table('posts')
            ->select('id', 'title', 'slug', 'lang', 'type', 'status', 'updated_at')
            ->orderBy('updated_at', 'DESC')
            ->limit(5)
            ->get();

        $recentAudits = $this->db->table('audit_logs')
            ->select('action', 'ip_address', 'created_at')
            ->orderBy('id', 'DESC')
            ->limit(6)
            ->get();

        if ($request->wantsJson) {
            return Response::json([
                'stats' => [
                    'published_posts' => $publishedPosts,
                    'draft_posts' => $draftPosts,
                    'pages' => $totalPages,
                    'taxonomies' => $totalTaxonomies,
                    'media' => $totalMedia,
                    'pending_comments' => $pendingComments,
                ],
                'recent_posts' => $recentPosts,
                'recent_audits' => $recentAudits,
            ]);
        }

        $myDrafts = $this->db->table('posts')
            ->select('id', 'title', 'type', 'updated_at')
            ->where('author_id', $user->id)
            ->where('status', 'draft')
            ->orderBy('updated_at', 'DESC')
            ->limit(5)
            ->get();

        $editUrl = fn(array $p): string => $this->config->adminPath . '/' . (((string) ($p['type'] ?? 'post')) === 'page' ? 'pages' : 'posts') . '/' . (int) $p['id'] . '/edit';
        $recent = array_map(static function (array $p) use ($editUrl): array {
            $st = PostStatus::fromString((string) ($p['status'] ?? 'draft'));

            return [
                'title' => (string) ($p['title'] ?? ''),
                'path' => '/' . (string) ($p['lang'] ?? 'tr') . '/' . (string) ($p['slug'] ?? ''),
                'edit_url' => $editUrl($p),
                'status_label' => $st->label(),
                'status_class' => $st->badgeClass(),
                'updated_at' => (string) ($p['updated_at'] ?? ''),
            ];
        }, $recentPosts);
        $drafts = array_map(static fn(array $p): array => [
            'title' => (string) ($p['title'] ?? ''),
            'edit_url' => $editUrl($p),
            'updated_at' => (string) ($p['updated_at'] ?? ''),
        ], $myDrafts);

        $isAdmin = $this->authz->can($user, 'settings.manage');
        $canModerate = $this->authz->can($user, 'content.manage_others');
        $system = null;
        if ($isAdmin) {
            $dbInfo = strtoupper($this->db->driver->value) . ' ' . $this->db->serverVersion();
            if ($this->db->driver === DatabaseDriver::SQLITE) {
                $dbInfo .= ' · ' . (string) ($this->sqlite->health()['db_size_human'] ?? '');
            }
            $cacheStats = $this->cache->stats();
            $system = [
                'maintenance' => $this->maintenance->isEnabled,
                'php' => PHP_VERSION,
                'db' => $dbInfo,
                'cache_pages' => (int) $cacheStats['page_count'],
                'cache_kb' => number_format($cacheStats['total_bytes'] / 1024, 1, ',', '.'),
                'last_login' => (string) ($user->lastLoginAt ?? ''),
            ];
        }

        $tz = self::siteTimezone($this->config->timezone);
        $now = new \DateTimeImmutable('now', $tz);

        // Dashboard alerts; the template turns each kind into its message.
        $alerts = [];
        $integrity = $this->cache->remember(
            'dash:core_integrity',
            300,
            fn(): array => $this->security->verifyIntegrity(autoInitIfMissing: true),
            ['system'],
        );
        if (!is_array($integrity)) {
            $integrity = $this->security->verifyIntegrity(autoInitIfMissing: true);
        }
        if ($integrity['status'] === 'alert') {
            $changedCount = count($integrity['modified']) + count($integrity['added']) + count($integrity['removed']);
            $alerts[] = ['kind' => 'integrity', 'count' => $changedCount];
        }

        if ($this->schema !== null && $isAdmin) {
            $schemaStatus = $this->schema->status();
            if ($schemaStatus['pending'] !== [] || $schemaStatus['problems'] !== []) {
                $alerts[] = ['kind' => 'schema', 'count' => count($schemaStatus['pending'])];
            }
        }

        $mail = null;
        if ($this->mailer !== null && $isAdmin) {
            $mail = $this->mailer->deliveryStatus();
            if ($mail['state'] === 'off' || $mail['state'] === 'none') {
                $alerts[] = ['kind' => 'mail', 'detail' => $mail['detail']];
            }
        }

        $decayOn = $this->modules?->enabled('decay') ?? true;
        $decaySummary = $decayOn ? $this->decay->scan(['limit' => 5])['summary'] : ['critical_count' => 0, 'high_count' => 0];
        $urgentDecay = $decaySummary['critical_count'] + $decaySummary['high_count'];
        if ($urgentDecay > 0 && $canModerate) {
            $alerts[] = ['kind' => 'decay', 'count' => $urgentDecay];
        }

        $integrityOk = $integrity['status'] !== 'alert';
        $status = $this->statusLights($isAdmin, $integrityOk, $user->totpEnabled, $mail);
        $queue = $this->queue($user->id, $canModerate, $pendingComments, $pendingReviewCount, $scheduledCount);
        $today = $this->todayTraffic();

        $rawWidgets = Event::apply('admin.dashboard.widgets', [], $user);
        $widgets = [];
        if (is_array($rawWidgets)) {
            foreach ($rawWidgets as $w) {
                if (is_array($w) && isset($w['title'], $w['html'])) {
                    $widgets[] = [
                        'title' => (string) $w['title'],
                        'html' => (string) $w['html'],
                    ];
                }
            }
        }

        return $this->view->page('Kontrol Paneli', 'dashboard', [
            'alerts' => $alerts,
            'widgets' => $widgets,
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'stats' => [
                'published' => $publishedPosts,
                'drafts' => $draftPosts,
                'pages' => $totalPages,
                'taxonomies' => $totalTaxonomies,
                'media' => $totalMedia,
                'pending_comments' => $pendingComments,
            ],
            'recent' => $recent,
            'drafts' => $drafts,
            'isAdmin' => $isAdmin,
            'canModerate' => $canModerate,
            'totpEnabled' => $user->totpEnabled,
            'system' => $system,
            'greeting' => self::greeting((int) $now->format('G')),
            'firstName' => explode(' ', trim($user->displayName !== '' ? $user->displayName : $user->username))[0],
            'dateLabel' => self::turkishDate($now),
            'status' => $status,
            'queue' => $queue,
            'today' => $today,
        ], $user, ['activeNav' => 'dashboard']);
    }

    /**
     * Status lights across the top: state ok|warn|err, short value, link to fix it.
     *
     * @param array{state: string, detail: string}|null $mail
     * @return list<array{label: string, value: string, state: string, href: string, title: string}>
     */
    private function statusLights(bool $isAdmin, bool $integrityOk, bool $totp, ?array $mail): array
    {
        $base = $this->config->adminPath;
        $lights = [];

        $hidden = false;
        try {
            $hidden = $this->seo?->isHiddenFromSearch ?? false;
        } catch (\Throwable) {
        }
        $lights[] = match (true) {
            $this->maintenance->isEnabled => ['label' => 'Site', 'value' => 'Bakımda', 'state' => 'warn', 'href' => $base . '/maintenance', 'title' => 'Ziyaretçiler bakım sayfasını görüyor.'],
            $hidden => ['label' => 'Site', 'value' => 'Aramadan gizli', 'state' => 'warn', 'href' => $base . '/seo', 'title' => 'Arama motorları siteyi indekslemiyor.'],
            default => ['label' => 'Site', 'value' => 'Yayında', 'state' => 'ok', 'href' => '/', 'title' => 'Site ziyaretçilere açık.'],
        };

        if (!$isAdmin) {
            return $lights;
        }

        if ($this->cron !== null) {
            $health = $this->cron->healthStatus();
            $lights[] = $health['status'] === 'healthy'
                ? ['label' => 'Cron', 'value' => 'Çalışıyor', 'state' => 'ok', 'href' => $base . '/cron', 'title' => 'Zamanlanmış görevler düzenli çalışıyor.']
                : ['label' => 'Cron', 'value' => $health['overdue_scheduled_posts'] > 0 ? 'Gecikmiş yazı var' : 'Ziyarete bağlı', 'state' => 'warn', 'href' => $base . '/cron', 'title' => implode(' ', $health['warnings'])];
        }

        if ($this->backups !== null) {
            $last = $this->backups->latestBackupTime();
            $age = $last === null ? null : time() - $last;
            $lights[] = match (true) {
                $age === null => ['label' => 'Yedek', 'value' => 'Hiç yok', 'state' => 'err', 'href' => $base . '/backups', 'title' => 'Henüz yedek alınmamış.'],
                $age > 7 * 86400 => ['label' => 'Yedek', 'value' => self::ago($age), 'state' => 'warn', 'href' => $base . '/backups', 'title' => 'Son yedek bir haftadan eski.'],
                default => ['label' => 'Yedek', 'value' => self::ago($age), 'state' => 'ok', 'href' => $base . '/backups', 'title' => 'Son yedek yakın tarihli.'],
            };
        }

        if ($mail !== null) {
            $sending = $mail['state'] === 'driver' || $mail['state'] === 'php_mail';
            $lights[] = [
                'label' => 'E-posta',
                'value' => $mail['state'] === 'driver' ? 'Gidiyor' : ($mail['state'] === 'php_mail' ? 'PHP mail()' : 'Kapalı'),
                'state' => $mail['state'] === 'driver' ? 'ok' : ($sending ? 'warn' : 'err'),
                'href' => ($this->modules?->enabled('newsletter') ?? true) ? ($base . '/newsletter') : ($base . '/settings'),
                'title' => $mail['detail'],
            ];
        }

        $lights[] = match (true) {
            !$integrityOk => ['label' => 'Güvenlik', 'value' => 'Dosya değişmiş', 'state' => 'err', 'href' => $base . '/security', 'title' => 'core/ dizininde beklenmeyen değişiklik var.'],
            !$totp => ['label' => 'Güvenlik', 'value' => '2FA kapalı', 'state' => 'warn', 'href' => $base . '/security', 'title' => 'Hesabınızda iki adımlı doğrulama açık değil.'],
            default => ['label' => 'Güvenlik', 'value' => 'Sağlam', 'state' => 'ok', 'href' => $base . '/audit-logs', 'title' => 'Dosyalar doğrulandı, 2FA açık.'],
        };

        return $lights;
    }

    /**
     * What is waiting for this user; rows with nothing waiting are left out.
     *
     * @return list<array{icon: string, label: string, count: int, href: string, note: string}>
     */
    private function queue(int $userId, bool $canModerate, int $pendingComments, int $pendingReviewCount, int $scheduledCount): array
    {
        $base = $this->config->adminPath;
        $rows = [];

        if ($canModerate && $pendingComments > 0) {
            $rows[] = ['icon' => 'chat', 'label' => 'Onay bekleyen yorum', 'count' => $pendingComments, 'href' => $base . '/comments?status=pending', 'note' => ''];
        }

        if ($canModerate && $pendingReviewCount > 0) {
            $rows[] = ['icon' => 'doc', 'label' => 'İncelemede bekleyen yazı', 'count' => $pendingReviewCount, 'href' => $base . '/posts?status=pending_review', 'note' => ''];
        }

        if ($canModerate && ($this->modules?->enabled('contact') ?? true)) {
            try {
                $messages = $this->db->table('contact_messages')->where('status', 'new')->count();
            } catch (\Throwable) {
                $messages = 0;
            }
            if ($messages > 0) {
                $rows[] = ['icon' => 'inbox', 'label' => 'Okunmamış mesaj', 'count' => $messages, 'href' => $base . '/contact', 'note' => ''];
            }
        }

        if ($scheduledCount > 0) {
            $nextScheduled = $this->db->table('posts')
                ->select('published_at')
                ->where('status', PostStatus::SCHEDULED->value)
                ->orderBy('published_at', 'ASC')
                ->limit(1)
                ->get();
            $next = strtotime((string) ($nextScheduled[0]['published_at'] ?? '') . ' UTC');
            $note = $next !== false
                ? 'Sıradaki: ' . (new \DateTimeImmutable('@' . $next))->setTimezone(self::siteTimezone($this->config->timezone))->format('d.m H:i')
                : '';
            $rows[] = ['icon' => 'clock', 'label' => 'Zamanlanmış yazı', 'count' => $scheduledCount, 'href' => $base . '/calendar', 'note' => $note];
        }

        $drafts = $this->db->table('posts')->where('author_id', $userId)->where('status', PostStatus::DRAFT->value)->count();
        if ($drafts > 0) {
            $rows[] = ['icon' => 'pen', 'label' => 'Taslağın', 'count' => $drafts, 'href' => $base . '/posts?status=draft', 'note' => ''];
        }

        return $rows;
    }

    /**
     * Today's views and visitors with a 7-day sparkline; null when analytics is off.
     *
     * @return array{views: int, visitors: int, delta: ?int, week: int, points: string, area: string}|null
     */
    private function todayTraffic(): ?array
    {
        if ($this->analytics === null || !($this->modules?->enabled('analytics') ?? true)) {
            return null;
        }
        try {
            $series = $this->analytics->dailySeries(7);
        } catch (\Throwable) {
            return null;
        }
        $views = array_map(static fn(array $d): int => (int) $d['views'], $series);
        $todayRow = $series[count($series) - 1] ?? ['views' => 0, 'unique_visitors' => 0];
        $yesterday = $views[count($views) - 2] ?? 0;
        [$points, $area] = self::sparkline($views, 240, 56);

        return [
            'views' => (int) $todayRow['views'],
            'visitors' => (int) $todayRow['unique_visitors'],
            'delta' => $yesterday > 0 ? (int) round(((int) $todayRow['views'] - $yesterday) * 100 / $yesterday) : null,
            'week' => array_sum($views),
            'points' => $points,
            'area' => $area,
        ];
    }

    /**
     * SVG polyline points for a sparkline (and the closed area under it).
     *
     * @param list<int> $values
     * @return array{0: string, 1: string}
     */
    public static function sparkline(array $values, int $width, int $height): array
    {
        $n = count($values);
        if ($n === 0) {
            return ['', ''];
        }
        $max = max(1, max($values));
        $step = $n > 1 ? $width / ($n - 1) : 0;
        $pts = [];
        foreach ($values as $i => $v) {
            $x = round($i * $step, 1);
            $y = round($height - 4 - ($v / $max) * ($height - 8), 1);
            $pts[] = $x . ',' . $y;
        }
        $line = implode(' ', $pts);

        return [$line, '0,' . $height . ' ' . $line . ' ' . round(($n - 1) * $step, 1) . ',' . $height];
    }

    public static function greeting(int $hour): string
    {
        return match (true) {
            $hour >= 5 && $hour < 12 => 'Günaydın',
            $hour >= 12 && $hour < 18 => 'İyi günler',
            $hour >= 18 && $hour < 23 => 'İyi akşamlar',
            default => 'İyi geceler',
        };
    }

    public static function turkishDate(\DateTimeImmutable $d): string
    {
        $months = ['Ocak', 'Şubat', 'Mart', 'Nisan', 'Mayıs', 'Haziran', 'Temmuz', 'Ağustos', 'Eylül', 'Ekim', 'Kasım', 'Aralık'];
        $days = ['Pazar', 'Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi'];

        return $d->format('j') . ' ' . $months[(int) $d->format('n') - 1] . ' ' . $d->format('Y') . ', ' . $days[(int) $d->format('w')];
    }

    /** "3 saat önce", "2 gün önce" for an age in seconds. */
    public static function ago(int $seconds): string
    {
        return match (true) {
            $seconds < 3600 => max(1, intdiv($seconds, 60)) . ' dk önce',
            $seconds < 86400 => intdiv($seconds, 3600) . ' saat önce',
            default => intdiv($seconds, 86400) . ' gün önce',
        };
    }

    private static function siteTimezone(string $name): \DateTimeZone
    {
        try {
            return new \DateTimeZone($name !== '' ? $name : 'UTC');
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }
}
