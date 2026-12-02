<?php

declare(strict_types=1);

namespace Modules\Ads;

use Core\App;
use Core\Cache;
use Core\Config;
use Core\Database;
use Core\Event;
use Core\Request;
use Core\Response;
use InvalidArgumentException;
use Throwable;

/**
 * Smart Ad Manager (`modules/ads`) — v2.0 Faz 5.1:
 *  - CRUD over `ad_slots` (PDO Prepared Statements, MySQL 8+ & SQLite 3 compatible)
 *  - DOM/HTML5-safe N-th paragraph ad injection (`after_paragraph`), `before_content`, `after_content`, and `sidebar`
 *  - Device-segmented delivery (`all`, `desktop`, `mobile`) supporting both:
 *      1. `server` mode: UA + `Sec-CH-UA-Mobile` Client Hint filtering (mobile never downloads desktop ad scripts)
 *      2. `responsive` mode: CSS media-query visibility for 100% shared zero-PHP static HTML caching
 *  - Automatic Event & Cache invalidation hooks
 */
final class AdManager
{
    public const string DELIVERY_SERVER = 'server';

    public const string DELIVERY_RESPONSIVE = 'responsive';

    private const array DEFAULT_SETTINGS = [
        'ads_enabled' => '1',
        'ads_label' => 'Reklam',
        // Responsive (CSS) delivery keeps pages cacheable; server mode makes every page with a
        // device-specific slot uncacheable (Vary: User-Agent).
        'ads_delivery_mode' => self::DELIVERY_RESPONSIVE,
        'ads_on_pages' => '0',
        'ads_min_paragraphs' => '1',
        'ads_excluded_slugs' => '',
        'ads_head_code' => '',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    /** @var list<AdSlot>|null */
    private ?array $activeSlotsCache = null;

    private readonly HtmlParagraphInjector $injector;

    public bool $isEnabled {
        get => $this->setting('ads_enabled', '1') === '1';
    }

    public string $adLabel {
        get => trim($this->setting('ads_label', 'Reklam'));
    }

    public string $deliveryMode {
        get {
            $mode = strtolower(trim($this->setting('ads_delivery_mode', self::DELIVERY_RESPONSIVE)));

            return in_array($mode, [self::DELIVERY_SERVER, self::DELIVERY_RESPONSIVE], true)
                ? $mode
                : self::DELIVERY_RESPONSIVE;
        }
    }

    public bool $showOnPages {
        get => $this->setting('ads_on_pages', '0') === '1';
    }

    public int $minParagraphs {
        get => max(1, min(50, (int) $this->setting('ads_min_paragraphs', '1')));
    }

    /** @var list<string> */
    public array $excludedSlugs {
        get {
            $raw = trim($this->setting('ads_excluded_slugs', ''));
            if ($raw === '') {
                return [];
            }
            $parts = preg_split('/[\s,;]+/', strtolower($raw)) ?: [];

            return array_values(array_unique(array_filter(
                array_map(static fn(string $s): string => trim($s, " \t\n\r/"), $parts),
                static fn(string $s): bool => $s !== '',
            )));
        }
    }

    public string $headCode {
        get => trim($this->setting('ads_head_code', ''));
    }

    /**
     * Checks whether ads should be suppressed on a given post/page slug or category slug list.
     *
     * @param list<string> $categorySlugs
     */
    public function isExcluded(string $postSlug = '', array $categorySlugs = []): bool
    {
        $excluded = $this->excludedSlugs;
        if ($excluded === []) {
            return false;
        }

        $normPost = strtolower(trim($postSlug, " \t\n\r/"));
        if ($normPost !== '' && in_array($normPost, $excluded, true)) {
            return true;
        }

        foreach ($categorySlugs as $catSlug) {
            $normCat = strtolower(trim((string) $catSlug, " \t\n\r/"));
            if ($normCat !== '' && in_array($normCat, $excluded, true)) {
                return true;
            }
        }

        return false;
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?HtmlParagraphInjector $injector = null,
    ) {
        $this->injector = $injector ?? new HtmlParagraphInjector();
    }

    // ========================================================================
    // 1. CRUD Operations (`ad_slots`)
    // ========================================================================

    /**
     * Lists all ad slots (active and inactive) ordered by position and paragraph index.
     *
     * @return list<AdSlot>
     */
    public function all(?AdPosition $position = null, ?AdDevice $device = null, ?bool $onlyActive = null): array
    {
        $query = $this->db->table('ad_slots');

        if ($position !== null) {
            $query->where('position', $position->value);
        }
        if ($device !== null) {
            $query->where('device', $device->value);
        }
        if ($onlyActive !== null) {
            $query->where('is_active', $onlyActive ? 1 : 0);
        }

        $rows = $query
            ->orderBy('position', 'ASC')
            ->orderBy('paragraph_index', 'ASC')
            ->orderBy('id', 'ASC')
            ->get();

        return array_map(static fn(array $row): AdSlot => AdSlot::fromRow($row), $rows);
    }

    /**
     * Returns cached active ad slots, optionally filtered by position and visitor device.
     *
     * @return list<AdSlot>
     */
    public function activeSlots(?AdPosition $position = null, ?AdDevice $visitorDevice = null): array
    {
        if ($this->activeSlotsCache === null) {
            $this->activeSlotsCache = $this->all(onlyActive: true);
        }

        $result = [];
        foreach ($this->activeSlotsCache as $slot) {
            if ($position !== null && $slot->position !== $position) {
                continue;
            }
            if ($visitorDevice !== null && !$slot->matchesDevice($visitorDevice)) {
                continue;
            }
            $result[] = $slot;
        }

        return $result;
    }

    public function findById(int $id): ?AdSlot
    {
        if ($id <= 0) {
            return null;
        }

        $row = $this->db->table('ad_slots')
            ->where('id', $id)
            ->first();

        return $row !== null ? AdSlot::fromRow($row) : null;
    }

    /**
     * Creates a new ad slot after strict validation and returns its new ID.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $payload = $this->validateSlotPayload($data);
        $id = $this->db->insert('ad_slots', $payload);
        $this->resetRuntimeCache();

        $created = $this->findById($id);
        Event::dispatch('ad_slot.after_save', $created?->toArray() ?? array_merge(['id' => $id], $payload));

        return $id;
    }

    /**
     * Updates an existing ad slot.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $payload = $this->validateSlotPayload($data);
        $this->db->table('ad_slots')
            ->where('id', $id)
            ->update($payload);

        $this->resetRuntimeCache();
        $updated = $this->findById($id);
        Event::dispatch('ad_slot.after_save', $updated?->toArray() ?? array_merge(['id' => $id], $payload));

        return true;
    }

    /**
     * Toggles the `is_active` state of an ad slot and returns the new boolean state (or null if missing).
     */
    public function toggleActive(int $id): ?bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return null;
        }

        $nextActive = !$existing->isActive;
        $this->db->table('ad_slots')
            ->where('id', $id)
            ->update(['is_active' => $nextActive ? 1 : 0]);

        $this->resetRuntimeCache();
        $updated = $this->findById($id);
        Event::dispatch('ad_slot.after_save', $updated?->toArray() ?? ['id' => $id, 'is_active' => $nextActive]);

        return $nextActive;
    }

    public function delete(int $id): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $affected = $this->db->table('ad_slots')
            ->where('id', $id)
            ->delete();

        $this->resetRuntimeCache();
        if ($affected > 0) {
            Event::dispatch('ad_slot.after_delete', $existing->toArray());
            return true;
        }

        return false;
    }

    /**
     * Returns summary counters for the Admin Panel.
     *
     * @return array{
     *     total: int,
     *     active: int,
     *     inactive: int,
     *     desktop_only: int,
     *     mobile_only: int,
     *     after_paragraph: int,
     *     sidebar: int
     * }
     */
    public function stats(): array
    {
        $slots = $this->all();
        $stats = [
            'total' => count($slots),
            'active' => 0,
            'inactive' => 0,
            'desktop_only' => 0,
            'mobile_only' => 0,
            'after_paragraph' => 0,
            'sidebar' => 0,
        ];

        foreach ($slots as $slot) {
            if ($slot->isActive) {
                $stats['active']++;
            } else {
                $stats['inactive']++;
            }
            if ($slot->device === AdDevice::DESKTOP) {
                $stats['desktop_only']++;
            } elseif ($slot->device === AdDevice::MOBILE) {
                $stats['mobile_only']++;
            }
            if ($slot->position === AdPosition::AFTER_PARAGRAPH) {
                $stats['after_paragraph']++;
            } elseif ($slot->position === AdPosition::SIDEBAR) {
                $stats['sidebar']++;
            }
        }

        return $stats;
    }

    // ========================================================================
    // 2. Module Settings (`settings` table)
    // ========================================================================

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @return array{
     *     ads_enabled: bool,
     *     ads_label: string,
     *     ads_delivery_mode: string,
     *     ads_on_pages: bool,
     *     ads_min_paragraphs: int
     * }
     */
    public function settingsSummary(): array
    {
        return [
            'ads_enabled' => $this->isEnabled,
            'ads_label' => $this->adLabel,
            'ads_delivery_mode' => $this->deliveryMode,
            'ads_on_pages' => $this->showOnPages,
            'ads_min_paragraphs' => $this->minParagraphs,
            'ads_excluded_slugs' => $this->setting('ads_excluded_slugs', ''),
            'ads_head_code' => $this->headCode,
        ];
    }

    /**
     * Persists validated ads module settings in a MySQL & SQLite portable way.
     *
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $enabled = !empty($input['ads_enabled']) && (string) $input['ads_enabled'] !== '0' ? '1' : '0';
        $label = mb_substr(trim((string) ($input['ads_label'] ?? 'Reklam')), 0, 40);
        $rawMode = strtolower(trim((string) ($input['ads_delivery_mode'] ?? self::DELIVERY_SERVER)));
        $mode = in_array($rawMode, [self::DELIVERY_SERVER, self::DELIVERY_RESPONSIVE], true)
            ? $rawMode
            : self::DELIVERY_SERVER;
        $onPages = !empty($input['ads_on_pages']) && (string) $input['ads_on_pages'] !== '0' ? '1' : '0';
        $minParagraphs = (string) max(1, min(50, (int) ($input['ads_min_paragraphs'] ?? 1)));
        $excludedSlugs = mb_substr(trim((string) ($input['ads_excluded_slugs'] ?? '')), 0, 2000);
        $headCode = mb_substr(trim((string) ($input['ads_head_code'] ?? '')), 0, 10000);

        $pairs = [
            'ads_enabled' => $enabled,
            'ads_label' => $label,
            'ads_delivery_mode' => $mode,
            'ads_on_pages' => $onPages,
            'ads_min_paragraphs' => $minParagraphs,
            'ads_excluded_slugs' => $excludedSlugs,
            'ads_head_code' => $headCode,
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
        Event::dispatch('ad_settings.after_save', $pairs);
    }

    // ========================================================================
    // 3. Device Detection & Cache Vary Inspection
    // ========================================================================

    /**
     * Detects whether the incoming HTTP Request originates from a mobile or desktop device.
     */
    public function detectDevice(Request $request): AdDevice
    {
        return $this->detectDeviceFromHeaders(
            $request->userAgent,
            $request->header('sec-ch-ua-mobile'),
        );
    }

    /**
     * Detects mobile vs desktop from `Sec-CH-UA-Mobile` Client Hint and `User-Agent`.
     * Tablets (iPad, non-mobile Android) are classified as desktop viewports (>= 768px).
     */
    public function detectDeviceFromHeaders(string $userAgent, ?string $secChUaMobile = null): AdDevice
    {
        if ($secChUaMobile !== null) {
            $hint = trim($secChUaMobile);
            if ($hint === '?1') {
                return AdDevice::MOBILE;
            }
            if ($hint === '?0') {
                return AdDevice::DESKTOP;
            }
        }

        $ua = strtolower(trim($userAgent));
        if ($ua === '') {
            return AdDevice::DESKTOP;
        }

        // Explicitly treat iPad / desktop tablets as desktop
        if (str_contains($ua, 'ipad') || str_contains($ua, 'tablet')) {
            return AdDevice::DESKTOP;
        }

        // Android tablets omit "Mobile" in UA; Android phones include both "Android" and "Mobile"
        if (str_contains($ua, 'android')) {
            return str_contains($ua, 'mobile') ? AdDevice::MOBILE : AdDevice::DESKTOP;
        }

        if (preg_match('/iphone|ipod|windows phone|iemobile|opera mini|opera mobi|blackberry|bb10|webos|mobile|fennec|palm/i', $ua) === 1) {
            return AdDevice::MOBILE;
        }

        return AdDevice::DESKTOP;
    }

    /**
     * Indicates whether HTTP responses should include `Vary: User-Agent, Sec-CH-UA-Mobile`
     * because server-side device segmentation has active desktop-only or mobile-only slots.
     */
    public function shouldVaryByDevice(?AdPosition $onlyPosition = null): bool
    {
        if (!$this->isEnabled || $this->deliveryMode !== self::DELIVERY_SERVER) {
            return false;
        }

        foreach ($this->activeSlots($onlyPosition) as $slot) {
            if ($slot->isDeviceSpecific) {
                return true;
            }
        }

        return false;
    }

    // ========================================================================
    // 4. Content & Sidebar Ad Injection / Rendering
    // ========================================================================

    /**
     * Injects active `before_content`, `after_paragraph`, and `after_content` slots into article HTML.
     */
    public function injectContentAds(
        string $html,
        ?AdDevice $visitorDevice = null,
        string $postType = 'post',
        bool $forceEnable = false,
        ?string $overrideDeliveryMode = null,
    ): string {
        if (trim($html) === '') {
            return $html;
        }

        if (!$forceEnable && !$this->isEnabled) {
            return $html;
        }

        if (!$forceEnable && strtolower($postType) === 'page' && !$this->showOnPages) {
            return $html;
        }

        $effectiveMode = $overrideDeliveryMode ?? $this->deliveryMode;
        $deviceFilter = $effectiveMode === self::DELIVERY_RESPONSIVE
            ? AdDevice::ALL
            : ($visitorDevice ?? AdDevice::DESKTOP);

        $matchingSlots = $this->activeSlots(null, $deviceFilter);
        if ($matchingSlots === []) {
            return $html;
        }

        $beforeBlocks = [];
        $afterBlocks = [];
        /** @var array<int, list<string>> $paragraphBlocks */
        $paragraphBlocks = [];

        foreach ($matchingSlots as $slot) {
            match ($slot->position) {
                AdPosition::BEFORE_CONTENT => $beforeBlocks[] = $this->renderSlot($slot),
                AdPosition::AFTER_CONTENT => $afterBlocks[] = $this->renderSlot($slot),
                AdPosition::AFTER_PARAGRAPH => $slot->paragraphIndex !== null
                    ? ($paragraphBlocks[$slot->paragraphIndex][] = $this->renderSlot($slot))
                    : null,
                AdPosition::SIDEBAR => null,
            };
        }

        $result = $html;

        if ($paragraphBlocks !== []) {
            $paragraphCount = $this->injector->countParagraphs($result);
            if ($paragraphCount >= $this->minParagraphs) {
                $result = $this->injector->injectAfterParagraphs($result, $paragraphBlocks);
            }
        }

        if ($beforeBlocks !== []) {
            $result = implode("\n", $beforeBlocks) . "\n" . $result;
        }

        if ($afterBlocks !== []) {
            $result = $result . "\n" . implode("\n", $afterBlocks);
        }

        return $result;
    }

    /**
     * Renders all active `sidebar` ad slots for the given visitor device.
     */
    public function renderSidebar(
        ?AdDevice $visitorDevice = null,
        bool $forceEnable = false,
        ?string $overrideDeliveryMode = null,
    ): string {
        if (!$forceEnable && !$this->isEnabled) {
            return '';
        }

        $effectiveMode = $overrideDeliveryMode ?? $this->deliveryMode;
        $deviceFilter = $effectiveMode === self::DELIVERY_RESPONSIVE
            ? AdDevice::ALL
            : ($visitorDevice ?? AdDevice::DESKTOP);

        $slots = $this->activeSlots(AdPosition::SIDEBAR, $deviceFilter);
        if ($slots === []) {
            return '';
        }

        $rendered = array_map(fn(AdSlot $slot): string => $this->renderSlot($slot), $slots);
        $ariaLabel = Response::escape($this->adLabel !== '' ? $this->adLabel : 'Reklam Alanı');

        return '<aside class="hb-ad-sidebar" aria-label="' . $ariaLabel . '">'
            . "\n" . implode("\n", $rendered) . "\n"
            . '</aside>';
    }

    /**
     * Wraps an individual ad slot in a semantic, accessible, device-tagged container.
     */
    public function renderSlot(AdSlot $slot): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $label = $this->adLabel;
        $ariaLabel = $label !== '' ? $label . ': ' . $slot->name : $slot->name;

        $classes = sprintf(
            'hb-ad-slot hb-ad-pos-%s hb-ad-device-%s',
            $slot->position->value,
            $slot->device->value,
        );

        $labelHtml = $label !== ''
            ? '<span class="hb-ad-label">' . $e($label) . '</span>'
            : '';

        return sprintf(
            '<aside class="%s" data-ad-slot="%d" data-ad-position="%s" data-ad-device="%s" aria-label="%s">%s<div class="hb-ad-body">%s</div></aside>',
            $e($classes),
            $slot->id,
            $e($slot->position->value),
            $e($slot->device->value),
            $e($ariaLabel),
            $labelHtml,
            $slot->htmlCode,
        );
    }

    /**
     * Counts top-level paragraphs in rendered HTML (helpful for diagnostics & admin preview).
     */
    public function countParagraphs(string $html): int
    {
        return $this->injector->countParagraphs($html);
    }

    // ========================================================================
    // 5. Core Event & Cache Lifecycle Integration
    // ========================================================================

    /**
     * Hooks into `content.render` filter (priority 20) and automatic cache purging on ad changes.
     */
    public function registerHooks(App $app): void
    {
        Event::filter('content.render', function (
            string $html,
            string $format = 'markdown',
            array $tocItems = [],
            array $context = [],
        ) use ($app): string {
            if (($context['inject_ads'] ?? false) !== true) {
                return $html;
            }

            $postSlug = (string) ($context['post_slug'] ?? '');
            /** @var list<string> $catSlugs */
            $catSlugs = is_array($context['category_slugs'] ?? null) ? $context['category_slugs'] : [];
            if ($this->isExcluded($postSlug, $catSlugs)) {
                return $html;
            }

            $device = $context['device'] ?? null;
            if (is_string($device)) {
                $device = AdDevice::fromString($device);
            } elseif (!$device instanceof AdDevice) {
                $device = ($app->has(Request::class) && ($req = $app->make(Request::class)) instanceof Request)
                    ? $this->detectDevice($req)
                    : AdDevice::DESKTOP;
            }

            $postType = is_string($context['post_type'] ?? null) ? $context['post_type'] : 'post';

            return $this->injectContentAds($html, $device, $postType);
        }, priority: 20);

        Event::filter('theme.head', function (mixed $headHtml): string {
            $base = is_string($headHtml) ? $headHtml : '';
            if (!$this->isEnabled || $this->headCode === '') {
                return $base;
            }

            return $base . "\n" . $this->headCode;
        }, priority: 20);

        Event::filter('security.csp_sources', function (mixed $sources): mixed {
            if (!is_array($sources)) {
                return $sources;
            }
            foreach ($this->cspSources() as $directive => $list) {
                $sources[$directive] = array_values(array_unique(array_merge(
                    is_array($sources[$directive] ?? null) ? $sources[$directive] : [],
                    $list,
                )));
            }

            return $sources;
        }, priority: 20);

        $purgePages = static function () use ($app): void {
            if (!$app->has(Cache::class)) {
                return;
            }
            $cache = $app->make(Cache::class);
            if ($cache instanceof Cache) {
                $cache->purgeAll();
            }
        };

        Event::listen('ad_slot.after_save', $purgePages, priority: 10);
        Event::listen('ad_slot.after_delete', $purgePages, priority: 10);
        Event::listen('ad_settings.after_save', $purgePages, priority: 10);
    }

    /**
     * Hosts that AdSense / Auto-Ads load further scripts, frames and beacons from. Added only
     * when the entered ad code is actually an AdSense tag.
     */
    private const array ADSENSE_HOSTS = [
        'https://pagead2.googlesyndication.com',
        'https://*.googlesyndication.com',
        'https://*.doubleclick.net',
        'https://*.googleadservices.com',
        'https://*.google.com',
        'https://*.adtrafficquality.google',
        'https://www.googletagservices.com',
        'https://fundingchoicesmessages.google.com',
    ];

    /**
     * Content-Security-Policy sources needed by the active ad code (head code + active slots).
     *
     * The public CSP has no nonce (pages are cached), so an admin-entered `<script>` only runs
     * if its origin (external) or SHA-256 hash (inline) is in `script-src`.
     *
     * @return array{script-src: list<string>, frame-src: list<string>, connect-src: list<string>}
     */
    public function cspSources(): array
    {
        $out = ['script-src' => [], 'frame-src' => [], 'connect-src' => []];
        if (!$this->isEnabled) {
            return $out;
        }

        $html = $this->headCode;
        try {
            foreach ($this->activeSlots() as $slot) {
                $html .= "\n" . $slot->htmlCode;
            }
        } catch (Throwable) {
            // Missing table before migration: head code alone still counts.
        }
        if (trim($html) === '') {
            return $out;
        }

        $add = static function (string $directive, string $source) use (&$out): void {
            if (!in_array($source, $out[$directive], true)) {
                $out[$directive][] = $source;
            }
        };

        if (preg_match_all('~<script\b([^>]*)>(.*?)</script\s*>~is', $html, $scripts, PREG_SET_ORDER) > 0) {
            foreach ($scripts as $m) {
                $attrs = $m[1];
                $body = $m[2];
                if (preg_match('~\bsrc\s*=\s*["\']?([^"\'\s>]+)~i', $attrs, $src) === 1) {
                    $origin = self::httpsOrigin($src[1]);
                    if ($origin !== null) {
                        $add('script-src', $origin);
                    }
                    continue;
                }
                if (preg_match('~\btype\s*=\s*["\']?application/(ld\+)?json~i', $attrs) === 1) {
                    continue; // data blocks are not executed, CSP does not apply
                }
                if (trim($body) !== '') {
                    $add('script-src', "'sha256-" . base64_encode(hash('sha256', $body, true)) . "'");
                }
            }
        }

        if (preg_match_all('~<iframe\b[^>]*\bsrc\s*=\s*["\']?([^"\'\s>]+)~i', $html, $frames) > 0) {
            foreach ($frames[1] as $url) {
                $origin = self::httpsOrigin($url);
                if ($origin !== null) {
                    $add('frame-src', $origin);
                }
            }
        }

        if (preg_match('~adsbygoogle|googlesyndication\.com~i', $html) === 1) {
            foreach (self::ADSENSE_HOSTS as $host) {
                $add('script-src', $host);
                $add('frame-src', $host);
                $add('connect-src', $host);
            }
        }

        return $out;
    }

    /**
     * `https://host[:port]` for an absolute or protocol-relative https URL, null otherwise
     * (plain http would be mixed content on an https site).
     */
    private static function httpsOrigin(string $url): ?string
    {
        $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || !isset($parts['host'])) {
            return null;
        }
        $origin = 'https://' . strtolower((string) $parts['host']);
        if (isset($parts['port'])) {
            $origin .= ':' . (int) $parts['port'];
        }

        return $origin;
    }

    public function resetRuntimeCache(): void
    {
        $this->activeSlotsCache = null;
    }

    // ========================================================================
    // Internal Helpers
    // ========================================================================

    /**
     * @param array<string, mixed> $data
     * @return array{
     *     name: string,
     *     position: string,
     *     paragraph_index: ?int,
     *     device: string,
     *     html_code: string,
     *     is_active: int
     * }
     */
    private function validateSlotPayload(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Reklam slotu adı 1 ile 100 karakter arasında olmalıdır.');
        }

        $position = AdPosition::tryFromString((string) ($data['position'] ?? ''));
        if ($position === null) {
            throw new InvalidArgumentException('Geçersiz reklam konumu seçildi.');
        }

        $paragraphIndex = null;
        if ($position->requiresParagraphIndex()) {
            $rawIdx = $data['paragraph_index'] ?? null;
            if (!is_numeric($rawIdx)) {
                throw new InvalidArgumentException('Paragraf sonrası reklamlar için geçerli bir paragraf numarası (1-255) girilmelidir.');
            }
            $idx = (int) $rawIdx;
            if ($idx < 1 || $idx > 255) {
                throw new InvalidArgumentException('Paragraf numarası 1 ile 255 arasında olmalıdır.');
            }
            $paragraphIndex = $idx;
        }

        $device = AdDevice::tryFromString((string) ($data['device'] ?? 'all'));
        if ($device === null) {
            throw new InvalidArgumentException('Geçersiz hedef cihaz seçildi.');
        }

        $htmlCode = trim((string) ($data['html_code'] ?? ''));
        if ($htmlCode === '') {
            throw new InvalidArgumentException('Reklam HTML/JS kodu boş olamaz.');
        }

        $rawActive = $data['is_active'] ?? 1;
        $isActive = (is_bool($rawActive) ? $rawActive : ((string) $rawActive !== '0' && (string) $rawActive !== '')) ? 1 : 0;

        return [
            'name' => $name,
            'position' => $position->value,
            'paragraph_index' => $paragraphIndex,
            'device' => $device->value,
            'html_code' => $htmlCode,
            'is_active' => $isActive,
        ];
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
                ->where('setting_key', 'LIKE', 'ads_%')
                ->get();

            foreach ($rows as $row) {
                $k = (string) ($row['setting_key'] ?? '');
                if ($k !== '' && array_key_exists('setting_value', $row) && $row['setting_value'] !== null) {
                    $loaded[$k] = (string) $row['setting_value'];
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to defaults if DB/table is unavailable during early bootstrap.
        }

        $this->settingsCache = $loaded;

        return $this->settingsCache;
    }
}
