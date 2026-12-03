<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\HttpStatus;
use Core\Support\AssetVersion;
use Core\Support\FilesystemProbe;
use Core\Support\Translator;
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
    public const string THEME_INIT_SCRIPT = "try{var s=localStorage.getItem('hb-theme');if(s==='light'||s==='dark'){document.documentElement.setAttribute('data-theme',s);}}catch(e){}";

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

    /** @var array<string, ThemeManifest>|null */
    private ?array $cachedDiscovered = null;

    /** @var list<string>|null */
    private ?array $cachedChain = null;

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
        if ($this->cachedDiscovered !== null) {
            return $this->cachedDiscovered;
        }

        if (!is_dir($this->themesDir)) {
            return $this->cachedDiscovered = [];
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

        return $this->cachedDiscovered = $themes;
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

    /** @var array{color_mode: string, logo_url: string, favicon_url: string, accent_color: string, footer_text: string, footer_links: list<array{label: string, href: string}>}|null */
    private ?array $cachedAppearance = null;

    /**
     * Returns all theme appearance/customizer settings in one cached query.
     *
     * @return array{color_mode: string, logo_url: string, favicon_url: string, accent_color: string, footer_text: string, footer_links: list<array{label: string, href: string}>}
     */
    public function appearance(): array
    {
        if ($this->cachedAppearance !== null) {
            return $this->cachedAppearance;
        }

        $map = [];
        try {
            $rows = $this->db->fetchAll(
                "SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'theme_%'"
            );
            foreach ($rows as $row) {
                $map[(string) ($row['setting_key'] ?? '')] = (string) ($row['setting_value'] ?? '');
            }
        } catch (Throwable) {
            // Settings table not ready yet: keep defaults.
        }

        $mode = (string) ($map['theme_color_mode'] ?? 'light');
        if (!in_array($mode, self::COLOR_MODES, true)) {
            $mode = 'light';
        }
        $this->cachedColorMode = $mode;

        $logoUrl = self::sanitizeMediaOrUrl((string) ($map['theme_logo_url'] ?? ''));
        $faviconUrl = self::sanitizeMediaOrUrl((string) ($map['theme_favicon_url'] ?? ''));
        $accentRaw = trim((string) ($map['theme_accent_color'] ?? ''));
        $accentColor = preg_match('/^#[0-9a-fA-F]{6}$/', $accentRaw) === 1 ? strtolower($accentRaw) : '';
        $footerText = trim((string) ($map['theme_footer_text'] ?? ''));
        $footerLinks = self::decodeFooterLinks((string) ($map['theme_footer_links'] ?? ''));

        return $this->cachedAppearance = [
            'color_mode' => $mode,
            'logo_url' => $logoUrl,
            'favicon_url' => $faviconUrl,
            'accent_color' => $accentColor,
            'footer_text' => $footerText,
            'footer_links' => $footerLinks,
        ];
    }

    /**
     * The colour mode chosen in the admin panel (`theme_color_mode`); light when unset.
     */
    public function colorMode(): string
    {
        if ($this->cachedColorMode !== null) {
            return $this->cachedColorMode;
        }

        return $this->appearance()['color_mode'];
    }

    public function setColorMode(string $mode): bool
    {
        if (!in_array($mode, self::COLOR_MODES, true)) {
            return false;
        }

        $this->upsertSetting('theme_color_mode', $mode);
        $this->cachedColorMode = $mode;
        $this->cachedAppearance = null;

        return true;
    }

    /**
     * Saves customizer appearance fields (only keys present in $input are updated).
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string}
     */
    public function saveAppearance(array $input): array
    {
        if (array_key_exists('color_mode', $input)) {
            $mode = trim((string) $input['color_mode']);
            if (!in_array($mode, self::COLOR_MODES, true)) {
                return ['ok' => false, 'error' => 'Geçersiz renk modu.'];
            }
            $this->upsertSetting('theme_color_mode', $mode);
        }

        if (array_key_exists('logo_url', $input)) {
            $logo = self::sanitizeMediaOrUrl((string) $input['logo_url']);
            if (trim((string) $input['logo_url']) !== '' && $logo === '') {
                return ['ok' => false, 'error' => 'Logo URL yalnızca https:// veya / ile başlamalıdır.'];
            }
            $this->upsertSetting('theme_logo_url', $logo);
        }

        if (array_key_exists('favicon_url', $input)) {
            $favicon = self::sanitizeMediaOrUrl((string) $input['favicon_url']);
            if (trim((string) $input['favicon_url']) !== '' && $favicon === '') {
                return ['ok' => false, 'error' => 'Favicon URL yalnızca https:// veya / ile başlamalıdır.'];
            }
            $this->upsertSetting('theme_favicon_url', $favicon);
        }

        if (!empty($input['accent_reset'])) {
            $this->upsertSetting('theme_accent_color', '');
        } elseif (array_key_exists('accent_color', $input)) {
            $rawAccent = trim((string) $input['accent_color']);
            if ($rawAccent !== '' && preg_match('/^#[0-9a-fA-F]{6}$/', $rawAccent) !== 1) {
                return ['ok' => false, 'error' => 'Vurgu rengi #RRGGBB biçiminde olmalıdır.'];
            }
            $this->upsertSetting('theme_accent_color', strtolower($rawAccent));
        }

        if (array_key_exists('footer_text', $input)) {
            $this->upsertSetting('theme_footer_text', mb_substr(trim((string) $input['footer_text']), 0, 200));
        }

        if (array_key_exists('footer_links', $input)) {
            $parsed = self::parseFooterLinks((string) $input['footer_links']);
            $this->upsertSetting('theme_footer_links', (string) json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $this->cachedColorMode = null;
        $this->cachedAppearance = null;

        return ['ok' => true];
    }

    /**
     * Returns the ordered theme directory chain: [activeThemeDir, parentThemeDir?, defaultThemeDir].
     *
     * @return list<string>
     */
    public function resolutionChain(): array
    {
        if ($this->cachedChain !== null) {
            return $this->cachedChain;
        }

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

        return $this->cachedChain = $dirs;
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

        $appearance = $this->appearance();
        $data['appearance'] ??= $appearance;
        $data['colorMode'] ??= $appearance['color_mode'];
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

    public static function themeInitScriptHash(): string
    {
        return 'sha256-' . base64_encode(hash('sha256', self::THEME_INIT_SCRIPT, true));
    }

    /**
     * Serves a static asset from the active or parent theme's assets/ directory with immutable cache headers.
     */
    public function serveAsset(string $relativeAsset, ?Request $request = null): ?Response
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
        $cacheHeaders = [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-LiteSpeed-Cache-Control' => 'public, max-age=31536000',
        ];

        $ifNoneMatch = trim((string) ($request?->header('if-none-match') ?? ''));
        if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || trim(str_replace(['W/', '"'], '', $ifNoneMatch)) === $etag)) {
            return (new Response('', HttpStatus::NOT_MODIFIED, $cacheHeaders))->withETag($etag);
        }

        return (new Response($content, HttpStatus::OK, [
            'Content-Type' => self::ALLOWED_ASSET_MIMES[$ext],
        ] + $cacheHeaders))->withETag($etag);
    }

    public function resetActiveCache(): void
    {
        $this->cachedActiveSlug = null;
        $this->cachedDiscovered = null;
        $this->cachedChain = null;
        $this->cachedColorMode = null;
        $this->cachedAppearance = null;
    }

    /**
     * Executes a pure PHP template inside an isolated closure scope with XSS escape, i18n & partial helpers.
     *
     * @param array<string, mixed> $data
     */
    private function renderFile(string $filePath, array $data): string
    {
        $e = static fn(string $value): string => Response::escape($value);
        $partial = fn(string $name, array $extra = []): string => $this->partial($name, array_merge($data, $extra));
        $asset = fn(string $name): string => $this->assetUrl($name);
        $lang = is_string($data['lang'] ?? null) && $data['lang'] !== ''
            ? $data['lang']
            : $this->config->defaultLocale;
        $chain = $this->resolutionChain();
        $translator = Translator::forLocale($lang, $chain !== [] ? $chain : ($this->themesDir . '/default'));
        $t = static fn(string $key, array $params = [], ?string $fallback = null): string => $translator->get($key, $params, $fallback);
        $theme = $this;

        $render = static function (
            string $__file,
            array $__vars,
            callable $e,
            callable $partial,
            callable $asset,
            callable $t,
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

        return $render($filePath, $data, $e, $partial, $asset, $t, $theme);
    }

    private function upsertSetting(string $key, string $value): void
    {
        $this->db->table('settings')->upsert(
            ['setting_key' => $key, 'setting_value' => $value, 'autoload' => 1],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    private static function sanitizeMediaOrUrl(string $raw): string
    {
        $val = trim($raw);
        if ($val === '' || preg_match('/[\r\n\0]/', $val) === 1) {
            return '';
        }
        if (str_starts_with($val, '/') && !str_starts_with($val, '//')) {
            return mb_substr($val, 0, 500);
        }
        if (preg_match('#^https?://#i', $val) === 1 && filter_var($val, FILTER_VALIDATE_URL) !== false) {
            return mb_substr($val, 0, 500);
        }

        return '';
    }

    /**
     * @return list<array{label: string, href: string}>
     */
    private static function parseFooterLinks(string $raw): array
    {
        $lines = preg_split('/\r?\n/', trim($raw)) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $label = '';
            $href = $line;
            if (str_contains($line, '|')) {
                [$left, $right] = explode('|', $line, 2);
                $label = trim($left);
                $href = trim($right);
            }
            $cleanHref = self::sanitizeMediaOrUrl($href);
            if ($cleanHref === '') {
                continue;
            }
            if ($label === '') {
                $label = (string) (parse_url($cleanHref, PHP_URL_HOST) ?: $cleanHref);
            }
            $out[] = ['label' => mb_substr($label, 0, 60), 'href' => $cleanHref];
            if (count($out) >= 12) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return list<array{label: string, href: string}>
     */
    private static function decodeFooterLinks(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $label = trim((string) ($item['label'] ?? ''));
            $href = self::sanitizeMediaOrUrl((string) ($item['href'] ?? ''));
            if ($label !== '' && $href !== '') {
                $out[] = ['label' => $label, 'href' => $href];
            }
        }

        return $out;
    }
}
