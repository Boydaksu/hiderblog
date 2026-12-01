<?php

declare(strict_types=1);

namespace Modules\Ads;

use Dom\Element;
use Dom\HTMLDocument;
use DOMDocument;
use DOMElement;
use Throwable;

/**
 * DOM/HTML5-safe paragraph injector for inserting arbitrary ad HTML snippets
 * after specific top-level `<p>` elements without corrupting article markup,
 * nested blockquotes/callouts/FAQs, UTF-8 characters, or third-party `<script>` tags.
 */
final class HtmlParagraphInjector
{
    private const string ROOT_ID = 'hb-ad-inject-root';

    /**
     * Counts top-level `<p>` elements in an HTML fragment.
     */
    public function countParagraphs(string $html): int
    {
        if (trim($html) === '') {
            return 0;
        }

        if (class_exists(HTMLDocument::class)) {
            try {
                $doc = $this->parseHtml5($html);
                $container = $this->resolveParagraphContainerHtml5($doc);

                return $container !== null ? count($this->collectTopLevelParagraphsHtml5($container)) : 0;
            } catch (Throwable) {
                // Fall back to legacy DOMDocument below.
            }
        }

        return $this->countParagraphsLegacy($html);
    }

    /**
     * Injects pre-rendered HTML blocks after specified 1-based top-level `<p>` indices.
     *
     * @param array<int, list<string>> $insertionsByParagraph Map of 1-based paragraph index => list of HTML snippets
     */
    public function injectAfterParagraphs(string $html, array $insertionsByParagraph): string
    {
        if (trim($html) === '' || $insertionsByParagraph === []) {
            return $html;
        }

        // Normalize keys to positive integers and filter empty snippet lists
        /** @var array<int, list<string>> $normalized */
        $normalized = [];
        foreach ($insertionsByParagraph as $index => $snippets) {
            $pos = (int) $index;
            if ($pos < 1) {
                continue;
            }
            $nonEmpty = array_values(array_filter(
                $snippets,
                static fn(string $snippet): bool => trim($snippet) !== '',
            ));
            if ($nonEmpty !== []) {
                $normalized[$pos] = $nonEmpty;
            }
        }

        if ($normalized === []) {
            return $html;
        }

        if (class_exists(HTMLDocument::class)) {
            try {
                return $this->injectWithHtml5Dom($html, $normalized);
            } catch (Throwable) {
                // Fall back cleanly to legacy DOMDocument if HTML5 parser fails unexpectedly.
            }
        }

        return $this->injectWithLegacyDom($html, $normalized);
    }

    /**
     * Primary PHP 8.4+ HTML5 DOM parser (`\Dom\HTMLDocument`) implementation.
     * Uses unique placeholder elements during DOM mutation so arbitrary ad `<script>`
     * or `<iframe>` snippets are never altered by the serializer.
     *
     * @param array<int, list<string>> $insertions
     */
    private function injectWithHtml5Dom(string $html, array $insertions): string
    {
        $doc = $this->parseHtml5($html);
        $container = $this->resolveParagraphContainerHtml5($doc);
        if ($container === null) {
            return $html;
        }

        $paragraphs = $this->collectTopLevelParagraphsHtml5($container);
        if ($paragraphs === []) {
            return $html;
        }

        $tokenPrefix = 'HBADSLOT_' . bin2hex(random_bytes(6)) . '_';
        /** @var array<string, string> $replacements */
        $replacements = [];
        $injectedAny = false;

        foreach ($paragraphs as $zeroIdx => $paragraphNode) {
            $oneBased = $zeroIdx + 1;
            if (!isset($insertions[$oneBased])) {
                continue;
            }

            $token = $tokenPrefix . $oneBased . '_END';
            $placeholder = $doc->createElement('div');
            $placeholder->setAttribute('data-hb-ad-token', $token);

            $nextSibling = $paragraphNode->nextSibling;
            if ($nextSibling !== null) {
                $container->insertBefore($placeholder, $nextSibling);
            } else {
                $container->appendChild($placeholder);
            }

            $serializedPlaceholder = '<div data-hb-ad-token="' . $token . '"></div>';
            $replacements[$serializedPlaceholder] = "\n" . implode("\n", $insertions[$oneBased]) . "\n";
            $injectedAny = true;
        }

        if (!$injectedAny) {
            return $html;
        }

        $root = $doc->getElementById(self::ROOT_ID);
        if (!$root instanceof Element) {
            return $html;
        }

        $serialized = $root->innerHTML;

        return strtr($serialized, $replacements);
    }

    private function parseHtml5(string $html): HTMLDocument
    {
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="' . self::ROOT_ID . '">' . $html . '</div></body></html>';

        return HTMLDocument::createFromString($wrapped, LIBXML_NOERROR);
    }

    /**
     * Resolves the container holding article paragraphs. If the content root wraps
     * everything inside a single `<div>`, `<article>`, `<section>`, or `<main>`, descends once.
     */
    private function resolveParagraphContainerHtml5(HTMLDocument $doc): ?Element
    {
        $root = $doc->getElementById(self::ROOT_ID);
        if (!$root instanceof Element) {
            return null;
        }

        $current = $root;
        for ($depth = 0; $depth < 3; $depth++) {
            if ($this->collectTopLevelParagraphsHtml5($current) !== []) {
                return $current;
            }

            $elementChildren = [];
            foreach ($current->childNodes as $child) {
                if ($child instanceof Element) {
                    $elementChildren[] = $child;
                }
            }

            if (
                count($elementChildren) === 1
                && in_array(strtolower($elementChildren[0]->tagName), ['div', 'article', 'section', 'main'], true)
            ) {
                $current = $elementChildren[0];
                continue;
            }

            break;
        }

        return $current;
    }

    /**
     * Collects direct child `<p>` elements of the container (skipping nested `<p>`
     * inside `<blockquote>`, `<aside>`, `<details>`, `<table>`, `<li>`, `<figure>`).
     *
     * @return list<Element>
     */
    private function collectTopLevelParagraphsHtml5(Element $container): array
    {
        $paragraphs = [];
        foreach ($container->childNodes as $child) {
            if ($child instanceof Element && strtolower($child->tagName) === 'p') {
                $paragraphs[] = $child;
            }
        }

        return $paragraphs;
    }

    /**
     * Fallback using classic `DOMDocument` if `\Dom\HTMLDocument` is unavailable.
     *
     * @param array<int, list<string>> $insertions
     */
    private function injectWithLegacyDom(string $html, array $insertions): string
    {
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

            $paragraphs = [];
            foreach ($root->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'p') {
                    $paragraphs[] = $child;
                }
            }

            if ($paragraphs === []) {
                return $html;
            }

            $tokenPrefix = 'HBADSLOT_' . bin2hex(random_bytes(6)) . '_';
            $replacements = [];
            $injectedAny = false;

            foreach ($paragraphs as $zeroIdx => $pNode) {
                $oneBased = $zeroIdx + 1;
                if (!isset($insertions[$oneBased])) {
                    continue;
                }

                $token = $tokenPrefix . $oneBased . '_END';
                $placeholder = $dom->createElement('div');
                $placeholder->setAttribute('data-hb-ad-token', $token);

                if ($pNode->nextSibling !== null) {
                    $root->insertBefore($placeholder, $pNode->nextSibling);
                } else {
                    $root->appendChild($placeholder);
                }

                $replacements['<div data-hb-ad-token="' . $token . '"></div>'] = "\n" . implode("\n", $insertions[$oneBased]) . "\n";
                $injectedAny = true;
            }

            if (!$injectedAny) {
                return $html;
            }

            $inner = '';
            foreach ($root->childNodes as $child) {
                $inner .= $dom->saveHTML($child) ?: '';
            }

            return strtr($inner, $replacements);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private function countParagraphsLegacy(string $html): int
    {
        if (!class_exists(DOMDocument::class)) {
            return 0;
        }

        $prev = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<?xml encoding="UTF-8"><div id="' . self::ROOT_ID . '">' . $html . '</div>';
            $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
            $root = $dom->getElementById(self::ROOT_ID);
            if (!$root instanceof DOMElement) {
                return 0;
            }

            $count = 0;
            foreach ($root->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'p') {
                    $count++;
                }
            }

            return $count;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }
}
