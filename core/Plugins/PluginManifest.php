<?php

declare(strict_types=1);

namespace Core\Plugins;

use Core\Support\FilesystemProbe;
use JsonException;

/**
 * Immutable parsed plugin.json manifest for trusted in-process PHP plugins under plugins/{slug}/.
 *
 * NOTE: Plugins execute in the same PHP process as trusted code (NOT an OS/PHP sandbox).
 */
final readonly class PluginManifest
{
    /**
     * @param list<string> $hooks
     * @param list<string> $capabilities
     */
    public function __construct(
        public string $slug,
        public string $name,
        public string $version,
        public string $description,
        public string $author,
        public string $minPhp,
        public string $entryFile,
        public array $hooks,
        public string $directory,
        public bool $hasMigrations,
        public array $capabilities = [],
        public ?string $sha256 = null,
    ) {}

    public static function fromDirectory(string $slug, string $directory): ?self
    {
        if (preg_match('/^[a-z0-9][a-z0-9\-_]{0,63}$/', $slug) !== 1) {
            return null;
        }

        $cleanDir = rtrim(str_replace('\\', '/', $directory), '/');
        $manifestPath = $cleanDir . '/plugin.json';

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

        $entry = trim((string) ($data['entry'] ?? 'bootstrap.php'));
        if ($entry === '' || str_contains($entry, '..') || str_contains($entry, '/') || str_contains($entry, '\\')) {
            $entry = 'bootstrap.php';
        }

        /** @var list<string> $hooks */
        $hooks = is_array($data['hooks'] ?? null)
            ? array_values(array_filter($data['hooks'], static fn(mixed $h): bool => is_string($h) && trim($h) !== ''))
            : [];

        /** @var list<string> $capabilities */
        $capabilities = [];
        if (is_array($data['capabilities'] ?? null)) {
            foreach ($data['capabilities'] as $cap) {
                if (is_string($cap) && preg_match('/^[a-z0-9._-]{2,64}$/i', trim($cap)) === 1) {
                    $capabilities[] = strtolower(trim($cap));
                }
            }
            $capabilities = array_values(array_unique($capabilities));
        }

        $rawSha = is_string($data['sha256'] ?? null) ? strtolower(trim($data['sha256'])) : '';
        $sha256 = preg_match('/^[a-f0-9]{64}$/', $rawSha) === 1 ? $rawSha : null;

        return new self(
            slug: $slug,
            name: trim((string) ($data['name'] ?? $slug)),
            version: trim((string) ($data['version'] ?? '1.0.0')),
            description: trim((string) ($data['description'] ?? '')),
            author: trim((string) ($data['author'] ?? 'Bilinmiyor')),
            minPhp: trim((string) ($data['min_php'] ?? '8.4')),
            entryFile: $entry,
            hooks: $hooks,
            directory: $cleanDir,
            hasMigrations: is_file($cleanDir . '/migrations.sql'),
            capabilities: $capabilities,
            sha256: $sha256,
        );
    }

    public function entryPath(): string
    {
        return $this->directory . '/' . $this->entryFile;
    }

    public function migrationsPath(): string
    {
        return $this->directory . '/migrations.sql';
    }

    public function isPhpCompatible(): bool
    {
        return version_compare(PHP_VERSION, $this->minPhp, '>=');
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
            'min_php' => $this->minPhp,
            'php_compatible' => $this->isPhpCompatible(),
            'hooks' => $this->hooks,
            'capabilities' => $this->capabilities,
            'sha256' => $this->sha256,
            'trust_model' => 'trusted_php_in_process',
            'has_migrations' => $this->hasMigrations,
        ];
    }
}
