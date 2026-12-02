<?php

declare(strict_types=1);

namespace Core\Media;

use Core\App;
use Core\Cache;
use Core\Config;
use Core\Database;
use Core\Event;
use Core\Support\FilesystemProbe;
use GdImage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Dynamic 1200x630 OpenGraph (Social Media) Image Generator powered by native PHP GD:
 *  - Renders post title, primary category pill, site logo/monogram, author & domain onto a 1200x630 PNG
 *  - Discovers UTF-8 TrueType fonts (Turkish ğüşıöçİÖÜŞÇĞ ready) with safe built-in GD fallback
 *  - Content-addressed disk caching in `storage/cache/og/` with automatic invalidation on post/settings edits
 */
final class OgImageGenerator
{
    public const int WIDTH = 1200;

    public const int HEIGHT = 630;

    public const string MODE_FALLBACK = 'fallback';

    public const string MODE_ALWAYS = 'always';

    private const array ALLOWED_THEMES = ['midnight', 'ocean', 'light'];

    private const array DEFAULT_SETTINGS = [
        'og_enabled' => '1',
        'og_mode' => self::MODE_FALLBACK,
        'og_theme' => 'midnight',
        'og_accent_color' => '#2563eb',
        'og_logo_media_id' => '',
    ];

    private const array SYSTEM_FONT_CANDIDATES = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
        '/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf',
        '/usr/share/fonts/truetype/ubuntu/Ubuntu-B.ttf',
        '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf',
        '/System/Library/Fonts/Supplemental/Arial Bold.ttf',
        '/System/Library/Fonts/Supplemental/Arial.ttf',
        '/System/Library/Fonts/Supplemental/Verdana Bold.ttf',
        '/Library/Fonts/Arial.ttf',
        'C:/Windows/Fonts/segoeuib.ttf',
        'C:/Windows/Fonts/arialbd.ttf',
        'C:/Windows/Fonts/calibrib.ttf',
    ];

    private const array SYSTEM_REGULAR_FONT_CANDIDATES = [
        '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
        '/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf',
        '/usr/share/fonts/truetype/ubuntu/Ubuntu-R.ttf',
        '/System/Library/Fonts/Supplemental/Arial.ttf',
        '/System/Library/Fonts/Supplemental/Verdana.ttf',
        '/Library/Fonts/Arial.ttf',
        'C:/Windows/Fonts/segoeui.ttf',
        'C:/Windows/Fonts/arial.ttf',
        'C:/Windows/Fonts/calibri.ttf',
    ];

    public private(set) string $cacheDir;

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    public bool $isGdAvailable {
        get => extension_loaded('gd') && function_exists('imagecreatetruecolor') && function_exists('imagepng');
    }

    public bool $isFreeTypeAvailable {
        get => $this->isGdAvailable && function_exists('imagettftext') && function_exists('imagettfbbox');
    }

    public bool $isEnabled {
        get => $this->moduleEnabled && $this->isGdAvailable && $this->setting('og_enabled', '1') === '1';
    }

    public string $mode {
        get {
            $m = strtolower(trim($this->setting('og_mode', self::MODE_FALLBACK)));

            return in_array($m, [self::MODE_FALLBACK, self::MODE_ALWAYS], true) ? $m : self::MODE_FALLBACK;
        }
    }

    public string $theme {
        get {
            $t = strtolower(trim($this->setting('og_theme', 'midnight')));

            return in_array($t, self::ALLOWED_THEMES, true) ? $t : 'midnight';
        }
    }

    public string $accentColor {
        get {
            $hex = strtolower(trim($this->setting('og_accent_color', '#2563eb')));

            return preg_match('/^#[0-9a-f]{6}$/', $hex) === 1 ? $hex : '#2563eb';
        }
    }

    public int $logoMediaId {
        get => max(0, (int) $this->setting('og_logo_media_id', '0'));
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly bool $moduleEnabled = true,
    ) {
        $cacheRoot = rtrim(
            str_replace('\\', '/', $config->string('paths.cache', $config->basePath . '/storage/cache')),
            '/',
        );
        $this->cacheDir = $cacheRoot . '/og';
    }

    // ========================================================================
    // 1. URL Resolution & Post Image Generation + Disk Caching
    // ========================================================================

    /**
     * Returns the public URL path for a post's dynamically generated 1200x630 OG PNG.
     *
     * @param array<string, mixed> $post
     */
    public function urlForPost(array $post): string
    {
        $lang = strtolower(trim((string) ($post['lang'] ?? $this->config->defaultLocale)));
        $slug = strtolower(trim((string) ($post['slug'] ?? '')));

        return '/og/' . $lang . '/' . $slug . '.png';
    }

    /**
     * Determines whether a post should use the dynamic OG image URL.
     */
    public function shouldUseForPost(bool $hasFeaturedImage): bool
    {
        if (!$this->isEnabled) {
            return false;
        }

        return $this->mode === self::MODE_ALWAYS || !$hasFeaturedImage;
    }

    /**
     * Generates (or returns cached) 1200x630 PNG OG image for a published post.
     *
     * @param array<string, mixed> $post
     * @return array{path: string, bytes: string, etag: string, cached: bool}
     */
    public function generateForPost(array $post, string $categoryName = ''): array
    {
        $postId = (int) ($post['id'] ?? 0);
        $title = trim((string) ($post['seo_title'] ?? ''));
        if ($title === '') {
            $title = trim((string) ($post['title'] ?? $this->config->appName));
        }

        $authorName = trim((string) ($post['author_name'] ?? ''));
        $siteName = $this->config->appName;
        $siteHost = strtolower((string) (parse_url($this->config->string('app.url', ''), PHP_URL_HOST) ?: ''));

        return $this->generate(
            title: $title,
            category: $categoryName,
            siteName: $siteName,
            authorName: $authorName,
            siteHost: $siteHost,
            cachePrefix: 'post-' . max(0, $postId),
        );
    }

    /**
     * Generates a cached 1200x630 PNG preview image for the Admin Panel.
     *
     * @return array{path: string, bytes: string, etag: string, cached: bool}
     */
    public function generatePreview(): array
    {
        $siteHost = strtolower((string) (parse_url($this->config->string('app.url', ''), PHP_URL_HOST) ?: 'hiderblog.local'));

        return $this->generate(
            title: 'PHP 8.4+ Sıfır Bağımlılıklı Ultra Hızlı Yayın Motoru',
            category: 'Teknoloji',
            siteName: $this->config->appName,
            authorName: 'Editör',
            siteHost: $siteHost,
            cachePrefix: 'preview',
        );
    }

    /**
     * Core 1200x630 PNG renderer with content-addressed caching in `storage/cache/og/`.
     *
     * @return array{path: string, bytes: string, etag: string, cached: bool}
     */
    public function generate(
        string $title,
        string $category = '',
        string $siteName = '',
        string $authorName = '',
        string $siteHost = '',
        string $cachePrefix = 'custom',
    ): array {
        if (!$this->isGdAvailable) {
            throw new RuntimeException('PHP GD eklentisi yüklü değil; OG görseli üretilemiyor.');
        }

        $safeSiteName = trim($siteName) !== '' ? trim($siteName) : $this->config->appName;
        $safeTitle = trim($title) !== '' ? trim($title) : $safeSiteName;
        $safeCategory = trim($category);
        $safeAuthor = trim($authorName);
        $safeHost = trim($siteHost);
        $logoFile = $this->resolveLogoAbsolutePath();
        $logoMtime = $logoFile !== null ? (int) (@filemtime($logoFile) ?: 0) : 0;

        $theme = $this->theme;
        $accentHex = $this->accentColor;

        $fingerprint = hash('sha256', implode('|', [
            'v1',
            $safeTitle,
            $safeCategory,
            $safeSiteName,
            $safeAuthor,
            $safeHost,
            $theme,
            $accentHex,
            (string) $logoFile,
            (string) $logoMtime,
        ]));

        $hash16 = substr($fingerprint, 0, 16);
        $safePrefix = preg_replace('/[^a-zA-Z0-9_\-]/', '', $cachePrefix) ?: 'og';
        $cacheFile = $this->cacheDir . '/og-' . $safePrefix . '-' . $hash16 . '.png';

        if (is_file($cacheFile) && is_readable($cacheFile)) {
            $bytes = @file_get_contents($cacheFile);
            if (is_string($bytes) && $bytes !== '') {
                return [
                    'path' => $cacheFile,
                    'bytes' => $bytes,
                    'etag' => $hash16,
                    'cached' => true,
                ];
            }
        }

        $pngBytes = $this->renderCanvasPng(
            title: $safeTitle,
            category: $safeCategory,
            siteName: $safeSiteName,
            authorName: $safeAuthor,
            siteHost: $safeHost,
            theme: $theme,
            accentHex: $accentHex,
            logoPath: $logoFile,
        );

        $this->ensureCacheDir();
        $tmp = $cacheFile . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $pngBytes, LOCK_EX) !== false) {
            if (!@rename($tmp, $cacheFile)) {
                @unlink($tmp);
            }
        }

        return [
            'path' => $cacheFile,
            'bytes' => $pngBytes,
            'etag' => $hash16,
            'cached' => false,
        ];
    }

    // ========================================================================
    // 2. Cache Invalidation, Stats & Settings
    // ========================================================================

    public function purgeForPost(int $postId): int
    {
        if ($postId <= 0 || !is_dir($this->cacheDir)) {
            return 0;
        }

        $removed = 0;
        foreach (glob($this->cacheDir . '/og-post-' . $postId . '-*.png') ?: [] as $file) {
            if (@unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    public function purgeAll(): int
    {
        if (!is_dir($this->cacheDir)) {
            return 0;
        }

        $removed = 0;
        foreach (glob($this->cacheDir . '/*.png') ?: [] as $file) {
            if (@unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Purges stale cached OG PNG images older than $maxAgeDays.
     */
    public function purgeExpired(int $maxAgeDays = 30, ?int $now = null): int
    {
        if ($maxAgeDays <= 0 || !is_dir($this->cacheDir)) {
            return 0;
        }

        $cutoff = ($now ?? time()) - ($maxAgeDays * 86400);
        $removed = 0;

        foreach (glob($this->cacheDir . '/*.png') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * @return array{files: int, bytes: int, gd_available: bool, freetype_available: bool, font_found: bool}
     */
    public function stats(): array
    {
        $files = 0;
        $bytes = 0;
        if (is_dir($this->cacheDir)) {
            foreach (glob($this->cacheDir . '/*.png') ?: [] as $file) {
                if (is_file($file)) {
                    $files++;
                    $bytes += (int) filesize($file);
                }
            }
        }

        return [
            'files' => $files,
            'bytes' => $bytes,
            'gd_available' => $this->isGdAvailable,
            'freetype_available' => $this->isFreeTypeAvailable,
            'font_found' => $this->resolveFontPath(bold: true) !== null,
        ];
    }

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @return array{
     *     og_enabled: bool,
     *     og_mode: string,
     *     og_theme: string,
     *     og_accent_color: string,
     *     og_logo_media_id: int
     * }
     */
    public function settingsSummary(): array
    {
        return [
            'og_enabled' => $this->isEnabled,
            'og_mode' => $this->mode,
            'og_theme' => $this->theme,
            'og_accent_color' => $this->accentColor,
            'og_logo_media_id' => $this->logoMediaId,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $enabled = !empty($input['og_enabled']) && (string) $input['og_enabled'] !== '0' ? '1' : '0';
        $mode = strtolower(trim((string) ($input['og_mode'] ?? self::MODE_FALLBACK)));
        if (!in_array($mode, [self::MODE_FALLBACK, self::MODE_ALWAYS], true)) {
            throw new InvalidArgumentException('Geçersiz OG görsel modu seçildi.');
        }

        $theme = strtolower(trim((string) ($input['og_theme'] ?? 'midnight')));
        if (!in_array($theme, self::ALLOWED_THEMES, true)) {
            throw new InvalidArgumentException('Geçersiz OG şablon teması seçildi.');
        }

        $accent = strtolower(trim((string) ($input['og_accent_color'] ?? '#2563eb')));
        if (preg_match('/^#[0-9a-f]{6}$/', $accent) !== 1) {
            throw new InvalidArgumentException('Vurgu rengi geçerli bir HEX kodu (#RRGGBB) olmalıdır.');
        }

        $logoId = max(0, (int) ($input['og_logo_media_id'] ?? 0));

        $pairs = [
            'og_enabled' => $enabled,
            'og_mode' => $mode,
            'og_theme' => $theme,
            'og_accent_color' => $accent,
            'og_logo_media_id' => $logoId > 0 ? (string) $logoId : '',
        ];

        foreach ($pairs as $key => $value) {
            $this->db->table('settings')->upsert(
                [
                    'setting_key' => $key,
                    'setting_value' => $value,
                    'autoload' => 1,
                ],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }

        $this->settingsCache = null;
        $this->purgeAll();
        Event::dispatch('og_settings.after_save', $pairs);
    }

    public function registerHooks(App $app): void
    {
        Event::listen('post.after_save', function (array $post): void {
            $this->purgeForPost((int) ($post['id'] ?? 0));
        }, priority: 10);

        Event::listen('post.after_delete', function (array $post): void {
            $this->purgeForPost((int) ($post['id'] ?? 0));
        }, priority: 10);

        Event::listen('og_settings.after_save', static function () use ($app): void {
            if ($app->has(Cache::class)) {
                $cache = $app->make(Cache::class);
                if ($cache instanceof Cache) {
                    $cache->purgeAll();
                }
            }
        }, priority: 10);
    }

    // ========================================================================
    // 3. GD 1200x630 Canvas Rendering Pipeline
    // ========================================================================

    private function renderCanvasPng(
        string $title,
        string $category,
        string $siteName,
        string $authorName,
        string $siteHost,
        string $theme,
        string $accentHex,
        ?string $logoPath,
    ): string {
        $im = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        if (!$im instanceof GdImage) {
            throw new RuntimeException('GD 1200x630 tuvali oluşturulamadı.');
        }

        try {
            imagealphablending($im, true);
            imagesavealpha($im, true);

            [$bgStart, $bgEnd, $cardRgb, $fgRgb, $mutedRgb, $borderRgb] = $this->paletteForTheme($theme);
            $accentRgb = self::hexToRgb($accentHex);

            // 1. Vertical gradient background
            for ($y = 0; $y < self::HEIGHT; $y++) {
                $ratio = $y / (self::HEIGHT - 1);
                $r = (int) round($bgStart[0] + ($bgEnd[0] - $bgStart[0]) * $ratio);
                $g = (int) round($bgStart[1] + ($bgEnd[1] - $bgStart[1]) * $ratio);
                $b = (int) round($bgStart[2] + ($bgEnd[2] - $bgStart[2]) * $ratio);
                $lineColor = imagecolorallocate($im, $r, $g, $b);
                if ($lineColor !== false) {
                    imageline($im, 0, $y, self::WIDTH - 1, $y, $lineColor);
                }
            }

            // 2. Subtle decorative accent orbs & top bar
            $orbColor = imagecolorallocatealpha($im, $accentRgb[0], $accentRgb[1], $accentRgb[2], 106);
            if ($orbColor !== false) {
                imagefilledellipse($im, self::WIDTH - 110, 95, 420, 420, $orbColor);
                imagefilledellipse($im, 140, self::HEIGHT - 60, 320, 320, $orbColor);
            }

            $accentColor = imagecolorallocate($im, $accentRgb[0], $accentRgb[1], $accentRgb[2]);
            $cardColor = imagecolorallocate($im, $cardRgb[0], $cardRgb[1], $cardRgb[2]);
            $fgColor = imagecolorallocate($im, $fgRgb[0], $fgRgb[1], $fgRgb[2]);
            $mutedColor = imagecolorallocate($im, $mutedRgb[0], $mutedRgb[1], $mutedRgb[2]);
            $borderColor = imagecolorallocate($im, $borderRgb[0], $borderRgb[1], $borderRgb[2]);
            $whiteColor = imagecolorallocate($im, 255, 255, 255);

            // Inner framed surface card
            $padX = 64;
            $padY = 54;
            $this->drawRoundedRect($im, $padX, $padY, self::WIDTH - $padX, self::HEIGHT - $padY, 22, (int) $cardColor);
            $this->drawRoundedRectBorder($im, $padX, $padY, self::WIDTH - $padX, self::HEIGHT - $padY, 22, (int) $borderColor);

            // Top accent stripe inside card
            imagefilledrectangle($im, $padX + 22, $padY, self::WIDTH - $padX - 22, $padY + 6, (int) $accentColor);

            $boldFont = $this->resolveFontPath(bold: true);
            $regularFont = $this->resolveFontPath(bold: false) ?? $boldFont;
            $useTtf = $this->isFreeTypeAvailable && $boldFont !== null && $regularFont !== null;

            $contentLeft = $padX + 56;
            $contentRight = self::WIDTH - $padX - 56;
            $maxTextWidth = $contentRight - $contentLeft;

            // 3. Top Header Row: Logo/Brand Mark + Site Name + Optional Category Pill
            $headerY = $padY + 52;
            $logoRenderedWidth = $this->drawBrandLogo($im, $logoPath, $siteName, $contentLeft, $headerY, (int) $accentColor, (int) $whiteColor, $boldFont, $useTtf);

            if ($useTtf) {
                imagettftext($im, 21, 0, $contentLeft + $logoRenderedWidth + 16, $headerY + 34, (int) $fgColor, $boldFont, mb_substr($siteName, 0, 32));
            } else {
                imagestring($im, 5, $contentLeft + $logoRenderedWidth + 16, $headerY + 14, self::toAscii($siteName), (int) $fgColor);
            }

            if ($category !== '') {
                $catText = mb_strtoupper(mb_substr($category, 0, 26), 'UTF-8');
                $this->drawCategoryPill($im, $catText, $contentRight, $headerY + 4, (int) $accentColor, (int) $whiteColor, $boldFont, $useTtf);
            }

            // 4. Center: Wrapped Multi-Line Post Title
            $titleAreaTop = $headerY + 96;
            if ($useTtf) {
                $fontSize = mb_strlen($title) > 75 ? 40 : (mb_strlen($title) > 48 ? 46 : 52);
                $lines = $this->wrapTextTtf($title, $boldFont, $fontSize, $maxTextWidth, maxLines: 4);
                $lineHeight = (int) round($fontSize * 1.34);
                $y = $titleAreaTop + $fontSize;
                foreach ($lines as $line) {
                    imagettftext($im, $fontSize, 0, $contentLeft, $y, (int) $fgColor, $boldFont, $line);
                    $y += $lineHeight;
                }
            } else {
                $asciiTitle = self::toAscii($title);
                $wrapped = explode("\n", wordwrap($asciiTitle, 44, "\n", true));
                $y = $titleAreaTop + 16;
                foreach (array_slice($wrapped, 0, 4) as $line) {
                    imagestring($im, 5, $contentLeft, $y, $line, (int) $fgColor);
                    $y += 28;
                }
            }

            // 5. Footer Bar: Divider + Author & Domain Host
            $footerLineY = self::HEIGHT - $padY - 76;
            imageline($im, $contentLeft, $footerLineY, $contentRight, $footerLineY, (int) $borderColor);

            $footerLeft = $authorName !== '' ? $authorName : $siteName;
            $footerRight = $siteHost !== '' ? $siteHost : $siteName;
            $footerTextY = $footerLineY + 44;

            if ($useTtf) {
                imagettftext($im, 18, 0, $contentLeft, $footerTextY, (int) $mutedColor, $regularFont, mb_substr($footerLeft, 0, 40));
                $hostBox = imagettfbbox(18, 0, $boldFont, $footerRight);
                $hostWidth = is_array($hostBox) ? abs($hostBox[2] - $hostBox[0]) : 160;
                imagettftext($im, 18, 0, $contentRight - $hostWidth, $footerTextY, (int) $accentColor, $boldFont, $footerRight);
            } else {
                imagestring($im, 4, $contentLeft, $footerLineY + 24, self::toAscii($footerLeft), (int) $mutedColor);
                $asciiHost = self::toAscii($footerRight);
                $hostW = strlen($asciiHost) * imagefontwidth(4);
                imagestring($im, 4, $contentRight - $hostW, $footerLineY + 24, $asciiHost, (int) $accentColor);
            }

            ob_start();
            imagepng($im, null, 6);
            $bytes = ob_get_clean();

            if (!is_string($bytes) || $bytes === '') {
                throw new RuntimeException('PNG verisi üretilemedi.');
            }

            return $bytes;
        } finally {
            imagedestroy($im);
        }
    }

    private function drawBrandLogo(
        GdImage $im,
        ?string $logoPath,
        string $siteName,
        int $x,
        int $y,
        int $accentColor,
        int $whiteColor,
        ?string $boldFont,
        bool $useTtf,
    ): int {
        $boxSize = 48;

        if ($logoPath !== null && is_file($logoPath) && is_readable($logoPath)) {
            $logo = $this->loadGdImage($logoPath);
            if ($logo instanceof GdImage) {
                try {
                    $srcW = imagesx($logo);
                    $srcH = imagesy($logo);
                    if ($srcW > 0 && $srcH > 0) {
                        $maxW = 140;
                        $maxH = $boxSize;
                        $scale = min($maxW / $srcW, $maxH / $srcH, 1.0);
                        $dstW = max(16, (int) round($srcW * $scale));
                        $dstH = max(16, (int) round($srcH * $scale));
                        $dstY = $y + (int) round(($boxSize - $dstH) / 2);
                        imagecopyresampled($im, $logo, $x, $dstY, 0, 0, $dstW, $dstH, $srcW, $srcH);

                        return $dstW;
                    }
                } finally {
                    imagedestroy($logo);
                }
            }
        }

        // Crisp fallback monogram tile
        $this->drawRoundedRect($im, $x, $y, $x + $boxSize, $y + $boxSize, 12, $accentColor);
        $initial = mb_strtoupper(mb_substr(trim($siteName) ?: 'H', 0, 1, 'UTF-8'), 'UTF-8');
        if ($useTtf && $boldFont !== null) {
            $box = imagettfbbox(22, 0, $boldFont, $initial);
            $charW = is_array($box) ? abs($box[2] - $box[0]) : 16;
            imagettftext($im, 22, 0, $x + (int) round(($boxSize - $charW) / 2), $y + 33, $whiteColor, $boldFont, $initial);
        } else {
            imagestring($im, 5, $x + 19, $y + 15, self::toAscii($initial), $whiteColor);
        }

        return $boxSize;
    }

    private function drawCategoryPill(
        GdImage $im,
        string $text,
        int $rightX,
        int $topY,
        int $accentColor,
        int $whiteColor,
        ?string $boldFont,
        bool $useTtf,
    ): void {
        $padH = 22;
        $pillH = 40;

        if ($useTtf && $boldFont !== null) {
            $box = imagettfbbox(15, 0, $boldFont, $text);
            $textW = is_array($box) ? abs($box[2] - $box[0]) : 120;
            $pillW = $textW + ($padH * 2);
            $leftX = $rightX - $pillW;
            $this->drawRoundedRect($im, $leftX, $topY, $rightX, $topY + $pillH, 20, $accentColor);
            imagettftext($im, 15, 0, $leftX + $padH, $topY + 26, $whiteColor, $boldFont, $text);
        } else {
            $ascii = self::toAscii($text);
            $textW = strlen($ascii) * imagefontwidth(4);
            $pillW = $textW + 30;
            $leftX = $rightX - $pillW;
            $this->drawRoundedRect($im, $leftX, $topY, $rightX, $topY + $pillH, 16, $accentColor);
            imagestring($im, 4, $leftX + 15, $topY + 12, $ascii, $whiteColor);
        }
    }

    /**
     * Wraps UTF-8 text into lines fitting within `$maxWidth` pixels using `imagettfbbox()`.
     *
     * @return list<string>
     */
    private function wrapTextTtf(string $text, string $fontFile, int $fontSize, int $maxWidth, int $maxLines = 4): array
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === []) {
            return [''];
        }

        $lines = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : ($current . ' ' . $word);
            $box = imagettfbbox($fontSize, 0, $fontFile, $candidate);
            $width = is_array($box) ? abs($box[2] - $box[0]) : 0;

            if ($width <= $maxWidth || $current === '') {
                $current = $candidate;
            } else {
                $lines[] = $current;
                $current = $word;
                if (count($lines) >= $maxLines - 1) {
                    // Collect remaining words onto the last line and truncate cleanly if needed
                    break;
                }
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        // If total words exceeded $maxLines, append ellipsis to final line
        $joinedWordsCount = count(preg_split('/\s+/u', implode(' ', $lines), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if ($joinedWordsCount < count($words) && $lines !== []) {
            $lastIdx = count($lines) - 1;
            $last = rtrim($lines[$lastIdx], " .,;:-");
            while (mb_strlen($last) > 4) {
                $box = imagettfbbox($fontSize, 0, $fontFile, $last . '…');
                if (is_array($box) && abs($box[2] - $box[0]) <= $maxWidth) {
                    break;
                }
                $last = mb_substr($last, 0, -1);
            }
            $lines[$lastIdx] = $last . '…';
        }

        return array_slice($lines, 0, $maxLines);
    }

    private function drawRoundedRect(GdImage $im, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
    {
        $r = min($radius, intdiv($x2 - $x1, 2), intdiv($y2 - $y1, 2));
        imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $color);
        imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $color);
        imagefilledellipse($im, $x1 + $r, $y1 + $r, $r * 2, $r * 2, $color);
        imagefilledellipse($im, $x2 - $r, $y1 + $r, $r * 2, $r * 2, $color);
        imagefilledellipse($im, $x1 + $r, $y2 - $r, $r * 2, $r * 2, $color);
        imagefilledellipse($im, $x2 - $r, $y2 - $r, $r * 2, $r * 2, $color);
    }

    private function drawRoundedRectBorder(GdImage $im, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
    {
        $r = min($radius, intdiv($x2 - $x1, 2), intdiv($y2 - $y1, 2));
        imageline($im, $x1 + $r, $y1, $x2 - $r, $y1, $color);
        imageline($im, $x1 + $r, $y2, $x2 - $r, $y2, $color);
        imageline($im, $x1, $y1 + $r, $x1, $y2 - $r, $color);
        imageline($im, $x2, $y1 + $r, $x2, $y2 - $r, $color);
        imagearc($im, $x1 + $r, $y1 + $r, $r * 2, $r * 2, 180, 270, $color);
        imagearc($im, $x2 - $r, $y1 + $r, $r * 2, $r * 2, 270, 360, $color);
        imagearc($im, $x1 + $r, $y2 - $r, $r * 2, $r * 2, 90, 180, $color);
        imagearc($im, $x2 - $r, $y2 - $r, $r * 2, $r * 2, 0, 90, $color);
    }

    /**
     * @return array{
     *     0: array{0:int,1:int,2:int},
     *     1: array{0:int,1:int,2:int},
     *     2: array{0:int,1:int,2:int},
     *     3: array{0:int,1:int,2:int},
     *     4: array{0:int,1:int,2:int},
     *     5: array{0:int,1:int,2:int}
     * }
     */
    private function paletteForTheme(string $theme): array
    {
        return match ($theme) {
            'ocean' => [
                [8, 47, 73],
                [15, 23, 42],
                [12, 34, 56],
                [248, 250, 252],
                [148, 163, 184],
                [30, 58, 95],
            ],
            'light' => [
                [241, 245, 249],
                [226, 232, 240],
                [255, 255, 255],
                [15, 23, 42],
                [71, 85, 105],
                [203, 213, 225],
            ],
            default => [ // midnight
                [11, 17, 32],
                [17, 24, 39],
                [15, 23, 42],
                [248, 250, 252],
                [148, 163, 184],
                [30, 41, 59],
            ],
        };
    }

    private function resolveFontPath(bool $bold): ?string
    {
        $publicFonts = rtrim(str_replace('\\', '/', $this->config->string('paths.public', $this->config->basePath . '/public')), '/') . '/assets/fonts';
        $customCandidates = $bold
            ? [$publicFonts . '/bold.ttf', $publicFonts . '/regular.ttf']
            : [$publicFonts . '/regular.ttf', $publicFonts . '/bold.ttf'];

        $list = array_merge($customCandidates, $bold ? self::SYSTEM_FONT_CANDIDATES : self::SYSTEM_REGULAR_FONT_CANDIDATES);
        foreach ($list as $path) {
            if (FilesystemProbe::isReadableFile($path)) {
                return $path;
            }
        }

        return null;
    }

    private function resolveLogoAbsolutePath(): ?string
    {
        $mediaId = $this->logoMediaId;
        if ($mediaId <= 0) {
            return null;
        }

        try {
            $row = $this->db->table('media')->select('path')->where('id', $mediaId)->first();
            $relPath = is_string($row['path'] ?? null) ? trim($row['path']) : '';
            if ($relPath === '' || str_contains($relPath, '..')) {
                return null;
            }

            $publicRoot = rtrim(str_replace('\\', '/', $this->config->string('paths.public', $this->config->basePath . '/public')), '/');
            $candidate = $publicRoot . '/' . ltrim($relPath, '/');

            return FilesystemProbe::isReadableFile($candidate) ? $candidate : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function loadGdImage(string $filePath): ?GdImage
    {
        $info = @getimagesize($filePath);
        if (!is_array($info)) {
            return null;
        }

        $img = match ($info[2] ?? 0) {
            IMAGETYPE_PNG => @imagecreatefrompng($filePath),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($filePath),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($filePath) : false,
            IMAGETYPE_GIF => @imagecreatefromgif($filePath),
            default => false,
        };

        return $img instanceof GdImage ? $img : null;
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function hexToRgb(string $hex): array
    {
        $clean = ltrim($hex, '#');
        if (strlen($clean) !== 6) {
            return [37, 99, 235];
        }

        return [
            (int) hexdec(substr($clean, 0, 2)),
            (int) hexdec(substr($clean, 2, 2)),
            (int) hexdec(substr($clean, 4, 2)),
        ];
    }

    private static function toAscii(string $text): string
    {
        $map = [
            'Ç' => 'C', 'ç' => 'c', 'Ğ' => 'G', 'ğ' => 'g', 'İ' => 'I', 'ı' => 'i',
            'Ö' => 'O', 'ö' => 'o', 'Ş' => 'S', 'ş' => 's', 'Ü' => 'U', 'ü' => 'u',
        ];

        return preg_replace('/[^\x20-\x7E]/', '', strtr($text, $map)) ?? '';
    }

    private function ensureCacheDir(): void
    {
        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0755, true);
        }
    }

    /**
     * @return array<string, string>
     */
    private function loadSettings(): array
    {
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }

        $loaded = self::DEFAULT_SETTINGS;

        try {
            $rows = $this->db->table('settings')
                ->where('setting_key', 'LIKE', 'og_%')
                ->get();

            foreach ($rows as $row) {
                $k = (string) ($row['setting_key'] ?? '');
                if ($k !== '' && array_key_exists('setting_value', $row) && $row['setting_value'] !== null) {
                    $loaded[$k] = (string) $row['setting_value'];
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to defaults during early bootstrap.
        }

        $this->settingsCache = $loaded;

        return $this->settingsCache;
    }
}
