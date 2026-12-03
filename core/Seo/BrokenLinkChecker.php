<?php

declare(strict_types=1);

namespace Core\Seo;

use Core\Config;
use Core\Database;
use Core\Enums\PostStatus;
use Core\Event;
use Core\Security\SafeHttpClient;
use Core\Security\SafeHttpException;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use InvalidArgumentException;
use Throwable;

/**
 * Broken External Link Hunter (`v3.0 Faz 10.3`).
 *
 * Extracts external `http(s)://` links from published posts/pages, probes them with HTTP `HEAD`
 * (falling back to lightweight `Range` `GET` on 405/501), flags dead links (`404`, `410`, `5xx`,
 * or network errors), and lets editors fix or dismiss them directly from the Admin Panel.
 */
final class BrokenLinkChecker
{
    private const string SETTING_REPORT = 'seo_broken_links_report';

    private const string SETTING_IGNORED = 'seo_broken_links_ignored';

    /** @var (callable(string, string): array{status: int, error: ?string})|null */
    private mixed $httpProbe;

    private readonly SafeHttpClient $safeHttp;

    /**
     * @param (callable(string, string): array{status: int, error: ?string})|null $httpProbe Receives ($url, $method)
     */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?callable $httpProbe = null,
        ?SafeHttpClient $safeHttp = null,
    ) {
        $this->httpProbe = $httpProbe;
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
    }

    /**
     * Scans external links across published posts/pages (up to `$maxUniqueUrls` per run)
     * and persists the structured report to `settings`.
     *
     * @return array{
     *     scanned_at: string,
     *     posts_scanned: int,
     *     unique_urls_total: int,
     *     unique_urls_checked: int,
     *     broken_count: int,
     *     items: list<array<string, mixed>>
     * }
     */
    public function scanBatch(int $maxUniqueUrls = 30): array
    {
        if ($this->httpProbe === null && !SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            throw SafetyFlags::fromConfig($this->config)->exceptionFor(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                'Kırık dış bağlantı taraması devre dışı.',
            );
        }

        $siteHost = strtolower((string) (parse_url($this->resolvedSiteUrl(), PHP_URL_HOST) ?? ''));
        $ignored = array_flip($this->ignoredUrls());

        /** @var array<string, list<array{post_id: int, post_title: string, post_type: string, post_lang: string, post_slug: string}>> $urlMap */
        $urlMap = [];
        $postsScanned = 0;
        $lastId = PHP_INT_MAX;

        while (true) {
            $batch = $this->db->table('posts')
                ->select('id', 'title', 'slug', 'lang', 'type', 'content')
                ->where('status', PostStatus::PUBLISHED->value)
                ->where('id', '<', $lastId)
                ->orderBy('id', 'DESC')
                ->limit(50)
                ->get();

            if ($batch === []) {
                break;
            }

            foreach ($batch as $post) {
                $postsScanned++;
                $lastId = (int) $post['id'];
                $links = $this->extractExternalUrls((string) ($post['content'] ?? ''), $siteHost);
                foreach ($links as $url) {
                    if (isset($ignored[$url])) {
                        continue;
                    }
                    $urlMap[$url][] = [
                        'post_id' => $lastId,
                        'post_title' => (string) $post['title'],
                        'post_type' => (string) ($post['type'] ?? 'post'),
                        'post_lang' => (string) ($post['lang'] ?? $this->config->defaultLocale),
                        'post_slug' => (string) $post['slug'],
                    ];
                }
            }

            if (count($batch) < 50) {
                break;
            }
        }

        $allUrls = array_keys($urlMap);
        $toCheck = array_slice($allUrls, 0, max(1, min(150, $maxUniqueUrls)));
        $brokenItems = [];

        foreach ($toCheck as $url) {
            $probe = $this->probeUrl($url);
            if ($probe['is_broken']) {
                $occurrences = $urlMap[$url];
                $first = $occurrences[0];
                $brokenItems[] = [
                    'url' => $url,
                    'status_code' => $probe['status'],
                    'method' => $probe['method'],
                    'error' => $probe['error'],
                    'post_id' => $first['post_id'],
                    'post_title' => $first['post_title'],
                    'post_type' => $first['post_type'],
                    'post_lang' => $first['post_lang'],
                    'post_slug' => $first['post_slug'],
                    'occurrences' => $occurrences,
                    'checked_at' => gmdate('c'),
                ];
            }
        }

        $report = [
            'scanned_at' => gmdate('c'),
            'posts_scanned' => $postsScanned,
            'unique_urls_total' => count($allUrls),
            'unique_urls_checked' => count($toCheck),
            'broken_count' => count($brokenItems),
            'items' => $brokenItems,
        ];

        $this->saveReport($report);

        return $report;
    }

    /**
     * Returns the last persisted broken links report.
     *
     * @return array{
     *     scanned_at: ?string,
     *     posts_scanned: int,
     *     unique_urls_total: int,
     *     unique_urls_checked: int,
     *     broken_count: int,
     *     items: list<array<string, mixed>>
     * }
     */
    public function latestReport(): array
    {
        try {
            $raw = $this->db->table('settings')
                ->where('setting_key', self::SETTING_REPORT)
                ->value('setting_value');
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return [
                        'scanned_at' => is_string($decoded['scanned_at'] ?? null) ? $decoded['scanned_at'] : null,
                        'posts_scanned' => (int) ($decoded['posts_scanned'] ?? 0),
                        'unique_urls_total' => (int) ($decoded['unique_urls_total'] ?? 0),
                        'unique_urls_checked' => (int) ($decoded['unique_urls_checked'] ?? 0),
                        'broken_count' => (int) ($decoded['broken_count'] ?? 0),
                        'items' => is_array($decoded['items'] ?? null) ? array_values($decoded['items']) : [],
                    ];
                }
            }
        } catch (Throwable) {
            // Ignore.
        }

        return [
            'scanned_at' => null,
            'posts_scanned' => 0,
            'unique_urls_total' => 0,
            'unique_urls_checked' => 0,
            'broken_count' => 0,
            'items' => [],
        ];
    }

    /**
     * Replaces a broken external URL inside a specific post (or all matching posts) and updates the stored report.
     */
    public function replaceUrl(int $postId, string $oldUrl, string $newUrl): int
    {
        $cleanOld = trim($oldUrl);
        $cleanNew = trim($newUrl);

        if ($cleanOld === '') {
            throw new InvalidArgumentException('Değiştirilecek URL boş olamaz.');
        }

        if (
            $cleanNew === ''
            || filter_var($cleanNew, FILTER_VALIDATE_URL) === false
            || (!str_starts_with($cleanNew, 'https://') && !str_starts_with($cleanNew, 'http://'))
        ) {
            throw new InvalidArgumentException('Geçerli bir yeni hedef URL (https://...) girin.');
        }

        $qb = $this->db->table('posts')->select('id', 'content')->whereLiteralLike('content', $cleanOld);
        if ($postId > 0) {
            $qb->where('id', $postId);
        }

        $rows = $qb->get();
        $updatedPosts = 0;

        foreach ($rows as $row) {
            $pid = (int) $row['id'];
            $orig = (string) ($row['content'] ?? '');
            $replaced = str_replace($cleanOld, $cleanNew, $orig);
            if ($replaced !== $orig) {
                $this->db->table('posts')
                    ->where('id', $pid)
                    ->update([
                        'content' => $replaced,
                        'updated_at' => gmdate('Y-m-d H:i:s'),
                    ]);
                $updatedPosts++;
                $fresh = $this->db->table('posts')->where('id', $pid)->first();
                if ($fresh !== null) {
                    Event::dispatch('post.after_save', $fresh, 'broken_link_fix');
                }
            }
        }

        if ($updatedPosts > 0) {
            $this->removeUrlFromReport($cleanOld);
        }

        return $updatedPosts;
    }

    /**
     * Marks a URL as ignored so future scans won't flag it.
     */
    public function dismissUrl(string $url): void
    {
        $clean = trim($url);
        if ($clean === '') {
            return;
        }

        $ignored = $this->ignoredUrls();
        if (!in_array($clean, $ignored, true)) {
            $ignored[] = $clean;
            $this->db->table('settings')->upsert(
                [
                    'setting_key' => self::SETTING_IGNORED,
                    'setting_value' => json_encode(array_slice($ignored, -200), JSON_UNESCAPED_SLASHES) ?: '[]',
                    'autoload' => 0,
                ],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }

        $this->removeUrlFromReport($clean);
    }

    /**
     * Extracts unique external `http(s)` URLs from Markdown & HTML post content.
     *
     * @return list<string>
     */
    public function extractExternalUrls(string $content, string $siteHost = ''): array
    {
        if (trim($content) === '') {
            return [];
        }

        $candidates = [];

        // 1. HTML href="..." / href='...'
        if (preg_match_all('/href\s*=\s*["\'](https?:\/\/[^"\'\s<>]+)["\']/i', $content, $htmlMatches) > 0) {
            foreach ($htmlMatches[1] as $u) {
                $candidates[] = $u;
            }
        }

        // 2. Markdown [label](https://...)
        if (preg_match_all('/\[[^\]]*\]\((https?:\/\/[^\s\)]+)\)/i', $content, $mdMatches) > 0) {
            foreach ($mdMatches[1] as $u) {
                $candidates[] = $u;
            }
        }

        // 3. Bare URLs
        if (preg_match_all('/(?<![("\'=])(https?:\/\/[^\s<>"\'\)]+)/i', $content, $bareMatches) > 0) {
            foreach ($bareMatches[1] as $u) {
                $candidates[] = rtrim($u, '.,;:!?');
            }
        }

        $unique = [];
        foreach ($candidates as $rawUrl) {
            $url = trim(html_entity_decode($rawUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (filter_var($url, FILTER_VALIDATE_URL) === false) {
                continue;
            }
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
            if ($host === '' || ($siteHost !== '' && $host === $siteHost) || self::isDisallowedHost($host)) {
                continue;
            }
            $unique[$url] = true;
        }

        return array_keys($unique);
    }

    /**
     * Probes a URL using HTTP HEAD, falling back to Range GET if HEAD returns 405/501.
     *
     * @return array{status: int, method: string, error: ?string, is_broken: bool}
     */
    public function probeUrl(string $url): array
    {
        $res = $this->executeProbe($url, 'HEAD');
        $method = 'HEAD';

        if (in_array($res['status'], [405, 501], true)) {
            $res = $this->executeProbe($url, 'GET');
            $method = 'GET';
        }

        $status = $res['status'];
        $isBroken = $status === 0 || $status === 404 || $status === 410 || $status >= 500;

        return [
            'status' => $status,
            'method' => $method,
            'error' => $res['error'],
            'is_broken' => $isBroken,
        ];
    }

    /**
     * @return array{status: int, error: ?string}
     */
    private function executeProbe(string $url, string $method): array
    {
        if ($this->httpProbe !== null) {
            return ($this->httpProbe)($url, $method);
        }

        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return [
                'status' => 0,
                'error' => SafetyFlags::fromConfig($this->config)
                    ->exceptionFor(SafetyFlags::ALLOW_OUTBOUND_HTTP, 'URL denetimi duraklatıldı.')
                    ->getMessage(),
            ];
        }

        try {
            $resp = $this->safeHttp->request([
                'url' => $url,
                'method' => $method,
                'timeout' => 8,
                'connect_timeout' => 5,
                'max_redirects' => 4,
                'max_bytes' => $method === 'HEAD' ? 65_536 : 131_072,
                'range' => $method === 'GET' ? '0-1023' : null,
                'allowed_schemes' => ['http', 'https'],
                'allowed_ports' => [80, 443],
                'user_agent' => 'HiderBlog-LinkChecker/3.0',
            ]);

            return [
                'status' => $resp->status,
                'error' => $resp->status === 0 ? 'Bağlantı kurulamadı' : null,
            ];
        } catch (SafeHttpException $e) {
            return [
                'status' => $e->httpStatus,
                'error' => $e->getMessage(),
            ];
        }
    }

    private static function isDisallowedHost(string $host): bool
    {
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            ) === false;
        }

        return false;
    }

    private function resolvedSiteUrl(): string
    {
        try {
            $val = $this->db->table('settings')->where('setting_key', 'site_url')->value('setting_value');
            if (is_string($val) && trim($val) !== '') {
                return rtrim(trim($val), '/');
            }
        } catch (Throwable) {
            // Ignore.
        }

        return $this->config->baseUrl;
    }

    /**
     * @return list<string>
     */
    private function ignoredUrls(): array
    {
        try {
            $raw = $this->db->table('settings')->where('setting_key', self::SETTING_IGNORED)->value('setting_value');
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return array_values(array_filter($decoded, 'is_string'));
                }
            }
        } catch (Throwable) {
            // Ignore.
        }

        return [];
    }

    /**
     * @param array<string, mixed> $report
     */
    private function saveReport(array $report): void
    {
        $encoded = json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return;
        }

        $this->db->table('settings')->upsert(
            [
                'setting_key' => self::SETTING_REPORT,
                'setting_value' => $encoded,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    private function removeUrlFromReport(string $url): void
    {
        $report = $this->latestReport();
        if ($report['items'] === []) {
            return;
        }

        $filtered = array_values(array_filter(
            $report['items'],
            static fn(array $item): bool => (string) ($item['url'] ?? '') !== $url,
        ));

        $report['items'] = $filtered;
        $report['broken_count'] = count($filtered);
        $this->saveReport($report);
    }
}
