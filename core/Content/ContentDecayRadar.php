<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Database;
use Core\Enums\DecaySeverity;
use Core\Enums\PostStatus;
use Core\Event;
use Throwable;

/**
 * Content Decay Radar (`v2.0 Faz 6.3`):
 *  - Detects published posts that have not been updated for 6–12+ months AND/OR
 *    whose traffic in `analytics_daily` has declined compared to the previous period.
 *  - 100% portable SQL across MySQL 8+/MariaDB 10.6+ and SQLite 3 (all date ranges
 *    computed in PHP as UTC ISO dates and bound as prepared statement parameters).
 */
final class ContentDecayRadar
{
    private const array DEFAULT_SETTINGS = [
        'decay_stale_months' => '6',
        'decay_critical_months' => '12',
        'decay_traffic_window_days' => '30',
        'decay_drop_threshold_percent' => '25',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    public int $staleMonths {
        get => max(1, min(36, (int) $this->setting('decay_stale_months', '6')));
    }

    public int $criticalMonths {
        get => max($this->staleMonths + 1, min(48, (int) $this->setting('decay_critical_months', '12')));
    }

    public int $trafficWindowDays {
        get => max(7, min(180, (int) $this->setting('decay_traffic_window_days', '30')));
    }

    public int $dropThresholdPercent {
        get => max(5, min(90, (int) $this->setting('decay_drop_threshold_percent', '25')));
    }

    public function __construct(
        private readonly Database $db,
        private readonly PostRepository $posts,
    ) {}

    // ========================================================================
    // 1. Decay Analysis & Radar Scan
    // ========================================================================

    /**
     * Scans published posts against freshness thresholds and trailing traffic trends.
     *
     * @param array{
     *     severity?: ?string,
     *     min_months?: ?int,
     *     only_traffic_drop?: bool,
     *     lang?: ?string,
     *     limit?: int,
     *     now_ts?: ?int
     * } $filters
     * @return array{
     *     summary: array{
     *         scanned_posts: int,
     *         total_flagged: int,
     *         critical_count: int,
     *         high_count: int,
     *         medium_count: int,
     *         traffic_drop_count: int,
     *         stale_6m_count: int,
     *         stale_12m_count: int
     *     },
     *     items: list<DecayCandidate>,
     *     settings: array{
     *         decay_stale_months: int,
     *         decay_critical_months: int,
     *         decay_traffic_window_days: int,
     *         decay_drop_threshold_percent: int
     *     }
     * }
     */
    public function scan(array $filters = []): array
    {
        $nowTs = isset($filters['now_ts']) && is_int($filters['now_ts']) ? $filters['now_ts'] : time();
        $staleDays = $this->staleMonths * 30;
        $criticalDays = $this->criticalMonths * 30;
        $windowDays = $this->trafficWindowDays;
        $dropThreshold = $this->dropThresholdPercent;

        $langFilter = isset($filters['lang']) && is_string($filters['lang']) ? strtolower(trim($filters['lang'])) : '';
        $severityFilter = isset($filters['severity']) && is_string($filters['severity'])
            ? DecaySeverity::tryFromString($filters['severity'])
            : null;
        $minMonthsFilter = isset($filters['min_months']) && is_numeric($filters['min_months'])
            ? max(0, (int) $filters['min_months'])
            : null;
        $onlyDrop = (bool) ($filters['only_traffic_drop'] ?? false);
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 50)));
        $maxScan = max(50, min(2000, (int) ($filters['max_scan'] ?? 500)));

        $qb = $this->db->table('posts', 'p')
            ->select(
                'p.id',
                'p.title',
                'p.lang',
                'p.slug',
                'p.updated_at',
                'p.published_at',
                'p.created_at',
                'p.tldr_summary',
                'p.seo_description',
                'u.display_name AS author_name',
            )
            ->leftJoin('users', 'u.id', '=', 'p.author_id', 'u')
            ->where('p.type', 'post')
            ->where('p.status', PostStatus::PUBLISHED->value)
            ->orderBy('p.updated_at', 'ASC');

        if ($langFilter !== '') {
            $qb->where('p.lang', $langFilter);
        }

        $postRows = $qb->limit($maxScan)->get();

        // Load recent & previous traffic windows from `analytics_daily` in 2 fast prepared queries
        $recentStart = gmdate('Y-m-d', $nowTs - (($windowDays - 1) * 86400));
        $recentEnd = gmdate('Y-m-d', $nowTs);
        $prevStart = gmdate('Y-m-d', $nowTs - ((($windowDays * 2) - 1) * 86400));
        $prevEnd = gmdate('Y-m-d', $nowTs - ($windowDays * 86400));

        $recentTraffic = $this->aggregateTrafficWindow($recentStart, $recentEnd);
        $previousTraffic = $this->aggregateTrafficWindow($prevStart, $prevEnd);

        $summary = [
            'scanned_posts' => count($postRows),
            'total_flagged' => 0,
            'critical_count' => 0,
            'high_count' => 0,
            'medium_count' => 0,
            'traffic_drop_count' => 0,
            'stale_6m_count' => 0,
            'stale_12m_count' => 0,
        ];

        /** @var list<DecayCandidate> $candidates */
        $candidates = [];

        foreach ($postRows as $row) {
            $postId = (int) $row['id'];
            $lang = (string) ($row['lang'] ?? 'tr');
            $slug = (string) ($row['slug'] ?? '');
            $path = '/' . $lang . '/' . $slug;

            $updatedAt = (string) ($row['updated_at'] ?? ($row['published_at'] ?? ($row['created_at'] ?? '')));
            $publishedAt = (string) ($row['published_at'] ?? ($row['created_at'] ?? ''));
            $updatedTs = strtotime($updatedAt) ?: $nowTs;
            $daysSinceUpdate = max(0, (int) floor(($nowTs - $updatedTs) / 86400));

            $recentViews = $this->resolveViews($recentTraffic, $postId, $path);
            $previousViews = $this->resolveViews($previousTraffic, $postId, $path);

            $deltaPercent = null;
            if ($previousViews > 0) {
                $deltaPercent = round((($recentViews - $previousViews) / $previousViews) * 100, 1);
            } elseif ($recentViews > 0) {
                $deltaPercent = 100.0;
            }

            $hasTldr = trim((string) ($row['tldr_summary'] ?? '')) !== '';
            $hasSeoMeta = trim((string) ($row['seo_description'] ?? '')) !== '';

            // Multi-signal decay score calculation (0–100)
            $score = 0;
            $reasons = [];
            $isStale = false;
            $isTrafficDrop = false;

            if ($daysSinceUpdate >= $criticalDays) {
                $score += 50;
                $isStale = true;
                $reasons[] = sprintf('%d aydır güncellenmedi (%d+ ay kritik eşik)', (int) floor($daysSinceUpdate / 30), $this->criticalMonths);
            } elseif ($daysSinceUpdate >= $staleDays) {
                $score += 30;
                $isStale = true;
                $reasons[] = sprintf('%d aydır güncellenmedi (%d+ ay eşiği)', (int) floor($daysSinceUpdate / 30), $this->staleMonths);
            }

            if ($previousViews >= 5 && $deltaPercent !== null && $deltaPercent <= -$dropThreshold) {
                $isTrafficDrop = true;
                $dropAbs = (int) round(abs($deltaPercent));
                if ($dropAbs >= 50) {
                    $score += 40;
                    $reasons[] = sprintf('Son %d günde trafik %%%d sert düştü (%d → %d)', $windowDays, $dropAbs, $previousViews, $recentViews);
                } else {
                    $score += 25;
                    $reasons[] = sprintf('Son %d günde trafik %%%d azaldı (%d → %d)', $windowDays, $dropAbs, $previousViews, $recentViews);
                }
            }

            // Quality/GEO signals only add urgency on already stale or declining posts
            if ($isStale || $isTrafficDrop) {
                if (!$hasTldr) {
                    $score += 5;
                    $reasons[] = 'GEO TL;DR özeti eksik';
                }
                if (!$hasSeoMeta) {
                    $score += 5;
                    $reasons[] = 'Meta açıklama eksik';
                }
            }

            $score = min(100, $score);
            $severity = match (true) {
                $score >= 65 => DecaySeverity::CRITICAL,
                $score >= 40 => DecaySeverity::HIGH,
                $score >= 25 => DecaySeverity::MEDIUM,
                default => DecaySeverity::HEALTHY,
            };

            if ($severity === DecaySeverity::HEALTHY) {
                continue;
            }

            $summary['total_flagged']++;
            match ($severity) {
                DecaySeverity::CRITICAL => $summary['critical_count']++,
                DecaySeverity::HIGH => $summary['high_count']++,
                DecaySeverity::MEDIUM => $summary['medium_count']++,
                default => null,
            };
            if ($isTrafficDrop) {
                $summary['traffic_drop_count']++;
            }
            if ($daysSinceUpdate >= $criticalDays) {
                $summary['stale_12m_count']++;
            } elseif ($daysSinceUpdate >= $staleDays) {
                $summary['stale_6m_count']++;
            }

            $candidate = new DecayCandidate(
                postId: $postId,
                title: (string) ($row['title'] ?? ''),
                lang: $lang,
                slug: $slug,
                authorName: (string) ($row['author_name'] ?? 'Editör'),
                updatedAt: $updatedAt,
                publishedAt: $publishedAt,
                daysSinceUpdate: $daysSinceUpdate,
                recentViews: $recentViews,
                previousViews: $previousViews,
                trafficDeltaPercent: $deltaPercent,
                decayScore: $score,
                severity: $severity,
                reasons: $reasons,
                hasTldr: $hasTldr,
                hasSeoMeta: $hasSeoMeta,
            );

            if ($severityFilter !== null && $candidate->severity !== $severityFilter) {
                continue;
            }
            if ($minMonthsFilter !== null && $candidate->monthsSinceUpdate < $minMonthsFilter) {
                continue;
            }
            if ($onlyDrop && !$isTrafficDrop) {
                continue;
            }

            $candidates[] = $candidate;
        }

        // Prioritize highest decay score first, then steepest traffic drop, then oldest update
        usort($candidates, static function (DecayCandidate $a, DecayCandidate $b): int {
            if ($a->decayScore !== $b->decayScore) {
                return $b->decayScore <=> $a->decayScore;
            }
            $aDelta = $a->trafficDeltaPercent ?? 0.0;
            $bDelta = $b->trafficDeltaPercent ?? 0.0;
            if ($aDelta !== $bDelta) {
                return $aDelta <=> $bDelta;
            }

            return $b->daysSinceUpdate <=> $a->daysSinceUpdate;
        });

        return [
            'summary' => $summary,
            'items' => array_slice($candidates, 0, $limit),
            'settings' => $this->settingsSummary(),
        ];
    }

    /**
     * Marks an audited post as freshly updated (`updated_at = now`) and dispatches `post.after_save`
     * so cache and XML sitemap `lastmod` refresh automatically.
     */
    public function markAsRefreshed(int $postId): bool
    {
        $post = $this->posts->findById($postId);
        if ($post === null) {
            return false;
        }

        $now = gmdate('Y-m-d H:i:s');
        $affected = $this->db->table('posts')
            ->where('id', $postId)
            ->update(['updated_at' => $now]);

        if ($affected > 0) {
            $updated = $this->posts->findById($postId);
            if ($updated !== null) {
                Event::dispatch('post.after_save', $updated, 'refresh');
            }
            return true;
        }

        return false;
    }

    // ========================================================================
    // 2. Settings (`settings` table)
    // ========================================================================

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @return array{
     *     decay_stale_months: int,
     *     decay_critical_months: int,
     *     decay_traffic_window_days: int,
     *     decay_drop_threshold_percent: int
     * }
     */
    public function settingsSummary(): array
    {
        return [
            'decay_stale_months' => $this->staleMonths,
            'decay_critical_months' => $this->criticalMonths,
            'decay_traffic_window_days' => $this->trafficWindowDays,
            'decay_drop_threshold_percent' => $this->dropThresholdPercent,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $staleMonths = max(1, min(36, (int) ($input['decay_stale_months'] ?? 6)));
        $criticalMonths = max($staleMonths + 1, min(48, (int) ($input['decay_critical_months'] ?? 12)));
        $windowDays = max(7, min(180, (int) ($input['decay_traffic_window_days'] ?? 30)));
        $dropThreshold = max(5, min(90, (int) ($input['decay_drop_threshold_percent'] ?? 25)));

        $pairs = [
            'decay_stale_months' => (string) $staleMonths,
            'decay_critical_months' => (string) $criticalMonths,
            'decay_traffic_window_days' => (string) $windowDays,
            'decay_drop_threshold_percent' => (string) $dropThreshold,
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
    // Internal Analytics Aggregation Helpers
    // ========================================================================

    /**
     * Aggregates views per `post_id` and per `path` in a single portable SQL query.
     *
     * @return array{by_post: array<int, int>, by_path: array<string, int>}
     */
    private function aggregateTrafficWindow(string $startDate, string $endDate): array
    {
        $rows = $this->db->fetchAll(
            'SELECT post_id, path, SUM(views) AS total_views FROM '
            . $this->db->quoteIdentifier('analytics_daily')
            . ' WHERE stat_date >= ? AND stat_date <= ? GROUP BY post_id, path',
            [$startDate, $endDate],
        );

        $byPost = [];
        $byPath = [];

        foreach ($rows as $row) {
            $views = (int) ($row['total_views'] ?? 0);
            $pid = isset($row['post_id']) && is_numeric($row['post_id']) ? (int) $row['post_id'] : 0;
            $path = (string) ($row['path'] ?? '');

            if ($pid > 0) {
                $byPost[$pid] = ($byPost[$pid] ?? 0) + $views;
            } elseif ($path !== '') {
                $byPath[$path] = ($byPath[$path] ?? 0) + $views;
            }
        }

        return ['by_post' => $byPost, 'by_path' => $byPath];
    }

    /**
     * @param array{by_post: array<int, int>, by_path: array<string, int>} $traffic
     */
    private function resolveViews(array $traffic, int $postId, string $path): int
    {
        return ($traffic['by_post'][$postId] ?? 0) + ($traffic['by_path'][$path] ?? 0);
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
                ->where('setting_key', 'LIKE', 'decay_%')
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
