<?php

declare(strict_types=1);

namespace Core\Updater;

/**
 * Immutable value object representing a parsed GitHub Release metadata snapshot.
 */
final readonly class ReleaseInfo
{
    public function __construct(
        public string $tagName,
        public string $version,
        public string $name,
        public string $body,
        public string $publishedAt,
        public string $htmlUrl,
        public string $downloadUrl,
        public ?string $sha256,
        public bool $prerelease,
        public string $checkedAt,
    ) {}

    /**
     * Normalizes version strings (e.g. "v2.1.0" -> "2.1.0") for PHP version_compare().
     */
    public static function normalizeVersion(string $raw): string
    {
        $trimmed = trim($raw);
        if (str_starts_with(strtolower($trimmed), 'v')) {
            $trimmed = substr($trimmed, 1);
        }

        return $trimmed !== '' ? $trimmed : '0.0.0';
    }

    /**
     * Returns true when this release is strictly newer than the given engine version.
     */
    public function isNewerThan(string $currentVersion): bool
    {
        return version_compare(
            self::normalizeVersion($this->version),
            self::normalizeVersion($currentVersion),
            '>',
        );
    }

    /**
     * @return array{
     *     tag_name: string,
     *     version: string,
     *     name: string,
     *     body: string,
     *     published_at: string,
     *     html_url: string,
     *     download_url: string,
     *     sha256: ?string,
     *     prerelease: bool,
     *     checked_at: string
     * }
     */
    public function toArray(): array
    {
        return [
            'tag_name' => $this->tagName,
            'version' => $this->version,
            'name' => $this->name,
            'body' => $this->body,
            'published_at' => $this->publishedAt,
            'html_url' => $this->htmlUrl,
            'download_url' => $this->downloadUrl,
            'sha256' => $this->sha256,
            'prerelease' => $this->prerelease,
            'checked_at' => $this->checkedAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $tag = trim((string) ($data['tag_name'] ?? ''));
        $downloadUrl = trim((string) ($data['download_url'] ?? ''));
        if ($tag === '' || $downloadUrl === '') {
            return null;
        }

        $version = trim((string) ($data['version'] ?? ''));
        if ($version === '') {
            $version = self::normalizeVersion($tag);
        }

        $sha = isset($data['sha256']) && is_string($data['sha256']) && preg_match('/^[a-f0-9]{64}$/i', trim($data['sha256'])) === 1
            ? strtolower(trim($data['sha256']))
            : null;

        return new self(
            tagName: $tag,
            version: $version,
            name: trim((string) ($data['name'] ?? $tag)),
            body: (string) ($data['body'] ?? ''),
            publishedAt: (string) ($data['published_at'] ?? ''),
            htmlUrl: (string) ($data['html_url'] ?? ''),
            downloadUrl: $downloadUrl,
            sha256: $sha,
            prerelease: !empty($data['prerelease']),
            checkedAt: (string) ($data['checked_at'] ?? gmdate('c')),
        );
    }
}
