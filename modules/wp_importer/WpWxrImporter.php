<?php

declare(strict_types=1);

namespace Modules\WpImporter;

use Core\Cache;
use Core\Config;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Content\TaxonomyRepository;
use Core\Database;
use Core\Enums\PostStatus;
use Core\Enums\TaxonomyType;
use Core\Media\MediaItem;
use Core\MediaEngine;
use Core\Response;
use Core\Security\SafeHttpClient;
use Core\Security\SafeHttpException;
use Core\Security\SafetyFlags;
use Core\SeoEngine;
use Core\Support\FilesystemProbe;
use Core\Support\Slugger;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use XMLReader;

/**
 * Streaming WordPress WXR (.xml) Migration Engine built on PHP's XMLReader.
 *
 * Capabilities:
 *  - Low-memory node-by-node XMLReader streaming (safe on 128 MB shared hosting, XXE-hardened)
 *  - Strips Gutenberg block comments (<!-- wp:* -->) & converts [caption]/[gallery] shortcodes to HTML5 <figure>
 *  - Migrates Yoast SEO & RankMath meta titles/descriptions
 *  - Downloads remote images via SSRF-safe cURL & converts them instantaneously to WebP + srcset via MediaEngine
 *  - Preserves exact <wp:post_name> slugs & generates automatic 301 redirects for differing legacy permalinks
 *  - Imports categories, tags, featured images (_thumbnail_id), and comments
 */
final class WpWxrImporter
{
    private const string WP_NS = 'http://wordpress.org/export/1.2/';

    private const string CONTENT_NS = 'http://purl.org/rss/1.0/modules/content/';

    private const string EXCERPT_NS = 'http://wordpress.org/export/1.2/excerpt/';

    private readonly SafeHttpClient $safeHttp;

    /** Old site host and redirect switch for the running step (image redirects need them). */
    private string $runSiteHost = '';

    private bool $runCreateRedirects = false;

    private int $runRedirects = 0;

    /** @var array<string, true> remote image URLs that failed in this import; not downloaded again */
    private array $runFailedImages = [];

    public function __construct(
        private readonly Database $db,
        private readonly PostRepository $posts,
        private readonly TaxonomyRepository $taxonomies,
        private readonly MediaEngine $media,
        private readonly SeoEngine $seo,
        private readonly ContentRenderer $renderer,
        private readonly Cache $cache,
        private readonly Config $config,
        ?SafeHttpClient $safeHttp = null,
    ) {
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
    }

    /**
     * Streams and imports a WordPress WXR (.xml) file.
     *
     * @param array{
     *     lang?: string,
     *     download_images?: bool,
     *     create_redirects?: bool,
     *     import_comments?: bool
     * } $options
     * @param (callable(string): ?string)|null $downloader Optional test/custom downloader returning local temp file path.
     */
    public function importFile(
        string $xmlFilePath,
        int $authorId,
        array $options = [],
        ?callable $downloader = null,
    ): ImportReport {
        $state = self::newState();
        do {
            $step = $this->importChunk($xmlFilePath, $authorId, $options, $state, INF, PHP_INT_MAX, $downloader);
            $state = $step['state'];
        } while (!$step['done']);

        return self::reportFromState($state);
    }

    /**
     * Fresh resumable import state (stored in the job payload between steps).
     *
     * @return array<string, mixed>
     */
    public static function newState(): array
    {
        return [
            'pass1_done' => false,
            'cursor' => 0,
            'total' => 0,
            'site_host' => '',
            'taxonomy_map' => [],
            'attachment_url_map' => [],
            'media_by_url' => [],
            'media_failed' => [],
            'counts' => ['posts' => 0, 'pages' => 0, 'taxonomies' => 0, 'media' => 0, 'redirects' => 0, 'comments' => 0, 'skipped' => 0, 'already_imported' => 0, 'links_rewritten' => 0],
            'category_parents' => [],
            'archive_redirects_done' => false,
            'links_cursor' => 0,
            'links_done' => false,
            'warnings' => [],
            'errors' => [],
        ];
    }

    /**
     * @param array<string, mixed> $state
     */
    public static function reportFromState(array $state): ImportReport
    {
        $c = (array) ($state['counts'] ?? []);

        return new ImportReport(
            postsImported: (int) ($c['posts'] ?? 0),
            pagesImported: (int) ($c['pages'] ?? 0),
            taxonomiesImported: (int) ($c['taxonomies'] ?? 0),
            mediaMigrated: (int) ($c['media'] ?? 0),
            redirectsCreated: (int) ($c['redirects'] ?? 0),
            commentsImported: (int) ($c['comments'] ?? 0),
            skipped: (int) ($c['skipped'] ?? 0) + (int) ($c['already_imported'] ?? 0),
            warnings: array_values((array) ($state['warnings'] ?? [])),
            errors: array_values((array) ($state['errors'] ?? [])),
            linksRewritten: (int) ($c['links_rewritten'] ?? 0),
        );
    }

    /**
     * Imports one bounded step of a WXR file and returns the state to continue from.
     * Items already imported from the same WordPress site (import_items map) are skipped, so a
     * step that is retried after a crash, or a file imported twice, does not create duplicates.
     *
     * @param array<string, mixed> $state from newState() or a previous step
     * @param float $deadline microtime(true) after which no new item is started
     * @param (callable(string): ?string)|null $downloader
     * @return array{state: array<string, mixed>, done: bool}
     */
    public function importChunk(
        string $xmlFilePath,
        int $authorId,
        array $options,
        array $state,
        float $deadline,
        int $maxItems = 25,
        ?callable $downloader = null,
    ): array {
        return $this->seo->withoutIndexNow(
            fn(): array => $this->cache->batchPurges(
                fn(): array => $this->runImportChunk($xmlFilePath, $authorId, $options, $state, $deadline, $maxItems, $downloader),
            ),
        );
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $state
     * @param (callable(string): ?string)|null $downloader
     * @return array{state: array<string, mixed>, done: bool}
     */
    private function runImportChunk(
        string $xmlFilePath,
        int $authorId,
        array $options,
        array $state,
        float $deadline,
        int $maxItems,
        ?callable $downloader,
    ): array {
        if (!FilesystemProbe::isReadableFile($xmlFilePath)) {
            throw new InvalidArgumentException('WXR XML dosyası okunamadı.');
        }

        if (!class_exists(XMLReader::class)) {
            throw new RuntimeException('Sunucuda PHP XMLReader eklentisi yüklü değil.');
        }

        $targetLang = strtolower(trim((string) ($options['lang'] ?? $this->config->defaultLocale))) ?: 'tr';
        $downloadImages = (bool) ($options['download_images'] ?? true);
        $createRedirects = (bool) ($options['create_redirects'] ?? true);
        $importComments = (bool) ($options['import_comments'] ?? true);

        $counts = (array) $state['counts'];
        $taxonomiesImported = (int) $counts['taxonomies'];
        $warnings = array_values((array) $state['warnings']);
        $errors = array_values((array) $state['errors']);
        /** @var array<string, int> $taxonomyMap "category:slug" / "tag:slug" => local taxonomy ID */
        $taxonomyMap = (array) $state['taxonomy_map'];
        /** @var array<int, string> $attachmentUrlMap WP attachment_id => remote URL */
        $attachmentUrlMap = [];
        foreach ((array) $state['attachment_url_map'] as $k => $v) {
            $attachmentUrlMap[(int) $k] = (string) $v;
        }
        $siteBaseHost = (string) $state['site_host'];
        $state += self::newState(); // states saved by older versions lack the newer keys
        $categoryParents = (array) $state['category_parents'];

        if (!$state['pass1_done']) {
            // Pass 1: lightweight stream pass to collect base_site_url, categories, tags, and attachment URLs
            $reader1 = new XMLReader();
            if (!$reader1->open($xmlFilePath, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOCDATA)) {
                throw new InvalidArgumentException('Geçersiz WXR XML dosyası.');
            }

            try {
                while ($reader1->read()) {
                    if ($reader1->nodeType !== XMLReader::ELEMENT) {
                        continue;
                    }

                    $localName = $reader1->localName;

                    if ($localName === 'base_site_url' || ($localName === 'link' && $siteBaseHost === '' && $reader1->depth <= 2)) {
                        $urlText = trim($reader1->readString());
                        $host = parse_url($urlText, PHP_URL_HOST);
                        if (is_string($host) && $host !== '') {
                            $siteBaseHost = strtolower($host);
                        }
                        continue;
                    }

                    if ($localName === 'category' && $reader1->namespaceURI !== '') {
                        $node = $this->expandElement($reader1);
                        if ($node !== null) {
                            $slug = $this->childText($node, 'category_nicename');
                            $name = $this->childText($node, 'cat_name');
                            $desc = $this->childText($node, 'category_description');
                            $parent = trim($this->childText($node, 'category_parent'));
                            if ($slug !== '' && $parent !== '') {
                                $categoryParents[$slug] = $parent;
                            }
                            if ($name !== '') {
                                $tid = $this->ensureTaxonomy(TaxonomyType::CATEGORY, $targetLang, $name, $slug, $desc, $taxonomiesImported);
                                $taxonomyMap['category:' . ($slug !== '' ? $slug : Slugger::slugify($name))] = $tid;
                            }
                        }
                        continue;
                    }

                    if ($localName === 'tag' && $reader1->namespaceURI !== '') {
                        $node = $this->expandElement($reader1);
                        if ($node !== null) {
                            $slug = $this->childText($node, 'tag_slug');
                            $name = $this->childText($node, 'tag_name');
                            $desc = $this->childText($node, 'tag_description');
                            if ($name !== '') {
                                $tid = $this->ensureTaxonomy(TaxonomyType::TAG, $targetLang, $name, $slug, $desc, $taxonomiesImported);
                                $taxonomyMap['tag:' . ($slug !== '' ? $slug : Slugger::slugify($name))] = $tid;
                            }
                        }
                        continue;
                    }

                    if ($localName === 'item') {
                        $node = $this->expandElement($reader1);
                        if ($node !== null && in_array($this->childText($node, 'post_type'), ['post', 'page'], true)) {
                            $state['total'] = (int) ($state['total'] ?? 0) + 1;
                        }
                        if ($node !== null && $this->childText($node, 'post_type') === 'attachment') {
                            $wpId = (int) $this->childText($node, 'post_id');
                            $attUrl = trim($this->childText($node, 'attachment_url'));
                            if ($wpId > 0 && $attUrl !== '') {
                                $attachmentUrlMap[$wpId] = $attUrl;
                            }
                        }
                    }
                }
            } finally {
                $reader1->close();
            }

            foreach ($categoryParents as $childKey => $parentKey) {
                $childId = (int) ($taxonomyMap['category:' . $childKey] ?? 0);
                $parentId = (int) ($taxonomyMap['category:' . $parentKey] ?? 0);
                if ($childId > 0 && $parentId > 0 && $childId !== $parentId) {
                    $this->db->execute('UPDATE taxonomies SET parent_id = ? WHERE id = ?', [$parentId, $childId]);
                }
            }

            $state['pass1_done'] = true;
        }

        $this->runSiteHost = $siteBaseHost;
        $this->runCreateRedirects = $createRedirects;
        $this->runRedirects = 0;

        // Old archive addresses (/category/x, /tag/x, /feed) → new ones, once per import.
        if ($createRedirects && !$state['archive_redirects_done']) {
            $counts['redirects'] += $this->createArchiveRedirects($taxonomyMap, $categoryParents, $targetLang, $warnings);
            $state['archive_redirects_done'] = true;
        }

        // Rehydrate the per-run media cache (remote URL => MediaItem) in one batch query.
        /** @var array<string, MediaItem> $migratedMediaByUrl */
        $migratedMediaByUrl = [];
        $rawMediaUrlMap = (array) $state['media_by_url'];
        if ($rawMediaUrlMap !== []) {
            $loadedMedia = $this->media->findByIds(array_map('intval', array_values($rawMediaUrlMap)));
            foreach ($rawMediaUrlMap as $url => $mediaId) {
                $item = $loadedMedia[(int) $mediaId] ?? null;
                if ($item !== null) {
                    $migratedMediaByUrl[(string) $url] = $item;
                }
            }
        }

        $this->runFailedImages = array_fill_keys(array_map('strval', (array) ($state['media_failed'] ?? [])), true);

        $mediaMigrated = (int) $counts['media'];
        $source = $siteBaseHost !== '' ? $siteBaseHost : 'wxr';
        $hasMap = $this->db->tableExists('import_items');

        // Pass 2: stream <item> nodes, skipping those handled by earlier steps.
        $reader2 = new XMLReader();
        if (!$reader2->open($xmlFilePath, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOCDATA)) {
            throw new InvalidArgumentException('WXR XML dosyası ikinci geçişte açılamadı.');
        }

        $cursor = (int) $state['cursor'];
        $index = 0;
        $handled = 0;
        $done = true;

        try {
            while ($reader2->read()) {
                if ($reader2->nodeType !== XMLReader::ELEMENT || $reader2->localName !== 'item') {
                    continue;
                }

                if ($index < $cursor) {
                    // Already handled by an earlier step; streaming past its children is cheap.
                    $index++;
                    continue;
                }

                if ($handled >= $maxItems || microtime(true) >= $deadline) {
                    $done = false;
                    break;
                }

                $itemNode = $this->expandElement($reader2);
                $index++;
                $cursor = $index;
                if ($itemNode === null) {
                    continue;
                }

                $wpType = strtolower(trim($this->childText($itemNode, 'post_type')));
                if (!in_array($wpType, ['post', 'page'], true)) {
                    continue;
                }

                // Download this item's images first, one at a time with a deadline check before each:
                // a post with 40 images must not hold one step past max_execution_time. When time runs
                // out the step ends on this item (cursor not advanced) with the finished images saved
                // in media_by_url, so the next step continues where this one stopped.
                if ($downloadImages && !$this->prefetchItemImages(
                    $itemNode,
                    $attachmentUrlMap,
                    $siteBaseHost,
                    $migratedMediaByUrl,
                    $mediaMigrated,
                    $warnings,
                    $downloader,
                    $deadline,
                    $handled === 0,
                )) {
                    $cursor = $index - 1;
                    $done = false;
                    break;
                }

                $handled++;

                $wpStatus = strtolower(trim($this->childText($itemNode, 'status')));
                $mappedStatus = match ($wpStatus) {
                    'publish' => PostStatus::PUBLISHED->value,
                    'future' => PostStatus::SCHEDULED->value,
                    'trash' => PostStatus::TRASH->value,
                    'draft', 'pending', 'private' => PostStatus::DRAFT->value,
                    default => null,
                };

                if ($mappedStatus === null) {
                    $counts['skipped']++;
                    continue;
                }

                $title = trim($this->directChildText($itemNode, 'title'));
                if ($title === '') {
                    $counts['skipped']++;
                    continue;
                }

                $wpPostId = (int) $this->childText($itemNode, 'post_id');
                if ($hasMap && $wpPostId > 0 && $this->db->fetchColumn('SELECT local_id FROM import_items WHERE source = ? AND source_id = ?', [$source, $wpPostId]) !== false) {
                    $counts['already_imported']++;
                    continue;
                }

                $rawSlug = self::wpSlug($this->childText($itemNode, 'post_name'));
                $slug = $rawSlug !== '' ? Slugger::slugify($rawSlug, 'yazi', 180) : Slugger::slugify($title, 'yazi', 180);
                $rawContent = $this->childTextByNs($itemNode, self::CONTENT_NS, 'encoded');
                $rawExcerpt = trim($this->childTextByNs($itemNode, self::EXCERPT_NS, 'encoded'));
                $oldLink = trim($this->directChildText($itemNode, 'link'));
                $postDate = trim($this->childText($itemNode, 'post_date_gmt'));
                if ($postDate === '' || str_starts_with($postDate, '0000-')) {
                    $postDate = trim($this->childText($itemNode, 'post_date'));
                }

                // Extract WP postmeta (featured image _thumbnail_id, Yoast/RankMath SEO title & description)
                $meta = $this->extractPostMeta($itemNode);
                $seoTitle = $meta['_yoast_wpseo_title'] ?? ($meta['rank_math_title'] ?? null);
                $seoDesc = $meta['_yoast_wpseo_metadesc'] ?? ($meta['rank_math_description'] ?? null);

                // Clean Gutenberg block comments + [caption] + [gallery] shortcodes
                $cleanedHtml = $this->cleanContent($rawContent, $attachmentUrlMap);

                // Migrate images inside post content to local WebP via MediaEngine
                if ($downloadImages) {
                    $cleanedHtml = $this->migrateContentImages(
                        $cleanedHtml,
                        $siteBaseHost,
                        $migratedMediaByUrl,
                        $mediaMigrated,
                        $warnings,
                        $downloader,
                    );
                }

                $cleanedHtml = $this->renderer->sanitizeHtml($cleanedHtml);

                // Migrate featured image (_thumbnail_id)
                $featuredMediaId = null;
                $thumbWpId = (int) ($meta['_thumbnail_id'] ?? 0);
                if ($downloadImages && $thumbWpId > 0 && isset($attachmentUrlMap[$thumbWpId])) {
                    $migratedThumb = $this->migrateSingleImage(
                        $attachmentUrlMap[$thumbWpId],
                        $title,
                        $migratedMediaByUrl,
                        $mediaMigrated,
                        $warnings,
                        $downloader,
                    );
                    if ($migratedThumb !== null) {
                        $featuredMediaId = $migratedThumb->id;
                    }
                }

                // Collect item categories & tags
                $itemTaxonomyIds = [];
                foreach ($itemNode->childNodes as $child) {
                    if (!$child instanceof DOMElement || $child->localName !== 'category') {
                        continue;
                    }
                    $domain = strtolower($child->getAttribute('domain'));
                    $nicename = trim($child->getAttribute('nicename'));
                    $label = trim($child->textContent);

                    if ($label === '' || !in_array($domain, ['category', 'post_tag'], true)) {
                        continue;
                    }

                    $taxType = $domain === 'post_tag' ? TaxonomyType::TAG : TaxonomyType::CATEGORY;
                    $mapKey = $taxType->value . ':' . ($nicename !== '' ? $nicename : Slugger::slugify($label));

                    if (!isset($taxonomyMap[$mapKey])) {
                        $taxonomyMap[$mapKey] = $this->ensureTaxonomy($taxType, $targetLang, $label, $nicename, '', $taxonomiesImported);
                    }
                    $itemTaxonomyIds[] = $taxonomyMap[$mapKey];
                }

                try {
                    $newPostId = $this->posts->create([
                        'type' => $wpType,
                        'status' => $mappedStatus,
                        'lang' => $targetLang,
                        'slug' => $slug,
                        'title' => $title,
                        'excerpt' => $rawExcerpt !== '' ? strip_tags($rawExcerpt) : null,
                        'content' => $cleanedHtml,
                        'content_format' => 'html',
                        'featured_image_id' => $featuredMediaId,
                        'seo_title' => is_string($seoTitle) && trim($seoTitle) !== '' ? trim($seoTitle) : null,
                        'seo_description' => is_string($seoDesc) && trim($seoDesc) !== '' ? trim($seoDesc) : null,
                        'published_at' => $postDate !== '' && !str_starts_with($postDate, '0000-') ? $postDate : null,
                        'taxonomy_ids' => array_values(array_unique($itemTaxonomyIds)),
                    ], $authorId);

                    if ($hasMap && $wpPostId > 0) {
                        $mapRow = [
                            'source' => $source,
                            'source_id' => $wpPostId,
                            'local_id' => $newPostId,
                            'created_at' => gmdate('Y-m-d H:i:s'),
                        ];
                        if ($oldLink !== '' && $this->importHasSourceUrl()) {
                            $mapRow['source_url'] = mb_substr($oldLink, 0, 2048);
                        }
                        $this->db->insert('import_items', $mapRow);
                    }

                    if ($wpType === 'page') {
                        $counts['pages']++;
                    } else {
                        $counts['posts']++;
                    }

                    $createdPost = $this->posts->findById($newPostId);
                    $finalSlug = (string) ($createdPost['slug'] ?? $slug);
                    $newPath = '/' . $targetLang . '/' . $finalSlug;

                    // Create automatic 301 redirect if legacy WordPress permalink differs
                    if ($createRedirects && $oldLink !== '') {
                        $oldPath = parse_url($oldLink, PHP_URL_PATH);
                        if (is_string($oldPath)) {
                            $normOld = '/' . trim($oldPath, '/');
                            if ($normOld !== '/' && $normOld !== $newPath) {
                                try {
                                    $this->seo->createRedirect($normOld, $newPath, 301);
                                    $counts['redirects']++;
                                } catch (Throwable $re) {
                                    $warnings[] = '301 yönlendirme atlandı (' . $normOld . '): ' . $re->getMessage();
                                }
                            }
                        }
                    }

                    // Import WordPress comments for this post
                    if ($importComments) {
                        $counts['comments'] += $this->importItemComments($itemNode, $newPostId);
                    }
                } catch (Throwable $e) {
                    $errors[] = sprintf('"%s" aktarılamadı: %s', $title, $e->getMessage());
                }
            }
        } finally {
            $reader2->close();
        }

        // Last phase: point links between imported posts at their new addresses.
        if ($done && !$state['links_done']) {
            $linkStep = $this->rewriteInternalLinks($source, $siteBaseHost, (int) $state['links_cursor'], $deadline);
            $state['links_cursor'] = $linkStep['cursor'];
            $counts['links_rewritten'] = (int) ($counts['links_rewritten'] ?? 0) + $linkStep['rewritten'];
            $state['links_done'] = $linkStep['done'];
            $done = $linkStep['done'];
        }

        if ($done) {
            $this->cache->purgeAll();
        }

        $counts['redirects'] += $this->runRedirects;
        $state['category_parents'] = $categoryParents;
        $counts['taxonomies'] = $taxonomiesImported;
        $counts['media'] = $mediaMigrated;
        $state['cursor'] = $cursor;
        $state['site_host'] = $siteBaseHost;
        $state['taxonomy_map'] = $taxonomyMap;
        $state['attachment_url_map'] = $attachmentUrlMap;
        $state['media_by_url'] = array_map(static fn(MediaItem $m): int => $m->id, $migratedMediaByUrl);
        $state['media_failed'] = array_slice(array_keys($this->runFailedImages), -2000);
        $state['counts'] = $counts;
        // Keep the stored state bounded for very noisy imports.
        $state['warnings'] = array_slice(array_values(array_unique($warnings)), -200);
        $state['errors'] = array_slice($errors, -200);

        return ['state' => $state, 'done' => $done];
    }

    /**
     * Strips Gutenberg comments and converts WordPress [caption] & [gallery] shortcodes into semantic HTML5.
     *
     * @param array<int, string> $attachmentUrlMap
     */
    public function cleanContent(string $rawHtml, array $attachmentUrlMap = []): string
    {
        // 1. Remove Gutenberg block comments (<!-- wp:paragraph ... --> and <!-- /wp:paragraph -->)
        $clean = preg_replace('/<!--\s*\/?wp:[a-zA-Z0-9_\/\-]+(?:\s+\{.*?\})?\s*\/?-->/s', '', $rawHtml) ?? $rawHtml;

        // 2. Convert [caption ...]<img .../> Caption text[/caption] -> <figure><img ...><figcaption>...</figcaption></figure>
        $clean = preg_replace_callback(
            '/\[caption[^\]]*\](.*?)\[\/caption\]/is',
            static function (array $m): string {
                $inner = trim($m[1]);
                if (preg_match('/((?:<a\b[^>]*>\s*)?<img\b[^>]*>(?:\s*<\/a>)?)(.*)/is', $inner, $parts) === 1) {
                    $mediaHtml = trim($parts[1]);
                    $captionText = trim(strip_tags($parts[2]));
                    $capHtml = $captionText !== '' ? '<figcaption>' . Response::escape($captionText) . '</figcaption>' : '';
                    return '<figure>' . $mediaHtml . $capHtml . '</figure>';
                }
                return '<figure>' . $inner . '</figure>';
            },
            $clean,
        ) ?? $clean;

        // 3. Convert [gallery ids="10,11,12"] -> <div class="wp-migrated-gallery"><figure><img ...></figure></div>
        $clean = preg_replace_callback(
            '/\[gallery([^\]]*)\]/i',
            static function (array $m) use ($attachmentUrlMap): string {
                $attrs = $m[1];
                if (preg_match('/ids\s*=\s*["\']?([0-9,\s]+)["\']?/i', $attrs, $idMatch) !== 1) {
                    return '';
                }
                $ids = array_filter(array_map('intval', explode(',', $idMatch[1])), static fn(int $id): bool => $id > 0);
                $figures = [];
                foreach ($ids as $attId) {
                    if (!isset($attachmentUrlMap[$attId])) {
                        continue;
                    }
                    $url = Response::escape($attachmentUrlMap[$attId]);
                    $figures[] = '<figure><img src="' . $url . '" alt="" loading="lazy" decoding="async"></figure>';
                }
                return $figures !== [] ? '<div class="gallery">' . implode('', $figures) . '</div>' : '';
            },
            $clean,
        ) ?? $clean;

        // 4. Convert [embed]https://...[/embed] into clean link
        $clean = preg_replace_callback(
            '/\[embed[^\]]*\](https?:\/\/[^\s\[]+)\[\/embed\]/i',
            static fn(array $m): string => '<p><a href="' . Response::escape(trim($m[1])) . '" rel="noopener noreferrer">' . Response::escape(trim($m[1])) . '</a></p>',
            $clean,
        ) ?? $clean;

        // 5. Strip remaining unknown WordPress shortcodes while preserving [paywall] and numeric/single footnotes like [1]
        $clean = preg_replace('/\[(?!paywall\s*\])\/?[a-zA-Z][a-zA-Z0-9_\-]+(?:\s+[^\]]*)?\]/', '', $clean) ?? $clean;

        // 6. Apply lightweight wpautop for blank-line paragraphs not already wrapped in block HTML elements
        $clean = self::applyWpAutop($clean);

        return trim($clean);
    }

    private static function applyWpAutop(string $html): string
    {
        $normalized = trim(str_replace(["\r\n", "\r"], "\n", $html));
        if ($normalized === '') {
            return '';
        }

        // Preserve <pre> blocks verbatim while paragraphizing plain blocks around them.
        $parts = preg_split('/(<pre\b[^>]*>.*?<\/pre>)/is', $normalized, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$normalized];
        $out = [];
        $blockPattern = '/^\s*<(?:p|div|h[1-6]|ul|ol|li|blockquote|pre|table|figure|figcaption|section|article|aside|header|footer|hr|dl|dt|dd|details|address)\b/i';

        foreach ($parts as $idx => $part) {
            if ($idx % 2 === 1) {
                $out[] = $part;
                continue;
            }
            $chunks = preg_split("/\n{2,}/", trim($part)) ?: [];
            foreach ($chunks as $chunk) {
                $chunk = trim($chunk);
                if ($chunk === '') {
                    continue;
                }
                if (preg_match($blockPattern, $chunk) === 1) {
                    $out[] = $chunk;
                } else {
                    $out[] = '<p>' . str_replace("\n", "<br>\n", $chunk) . '</p>';
                }
            }
        }

        return implode("\n\n", $out);
    }

    /**
     * Migrates the item's not-yet-migrated images (content <img> + featured image). Returns false
     * when the deadline passed before all were done; the first item of a step always gets at least
     * one image so every step makes progress.
     *
     * @param array<int, string> $attachmentUrlMap
     * @param array<string, MediaItem> $migratedMediaByUrl
     * @param list<string> $warnings
     * @param (callable(string): ?string)|null $downloader
     */
    private function prefetchItemImages(
        DOMElement $itemNode,
        array $attachmentUrlMap,
        string $siteBaseHost,
        array &$migratedMediaByUrl,
        int &$mediaMigrated,
        array &$warnings,
        ?callable $downloader,
        float $deadline,
        bool $firstInStep,
    ): bool {
        $html = $this->cleanContent($this->childTextByNs($itemNode, self::CONTENT_NS, 'encoded'), $attachmentUrlMap);
        $urls = $this->contentImageUrls($html, $siteBaseHost);
        $thumbWpId = (int) ($this->extractPostMeta($itemNode)['_thumbnail_id'] ?? 0);
        if ($thumbWpId > 0 && isset($attachmentUrlMap[$thumbWpId])) {
            $urls[$attachmentUrlMap[$thumbWpId]] ??= trim($this->directChildText($itemNode, 'title'));
        }

        $didOne = false;
        foreach ($urls as $url => $alt) {
            $url = (string) $url;
            if (isset($migratedMediaByUrl[$url]) || isset($this->runFailedImages[$url])) {
                continue;
            }
            if (microtime(true) >= $deadline && ($didOne || !$firstInStep)) {
                return false;
            }
            $this->migrateSingleImage($url, $alt, $migratedMediaByUrl, $mediaMigrated, $warnings, $downloader);
            $didOne = true;
        }

        return true;
    }

    /**
     * Remote image URLs in content that migrateContentImages() would download, with their alt text.
     *
     * @return array<string, string>
     */
    private function contentImageUrls(string $html, string $siteBaseHost): array
    {
        $urls = [];
        if (preg_match_all('/<img\b([^>]*)>/i', $html, $all) === false) {
            return [];
        }
        foreach ($all[1] as $attrs) {
            if (preg_match('/\bsrc\s*=\s*(["\'])(https?:\/\/[^"\']+)\1/i', $attrs, $srcMatch) !== 1) {
                continue;
            }
            $remoteUrl = html_entity_decode($srcMatch[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $host = strtolower((string) (parse_url($remoteUrl, PHP_URL_HOST) ?? ''));
            if ($siteBaseHost !== '' && $host !== '' && !$this->sameSite($host, $siteBaseHost)) {
                continue;
            }
            $alt = '';
            if (preg_match('/\balt\s*=\s*(["\'])(.*?)\1/i', $attrs, $altMatch) === 1) {
                $alt = html_entity_decode($altMatch[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            $urls[$remoteUrl] ??= $alt;
        }

        return $urls;
    }

    /**
     * Scans <img> tags, downloads remote images, converts them to WebP via MediaEngine, and rewrites src URLs.
     *
     * @param array<string, MediaItem> $migratedMediaByUrl
     * @param list<string> $warnings
     * @param (callable(string): ?string)|null $downloader
     */
    private function migrateContentImages(
        string $html,
        string $siteBaseHost,
        array &$migratedMediaByUrl,
        int &$mediaMigrated,
        array &$warnings,
        ?callable $downloader,
    ): string {
        return preg_replace_callback(
            '/<img\b([^>]*)>/i',
            function (array $m) use ($siteBaseHost, &$migratedMediaByUrl, &$mediaMigrated, &$warnings, $downloader): string {
                $attrs = $m[1];
                if (preg_match('/\bsrc\s*=\s*(["\'])(https?:\/\/[^"\']+)\1/i', $attrs, $srcMatch) !== 1) {
                    return $m[0];
                }

                $remoteUrl = html_entity_decode($srcMatch[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $host = strtolower((string) (parse_url($remoteUrl, PHP_URL_HOST) ?? ''));

                // If siteBaseHost is known, migrate images from that domain (or all when host empty)
                if ($siteBaseHost !== '' && $host !== '' && !$this->sameSite($host, $siteBaseHost)) {
                    return $m[0];
                }

                $alt = '';
                if (preg_match('/\balt\s*=\s*(["\'])(.*?)\1/i', $attrs, $altMatch) === 1) {
                    $alt = html_entity_decode($altMatch[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                }

                $item = $this->migrateSingleImage($remoteUrl, $alt, $migratedMediaByUrl, $mediaMigrated, $warnings, $downloader);
                if ($item === null) {
                    return $m[0];
                }

                return $item->renderPicture(isLcp: false, sizes: '(max-width: 768px) 100vw, 760px', altOverride: $alt);
            },
            $html,
        ) ?? $html;
    }

    /**
     * @param array<string, MediaItem> $migratedMediaByUrl
     * @param list<string> $warnings
     * @param (callable(string): ?string)|null $downloader
     */
    private function migrateSingleImage(
        string $remoteUrl,
        string $altText,
        array &$migratedMediaByUrl,
        int &$mediaMigrated,
        array &$warnings,
        ?callable $downloader,
    ): ?MediaItem {
        if (isset($migratedMediaByUrl[$remoteUrl])) {
            return $migratedMediaByUrl[$remoteUrl];
        }
        if (isset($this->runFailedImages[$remoteUrl])) {
            return null;
        }

        $tmpFile = null;
        $shouldUnlink = false;

        try {
            if ($downloader !== null) {
                $tmpFile = $downloader($remoteUrl);
            } elseif (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
                $blockedMsg = SafetyFlags::fromConfig($this->config)
                    ->exceptionFor(SafetyFlags::ALLOW_OUTBOUND_HTTP, 'Uzak görsel indirme atlandı:')
                    ->getMessage();
                if (!in_array($blockedMsg, $warnings, true)) {
                    $warnings[] = $blockedMsg;
                }
                return null;
            } else {
                $tmpFile = $this->downloadRemoteImage($remoteUrl);
                $shouldUnlink = true;
            }

            if ($tmpFile === null || !is_file($tmpFile)) {
                $warnings[] = 'Görsel indirilemedi: ' . $remoteUrl;
                $this->runFailedImages[$remoteUrl] = true;
                return null;
            }

            $urlPath = (string) (parse_url($remoteUrl, PHP_URL_PATH) ?? 'image.jpg');
            $filename = basename($urlPath) ?: 'wp-image.jpg';

            $item = $this->media->importFromFile($tmpFile, $filename, $altText);
            $migratedMediaByUrl[$remoteUrl] = $item;
            $mediaMigrated++;

            // Old upload address (indexed by image search, hotlinked elsewhere) → the new file.
            $oldHost = strtolower((string) (parse_url($remoteUrl, PHP_URL_HOST) ?? ''));
            if ($this->runCreateRedirects && $this->sameSite($oldHost, $this->runSiteHost) && is_string($urlPath) && $urlPath !== '/') {
                try {
                    $this->seo->createRedirect($urlPath, $item->path, 301);
                    $this->runRedirects++;
                } catch (Throwable) {
                    // A clash with an existing rule is not worth a warning per image.
                }
            }

            return $item;
        } catch (Throwable $e) {
            $warnings[] = sprintf('Görsel optimize edilemedi (%s): %s', $remoteUrl, $e->getMessage());
            $this->runFailedImages[$remoteUrl] = true;
            return null;
        } finally {
            if ($shouldUnlink && is_string($tmpFile) && is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * Downloads a remote image via SafeHttpClient (DNS pinning, IPv4/IPv6 public IP check, hop-by-hop redirects & 12MB cap).
     */
    private function downloadRemoteImage(string $url): ?string
    {
        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return null;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'hb_wpimg_');
        if ($tmp === false) {
            return null;
        }

        try {
            $resp = $this->safeHttp->request([
                'url' => $url,
                'method' => 'GET',
                'max_redirects' => 3,
                'connect_timeout' => 4,
                'timeout' => 8,
                'max_bytes' => MediaEngine::MAX_FILE_BYTES,
                'allowed_schemes' => ['http', 'https'],
                'allowed_ports' => [80, 443],
                'save_to_file' => $tmp,
                'user_agent' => 'HiderBlog-WXR-Migrator/1.0',
            ]);

            if (!$resp->isSuccess() || !is_file($tmp) || filesize($tmp) === 0 || filesize($tmp) > MediaEngine::MAX_FILE_BYTES) {
                @unlink($tmp);
                return null;
            }

            return $tmp;
        } catch (Throwable) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            return null;
        }
    }

    /** WordPress stores non-ASCII slugs percent-encoded ("t%c3%bcrk%c3%a7e"); decode before slugifying. */
    private static function wpSlug(string $raw): string
    {
        return rawurldecode(trim($raw));
    }

    /** Same site, ignoring "www." and subdomains of the old host. */
    private function sameSite(string $host, string $siteHost): bool
    {
        if ($host === '' || $siteHost === '') {
            return $host === '' || $siteHost === '';
        }
        $strip = static fn(string $h): string => preg_replace('/^www\./', '', strtolower($h)) ?? $h;
        [$a, $b] = [$strip($host), $strip($siteHost)];

        return $a === $b || str_ends_with($a, '.' . $b);
    }

    private ?bool $hasSourceUrl = null;

    private function importHasSourceUrl(): bool
    {
        if ($this->hasSourceUrl === null) {
            try {
                $this->db->fetchAll('SELECT source_url FROM import_items WHERE 1 = 0');
                $this->hasSourceUrl = true;
            } catch (Throwable) {
                $this->hasSourceUrl = false;
            }
        }

        return $this->hasSourceUrl;
    }

    /**
     * /category/{parent/child}, /tag/{slug} and /comments/feed of the old site → their new addresses.
     *
     * @param array<string, int> $taxonomyMap
     * @param array<string, string> $categoryParents nicename => parent nicename
     * @param list<string> $warnings
     */
    private function createArchiveRedirects(array $taxonomyMap, array $categoryParents, string $lang, array &$warnings): int
    {
        $made = 0;
        $add = function (string $from, string $to) use (&$made): void {
            try {
                $this->seo->createRedirect($from, $to, 301);
                $made++;
            } catch (Throwable) {
                // Same path or an existing manual rule: keep what is there.
            }
        };

        foreach ($taxonomyMap as $key => $taxId) {
            [$kind, $nicename] = array_pad(explode(':', (string) $key, 2), 2, '');
            if ($nicename === '' || !in_array($kind, ['category', 'tag'], true)) {
                continue;
            }
            $row = $this->db->fetchAll('SELECT slug FROM taxonomies WHERE id = ?', [(int) $taxId])[0] ?? null;
            if ($row === null) {
                continue;
            }
            $target = '/' . $lang . '/' . $kind . '/' . (string) $row['slug'];
            if ($kind === 'tag') {
                $add('/tag/' . self::wpSlug($nicename), $target);
                continue;
            }
            // Hierarchical category URLs carry the parent chain: /category/parent/child.
            $chain = [self::wpSlug($nicename)];
            $cursor = $nicename;
            for ($depth = 0; $depth < 10 && isset($categoryParents[$cursor]); $depth++) {
                $cursor = $categoryParents[$cursor];
                array_unshift($chain, self::wpSlug($cursor));
            }
            $add('/category/' . implode('/', $chain), $target);
            if (count($chain) > 1) {
                $add('/category/' . self::wpSlug($nicename), $target);
            }
        }

        // /feed itself is a route here; the comments feed has no counterpart.
        $add('/comments/feed', '/' . $lang . '/feed.xml');

        return $made;
    }

    /**
     * Rewrites href="…" in imported posts that point at an old address with a redirect rule,
     * so readers and crawlers go straight to the new page instead of through a 301.
     *
     * @return array{cursor: int, rewritten: int, done: bool}
     */
    private function rewriteInternalLinks(string $source, string $siteHost, int $cursor, float $deadline): array
    {
        if (!$this->db->tableExists('import_items')) {
            return ['cursor' => $cursor, 'rewritten' => 0, 'done' => true];
        }

        $map = [];
        foreach ($this->db->fetchAll('SELECT source_path, target_url FROM redirects WHERE target_url IS NOT NULL') as $r) {
            $map[(string) $r['source_path']] = (string) $r['target_url'];
        }
        if ($map === []) {
            return ['cursor' => $cursor, 'rewritten' => 0, 'done' => true];
        }

        $rewritten = 0;
        while (true) {
            $rows = $this->db->fetchAll(
                'SELECT i.id, p.id AS post_id, p.content FROM import_items i INNER JOIN posts p ON p.id = i.local_id '
                . 'WHERE i.source = ? AND i.id > ? ORDER BY i.id LIMIT 50',
                [$source, $cursor],
            );
            if ($rows === []) {
                return ['cursor' => $cursor, 'rewritten' => $rewritten, 'done' => true];
            }

            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                $content = (string) $row['content'];
                $changed = 0;
                $new = preg_replace_callback(
                    '/\bhref=(["\'])([^"\']+)\1/i',
                    function (array $m) use ($map, $siteHost, &$changed): string {
                        $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
                        if ($host === '' ? !str_starts_with($url, '/') || str_starts_with($url, '//') : !$this->sameSite($host, $siteHost)) {
                            return $m[0];
                        }
                        $path = parse_url($url, PHP_URL_PATH);
                        if (!is_string($path) || $path === '' || $path === '/') {
                            return $m[0];
                        }
                        $key = rtrim(rawurldecode($path), '/');
                        if (!isset($map[$key])) {
                            return $m[0];
                        }
                        $fragment = parse_url($url, PHP_URL_FRAGMENT);
                        $changed++;

                        return 'href=' . $m[1] . Response::escape($map[$key] . (is_string($fragment) && $fragment !== '' ? '#' . $fragment : '')) . $m[1];
                    },
                    $content,
                ) ?? $content;

                if ($changed > 0 && $new !== $content) {
                    $this->db->execute('UPDATE posts SET content = ? WHERE id = ?', [$new, (int) $row['post_id']]);
                    $rewritten += $changed;
                }
            }

            if (microtime(true) >= $deadline) {
                return ['cursor' => $cursor, 'rewritten' => $rewritten, 'done' => false];
            }
        }
    }

    private function ensureTaxonomy(
        TaxonomyType $type,
        string $lang,
        string $name,
        string $slug,
        string $description,
        int &$counter,
    ): int {
        $cleanSlug = $slug !== '' ? Slugger::slugify(self::wpSlug($slug), $type->value) : Slugger::slugify($name, $type->value);
        $existing = $this->taxonomies->findBySlug($type, $lang, $cleanSlug);
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $id = $this->taxonomies->create([
            'type' => $type->value,
            'lang' => $lang,
            'name' => $name,
            'slug' => $cleanSlug,
            'description' => $description,
        ]);
        $counter++;

        return $id;
    }

    /**
     * @return array<string, string>
     */
    private function extractPostMeta(DOMElement $itemNode): array
    {
        $meta = [];
        foreach ($itemNode->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->localName !== 'postmeta') {
                continue;
            }
            $key = trim($this->childText($child, 'meta_key'));
            $val = $this->childText($child, 'meta_value');
            if ($key !== '') {
                $meta[$key] = $val;
            }
        }

        return $meta;
    }

    private function importItemComments(DOMElement $itemNode, int $postId): int
    {
        $imported = 0;
        $salt = $this->config->string('security.app_key', 'wp-import-salt');
        /** @var array<int, array{local_id: int, wp_parent: int}> $commentMap */
        $commentMap = [];

        foreach ($itemNode->childNodes as $child) {
            if (!$child instanceof DOMElement || $child->localName !== 'comment') {
                continue;
            }

            $approved = strtolower(trim($this->childText($child, 'comment_approved')));
            $status = match ($approved) {
                '1', 'approve', 'approved' => 'approved',
                'spam' => 'spam',
                '0', 'hold', 'pending' => 'pending',
                default => null,
            };
            if ($status === null) {
                continue;
            }

            $author = trim($this->childText($child, 'comment_author'));
            $email = trim($this->childText($child, 'comment_author_email'));
            $content = trim($this->childText($child, 'comment_content'));
            $ip = trim($this->childText($child, 'comment_author_IP')) ?: '0.0.0.0';
            $wpCommentId = (int) $this->childText($child, 'comment_id');
            $wpParentId = (int) $this->childText($child, 'comment_parent');

            $commentDate = trim($this->childText($child, 'comment_date_gmt'));
            if ($commentDate === '' || str_starts_with($commentDate, '0000-')) {
                $commentDate = trim($this->childText($child, 'comment_date'));
            }
            $ts = $commentDate !== '' ? strtotime($commentDate . ' UTC') : false;
            $createdAt = $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : gmdate('Y-m-d H:i:s');

            if ($author === '' || $content === '') {
                continue;
            }

            $localId = $this->db->insert('comments', [
                'post_id' => $postId,
                'parent_id' => null,
                'author_name' => mb_substr($author, 0, 100),
                'author_email' => mb_substr($email !== '' ? $email : 'imported@example.invalid', 0, 190),
                'content' => strip_tags($content),
                'status' => $status,
                'ip_hash' => hash_hmac('sha256', $ip, $salt),
                'created_at' => $createdAt,
            ]);
            if ($wpCommentId > 0) {
                $commentMap[$wpCommentId] = ['local_id' => $localId, 'wp_parent' => $wpParentId];
            }
            $imported++;
        }

        foreach ($commentMap as $entry) {
            $wpParent = $entry['wp_parent'];
            if ($wpParent > 0 && isset($commentMap[$wpParent])) {
                $parentLocal = $commentMap[$wpParent]['local_id'];
                if ($parentLocal > 0 && $parentLocal !== $entry['local_id']) {
                    $this->db->execute('UPDATE comments SET parent_id = ? WHERE id = ?', [$parentLocal, $entry['local_id']]);
                }
            }
        }

        return $imported;
    }

    private function expandElement(XMLReader $reader): ?DOMElement
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $expanded = $reader->expand($doc);

        return $expanded instanceof DOMElement ? $expanded : null;
    }

    private function directChildText(DOMElement $parent, string $localName): string
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName && $child->namespaceURI === null) {
                return $child->textContent;
            }
        }

        return '';
    }

    private function childText(DOMElement $parent, string $localName): string
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                return $child->textContent;
            }
        }

        return '';
    }

    private function childTextByNs(DOMElement $parent, string $namespaceUri, string $localName): string
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName && $child->namespaceURI === $namespaceUri) {
                return $child->textContent;
            }
        }

        return $this->childText($parent, $localName);
    }
}
