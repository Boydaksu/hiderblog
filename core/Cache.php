<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Security\SafetyFlags;
use Core\Support\FilesystemProbe;
use FilesystemIterator;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Dual-layer zero-dependency Cache Engine:
 *  1. Static HTML Page Cache (storage/cache/pages + optional public/cache/pages .htaccess zero-PHP mirror)
 *  2. JSON Fragment / Key-Value Cache (storage/cache/fragments)
 *  3. Native LiteSpeed Cache (X-LiteSpeed-Cache-Control, X-LiteSpeed-Tag, X-LiteSpeed-Purge)
 */
final class Cache
{
    public private(set) string $storageCacheDir;

    public private(set) string $pagesDir;

    public private(set) string $fragmentsDir;

    public private(set) string $publicPagesDir;

    public private(set) string $adminPath;

    public private(set) string $sessionCookieName;

    public bool $isEnabled {
        get => $this->config->bool('cache.enabled', true);
    }

    public bool $isLiteSpeedEnabled {
        get => $this->config->bool('cache.litespeed_enabled', true);
    }

    public int $defaultPageTtl {
        get => max(60, $this->config->int('cache.page_ttl', 3600));
    }

    public int $liteSpeedTtl {
        get => max(60, $this->config->int('cache.litespeed_ttl', 3600));
    }

    public bool $publicMirrorEnabled {
        get => SafetyFlags::fromConfig($this->config)->publicMirrorEnabled();
    }

    private ?string $themeFingerprint = null;

    /**
     * Fingerprint of every file under themes/ (path, size, mtime). Cached pages carry it, so
     * editing or replacing theme files invalidates them without a manual purge.
     */
    private function themeFingerprint(): string
    {
        if ($this->themeFingerprint !== null) {
            return $this->themeFingerprint;
        }

        $dir = rtrim(str_replace('\\', '/', $this->config->string('paths.themes', $this->config->basePath . '/themes')), '/');
        $parts = [];
        if (is_dir($dir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $parts[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($dir)) . ':' . $file->getSize() . ':' . $file->getMTime();
                }
            }
        }
        sort($parts);

        return $this->themeFingerprint = substr(hash('sha256', implode("\n", $parts)), 0, 16);
    }

    /** @var list<string> Pending X-LiteSpeed-Purge tags queued during the current request */
    private array $pendingPurgeTags = [];

    public function __construct(
        private readonly Config $config,
    ) {
        $this->storageCacheDir = rtrim(
            str_replace('\\', '/', $config->string('paths.cache', $config->basePath . '/storage/cache')),
            '/',
        );
        $this->pagesDir = $this->storageCacheDir . '/pages';
        $this->fragmentsDir = $this->storageCacheDir . '/fragments';

        $publicRoot = rtrim(
            str_replace('\\', '/', $config->string('paths.public', $config->basePath . '/public')),
            '/',
        );
        $this->publicPagesDir = $publicRoot . '/cache/pages';
        $this->adminPath = $config->adminPath;
        $this->sessionCookieName = $config->string('session.name', 'hb_session');
    }

    // ========================================================================
    // 1. Fragment / Key-Value Cache (JSON, safe without unserialize)
    // ========================================================================

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->isEnabled) {
            return $default;
        }

        $file = $this->fragmentPath($key);
        if (!FilesystemProbe::isReadableFile($file)) {
            return $default;
        }

        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return $default;
        }

        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            @unlink($file);
            return $default;
        }

        if (!is_array($decoded)) {
            @unlink($file);
            return $default;
        }

        $expiresAt = (int) ($decoded['expires_at'] ?? 0);
        if ($expiresAt > 0 && $expiresAt <= time()) {
            @unlink($file);
            return $default;
        }

        return array_key_exists('value', $decoded) ? $decoded['value'] : $default;
    }

    public function has(string $key): bool
    {
        $sentinel = new \stdClass();

        return $this->get($key, $sentinel) !== $sentinel;
    }

    /**
     * @param list<string> $tags
     */
    public function set(string $key, mixed $value, int $ttl = 3600, array $tags = []): bool
    {
        if (!$this->isEnabled) {
            return false;
        }

        $this->ensureDir($this->fragmentsDir);
        $payload = [
            'key' => $key,
            'expires_at' => $ttl > 0 ? time() + $ttl : 0,
            'tags' => array_values(array_unique($tags)),
            'value' => $value,
        ];

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return false;
        }

        return $this->atomicWrite($this->fragmentPath($key), $encoded);
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @param list<string> $tags
     * @return T
     */
    public function remember(string $key, int $ttl, callable $callback, array $tags = []): mixed
    {
        $sentinel = new \stdClass();
        $cached = $this->get($key, $sentinel);
        if ($cached !== $sentinel) {
            return $cached;
        }

        $value = $callback();
        $this->set($key, $value, $ttl, $tags);

        return $value;
    }

    public function forget(string $key): bool
    {
        $file = $this->fragmentPath($key);

        return is_file($file) && @unlink($file);
    }

    /**
     * Purges all fragment cache entries tagged with any of the given tags.
     *
     * @param list<string> $tags
     */
    public function purgeFragmentTags(array $tags): int
    {
        if ($tags === [] || !is_dir($this->fragmentsDir)) {
            return 0;
        }

        $removed = 0;
        $files = glob($this->fragmentsDir . '/*.json') ?: [];

        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            if (!is_string($raw)) {
                continue;
            }
            $decoded = json_decode($raw, true);
            $entryTags = is_array($decoded['tags'] ?? null) ? $decoded['tags'] : [];
            if (array_intersect($tags, $entryTags) !== [] && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    public function flushFragments(): int
    {
        if (!is_dir($this->fragmentsDir)) {
            return 0;
        }

        $removed = 0;
        foreach (glob($this->fragmentsDir . '/*.json') ?: [] as $file) {
            if (@unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    // ========================================================================
    // 2. Static HTML Page Cache + Apache/LiteSpeed .htaccess Zero-PHP Mirror
    // ========================================================================

    /**
     * Single CachePolicy decision gate evaluating request eligibility for PHP static HTML cache.
     *
     * @return array{cacheable: bool, reason: string}
     */
    public function evaluateRequestPolicy(Request $request): array
    {
        if (!$this->isEnabled) {
            return ['cacheable' => false, 'reason' => 'cache_disabled'];
        }

        if (!$request->isMethod(HttpMethod::GET)) {
            return ['cacheable' => false, 'reason' => 'non_get_method'];
        }

        if ($request->query !== [] && self::pageNumber($request) === null) {
            return ['cacheable' => false, 'reason' => 'query_string_present'];
        }

        if (trim((string) ($request->header('authorization') ?? '')) !== '') {
            return ['cacheable' => false, 'reason' => 'authorization_header_present'];
        }

        if (
            $request->cookie($this->sessionCookieName) !== null
            || $request->cookie('hb_nocache') !== null
            || $request->cookie('hb_lead_unlock') !== null
            || $request->cookie('hb_member_unlock') !== null
            || $request->cookie(MaintenanceMode::PREVIEW_COOKIE_NAME) !== null
            || $request->queryParam(MaintenanceMode::PREVIEW_QUERY_PARAM) !== null
        ) {
            return ['cacheable' => false, 'reason' => 'auth_or_preview_cookie_present'];
        }

        if ($request->wantsMarkdown || $request->wantsJson) {
            return ['cacheable' => false, 'reason' => 'non_html_negotiation'];
        }

        $accept = strtolower(trim((string) ($request->header('accept') ?? '')));
        if (
            $accept !== ''
            && !str_contains($accept, 'text/html')
            && !str_contains($accept, 'application/xhtml+xml')
            && !str_contains($accept, '*/*')
        ) {
            return ['cacheable' => false, 'reason' => 'accept_excludes_html'];
        }

        $path = $request->path;
        if (
            $path === $this->adminPath
            || str_starts_with($path, $this->adminPath . '/')
            || $path === '/install.php'
            || $path === '/public/install.php'
            || str_starts_with($path, '/api/')
            || str_starts_with($path, '/go/')
            || str_starts_with($path, '/_hb/')
            || str_starts_with($path, '/og/')
            || str_starts_with($path, '/newsletter/')
        ) {
            return ['cacheable' => false, 'reason' => 'dynamic_or_privileged_path'];
        }

        if (!$this->isHostCacheable($request)) {
            return ['cacheable' => false, 'reason' => 'unconfigured_host'];
        }

        if ($this->cacheKeyRelativePath($request) === null) {
            return ['cacheable' => false, 'reason' => 'invalid_path_segments'];
        }

        return ['cacheable' => true, 'reason' => 'ok'];
    }

    /**
     * Determines whether an incoming request is eligible for static HTML page cache lookup.
     */
    public function isRequestCacheable(Request $request): bool
    {
        return $this->evaluateRequestPolicy($request)['cacheable'];
    }

    /**
     * Determines whether a rendered HTTP Response can be safely persisted to the static HTML page cache.
     */
    public function isResponseCacheable(Request $request, Response $response): bool
    {
        if (!$this->isRequestCacheable($request)) {
            return false;
        }

        if ($response->statusCode !== HttpStatus::OK->value) {
            return false;
        }

        if ($response->cookies !== []) {
            return false;
        }

        $contentType = strtolower($response->header('Content-Type') ?? '');
        if (!str_contains($contentType, 'text/html')) {
            return false;
        }

        $cacheControl = strtolower($response->header('Cache-Control') ?? '');
        if (
            str_contains($cacheControl, 'no-store')
            || str_contains($cacheControl, 'no-cache')
            || str_contains($cacheControl, 'private')
        ) {
            return false;
        }

        $lsControl = strtolower($response->header('X-LiteSpeed-Cache-Control') ?? '');
        if (str_contains($lsControl, 'no-cache') || str_contains($lsControl, 'private')) {
            return false;
        }

        // Prevent single-file static cache poisoning when responses vary by visitor device, cookie, or auth
        $vary = strtolower($response->header('Vary') ?? '');
        if (
            str_contains($vary, 'user-agent')
            || str_contains($vary, 'sec-ch-ua-mobile')
            || str_contains($vary, 'cookie')
            || str_contains($vary, 'authorization')
        ) {
            return false;
        }

        return $response->body !== '';
    }

    /**
     * Attempts to serve a cached static HTML page from storage/cache/pages/ (host & TLS partitioned).
     * Supports conditional ETag 304 Not Modified responses and enforces strict TTL & host/scheme parity.
     */
    public function servePage(Request $request): ?Response
    {
        if (!$this->isRequestCacheable($request)) {
            return null;
        }

        $rel = $this->cacheKeyRelativePath($request);
        if ($rel === null) {
            return null;
        }

        $htmlFile = $this->pagesDir . '/' . $rel;
        $metaFile = $htmlFile . '.meta.json';

        if (!is_file($htmlFile) || !is_file($metaFile)) {
            return null;
        }

        $metaRaw = @file_get_contents($metaFile);
        $meta = is_string($metaRaw) ? json_decode($metaRaw, true) : null;
        if (!is_array($meta)) {
            @unlink($htmlFile);
            @unlink($metaFile);
            return null;
        }

        $expiresAt = (int) ($meta['expires_at'] ?? 0);
        if ($expiresAt > 0 && $expiresAt <= time()) {
            @unlink($htmlFile);
            @unlink($metaFile);
            return null;
        }

        // Strict Host + Scheme isolation: fail-closed on missing or mismatched host or http/https metadata
        $metaHost = strtolower((string) ($meta['host'] ?? ''));
        $metaScheme = strtolower((string) ($meta['scheme'] ?? ''));
        $effectiveHost = $this->effectiveCacheHost($request);
        if (
            $metaHost === ''
            || $metaScheme === ''
            || $metaHost !== $effectiveHost
            || $metaScheme !== strtolower($request->scheme)
        ) {
            @unlink($htmlFile);
            @unlink($metaFile);
            return null;
        }

        // A page rendered with older theme files would reference stale CSS: treat it as a miss.
        if (($meta['build'] ?? '') !== $this->themeFingerprint()) {
            @unlink($htmlFile);
            @unlink($metaFile);
            return null;
        }

        $etag = (string) ($meta['etag'] ?? '');
        $metaVary = is_string($meta['vary'] ?? null) ? trim($meta['vary']) : '';
        $ttlRemaining = $expiresAt > 0 ? max(1, $expiresAt - time()) : $this->defaultPageTtl;
        /** @var list<string> $tags */
        $tags = is_array($meta['tags'] ?? null) ? array_values(array_filter($meta['tags'], 'is_string')) : [];

        // Conditional GET (ETag -> 304 Not Modified)
        $ifNoneMatch = trim($request->header('if-none-match') ?? '');
        if ($etag !== '' && $ifNoneMatch !== '' && trim($ifNoneMatch, '"W/ ') === trim($etag, '"W/ ')) {
            $res304 = (new Response('', HttpStatus::NOT_MODIFIED))
                ->withETag($etag)
                ->withHeader('Cache-Control', 'public, max-age=0, s-maxage=' . $ttlRemaining . ', must-revalidate')
                ->withHeader('X-Cache', 'HIT');

            if ($metaVary !== '') {
                $res304 = $res304->withHeader('Vary', $metaVary);
            }

            if ($this->isLiteSpeedEnabled) {
                $res304 = $res304->withLiteSpeedCache($ttlRemaining, $tags);
            }

            return $res304;
        }

        $html = @file_get_contents($htmlFile);
        if (!is_string($html)) {
            return null;
        }

        $response = Response::html($html, HttpStatus::OK)
            ->withHeader('X-Cache', 'HIT')
            ->withCacheControl($ttlRemaining);

        if ($metaVary !== '') {
            $response = $response->withHeader('Vary', $metaVary);
        }

        if ($etag !== '') {
            $response = $response->withETag($etag);
        }

        if ($this->isLiteSpeedEnabled) {
            $response = $response->withLiteSpeedCache($ttlRemaining, $tags);
        }

        return $response;
    }

    /**
     * Stores a rendered HTML response in storage/cache/pages/ and mirrors the pure HTML
     * into public/cache/pages/ so .htaccess serves it without waking PHP.
     *
     * @param list<string> $tags
     */
    public function storePage(Request $request, Response $response, array $tags = [], ?int $ttl = null): bool
    {
        if (!$this->publicMirrorEnabled) {
            $this->purgePublicMirror();
        }

        if (!$this->isResponseCacheable($request, $response)) {
            return false;
        }

        $rel = $this->cacheKeyRelativePath($request);
        if ($rel === null) {
            return false;
        }

        $effectiveTtl = max(60, $ttl ?? $this->defaultPageTtl);
        $existingEtag = trim((string) ($response->header('ETag') ?? ''), "\" \t");
        $etag = $existingEtag !== '' ? $existingEtag : substr(hash('sha256', $response->body), 0, 24);
        $allTags = $this->extractTags($response, $tags, $request->path);

        if ((self::pageNumber($request) ?? 1) > 1 && !self::isArchiveTagged($allTags)) {
            return false;
        }

        $htmlFile = $this->pagesDir . '/' . $rel;
        $metaFile = $htmlFile . '.meta.json';
        $this->ensureDir(dirname($htmlFile));

        $stamp = sprintf("\n<!-- HiderBlog Static Cache | %s UTC -->", gmdate('Y-m-d H:i:s'));
        $cachedHtml = $response->body . $stamp;

        $meta = [
            'path' => $request->path,
            'rel' => $rel,
            'host' => $this->effectiveCacheHost($request),
            'scheme' => strtolower($request->scheme),
            'etag' => $etag,
            'build' => $this->themeFingerprint(),
            'vary' => (string) ($response->header('Vary') ?? ''),
            'tags' => $allTags,
            'created_at' => time(),
            'expires_at' => time() + $effectiveTtl,
        ];

        $metaJson = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($metaJson)) {
            return false;
        }

        $okHtml = $this->atomicWrite($htmlFile, $cachedHtml);
        $okMeta = $this->atomicWrite($metaFile, $metaJson);

        // Mirror pure HTML into public/cache/pages/ only when explicitly enabled.
        if ($okHtml && $this->publicMirrorEnabled && $request->query === []) {
            $mirrorFile = $this->publicPagesDir . '/' . $rel;
            $this->ensureDir(dirname($mirrorFile));
            $this->atomicWrite($mirrorFile, $cachedHtml);
        }

        return $okHtml && $okMeta;
    }

    // ========================================================================
    // 3. Targeted Cache Purge & LiteSpeed X-LiteSpeed-Purge Integration
    // ========================================================================

    /**
     * Purges a single URL path from all host/scheme partitions under storage/cache/pages and public mirror.
     */
    public function purgePath(string $path): bool
    {
        $rel = $this->relativePageFile($path);
        if ($rel === null) {
            return false;
        }

        $removed = false;
        $targets = [
            $this->pagesDir . '/' . $rel,
            $this->pagesDir . '/' . $rel . '.meta.json',
            $this->publicPagesDir . '/' . $rel,
        ];

        $hostsDir = $this->pagesDir . '/_hosts';
        if (is_dir($hostsDir)) {
            foreach (glob($hostsDir . '/*', GLOB_ONLYDIR) ?: [] as $bucketDir) {
                $targets[] = $bucketDir . '/' . $rel;
                $targets[] = $bucketDir . '/' . $rel . '.meta.json';
            }
        }

        // Later pages of a listing (?page=N) are stored next to its index.html.
        $dirSuffix = substr($rel, 0, -strlen('index.html'));
        foreach ([$this->pagesDir . '/' . $dirSuffix, ...array_map(static fn(string $b): string => $b . '/' . $dirSuffix, is_dir($hostsDir) ? (glob($hostsDir . '/*', GLOB_ONLYDIR) ?: []) : [])] as $dir) {
            foreach (glob($dir . 'page-*.html*') ?: [] as $variant) {
                $targets[] = $variant;
            }
        }

        foreach ($targets as $file) {
            if (is_file($file) && @unlink($file)) {
                $removed = true;
            }
        }

        return $removed;
    }

    /**
     * Purges all static pages and fragments matching any of the given tags
     * and queues targeted X-LiteSpeed-Purge headers.
     *
     * @param list<string> $tags
     */
    private int $batchDepth = 0;

    /** @var list<string> */
    private array $batchedTags = [];

    /**
     * Runs $work with tag purges collected and applied once at the end. Every purgeTags() call
     * reads all cached pages' metadata, so a bulk action on 100 posts would otherwise scan the
     * whole page cache 100 times.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function batchPurges(callable $work): mixed
    {
        $this->batchDepth++;
        try {
            return $work();
        } finally {
            $this->batchDepth--;
            if ($this->batchDepth === 0 && $this->batchedTags !== []) {
                $tags = $this->batchedTags;
                $this->batchedTags = [];
                $this->purgeTags($tags);
            }
        }
    }

    public function purgeTags(array $tags): int
    {
        $cleanTags = array_values(array_unique(array_filter(array_map('trim', $tags), static fn(string $t): bool => $t !== '')));
        if ($cleanTags === []) {
            return 0;
        }

        if ($this->batchDepth > 0) {
            array_push($this->batchedTags, ...$cleanTags);
            return 0;
        }

        $this->queueLiteSpeedPurge($cleanTags);

        $removed = $this->purgeFragmentTags($cleanTags);

        if (!is_dir($this->pagesDir)) {
            return $removed;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->pagesDir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $fileInfo) {
            $filePath = $fileInfo->getPathname();
            if (!str_ends_with($filePath, '.meta.json')) {
                continue;
            }

            $raw = @file_get_contents($filePath);
            $meta = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($meta)) {
                continue;
            }

            $entryTags = is_array($meta['tags'] ?? null) ? $meta['tags'] : [];
            if (array_intersect($cleanTags, $entryTags) === []) {
                continue;
            }

            $path = (string) ($meta['path'] ?? '');
            if ($path !== '' && $this->purgePath($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Purges targeted cache entries for a specific post/page (exact URL, home, locale, sitemap, llms).
     *
     * @param array<string, mixed> $post
     */
    public function purgeForPost(array $post): int
    {
        $id = (int) ($post['id'] ?? 0);
        $lang = strtolower(trim((string) ($post['lang'] ?? 'tr')));
        $slug = trim((string) ($post['slug'] ?? ''));

        $count = 0;
        if ($slug !== '') {
            if ($this->purgePath('/' . $lang . '/' . $slug)) {
                $count++;
            }
            if ($this->purgePath('/' . $slug)) {
                $count++;
            }
        }
        if ($this->purgePath('/')) {
            $count++;
        }
        if ($lang !== '' && $this->purgePath('/' . $lang)) {
            $count++;
        }

        $tags = ['home', 'sitemap', 'llms', 'feed'];
        if ($id > 0) {
            $tags[] = 'post:' . $id;
        }
        if (!empty($post['series_id'])) {
            $tags[] = 'series:' . (int) $post['series_id'];
        }
        if (!empty($post['author_id'])) {
            $tags[] = 'author:' . (int) $post['author_id'];
        }
        if ($lang !== '') {
            $tags[] = 'archive:' . $lang;
        }

        return $count + $this->purgeTags($tags);
    }

    public function purgePublicMirror(): int
    {
        if (!is_dir($this->publicPagesDir)) {
            return 0;
        }

        return $this->clearDirectoryFiles($this->publicPagesDir, '.html');
    }

    /**
     * Purges ALL static HTML pages (storage + public mirror) and fragments,
     * and queues a full LiteSpeed cache purge (X-LiteSpeed-Purge: *).
     *
     * @return array{pages: int, fragments: int}
     */
    public function purgeAll(): array
    {
        $this->queueLiteSpeedPurge(['*']);

        $pages = $this->clearDirectoryFiles($this->pagesDir, '.html');
        $this->clearDirectoryFiles($this->pagesDir, '.meta.json');
        $this->purgePublicMirror();
        $fragments = $this->flushFragments();

        return [
            'pages' => $pages,
            'fragments' => $fragments,
        ];
    }

    /**
     * Queues LiteSpeed purge tags to be emitted on the next outgoing HTTP Response.
     *
     * @param list<string> $tags
     */
    public function queueLiteSpeedPurge(array $tags): void
    {
        if (!$this->isLiteSpeedEnabled) {
            return;
        }

        foreach ($tags as $tag) {
            $trimmed = trim($tag);
            if ($trimmed !== '' && !in_array($trimmed, $this->pendingPurgeTags, true)) {
                $this->pendingPurgeTags[] = $trimmed;
            }
        }
    }

    /**
     * Flushes any queued LiteSpeed purge tags onto the Response as X-LiteSpeed-Purge.
     */
    public function applyPendingPurgeHeaders(Response $response): Response
    {
        if ($this->pendingPurgeTags === [] || !$this->isLiteSpeedEnabled) {
            return $response;
        }

        $tags = in_array('*', $this->pendingPurgeTags, true) ? ['*'] : $this->pendingPurgeTags;
        $this->pendingPurgeTags = [];

        return $response->withLiteSpeedPurge($tags);
    }

    /**
     * Returns live cache storage metrics for the Admin Panel.
     *
     * @return array{enabled: bool, litespeed_enabled: bool, page_count: int, fragment_count: int, total_bytes: int}
     */
    public function stats(): array
    {
        $pageCount = 0;
        $fragmentCount = 0;
        $totalBytes = 0;

        if (is_dir($this->pagesDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->pagesDir, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $totalBytes += $file->getSize();
                if (str_ends_with($file->getFilename(), '.html')) {
                    $pageCount++;
                }
            }
        }

        if (is_dir($this->fragmentsDir)) {
            foreach (glob($this->fragmentsDir . '/*.json') ?: [] as $file) {
                $fragmentCount++;
                $totalBytes += (int) filesize($file);
            }
        }

        return [
            'enabled' => $this->isEnabled,
            'litespeed_enabled' => $this->isLiteSpeedEnabled,
            'page_count' => $pageCount,
            'fragment_count' => $fragmentCount,
            'total_bytes' => $totalBytes,
        ];
    }

    // ========================================================================
    // 4. App Middleware & Automatic Event Hooks
    // ========================================================================

    /**
     * Global App middleware providing fast-path static HTML cache serving,
     * LiteSpeed cache headers, and automatic post-mutation purge headers.
     *
     * @return callable(Request, callable(Request): Response): Response
     */
    public function pageCacheMiddleware(): callable
    {
        return function (Request $request, callable $next): Response {
            $cached = $this->servePage($request);
            if ($cached !== null) {
                return $this->applyPendingPurgeHeaders($cached);
            }

            $response = $next($request);

            if ($this->isResponseCacheable($request, $response)) {
                $tags = $this->extractTags($response, [], $request->path);
                if ((self::pageNumber($request) ?? 1) === 1 || self::isArchiveTagged($tags)) {
                    $etag = substr(hash('sha256', $response->body), 0, 24);

                    $response = $response
                        ->withHeader('X-Cache', 'MISS')
                        ->withETag($etag);

                    if (!$response->hasHeader('Cache-Control')) {
                        $response = $response->withCacheControl($this->defaultPageTtl);
                    }

                    if ($this->isLiteSpeedEnabled && !$response->hasHeader('X-LiteSpeed-Cache-Control')) {
                        $response = $response->withLiteSpeedCache($this->liteSpeedTtl, $tags);
                    }

                    $this->storePage($request, $response, $tags);
                }
            }

            return $this->applyPendingPurgeHeaders($response);
        };
    }

    /**
     * Registers targeted Event hooks to invalidate cache automatically on content mutations.
     */
    public function registerHooks(): void
    {
        Event::listen('post.after_save', function (array $post): void {
            $this->purgeForPost($post);
        }, priority: 10);

        Event::listen('post.after_delete', function (array $post): void {
            $this->purgeForPost($post);
        }, priority: 10);

        Event::listen('post.status_changed', function (array $post): void {
            $this->purgeForPost($post);
        }, priority: 10);

        Event::listen('post.reacted', function (array $payload): void {
            $postId = (int) ($payload['post_id'] ?? 0);
            if ($postId > 0) {
                $this->purgeTags(['post:' . $postId]);
            }
        }, priority: 10);

        Event::listen('post.translations_changed', function (): void {
            $this->purgeTags(['posts', 'home', 'sitemap']);
        }, priority: 10);

        Event::listen('media.after_delete', function (): void {
            $this->purgeTags(['posts', 'home', 'taxonomies', 'sitemap']);
        }, priority: 10);

        Event::listen('media.after_update', function (): void {
            $this->purgeTags(['posts', 'home', 'taxonomies']);
        }, priority: 10);

        Event::listen('taxonomy.after_save', function (): void {
            $this->purgeTags(['posts', 'home', 'taxonomies', 'sitemap', 'llms']);
        }, priority: 10);

        Event::listen('taxonomy.after_delete', function (): void {
            $this->purgeTags(['posts', 'home', 'taxonomies', 'sitemap', 'llms']);
        }, priority: 10);

        Event::listen('series.after_save', function (array $series): void {
            $tags = ['home', 'series', 'sitemap'];
            if (!empty($series['id'])) {
                $tags[] = 'series:' . (int) $series['id'];
            }
            $this->purgeTags($tags);
        }, priority: 10);

        Event::listen('series.after_delete', function (array $series): void {
            $tags = ['home', 'series', 'sitemap'];
            if (!empty($series['id'])) {
                $tags[] = 'series:' . (int) $series['id'];
            }
            $this->purgeTags($tags);
        }, priority: 10);
    }

    private function fragmentPath(string $key): string
    {
        return $this->fragmentsDir . '/' . hash('sha256', $key) . '.json';
    }

    /** Campaign/click ids added by links shared on social media; the page renders the same without them. */
    private const array TRACKING_PARAMS = ['fbclid', 'gclid', 'gbraid', 'wbraid', 'msclkid', 'dclid', 'yclid', 'twclid', 'igshid', 'mc_cid', 'mc_eid', 'ref', 'ref_src'];

    /**
     * Which listing page a cacheable query asks for: 1 when the query only holds tracking parameters
     * (or page=1), N for page=N, null when any other parameter is present (not cacheable).
     */
    private static function pageNumber(Request $request): ?int
    {
        $page = 1;
        foreach ($request->query as $key => $value) {
            $key = strtolower((string) $key);
            if ($key === 'page') {
                if (!is_string($value) || preg_match('/^[1-9][0-9]{0,4}$/', $value) !== 1) {
                    return null;
                }
                $page = (int) $value;
                if ($page > 100) {
                    return null;
                }
                continue;
            }
            if (str_starts_with($key, 'utm_') || in_array($key, self::TRACKING_PARAMS, true)) {
                continue;
            }

            return null;
        }

        return $page;
    }

    private function cacheKeyRelativePath(Request $request): ?string
    {
        $rel = $this->relativePageFile($request->path);
        if ($rel === null) {
            return null;
        }
        $page = self::pageNumber($request) ?? 1;
        if ($page > 1) {
            // Sits next to index.html, so purgePath() of the listing removes every page of it.
            $rel = substr($rel, 0, -strlen('index.html')) . 'page-' . $page . '.html';
        }

        $partition = substr(hash('sha256', $this->effectiveCacheHost($request) . '|' . strtolower($request->scheme)), 0, 16);

        return '_hosts/' . $partition . '/' . $rel;
    }

    /**
     * @param list<string> $tags
     */
    private static function isArchiveTagged(array $tags): bool
    {
        foreach ($tags as $tag) {
            if (
                $tag === 'home'
                || $tag === 'taxonomies'
                || $tag === 'series'
                || str_starts_with($tag, 'archive:')
                || str_starts_with($tag, 'author:')
                || str_starts_with($tag, 'series:')
                || str_starts_with($tag, 'category:')
                || str_starts_with($tag, 'tag:')
            ) {
                return true;
            }
        }

        return false;
    }

    private function configuredBaseHost(): string
    {
        return strtolower(trim((string) (parse_url($this->config->baseUrl, PHP_URL_HOST) ?? ''), '[]'));
    }

    private function hasAllowedHosts(): bool
    {
        foreach ($this->config->array('security.allowed_hosts', []) as $item) {
            if (is_string($item) && trim($item) !== '') {
                return true;
            }
        }

        return false;
    }

    private function isHostCacheable(Request $request): bool
    {
        if ($this->hasAllowedHosts()) {
            return true;
        }

        $baseHost = $this->configuredBaseHost();
        if ($baseHost === '') {
            return true;
        }

        $reqHost = strtolower($request->hostWithoutPort());
        if ($reqHost === $baseHost) {
            return true;
        }

        $loopback = ['127.0.0.1', 'localhost', '::1'];

        return in_array($baseHost, $loopback, true) && in_array($reqHost, $loopback, true);
    }

    private function effectiveCacheHost(Request $request): string
    {
        if ($this->hasAllowedHosts()) {
            return strtolower($request->host);
        }

        $baseHost = $this->configuredBaseHost();

        return $baseHost !== '' ? $baseHost : strtolower($request->host);
    }

    /**
     * Converts a normalized URL path into a safe relative HTML path (e.g. "/tr/yazi" -> "tr/yazi/index.html").
     */
    private function relativePageFile(string $path): ?string
    {
        $clean = trim($path);
        if ($clean === '' || $clean === '/') {
            return 'index.html';
        }

        if (str_contains($clean, '..') || str_contains($clean, "\0") || str_contains($clean, '\\')) {
            return null;
        }

        $trimmed = trim($clean, '/');
        if ($trimmed === '') {
            return 'index.html';
        }

        $segments = explode('/', $trimmed);
        foreach ($segments as $seg) {
            if ($seg === '' || preg_match('/^[a-zA-Z0-9._\-]+$/', $seg) !== 1) {
                return null;
            }
        }

        return implode('/', $segments) . '/index.html';
    }

    /**
     * @param list<string> $explicitTags
     * @return list<string>
     */
    private function extractTags(Response $response, array $explicitTags, string $path): array
    {
        $tags = $explicitTags;

        $headerTags = $response->header('X-LiteSpeed-Tag');
        if ($headerTags !== null && $headerTags !== '') {
            foreach (explode(',', $headerTags) as $t) {
                $clean = trim($t);
                if ($clean !== '') {
                    $tags[] = $clean;
                }
            }
        }

        if ($path === '/') {
            $tags[] = 'home';
        } elseif (preg_match('#^/([a-z]{2})(?:/|$)#', $path, $m) === 1) {
            $tags[] = 'lang:' . $m[1];
            if ($path === '/' . $m[1]) {
                $tags[] = 'home';
            }
        }

        return array_values(array_unique($tags));
    }

    private function atomicWrite(string $path, string $content): bool
    {
        $dir = dirname($path);
        $this->ensureDir($dir);

        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            return false;
        }

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
    }

    private function clearDirectoryFiles(string $dir, string $suffix): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $removed = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($it as $item) {
            if ($item->isFile() && str_ends_with($item->getFilename(), $suffix)) {
                if (@unlink($item->getPathname())) {
                    $removed++;
                }
            }
        }

        return $removed;
    }
}
