<?php

declare(strict_types=1);

namespace Modules\Analytics;

use Core\Config;
use Core\Database;
use Core\Enums\DatabaseDriver;
use Core\Response;
use Throwable;

/**
 * KVKK/GDPR-compliant zero-cookie internal Analytics Engine.
 *
 * Privacy guarantees:
 *  - Sets ZERO cookies and stores ZERO raw IP addresses
 *  - Uses daily-rotating salted hashes for unique-visitor deduplication
 *  - Ephemeral daily deduplication markers live only in storage/cache/analytics/YYYY-MM-DD/
 *    and previous days' marker folders are automatically purged
 *  - Filters automated bots/crawlers from human view statistics
 */
final class AnalyticsEngine
{
    private const array BOT_SIGNATURES = [
        'bot', 'crawler', 'spider', 'slurp', 'bingpreview', 'facebookexternalhit',
        'gptbot', 'claudebot', 'perplexitybot', 'bytespider', 'ahrefs', 'semrush',
        'mj12bot', 'dotbot', 'curl/', 'wget/', 'python-requests', 'headlesschrome',
        'lighthouse', 'pagespeed', 'uptime',
    ];

    public private(set) string $dedupBaseDir;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly bool $moduleEnabled = true,
    ) {
        $cacheRoot = rtrim(
            str_replace('\\', '/', $config->string('paths.cache', $config->basePath . '/storage/cache')),
            '/',
        );
        $this->dedupBaseDir = $cacheRoot . '/analytics';
    }

    /**
     * Records a cookieless page view or reading-duration heartbeat into analytics_daily.
     *
     * @return array{recorded: bool, unique?: bool, skipped_reason?: string}
     */
    public function recordHit(
        string $path,
        ?int $postId,
        string $eventType,
        int $readSeconds,
        string $ipAddress,
        string $userAgent,
        ?string $statDate = null,
    ): array {
        if ($this->isBot($userAgent)) {
            return ['recorded' => false, 'skipped_reason' => 'bot'];
        }

        $cleanPath = $this->normalizePath($path);
        if ($cleanPath === '' || str_starts_with($cleanPath, $this->config->adminPath)) {
            return ['recorded' => false, 'skipped_reason' => 'excluded_path'];
        }

        $date = ($statDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $statDate) === 1)
            ? $statDate
            : gmdate('Y-m-d');

        $safePostId = $postId !== null && $postId > 0 ? $postId : null;
        $clampedSeconds = max(0, min(1800, $readSeconds));

        if ($eventType === 'duration') {
            if ($clampedSeconds < 1) {
                return ['recorded' => false, 'skipped_reason' => 'zero_duration'];
            }
            $this->recordDuration($cleanPath, $safePostId, $date, $clampedSeconds);
            return ['recorded' => true, 'unique' => false];
        }

        $isUnique = $this->markDailyVisitorIfNew($date, $cleanPath, $ipAddress, $userAgent);
        $this->recordPageView($cleanPath, $safePostId, $date, $isUnique);
        try {
            if (random_int(1, 50) === 1) {
                $this->pruneOldDedupDays($date);
            }
        } catch (Throwable) {
            // Non-critical housekeeping; cron also cleans old dedup directories.
        }

        return ['recorded' => true, 'unique' => $isUnique];
    }

    /**
     * Returns aggregate totals over the trailing $days period.
     *
     * @return array{days: int, total_views: int, unique_visitors: int, avg_read_seconds: int}
     */
    public function summary(int $days = 30): array
    {
        $since = gmdate('Y-m-d', strtotime('-' . max(1, $days) . ' days'));
        $row = $this->db->fetchOne(
            'SELECT COALESCE(SUM(views), 0) AS total_views, '
            . 'COALESCE(SUM(unique_visitors), 0) AS unique_visitors, '
            . 'COALESCE(AVG(NULLIF(avg_read_seconds, 0)), 0) AS avg_read_seconds '
            . 'FROM ' . $this->db->quoteIdentifier('analytics_daily')
            . ' WHERE stat_date >= ?',
            [$since],
        );

        return [
            'days' => $days,
            'total_views' => (int) ($row['total_views'] ?? 0),
            'unique_visitors' => (int) ($row['unique_visitors'] ?? 0),
            'avg_read_seconds' => (int) round((float) ($row['avg_read_seconds'] ?? 0)),
        ];
    }

    /**
     * Returns daily aggregated view & unique visitor series for the trailing $days period.
     *
     * @return list<array{stat_date: string, views: int, unique_visitors: int, avg_read_seconds: int}>
     */
    public function dailySeries(int $days = 14): array
    {
        $since = gmdate('Y-m-d', strtotime('-' . max(1, $days - 1) . ' days'));
        $rows = $this->db->fetchAll(
            'SELECT stat_date, SUM(views) AS views, SUM(unique_visitors) AS unique_visitors, '
            . 'ROUND(COALESCE(AVG(NULLIF(avg_read_seconds, 0)), 0)) AS avg_read_seconds '
            . 'FROM ' . $this->db->quoteIdentifier('analytics_daily')
            . ' WHERE stat_date >= ? GROUP BY stat_date ORDER BY stat_date ASC',
            [$since],
        );

        $byDate = [];
        foreach ($rows as $row) {
            $byDate[(string) $row['stat_date']] = [
                'stat_date' => (string) $row['stat_date'],
                'views' => (int) $row['views'],
                'unique_visitors' => (int) $row['unique_visitors'],
                'avg_read_seconds' => (int) round((float) ($row['avg_read_seconds'] ?? 0)),
            ];
        }

        $series = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = gmdate('Y-m-d', strtotime("-{$i} days"));
            $series[] = $byDate[$d] ?? [
                'stat_date' => $d,
                'views' => 0,
                'unique_visitors' => 0,
                'avg_read_seconds' => 0,
            ];
        }

        return $series;
    }

    /**
     * Returns top performing paths/posts over the trailing $days period.
     *
     * @return list<array{path: string, post_id: ?int, post_title: ?string, views: int, unique_visitors: int, avg_read_seconds: int}>
     */
    public function topPages(int $days = 30, int $limit = 10): array
    {
        $since = gmdate('Y-m-d', strtotime('-' . max(1, $days) . ' days'));
        $rows = $this->db->fetchAll(
            'SELECT a.path, MAX(a.post_id) AS post_id, p.title AS post_title, '
            . 'SUM(a.views) AS views, SUM(a.unique_visitors) AS unique_visitors, '
            . 'ROUND(COALESCE(AVG(NULLIF(a.avg_read_seconds, 0)), 0)) AS avg_read_seconds '
            . 'FROM ' . $this->db->quoteIdentifier('analytics_daily') . ' a '
            . 'LEFT JOIN ' . $this->db->quoteIdentifier('posts') . ' p ON p.id = a.post_id '
            . 'WHERE a.stat_date >= ? '
            . 'GROUP BY a.path, p.title '
            . 'ORDER BY views DESC LIMIT ?',
            [$since, max(1, $limit)],
        );

        return array_map(static fn(array $r): array => [
            'path' => (string) $r['path'],
            'post_id' => isset($r['post_id']) && is_numeric($r['post_id']) ? (int) $r['post_id'] : null,
            'post_title' => is_string($r['post_title'] ?? null) ? $r['post_title'] : null,
            'views' => (int) ($r['views'] ?? 0),
            'unique_visitors' => (int) ($r['unique_visitors'] ?? 0),
            'avg_read_seconds' => (int) round((float) ($r['avg_read_seconds'] ?? 0)),
        ], $rows);
    }

    private const string BEACON_JS = '(function(){var cs=document.currentScript,p=location.pathname,id=cs?parseInt(cs.getAttribute("data-post-id")||"0",10)||0:0,t=Date.now(),s=0,v=!document.prerendering;'
        . 'function send(e,d){if(!navigator.sendBeacon)return;navigator.sendBeacon("/_hb/a",new Blob([JSON.stringify({path:p,post_id:id||null,event:e,seconds:d})],{type:"application/json"}));}'
        . 'function start(){t=Date.now();v=true;send("view",0);}'
        . 'if(document.prerendering){document.addEventListener("prerenderingchange",start,{once:true});}else{send("view",0);}'
        . 'document.addEventListener("visibilitychange",function(){if(document.prerendering)return;if(document.hidden){if(v){s+=Math.round((Date.now()-t)/1000);v=false;}if(s>0){send("duration",s);s=0;}}else{t=Date.now();v=true;}});'
        . 'addEventListener("pagehide",function(){if(document.prerendering)return;if(v){s+=Math.round((Date.now()-t)/1000);v=false;}if(s>0){send("duration",s);s=0;}});'
        . '})();';

    /**
     * Renders a tiny (<650B), zero-cookie, prerender-aware Vanilla JS beacon snippet measuring active reading duration.
     */
    public function renderBeaconSnippet(?int $postId = null): string
    {
        if (!$this->moduleEnabled) {
            return '';
        }

        $pid = $postId !== null && $postId > 0 ? $postId : 0;

        return '<script data-post-id="' . $pid . '">' . self::BEACON_JS . '</script>';
    }

    /**
     * Deterministic CSP source hash covering the static analytics beacon across cached and dynamic pages.
     */
    public static function scriptHash(): string
    {
        return 'sha256-' . base64_encode(hash('sha256', self::BEACON_JS, true));
    }

    public function isBot(string $userAgent): bool
    {
        $lower = strtolower(trim($userAgent));
        if ($lower === '') {
            return false;
        }

        foreach (self::BOT_SIGNATURES as $sig) {
            if (str_contains($lower, $sig)) {
                return true;
            }
        }

        return false;
    }

    /** Distinct paths kept per day; a real blog stays far below, random-path floods stop here. */
    public const MAX_PATHS_PER_DAY = 3000;

    private function dailyPathLimitReached(string $date): bool
    {
        $count = (int) ($this->db->fetchOne(
            'SELECT COUNT(*) AS c FROM ' . $this->db->quoteIdentifier('analytics_daily') . ' WHERE stat_date = ?',
            [$date],
        )['c'] ?? 0);

        return $count >= self::MAX_PATHS_PER_DAY;
    }

    private function recordPageView(string $path, ?int $postId, string $date, bool $isUnique): void
    {
        $incUnique = $isUnique ? 1 : 0;
        $table = $this->db->quoteIdentifier('analytics_daily');
        $updated = $this->db->execute(
            "UPDATE {$table} SET views = views + 1, unique_visitors = unique_visitors + ?, post_id = COALESCE(post_id, ?) WHERE path = ? AND stat_date = ?",
            [$incUnique, $postId, $path, $date],
        );
        if ($updated > 0) {
            return;
        }

        if ($this->dailyPathLimitReached($date)) {
            return;
        }

        if ($this->db->driver === DatabaseDriver::SQLITE) {
            $this->db->execute(
                "INSERT INTO {$table} (post_id, path, stat_date, views, unique_visitors, avg_read_seconds)
                 VALUES (?, ?, ?, 1, ?, 0)
                 ON CONFLICT(path, stat_date) DO UPDATE SET
                   views = {$table}.views + 1,
                   unique_visitors = {$table}.unique_visitors + excluded.unique_visitors,
                   post_id = COALESCE({$table}.post_id, excluded.post_id)",
                [$postId, $path, $date, $incUnique],
            );
            return;
        }

        $this->db->execute(
            "INSERT INTO {$table} (post_id, path, stat_date, views, unique_visitors, avg_read_seconds)
             VALUES (?, ?, ?, 1, ?, 0)
             ON DUPLICATE KEY UPDATE
               views = views + 1,
               unique_visitors = unique_visitors + ?,
               post_id = COALESCE(post_id, ?)",
            [$postId, $path, $date, $incUnique, $incUnique, $postId],
        );
    }

    private function recordDuration(string $path, ?int $postId, string $date, int $seconds): void
    {
        $existing = $this->db->table('analytics_daily')
            ->where('path', $path)
            ->where('stat_date', $date)
            ->first();

        if ($existing === null) {
            if ($this->dailyPathLimitReached($date)) {
                return;
            }
            $this->db->insert('analytics_daily', [
                'post_id' => $postId,
                'path' => $path,
                'stat_date' => $date,
                'views' => 1,
                'unique_visitors' => 1,
                'avg_read_seconds' => $seconds,
            ]);
            return;
        }

        $views = max(1, (int) $existing['views']);
        $prevAvg = (int) $existing['avg_read_seconds'];
        $newAvg = $prevAvg === 0
            ? $seconds
            : (int) round((($prevAvg * max(1, $views - 1)) + $seconds) / $views);

        $this->db->table('analytics_daily')
            ->where('id', (int) $existing['id'])
            ->update(['avg_read_seconds' => max(1, $newAvg)]);
    }

    /**
     * Checks & marks a daily-rotated salted visitor hash in storage/cache/analytics/YYYY-MM-DD/.
     * Returns true if this visitor has not yet visited $path today.
     */
    private function markDailyVisitorIfNew(string $date, string $path, string $ip, string $userAgent): bool
    {
        $salt = $this->config->string('security.app_key', 'hiderblog-daily-salt');
        $visitorHash = hash_hmac('sha256', $date . '|' . $path . '|' . $ip . '|' . $userAgent, $salt);

        $dayDir = $this->dedupBaseDir . '/' . $date;
        if (!is_dir($dayDir)) {
            @mkdir($dayDir, 0755, true);
        }

        $marker = $dayDir . '/' . substr($visitorHash, 0, 32) . '.u';
        if (is_file($marker)) {
            return false;
        }

        @file_put_contents($marker, '', LOCK_EX);

        return true;
    }

    /**
     * Removes previous days' ephemeral deduplication directories so zero historical visitor markers persist.
     */
    public function pruneOldDedupDays(string $currentDate): void
    {
        if (!is_dir($this->dedupBaseDir)) {
            return;
        }

        $entries = @scandir($this->dedupBaseDir) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === $currentDate) {
                continue;
            }
            $dir = $this->dedupBaseDir . '/' . $entry;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.u') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    private function normalizePath(string $path): string
    {
        $parsed = parse_url(trim($path), PHP_URL_PATH);
        $clean = is_string($parsed) ? $parsed : '/';
        $clean = preg_replace('#/+#', '/', '/' . ltrim($clean, '/')) ?? '/';
        $clean = $clean !== '/' ? rtrim($clean, '/') : '/';

        return mb_substr($clean, 0, 255);
    }
}
