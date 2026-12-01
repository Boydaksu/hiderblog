<?php

declare(strict_types=1);

namespace Modules\Affiliate;

/**
 * Immutable domain representation of a single row in `affiliate_links`.
 */
final class AffiliateLink
{
    public private(set) int $id;

    public private(set) string $slug;

    public private(set) string $targetUrl;

    public private(set) int $clicks;

    public private(set) string $createdAt;

    public private(set) string $prefix;

    public string $cloakedPath {
        get => '/' . $this->prefix . '/' . $this->slug;
    }

    public string $targetHost {
        get => strtolower((string) (parse_url($this->targetUrl, PHP_URL_HOST) ?: ''));
    }

    public function __construct(
        int $id,
        string $slug,
        string $targetUrl,
        int $clicks = 0,
        string $createdAt = '',
        string $prefix = 'go',
    ) {
        $this->id = $id;
        $this->slug = $slug;
        $this->targetUrl = $targetUrl;
        $this->clicks = max(0, $clicks);
        $this->createdAt = $createdAt;
        $this->prefix = trim($prefix, '/') ?: 'go';
    }

    /**
     * Hydrates an AffiliateLink from a PDO associative row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row, string $prefix = 'go'): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            slug: (string) ($row['slug'] ?? ''),
            targetUrl: (string) ($row['target_url'] ?? ''),
            clicks: (int) ($row['clicks'] ?? 0),
            createdAt: (string) ($row['created_at'] ?? ''),
            prefix: $prefix,
        );
    }

    public function fullCloakedUrl(string $siteUrl): string
    {
        $base = rtrim(trim($siteUrl), '/');

        return $base !== '' ? $base . $this->cloakedPath : $this->cloakedPath;
    }

    /**
     * @return array{
     *     id: int,
     *     slug: string,
     *     cloaked_path: string,
     *     cloaked_url: string,
     *     target_url: string,
     *     target_host: string,
     *     clicks: int,
     *     created_at: string
     * }
     */
    public function toArray(string $siteUrl = ''): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'cloaked_path' => $this->cloakedPath,
            'cloaked_url' => $this->fullCloakedUrl($siteUrl),
            'target_url' => $this->targetUrl,
            'target_host' => $this->targetHost,
            'clicks' => $this->clicks,
            'created_at' => $this->createdAt,
        ];
    }
}
