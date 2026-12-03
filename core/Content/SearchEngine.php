<?php

declare(strict_types=1);

namespace Core\Content;

use Core\App;
use Core\Database;
use Core\Enums\DatabaseDriver;
use Core\Enums\PostStatus;
use Core\Event;
use Core\Response;
use Core\Support\TurkishFold;
use Throwable;

/**
 * Türkçe karakter katlamalı (FTS5 / FULLTEXT / güvenli fallback) arama motoru.
 * Kilitli yazıların gövdesini asla indekslemez ve snippet olarak göstermez.
 */
final class SearchEngine
{
    private const array TR_MAP = TurkishFold::MAP;

    /** Upper bound on rows the fallback scores in PHP after the SQL token filter. */
    private const int FALLBACK_CANDIDATES = 2000;

    private ?bool $ftsAvailable = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function registerHooks(App $app): void
    {
        Event::listen('post.after_save', function (array $post): void {
            try {
                $this->syncPost($post);
            } catch (Throwable) {
                // FTS index refresh must never break saving a post.
            }
        }, priority: 25);

        Event::listen('post.after_delete', function (array|int $post): void {
            try {
                $postId = is_array($post) ? (int) ($post['id'] ?? 0) : $post;
                if ($postId > 0) {
                    $this->removePost($postId);
                }
            } catch (Throwable) {
                // Ignore if index table does not exist.
            }
        }, priority: 25);

        Event::listen('post.status_changed', function (array $post): void {
            try {
                $this->syncPost($post);
            } catch (Throwable) {
                // Index refresh must never break status transitions.
            }
        }, priority: 25);
    }

    public static function normalizeTurkish(string $text): string
    {
        $plain = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = strtr($plain, self::TR_MAP);
        $plain = mb_strtolower($plain, 'UTF-8');
        $plain = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $plain) ?? $plain;

        return trim(preg_replace('/\s+/u', ' ', $plain) ?? '');
    }

    /**
     * @return list<string>
     */
    public static function tokenize(string $query): array
    {
        $norm = self::normalizeTurkish($query);
        if ($norm === '') {
            return [];
        }

        $parts = explode(' ', $norm);
        $tokens = [];
        foreach ($parts as $p) {
            if (mb_strlen($p) >= 2 && !in_array($p, $tokens, true)) {
                $tokens[] = $p;
                if (count($tokens) >= 8) {
                    break;
                }
            }
        }

        return $tokens;
    }

    public function isFtsAvailable(): bool
    {
        if ($this->ftsAvailable !== null) {
            return $this->ftsAvailable;
        }

        if ($this->db->driver !== DatabaseDriver::SQLITE) {
            return $this->ftsAvailable = false;
        }

        try {
            $row = $this->db->fetchOne(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'posts_fts' LIMIT 1"
            );
            return $this->ftsAvailable = ($row !== null);
        } catch (Throwable) {
            return $this->ftsAvailable = false;
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    public function syncPost(array $post): void
    {
        if (!$this->isFtsAvailable()) {
            return;
        }

        $postId = (int) ($post['id'] ?? 0);
        if ($postId <= 0) {
            return;
        }

        $this->removePost($postId);

        $status = (string) ($post['status'] ?? '');
        $type = (string) ($post['type'] ?? 'post');
        if ($status !== PostStatus::PUBLISHED->value || !in_array($type, ['post', 'page'], true)) {
            return;
        }

        $locked = self::isRowLocked($post);
        $excerptRaw = trim((string) ($post['excerpt'] ?? '')) !== ''
            ? (string) $post['excerpt']
            : (string) ($post['tldr_summary'] ?? '');

        $this->db->execute(
            'INSERT INTO posts_fts (post_id, lang, type, title_norm, excerpt_norm, content_norm) VALUES (?, ?, ?, ?, ?, ?)',
            [
                $postId,
                (string) ($post['lang'] ?? 'tr'),
                $type,
                self::normalizeTurkish((string) ($post['title'] ?? '')),
                self::normalizeTurkish($excerptRaw),
                $locked ? '' : self::normalizeTurkish((string) ($post['content'] ?? '')),
            ]
        );
    }

    public function removePost(int $postId): void
    {
        if ($postId <= 0 || !$this->isFtsAvailable()) {
            return;
        }

        $this->db->execute('DELETE FROM posts_fts WHERE post_id = ?', [$postId]);
    }

    public function rebuildIndex(): int
    {
        if (!$this->isFtsAvailable()) {
            return 0;
        }

        $this->db->execute('DELETE FROM posts_fts');
        $rows = $this->db->fetchAll(
            "SELECT id, lang, type, status, title, excerpt, tldr_summary, content, is_locked, lock_type
             FROM posts
             WHERE status = ? AND type IN ('post', 'page')",
            [PostStatus::PUBLISHED->value]
        );

        $count = 0;
        foreach ($rows as $row) {
            $this->syncPost($row);
            $count++;
        }

        return $count;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int}
     */
    public function search(string $query, string $lang, int $page = 1, int $perPage = 12): array
    {
        $q = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));
        if (mb_strlen($q) < 2) {
            return ['items' => [], 'total' => 0, 'current_page' => 1, 'last_page' => 1];
        }

        $q = mb_substr($q, 0, 100);
        $tokens = self::tokenize($q);
        if ($tokens === []) {
            return ['items' => [], 'total' => 0, 'current_page' => 1, 'last_page' => 1];
        }

        if ($this->isFtsAvailable()) {
            $res = $this->searchViaSqliteFts($tokens, $lang, $page, $perPage);
            if ($res !== null) {
                return $res;
            }
        } elseif ($this->db->driver === DatabaseDriver::MYSQL) {
            $res = $this->searchViaMysqlFulltext($tokens, $lang, $page, $perPage);
            if ($res !== null) {
                return $res;
            }
        }

        return $this->searchFallback($q, $tokens, $lang, $page, $perPage);
    }

    /**
     * @param list<string> $tokens
     * @return array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int}|null
     */
    private function searchViaSqliteFts(array $tokens, string $lang, int $page, int $perPage): ?array
    {
        try {
            $ftsCount = (int) $this->db->fetchColumn('SELECT COUNT(*) FROM posts_fts');
            if ($ftsCount === 0) {
                $pubCount = (int) $this->db->fetchColumn(
                    "SELECT COUNT(*) FROM posts WHERE status = ? AND type IN ('post', 'page')",
                    [PostStatus::PUBLISHED->value]
                );
                if ($pubCount > 0) {
                    $this->rebuildIndex();
                }
            }

            $matchExpr = implode(' AND ', array_map(
                static fn(string $tok): string => '"' . str_replace('"', '', $tok) . '"*',
                $tokens
            ));

            $whereSql = "posts_fts MATCH ? AND p.status = ? AND p.lang = ? AND p.type IN ('post', 'page')";
            $params = [$matchExpr, PostStatus::PUBLISHED->value, $lang];

            $total = (int) $this->db->fetchColumn(
                'SELECT COUNT(*) FROM posts_fts INNER JOIN posts p ON p.id = posts_fts.post_id WHERE ' . $whereSql,
                $params
            );
            $lastPage = max(1, (int) ceil($total / $perPage));
            $currentPage = min($page, $lastPage);
            $offset = ($currentPage - 1) * $perPage;

            $items = $this->db->fetchAll(
                "SELECT p.id, p.lang, p.slug, p.title, p.excerpt, p.tldr_summary, p.content, p.featured_image_id, p.published_at, p.type, p.is_locked, p.lock_type
                 FROM posts_fts
                 INNER JOIN posts p ON p.id = posts_fts.post_id
                 WHERE {$whereSql}
                 ORDER BY bm25(posts_fts, 10.0, 5.0, 1.0), p.published_at DESC, p.id DESC
                 LIMIT {$perPage} OFFSET {$offset}",
                $params
            );

            return [
                'items' => $this->attachSnippets($items, $tokens),
                'total' => $total,
                'current_page' => $currentPage,
                'last_page' => $lastPage,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Uses MariaDB/MySQL FULLTEXT index in boolean mode as a fast candidate filter when
     * tokens meet standard InnoDB word length (>= 3), then scores/filters locked posts in PHP.
     *
     * @param list<string> $tokens
     * @return array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int}|null
     */
    private function searchViaMysqlFulltext(array $tokens, string $lang, int $page, int $perPage): ?array
    {
        foreach ($tokens as $tok) {
            if (mb_strlen($tok) < 3) {
                return null;
            }
        }

        $booleanTerms = implode(' ', array_map(
            static fn(string $tok): string => '+' . preg_replace('/[^\p{L}\p{N}_]/u', '', $tok) . '*',
            $tokens,
        ));
        if (trim($booleanTerms) === '') {
            return null;
        }

        try {
            $rows = $this->db->fetchAll(
                "SELECT id, lang, slug, title, excerpt, tldr_summary, content, featured_image_id, published_at, type, is_locked, lock_type
                 FROM posts
                 WHERE status = ? AND lang = ? AND type IN ('post', 'page')
                   AND MATCH(title, excerpt, content) AGAINST(? IN BOOLEAN MODE)
                 LIMIT " . self::FALLBACK_CANDIDATES,
                [PostStatus::PUBLISHED->value, $lang, $booleanTerms],
            );
            if ($rows === []) {
                // Fall back cleanly in case stopwords, Turkish ı folding, or index state hid matches.
                return null;
            }

            $result = $this->scoreAndPaginateCandidates($rows, $tokens, $page, $perPage);
            return $result['total'] > 0 ? $result : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param list<string> $tokens
     * @return array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int}
     */
    private function searchFallback(string $rawQuery, array $tokens, string $lang, int $page, int $perPage): array
    {
        // SQL narrows the candidates (every token must appear somewhere); the PHP loop below
        // decides the real match with Turkish folding and never matches a locked post's body.
        [$tokenSql, $tokenParams] = $this->candidateFilter($tokens);
        $rows = $this->db->fetchAll(
            "SELECT id, lang, slug, title, excerpt, tldr_summary, content, featured_image_id, published_at, type, is_locked, lock_type
             FROM posts
             WHERE status = ? AND lang = ? AND type IN ('post', 'page'){$tokenSql}
             ORDER BY published_at DESC, id DESC
             LIMIT " . self::FALLBACK_CANDIDATES,
            [PostStatus::PUBLISHED->value, $lang, ...$tokenParams]
        );

        return $this->scoreAndPaginateCandidates($rows, $tokens, $page, $perPage);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $tokens
     * @return array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int}
     */
    private function scoreAndPaginateCandidates(array $rows, array $tokens, int $page, int $perPage): array
    {
        $scored = [];
        foreach ($rows as $row) {
            $locked = self::isRowLocked($row);
            $tNorm = self::normalizeTurkish((string) ($row['title'] ?? ''));
            $eNorm = self::normalizeTurkish(trim((string) ($row['excerpt'] ?? '')) !== ''
                ? (string) $row['excerpt']
                : (string) ($row['tldr_summary'] ?? ''));
            $cNorm = $locked ? '' : self::normalizeTurkish((string) ($row['content'] ?? ''));

            $score = 0;
            $matchedAll = true;
            foreach ($tokens as $tok) {
                $inTitle = str_contains($tNorm, $tok);
                $inExcerpt = str_contains($eNorm, $tok);
                $inContent = !$locked && str_contains($cNorm, $tok);
                if (!$inTitle && !$inExcerpt && !$inContent) {
                    $matchedAll = false;
                    break;
                }
                $score += ($inTitle ? 10 : 0) + ($inExcerpt ? 5 : 0) + ($inContent ? 1 : 0);
            }

            if ($matchedAll) {
                $row['_score'] = $score;
                $scored[] = $row;
            }
        }

        usort($scored, static function (array $a, array $b): int {
            $cmp = ($b['_score'] ?? 0) <=> ($a['_score'] ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp((string) ($b['published_at'] ?? ''), (string) ($a['published_at'] ?? ''));
        });

        $total = count($scored);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = min($page, $lastPage);
        $offset = ($currentPage - 1) * $perPage;
        $slice = array_slice($scored, $offset, $perPage);

        return [
            'items' => $this->attachSnippets($slice, $tokens),
            'total' => $total,
            'current_page' => $currentPage,
            'last_page' => $lastPage,
        ];
    }

    /**
     * One "(title LIKE ? OR excerpt LIKE ? OR tldr_summary LIKE ? OR content LIKE ?)" group per token.
     * SQLite folds with hb_fold(). MySQL/MariaDB folds case and accents through the
     * utf8mb4_unicode_ci collation; "i" becomes the one-character wildcard "_" there so that
     * İ/ı/I/i all pass whatever the collation thinks of the dotless ı.
     *
     * @param list<string> $tokens
     * @return array{0: string, 1: list<string>}
     */
    private function candidateFilter(array $tokens): array
    {
        $sqlite = $this->db->driver === DatabaseDriver::SQLITE;
        $columns = ['title', "COALESCE(excerpt, '')", "COALESCE(tldr_summary, '')", "COALESCE(content, '')"];
        $sql = '';
        $params = [];
        foreach ($tokens as $tok) {
            // Tokens hold only letters and digits (normalizeTurkish), so no LIKE escaping is needed.
            $pattern = '%' . ($sqlite ? $tok : str_replace('i', '_', $tok)) . '%';
            $parts = [];
            foreach ($columns as $col) {
                $parts[] = ($sqlite ? 'hb_fold(' . $col . ')' : $col) . ' LIKE ?';
                $params[] = $pattern;
            }
            $sql .= ' AND (' . implode(' OR ', $parts) . ')';
        }

        return [$sql, $params];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<string> $tokens
     * @return list<array<string, mixed>>
     */
    private function attachSnippets(array $items, array $tokens): array
    {
        $out = [];
        foreach ($items as $row) {
            $row['search_snippet'] = $this->buildSnippet($row, $tokens);
            unset($row['content'], $row['_score'], $row['is_locked'], $row['lock_type']);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Builds an XSS-safe HTML snippet with `<mark>` highlights without exposing locked content.
     *
     * @param array<string, mixed> $row
     * @param list<string> $tokens
     */
    private function buildSnippet(array $row, array $tokens): string
    {
        $locked = self::isRowLocked($row);
        $source = trim((string) ($row['tldr_summary'] ?? ($row['excerpt'] ?? '')));
        if (!$locked) {
            $bodyPlain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($row['content'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($source === '') {
                $source = $bodyPlain;
            } else {
                $exNorm = self::normalizeTurkish($source);
                $hasInExcerpt = false;
                foreach ($tokens as $tok) {
                    if (str_contains($exNorm, $tok)) {
                        $hasInExcerpt = true;
                        break;
                    }
                }
                if (!$hasInExcerpt && $bodyPlain !== '') {
                    $source = $bodyPlain;
                }
            }
        }

        $source = trim(preg_replace('/\s+/u', ' ', $source) ?? '');
        if ($source === '') {
            return '';
        }

        $window = mb_substr($source, 0, 170);
        if (mb_strlen($source) > 170) {
            $normSource = self::foldCharByChar($source);
            $hitPos = null;
            foreach ($tokens as $tok) {
                $pos = mb_stripos($normSource, $tok, 0, 'UTF-8');
                if ($pos !== false && ($hitPos === null || $pos < $hitPos)) {
                    $hitPos = $pos;
                }
            }
            $start = $hitPos !== null ? max(0, $hitPos - 45) : 0;
            $slice = mb_substr($source, $start, 170);
            $window = ($start > 0 ? '…' : '') . trim($slice) . ($start + 170 < mb_strlen($source) ? '…' : '');
        }

        return self::highlightTokens($window, $tokens);
    }

    /**
     * Escapes text safely and wraps case/accent-folded token matches in `<mark>...</mark>`.
     *
     * @param list<string> $tokens
     */
    private static function highlightTokens(string $text, array $tokens): string
    {
        if ($text === '' || $tokens === []) {
            return Response::escape($text);
        }

        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $len = count($chars);
        if ($len === 0) {
            return '';
        }

        $folded = '';
        $charMap = [];
        foreach ($chars as $idx => $ch) {
            $f = mb_strtolower(strtr($ch, self::TR_MAP), 'UTF-8');
            $fLen = mb_strlen($f, 'UTF-8');
            for ($k = 0; $k < $fLen; $k++) {
                $charMap[] = $idx;
            }
            $folded .= $f;
        }

        $marked = array_fill(0, $len, false);
        foreach ($tokens as $tok) {
            $tLen = mb_strlen($tok, 'UTF-8');
            if ($tLen < 2) {
                continue;
            }
            $offset = 0;
            while (($pos = mb_strpos($folded, $tok, $offset, 'UTF-8')) !== false) {
                for ($i = $pos; $i < $pos + $tLen; $i++) {
                    if (isset($charMap[$i])) {
                        $marked[$charMap[$i]] = true;
                    }
                }
                $offset = $pos + $tLen;
            }
        }

        $out = '';
        $inMark = false;
        foreach ($chars as $idx => $ch) {
            $want = $marked[$idx];
            if ($want && !$inMark) {
                $out .= '<mark>';
                $inMark = true;
            } elseif (!$want && $inMark) {
                $out .= '</mark>';
                $inMark = false;
            }
            $out .= Response::escape($ch);
        }
        if ($inMark) {
            $out .= '</mark>';
        }

        return $out;
    }

    private static function foldCharByChar(string $text): string
    {
        return mb_strtolower(strtr($text, self::TR_MAP), 'UTF-8');
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function isRowLocked(array $row): bool
    {
        if (((int) ($row['is_locked'] ?? 0)) === 1) {
            return true;
        }
        $lockType = strtolower(trim((string) ($row['lock_type'] ?? 'none')));

        return $lockType !== '' && $lockType !== 'none';
    }
}
