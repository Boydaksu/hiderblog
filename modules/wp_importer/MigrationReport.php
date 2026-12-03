<?php

declare(strict_types=1);

namespace Modules\WpImporter;

use Core\Database;
use Core\Enums\PostStatus;
use Core\SeoEngine;
use Throwable;

/**
 * After a WordPress import: does every old address still lead somewhere? One row per imported
 * post with its old URL, new URL and whether a visitor (or Google) following the old link lands
 * on the new page.
 */
final class MigrationReport
{
    /** Status => [label, ok?] */
    public const array STATUSES = [
        'redirect' => ['301 yönlendirme hazır', true],
        'same' => ['Adres değişmedi', true],
        'no_redirect' => ['Yönlendirme yok (eski adres 404 verir)', false],
        'other_target' => ['Başka bir adrese yönleniyor', false],
        'not_published' => ['Yazı yayında değil', false],
        'missing' => ['Yazı silinmiş', false],
        'unknown_source' => ['Eski adres kayıtlı değil', false],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly SeoEngine $seo,
    ) {}

    public function hasItems(): bool
    {
        try {
            return $this->db->tableExists('import_items') && $this->db->fetchColumn('SELECT 1 FROM import_items LIMIT 1') !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{rows: list<array<string, mixed>>, summary: array<string, int>, ok: int, problems: int}
     */
    public function build(): array
    {
        $empty = ['rows' => [], 'summary' => [], 'ok' => 0, 'problems' => 0];
        if (!$this->db->tableExists('import_items')) {
            return $empty;
        }

        try {
            $items = $this->db->fetchAll(
                'SELECT i.source, i.source_id, i.source_url, i.local_id, p.id AS post_id, p.lang, p.slug, p.title, p.status '
                . 'FROM import_items i LEFT JOIN posts p ON p.id = i.local_id ORDER BY i.id',
            );
        } catch (Throwable) {
            // Imports made before the source_url column existed.
            $items = $this->db->fetchAll(
                'SELECT i.source, i.source_id, NULL AS source_url, i.local_id, p.id AS post_id, p.lang, p.slug, p.title, p.status '
                . 'FROM import_items i LEFT JOIN posts p ON p.id = i.local_id ORDER BY i.id',
            );
        }

        $redirectMap = $this->loadRedirectMap();
        $rows = [];
        $summary = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($items as $item) {
            $oldUrl = trim((string) ($item['source_url'] ?? ''));
            $oldPath = self::path($oldUrl);
            $newPath = $item['post_id'] !== null ? '/' . $item['lang'] . '/' . $item['slug'] : '';

            $status = match (true) {
                $item['post_id'] === null => 'missing',
                (string) $item['status'] !== PostStatus::PUBLISHED->value => 'not_published',
                $oldUrl === '' => 'unknown_source',
                $oldPath === $newPath => 'same',
                default => $this->redirectStatus($oldPath, $newPath, $redirectMap),
            };
            $summary[$status]++;

            $rows[] = [
                'title' => (string) ($item['title'] ?? ''),
                'old_url' => $oldUrl,
                'new_url' => $newPath !== '' ? $this->seo->siteUrl . $newPath : '',
                'status' => $status,
                'label' => self::STATUSES[$status][0],
                'ok' => self::STATUSES[$status][1],
            ];
        }

        // Problems first, then the rest in import order.
        usort($rows, static fn(array $a, array $b): int => (int) $a['ok'] <=> (int) $b['ok']);
        $ok = count(array_filter($rows, static fn(array $r): bool => $r['ok']));

        return ['rows' => $rows, 'summary' => array_filter($summary), 'ok' => $ok, 'problems' => count($rows) - $ok];
    }

    /**
     * CSV for spreadsheets or a crawler: old URL, new URL, status.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function toCsv(array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return '';
        }
        fwrite($out, "\u{FEFF}"); // Excel opens UTF-8 correctly with a BOM
        fputcsv($out, ['Eski adres', 'Yeni adres', 'Durum', 'Başlık'], ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($out, [
                self::csvSafe((string) $r['old_url']),
                self::csvSafe((string) $r['new_url']),
                self::csvSafe((string) $r['label']),
                self::csvSafe((string) $r['title']),
            ], ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * @return array<string, string>
     */
    private function loadRedirectMap(): array
    {
        $map = [];
        try {
            $rows = $this->db->table('redirects')->select('source_path', 'target_url')->get();
            foreach ($rows as $row) {
                $src = (string) ($row['source_path'] ?? '');
                $dst = trim((string) ($row['target_url'] ?? ''));
                if ($src !== '' && $dst !== '') {
                    $map[$src] = $dst;
                }
            }
        } catch (Throwable) {
            // Optional table guard.
        }

        return $map;
    }

    /**
     * @param array<string, string> $redirectMap
     */
    private function redirectStatus(string $oldPath, string $newPath, array $redirectMap): string
    {
        $target = $redirectMap[$oldPath] ?? '';
        if ($target === '') {
            return 'no_redirect';
        }

        return self::path($target) === $newPath ? 'redirect' : 'other_target';
    }

    /** Decoded path without the trailing slash ("/t%c3%bcrk%c3%a7e/" → "/türkçe"). */
    private static function path(string $url): string
    {
        $p = parse_url($url, PHP_URL_PATH);
        if (!is_string($p) || $p === '') {
            return '';
        }
        $p = rtrim(rawurldecode($p), '/');

        return $p === '' ? '/' : $p;
    }

    /** Titles starting with = + - @ would run as formulas in a spreadsheet. */
    private static function csvSafe(string $v): string
    {
        return $v !== '' && str_contains('=+-@', $v[0]) ? "'" . $v : $v;
    }
}
