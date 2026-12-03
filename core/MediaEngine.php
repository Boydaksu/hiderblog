<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\StorageDriver;
use Core\Media\MediaItem;
use Core\Media\S3StorageClient;
use Core\Support\FilesystemProbe;
use Core\Support\Slugger;
use finfo;
use GdImage;
use Imagick;
use InvalidArgumentException;
use RuntimeException;

/**
 * Automatic WebP/AVIF Media Engine with GD & Imagick support and responsive srcset generation
 * (mobile 480w, tablet 800w, desktop 1280w) for 100/100 Core Web Vitals.
 */
final class MediaEngine
{
    public const array BREAKPOINTS = [480, 800, 1280];

    public const int MAX_FILE_BYTES = 12 * 1024 * 1024; // 12 MB
    /** Largest image GD is asked to open, whatever the memory limit (40 MP ≈ 7300×5500). */
    public const int MAX_PIXELS = 40_000_000;

    public const int WEBP_QUALITY = 82;

    public const int AVIF_QUALITY = 65;

    private const array ALLOWED_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/avif',
        'image/gif',
    ];

    private const array ALLOWED_DOC_MIMES = [
        'application/pdf',
    ];

    public private(set) string $uploadsDir;

    public private(set) string $publicPrefix;

    public string $driverName {
        get => match (true) {
            extension_loaded('imagick') && class_exists(Imagick::class) => 'imagick',
            extension_loaded('gd') => 'gd',
            default => 'none',
        };
    }

    public bool $supportsWebp {
        get {
            if ($this->driverName === 'imagick') {
                return in_array('WEBP', Imagick::queryFormats('WEBP'), true);
            }
            if ($this->driverName === 'gd') {
                $info = gd_info();
                return !empty($info['WebP Support']) && function_exists('imagewebp');
            }
            return false;
        }
    }

    public bool $supportsAvif {
        get {
            if ($this->driverName === 'imagick') {
                return in_array('AVIF', Imagick::queryFormats('AVIF'), true);
            }
            if ($this->driverName === 'gd') {
                $info = gd_info();
                return !empty($info['AVIF Support']) && function_exists('imageavif');
            }
            return false;
        }
    }

    private readonly S3StorageClient $s3;

    public function __construct(
        private readonly Database $db,
        Config $config,
        ?S3StorageClient $s3 = null,
    ) {
        $this->uploadsDir = rtrim(
            str_replace('\\', '/', $config->string('paths.uploads', $config->basePath . '/public/uploads')),
            '/',
        );
        $this->publicPrefix = '/uploads';
        $this->s3 = $s3 ?? new S3StorageClient($db, $config);
    }

    public function storageClient(): S3StorageClient
    {
        return $this->s3;
    }

    public function pendingLocalOffloadCount(): int
    {
        return $this->db->table('media')
            ->where('storage_driver', StorageDriver::LOCAL->value)
            ->count();
    }

    /**
     * Handles an uploaded file array from $_FILES / Request::file().
     *
     * @param array<string, mixed> $file
     */
    public function handleUpload(array $file, string $altText = ''): MediaItem
    {
        $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errorCode !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException($this->uploadErrorMessage($errorCode));
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        $originalName = (string) ($file['name'] ?? 'dosya');

        if ($tmpPath === '' || !FilesystemProbe::isReadableFile($tmpPath)) {
            throw new InvalidArgumentException('Yüklenen geçici dosya okunamadı.');
        }

        return $this->importFromFile($tmpPath, $originalName, $altText);
    }

    /**
     * Imports any local file (upload or WP WXR migration asset), converts raster images
     * to WebP (and AVIF if supported), generates responsive srcset widths, and stores DB metadata.
     */
    public function importFromFile(string $sourcePath, string $originalName, string $altText = ''): MediaItem
    {
        if (!FilesystemProbe::isReadableFile($sourcePath)) {
            throw new InvalidArgumentException('Kaynak medya dosyası bulunamadı.');
        }

        $fileSize = (int) filesize($sourcePath);
        if ($fileSize <= 0) {
            throw new InvalidArgumentException('Boş dosya yüklenemez.');
        }
        if ($fileSize > self::MAX_FILE_BYTES) {
            throw new InvalidArgumentException('Dosya boyutu 12 MB sınırını aşıyor.');
        }

        $mime = $this->detectRealMimeType($sourcePath);
        $isImage = in_array($mime, self::ALLOWED_IMAGE_MIMES, true);
        $isDoc = in_array($mime, self::ALLOWED_DOC_MIMES, true);

        if (!$isImage && !$isDoc) {
            throw new InvalidArgumentException(sprintf(
                'Desteklenmeyen dosya türü (%s). İzin verilenler: JPG, PNG, WebP, AVIF, GIF, PDF.',
                $mime,
            ));
        }

        $subDir = gmdate('Y/m');
        $targetDir = $this->uploadsDir . '/' . $subDir;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Medya yükleme dizini oluşturulamadı.');
        }

        $baseName = pathinfo($originalName, PATHINFO_FILENAME);
        $slug = Slugger::slugify($baseName, 'medya', 80) . '-' . substr(bin2hex(random_bytes(4)), 0, 6);
        $cleanAlt = trim($altText) !== '' ? mb_substr(trim($altText), 0, 255) : null;

        if (!$isImage) {
            $destFilename = $slug . '.pdf';
            $destAbs = $targetDir . '/' . $destFilename;
            if (!copy($sourcePath, $destAbs)) {
                throw new RuntimeException('Belge dosyası kaydedilemedi.');
            }
            $publicPath = $this->publicPrefix . '/' . $subDir . '/' . $destFilename;

            return $this->persistRecord(
                filename: $destFilename,
                publicPath: $publicPath,
                mimeType: $mime,
                fileSize: (int) filesize($destAbs),
                width: null,
                height: null,
                altText: $cleanAlt,
                variants: [],
            );
        }

        return $this->processImage($sourcePath, $mime, $targetDir, $subDir, $slug, $cleanAlt);
    }

    /**
     * Lists media items with optional search and pagination.
     *
     * @return array{items: list<MediaItem>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function list(int $page = 1, int $perPage = 24, string $search = ''): array
    {
        $qb = $this->db->table('media')->orderBy('id', 'DESC');
        if (trim($search) !== '') {
            $qb->whereContainsAny(['filename', 'alt_text'], trim($search));
        }

        $paginated = $qb->paginate($page, $perPage);
        $items = array_map(static fn(array $row): MediaItem => MediaItem::fromRow($row), $paginated['items']);

        return [
            'items' => $items,
            'total' => $paginated['total'],
            'per_page' => $paginated['per_page'],
            'current_page' => $paginated['current_page'],
            'last_page' => $paginated['last_page'],
        ];
    }

    /**
     * Loads several media items with one query (avoids N+1 on archive pages).
     *
     * @param list<int> $ids
     * @return array<int, MediaItem> keyed by id
     */
    public function findByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->table('media')->whereIn('id', $ids)->get() as $row) {
            $item = MediaItem::fromRow($row);
            $out[$item->id] = $item;
        }

        return $out;
    }

    /**
     * @param list<string> $paths
     * @return array<string, MediaItem> keyed by path
     */
    public function findByPaths(array $paths): array
    {
        $paths = array_values(array_unique(array_filter($paths, static fn(string $p): bool => $p !== '')));
        if ($paths === []) {
            return [];
        }

        $out = [];
        foreach (array_chunk($paths, 200) as $chunk) {
            foreach ($this->db->table('media')->whereIn('path', $chunk)->get() as $row) {
                $item = MediaItem::fromRow($row);
                $out[$item->path] = $item;
            }
        }

        return $out;
    }

    public function findById(int $id): ?MediaItem
    {
        $row = $this->db->table('media')->where('id', $id)->first();

        return $row !== null ? MediaItem::fromRow($row) : null;
    }

    public function updateAltText(int $id, string $altText): bool
    {
        $trimmed = trim($altText);
        $value = $trimmed !== '' ? mb_substr($trimmed, 0, 255) : null;

        $ok = $this->db->table('media')
            ->where('id', $id)
            ->update(['alt_text' => $value]) > 0;

        if ($ok) {
            Event::dispatch('media.after_update', ['id' => $id, 'alt_text' => $value]);
        }

        return $ok;
    }

    /**
     * Deletes a media record along with its primary file and all generated WebP/AVIF srcset variants.
     */
    public function delete(int $id): bool
    {
        $item = $this->findById($id);
        if ($item === null) {
            return false;
        }

        $uploadsReal = realpath($this->uploadsDir);

        if ($item->storageDriver !== StorageDriver::LOCAL->value && $this->s3->isConfigured()) {
            foreach ($item->allFilePaths() as $remoteOrPublicPath) {
                $key = $this->s3->objectKeyFromPublicPath($remoteOrPublicPath, $this->publicPrefix);
                if ($key !== '') {
                    try {
                        $this->s3->deleteObject($key);
                    } catch (\Throwable) {
                        // Best-effort remote cleanup so DB record can still be removed.
                    }
                }
            }
        }

        if ($uploadsReal !== false) {
            foreach ($item->allFilePaths() as $publicPath) {
                if (!str_starts_with($publicPath, $this->publicPrefix . '/')) {
                    continue;
                }
                $rel = substr($publicPath, strlen($this->publicPrefix) + 1);
                $abs = $uploadsReal . '/' . ltrim($rel, '/');
                $resolved = realpath($abs);
                if ($resolved !== false && str_starts_with($resolved, $uploadsReal . DIRECTORY_SEPARATOR) && is_file($resolved)) {
                    @unlink($resolved);
                }
            }
        }

        $this->db->table('posts')->where('featured_image_id', $id)->update(['featured_image_id' => null]);
        $this->db->table('media')->where('id', $id)->delete();

        Event::dispatch('media.after_delete', $item);

        return true;
    }

    /**
     * Transfers a local MediaItem (primary + all WebP/AVIF srcset variants) to active S3 / Cloudflare R2 storage.
     *
     * @param array<string, string>|null $urlReplacements Populated with old local path => new remote URL mappings
     */
    public function transferItemToRemote(MediaItem $item, ?array &$urlReplacements = null): MediaItem
    {
        if (!$this->s3->isRemoteActive) {
            return $item;
        }

        $uploadsReal = realpath($this->uploadsDir);
        if ($uploadsReal === false) {
            throw new RuntimeException('Yerel uploads dizini bulunamadı.');
        }

        $uploadedKeys = [];
        $localFilesToDelete = [];
        $map = [];

        try {
            foreach ($item->allFilePaths() as $localPublicPath) {
                if (!str_starts_with($localPublicPath, $this->publicPrefix . '/')) {
                    continue;
                }

                $rel = substr($localPublicPath, strlen($this->publicPrefix) + 1);
                $abs = $uploadsReal . '/' . ltrim($rel, '/');
                $resolved = realpath($abs);
                if ($resolved === false || !str_starts_with($resolved, $uploadsReal . DIRECTORY_SEPARATOR) || !is_file($resolved)) {
                    throw new RuntimeException(sprintf('Uzak depolamaya aktarılacak yerel dosya eksik: %s', $localPublicPath));
                }

                $objectKey = $this->s3->objectKeyFromPublicPath($localPublicPath, $this->publicPrefix);
                $mime = self::mimeForExtension($resolved, $item->mimeType);
                $remoteUrl = $this->s3->putFile($resolved, $objectKey, $mime);

                $uploadedKeys[] = $objectKey;
                $localFilesToDelete[] = $resolved;
                $map[$localPublicPath] = $remoteUrl;
            }
        } catch (\Throwable $e) {
            foreach ($uploadedKeys as $key) {
                try {
                    $this->s3->deleteObject($key);
                } catch (\Throwable) {
                    // Best-effort rollback of partial remote uploads.
                }
            }
            throw $e;
        }

        if (!isset($map[$item->path])) {
            throw new RuntimeException('Ana medya dosyası uzak depolamaya aktarılamadı.');
        }

        $newVariants = [];
        foreach ($item->variants as $format => $widthMap) {
            if (!is_array($widthMap)) {
                continue;
            }
            foreach ($widthMap as $width => $vPath) {
                if (is_string($vPath) && $vPath !== '') {
                    $newVariants[$format][$width] = $map[$vPath] ?? $vPath;
                }
            }
        }

        $variantsJson = $newVariants !== []
            ? (json_encode($newVariants, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null)
            : null;

        $this->db->table('media')
            ->where('id', $item->id)
            ->update([
                'path' => $map[$item->path],
                'variants' => $variantsJson,
                'storage_driver' => $this->s3->driver->value,
            ]);

        if ($this->s3->shouldDeleteLocal) {
            foreach (array_unique($localFilesToDelete) as $localAbs) {
                if (is_file($localAbs)) {
                    @unlink($localAbs);
                }
            }
        }

        if ($urlReplacements !== null) {
            foreach ($map as $oldPath => $newUrl) {
                $urlReplacements[$oldPath] = $newUrl;
            }
        }

        $updated = $this->findById($item->id);

        return $updated ?? $item;
    }

    /**
     * Migrates a batch of existing `local` media items to active S3 / Cloudflare R2 storage
     * and rewrites matching `/uploads/...` URLs inside `posts.content`.
     *
     * @return array{
     *     processed: int,
     *     succeeded: int,
     *     failed: int,
     *     posts_updated: int,
     *     remaining_local: int,
     *     errors: list<string>
     * }
     */
    public function offloadLocalBatch(int $limit = 20): array
    {
        if (!$this->s3->isRemoteActive) {
            throw new RuntimeException('Uzak depolamaya aktarım için önce Cloudflare R2 veya S3 sürücüsünü etkinleştirip yapılandırın.');
        }

        $rows = $this->db->table('media')
            ->where('storage_driver', StorageDriver::LOCAL->value)
            ->orderBy('id', 'ASC')
            ->limit(max(1, min(100, $limit)))
            ->get();

        $processed = 0;
        $succeeded = 0;
        $failed = 0;
        $errors = [];
        /** @var array<string, string> $urlReplacements */
        $urlReplacements = [];

        foreach ($rows as $row) {
            $processed++;
            $item = MediaItem::fromRow($row);
            try {
                $this->transferItemToRemote($item, $urlReplacements);
                $succeeded++;
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = sprintf('#%d (%s): %s', $item->id, $item->filename, $e->getMessage());
            }
        }

        $postsUpdated = 0;
        if ($urlReplacements !== []) {
            $posts = $this->db->table('posts')
                ->select('id', 'content')
                ->where('content', 'LIKE', '%' . $this->publicPrefix . '/%')
                ->get();

            foreach ($posts as $postRow) {
                $origContent = (string) ($postRow['content'] ?? '');
                $newContent = strtr($origContent, $urlReplacements);
                if ($newContent !== $origContent) {
                    $this->db->table('posts')
                        ->where('id', (int) $postRow['id'])
                        ->update(['content' => $newContent]);
                    $postsUpdated++;
                }
            }
        }

        return [
            'processed' => $processed,
            'succeeded' => $succeeded,
            'failed' => $failed,
            'posts_updated' => $postsUpdated,
            'remaining_local' => $this->pendingLocalOffloadCount(),
            'errors' => $errors,
        ];
    }

    /**
     * Convenience helper to render a Core Web Vitals <picture> tag directly from a media ID.
     */
    public function renderPictureById(
        int $mediaId,
        bool $isLcp = false,
        string $sizes = '(max-width: 768px) 100vw, 800px',
        string $class = '',
        ?string $altOverride = null,
    ): string {
        $item = $this->findById($mediaId);
        if ($item === null || !$item->isImage()) {
            return '';
        }

        return $item->renderPicture($isLcp, $sizes, $class, $altOverride);
    }

    /**
     * Returns diagnostic information about the active image engine and WebP/AVIF support.
     *
     * @return array{driver: string, webp: bool, avif: bool, breakpoints: list<int>}
     */
    public function capabilities(): array
    {
        return [
            'driver' => $this->driverName,
            'webp' => $this->supportsWebp,
            'avif' => $this->supportsAvif,
            'breakpoints' => self::BREAKPOINTS,
        ];
    }

    private function processImage(
        string $sourcePath,
        string $mime,
        string $targetDir,
        string $subDir,
        string $slug,
        ?string $altText,
    ): MediaItem {
        if ($this->driverName === 'imagick') {
            return $this->processWithImagick($sourcePath, $targetDir, $subDir, $slug, $altText);
        }

        if ($this->driverName === 'gd') {
            return $this->processWithGd($sourcePath, $mime, $targetDir, $subDir, $slug, $altText);
        }

        // Graceful fallback if neither GD nor Imagick is enabled on host
        $ext = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/avif' => 'avif',
            'image/gif' => 'gif',
            default => 'bin',
        };
        $destFilename = $slug . '.' . $ext;
        $destAbs = $targetDir . '/' . $destFilename;
        if (!copy($sourcePath, $destAbs)) {
            throw new RuntimeException('Görsel dosyası kaydedilemedi.');
        }

        $dims = @getimagesize($destAbs);

        return $this->persistRecord(
            filename: $destFilename,
            publicPath: $this->publicPrefix . '/' . $subDir . '/' . $destFilename,
            mimeType: $mime,
            fileSize: (int) filesize($destAbs),
            width: is_array($dims) ? (int) $dims[0] : null,
            height: is_array($dims) ? (int) $dims[1] : null,
            altText: $altText,
            variants: [],
        );
    }

    /**
     * GD needs ~5 bytes per pixel to open an image, and the resize holds a second copy. A small
     * file can be a huge image (12 MB JPEG ≈ 100 MP ≈ 500 MB in memory), which would kill PHP on a
     * 128–256 MB host halfway through and leave partial files behind. Refuse it up front instead.
     */
    private function assertDecodableSize(string $sourcePath): void
    {
        $dims = @getimagesize($sourcePath);
        if (!is_array($dims) || (int) $dims[0] <= 0 || (int) $dims[1] <= 0) {
            return; // GD will report a broken file itself
        }

        $pixels = (int) $dims[0] * (int) $dims[1];
        $needed = (int) ($pixels * 5 * 1.6) + 8 * 1024 * 1024;
        $limit = self::memoryLimitBytes();
        $available = $limit > 0 ? $limit - memory_get_usage(true) : PHP_INT_MAX;

        if ($pixels > self::MAX_PIXELS || $needed > $available) {
            throw new InvalidArgumentException(sprintf(
                'Görsel çok büyük (%d×%d piksel). En fazla %d megapiksel yükleyin ya da görseli küçültüp tekrar deneyin.',
                (int) $dims[0],
                (int) $dims[1],
                (int) min(self::MAX_PIXELS / 1_000_000, max(1, intdiv(max(0, $available - 8 * 1024 * 1024), 8) / 1_000_000)),
            ));
        }
    }

    /** memory_limit in bytes; -1 (unlimited) becomes 0. */
    private static function memoryLimitBytes(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $num = (int) $raw;

        return match (strtolower(substr($raw, -1))) {
            'g' => $num * 1024 ** 3,
            'm' => $num * 1024 ** 2,
            'k' => $num * 1024,
            default => $num,
        };
    }

    private function processWithGd(
        string $sourcePath,
        string $mime,
        string $targetDir,
        string $subDir,
        string $slug,
        ?string $altText,
    ): MediaItem {
        $this->assertDecodableSize($sourcePath);

        $src = $this->gdLoadImage($sourcePath, $mime);
        if (!$src instanceof GdImage) {
            throw new InvalidArgumentException('Görsel dosyası bozuk veya GD tarafından açılamadı.');
        }

        $src = $this->gdNormalizeOrientation($src, $sourcePath, $mime);

        if (!imageistruecolor($src)) {
            imagepalettetotruecolor($src);
        }
        imagealphablending($src, false);
        imagesavealpha($src, true);

        $origWidth = imagesx($src);
        $origHeight = imagesy($src);

        // Cap master dimension to 1920px wide for shared hosting disk/bandwidth efficiency
        $master = $origWidth > 1920 ? $this->gdResize($src, 1920) : $src;
        $masterWidth = imagesx($master);
        $masterHeight = imagesy($master);

        $variants = [];

        // Primary optimized format: WebP if available, otherwise fallback to JPEG/PNG
        if ($this->supportsWebp) {
            $primaryFilename = $slug . '.webp';
            $primaryAbs = $targetDir . '/' . $primaryFilename;
            $primaryMime = 'image/webp';
            if (!imagewebp($master, $primaryAbs, self::WEBP_QUALITY)) {
                throw new RuntimeException('WebP dönüşümü başarısız oldu.');
            }
            $primaryPublic = $this->publicPrefix . '/' . $subDir . '/' . $primaryFilename;
            $variants['webp'][$masterWidth] = $primaryPublic;
        } else {
            $isPng = $mime === 'image/png';
            $primaryFilename = $slug . ($isPng ? '.png' : '.jpg');
            $primaryAbs = $targetDir . '/' . $primaryFilename;
            $primaryMime = $isPng ? 'image/png' : 'image/jpeg';
            $saved = $isPng ? imagepng($master, $primaryAbs, 7) : imagejpeg($master, $primaryAbs, 84);
            if (!$saved) {
                throw new RuntimeException('Görsel kaydedilemedi.');
            }
            $primaryPublic = $this->publicPrefix . '/' . $subDir . '/' . $primaryFilename;
        }

        // Master AVIF variant if server supports AVIF
        if ($this->supportsAvif && function_exists('imageavif')) {
            $avifFilename = $slug . '.avif';
            $avifAbs = $targetDir . '/' . $avifFilename;
            if (@imageavif($master, $avifAbs, self::AVIF_QUALITY)) {
                $variants['avif'][$masterWidth] = $this->publicPrefix . '/' . $subDir . '/' . $avifFilename;
            }
        }

        // Responsive srcset widths (mobile 480w, tablet 800w, desktop 1280w — never upscale!)
        foreach (self::BREAKPOINTS as $targetWidth) {
            if ($targetWidth >= $masterWidth) {
                continue;
            }

            $resized = $this->gdResize($master, $targetWidth);

            if ($this->supportsWebp) {
                $wFile = sprintf('%s-%dw.webp', $slug, $targetWidth);
                $wAbs = $targetDir . '/' . $wFile;
                if (@imagewebp($resized, $wAbs, self::WEBP_QUALITY)) {
                    $variants['webp'][$targetWidth] = $this->publicPrefix . '/' . $subDir . '/' . $wFile;
                }
            }

            if ($this->supportsAvif && function_exists('imageavif')) {
                $aFile = sprintf('%s-%dw.avif', $slug, $targetWidth);
                $aAbs = $targetDir . '/' . $aFile;
                if (@imageavif($resized, $aAbs, self::AVIF_QUALITY)) {
                    $variants['avif'][$targetWidth] = $this->publicPrefix . '/' . $subDir . '/' . $aFile;
                }
            }

            imagedestroy($resized);
        }

        if ($master !== $src) {
            imagedestroy($master);
        }
        imagedestroy($src);

        return $this->persistRecord(
            filename: $primaryFilename,
            publicPath: $primaryPublic,
            mimeType: $primaryMime,
            fileSize: (int) filesize($primaryAbs),
            width: $masterWidth,
            height: $masterHeight,
            altText: $altText,
            variants: $variants,
        );
    }

    private function processWithImagick(
        string $sourcePath,
        string $targetDir,
        string $subDir,
        string $slug,
        ?string $altText,
    ): MediaItem {
        $this->assertDecodableSize($sourcePath);

        if (defined('Imagick::RESOURCETYPE_MEMORY')) {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 128 * 1024 * 1024);
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_MAP, 256 * 1024 * 1024);
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_AREA, self::MAX_PIXELS);
        }
        if (defined('Imagick::RESOURCETYPE_TIME')) {
            Imagick::setResourceLimit(Imagick::RESOURCETYPE_TIME, 15);
        }

        $im = new Imagick($sourcePath . '[0]');
        $im->autoOrient();
        $im->stripImage();

        $origWidth = $im->getImageWidth();
        if ($origWidth > 1920) {
            $im->resizeImage(1920, 0, Imagick::FILTER_LANCZOS, 1);
        }

        $masterWidth = $im->getImageWidth();
        $masterHeight = $im->getImageHeight();
        $variants = [];

        if ($this->supportsWebp) {
            $primaryFilename = $slug . '.webp';
            $primaryAbs = $targetDir . '/' . $primaryFilename;
            $primaryMime = 'image/webp';
            $primaryPublic = $this->publicPrefix . '/' . $subDir . '/' . $primaryFilename;

            $webpMaster = clone $im;
            $webpMaster->setImageFormat('webp');
            $webpMaster->setImageCompressionQuality(self::WEBP_QUALITY);
            $webpMaster->writeImage($primaryAbs);
            $webpMaster->destroy();
            $variants['webp'][$masterWidth] = $primaryPublic;
        } else {
            $primaryFilename = $slug . '.jpg';
            $primaryAbs = $targetDir . '/' . $primaryFilename;
            $primaryMime = 'image/jpeg';
            $primaryPublic = $this->publicPrefix . '/' . $subDir . '/' . $primaryFilename;

            $jpgMaster = clone $im;
            $jpgMaster->setImageFormat('jpeg');
            $jpgMaster->setImageCompressionQuality(84);
            $jpgMaster->writeImage($primaryAbs);
            $jpgMaster->destroy();
        }

        if ($this->supportsAvif) {
            $avifFilename = $slug . '.avif';
            $avifAbs = $targetDir . '/' . $avifFilename;
            $avifMaster = clone $im;
            $avifMaster->setImageFormat('avif');
            $avifMaster->setImageCompressionQuality(self::AVIF_QUALITY);
            if ($avifMaster->writeImage($avifAbs)) {
                $variants['avif'][$masterWidth] = $this->publicPrefix . '/' . $subDir . '/' . $avifFilename;
            }
            $avifMaster->destroy();
        }

        foreach (self::BREAKPOINTS as $targetWidth) {
            if ($targetWidth >= $masterWidth) {
                continue;
            }

            $resized = clone $im;
            $resized->resizeImage($targetWidth, 0, Imagick::FILTER_LANCZOS, 1);

            if ($this->supportsWebp) {
                $wFile = sprintf('%s-%dw.webp', $slug, $targetWidth);
                $wAbs = $targetDir . '/' . $wFile;
                $clone = clone $resized;
                $clone->setImageFormat('webp');
                $clone->setImageCompressionQuality(self::WEBP_QUALITY);
                if ($clone->writeImage($wAbs)) {
                    $variants['webp'][$targetWidth] = $this->publicPrefix . '/' . $subDir . '/' . $wFile;
                }
                $clone->destroy();
            }

            if ($this->supportsAvif) {
                $aFile = sprintf('%s-%dw.avif', $slug, $targetWidth);
                $aAbs = $targetDir . '/' . $aFile;
                $clone = clone $resized;
                $clone->setImageFormat('avif');
                $clone->setImageCompressionQuality(self::AVIF_QUALITY);
                if ($clone->writeImage($aAbs)) {
                    $variants['avif'][$targetWidth] = $this->publicPrefix . '/' . $subDir . '/' . $aFile;
                }
                $clone->destroy();
            }

            $resized->destroy();
        }

        $im->destroy();

        return $this->persistRecord(
            filename: $primaryFilename,
            publicPath: $primaryPublic,
            mimeType: $primaryMime,
            fileSize: (int) filesize($primaryAbs),
            width: $masterWidth,
            height: $masterHeight,
            altText: $altText,
            variants: $variants,
        );
    }

    private function gdLoadImage(string $path, string $mime): GdImage|false
    {
        return match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            'image/avif' => function_exists('imagecreatefromavif') ? @imagecreatefromavif($path) : false,
            'image/gif' => @imagecreatefromgif($path),
            default => false,
        };
    }

    private function gdNormalizeOrientation(GdImage $img, string $path, string $mime): GdImage
    {
        if ($mime !== 'image/jpeg' || !function_exists('exif_read_data')) {
            return $img;
        }

        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $img;
        }

        $rotated = @imagerotate($img, $angle, 0);
        if ($rotated instanceof GdImage) {
            imagedestroy($img);
            return $rotated;
        }

        return $img;
    }

    private function gdResize(GdImage $source, int $targetWidth): GdImage
    {
        $srcW = imagesx($source);
        $srcH = imagesy($source);
        $targetHeight = max(1, (int) round(($srcH * $targetWidth) / max(1, $srcW)));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        if (!$canvas instanceof GdImage) {
            throw new RuntimeException('GD yeniden boyutlandırma tuvali oluşturulamadı.');
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if (is_int($transparent)) {
            imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);
        }

        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $srcW, $srcH);

        return $canvas;
    }

    /**
     * @param array<string, array<int|string, string>> $variants
     */
    private function persistRecord(
        string $filename,
        string $publicPath,
        string $mimeType,
        int $fileSize,
        ?int $width,
        ?int $height,
        ?string $altText,
        array $variants,
    ): MediaItem {
        $variantsJson = $variants !== []
            ? (json_encode($variants, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null)
            : null;

        $id = $this->db->insert('media', [
            'filename' => $filename,
            'path' => $publicPath,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'width' => $width,
            'height' => $height,
            'alt_text' => $altText,
            'storage_driver' => 'local',
            'variants' => $variantsJson,
        ]);

        $item = $this->findById($id);
        if ($item === null) {
            throw new RuntimeException('Medya kaydı veritabanından okunamadı.');
        }

        if ($this->s3->isRemoteActive) {
            try {
                $item = $this->transferItemToRemote($item);
            } catch (\Throwable $e) {
                // Clean up the newly created DB row & local files if remote transfer fails on upload
                $this->delete($item->id);
                throw $e;
            }
        }

        Event::dispatch('media.after_upload', $item);

        return $item;
    }

    private static function mimeForExtension(string $path, string $fallback): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'pdf' => 'application/pdf',
            default => $fallback,
        };
    }

    private function detectRealMimeType(string $path): string
    {
        if (class_exists(finfo::class)) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->file($path);
            if (is_string($detected) && $detected !== '') {
                return strtolower(trim($detected));
            }
        }

        $info = @getimagesize($path);
        if (is_array($info) && is_string($info['mime'] ?? null)) {
            return strtolower(trim($info['mime']));
        }

        return 'application/octet-stream';
    }

    private function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Dosya sunucu yükleme boyut sınırını aşıyor.',
            UPLOAD_ERR_PARTIAL => 'Dosya yalnızca kısmen yüklenebildi.',
            UPLOAD_ERR_NO_FILE => 'Yüklenecek bir dosya seçilmedi.',
            UPLOAD_ERR_NO_TMP_DIR => 'Sunucuda geçici yükleme dizini eksik.',
            UPLOAD_ERR_CANT_WRITE => 'Dosya diske yazılamadı.',
            UPLOAD_ERR_EXTENSION => 'Dosya yükleme bir PHP eklentisi tarafından durduruldu.',
            default => 'Bilinmeyen dosya yükleme hatası.',
        };
    }
}
