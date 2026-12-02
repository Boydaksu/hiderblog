<?php

declare(strict_types=1);

namespace Modules\CodeEmbeds;

use Core\App;
use Core\Event;
use Core\Response;

/**
 * Technical Blog & Rich Content Module (`modules/code_embeds`):
 *  - Server-side syntax highlighting (`CodeHighlighter`) + copy-to-clipboard code headers
 *  - Privacy-safe responsive embeds (`:::embed`) for YouTube, Vimeo, and CodePen
 *  - Accessible native `<dialog>` image lightbox rendered in `theme.footer`
 */
final class CodeEmbedsManager
{
    public function registerHooks(App $app): void
    {
        Event::filter('content.render', function (mixed $html, mixed $format = null, mixed $tocItems = null, mixed $context = null): string {
            $contentHtml = is_string($html) ? $html : '';
            if ($contentHtml === '') {
                return '';
            }

            $ctx = is_array($context) ? $context : [];
            $surface = (string) ($ctx['surface'] ?? 'frontend');
            if (in_array($surface, ['feed', 'email'], true)) {
                return $contentHtml;
            }

            return $this->enhanceHtml($contentHtml, (string) ($ctx['lang'] ?? 'tr'));
        }, priority: 15);

        Event::filter('theme.footer', function (mixed $footerHtml, mixed $lang = 'tr'): string {
            $base = is_string($footerHtml) ? $footerHtml : '';

            return $base . $this->renderLightboxDialog((string) $lang);
        }, priority: 20);
    }

    /**
     * Enhances rendered article HTML with CSP-safe embeds and highlighted copyable code blocks.
     */
    public function enhanceHtml(string $html, string $lang = 'tr'): string
    {
        if ($html === '') {
            return '';
        }

        // 1. Replace `:::embed` placeholders with responsive YouTube / Vimeo / CodePen iframes.
        if (str_contains($html, 'hb-embed-placeholder')) {
            $replaced = preg_replace_callback(
                '#<div\s+class="hb-embed-placeholder"([^>]*)>.*?</div>#si',
                static function (array $m) use ($lang): string {
                    $attrs = $m[1];
                    $url = '';
                    $title = '';
                    if (preg_match('/\sdata-embed-url="([^"]*)"/i', $attrs, $um) === 1) {
                        $url = html_entity_decode($um[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                    if (preg_match('/\sdata-embed-title="([^"]*)"/i', $attrs, $tm) === 1) {
                        $title = html_entity_decode($tm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }

                    return $url !== '' ? EmbedRenderer::render($url, $title, $lang) : '';
                },
                $html,
            );
            if (is_string($replaced)) {
                $html = $replaced;
            }
        }

        // 2. Highlight <pre><code> blocks and wrap with language + copy header.
        if (!str_contains($html, '<pre>')) {
            return $html;
        }

        $isEn = strtolower(trim($lang)) === 'en';
        $copyText = $isEn ? 'Copy' : 'Kopyala';
        $copiedText = $isEn ? 'Copied!' : 'Kopyalandı!';
        $copyAria = $isEn ? 'Copy code to clipboard' : 'Kodu panoya kopyala';

        $enhanced = preg_replace_callback(
            '#<pre><code(?:\s+class="([^"]*)")?>([\s\S]*?)</code></pre>#i',
            static function (array $m) use ($html, $copyText, $copiedText, $copyAria): string {
                $fullMatch = (string) ($m[0][0] ?? '');
                $offset = (int) ($m[0][1] ?? 0);
                $prefixSlice = substr($html, max(0, $offset - 240), min(240, $offset));
                if (str_contains($prefixSlice, 'data-code-block')) {
                    return $fullMatch;
                }

                $rawClassAttr = trim((string) ($m[1][0] ?? ''));
                $langSlug = '';
                if ($rawClassAttr !== '' && preg_match('/\blanguage-([a-zA-Z0-9_+\-]+)\b/', $rawClassAttr, $lm) === 1) {
                    $langSlug = CodeHighlighter::normalizeLanguage($lm[1]);
                }

                $rawCode = html_entity_decode((string) ($m[2][0] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $highlighted = CodeHighlighter::highlight($rawCode, $langSlug);
                $label = CodeHighlighter::displayLabel($langSlug);
                $classAttr = $langSlug !== '' ? ' class="language-' . Response::escape($langSlug) . '"' : '';

                return '<div class="hb-code-block" data-code-block>'
                    . '<div class="hb-code-head">'
                    . '<span class="hb-code-lang">' . Response::escape($label) . '</span>'
                    . '<button type="button" class="hb-code-copy" data-code-copy'
                    . ' data-copied-label="' . Response::escape($copiedText) . '"'
                    . ' aria-label="' . Response::escape($copyAria) . '">'
                    . Response::escape($copyText)
                    . '</button>'
                    . '</div>'
                    . '<pre><code' . $classAttr . '>' . $highlighted . '</code></pre>'
                    . '</div>';
            },
            $html,
            flags: PREG_OFFSET_CAPTURE,
        );

        return is_string($enhanced) ? $enhanced : $html;
    }

    /**
     * Emits the accessible `<dialog>` image lightbox container into the theme footer.
     */
    public function renderLightboxDialog(string $lang = 'tr'): string
    {
        $isEn = strtolower(trim($lang)) === 'en';
        $ariaLabel = $isEn ? 'Image preview' : 'Görsel önizleme';
        $closeLabel = $isEn ? 'Close preview' : 'Önizlemeyi kapat';
        $zoomLabel = $isEn ? 'Enlarge image' : 'Görseli büyüt';

        return sprintf(
            "\n" . '<dialog id="hb-lightbox" class="hb-lightbox" closedby="any" aria-label="%s" data-hb-lightbox data-zoom-label="%s">'
            . '<form method="dialog" class="hb-lightbox-bar"><button type="submit" class="hb-lightbox-close" aria-label="%s">×</button></form>'
            . '<figure class="hb-lightbox-figure"><img class="hb-lightbox-img" src="" alt="" data-lightbox-img><figcaption class="hb-lightbox-caption" data-lightbox-caption></figcaption></figure>'
            . '</dialog>',
            Response::escape($ariaLabel),
            Response::escape($zoomLabel),
            Response::escape($closeLabel),
        );
    }
}
