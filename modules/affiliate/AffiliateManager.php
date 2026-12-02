<?php

declare(strict_types=1);

namespace Modules\Affiliate;

use Core\App;
use Core\Cache;
use Core\Config;
use Core\Database;
use Core\Event;
use Core\Request;
use Core\Response;
use Core\Security\SafeHttpClient;
use Core\Security\SafetyFlags;
use Core\Support\Slugger;
use InvalidArgumentException;
use Throwable;

/**
 * Affiliate Link Cloaking & Click Tracking Engine (`modules/affiliate`) — v2.0 Faz 5.2:
 *  - Cloaked `/go/{slug}` redirector (302 / 307 / 301) with `X-Robots-Tag: noindex, nofollow` & `no-store`
 *  - Atomic PDO click counter with optional bot filtering
 *  - Automatic HTML5 DOM `rel="sponsored nofollow noopener"` injection & optional raw-URL auto-cloaking
 *  - Full MySQL 8+ & SQLite 3 portable CRUD over `affiliate_links` + `settings`
 */
final class AffiliateManager
{
    public const string DEFAULT_PREFIX = 'go';

    private const array RESERVED_PREFIXES = [
        'api', 'assets', 'theme-assets', 'uploads', 'comments', 'cache', 'storage',
        'sitemap', 'robots', 'llms', 'install', 'tr', 'en', 'de', 'fr', 'es', 'ar',
    ];

    private const array BOT_SIGNATURES = [
        'bot', 'crawler', 'spider', 'slurp', 'bingpreview', 'facebookexternalhit',
        'gptbot', 'claudebot', 'perplexitybot', 'bytespider', 'ahrefs', 'semrush',
        'mj12bot', 'dotbot', 'curl/', 'wget/', 'python-requests', 'headlesschrome',
        'lighthouse', 'pagespeed', 'uptime',
    ];

    private const array DEFAULT_SETTINGS = [
        'affiliate_enabled' => '1',
        'affiliate_prefix' => self::DEFAULT_PREFIX,
        'affiliate_redirect_code' => '302',
        'affiliate_open_new_tab' => '1',
        'affiliate_auto_cloak_urls' => '0',
        'affiliate_ignore_bots' => '1',
        'affiliate_disclosure_enabled' => '0',
        'affiliate_disclosure_text' => 'Bu yazıda satış ortaklığı (affiliate) bağlantıları bulunabilir; ek ücret ödemeden sitemize destek olabilirsiniz.',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    /** @var array<string, string>|null Lazy target_url => slug cache when auto-cloaking is active */
    private ?array $targetUrlMapCache = null;

    private readonly AffiliateLinkEnhancer $enhancer;

    public bool $isEnabled {
        get => $this->setting('affiliate_enabled', '1') === '1';
    }

    public string $prefix {
        get {
            $raw = strtolower(trim($this->setting('affiliate_prefix', self::DEFAULT_PREFIX), " \t\n\r/"));
            if ($raw === '' || preg_match('/^[a-z][a-z0-9\-]{1,20}$/', $raw) !== 1) {
                return self::DEFAULT_PREFIX;
            }

            return $raw;
        }
    }

    public AffiliateRedirectCode $redirectCode {
        get => AffiliateRedirectCode::fromInt((int) $this->setting('affiliate_redirect_code', '302'));
    }

    public bool $openNewTab {
        get => $this->setting('affiliate_open_new_tab', '1') === '1';
    }

    public bool $autoCloakUrls {
        get => $this->setting('affiliate_auto_cloak_urls', '0') === '1';
    }

    public bool $ignoreBots {
        get => $this->setting('affiliate_ignore_bots', '1') === '1';
    }

    public bool $disclosureEnabled {
        get => $this->setting('affiliate_disclosure_enabled', '0') === '1';
    }

    public string $disclosureText {
        get => trim($this->setting('affiliate_disclosure_text', self::DEFAULT_SETTINGS['affiliate_disclosure_text']));
    }

    public string $siteUrl {
        get => rtrim($this->config->string('app.url', ''), '/');
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?AffiliateLinkEnhancer $enhancer = null,
    ) {
        $this->enhancer = $enhancer ?? new AffiliateLinkEnhancer();
    }

    // ========================================================================
    // 1. CRUD Operations (`affiliate_links`)
    // ========================================================================

    /**
     * Lists affiliate links with optional search, sorting, and pagination.
     *
     * @return array{items: list<AffiliateLink>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function list(
        ?string $search = null,
        string $sort = 'clicks',
        int $page = 1,
        int $perPage = 25,
    ): array {
        $query = $this->db->table('affiliate_links');

        $cleanSearch = trim((string) $search);
        if ($cleanSearch !== '') {
            $like = '%' . $cleanSearch . '%';
            $query->where('slug', 'LIKE', $like)
                ->orWhere('target_url', 'LIKE', $like);
        }

        match (strtolower(trim($sort))) {
            'newest' => $query->orderBy('created_at', 'DESC')->orderBy('id', 'DESC'),
            'slug' => $query->orderBy('slug', 'ASC'),
            default => $query->orderBy('clicks', 'DESC')->orderBy('id', 'DESC'),
        };

        $paged = $query->paginate(max(1, $page), max(1, min(100, $perPage)));
        $prefix = $this->prefix;

        return [
            'items' => array_map(
                static fn(array $row): AffiliateLink => AffiliateLink::fromRow($row, $prefix),
                $paged['items'],
            ),
            'total' => $paged['total'],
            'per_page' => $paged['per_page'],
            'current_page' => $paged['current_page'],
            'last_page' => $paged['last_page'],
        ];
    }

    /**
     * @return list<AffiliateLink>
     */
    public function all(): array
    {
        $rows = $this->db->table('affiliate_links')
            ->orderBy('clicks', 'DESC')
            ->orderBy('id', 'DESC')
            ->get();

        $prefix = $this->prefix;

        return array_map(static fn(array $row): AffiliateLink => AffiliateLink::fromRow($row, $prefix), $rows);
    }

    public function findById(int $id): ?AffiliateLink
    {
        if ($id <= 0) {
            return null;
        }

        $row = $this->db->table('affiliate_links')
            ->where('id', $id)
            ->first();

        return $row !== null ? AffiliateLink::fromRow($row, $this->prefix) : null;
    }

    public function findBySlug(string $slug): ?AffiliateLink
    {
        $clean = strtolower(trim($slug));
        if ($clean === '' || preg_match('/^[a-z0-9\-_]{1,120}$/', $clean) !== 1) {
            return null;
        }

        $row = $this->db->table('affiliate_links')
            ->where('slug', $clean)
            ->first();

        return $row !== null ? AffiliateLink::fromRow($row, $this->prefix) : null;
    }

    /**
     * Creates a new cloaked affiliate link and returns its primary key.
     */
    public function create(string $slug, string $targetUrl): int
    {
        $cleanSlug = $this->normalizeAndValidateSlug($slug);
        $cleanUrl = $this->validateTargetUrl($targetUrl);

        if ($this->findBySlug($cleanSlug) !== null) {
            throw new InvalidArgumentException(sprintf('"/%s/%s" kısa yolu zaten kullanımda.', $this->prefix, $cleanSlug));
        }

        $id = $this->db->insert('affiliate_links', [
            'slug' => $cleanSlug,
            'target_url' => $cleanUrl,
            'clicks' => 0,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $this->resetRuntimeCache();
        $created = $this->findById($id);
        Event::dispatch('affiliate.after_save', $created?->toArray($this->siteUrl) ?? ['id' => $id, 'slug' => $cleanSlug]);

        return $id;
    }

    /**
     * Updates an existing affiliate link's slug and target URL.
     */
    public function update(int $id, string $slug, string $targetUrl): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $cleanSlug = $this->normalizeAndValidateSlug($slug);
        $cleanUrl = $this->validateTargetUrl($targetUrl);

        $conflict = $this->db->table('affiliate_links')
            ->where('slug', $cleanSlug)
            ->where('id', '!=', $id)
            ->first();

        if ($conflict !== null) {
            throw new InvalidArgumentException(sprintf('"/%s/%s" kısa yolu başka bir linkte kullanımda.', $this->prefix, $cleanSlug));
        }

        $this->db->table('affiliate_links')
            ->where('id', $id)
            ->update([
                'slug' => $cleanSlug,
                'target_url' => $cleanUrl,
            ]);

        $this->resetRuntimeCache();
        $updated = $this->findById($id);
        Event::dispatch('affiliate.after_save', $updated?->toArray($this->siteUrl) ?? ['id' => $id, 'slug' => $cleanSlug]);

        return true;
    }

    /**
     * Resets the click counter for a single affiliate link to 0.
     */
    public function resetClicks(int $id): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $this->db->table('affiliate_links')
            ->where('id', $id)
            ->update(['clicks' => 0]);

        return true;
    }

    public function delete(int $id): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $affected = $this->db->table('affiliate_links')
            ->where('id', $id)
            ->delete();

        $this->resetRuntimeCache();
        if ($affected > 0) {
            Event::dispatch('affiliate.after_delete', $existing->toArray($this->siteUrl));
            return true;
        }

        return false;
    }

    /**
     * @return array{total_links: int, total_clicks: int, top_link: ?AffiliateLink}
     */
    public function stats(): array
    {
        $agg = $this->db->fetchOne(
            'SELECT COUNT(*) AS total_links, COALESCE(SUM(clicks), 0) AS total_clicks FROM '
            . $this->db->quoteIdentifier('affiliate_links'),
        );

        $topRow = $this->db->table('affiliate_links')
            ->orderBy('clicks', 'DESC')
            ->orderBy('id', 'ASC')
            ->first();

        return [
            'total_links' => (int) ($agg['total_links'] ?? 0),
            'total_clicks' => (int) ($agg['total_clicks'] ?? 0),
            'top_link' => $topRow !== null ? AffiliateLink::fromRow($topRow, $this->prefix) : null,
        ];
    }

    // ========================================================================
    // 2. Public `/go/{slug}` Redirect & Atomic Click Counter
    // ========================================================================

    /**
     * Resolves a cloaked affiliate slug, atomically increments its click counter
     * (filtering automated bots if enabled), and returns an uncached SEO-safe redirect Response.
     */
    public function resolveAndTrack(string $slug, Request $request): ?Response
    {
        if (!$this->isEnabled) {
            return null;
        }

        $link = $this->findBySlug($slug);
        if ($link === null) {
            return null;
        }

        $shouldCount = !($this->ignoreBots && $this->isBot($request->userAgent));
        if ($shouldCount) {
            $this->db->execute(
                'UPDATE ' . $this->db->quoteIdentifier('affiliate_links')
                . ' SET clicks = clicks + 1 WHERE id = ?',
                [$link->id],
            );
        }

        Event::dispatch('affiliate.clicked', $link->toArray($this->siteUrl), $shouldCount);

        return Response::redirect($link->targetUrl, $this->redirectCode->toHttpStatus())
            ->withNoCache()
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    public function isBot(string $userAgent): bool
    {
        $lower = strtolower(trim($userAgent));
        if ($lower === '') {
            return false;
        }

        foreach (self::BOT_SIGNATURES as $sig) {
            if (str_contains($lower, $sig)) {
                return true;
            }
        }

        return false;
    }

    // ========================================================================
    // 3. Automatic `rel="sponsored nofollow"` & Auto-Cloaking Filter
    // ========================================================================

    /**
     * Enhances `/go/{slug}` links (and optionally raw target URLs) in rendered article HTML
     * with `rel="sponsored nofollow noopener"` and optional `target="_blank"`.
     */
    public function enhanceHtml(string $html): string
    {
        if (!$this->isEnabled || trim($html) === '') {
            return $html;
        }

        $siteHost = strtolower((string) (parse_url($this->siteUrl, PHP_URL_HOST) ?: ''));
        $targetMap = $this->autoCloakUrls ? $this->loadTargetUrlMap() : [];

        $out = $this->enhancer->enhance(
            html: $html,
            prefix: $this->prefix,
            siteHost: $siteHost,
            openNewTab: $this->openNewTab,
            autoCloakUrls: $this->autoCloakUrls,
            targetUrlToSlug: $targetMap,
        );

        if (
            $this->disclosureEnabled
            && $this->disclosureText !== ''
            && !str_contains($out, 'hb-affiliate-disclosure')
            && (str_contains($out, 'rel="sponsored') || str_contains($out, '/' . $this->prefix . '/'))
        ) {
            $box = '<aside class="hb-affiliate-disclosure" role="note">'
                . Response::escape($this->disclosureText)
                . "</aside>\n";
            $out = $box . $out;
        }

        return $out;
    }

    /**
     * Exports all affiliate links as a formula-injection-safe RFC 4180 CSV string.
     */
    public function exportCsv(): string
    {
        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            return '';
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['id', 'slug', 'cloaked_url', 'target_url', 'clicks', 'created_at'], ',', '"', '\\');

        $neutralize = static function (string $val): string {
            if ($val !== '' && in_array($val[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                return "'" . $val;
            }

            return $val;
        };

        $siteUrl = $this->siteUrl;
        foreach ($this->all() as $link) {
            fputcsv($handle, [
                (string) $link->id,
                $neutralize($link->slug),
                $neutralize($link->fullCloakedUrl($siteUrl)),
                $neutralize($link->targetUrl),
                (string) $link->clicks,
                $neutralize($link->createdAt),
            ], ',', '"', '\\');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    public const string HEALTH_REPORT_SETTING = 'affiliate_health_report';

    /**
     * Checks affiliate target URLs via HEAD (falling back to GET on 405/501) using SafeHttpClient.
     * Synchronous: use only for small lists and tests; the admin screen runs `AffiliateHealthJob`.
     *
     * @param ?callable(string): array{status?: int, error?: ?string} $httpTransport
     * @return array{ok: bool, blocked: bool, checked: int, healthy: int, broken: list<array{id: int, slug: string, target_url: string, status: int, error: string}>}
     */
    public function checkTargetsHealth(int $limit = 25, ?callable $httpTransport = null): array
    {
        $batch = $this->checkHealthBatch(0, max(1, min(100, $limit)), $httpTransport);

        return [
            'ok' => !$batch['blocked'],
            'blocked' => $batch['blocked'],
            'checked' => $batch['checked'],
            'healthy' => $batch['healthy'],
            'broken' => $batch['broken'],
        ];
    }

    /**
     * Checks up to `$maxLinks` links with id > `$afterId` (id order), stopping early when
     * `$shouldStop()` returns true. Lets a queue job spread a long scan over many steps; the id
     * cursor stays correct even if links are added or deleted between steps.
     *
     * @param ?callable(string): array{status?: int, error?: ?string} $httpTransport
     * @param ?callable(): bool $shouldStop
     * @return array{blocked: bool, total: int, last_id: int, done: bool, checked: int, healthy: int, broken: list<array{id: int, slug: string, target_url: string, status: int, error: string}>}
     */
    public function checkHealthBatch(int $afterId, int $maxLinks, ?callable $httpTransport = null, ?callable $shouldStop = null): array
    {
        $all = $this->all();
        usort($all, static fn(AffiliateLink $a, AffiliateLink $b): int => $a->id <=> $b->id);
        $total = count($all);
        $pending = array_values(array_filter($all, static fn(AffiliateLink $l): bool => $l->id > $afterId));

        if ($httpTransport === null && !SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return ['blocked' => true, 'total' => $total, 'last_id' => $afterId, 'done' => true, 'checked' => 0, 'healthy' => 0, 'broken' => []];
        }

        $client = $httpTransport === null ? new SafeHttpClient($this->config) : null;
        $checked = 0;
        $healthy = 0;
        $broken = [];
        $lastId = $afterId;
        $batch = array_slice($pending, 0, max(1, $maxLinks));

        foreach ($batch as $link) {
            if ($checked > 0 && $shouldStop !== null && $shouldStop()) {
                break;
            }
            $lastId = $link->id;
            $checked++;
            $problem = $this->checkLink($link, $client, $httpTransport);
            if ($problem === null) {
                $healthy++;
            } else {
                $broken[] = $problem;
            }
        }

        return [
            'blocked' => false,
            'total' => $total,
            'last_id' => $lastId,
            'done' => $checked >= count($pending),
            'checked' => $checked,
            'healthy' => $healthy,
            'broken' => $broken,
        ];
    }

    /**
     * @param array{checked: int, healthy: int, broken: list<array<string, mixed>>, total?: int, blocked?: bool} $report
     */
    public function saveHealthReport(array $report, ?int $now = null): void
    {
        $payload = [
            'finished_at' => gmdate('Y-m-d H:i:s', $now ?? time()),
            'checked' => (int) $report['checked'],
            'healthy' => (int) $report['healthy'],
            'total' => (int) ($report['total'] ?? $report['checked']),
            'blocked' => (bool) ($report['blocked'] ?? false),
            'broken' => array_values(array_slice($report['broken'], 0, 200)),
        ];

        $this->db->table('settings')->upsert(
            [
                'setting_key' => self::HEALTH_REPORT_SETTING,
                'setting_value' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    /**
     * @return array{finished_at: string, checked: int, healthy: int, total: int, blocked: bool, broken: list<array<string, mixed>>}|null
     */
    public function lastHealthReport(): ?array
    {
        try {
            $raw = $this->db->table('settings')->where('setting_key', self::HEALTH_REPORT_SETTING)->value('setting_value');
        } catch (Throwable) {
            return null;
        }
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return null;
        }

        return [
            'finished_at' => (string) ($data['finished_at'] ?? ''),
            'checked' => (int) ($data['checked'] ?? 0),
            'healthy' => (int) ($data['healthy'] ?? 0),
            'total' => (int) ($data['total'] ?? 0),
            'blocked' => (bool) ($data['blocked'] ?? false),
            'broken' => is_array($data['broken'] ?? null) ? array_values($data['broken']) : [],
        ];
    }

    /**
     * @param ?callable(string): array{status?: int, error?: ?string} $httpTransport
     * @return array{id: int, slug: string, target_url: string, status: int, error: string}|null null when healthy
     */
    private function checkLink(AffiliateLink $link, ?SafeHttpClient $client, ?callable $httpTransport): ?array
    {
        $status = 0;
        $err = '';

        try {
            if ($httpTransport !== null) {
                $res = $httpTransport($link->targetUrl);
                $status = (int) ($res['status'] ?? 0);
                $err = trim((string) ($res['error'] ?? ''));
            } elseif ($client !== null) {
                $res = $client->request([
                    'url' => $link->targetUrl,
                    'method' => 'HEAD',
                    'timeout' => 5,
                    'max_redirects' => 2,
                ]);
                $status = $res->statusCode;
                if ($status === 405 || $status === 501) {
                    $status = $client->request([
                        'url' => $link->targetUrl,
                        'method' => 'GET',
                        'timeout' => 5,
                        'max_bytes' => 32768,
                        'max_redirects' => 2,
                    ])->statusCode;
                }
            }
        } catch (Throwable $t) {
            $err = $t->getMessage();
        }

        if ($err === '' && $status >= 200 && $status < 400) {
            return null;
        }

        return [
            'id' => $link->id,
            'slug' => $link->slug,
            'target_url' => $link->targetUrl,
            'status' => $status,
            'error' => $err !== '' ? $err : ($status > 0 ? 'HTTP ' . $status : 'Bağlantı başarısız'),
        ];
    }

    // ========================================================================
    // 4. Settings Management (`settings` table)
    // ========================================================================

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @return array{
     *     affiliate_enabled: bool,
     *     affiliate_prefix: string,
     *     affiliate_redirect_code: int,
     *     affiliate_open_new_tab: bool,
     *     affiliate_auto_cloak_urls: bool,
     *     affiliate_ignore_bots: bool
     * }
     */
    public function settingsSummary(): array
    {
        return [
            'affiliate_enabled' => $this->isEnabled,
            'affiliate_prefix' => $this->prefix,
            'affiliate_redirect_code' => $this->redirectCode->value,
            'affiliate_open_new_tab' => $this->openNewTab,
            'affiliate_auto_cloak_urls' => $this->autoCloakUrls,
            'affiliate_ignore_bots' => $this->ignoreBots,
            'affiliate_disclosure_enabled' => $this->disclosureEnabled,
            'affiliate_disclosure_text' => $this->disclosureText,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $enabled = !empty($input['affiliate_enabled']) && (string) $input['affiliate_enabled'] !== '0' ? '1' : '0';
        $prefix = $this->validatePrefix((string) ($input['affiliate_prefix'] ?? $this->prefix));
        $redirectCode = (string) AffiliateRedirectCode::fromInt((int) ($input['affiliate_redirect_code'] ?? 302))->value;
        $openNewTab = !empty($input['affiliate_open_new_tab']) && (string) $input['affiliate_open_new_tab'] !== '0' ? '1' : '0';
        $autoCloak = !empty($input['affiliate_auto_cloak_urls']) && (string) $input['affiliate_auto_cloak_urls'] !== '0' ? '1' : '0';
        $ignoreBots = !empty($input['affiliate_ignore_bots']) && (string) $input['affiliate_ignore_bots'] !== '0' ? '1' : '0';
        $disclosureEnabled = !empty($input['affiliate_disclosure_enabled']) && (string) $input['affiliate_disclosure_enabled'] !== '0' ? '1' : '0';
        $disclosureText = mb_substr(trim((string) ($input['affiliate_disclosure_text'] ?? $this->disclosureText)), 0, 500);

        $pairs = [
            'affiliate_enabled' => $enabled,
            'affiliate_prefix' => $prefix,
            'affiliate_redirect_code' => $redirectCode,
            'affiliate_open_new_tab' => $openNewTab,
            'affiliate_auto_cloak_urls' => $autoCloak,
            'affiliate_ignore_bots' => $ignoreBots,
            'affiliate_disclosure_enabled' => $disclosureEnabled,
            'affiliate_disclosure_text' => $disclosureText !== '' ? $disclosureText : self::DEFAULT_SETTINGS['affiliate_disclosure_text'],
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
        $this->resetRuntimeCache();
        Event::dispatch('affiliate_settings.after_save', $pairs);
    }

    // ========================================================================
    // 5. Core Event & Cache Integration
    // ========================================================================

    public function registerHooks(App $app): void
    {
        Event::filter('content.render', function (string $html): string {
            return $this->enhanceHtml($html);
        }, priority: 15);

        $purgePages = static function () use ($app): void {
            if (!$app->has(Cache::class)) {
                return;
            }
            $cache = $app->make(Cache::class);
            if ($cache instanceof Cache) {
                $cache->purgeAll();
            }
        };

        Event::listen('affiliate.after_save', function () use ($purgePages): void {
            if ($this->autoCloakUrls) {
                $purgePages();
            }
        }, priority: 10);

        Event::listen('affiliate.after_delete', function () use ($purgePages): void {
            if ($this->autoCloakUrls) {
                $purgePages();
            }
        }, priority: 10);

        Event::listen('affiliate_settings.after_save', $purgePages, priority: 10);
    }

    public function resetRuntimeCache(): void
    {
        $this->targetUrlMapCache = null;
    }

    // ========================================================================
    // Internal Validation & Loading Helpers
    // ========================================================================

    private function normalizeAndValidateSlug(string $rawSlug): string
    {
        $trimmed = trim($rawSlug, " \t\n\r/");
        if ($trimmed === '') {
            throw new InvalidArgumentException('Kısa yol (slug) boş olamaz.');
        }

        // Preserve underscores while normalizing Turkish characters & whitespace via Slugger
        $withPlaceholder = str_replace('_', 'hbunderscore', $trimmed);
        $slugified = Slugger::slugify($withPlaceholder, '', 120);
        $normalized = str_replace('hbunderscore', '_', $slugified);
        $normalized = trim(preg_replace('/[^a-z0-9\-_]+/', '-', strtolower($normalized)) ?? '', '-_');
        $normalized = substr($normalized, 0, 120);

        if ($normalized === '' || preg_match('/^[a-z0-9][a-z0-9\-_]{0,119}$/', $normalized) !== 1) {
            throw new InvalidArgumentException('Geçersiz kısa yol. Yalnızca harf, rakam, tire (-) ve alt çizgi (_) kullanın.');
        }

        return $normalized;
    }

    private function validateTargetUrl(string $rawUrl): string
    {
        $cleaned = trim(str_replace(["\0", "\r", "\n"], '', $rawUrl));
        if ($cleaned === '') {
            throw new InvalidArgumentException('Hedef URL boş olamaz.');
        }

        if (mb_strlen($cleaned) > 2000) {
            throw new InvalidArgumentException('Hedef URL en fazla 2000 karakter olabilir.');
        }

        if (filter_var($cleaned, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Geçerli bir hedef URL girin (örn. https://ornek.com/urun).');
        }

        $scheme = strtolower((string) (parse_url($cleaned, PHP_URL_SCHEME) ?: ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Hedef URL yalnızca http:// veya https:// protokolünü kullanabilir.');
        }

        return $cleaned;
    }

    private function validatePrefix(string $rawPrefix): string
    {
        $clean = strtolower(trim($rawPrefix, " \t\n\r/"));
        if ($clean === '') {
            return self::DEFAULT_PREFIX;
        }

        if (preg_match('/^[a-z][a-z0-9\-]{1,20}$/', $clean) !== 1) {
            throw new InvalidArgumentException('Yönlendirme öneki 2-21 karakter arası küçük harf, rakam veya tire olmalıdır (örn. go, out, git).');
        }

        $adminSeg = trim(strtolower($this->config->adminPath), '/');
        if ($clean === $adminSeg || in_array($clean, self::RESERVED_PREFIXES, true)) {
            throw new InvalidArgumentException(sprintf('"/%s" öneki sistem tarafından ayrılmıştır; farklı bir önek seçin.', $clean));
        }

        return $clean;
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
                ->where('setting_key', 'LIKE', 'affiliate_%')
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

    /**
     * @return array<string, string>
     */
    private function loadTargetUrlMap(): array
    {
        if ($this->targetUrlMapCache !== null) {
            return $this->targetUrlMapCache;
        }

        $map = [];
        foreach ($this->all() as $link) {
            $key = AffiliateLinkEnhancer::normalizeLookupUrl($link->targetUrl);
            if ($key !== '' && !isset($map[$key])) {
                $map[$key] = $link->slug;
            }
        }

        $this->targetUrlMapCache = $map;

        return $this->targetUrlMapCache;
    }
}
