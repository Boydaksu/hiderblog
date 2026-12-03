<?php

declare(strict_types=1);

namespace Core\Media;

use Core\Support\Bytes;
use Core\Config;
use Core\Database;
use Core\Event;
use Core\MediaEngine;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

/**
 * Orphan Media Scanner & One-Click Cleaner (`v3.0 Faz 9.2`).
 *
 * Detects two categories of unused media without false positives:
 *  1. Unreferenced `media` DB records (neither in `posts.featured_image_id`, `posts.content/excerpt/schema_data`,
 *     `users.avatar_url`, `ad_slots.html_code`, `series.description`, nor `settings` / `og_logo_media_id`).
 *  2. Dangling disk files under `public/uploads/` that belong to no `media` row and no content reference.
 */
final class OrphanMediaScanner
{
    public private(set) string $uploadsDir;

    public private(set) string $publicPrefix = '/uploads';

    public function __construct(
        private readonly Database $db,
        private readonly MediaEngine $media,
        Config $config,
    ) {
        $this->uploadsDir = rtrim(
            str_replace('\\', '/', $config->string('paths.uploads', $config->basePath . '/public/uploads')),
            '/',
        );
    }

    /**
     * Scans DB records and `public/uploads/` to report all unreferenced media & dangling files.
     *
     * @return array{
     *     scanned_media_count: int,
     *     scanned_disk_files: int,
     *     orphan_records: list<array{item: MediaItem, disk_bytes: int, human_size: string, file_count: int}>,
     *     dangling_files: list<array{relative_path: string, public_path: string, size_bytes: int, human_size: string, modified_at: string}>,
     *     total_orphan_count: int,
     *     reclaimable_bytes: int,
     *     reclaimable_human: string
     * }
     */
    public function scan(): array
    {
        $refs = $this->collectReferences();
        $refIds = $refs['ids'];
        $corpus = $refs['corpus'];

        $rows = $this->db->table('media')->orderBy('id', 'DESC')->get();
        $trackedRelativePaths = [];
        $orphanRecords = [];
        $reclaimableBytes = 0;
        $uploadsReal = realpath($this->uploadsDir);

        foreach ($rows as $row) {
            $item = MediaItem::fromRow($row);
            $paths = $item->allFilePaths();

            foreach ($paths as $p) {
                $rel = $this->toRelativeUploadPath($p);
                if ($rel !== null) {
                    $trackedRelativePaths[$rel] = true;
                }
            }

            if ($this->isMediaItemReferenced($item, $paths, $refIds, $corpus)) {
                continue;
            }

            $diskBytes = $this->measureItemBytes($item, $paths, $uploadsReal);
            $reclaimableBytes += $diskBytes;

            $orphanRecords[] = [
                'item' => $item,
                'disk_bytes' => $diskBytes,
                'human_size' => Bytes::human($diskBytes),
                'file_count' => count($paths),
            ];
        }

        $scannedDiskFiles = 0;
        $danglingFiles = [];

        if ($uploadsReal !== false && is_dir($uploadsReal)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($uploadsReal, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $basename = $file->getFilename();
                if (str_starts_with($basename, '.')) {
                    continue;
                }

                $scannedDiskFiles++;
                $abs = $file->getPathname();
                $rel = ltrim(str_replace('\\', '/', substr($abs, strlen($uploadsReal))), '/');
                if ($rel === '' || isset($trackedRelativePaths[$rel])) {
                    continue;
                }

                $publicPath = $this->publicPrefix . '/' . $rel;
                if ($corpus !== '' && (str_contains($corpus, $publicPath) || str_contains($corpus, $rel))) {
                    continue;
                }

                $bytes = (int) $file->getSize();
                $reclaimableBytes += $bytes;
                $danglingFiles[] = [
                    'relative_path' => $rel,
                    'public_path' => $publicPath,
                    'size_bytes' => $bytes,
                    'human_size' => Bytes::human($bytes),
                    'modified_at' => gmdate('Y-m-d H:i:s', (int) $file->getMTime()),
                ];
            }
        }

        usort($danglingFiles, static fn(array $a, array $b): int => strcmp($a['relative_path'], $b['relative_path']));

        return [
            'scanned_media_count' => count($rows),
            'scanned_disk_files' => $scannedDiskFiles,
            'orphan_records' => $orphanRecords,
            'dangling_files' => $danglingFiles,
            'total_orphan_count' => count($orphanRecords) + count($danglingFiles),
            'reclaimable_bytes' => $reclaimableBytes,
            'reclaimable_human' => Bytes::human($reclaimableBytes),
        ];
    }

    /**
     * Purges all detected orphan media records and dangling disk files in one operation.
     *
     * @return array{deleted_records: int, deleted_files: int, reclaimed_bytes: int, reclaimed_human: string}
     */
    public function purgeAll(): array
    {
        $report = $this->scan();

        $ids = array_map(
            static fn(array $entry): int => $entry['item']->id,
            $report['orphan_records'],
        );
        $dangling = array_map(
            static fn(array $entry): string => $entry['relative_path'],
            $report['dangling_files'],
        );

        return $this->purgeSelected($ids, $dangling, $report);
    }

    /**
     * Safely deletes only verified unreferenced media IDs and verified dangling relative file paths.
     *
     * @param list<int> $mediaIds
     * @param list<string> $danglingRelPaths
     * @param array<string, mixed>|null $preScanned
     * @return array{deleted_records: int, deleted_files: int, reclaimed_bytes: int, reclaimed_human: string}
     */
    public function purgeSelected(array $mediaIds, array $danglingRelPaths, ?array $preScanned = null): array
    {
        $report = $preScanned ?? $this->scan();

        /** @var array<int, int> $verifiedOrphanIds */
        $verifiedOrphanIds = [];
        foreach ($report['orphan_records'] as $entry) {
            $verifiedOrphanIds[$entry['item']->id] = (int) $entry['disk_bytes'];
        }

        /** @var array<string, int> $verifiedDangling */
        $verifiedDangling = [];
        foreach ($report['dangling_files'] as $entry) {
            $verifiedDangling[(string) $entry['relative_path']] = (int) $entry['size_bytes'];
        }

        $deletedRecords = 0;
        $deletedFiles = 0;
        $reclaimedBytes = 0;

        foreach (array_unique(array_map('intval', $mediaIds)) as $id) {
            if ($id <= 0 || !isset($verifiedOrphanIds[$id])) {
                continue;
            }
            if ($this->media->delete($id)) {
                $deletedRecords++;
                $reclaimedBytes += $verifiedOrphanIds[$id];
            }
        }

        $uploadsReal = realpath($this->uploadsDir);
        if ($uploadsReal !== false) {
            foreach (array_unique($danglingRelPaths) as $relPath) {
                $cleanRel = ltrim(str_replace('\\', '/', trim((string) $relPath)), '/');
                if ($cleanRel === '' || str_contains($cleanRel, '..') || str_contains($cleanRel, "\0") || !isset($verifiedDangling[$cleanRel])) {
                    continue;
                }

                $abs = $uploadsReal . '/' . $cleanRel;
                $resolved = realpath($abs);
                if (
                    $resolved !== false
                    && str_starts_with($resolved, $uploadsReal . DIRECTORY_SEPARATOR)
                    && is_file($resolved)
                    && @unlink($resolved)
                ) {
                    $deletedFiles++;
                    $reclaimedBytes += $verifiedDangling[$cleanRel];
                    $this->pruneEmptyParentDirs(dirname($resolved), $uploadsReal);
                }
            }
        }

        if ($deletedRecords > 0 || $deletedFiles > 0) {
            Event::dispatch('media.orphans_purged', [
                'deleted_records' => $deletedRecords,
                'deleted_files' => $deletedFiles,
                'reclaimed_bytes' => $reclaimedBytes,
            ]);
        }

        return [
            'deleted_records' => $deletedRecords,
            'deleted_files' => $deletedFiles,
            'reclaimed_bytes' => $reclaimedBytes,
            'reclaimed_human' => Bytes::human($reclaimedBytes),
        ];
    }


    /**
     * Collects all referenced media IDs and searchable text corpora from posts, users, settings, ads, and series.
     *
     * @return array{ids: array<int, true>, corpus: string}
     */
    private function collectReferences(): array
    {
        $ids = [];
        $matchedRefs = [];
        $lastId = 0;

        while (true) {
            $postRows = $this->db->table('posts')
                ->select('id', 'featured_image_id', 'content', 'excerpt', 'schema_data', 'canonical_url')
                ->where('id', '>', $lastId)
                ->orderBy('id', 'ASC')
                ->limit(50)
                ->get();

            if ($postRows === []) {
                break;
            }

            foreach ($postRows as $row) {
                $lastId = (int) $row['id'];
                $fid = (int) ($row['featured_image_id'] ?? 0);
                if ($fid > 0) {
                    $ids[$fid] = true;
                }
                foreach (['content', 'excerpt', 'schema_data', 'canonical_url'] as $field) {
                    $val = $row[$field] ?? null;
                    if (!is_string($val) || $val === '') {
                        continue;
                    }
                    if (preg_match_all('#/?(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9._-]+\.[a-zA-Z0-9]{2,6}#', $val, $m)) {
                        foreach ($m[0] as $refToken) {
                            $matchedRefs[$refToken] = true;
                        }
                    }
                }
            }

            if (count($postRows) < 50) {
                break;
            }
        }

        $chunks = $matchedRefs !== [] ? [implode("\n", array_keys($matchedRefs))] : [];

        $userRows = $this->db->table('users')
            ->select('avatar_url')
            ->whereNotNull('avatar_url')
            ->get();
        foreach ($userRows as $row) {
            if (is_string($row['avatar_url'] ?? null) && $row['avatar_url'] !== '') {
                $chunks[] = $row['avatar_url'];
            }
        }

        $settingRows = $this->db->table('settings')->select('setting_key', 'setting_value')->get();
        foreach ($settingRows as $row) {
            $k = (string) ($row['setting_key'] ?? '');
            $v = $row['setting_value'] ?? null;
            if (!is_string($v) || $v === '') {
                continue;
            }
            $chunks[] = $v;
            if (($k === 'og_logo_media_id' || str_ends_with($k, '_media_id')) && is_numeric($v) && (int) $v > 0) {
                $ids[(int) $v] = true;
            }
        }

        try {
            $adRows = $this->db->table('ad_slots')->select('html_code')->get();
            foreach ($adRows as $row) {
                if (is_string($row['html_code'] ?? null) && $row['html_code'] !== '') {
                    $chunks[] = $row['html_code'];
                }
            }
        } catch (Throwable) {
            // Optional table guard.
        }

        try {
            $seriesRows = $this->db->table('series')->select('description')->whereNotNull('description')->get();
            foreach ($seriesRows as $row) {
                if (is_string($row['description'] ?? null) && $row['description'] !== '') {
                    $chunks[] = $row['description'];
                }
            }
        } catch (Throwable) {
            // Optional table guard.
        }

        $corpus = implode("\n", $chunks);

        /** @var array{ids: array<int, true>, corpus: string} $filtered */
        $filtered = Event::apply('media.orphan_scan_references', [
            'ids' => $ids,
            'corpus' => $corpus,
        ]);

        return $filtered;
    }

    /**
     * @param list<string> $paths
     * @param array<int, true> $refIds
     */
    private function isMediaItemReferenced(MediaItem $item, array $paths, array $refIds, string $corpus): bool
    {
        if (isset($refIds[$item->id])) {
            return true;
        }

        if ($corpus === '') {
            return false;
        }

        foreach ($paths as $path) {
            if ($path !== '' && str_contains($corpus, $path)) {
                return true;
            }
            $rel = $this->toRelativeUploadPath($path);
            if ($rel !== null && (str_contains($corpus, $this->publicPrefix . '/' . $rel) || str_contains($corpus, $rel))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $paths
     */
    private function measureItemBytes(MediaItem $item, array $paths, string|false $uploadsReal): int
    {
        if ($item->storageDriver !== 'local' || $uploadsReal === false) {
            return max(0, $item->fileSize);
        }

        $sum = 0;
        foreach ($paths as $p) {
            $rel = $this->toRelativeUploadPath($p);
            if ($rel === null) {
                continue;
            }
            $abs = $uploadsReal . '/' . $rel;
            if (is_file($abs)) {
                $sum += (int) filesize($abs);
            }
        }

        return $sum > 0 ? $sum : max(0, $item->fileSize);
    }

    private function toRelativeUploadPath(string $pathOrUrl): ?string
    {
        $trimmed = trim($pathOrUrl);
        if ($trimmed === '') {
            return null;
        }

        $pathOnly = str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://')
            ? (string) (parse_url($trimmed, PHP_URL_PATH) ?? '')
            : $trimmed;

        if (str_starts_with($pathOnly, $this->publicPrefix . '/')) {
            return ltrim(substr($pathOnly, strlen($this->publicPrefix)), '/');
        }

        return null;
    }

    private function pruneEmptyParentDirs(string $dir, string $rootReal): void
    {
        $current = str_replace('\\', '/', $dir);
        $root = rtrim(str_replace('\\', '/', $rootReal), '/');

        while (strlen($current) > strlen($root) && str_starts_with($current, $root . '/')) {
            $entries = @scandir($current);
            if (!is_array($entries)) {
                break;
            }
            $nonDot = array_diff($entries, ['.', '..']);
            if ($nonDot !== []) {
                break;
            }
            if (!@rmdir($current)) {
                break;
            }
            $current = dirname($current);
        }
    }
}
