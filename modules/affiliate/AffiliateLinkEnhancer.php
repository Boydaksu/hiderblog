<?php

declare(strict_types=1);

namespace Modules\Affiliate;

use Dom\Element;
use Dom\HTMLDocument;
use DOMDocument;
use DOMElement;
use Throwable;

/**
 * DOM/HTML5-safe enhancer for cloaked `/go/{slug}` affiliate links inside rendered content:
 *  - Automatically enforces `rel="sponsored nofollow noopener"` on all `/go/{slug}` anchors
 *  - Optionally rewrites raw target URLs matching registered `affiliate_links` into `/go/{slug}`
 *  - Optionally sets `target="_blank"` without altering code blocks or corrupting UTF-8 HTML5
 */
final class AffiliateLinkEnhancer
{
    private const string ROOT_ID = 'hb-aff-enhance-root';

    /**
     * Enhances affiliate anchors in rendered HTML using PHP 8.4 HTML5 DOM parser.
     *
     * @param array<string, string> $targetUrlToSlug Optional map of normalized target URL => slug for auto-cloaking
     */
    public function enhance(
        string $html,
        string $prefix = 'go',
        string $siteHost = '',
        bool $openNewTab = true,
        bool $autoCloakUrls = false,
        array $targetUrlToSlug = [],
    ): string {
        if (trim($html) === '' || stripos($html, '<a') === false) {
            return $html;
        }

        $cleanPrefix = trim(strtolower($prefix), '/') ?: 'go';
        $normalizedHost = strtolower(trim($siteHost));

        // Fast-path skip when neither prefix nor any auto-cloaked URL appears in HTML
        $hasPrefixCandidate = str_contains($html, '/' . $cleanPrefix . '/');
        if (!$hasPrefixCandidate && (!$autoCloakUrls || $targetUrlToSlug === [])) {
            return $html;
        }

        if (class_exists(HTMLDocument::class)) {
            try {
                return $this->enhanceHtml5($html, $cleanPrefix, $normalizedHost, $openNewTab, $autoCloakUrls, $targetUrlToSlug);
            } catch (Throwable) {
                // Fall back to legacy DOMDocument below.
            }
        }

        return $this->enhanceLegacy($html, $cleanPrefix, $normalizedHost, $openNewTab, $autoCloakUrls, $targetUrlToSlug);
    }

    /**
     * @param array<string, string> $targetUrlToSlug
     */
    private function enhanceHtml5(
        string $html,
        string $prefix,
        string $siteHost,
        bool $openNewTab,
        bool $autoCloakUrls,
        array $targetUrlToSlug,
    ): string {
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="' . self::ROOT_ID . '">' . $html . '</div></body></html>';
        $doc = HTMLDocument::createFromString($wrapped, LIBXML_NOERROR);
        $root = $doc->getElementById(self::ROOT_ID);
        if (!$root instanceof Element) {
            return $html;
        }

        $anchors = $root->getElementsByTagName('a');
        $modified = false;

        foreach ($anchors as $anchor) {
            if (!$anchor instanceof Element || $this->isInsideCodeHtml5($anchor)) {
                continue;
            }

            $href = trim((string) ($anchor->getAttribute('href') ?? ''));
            if ($href === '') {
                continue;
            }

            $matchedSlug = $this->extractCloakedSlug($href, $prefix, $siteHost);

            if ($matchedSlug === null && $autoCloakUrls && $targetUrlToSlug !== []) {
                $lookupKey = self::normalizeLookupUrl($href);
                if (isset($targetUrlToSlug[$lookupKey])) {
                    $matchedSlug = $targetUrlToSlug[$lookupKey];
                    $anchor->setAttribute('href', '/' . $prefix . '/' . $matchedSlug);
                    $modified = true;
                }
            }

            if ($matchedSlug === null) {
                continue;
            }

            $existingRel = (string) ($anchor->getAttribute('rel') ?? '');
            $mergedRel = self::mergeRelTokens($existingRel, ['sponsored', 'nofollow', 'noopener']);
            if ($mergedRel !== $existingRel) {
                $anchor->setAttribute('rel', $mergedRel);
                $modified = true;
            }

            if ($openNewTab && trim((string) ($anchor->getAttribute('target') ?? '')) === '') {
                $anchor->setAttribute('target', '_blank');
                $modified = true;
            }

            if ($anchor->getAttribute('data-affiliate-slug') !== $matchedSlug) {
                $anchor->setAttribute('data-affiliate-slug', $matchedSlug);
                $modified = true;
            }
        }

        return $modified ? $root->innerHTML : $html;
    }

    /**
     * @param array<string, string> $targetUrlToSlug
     */
    private function enhanceLegacy(
        string $html,
        string $prefix,
        string $siteHost,
        bool $openNewTab,
        bool $autoCloakUrls,
        array $targetUrlToSlug,
    ): string {
        if (!class_exists(DOMDocument::class)) {
            return $html;
        }

        $prev = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<?xml encoding="UTF-8"><div id="' . self::ROOT_ID . '">' . $html . '</div>';
            $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
            $root = $dom->getElementById(self::ROOT_ID);
            if (!$root instanceof DOMElement) {
                return $html;
            }

            $modified = false;
            foreach ($root->getElementsByTagName('a') as $anchor) {
                if (!$anchor instanceof DOMElement) {
                    continue;
                }

                $href = trim($anchor->getAttribute('href'));
                if ($href === '') {
                    continue;
                }

                $matchedSlug = $this->extractCloakedSlug($href, $prefix, $siteHost);
                if ($matchedSlug === null && $autoCloakUrls && $targetUrlToSlug !== []) {
                    $lookupKey = self::normalizeLookupUrl($href);
                    if (isset($targetUrlToSlug[$lookupKey])) {
                        $matchedSlug = $targetUrlToSlug[$lookupKey];
                        $anchor->setAttribute('href', '/' . $prefix . '/' . $matchedSlug);
                        $modified = true;
                    }
                }

                if ($matchedSlug === null) {
                    continue;
                }

                $existingRel = $anchor->getAttribute('rel');
                $mergedRel = self::mergeRelTokens($existingRel, ['sponsored', 'nofollow', 'noopener']);
                if ($mergedRel !== $existingRel) {
                    $anchor->setAttribute('rel', $mergedRel);
                    $modified = true;
                }

                if ($openNewTab && trim($anchor->getAttribute('target')) === '') {
                    $anchor->setAttribute('target', '_blank');
                    $modified = true;
                }

                if ($anchor->getAttribute('data-affiliate-slug') !== $matchedSlug) {
                    $anchor->setAttribute('data-affiliate-slug', $matchedSlug);
                    $modified = true;
                }
            }

            if (!$modified) {
                return $html;
            }

            $out = '';
            foreach ($root->childNodes as $child) {
                $out .= $dom->saveHTML($child) ?: '';
            }

            return $out;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private function extractCloakedSlug(string $href, string $prefix, string $siteHost): ?string
    {
        $path = $href;
        if (preg_match('#^https?://#i', $href) === 1) {
            $host = strtolower((string) (parse_url($href, PHP_URL_HOST) ?: ''));
            if ($siteHost === '' || $host !== $siteHost) {
                return null;
            }
            $parsedPath = parse_url($href, PHP_URL_PATH);
            $path = is_string($parsedPath) ? $parsedPath : '';
        } elseif (!str_starts_with($href, '/')) {
            return null;
        } else {
            $parsedPath = parse_url($href, PHP_URL_PATH);
            $path = is_string($parsedPath) ? $parsedPath : $href;
        }

        $pattern = '#^/' . preg_quote($prefix, '#') . '/([a-zA-Z0-9\-_]+)/*$#';
        if (preg_match($pattern, $path, $match) === 1) {
            return strtolower($match[1]);
        }

        return null;
    }

    private function isInsideCodeHtml5(Element $el): bool
    {
        $parent = $el->parentNode;
        while ($parent instanceof Element) {
            $tag = strtolower($parent->tagName);
            if ($tag === 'code' || $tag === 'pre') {
                return true;
            }
            if ($parent->getAttribute('id') === self::ROOT_ID) {
                break;
            }
            $parent = $parent->parentNode;
        }

        return false;
    }

    /**
     * Merges required `rel` tokens onto an existing `rel` attribute without duplicates.
     *
     * @param list<string> $required
     */
    public static function mergeRelTokens(string $existing, array $required): string
    {
        $tokens = preg_split('/\s+/', strtolower(trim($existing)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($required as $req) {
            $token = strtolower(trim($req));
            if ($token !== '' && !in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }

        return implode(' ', $tokens);
    }

    public static function normalizeLookupUrl(string $url): string
    {
        return rtrim(trim($url), '/');
    }
}
