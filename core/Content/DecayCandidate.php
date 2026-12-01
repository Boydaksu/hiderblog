<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Enums\DecaySeverity;

/**
 * Immutable Content Decay diagnostic record for a single published post.
 */
final class DecayCandidate
{
    public private(set) int $postId;

    public private(set) string $title;

    public private(set) string $lang;

    public private(set) string $slug;

    public private(set) string $authorName;

    public private(set) string $updatedAt;

    public private(set) string $publishedAt;

    public private(set) int $daysSinceUpdate;

    public private(set) int $recentViews;

    public private(set) int $previousViews;

    public private(set) ?float $trafficDeltaPercent;

    public private(set) int $decayScore;

    public private(set) DecaySeverity $severity;

    /** @var list<string> */
    public private(set) array $reasons;

    public private(set) bool $hasTldr;

    public private(set) bool $hasSeoMeta;

    public string $publicPath {
        get => '/' . $this->lang . '/' . $this->slug;
    }

    public int $monthsSinceUpdate {
        get => (int) floor($this->daysSinceUpdate / 30);
    }

    public bool $isTrafficDropping {
        get => $this->trafficDeltaPercent !== null && $this->trafficDeltaPercent < 0.0;
    }

    public string $trafficTrendLabel {
        get {
            if ($this->trafficDeltaPercent === null) {
                return 'Veri yok';
            }

            $rounded = (int) round($this->trafficDeltaPercent);

            return $rounded > 0 ? '+' . $rounded . '%' : $rounded . '%';
        }
    }

    /**
     * @param list<string> $reasons
     */
    public function __construct(
        int $postId,
        string $title,
        string $lang,
        string $slug,
        string $authorName,
        string $updatedAt,
        string $publishedAt,
        int $daysSinceUpdate,
        int $recentViews,
        int $previousViews,
        ?float $trafficDeltaPercent,
        int $decayScore,
        DecaySeverity $severity,
        array $reasons,
        bool $hasTldr,
        bool $hasSeoMeta,
    ) {
        $this->postId = $postId;
        $this->title = $title;
        $this->lang = $lang;
        $this->slug = $slug;
        $this->authorName = $authorName;
        $this->updatedAt = $updatedAt;
        $this->publishedAt = $publishedAt;
        $this->daysSinceUpdate = max(0, $daysSinceUpdate);
        $this->recentViews = max(0, $recentViews);
        $this->previousViews = max(0, $previousViews);
        $this->trafficDeltaPercent = $trafficDeltaPercent;
        $this->decayScore = max(0, min(100, $decayScore));
        $this->severity = $severity;
        $this->reasons = $reasons;
        $this->hasTldr = $hasTldr;
        $this->hasSeoMeta = $hasSeoMeta;
    }

    /**
     * @return array{
     *     post_id: int,
     *     title: string,
     *     lang: string,
     *     slug: string,
     *     public_path: string,
     *     author_name: string,
     *     updated_at: string,
     *     published_at: string,
     *     days_since_update: int,
     *     months_since_update: int,
     *     recent_views: int,
     *     previous_views: int,
     *     traffic_delta_percent: ?float,
     *     traffic_trend_label: string,
     *     decay_score: int,
     *     severity: string,
     *     severity_label: string,
     *     reasons: list<string>,
     *     has_tldr: bool,
     *     has_seo_meta: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'post_id' => $this->postId,
            'title' => $this->title,
            'lang' => $this->lang,
            'slug' => $this->slug,
            'public_path' => $this->publicPath,
            'author_name' => $this->authorName,
            'updated_at' => $this->updatedAt,
            'published_at' => $this->publishedAt,
            'days_since_update' => $this->daysSinceUpdate,
            'months_since_update' => $this->monthsSinceUpdate,
            'recent_views' => $this->recentViews,
            'previous_views' => $this->previousViews,
            'traffic_delta_percent' => $this->trafficDeltaPercent,
            'traffic_trend_label' => $this->trafficTrendLabel,
            'decay_score' => $this->decayScore,
            'severity' => $this->severity->value,
            'severity_label' => $this->severity->label(),
            'reasons' => $this->reasons,
            'has_tldr' => $this->hasTldr,
            'has_seo_meta' => $this->hasSeoMeta,
        ];
    }
}
