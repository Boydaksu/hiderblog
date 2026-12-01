<?php

declare(strict_types=1);

namespace Core\Media;

use Core\Response;
use JsonException;

/**
 * Immutable Media Library entity with responsive srcset & Core Web Vitals <picture> renderer.
 */
final readonly class MediaItem
{
    /**
     * @param array<string, array<int|string, string>> $variants Format-keyed width maps (e.g. ['webp' => [480 => '/uploads/...']])
     */
    public function __construct(
        public int $id,
        public string $filename,
        public string $path,
        public string $mimeType,
        public int $fileSize,
        public ?int $width,
        public ?int $height,
        public ?string $altText,
        public string $storageDriver,
        public array $variants = [],
        public ?string $createdAt = null,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $variants = [];
        $rawVariants = $row['variants'] ?? null;
        if (is_string($rawVariants) && $rawVariants !== '') {
            try {
                $decoded = json_decode($rawVariants, true, 16, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    /** @var array<string, array<int|string, string>> $decoded */
                    $variants = $decoded;
                }
            } catch (JsonException) {
                $variants = [];
            }
        } elseif (is_array($rawVariants)) {
            /** @var array<string, array<int|string, string>> $rawVariants */
            $variants = $rawVariants;
        }

        return new self(
            id: (int) ($row['id'] ?? 0),
            filename: (string) ($row['filename'] ?? ''),
            path: (string) ($row['path'] ?? ''),
            mimeType: (string) ($row['mime_type'] ?? 'application/octet-stream'),
            fileSize: (int) ($row['file_size'] ?? 0),
            width: isset($row['width']) && is_numeric($row['width']) ? (int) $row['width'] : null,
            height: isset($row['height']) && is_numeric($row['height']) ? (int) $row['height'] : null,
            altText: is_string($row['alt_text'] ?? null) ? $row['alt_text'] : null,
            storageDriver: (string) ($row['storage_driver'] ?? 'local'),
            variants: $variants,
            createdAt: is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
        );
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mimeType, 'image/');
    }

    /**
     * Builds an HTML srcset attribute string for the given format ("webp" or "avif").
     */
    public function srcset(string $format = 'webp'): string
    {
        $entries = $this->variants[$format] ?? [];
        if (!is_array($entries) || $entries === []) {
            return '';
        }

        ksort($entries, SORT_NUMERIC);
        $parts = [];
        foreach ($entries as $w => $url) {
            $widthInt = (int) $w;
            if ($widthInt > 0 && is_string($url) && $url !== '') {
                $parts[] = $url . ' ' . $widthInt . 'w';
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Returns all relative public file paths belonging to this media item (primary + all variants).
     *
     * @return list<string>
     */
    public function allFilePaths(): array
    {
        $paths = [$this->path];
        foreach ($this->variants as $formatMap) {
            if (!is_array($formatMap)) {
                continue;
            }
            foreach ($formatMap as $variantPath) {
                if (is_string($variantPath) && $variantPath !== '') {
                    $paths[] = $variantPath;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Renders a Core Web Vitals-optimized <picture> element with AVIF/WebP srcset,
     * explicit width/height (zero CLS), and fetchpriority="high" for LCP hero images.
     */
    public function renderPicture(
        bool $isLcp = false,
        string $sizes = '(max-width: 768px) 100vw, 800px',
        string $class = '',
        ?string $altOverride = null,
    ): string {
        $e = static fn(string $v): string => Response::escape($v);
        $alt = $altOverride ?? ($this->altText ?? '');
        $safeSizes = $e($sizes);

        $sources = '';
        $avifSrcset = $this->srcset('avif');
        if ($avifSrcset !== '') {
            $sources .= sprintf('<source type="image/avif" srcset="%s" sizes="%s">', $e($avifSrcset), $safeSizes);
        }

        $webpSrcset = $this->srcset('webp');
        if ($webpSrcset !== '') {
            $sources .= sprintf('<source type="image/webp" srcset="%s" sizes="%s">', $e($webpSrcset), $safeSizes);
        }

        $attrs = [
            'src="' . $e($this->path) . '"',
            'alt="' . $e($alt) . '"',
        ];

        if ($this->width !== null && $this->width > 0) {
            $attrs[] = 'width="' . $this->width . '"';
        }
        if ($this->height !== null && $this->height > 0) {
            $attrs[] = 'height="' . $this->height . '"';
        }
        if ($class !== '') {
            $attrs[] = 'class="' . $e($class) . '"';
        }

        if ($isLcp) {
            $attrs[] = 'fetchpriority="high"';
            $attrs[] = 'decoding="async"';
        } else {
            $attrs[] = 'loading="lazy"';
            $attrs[] = 'decoding="async"';
        }

        $img = '<img ' . implode(' ', $attrs) . '>';

        return $sources !== '' ? '<picture>' . $sources . $img . '</picture>' : $img;
    }

    public function humanSize(): string
    {
        if ($this->fileSize < 1024) {
            return $this->fileSize . ' B';
        }
        if ($this->fileSize < 1024 * 1024) {
            return number_format($this->fileSize / 1024, 1) . ' KB';
        }

        return number_format($this->fileSize / (1024 * 1024), 2) . ' MB';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'filename' => $this->filename,
            'path' => $this->path,
            'mime_type' => $this->mimeType,
            'file_size' => $this->fileSize,
            'human_size' => $this->humanSize(),
            'width' => $this->width,
            'height' => $this->height,
            'alt_text' => $this->altText,
            'storage_driver' => $this->storageDriver,
            'variants' => $this->variants,
            'srcset_webp' => $this->srcset('webp'),
            'srcset_avif' => $this->srcset('avif'),
            'created_at' => $this->createdAt,
        ];
    }
}
