<?php

declare(strict_types=1);

namespace Core\Performance;

use Core\App;
use Core\Cache;
use Core\Config;
use Core\Database;
use Core\Event;
use Modules\Affiliate\AffiliateManager;
use Throwable;

/**
 * Speculation Rules API Engine (`v3.0 Faz 8.2` — 0ms Page Transitions).
 *
 * Emits a modern `<script type="speculationrules">` block on frontend HTML pages so
 * Chromium-based browsers prefetch or prerender internal links on hover (`moderate`)
 * or pointerdown (`conservative`), while strictly excluding Admin, Affiliate (`/go/`),
 * API, Newsletter, OG, Markdown, and non-idempotent endpoints.
 */
final class SpeculationRules
{
    public const array ALLOWED_MODES = ['prerender', 'prefetch', 'both'];

    public const array ALLOWED_EAGERNESS = ['moderate', 'conservative', 'eager'];

    private const string EXCLUDED_SELECTORS = '[data-no-prefetch], .no-prefetch, [download], [target="_blank"], [rel~="nofollow"], [rel~="sponsored"]';

    private const array DEFAULT_SETTINGS = [
        'speculation_enabled' => '1',
        'speculation_mode' => 'prerender',
        'speculation_eagerness' => 'moderate',
        'speculation_exclude_paths' => '',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    public bool $isEnabled {
        get => $this->moduleEnabled && $this->setting('speculation_enabled', '1') === '1';
    }

    public string $mode {
        get {
            $raw = strtolower(trim($this->setting('speculation_mode', 'prerender')));

            return in_array($raw, self::ALLOWED_MODES, true) ? $raw : 'prerender';
        }
    }

    public string $eagerness {
        get {
            $raw = strtolower(trim($this->setting('speculation_eagerness', 'moderate')));

            return in_array($raw, self::ALLOWED_EAGERNESS, true) ? $raw : 'moderate';
        }
    }

    /** @var list<string> */
    public array $customExcludePaths {
        get => self::parseExcludePaths($this->setting('speculation_exclude_paths', ''));
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly bool $moduleEnabled = true,
    ) {}

    /**
     * Attaches the `theme.render` filter hook to inject Speculation Rules before `</head>`.
     */
    public function registerHooks(App $app): void
    {
        Event::filter('theme.render', function (string $html): string {
            if (!$this->isEnabled) {
                return $html;
            }

            if (stripos($html, 'type="speculationrules"') !== false || stripos($html, "type='speculationrules'") !== false) {
                return $html;
            }

            if (stripos($html, '</head>') === false) {
                return $html;
            }

            $tag = $this->renderScriptTag();
            if ($tag === '') {
                return $html;
            }

            $injected = preg_replace('/<\/head>/i', $tag . "\n</head>", $html, 1);

            return is_string($injected) ? $injected : $html;
        }, priority: 30);

        Event::listen('speculation_settings.after_save', static function () use ($app): void {
            if ($app->has(Cache::class)) {
                $cache = $app->make(Cache::class);
                if ($cache instanceof Cache) {
                    $cache->purgeAll();
                }
            }
        }, priority: 10);
    }

    /**
     * Returns the full list of excluded URL path patterns (core + affiliate + custom).
     *
     * @return list<string>
     */
    public function excludedPathPatterns(): array
    {
        $adminBase = '/' . trim($this->config->adminPath, '/');
        $affiliatePrefix = $this->resolveAffiliatePrefix();

        $patterns = [
            $adminBase,
            $adminBase . '/*',
            '/' . $affiliatePrefix . '/*',
            '/_hb/*',
            '/api/*',
            '/newsletter/*',
            '/og/*',
            '/comments*',
            '/contact*',
            '/install.php',
            '/*.md',
            '/*.xml',
            '/llms.txt',
            '/robots.txt',
            '/feed*',
        ];

        if ($affiliatePrefix !== AffiliateManager::DEFAULT_PREFIX) {
            $patterns[] = '/' . AffiliateManager::DEFAULT_PREFIX . '/*';
        }

        foreach ($this->customExcludePaths as $custom) {
            if (!in_array($custom, $patterns, true)) {
                $patterns[] = $custom;
            }
        }

        return $patterns;
    }

    /**
     * Builds the Speculation Rules JSON structure according to current configuration.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function buildRules(): array
    {
        $and = [
            ['href_matches' => '/*'],
        ];

        foreach ($this->excludedPathPatterns() as $pattern) {
            $and[] = ['not' => ['href_matches' => $pattern]];
        }

        $and[] = ['not' => ['selector_matches' => self::EXCLUDED_SELECTORS]];

        $where = ['and' => $and];
        $eagerness = $this->eagerness;

        return match ($this->mode) {
            'prefetch' => [
                'prefetch' => [
                    [
                        'where' => $where,
                        'eagerness' => $eagerness,
                    ],
                ],
            ],
            'both' => [
                'prerender' => [
                    [
                        'where' => $where,
                        'eagerness' => $eagerness,
                    ],
                ],
                'prefetch' => [
                    [
                        'where' => $where,
                        'eagerness' => 'conservative',
                    ],
                ],
            ],
            default => [
                'prerender' => [
                    [
                        'where' => $where,
                        'eagerness' => $eagerness,
                    ],
                ],
            ],
        };
    }

    /**
     * Encodes the Speculation Rules payload into safe JSON.
     */
    public function renderJson(bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        $json = json_encode($this->buildRules(), $flags);

        return is_string($json) ? $json : '{}';
    }

    /**
     * Renders the `<script type="speculationrules">` HTML tag (or empty string when disabled).
     */
    public function renderScriptTag(): string
    {
        if (!$this->isEnabled) {
            return '';
        }

        return '<script type="speculationrules">' . $this->renderJson(false) . '</script>';
    }

    /**
     * Deterministic CSP SHA-256 source hash for the active speculationrules JSON payload.
     */
    public function scriptHash(): ?string
    {
        if (!$this->isEnabled) {
            return null;
        }

        return "'sha256-" . base64_encode(hash('sha256', $this->renderJson(false), true)) . "'";
    }

    /**
     * Returns structured settings summary for the Admin Panel & JSON API.
     *
     * @return array{
     *     enabled: bool,
     *     mode: string,
     *     eagerness: string,
     *     exclude_paths: string,
     *     excluded_patterns: list<string>
     * }
     */
    public function settingsSummary(): array
    {
        return [
            'enabled' => $this->isEnabled,
            'mode' => $this->mode,
            'eagerness' => $this->eagerness,
            'exclude_paths' => implode("\n", $this->customExcludePaths),
            'excluded_patterns' => $this->excludedPathPatterns(),
        ];
    }

    /**
     * Validates and persists Speculation Rules settings to the `settings` table.
     *
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $enabled = !empty($input['speculation_enabled']) && (string) $input['speculation_enabled'] !== '0' ? '1' : '0';

        $modeRaw = strtolower(trim((string) ($input['speculation_mode'] ?? 'prerender')));
        $mode = in_array($modeRaw, self::ALLOWED_MODES, true) ? $modeRaw : 'prerender';

        $eagernessRaw = strtolower(trim((string) ($input['speculation_eagerness'] ?? 'moderate')));
        $eagerness = in_array($eagernessRaw, self::ALLOWED_EAGERNESS, true) ? $eagernessRaw : 'moderate';

        $customPaths = self::parseExcludePaths((string) ($input['speculation_exclude_paths'] ?? ''));

        $pairs = [
            'speculation_enabled' => $enabled,
            'speculation_mode' => $mode,
            'speculation_eagerness' => $eagerness,
            'speculation_exclude_paths' => implode("\n", $customPaths),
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
        Event::dispatch('speculation_settings.after_save', $this->settingsSummary());
    }

    public function resetCache(): void
    {
        $this->settingsCache = null;
    }

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @return list<string>
     */
    private static function parseExcludePaths(string $raw): array
    {
        $lines = preg_split('/\r?\n/', $raw) ?: [];
        $clean = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (!str_starts_with($trimmed, '/')) {
                $trimmed = '/' . ltrim($trimmed, '/');
            }
            // Strip any characters that could break URL pattern matching or HTML/JSON context
            $sanitized = preg_replace('/[^a-zA-Z0-9\/_\-.*?=]/', '', $trimmed) ?? '';
            if ($sanitized !== '' && $sanitized !== '/' && !in_array($sanitized, $clean, true)) {
                $clean[] = $sanitized;
            }
        }

        return array_slice($clean, 0, 50);
    }

    private function resolveAffiliatePrefix(): string
    {
        try {
            $val = $this->db->table('settings')
                ->where('setting_key', 'affiliate_prefix')
                ->value('setting_value');
            if (is_string($val)) {
                $clean = preg_replace('/[^a-z0-9\-_]/', '', strtolower(trim($val, "/ \t\r\n"))) ?? '';
                if ($clean !== '') {
                    return $clean;
                }
            }
        } catch (Throwable) {
            // Fall back to default affiliate prefix during early bootstrap.
        }

        return AffiliateManager::DEFAULT_PREFIX;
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
                ->where('setting_key', 'LIKE', 'speculation_%')
                ->get();

            foreach ($rows as $row) {
                $k = (string) ($row['setting_key'] ?? '');
                if ($k !== '' && array_key_exists('setting_value', $row) && $row['setting_value'] !== null) {
                    $loaded[$k] = (string) $row['setting_value'];
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to defaults if table doesn't exist yet.
        }

        $this->settingsCache = $loaded;

        return $this->settingsCache;
    }
}
