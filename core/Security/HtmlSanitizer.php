<?php

declare(strict_types=1);

namespace Core\Security;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMComment;

/**
 * Robust Zero-Dependency Server-Side HTML Allowlist Sanitizer (ST95 SEC-01).
 *
 * Implements a strict HTML5 semantic allowlist sanitizer compliant with WHATWG
 * HTML5 parsing specifications via PHP 8.4's \Dom\HTMLDocument (with \DOMDocument fallback).
 *
 * Provenance:
 *  - Component: HiderBlog Core Security HTML Allowlist Sanitizer
 *  - Specification: ST95 Architecture Contract / SEC-01 / OWASP XSS Filter Evasion Guidelines
 *  - Version: 1.0.0 (ST95 R01.01)
 *  - License: Proprietary / HiderBlog Core
 */
final class HtmlSanitizer
{
    public const string VERSION = '1.0.0-st95-r01.01';

    /**
     * Semantic HTML5 elements allowed in publication bodies.
     */
    private const array ALLOWED_TAGS = [
        // Structure & Headings
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'p', 'br', 'hr', 'div', 'span',
        // Text formatting
        'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'ins',
        'mark', 'small', 'sub', 'sup', 'abbr', 'dfn', 'time',
        // Code & Preformatted
        'pre', 'code', 'kbd', 'samp', 'var',
        // Quotes & Callouts
        'blockquote', 'q', 'cite', 'aside',
        // Lists
        'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        // Tables
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup', 'col',
        // Media & Embeds
        'a', 'img', 'figure', 'figcaption', 'picture', 'source', 'iframe',
        // Interactive
        'details', 'summary',
    ];

    /**
     * Dangerous executable, style, meta, or foreign namespace elements dropped along with all children.
     */
    private const array DROP_TAGS = [
        'script', 'style', 'frame', 'frameset', 'object', 'embed', 'applet',
        'form', 'input', 'button', 'textarea', 'select', 'option', 'optgroup',
        'meta', 'link', 'base', 'svg', 'math', 'template', 'noscript', 'canvas',
        'video', 'audio', 'portal', 'dialog', 'marquee', 'blink', 'body', 'html',
        'head', 'title', 'isindex',
    ];

    /**
     * Global attributes allowed on any permissible tag.
     */
    private const array GLOBAL_ATTRIBUTES = [
        'id', 'class', 'title', 'dir', 'lang', 'style',
    ];

    /**
     * Tag-specific attribute allowlist.
     */
    private const array TAG_ATTRIBUTES = [
        'a' => ['href', 'title', 'target', 'rel', 'download'],
        'img' => ['src', 'alt', 'title', 'width', 'height', 'loading', 'decoding', 'srcset', 'sizes'],
        'source' => ['src', 'srcset', 'sizes', 'type', 'media'],
        'table' => ['class', 'id', 'summary'],
        'th' => ['colspan', 'rowspan', 'scope', 'align', 'headers'],
        'td' => ['colspan', 'rowspan', 'align', 'headers'],
        'col' => ['span', 'width'],
        'colgroup' => ['span', 'width'],
        'ol' => ['start', 'reversed', 'type'],
        'li' => ['value'],
        'details' => ['open'],
        'time' => ['datetime'],
        'blockquote' => ['cite'],
        'q' => ['cite'],
        'iframe' => ['src', 'width', 'height', 'title', 'frameborder', 'allow', 'allowfullscreen', 'loading', 'sandbox', 'referrerpolicy'],
    ];

    /**
     * Permitted feature policy directives for iframe allow attribute.
     */
    private const array ALLOWED_IFRAME_FEATURES = [
        'accelerometer',
        'autoplay',
        'clipboard-write',
        'encrypted-media',
        'gyroscope',
        'picture-in-picture',
        'web-share',
        'fullscreen',
    ];

    /**
     * Safe CSS properties allowed within inline style attributes.
     */
    private const array ALLOWED_STYLE_PROPERTIES = [
        'color', 'background-color', 'text-align', 'font-size', 'font-weight', 'font-style',
        'text-decoration', 'line-height', 'margin', 'margin-left', 'margin-right', 'margin-top',
        'margin-bottom', 'padding', 'padding-left', 'padding-right', 'padding-top', 'padding-bottom',
        'width', 'height', 'max-width', 'max-height', 'min-width', 'min-height',
        'border', 'border-color', 'border-style', 'border-width', 'border-radius',
        'display', 'float', 'clear', 'vertical-align',
    ];

    /**
     * Trusted video embed origin regular expressions.
     */
    private const array TRUSTED_IFRAME_PATTERNS = [
        '#^https://(?:www\.)?(?:youtube\.com|youtube-nocookie\.com)/embed/[a-zA-Z0-9_\-\?&=]+$#i',
        '#^https://player\.vimeo\.com/video/[0-9]+(?:\?[a-zA-Z0-9_\-&=]+)?$#i',
        '#^https://codepen\.io/[a-zA-Z0-9_\-]+/embed/[a-zA-Z0-9_\-]+(?:\?[a-zA-Z0-9_\-&=]+)?$#i',
    ];

    /**
     * Sanitizes untrusted HTML into safe, semantic HTML fragment.
     */
    public static function clean(string $html): string
    {
        $trimmed = trim($html);
        if ($trimmed === '') {
            return '';
        }

        // Ensure valid UTF-8
        if (!mb_check_encoding($trimmed, 'UTF-8')) {
            $trimmed = mb_convert_encoding($trimmed, 'UTF-8', 'UTF-8');
        }

        // Prefer modern WHATWG HTML5 parser (PHP 8.4+)
        if (class_exists('\\Dom\\HTMLDocument')) {
            return self::cleanUsingModernDom($trimmed);
        }

        return self::cleanUsingLegacyDom($trimmed);
    }

    /**
     * Cleans an untrusted URL, allowing only safe web schemes and safe relative paths.
     */
    public static function cleanUrl(string $url): string
    {
        // Strip ASCII control characters and zero-width characters
        $trimmed = trim(preg_replace('/[\x00-\x1f\x7f]+/u', '', $url) ?? '');
        if ($trimmed === '') {
            return '';
        }

        // Strictly reject protocol-relative URLs (//, /\, \\, \/)
        if (preg_match('#^[\\\\/]{2}#', $trimmed) === 1) {
            return '';
        }

        // Split URL into scheme/path prefix and query/fragment suffix.
        // Match a real query (?) or fragment delimiter (# that is NOT an HTML numeric entity &#...;)
        if (preg_match('/[?]|(?<!&)#/', $trimmed, $splitMatch, PREG_OFFSET_CAPTURE) === 1) {
            $splitPos = (int) $splitMatch[0][1];
            $prefix = substr($trimmed, 0, $splitPos);
            $suffix = substr($trimmed, $splitPos);
        } else {
            $prefix = $trimmed;
            $suffix = '';
        }

        // Strip internal whitespace from prefix for scheme inspection
        $prefixNoSpace = preg_replace('/\s+/u', '', $prefix) ?? '';

        // Reject raw prefix containing HTML tag delimiters or quotes
        if (preg_match('/[<>"\'\s]/', $prefixNoSpace) === 1) {
            return '';
        }

        // Recursively decode entities on prefix with HTML5 entity support
        $decodedPrefix = $prefixNoSpace;
        for ($i = 0; $i < 3; $i++) {
            $prev = $decodedPrefix;
            $decodedPrefix = html_entity_decode($decodedPrefix, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
            $decodedPrefix = preg_replace('/[\x00-\x1f\x7f\s]+/u', '', $decodedPrefix) ?? '';
            if ($decodedPrefix === $prev) {
                break;
            }
        }

        // Re-check protocol-relative after entity decoding
        if (preg_match('#^[\\\\/]{2}#', $decodedPrefix) === 1) {
            return '';
        }

        // Reject dangerous execution schemes
        if (preg_match('/^(?:javascript|vbscript|data|file|blob|about):/i', $decodedPrefix) === 1) {
            return '';
        }

        // If scheme is present, validate against strict allowlist
        $colonPos = strpos($decodedPrefix, ':');
        if ($colonPos !== false) {
            $scheme = strtolower(substr($decodedPrefix, 0, $colonPos));
            if (!in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
                return '';
            }
        }

        // Disallow dangerous backslashes anywhere in path prefix (raw and decoded)
        if (str_contains($prefix, '\\') || str_contains($decodedPrefix, '\\')) {
            return '';
        }

        return $prefixNoSpace . $suffix;
    }

    /**
     * Checks if a URL is considered strictly safe.
     */
    public static function isSafeUrl(string $url): bool
    {
        return self::cleanUrl($url) !== '';
    }

    /**
     * Parses and cleans HTML using PHP 8.4's WHATWG HTML5 DOM parser.
     */
    private static function cleanUsingModernDom(string $html): string
    {
        $doc = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $body = $doc->querySelector('body');
        if ($body === null) {
            return '';
        }

        self::cleanModernNode($body);

        return trim($body->innerHTML);
    }

    private static function cleanModernNode(\Dom\Node $node): void
    {
        $child = $node->firstChild;
        while ($child !== null) {
            $next = $child->nextSibling;

            if ($child instanceof \Dom\Comment) {
                $node->removeChild($child);
            } elseif ($child instanceof \Dom\Element) {
                $tag = strtolower($child->nodeName);

                if (in_array($tag, self::DROP_TAGS, true)) {
                    $node->removeChild($child);
                } elseif (!in_array($tag, self::ALLOWED_TAGS, true)) {
                    // Unwrap non-hazardous unknown element: hoist children before element, then drop tag
                    $firstMoved = $child->firstChild;
                    while ($child->firstChild !== null) {
                        $c = $child->firstChild;
                        $child->removeChild($c);
                        $node->insertBefore($c, $child);
                    }
                    $node->removeChild($child);
                    $child = $firstMoved ?? $next;
                    continue;
                } elseif ($tag === 'iframe') {
                    if (!self::isSafeModernIframe($child)) {
                        $node->removeChild($child);
                    } else {
                        // Purge any inner markup inside safe embed iframe
                        while ($child->firstChild !== null) {
                            $child->removeChild($child->firstChild);
                        }
                        self::cleanModernAttributes($child, $tag);
                    }
                } else {
                    self::cleanModernAttributes($child, $tag);
                    self::cleanModernNode($child);
                }
            }

            $child = $next;
        }
    }

    private static function isSafeModernIframe(\Dom\Element $iframe): bool
    {
        $src = trim((string) $iframe->getAttribute('src'));
        if ($src === '') {
            return false;
        }

        $matched = false;
        foreach (self::TRUSTED_IFRAME_PATTERNS as $pattern) {
            if (preg_match($pattern, $src) === 1) {
                $matched = true;
                break;
            }
        }

        if (!$matched) {
            return false;
        }

        // Enforce safe attributes on permissible video embeds
        $iframe->setAttribute('loading', 'lazy');
        $iframe->setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
        $iframe->setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');

        return true;
    }

    private static function cleanModernAttributes(\Dom\Element $el, string $tag): void
    {
        $attrsToRemove = [];
        $allowedForTag = self::TAG_ATTRIBUTES[$tag] ?? [];
        $attrs = iterator_to_array($el->attributes);

        foreach ($attrs as $attr) {
            $name = strtolower($attr->nodeName);
            $val = $attr->nodeValue;

            // Strip any JavaScript event handler attribute
            if (str_starts_with($name, 'on')) {
                $attrsToRemove[] = $attr->nodeName;
                continue;
            }

            $isGlobal = in_array($name, self::GLOBAL_ATTRIBUTES, true) || str_starts_with($name, 'aria-') || str_starts_with($name, 'data-');
            $isTagAllowed = in_array($name, $allowedForTag, true);

            if (!$isGlobal && !$isTagAllowed) {
                $attrsToRemove[] = $attr->nodeName;
                continue;
            }

            if ($name === 'href' || $name === 'src' || $name === 'cite') {
                $safeUrl = self::cleanUrl($val);
                if ($safeUrl === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute($attr->nodeName, $safeUrl);
                }
            } elseif ($name === 'srcset') {
                $cleanedSrcset = self::cleanSrcset($val);
                if ($cleanedSrcset === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('srcset', $cleanedSrcset);
                }
            } elseif ($name === 'sizes') {
                $cleanedSizes = trim(preg_replace('/[^a-zA-Z0-9_\-\s(),.:;%*+]/', '', $val) ?? '');
                if ($cleanedSizes === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('sizes', $cleanedSizes);
                }
            } elseif ($name === 'allow' && $tag === 'iframe') {
                $cleanedAllow = self::cleanIframeAllow($val);
                if ($cleanedAllow === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('allow', $cleanedAllow);
                }
            } elseif ($name === 'target') {
                $valLower = strtolower(trim($val));
                if ($valLower === '_blank') {
                    $el->setAttribute('target', '_blank');
                    $existingRel = strtolower((string) $el->getAttribute('rel'));
                    $relParts = array_filter(array_map('trim', explode(' ', $existingRel)));
                    if (!in_array('noopener', $relParts, true)) {
                        $relParts[] = 'noopener';
                    }
                    if (!in_array('noreferrer', $relParts, true)) {
                        $relParts[] = 'noreferrer';
                    }
                    $el->setAttribute('rel', implode(' ', $relParts));
                } elseif ($valLower === '_self') {
                    $el->setAttribute('target', '_self');
                } else {
                    $attrsToRemove[] = $attr->nodeName;
                }
            } elseif ($name === 'style') {
                $cleanedStyle = self::cleanCssStyle($val);
                if ($cleanedStyle === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('style', $cleanedStyle);
                }
            } elseif ($name === 'class') {
                $sanitizedClass = trim(preg_replace('/[^a-zA-Z0-9_\-\s]/', '', $val) ?? '');
                if ($sanitizedClass === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('class', $sanitizedClass);
                }
            } elseif ($name === 'id') {
                $sanitizedId = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $val) ?? '');
                if ($sanitizedId === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('id', $sanitizedId);
                }
            }
        }

        foreach ($attrsToRemove as $rem) {
            $el->removeAttribute($rem);
        }

        // An img without a valid src is invalid and dangerous
        if ($tag === 'img' && (!$el->hasAttribute('src') || $el->getAttribute('src') === '')) {
            $el->parentNode?->removeChild($el);
        }
    }

    /**
     * Parses and cleans HTML using classical DOMDocument fallback.
     */
    private static function cleanUsingLegacyDom(string $html): string
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = true;

        // Wrap fragment in UTF-8 HTML shell
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>';
        @$dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);

        $body = $dom->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return '';
        }

        self::cleanLegacyNode($body);

        $output = '';
        foreach ($body->childNodes as $child) {
            $output .= $dom->saveHTML($child);
        }

        return trim($output);
    }

    private static function cleanLegacyNode(DOMNode $node): void
    {
        $child = $node->firstChild;
        while ($child !== null) {
            $next = $child->nextSibling;

            if ($child instanceof DOMComment) {
                $node->removeChild($child);
            } elseif ($child instanceof DOMElement) {
                $tag = strtolower($child->nodeName);

                if (in_array($tag, self::DROP_TAGS, true)) {
                    $node->removeChild($child);
                } elseif (!in_array($tag, self::ALLOWED_TAGS, true)) {
                    $firstMoved = $child->firstChild;
                    while ($child->firstChild !== null) {
                        $c = $child->firstChild;
                        $child->removeChild($c);
                        $node->insertBefore($c, $child);
                    }
                    $node->removeChild($child);
                    $child = $firstMoved ?? $next;
                    continue;
                } elseif ($tag === 'iframe') {
                    if (!self::isSafeLegacyIframe($child)) {
                        $node->removeChild($child);
                    } else {
                        while ($child->firstChild !== null) {
                            $child->removeChild($child->firstChild);
                        }
                        self::cleanLegacyAttributes($child, $tag);
                    }
                } else {
                    self::cleanLegacyAttributes($child, $tag);
                    self::cleanLegacyNode($child);
                }
            }

            $child = $next;
        }
    }

    private static function isSafeLegacyIframe(DOMElement $iframe): bool
    {
        $src = trim((string) $iframe->getAttribute('src'));
        if ($src === '') {
            return false;
        }

        $matched = false;
        foreach (self::TRUSTED_IFRAME_PATTERNS as $pattern) {
            if (preg_match($pattern, $src) === 1) {
                $matched = true;
                break;
            }
        }

        if (!$matched) {
            return false;
        }

        $iframe->setAttribute('loading', 'lazy');
        $iframe->setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
        $iframe->setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');

        return true;
    }

    private static function cleanLegacyAttributes(DOMElement $el, string $tag): void
    {
        $attrsToRemove = [];
        $allowedForTag = self::TAG_ATTRIBUTES[$tag] ?? [];
        $attrs = iterator_to_array($el->attributes);

        foreach ($attrs as $attr) {
            $name = strtolower($attr->nodeName);
            $val = $attr->nodeValue;

            if (str_starts_with($name, 'on')) {
                $attrsToRemove[] = $attr->nodeName;
                continue;
            }

            $isGlobal = in_array($name, self::GLOBAL_ATTRIBUTES, true) || str_starts_with($name, 'aria-') || str_starts_with($name, 'data-');
            $isTagAllowed = in_array($name, $allowedForTag, true);

            if (!$isGlobal && !$isTagAllowed) {
                $attrsToRemove[] = $attr->nodeName;
                continue;
            }

            if ($name === 'href' || $name === 'src' || $name === 'cite') {
                $safeUrl = self::cleanUrl($val);
                if ($safeUrl === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute($attr->nodeName, $safeUrl);
                }
            } elseif ($name === 'srcset') {
                $cleanedSrcset = self::cleanSrcset($val);
                if ($cleanedSrcset === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('srcset', $cleanedSrcset);
                }
            } elseif ($name === 'sizes') {
                $cleanedSizes = trim(preg_replace('/[^a-zA-Z0-9_\-\s(),.:;%*+]/', '', $val) ?? '');
                if ($cleanedSizes === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('sizes', $cleanedSizes);
                }
            } elseif ($name === 'allow' && $tag === 'iframe') {
                $cleanedAllow = self::cleanIframeAllow($val);
                if ($cleanedAllow === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('allow', $cleanedAllow);
                }
            } elseif ($name === 'target') {
                $valLower = strtolower(trim($val));
                if ($valLower === '_blank') {
                    $el->setAttribute('target', '_blank');
                    $existingRel = strtolower((string) $el->getAttribute('rel'));
                    $relParts = array_filter(array_map('trim', explode(' ', $existingRel)));
                    if (!in_array('noopener', $relParts, true)) {
                        $relParts[] = 'noopener';
                    }
                    if (!in_array('noreferrer', $relParts, true)) {
                        $relParts[] = 'noreferrer';
                    }
                    $el->setAttribute('rel', implode(' ', $relParts));
                } elseif ($valLower === '_self') {
                    $el->setAttribute('target', '_self');
                } else {
                    $attrsToRemove[] = $attr->nodeName;
                }
            } elseif ($name === 'style') {
                $cleanedStyle = self::cleanCssStyle($val);
                if ($cleanedStyle === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('style', $cleanedStyle);
                }
            } elseif ($name === 'class') {
                $sanitizedClass = trim(preg_replace('/[^a-zA-Z0-9_\-\s]/', '', $val) ?? '');
                if ($sanitizedClass === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('class', $sanitizedClass);
                }
            } elseif ($name === 'id') {
                $sanitizedId = trim(preg_replace('/[^a-zA-Z0-9_\-]/', '', $val) ?? '');
                if ($sanitizedId === '') {
                    $attrsToRemove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('id', $sanitizedId);
                }
            }
        }

        foreach ($attrsToRemove as $rem) {
            $el->removeAttribute($rem);
        }

        if ($tag === 'img' && (!$el->hasAttribute('src') || $el->getAttribute('src') === '')) {
            $el->parentNode?->removeChild($el);
        }
    }

    /**
     * Sanitizes a responsive srcset attribute value, dropping any unsafe candidate URLs.
     */
    public static function cleanSrcset(string $srcset): string
    {
        $candidates = explode(',', $srcset);
        $safeCandidates = [];

        foreach ($candidates as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed === '') {
                continue;
            }

            $parts = preg_split('/\s+/', $trimmed, 2);
            $candidateUrl = $parts[0] ?? '';
            $descriptor = $parts[1] ?? '';

            // Reject any candidate URL containing HTML brackets or quotes
            if (preg_match('/[<>"\'\s]/', $candidateUrl) === 1) {
                continue;
            }

            $safeUrl = self::cleanUrl($candidateUrl);
            if ($safeUrl === '') {
                continue;
            }

            if ($descriptor !== '') {
                if (preg_match('/^[0-9]+(?:\.[0-9]+)?[wx]$/i', $descriptor) === 1) {
                    $safeCandidates[] = $safeUrl . ' ' . $descriptor;
                } else {
                    $safeCandidates[] = $safeUrl;
                }
            } else {
                $safeCandidates[] = $safeUrl;
            }
        }

        return implode(', ', $safeCandidates);
    }

    /**
     * Sanitizes iframe allow attribute directives to safe, non-invasive permissions.
     */
    public static function cleanIframeAllow(string $allow): string
    {
        $directives = array_filter(array_map('trim', explode(';', $allow)));
        $safeDirectives = [];

        foreach ($directives as $directive) {
            $parts = preg_split('/\s+/', $directive, 2);
            $feature = strtolower($parts[0] ?? '');
            if (in_array($feature, self::ALLOWED_IFRAME_FEATURES, true)) {
                $safeDirectives[] = $directive;
            }
        }

        return implode('; ', $safeDirectives);
    }

    /**
     * Sanitizes an inline CSS style declaration string.
     */
    public static function cleanCssStyle(string $style): string
    {
        // Block dangerous CSS execution vectors immediately
        if (preg_match('/(?:url|expression|javascript|@import|-moz-binding|behavior)\b/i', $style) === 1) {
            return '';
        }

        $declarations = explode(';', $style);
        $safeRules = [];

        foreach ($declarations as $decl) {
            $parts = explode(':', $decl, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $prop = strtolower(trim($parts[0]));
            $val = trim($parts[1]);

            if (!in_array($prop, self::ALLOWED_STYLE_PROPERTIES, true)) {
                continue;
            }

            // Values must only contain safe alphanumeric and basic CSS symbols
            if (preg_match('/^[a-zA-Z0-9#%_ \.\-,\(\)]+$/', $val) !== 1) {
                continue;
            }

            // Parentheses are restricted strictly to safe rgb/rgba/hsl functions
            if (str_contains($val, '(')) {
                if (preg_match('/^(?:rgba?|hsl)\([0-9\., %]+\)$/i', $val) !== 1) {
                    continue;
                }
            }

            $safeRules[] = sprintf('%s: %s', $prop, $val);
        }

        return implode('; ', $safeRules);
    }
}
