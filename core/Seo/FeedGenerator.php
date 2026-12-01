<?php

declare(strict_types=1);

namespace Core\Seo;

use Core\Config;
use Core\Content\ContentLocker;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Database;
use Core\Enums\PostStatus;
use Core\Media\OgImageGenerator;
use Core\Security\SafetyFlags;
use Core\SeoEngine;
use Throwable;

/**
 * Modern Feed Engine (`v3.0 Faz 10.3`):
 *  - JSON Feed 1.1 (`/feed.json` — `application/feed+json`)
 *  - Classic RSS 2.0 XML (`/feed.xml`, `/rss.xml`, `/feed` — `application/rss+xml`)
 *  - Respects `ContentLocker` paywall boundaries so locked bodies are never leaked into feeds.
 */
final class FeedGenerator
{
    public function __construct(
        private readonly Database $db,
        private readonly PostRepository $posts,
        private readonly ContentRenderer $renderer,
        private readonly ContentLocker $locker,
        private readonly SeoEngine $seo,
        private readonly OgImageGenerator $og,
        private readonly Config $config,
    ) {}

    /**
     * Generates a JSON Feed 1.1 (`https://jsonfeed.org/version/1.1`) document.
     *
     * @return array<string, mixed>
     */
    public function buildJsonFeed(?string $lang = null, int $limit = 30): array
    {
        $siteUrl = $this->seo->siteUrl;
        $siteName = $this->seo->siteName;
        $cleanLang = $lang !== null && trim($lang) !== '' ? strtolower(trim($lang)) : null;

        $homeUrl = $cleanLang !== null ? $siteUrl . '/' . $cleanLang : $siteUrl . '/';
        $feedUrl = $cleanLang !== null ? $siteUrl . '/' . $cleanLang . '/feed.json' : $siteUrl . '/feed.json';
        $siteDesc = $this->seo->setting('site_description', $siteName . ' — Yayın ve bilgi platformu.');

        $itemsData = $this->fetchPublishedPosts($cleanLang, $limit);
        $items = [];

        foreach ($itemsData as $entry) {
            $post = $entry['post'];
            $item = [
                'id' => $entry['url'],
                'url' => $entry['url'],
                'title' => (string) ($post['title'] ?? ''),
                'content_html' => $entry['html'],
                'content_text' => $entry['text'],
                'date_published' => $entry['iso_published'],
                'date_modified' => $entry['iso_modified'],
                'language' => (string) ($post['lang'] ?? $this->config->defaultLocale),
                'authors' => [
                    ['name' => (string) ($post['author_name'] ?? 'Editör')],
                ],
            ];

            if ($entry['summary'] !== '') {
                $item['summary'] = $entry['summary'];
            }
            if ($entry['image'] !== '') {
                $item['image'] = $entry['image'];
            }
            if ($entry['tags'] !== []) {
                $item['tags'] = $entry['tags'];
            }

            $items[] = $item;
        }

        return [
            'version' => 'https://jsonfeed.org/version/1.1',
            'title' => $cleanLang !== null ? sprintf('%s (%s)', $siteName, strtoupper($cleanLang)) : $siteName,
            'home_page_url' => $homeUrl,
            'feed_url' => $feedUrl,
            'description' => $siteDesc,
            'language' => $cleanLang ?? $this->config->defaultLocale,
            'items' => $items,
        ];
    }

    public function renderJsonFeed(?string $lang = null, int $limit = 30): string
    {
        $json = json_encode(
            $this->buildJsonFeed($lang, $limit),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        );

        return is_string($json) ? $json : '{}';
    }

    /**
     * Generates a standards-compliant RSS 2.0 XML document with `content:encoded` and `atom:link`.
     */
    public function renderRssXml(?string $lang = null, int $limit = 30): string
    {
        $siteUrl = $this->seo->siteUrl;
        $siteName = $this->seo->siteName;
        $cleanLang = $lang !== null && trim($lang) !== '' ? strtolower(trim($lang)) : null;

        $homeUrl = $cleanLang !== null ? $siteUrl . '/' . $cleanLang : $siteUrl . '/';
        $selfUrl = $cleanLang !== null ? $siteUrl . '/' . $cleanLang . '/feed.xml' : $siteUrl . '/feed.xml';
        $siteDesc = $this->seo->setting('site_description', $siteName . ' — Yayın ve bilgi platformu.');
        $title = $cleanLang !== null ? sprintf('%s (%s)', $siteName, strtoupper($cleanLang)) : $siteName;

        $itemsData = $this->fetchPublishedPosts($cleanLang, $limit);
        $lastBuild = $itemsData !== []
            ? gmdate(DATE_RSS, strtotime($itemsData[0]['iso_modified']) ?: time())
            : gmdate(DATE_RSS);

        $itemsXml = '';
        foreach ($itemsData as $entry) {
            $post = $entry['post'];
            $pubRss = gmdate(DATE_RSS, strtotime($entry['iso_published']) ?: time());
            $catXml = '';
            foreach ($entry['tags'] as $tagName) {
                $catXml .= '<category>' . self::xmlEscape($tagName) . '</category>';
            }

            $cdataHtml = str_replace(']]>', ']]]]><![CDATA[>', $entry['html']);
            $summary = $entry['summary'] !== '' ? $entry['summary'] : mb_substr($entry['text'], 0, 260);

            $itemsXml .= "<item>\n"
                . '  <title>' . self::xmlEscape((string) ($post['title'] ?? '')) . "</title>\n"
                . '  <link>' . self::xmlEscape($entry['url']) . "</link>\n"
                . '  <guid isPermaLink="true">' . self::xmlEscape($entry['url']) . "</guid>\n"
                . '  <pubDate>' . self::xmlEscape($pubRss) . "</pubDate>\n"
                . '  <description>' . self::xmlEscape($summary) . "</description>\n"
                . ($catXml !== '' ? '  ' . $catXml . "\n" : '')
                . '  <content:encoded><![CDATA[' . $cdataHtml . "]]></content:encoded>\n"
                . "</item>\n";
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<rss version=\"2.0\" xmlns:atom=\"http://www.w3.org/2005/Atom\" xmlns:content=\"http://purl.org/rss/1.0/modules/content/\">\n"
            . "<channel>\n"
            . '  <title>' . self::xmlEscape($title) . "</title>\n"
            . '  <link>' . self::xmlEscape($homeUrl) . "</link>\n"
            . '  <description>' . self::xmlEscape($siteDesc) . "</description>\n"
            . '  <language>' . self::xmlEscape($cleanLang ?? $this->config->defaultLocale) . "</language>\n"
            . '  <lastBuildDate>' . self::xmlEscape($lastBuild) . "</lastBuildDate>\n"
            . '  <atom:link href="' . self::xmlEscape($selfUrl) . "\" rel=\"self\" type=\"application/rss+xml\"/>\n"
            . $itemsXml
            . "</channel>\n"
            . "</rss>\n";
    }

    /**
     * @return list<array{
     *     post: array<string, mixed>,
     *     url: string,
     *     summary: string,
     *     html: string,
     *     text: string,
     *     image: string,
     *     tags: list<string>,
     *     iso_published: string,
     *     iso_modified: string
     * }>
     */
    private function fetchPublishedPosts(?string $lang, int $limit): array
    {
        $filters = [
            'type' => 'post',
            'status' => PostStatus::PUBLISHED->value,
        ];
        if ($lang !== null) {
            $filters['lang'] = $lang;
        }

        $listing = $this->posts->list($filters, 1, max(1, min(50, $limit)));
        $siteUrl = $this->seo->siteUrl;
        $out = [];

        foreach ($listing['items'] as $post) {
            $pLang = (string) ($post['lang'] ?? $this->config->defaultLocale);
            $pSlug = (string) ($post['slug'] ?? '');
            $url = $siteUrl . '/' . $pLang . '/' . $pSlug;
            $summary = trim((string) ($post['tldr_summary'] ?? ($post['excerpt'] ?? '')));

            $isLocked = $this->locker->isPostLocked($post);
            if ($isLocked) {
                $notice = $pLang === 'en'
                    ? 'Protected content. Read the full article on the website.'
                    : 'Korumalı içerik. Yazının tamamını okumak için siteyi ziyaret edin.';
                if (SafetyFlags::fromConfig($this->config)->lockedPrivateExportsAllowed()) {
                    $teaser = $summary !== ''
                        ? $summary
                        : mb_substr(trim(strip_tags((string) ($post['content'] ?? ''))), 0, 200);
                } else {
                    $teaser = $summary;
                }
                $html = ($teaser !== '' ? '<p>' . htmlspecialchars($teaser, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>' : '')
                    . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . $notice . '</a></p>';
                $text = trim(($teaser !== '' ? $teaser . "\n\n" : '') . $notice . ' (' . $url . ')');
            } else {
                $rendered = $this->renderer->render(
                    (string) ($post['content'] ?? ''),
                    (string) ($post['content_format'] ?? 'markdown'),
                    ['apply_filters' => false, 'min_toc_headings' => 999],
                );
                $html = $this->locker->stripMarker($rendered->html);
                $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            }

            $image = '';
            $fid = (int) ($post['featured_image_id'] ?? 0);
            if ($fid > 0) {
                try {
                    $mPath = $this->db->table('media')->where('id', $fid)->value('path');
                    if (is_string($mPath) && $mPath !== '') {
                        $image = (str_starts_with($mPath, 'http://') || str_starts_with($mPath, 'https://'))
                            ? $mPath
                            : $siteUrl . '/' . ltrim($mPath, '/');
                    }
                } catch (Throwable) {
                    // Ignore.
                }
            }
            if ($image === '' && $this->og->shouldUseForPost($fid > 0)) {
                $image = $siteUrl . $this->og->urlForPost($post);
            }

            $tags = [];
            foreach (($post['taxonomies'] ?? []) as $tax) {
                if (is_array($tax) && !empty($tax['name'])) {
                    $tags[] = (string) $tax['name'];
                }
            }

            $pubDate = (string) ($post['published_at'] ?? ($post['created_at'] ?? ''));
            $modDate = (string) ($post['updated_at'] ?? $pubDate);

            $out[] = [
                'post' => $post,
                'url' => $url,
                'summary' => $summary,
                'html' => $html,
                'text' => $text,
                'image' => $image,
                'tags' => array_values(array_unique($tags)),
                'iso_published' => self::toIso($pubDate),
                'iso_modified' => self::toIso($modDate),
            ];
        }

        return $out;
    }

    private static function toIso(string $date): string
    {
        $ts = $date !== '' ? strtotime($date) : false;

        return $ts !== false ? gmdate('c', $ts) : gmdate('c');
    }

    private static function xmlEscape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
