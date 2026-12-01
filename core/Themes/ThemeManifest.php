<?php

declare(strict_types=1);

namespace Core\Themes;

use Core\Support\FilesystemProbe;
use JsonException;

/**
 * Immutable parsed theme.json manifest supporting standalone and Child-Theme inheritance.
 */
final readonly class ThemeManifest
{
    /**
     * @param list<string> $supports
     */
    public function __construct(
        public string $slug,
        public string $name,
        public string $version,
        public string $description,
        public string $author,
        public ?string $parent,
        public string $directory,
        public array $supports = [],
    ) {}

    public static function fromDirectory(string $slug, string $directory): ?self
    {
        if (preg_match('/^[a-z0-9][a-z0-9\-_]{0,63}$/', $slug) !== 1) {
            return null;
        }

        $cleanDir = rtrim(str_replace('\\', '/', $directory), '/');
        $manifestPath = $cleanDir . '/theme.json';

        if (!FilesystemProbe::isReadableFile($manifestPath)) {
            return null;
        }

        $raw = @file_get_contents($manifestPath);
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data)) {
            return null;
        }

        $rawParent = trim((string) ($data['parent'] ?? ''));
        $parent = ($rawParent !== '' && $rawParent !== $slug && preg_match('/^[a-z0-9][a-z0-9\-_]{0,63}$/', $rawParent) === 1)
            ? $rawParent
            : null;

        /** @var list<string> $supports */
        $supports = is_array($data['supports'] ?? null)
            ? array_values(array_filter($data['supports'], static fn(mixed $s): bool => is_string($s) && trim($s) !== ''))
            : [];

        return new self(
            slug: $slug,
            name: trim((string) ($data['name'] ?? $slug)),
            version: trim((string) ($data['version'] ?? '1.0.0')),
            description: trim((string) ($data['description'] ?? '')),
            author: trim((string) ($data['author'] ?? 'HiderBlog')),
            parent: $parent,
            directory: $cleanDir,
            supports: $supports,
        );
    }

    public function isChild(): bool
    {
        return $this->parent !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'version' => $this->version,
            'description' => $this->description,
            'author' => $this->author,
            'parent' => $this->parent,
            'is_child' => $this->isChild(),
            'supports' => $this->supports,
        ];
    }
}
