<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\HttpStatus;
use Core\Support\AssetVersion;
use Core\Support\FilesystemProbe;
use Core\Themes\ThemeManifest;
use RuntimeException;
use Throwable;

/**
 * Pure PHP Theme & Child-Theme Rendering Engine.
 *
 * Resolution order:
 *  1. Active theme (e.g. themes/default-child/...)
 *  2. Declared parent theme in theme.json (e.g. themes/default/...)
 *  3. Core default theme fallback (themes/default/...)
 */
final class ThemeManager
{
    private const array ALLOWED_ASSET_MIMES = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'application/javascript; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
    ];

    public private(set) string $themesDir;

    private ?string $cachedActiveSlug = null;

    public string $activeThemeSlug {
        get {
            if ($this->cachedActiveSlug !== null) {
                return $this->cachedActiveSlug;
            }

            try {
                $val = $this->db->table('settings')
                    ->where('setting_key', 'active_theme')
                    ->value('setting_value');
                if (is_string($val) && trim($val) !== '') {
                    $this->cachedActiveSlug = trim($val);
                    return $this->cachedActiveSlug;
                }
            } catch (Throwable) {
                // Fall back to default theme if DB isn't initialized yet.
            }

            $this->cachedActiveSlug = 'default';

            return $this->cachedActiveSlug;
        }
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {
        $this->themesDir = rtrim(
            str_replace('\\', '/', $config->string('paths.themes', $config->basePath . '/themes')),
            '/',
        );
    }

    /**
     * Discovers all valid themes under themes/*.
     *
     * @return array<string, ThemeManifest>
     */
    public function discover(): array
    {
        if (!is_dir($this->themesDir)) {
            return [];
        }

        $themes = [];
        foreach (@scandir($this->themesDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $dir = $this->themesDir . '/' . $entry;
            if (!is_dir($dir)) {
                continue;
            }
            $manifest = ThemeManifest::fromDirectory($entry, $dir);
            if ($manifest !== null) {
                $themes[$manifest->slug] = $manifest;
            }
        }

        ksort($themes);

        return $themes;
    }

    /**
     * Activates a theme (verifying parent theme exists for Child-Themes) and clears caches.
     *
     * @return array{ok: bool, error?: string}
     */
    public function activate(string $slug): array
    {
        $themes = $this->discover();
        if (!isset($themes[$slug])) {
            return ['ok' => false, 'error' => 'Tema bulunamadı veya theme.json geçersiz.'];
        }

        $theme = $themes[$slug];
        if ($theme->parent !== null && !isset($themes[$theme->parent])) {
            return [
                'ok' => false,
                'error' => sprintf('Bu alt temanın ebeveyn teması ("%s") kurulu değil.', $theme->parent),
            ];
        }

        $this->db->table('settings')->upsert(
            ['setting_key' => 'active_theme', 'setting_value' => $slug, 'autoload' => 1],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );

        $this->cachedActiveSlug = $slug;
        Event::dispatch('theme.activated', $theme);

        return ['ok' => true];
    }

    /** Site colour modes: light/dark force one palette, auto follows the visitor's OS setting. */
    public const array COLOR_MODES = ['light', 'dark', 'auto'];

    private ?string $cachedColorMode = null;

    /**
     * The colour mode chosen in the admin panel (`theme_color_mode`); light when unset.
     */
    public function colorMode(): string
    {
        if ($this->cachedColorMode !== null) {
            return $this->cachedColorMode;
        }

        $mode = 'light';
        try {
            $val = $this->db->table('settings')
                ->where('setting_key', 'theme_color_mode')
                ->value('setting_value');
            if (is_string($val) && in_array($val, self::COLOR_MODES, true)) {
                $mode = $val;
            }
        } catch (Throwable) {
            // Settings table not ready yet: keep the default.
        }

        return $this->cachedColorMode = $mode;
    }

    public function setColorMode(string $mode): bool
    {
        if (!in_array($mode, self::COLOR_MODES, true)) {
            return false;
        }

        $this->db->table('settings')->upsert(
            ['setting_key' => 'theme_color_mode', 'setting_value' => $mode, 'autoload' => 1],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
        $this->cachedColorMode = $mode;

        return true;
    }

    /**
     * Returns the ordered theme directory chain: [activeThemeDir, parentThemeDir?, defaultThemeDir].
     *
     * @return list<string>
     */
    public function resolutionChain(): array
    {
        $themes = $this->discover();
        $activeSlug = $this->activeThemeSlug;
        $dirs = [];

        if (isset($themes[$activeSlug])) {
            $active = $themes[$activeSlug];
            $dirs[] = $active->directory;
            if ($active->parent !== null && isset($themes[$active->parent])) {
                $dirs[] = $themes[$active->parent]->directory;
            }
        }

        if (isset($themes['default']) && !in_array($themes['default']->directory, $dirs, true)) {
            $dirs[] = $themes['default']->directory;
        }

        return $dirs;
    }

    /**
     * Resolves a relative template/partial/asset file across the Child -> Parent -> Default chain.
     */
    public function resolveFile(string $relativePath): ?string
    {
        $clean = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            return null;
        }

        foreach ($this->resolutionChain() as $dir) {
            $candidate = $dir . '/' . $clean;
            if (FilesystemProbe::isReadableFile($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Renders a template (wrapped in layouts/base.php by default) with Child-Theme cascade support.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = 'layouts/base.php'): string
    {
        $templatePath = $this->resolveFile($template);
        if ($templatePath === null) {
            throw new RuntimeException(sprintf('Theme template "%s" could not be resolved.', $template));
        }

        $data['colorMode'] ??= $this->colorMode();
        $body = $this->renderFile($templatePath, $data);

        if ($layout !== null && $layout !== '') {
            $layoutPath = $this->resolveFile($layout);
            if ($layoutPath === null) {
                throw new RuntimeException(sprintf('Theme layout "%s" could not be resolved.', $layout));
            }
            $data['content'] = $body;
            $html = $this->renderFile($layoutPath, $data);
        } else {
            $html = $body;
        }

        $filtered = Event::apply('theme.render', $html, $template, $data);

        return is_string($filtered) ? $filtered : $html;
    }

    /**
     * Renders a partial template (e.g. "partials/header.php") with Child-Theme override support.
     *
     * @param array<string, mixed> $data
     */
    public function partial(string $relativePath, array $data = []): string
    {
        $path = $this->resolveFile($relativePath);
        if ($path === null) {
            return '';
        }

        return $this->renderFile($path, $data);
    }

    /**
     * Builds the public URL for a theme asset (served through Child -> Parent cascade).
     */
    public function assetUrl(string $relativeAsset): string
    {
        $clean = ltrim(str_replace('\\', '/', trim($relativeAsset)), '/');
        $file = $this->resolveFile('assets/' . $clean);

        // Served with "immutable" caching, so the URL must change when the file does.
        return $file !== null
            ? AssetVersion::url($file, '/theme-assets/' . $clean)
            : '/theme-assets/' . $clean;
    }

    /**
     * Serves a static asset from the active or parent theme's assets/ directory with immutable cache headers.
     */
    public function serveAsset(string $relativeAsset): ?Response
    {
        $clean = ltrim(str_replace('\\', '/', trim($relativeAsset)), '/');
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            return null;
        }

        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED_ASSET_MIMES[$ext])) {
            return null;
        }

        $file = $this->resolveFile('assets/' . $clean);
        if ($file === null) {
            return null;
        }

        $content = @file_get_contents($file);
        if (!is_string($content)) {
            return null;
        }

        $etag = substr(hash('sha256', $content), 0, 20);

        return (new Response($content, HttpStatus::OK, [
            'Content-Type' => self::ALLOWED_ASSET_MIMES[$ext],
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]))->withETag($etag);
    }

    public function resetActiveCache(): void
    {
        $this->cachedActiveSlug = null;
        $this->cachedColorMode = null;
    }

    /**
     * Executes a pure PHP template inside an isolated closure scope with XSS escape & partial helpers.
     *
     * @param array<string, mixed> $data
     */
    private function renderFile(string $filePath, array $data): string
    {
        $e = static fn(string $value): string => Response::escape($value);
        $partial = fn(string $name, array $extra = []): string => $this->partial($name, array_merge($data, $extra));
        $asset = fn(string $name): string => $this->assetUrl($name);
        $theme = $this;

        $render = static function (
            string $__file,
            array $__vars,
            callable $e,
            callable $partial,
            callable $asset,
            ThemeManager $theme,
        ): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                require $__file;
                return (string) ob_get_clean();
            } catch (Throwable $ex) {
                ob_end_clean();
                throw $ex;
            }
        };

        return $render($filePath, $data, $e, $partial, $asset, $theme);
    }
}
