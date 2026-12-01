<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Database;
use Core\Enums\PostStatus;
use Core\Event;
use Core\Response;
use Core\Support\Slugger;
use InvalidArgumentException;

/**
 * Post Series / Guide Mode Repository & Navigation Renderer (`v3.0 Faz 10.2`).
 *
 * Manages multi-part tutorial/guide series (`series` table + `posts.series_id`, `posts.series_order`)
 * and builds automatic top chapter-index boxes and bottom Previous/Next chapter navigation.
 */
final class SeriesRepository
{
    public function __construct(
        private readonly Database $db,
    ) {}

    /**
     * Lists all series with total and published chapter counts.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $search = ''): array
    {
        $seriesTable = $this->db->quoteIdentifier('series');
        $postsTable = $this->db->quoteIdentifier('posts');

        $where = '';
        $params = [];
        if (trim($search) !== '') {
            $needle = '%' . trim($search) . '%';
            $where = 'WHERE (s.title LIKE ? OR s.slug LIKE ?)';
            $params = [$needle, $needle];
        }

        $sql = "SELECT s.*, "
            . "COUNT(p.id) AS post_count, "
            . "SUM(CASE WHEN p.status = 'published' THEN 1 ELSE 0 END) AS published_count "
            . "FROM {$seriesTable} s "
            . "LEFT JOIN {$postsTable} p ON p.series_id = s.id AND p.type = 'post' "
            . "{$where} "
            . 'GROUP BY s.id '
            . 'ORDER BY s.title ASC, s.id DESC';

        $rows = $this->db->fetchAll($sql, $params);
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['post_count'] = (int) ($row['post_count'] ?? 0);
            $row['published_count'] = (int) ($row['published_count'] ?? 0);
        }
        unset($row);

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $row = $this->db->table('series')->where('id', $id)->first();
        if ($row === null) {
            return null;
        }
        $row['id'] = (int) $row['id'];

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug): ?array
    {
        $clean = strtolower(trim($slug));
        if ($clean === '') {
            return null;
        }

        $row = $this->db->table('series')->where('slug', $clean)->first();
        if ($row === null) {
            return null;
        }
        $row['id'] = (int) $row['id'];

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255) {
            throw new InvalidArgumentException('Seri başlığı 1 ile 255 karakter arasında olmalıdır.');
        }

        $rawSlug = trim((string) ($data['slug'] ?? ''));
        $slug = Slugger::unique(
            $rawSlug !== '' ? $rawSlug : $title,
            fn(string $candidate): bool => $this->slugExists($candidate),
            fallback: 'seri',
        );

        $desc = trim((string) ($data['description'] ?? ''));

        $id = $this->db->insert('series', [
            'slug' => $slug,
            'title' => $title,
            'description' => $desc !== '' ? $desc : null,
        ]);

        $created = $this->findById($id);
        if ($created !== null) {
            Event::dispatch('series.after_save', $created, 'create');
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $title = trim((string) ($data['title'] ?? ($existing['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 255) {
            throw new InvalidArgumentException('Seri başlığı 1 ile 255 karakter arasında olmalıdır.');
        }

        $rawSlug = trim((string) ($data['slug'] ?? ''));
        $slug = Slugger::unique(
            $rawSlug !== '' ? $rawSlug : $title,
            fn(string $candidate): bool => $this->slugExists($candidate, $id),
            fallback: 'seri',
        );

        $desc = trim((string) ($data['description'] ?? ''));

        $this->db->table('series')
            ->where('id', $id)
            ->update([
                'slug' => $slug,
                'title' => $title,
                'description' => $desc !== '' ? $desc : null,
            ]);

        $updated = $this->findById($id);
        if ($updated !== null) {
            Event::dispatch('series.after_save', $updated, 'update');
        }

        return true;
    }

    public function delete(int $id): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $this->db->transaction(static function (Database $tx) use ($id): void {
            $tx->table('posts')
                ->where('series_id', $id)
                ->update(['series_id' => null, 'series_order' => 0]);

            $tx->table('series')->where('id', $id)->delete();
        });

        Event::dispatch('series.after_delete', $existing);

        return true;
    }

    /**
     * Returns all posts belonging to a series ordered by `series_order ASC, published_at ASC, id ASC`.
     *
     * @return list<array<string, mixed>>
     */
    public function postsInSeries(int $seriesId, bool $publishedOnly = true, ?string $lang = null): array
    {
        $qb = $this->db->table('posts')
            ->select('id', 'series_id', 'series_order', 'lang', 'slug', 'title', 'excerpt', 'tldr_summary', 'featured_image_id', 'status', 'published_at')
            ->where('series_id', $seriesId)
            ->where('type', 'post');

        if ($publishedOnly) {
            $qb->where('status', PostStatus::PUBLISHED->value);
        }

        if ($lang !== null && trim($lang) !== '') {
            $qb->where('lang', strtolower(trim($lang)));
        }

        return $qb
            ->orderBy('series_order', 'ASC')
            ->orderBy('published_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();
    }

    /**
     * Builds the full top/bottom navigation context for a post belonging to a series.
     *
     * @param array<string, mixed> $post
     * @return array{
     *     series: array<string, mixed>,
     *     series_url: string,
     *     items: list<array<string, mixed>>,
     *     total_parts: int,
     *     current_index: int,
     *     prev: ?array<string, mixed>,
     *     next: ?array<string, mixed>,
     *     top_html: string,
     *     bottom_html: string
     * }|null
     */
    public function buildNavigationContext(array $post): ?array
    {
        $seriesId = (int) ($post['series_id'] ?? 0);
        if ($seriesId <= 0 || ($post['type'] ?? 'post') !== 'post') {
            return null;
        }

        $series = $this->findById($seriesId);
        if ($series === null) {
            return null;
        }

        $lang = strtolower(trim((string) ($post['lang'] ?? 'tr')));
        $chapters = $this->postsInSeries($seriesId, publishedOnly: true, lang: $lang);
        if ($chapters === []) {
            $chapters = $this->postsInSeries($seriesId, publishedOnly: true, lang: null);
        }

        if ($chapters === []) {
            return null;
        }

        $currentId = (int) ($post['id'] ?? 0);
        $items = [];
        $currentIdx = 0;

        foreach ($chapters as $i => $ch) {
            $chId = (int) $ch['id'];
            $chLang = (string) ($ch['lang'] ?? $lang);
            $chSlug = (string) ($ch['slug'] ?? '');
            $isCurrent = $chId === $currentId;
            if ($isCurrent) {
                $currentIdx = $i + 1;
            }

            $items[] = [
                'index' => $i + 1,
                'id' => $chId,
                'series_order' => (int) ($ch['series_order'] ?? 0),
                'lang' => $chLang,
                'slug' => $chSlug,
                'title' => (string) ($ch['title'] ?? ''),
                'url' => '/' . $chLang . '/' . $chSlug,
                'is_current' => $isCurrent,
            ];
        }

        if ($currentIdx === 0) {
            return null;
        }

        $prev = $currentIdx > 1 ? $items[$currentIdx - 2] : null;
        $next = $currentIdx < count($items) ? $items[$currentIdx] : null;
        $seriesUrl = '/' . $lang . '/series/' . (string) $series['slug'];

        $ctx = [
            'series' => $series,
            'series_url' => $seriesUrl,
            'items' => $items,
            'total_parts' => count($items),
            'current_index' => $currentIdx,
            'prev' => $prev,
            'next' => $next,
        ];

        $ctx['top_html'] = self::renderTopBox($ctx, $lang);
        $ctx['bottom_html'] = self::renderBottomBox($ctx, $lang);

        return $ctx;
    }

    /**
     * Renders the top Guide / Series chapter list box.
     *
     * @param array<string, mixed> $ctx
     */
    public static function renderTopBox(array $ctx, string $lang = 'tr'): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $seriesTitle = (string) ($ctx['series']['title'] ?? '');
        $seriesUrl = (string) ($ctx['series_url'] ?? '#');
        $currentIndex = (int) ($ctx['current_index'] ?? 1);
        $totalParts = (int) ($ctx['total_parts'] ?? 1);

        $kicker = $lang === 'en'
            ? sprintf('Guide Series • Part %d of %d', $currentIndex, $totalParts)
            : sprintf('Kılavuz Serisi • Bölüm %d / %d', $currentIndex, $totalParts);

        $listHtml = '';
        /** @var list<array<string, mixed>> $items */
        $items = is_array($ctx['items'] ?? null) ? $ctx['items'] : [];
        foreach ($items as $item) {
            $idx = (int) ($item['index'] ?? 1);
            $title = (string) ($item['title'] ?? '');
            $url = (string) ($item['url'] ?? '#');
            if (!empty($item['is_current'])) {
                $listHtml .= sprintf(
                    '<li class="series-item is-current" aria-current="step"><span class="series-num">%d</span><span>%s</span></li>',
                    $idx,
                    $e($title),
                );
            } else {
                $listHtml .= sprintf(
                    '<li class="series-item"><span class="series-num">%d</span><a href="%s">%s</a></li>',
                    $idx,
                    $e($url),
                    $e($title),
                );
            }
        }

        return sprintf(
            '<nav class="series-box series-box-top" aria-label="%s">'
            . '<div class="series-box-head">'
            . '<span class="series-kicker">%s</span>'
            . '<a href="%s" class="series-title-link">%s</a>'
            . '</div>'
            . '<ol class="series-list">%s</ol>'
            . '</nav>',
            $e($seriesTitle),
            $e($kicker),
            $e($seriesUrl),
            $e($seriesTitle),
            $listHtml,
        );
    }

    /**
     * Renders the bottom Previous / Next chapter navigation box.
     *
     * @param array<string, mixed> $ctx
     */
    public static function renderBottomBox(array $ctx, string $lang = 'tr'): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $seriesTitle = (string) ($ctx['series']['title'] ?? '');
        $seriesUrl = (string) ($ctx['series_url'] ?? '#');
        $prev = is_array($ctx['prev'] ?? null) ? $ctx['prev'] : null;
        $next = is_array($ctx['next'] ?? null) ? $ctx['next'] : null;

        $prevLabel = $lang === 'en' ? 'Previous Part' : 'Önceki Bölüm';
        $nextLabel = $lang === 'en' ? 'Next Part' : 'Sonraki Bölüm';
        $allLabel = $lang === 'en' ? 'View full guide series' : 'Tüm seriyi görüntüle';

        $prevHtml = $prev !== null
            ? sprintf(
                '<a href="%s" class="series-nav-card series-prev" rel="prev"><span class="series-nav-dir">&larr; %s</span><strong>%s</strong></a>',
                $e((string) $prev['url']),
                $e($prevLabel),
                $e((string) $prev['title']),
            )
            : '<div class="series-nav-placeholder" aria-hidden="true"></div>';

        $nextHtml = $next !== null
            ? sprintf(
                '<a href="%s" class="series-nav-card series-next" rel="next"><span class="series-nav-dir">%s &rarr;</span><strong>%s</strong></a>',
                $e((string) $next['url']),
                $e($nextLabel),
                $e((string) $next['title']),
            )
            : '<div class="series-nav-placeholder" aria-hidden="true"></div>';

        return sprintf(
            '<nav class="series-nav-footer" aria-label="%s">'
            . '<div class="series-footer-meta"><span>%s</span><a href="%s">%s &rarr;</a></div>'
            . '<div class="series-prev-next">%s%s</div>'
            . '</nav>',
            $e($seriesTitle),
            $e($seriesTitle),
            $e($seriesUrl),
            $e($allLabel),
            $prevHtml,
            $nextHtml,
        );
    }

    private function slugExists(string $slug, ?int $excludeId = null): bool
    {
        $qb = $this->db->table('series')->where('slug', $slug);
        if ($excludeId !== null) {
            $qb->where('id', '!=', $excludeId);
        }

        return $qb->exists();
    }
}
