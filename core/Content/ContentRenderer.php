<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Event;
use Core\Response;
use Core\Security\HtmlSanitizer;
use Core\Support\Slugger;
use JsonException;

/**
 * Zero-dependency server-side Content Renderer supporting Markdown, Lightweight JSON Blocks,
 * sanitized HTML, automatic Zero-JS H2/H3 Table of Contents (TOC), and Event::apply('content.render').
 */
final class ContentRenderer
{
    private const int WORDS_PER_MINUTE = 200;

    /**
     * Renders raw post/page content into XSS-safe HTML with anchored H2/H3 headings and Zero-JS TOC.
     *
     * @param array{toc_title?: string, min_toc_headings?: int, apply_filters?: bool, context?: array<string, mixed>} $options
     */
    public function render(string $content, string $format = 'markdown', array $options = []): RenderedContent
    {
        $normalizedFormat = strtolower(trim($format));
        $tocTitle = (string) ($options['toc_title'] ?? 'İçindekiler');
        $minTocHeadings = max(1, (int) ($options['min_toc_headings'] ?? 2));
        $applyFilters = (bool) ($options['apply_filters'] ?? true);
        /** @var array<string, mixed> $context */
        $context = is_array($options['context'] ?? null) ? $options['context'] : [];

        if ($applyFilters) {
            $filteredRaw = Event::apply('content.before_render', $content, $normalizedFormat, $context);
            if (is_string($filteredRaw)) {
                $content = $filteredRaw;
            }
        }

        $rawHtml = match ($normalizedFormat) {
            'blocks' => $this->blocksToHtml($content),
            'html' => $this->sanitizeHtml($content),
            default => $this->markdownToHtml($content),
        };
        $rawHtml = $this->wrapTables($rawHtml);

        ['html' => $anchoredHtml, 'toc_html' => $tocHtml, 'toc_items' => $tocItems] = $this->extractAndInjectToc(
            $rawHtml,
            $tocTitle,
            $minTocHeadings,
        );

        // Compute reading metrics strictly on article content before ad/widget filters inject extra markup
        $plainText = trim(preg_replace('/\s+/u', ' ', strip_tags($anchoredHtml)) ?? '');
        $wordCount = $plainText === '' ? 0 : count(preg_split('/\s+/u', $plainText, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $readingMinutes = max(1, (int) ceil($wordCount / self::WORDS_PER_MINUTE));

        $finalHtml = $anchoredHtml;
        if ($applyFilters) {
            $filtered = Event::apply('content.render', $anchoredHtml, $normalizedFormat, $tocItems, $context);
            if (is_string($filtered)) {
                $finalHtml = $filtered;
            }
        }

        return new RenderedContent(
            html: $finalHtml,
            tocHtml: $tocHtml,
            tocItems: $tocItems,
            wordCount: $wordCount,
            readingTimeMinutes: $readingMinutes,
        );
    }

    /**
     * Converts any stored content format cleanly into Markdown (for 2026 GEO /llms.txt & .md endpoints).
     */
    public function toMarkdown(string $content, string $format = 'markdown'): string
    {
        return match (strtolower(trim($format))) {
            'blocks' => $this->blocksToMarkdown($content),
            'html' => trim(strip_tags($content)),
            default => trim($content),
        };
    }

    /**
     * Parses Markdown into clean, XSS-safe semantic HTML5.
     */
    public function markdownToHtml(string $markdown): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);
        $lines = explode("\n", $normalized);
        $count = count($lines);
        $out = [];
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];
            $trimmed = trim($line);

            if ($trimmed === '') {
                $i++;
                continue;
            }

            // 1. Fenced code block (```lang)
            if (preg_match('/^```([a-zA-Z0-9_+\-]*)\s*$/', $trimmed, $fenceMatch) === 1) {
                $lang = strtolower(trim($fenceMatch[1]));
                $codeLines = [];
                $i++;
                while ($i < $count && !preg_match('/^```\s*$/', trim($lines[$i]))) {
                    $codeLines[] = $lines[$i];
                    $i++;
                }
                if ($i < $count) {
                    $i++;
                }
                $langAttr = $lang !== '' ? ' class="language-' . Response::escape($lang) . '"' : '';
                $out[] = '<pre><code' . $langAttr . '>' . Response::escape(implode("\n", $codeLines)) . '</code></pre>';
                continue;
            }

            // 1a. Built-in contact form directive (:::contact-form ... :::)
            if (preg_match('/^:::\s*contact-form\b.*$/i', $trimmed) === 1) {
                $i++;
                if ($i < $count && trim($lines[$i]) === ':::') {
                    $i++;
                }
                $out[] = '<div class="hb-contact-placeholder" data-hb-contact="1"></div>';
                continue;
            }

            // 1aa. Built-in embed directive (:::embed https://... Title :::)
            if (preg_match('/^:::\s*embed(?:\s+(.*))?$/i', $trimmed, $embedMatch) === 1) {
                $headerRest = trim((string) ($embedMatch[1] ?? ''));
                $embedUrl = '';
                $embedTitle = '';

                if ($headerRest !== '' && preg_match('#^https?://#i', $headerRest) === 1) {
                    $parts = preg_split('/\s+/', $headerRest, 2) ?: [$headerRest];
                    $embedUrl = trim((string) ($parts[0] ?? ''));
                    $embedTitle = trim((string) ($parts[1] ?? ''));
                    $i++;
                    if ($i < $count && trim($lines[$i]) === ':::') {
                        $i++;
                    }
                } else {
                    $embedTitle = $headerRest;
                    $i++;
                    while ($i < $count) {
                        $inner = trim($lines[$i]);
                        $i++;
                        if ($inner === ':::') {
                            break;
                        }
                        if ($embedUrl === '' && preg_match('#^https?://\S+#i', $inner) === 1) {
                            $parts = preg_split('/\s+/', $inner, 2) ?: [$inner];
                            $embedUrl = trim((string) ($parts[0] ?? ''));
                            if ($embedTitle === '' && !empty($parts[1])) {
                                $embedTitle = trim((string) $parts[1]);
                            }
                        }
                    }
                }

                $embedHtml = $this->renderEmbedBlock(['url' => $embedUrl, 'title' => $embedTitle]);
                if ($embedHtml !== '') {
                    $out[] = $embedHtml;
                }
                continue;
            }

            // 1b. Custom block container: ":::type Optional title" ... ":::"
            if (preg_match('/^:::\s*([a-z]+)\s*(.*)$/i', $trimmed, $dirMatch) === 1 && isset(self::DIRECTIVES[strtolower($dirMatch[1])])) {
                $type = strtolower($dirMatch[1]);
                $title = trim($dirMatch[2]);
                $bodyLines = [];
                $depth = 1;
                $i++;
                while ($i < $count) {
                    $inner = trim($lines[$i]);
                    if (preg_match('/^:::\s*[a-z]+/i', $inner) === 1) {
                        $depth++;
                    } elseif ($inner === ':::') {
                        $depth--;
                        if ($depth === 0) {
                            $i++;
                            break;
                        }
                    }
                    $bodyLines[] = $lines[$i];
                    $i++;
                }
                $out[] = $this->renderDirective($type, $title, implode("\n", $bodyLines));
                continue;
            }

            // 2. ATX Headings (# to ######)
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*$/', $trimmed, $hMatch) === 1) {
                $level = strlen($hMatch[1]);
                $text = $this->parseInline($hMatch[2]);
                $out[] = sprintf('<h%d>%s</h%d>', $level, $text, $level);
                $i++;
                continue;
            }

            // 3. Explicit Paywall Break Marker ([paywall], <!-- paywall -->, <!-- more -->)
            if (preg_match('/^(?:\[paywall\]|<!--\s*(?:paywall|more)\s*-->)$/i', $trimmed) === 1) {
                $out[] = ContentLocker::MARKER_HTML;
                $i++;
                continue;
            }

            // 3b. Horizontal rule
            if (preg_match('/^(?:---+|\*\*\*+|___+)$/', $trimmed) === 1) {
                $out[] = '<hr>';
                $i++;
                continue;
            }

            // 4. Callout or Blockquote (> ...)
            if (str_starts_with($trimmed, '>')) {
                $quoteLines = [];
                while ($i < $count && str_starts_with(trim($lines[$i]), '>')) {
                    $quoteLines[] = preg_replace('/^\s*>\s?/', '', $lines[$i]) ?? '';
                    $i++;
                }

                $firstQuote = trim($quoteLines[0] ?? '');
                if (preg_match('/^\[!(NOTE|TIP|IMPORTANT|WARNING)\]\s*(.*)$/i', $firstQuote, $alertMatch) === 1) {
                    $tone = strtolower($alertMatch[1]);
                    $rest = array_slice($quoteLines, 1);
                    if ($alertMatch[2] !== '') {
                        array_unshift($rest, $alertMatch[2]);
                    }
                    $label = match ($tone) {
                        'tip' => 'İpucu',
                        'important' => 'Önemli',
                        'warning' => 'Uyarı',
                        default => 'Not',
                    };
                    $body = $this->parseInline(implode("\n", $rest));
                    $out[] = sprintf(
                        '<aside class="callout callout-%s"><strong class="callout-title">%s</strong><p>%s</p></aside>',
                        $tone,
                        Response::escape($label),
                        nl2br($body, false),
                    );
                } else {
                    $quoteHtml = $this->markdownToHtml(implode("\n", $quoteLines));
                    $out[] = '<blockquote>' . $quoteHtml . '</blockquote>';
                }
                continue;
            }

            // 5. GFM Table (header + divider row)
            if (
                str_contains($trimmed, '|')
                && $i + 1 < $count
                && preg_match('/^\|?\s*:?-{3,}:?\s*(?:\|\s*:?-{3,}:?\s*)+\|?$/', trim($lines[$i + 1])) === 1
            ) {
                $headers = $this->splitTableRow($trimmed);
                $i += 2;
                $bodyRows = [];
                while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                    $bodyRows[] = $this->splitTableRow(trim($lines[$i]));
                    $i++;
                }

                $thead = '<thead><tr>';
                foreach ($headers as $cell) {
                    $thead .= '<th>' . $this->parseInline($cell) . '</th>';
                }
                $thead .= '</tr></thead>';

                $tbody = '<tbody>';
                foreach ($bodyRows as $row) {
                    $tbody .= '<tr>';
                    foreach ($headers as $colIdx => $_) {
                        $tbody .= '<td>' . $this->parseInline($row[$colIdx] ?? '') . '</td>';
                    }
                    $tbody .= '</tr>';
                }
                $tbody .= '</tbody>';

                $out[] = '<div class="table-wrap"><table>' . $thead . $tbody . '</table></div>';
                continue;
            }

            // 6. Unordered List (-, *, +)
            if (preg_match('/^[-*+]\s+(.+)$/', $trimmed) === 1) {
                $items = [];
                while ($i < $count && preg_match('/^\s*[-*+]\s+(.+)$/', $lines[$i], $liMatch) === 1) {
                    $items[] = '<li>' . $this->parseInline(trim($liMatch[1])) . '</li>';
                    $i++;
                }
                $out[] = '<ul>' . implode('', $items) . '</ul>';
                continue;
            }

            // 7. Ordered List (1. ...)
            if (preg_match('/^\d+\.\s+(.+)$/', $trimmed) === 1) {
                $items = [];
                while ($i < $count && preg_match('/^\s*\d+\.\s+(.+)$/', $lines[$i], $liMatch) === 1) {
                    $items[] = '<li>' . $this->parseInline(trim($liMatch[1])) . '</li>';
                    $i++;
                }
                $out[] = '<ol>' . implode('', $items) . '</ol>';
                continue;
            }

            // 8. Paragraph (collect contiguous lines until blank line or block starter)
            $paraLines = [];
            while ($i < $count) {
                $cur = trim($lines[$i]);
                if (
                    $cur === ''
                    || str_starts_with($cur, '```')
                    || preg_match('/^#{1,6}\s+/', $cur) === 1
                    || str_starts_with($cur, '>')
                    || preg_match('/^(?:---+|\*\*\*+|___+)$/', $cur) === 1
                    || preg_match('/^[-*+]\s+/', $cur) === 1
                    || preg_match('/^\d+\.\s+/', $cur) === 1
                    || preg_match('/^(?:\[paywall\]|<!--\s*(?:paywall|more)\s*-->)$/i', $cur) === 1
                    || preg_match('/^:::\s*contact-form\b/i', $cur) === 1
                    || preg_match('/^:::\s*embed\b/i', $cur) === 1
                    || ($paraLines !== [] && preg_match('/^:::\s*([a-z]+)/i', $cur, $dm) === 1 && isset(self::DIRECTIVES[strtolower($dm[1])]))
                ) {
                    break;
                }
                $paraLines[] = $cur;
                $i++;
            }

            if ($paraLines !== []) {
                $out[] = '<p>' . $this->parseInline(implode("\n", $paraLines)) . '</p>';
            }
        }

        return implode("\n", $out);
    }

    /** Supported ":::type" containers and their default (Turkish) titles. */
    private const array DIRECTIVES = [
        'info' => 'Bilgi',
        'note' => 'Not',
        'tip' => 'İpucu',
        'important' => 'Önemli',
        'warning' => 'Uyarı',
        'summary' => 'Özet',
        'faq' => 'Sıkça Sorulan Sorular',
        'steps' => 'Adım Adım',
        'pros' => 'Artılar',
        'cons' => 'Eksiler',
    ];

    /**
     * Renders a ":::type" container. Bodies are Markdown (nesting allowed); everything is escaped
     * by the regular Markdown path, so containers cannot inject raw HTML.
     */
    private function renderDirective(string $type, string $title, string $body): string
    {
        $label = Response::escape($title !== '' ? $title : self::DIRECTIVES[$type]);

        switch ($type) {
            case 'info':
            case 'note':
            case 'tip':
            case 'important':
            case 'warning':
                $tone = $type === 'info' ? 'note' : $type;

                return sprintf('<aside class="callout callout-%s"><strong class="callout-title">%s</strong>%s</aside>', $tone, $label, $this->markdownToHtml($body));

            case 'summary':
                return sprintf('<aside class="summary-box"><strong class="summary-title">%s</strong>%s</aside>', $label, $this->markdownToHtml($body));

            case 'faq':
                // "### Question" lines start items; the text until the next one is the answer.
                $items = '';
                foreach (preg_split('/^###\s+/m', "\n" . trim($body)) ?: [] as $chunk) {
                    $chunk = trim($chunk);
                    if ($chunk === '') {
                        continue;
                    }
                    [$question, $answer] = array_pad(explode("\n", $chunk, 2), 2, '');
                    if (trim($answer) === '') {
                        continue;
                    }
                    $items .= sprintf(
                        '<details class="faq-item"><summary>%s</summary><div class="faq-answer">%s</div></details>',
                        $this->parseInline(trim($question)),
                        $this->markdownToHtml($answer),
                    );
                }

                return sprintf('<section class="faq-block"><h2 class="faq-title">%s</h2>%s</section>', $label, $items);

            case 'steps':
                // "### Step title" lines start steps; plain lists also work.
                if (preg_match('/^###\s+/m', $body) !== 1) {
                    return sprintf('<section class="steps-block"><strong class="steps-title">%s</strong>%s</section>', $label, $this->markdownToHtml($body));
                }
                $steps = '';
                foreach (preg_split('/^###\s+/m', "\n" . trim($body)) ?: [] as $chunk) {
                    $chunk = trim($chunk);
                    if ($chunk === '') {
                        continue;
                    }
                    [$stepTitle, $stepBody] = array_pad(explode("\n", $chunk, 2), 2, '');
                    $steps .= sprintf('<li><strong>%s</strong>%s</li>', $this->parseInline(trim($stepTitle)), $this->markdownToHtml($stepBody));
                }

                return sprintf('<section class="steps-block"><strong class="steps-title">%s</strong><ol class="steps">%s</ol></section>', $label, $steps);

            case 'pros':
            case 'cons':
                return sprintf('<aside class="%s-box"><strong class="%s-title">%s</strong>%s</aside>', $type, $type, $label, $this->markdownToHtml($body));
        }

        return $this->markdownToHtml($body);
    }

    /**
     * Renders lightweight JSON blocks into clean, XSS-safe semantic HTML5.
     */
    public function blocksToHtml(string $json): string
    {
        $blocks = $this->decodeBlocks($json);
        if ($blocks === []) {
            return '';
        }

        $out = [];
        foreach ($blocks as $block) {
            $type = strtolower((string) ($block['type'] ?? 'paragraph'));
            /** @var array<string, mixed> $data */
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];

            $rendered = match ($type) {
                'heading' => $this->renderHeadingBlock($data),
                'paragraph' => $this->renderParagraphBlock($data),
                'callout' => $this->renderCalloutBlock($data),
                'list' => $this->renderListBlock($data),
                'code' => $this->renderCodeBlock($data),
                'quote' => $this->renderQuoteBlock($data),
                'image' => $this->renderImageBlock($data),
                'faq' => $this->renderFaqBlock($data),
                'embed' => $this->renderEmbedBlock($data),
                'paywall' => ContentLocker::MARKER_HTML,
                'divider' => '<hr>',
                default => '',
            };

            if ($rendered !== '') {
                $out[] = $rendered;
            }
        }

        return implode("\n", $out);
    }

    /**
     * Converts lightweight JSON blocks into clean Markdown (for GEO .md endpoints & editor mode switching).
     */
    public function blocksToMarkdown(string $json): string
    {
        $blocks = $this->decodeBlocks($json);
        if ($blocks === []) {
            return '';
        }

        $parts = [];
        foreach ($blocks as $block) {
            $type = strtolower((string) ($block['type'] ?? 'paragraph'));
            /** @var array<string, mixed> $data */
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];

            $md = match ($type) {
                'heading' => str_repeat('#', max(2, min(4, (int) ($data['level'] ?? 2)))) . ' ' . trim((string) ($data['text'] ?? '')),
                'paragraph' => trim((string) ($data['text'] ?? '')),
                'callout' => sprintf("> [!%s]\n> %s", strtoupper((string) ($data['tone'] ?? 'NOTE')), str_replace("\n", "\n> ", trim((string) ($data['text'] ?? '')))),
                'list' => $this->listBlockToMarkdown($data),
                'code' => sprintf("```%s\n%s\n```", trim((string) ($data['language'] ?? '')), (string) ($data['code'] ?? '')),
                'quote' => '> ' . str_replace("\n", "\n> ", trim((string) ($data['text'] ?? ''))),
                'image' => sprintf('![%s](%s)', trim((string) ($data['alt'] ?? '')), trim((string) ($data['url'] ?? ''))),
                'faq' => sprintf("### %s\n\n%s", trim((string) ($data['question'] ?? '')), trim((string) ($data['answer'] ?? ''))),
                'embed' => trim(sprintf(':::embed %s %s', trim((string) ($data['url'] ?? '')), trim((string) ($data['title'] ?? '')))),
                'paywall' => '[paywall]',
                'divider' => '---',
                default => '',
            };

            if ($md !== '') {
                $parts[] = $md;
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * Puts every table that is not already inside a scroll wrapper into one, so wide tables
     * from HTML/blocks content scroll inside the text column instead of spilling under the
     * sticky table of contents. Nested tables are left alone.
     */
    public function wrapTables(string $html): string
    {
        if (stripos($html, '<table') === false) {
            return $html;
        }

        return preg_replace_callback(
            '#(<div class="table-wrap">\s*)?<table\b.*?</table>#is',
            static function (array $m): string {
                if (($m[1] ?? '') !== '' || substr_count(strtolower($m[0]), '<table') > 1) {
                    return $m[0];
                }

                return '<div class="table-wrap">' . $m[0] . '</div>';
            },
            $html,
        ) ?? $html;
    }

    /**
     * Sanitizes raw HTML using the centralized strict HTML5 allowlist sanitizer.
     */
    public function sanitizeHtml(string $html): string
    {
        return HtmlSanitizer::clean($html);
    }

    /**
     * Extracts H2 and H3 headings, injects deterministic unique IDs into HTML,
     * and generates a Zero-JS <nav class="toc"> using native <details>/<summary>.
     *
     * @return array{html: string, toc_html: string, toc_items: list<TocItem>}
     */
    public function extractAndInjectToc(
        string $html,
        string $tocTitle = 'İçindekiler',
        int $minHeadings = 2,
    ): array {
        $items = [];
        $usedIds = [];

        $anchored = preg_replace_callback(
            '#<h([23])(\b[^>]*)>(.*?)</h\1>#is',
            static function (array $match) use (&$items, &$usedIds): string {
                $level = (int) $match[1];
                $attrs = $match[2];
                $innerHtml = $match[3];
                $plainText = trim(html_entity_decode(strip_tags($innerHtml), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

                if ($plainText === '') {
                    return $match[0];
                }

                $existingId = null;
                if (preg_match('/\bid\s*=\s*["\']([a-zA-Z0-9_\-]+)["\']/i', $attrs, $idMatch) === 1) {
                    $existingId = $idMatch[1];
                }

                $baseId = $existingId ?? Slugger::slugify($plainText, 'bolum', 80);
                $id = $baseId;
                $suffix = 2;
                while (isset($usedIds[$id])) {
                    $id = $baseId . '-' . $suffix;
                    $suffix++;
                }
                $usedIds[$id] = true;

                $items[] = new TocItem($level, $id, $plainText);

                if ($existingId !== null) {
                    $newAttrs = preg_replace('/\bid\s*=\s*["\'][^"\']*["\']/i', 'id="' . Response::escape($id) . '"', $attrs, 1) ?? $attrs;
                } else {
                    $newAttrs = ' id="' . Response::escape($id) . '"' . $attrs;
                }

                return sprintf('<h%d%s>%s</h%d>', $level, $newAttrs, $innerHtml, $level);
            },
            $html,
        ) ?? $html;

        if (count($items) < $minHeadings) {
            return [
                'html' => $anchored,
                'toc_html' => '',
                'toc_items' => $items,
            ];
        }

        $tocHtml = $this->buildZeroJsTocHtml($items, $tocTitle);

        return [
            'html' => $anchored,
            'toc_html' => $tocHtml,
            'toc_items' => $items,
        ];
    }

    /**
     * Builds a nested, semantic Zero-JS TOC using native <details open><summary>...</summary>.
     *
     * @param list<TocItem> $items
     */
    private function buildZeroJsTocHtml(array $items, string $tocTitle): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $listHtml = '<ol class="toc-list">';
        $inH2 = false;
        $inSubList = false;

        foreach ($items as $item) {
            $link = sprintf('<a href="#%s">%s</a>', $e($item->id), $e($item->text));

            if ($item->level === 2) {
                if ($inSubList) {
                    $listHtml .= '</ol>';
                    $inSubList = false;
                }
                if ($inH2) {
                    $listHtml .= '</li>';
                }
                $listHtml .= '<li class="toc-item toc-h2">' . $link;
                $inH2 = true;
            } else {
                if ($inH2) {
                    if (!$inSubList) {
                        $listHtml .= '<ol class="toc-sublist">';
                        $inSubList = true;
                    }
                    $listHtml .= '<li class="toc-item toc-h3">' . $link . '</li>';
                } else {
                    $listHtml .= '<li class="toc-item toc-h3">' . $link . '</li>';
                }
            }
        }

        if ($inSubList) {
            $listHtml .= '</ol>';
        }
        if ($inH2) {
            $listHtml .= '</li>';
        }
        $listHtml .= '</ol>';

        $safeTitle = $e($tocTitle);

        return sprintf(
            '<nav class="toc" aria-label="%s"><details open><summary class="toc-title">%s</summary>%s</details></nav>',
            $safeTitle,
            $safeTitle,
            $listHtml,
        );
    }

    /**
     * Parses inline Markdown constructs on XSS-escaped text with code-span protection.
     */
    private function parseInline(string $text): string
    {
        $nonce = bin2hex(random_bytes(4));
        $codePlaceholders = [];
        $imgPlaceholders = [];
        $linkPlaceholders = [];

        // Protect inline code spans first so formatting inside backticks isn't altered
        $escaped = preg_replace_callback(
            '/`([^`]+)`/',
            static function (array $m) use (&$codePlaceholders, $nonce): string {
                $token = '%%HB_CODE_' . $nonce . '_' . count($codePlaceholders) . '%%';
                $codePlaceholders[$token] = '<code>' . Response::escape($m[1]) . '</code>';
                return $token;
            },
            $text,
        ) ?? $text;

        $escaped = Response::escape($escaped);

        // Images: ![alt](url) - support balanced parens in URL
        $escaped = preg_replace_callback(
            '/!\[([^\]]*)\]\(((?:[^()\s]+|\([^()\s]*\))+)(?:\s+&quot;([^&]*)&quot;)?\)/',
            function (array $m) use (&$imgPlaceholders, $nonce): string {
                $alt = $m[1];
                $url = $this->sanitizeUrl(html_entity_decode($m[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                if ($url === '') {
                    return $alt;
                }
                $titleAttr = isset($m[3]) && $m[3] !== '' ? ' title="' . $m[3] . '"' : '';
                $token = '%%HB_IMG_' . $nonce . '_' . count($imgPlaceholders) . '%%';
                $imgPlaceholders[$token] = sprintf('<img src="%s" alt="%s"%s loading="lazy" decoding="async">', Response::escape($url), $alt, $titleAttr);
                return $token;
            },
            $escaped,
        ) ?? $escaped;

        // Links: [label](url) - support balanced parens in URL
        $escaped = preg_replace_callback(
            '/\[([^\]]+)\]\(((?:[^()\s]+|\([^()\s]*\))+)\)/',
            function (array $m) use (&$linkPlaceholders, $nonce): string {
                $label = $m[1];
                $rawUrl = html_entity_decode($m[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $url = $this->sanitizeUrl($rawUrl);
                if ($url === '') {
                    return $label;
                }
                $isExternal = str_starts_with($url, 'http://') || str_starts_with($url, 'https://');
                $relAttr = $isExternal ? ' rel="noopener noreferrer"' : '';
                $token = '%%HB_LINK_' . $nonce . '_' . count($linkPlaceholders) . '%%';
                $linkPlaceholders[$token] = sprintf('<a href="%s"%s>%s</a>', Response::escape($url), $relAttr, $label);
                return $token;
            },
            $escaped,
        ) ?? $escaped;

        // Bold (**text** or __text__)
        $escaped = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/__(.+?)__/s', '<strong>$1</strong>', $escaped) ?? $escaped;

        // Italic (*text* or _text_)
        $escaped = preg_replace('/(?<!\*)\*(?!\s)(.+?)(?<!\s)\*(?!\*)/s', '<em>$1</em>', $escaped) ?? $escaped;

        // Strikethrough (~~text~~)
        $escaped = preg_replace('/~~(.+?)~~/s', '<del>$1</del>', $escaped) ?? $escaped;

        // Preserve hard line breaks inside paragraphs
        $escaped = str_replace("\n", '<br>', $escaped);

        // Restore protected links first (so that any nested image tokens inside links are exposed)
        if ($linkPlaceholders !== []) {
            $escaped = strtr($escaped, $linkPlaceholders);
        }

        // Restore protected images second (expanding standalone and nested images)
        if ($imgPlaceholders !== []) {
            $escaped = strtr($escaped, $imgPlaceholders);
        }

        // Restore protected inline code spans last
        if ($codePlaceholders !== []) {
            $escaped = strtr($escaped, $codePlaceholders);
        }

        return $escaped;
    }

    /**
     * Allows only safe relative, anchor, http(s), and mailto URLs. Blocks javascript:/vbscript:/data:.
     */
    public function sanitizeUrl(string $url): string
    {
        return HtmlSanitizer::cleanUrl($url);
    }

    /**
     * @return list<string>
     */
    private function splitTableRow(string $row): array
    {
        $trimmed = trim($row, " \t|");

        return array_map('trim', explode('|', $trimmed));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function decodeBlocks(string $json): array
    {
        $trimmed = trim($json);
        if ($trimmed === '') {
            return [];
        }

        try {
            $decoded = json_decode($trimmed, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [['type' => 'paragraph', 'data' => ['text' => $trimmed]]];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $list = isset($decoded['blocks']) && is_array($decoded['blocks']) ? $decoded['blocks'] : $decoded;

        return array_values(array_filter($list, static fn(mixed $item): bool => is_array($item)));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderHeadingBlock(array $data): string
    {
        $level = max(2, min(4, (int) ($data['level'] ?? 2)));
        $text = trim((string) ($data['text'] ?? ''));

        return $text === '' ? '' : sprintf('<h%d>%s</h%d>', $level, $this->parseInline($text), $level);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderParagraphBlock(array $data): string
    {
        $text = trim((string) ($data['text'] ?? ''));

        return $text === '' ? '' : '<p>' . $this->parseInline($text) . '</p>';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderCalloutBlock(array $data): string
    {
        $tone = strtolower(trim((string) ($data['tone'] ?? 'note')));
        if (!in_array($tone, ['note', 'tip', 'important', 'warning'], true)) {
            $tone = 'note';
        }
        $title = trim((string) ($data['title'] ?? ''));
        $text = trim((string) ($data['text'] ?? ''));
        if ($title === '' && $text === '') {
            return '';
        }

        $titleHtml = $title !== '' ? '<strong class="callout-title">' . Response::escape($title) . '</strong>' : '';
        $bodyHtml = $text !== '' ? '<p>' . $this->parseInline($text) . '</p>' : '';

        return sprintf('<aside class="callout callout-%s">%s%s</aside>', $tone, $titleHtml, $bodyHtml);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderListBlock(array $data): string
    {
        $style = strtolower((string) ($data['style'] ?? 'unordered')) === 'ordered' ? 'ol' : 'ul';
        $rawItems = $data['items'] ?? [];
        if (is_string($rawItems)) {
            $rawItems = preg_split('/\r?\n/', $rawItems) ?: [];
        }
        if (!is_array($rawItems)) {
            return '';
        }

        $lis = [];
        foreach ($rawItems as $item) {
            $clean = trim((string) $item);
            if ($clean !== '') {
                $lis[] = '<li>' . $this->parseInline($clean) . '</li>';
            }
        }

        return $lis === [] ? '' : sprintf('<%s>%s</%s>', $style, implode('', $lis), $style);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderCodeBlock(array $data): string
    {
        $code = (string) ($data['code'] ?? '');
        if ($code === '') {
            return '';
        }
        $lang = preg_replace('/[^a-zA-Z0-9_+\-]/', '', (string) ($data['language'] ?? '')) ?? '';
        $langAttr = $lang !== '' ? ' class="language-' . Response::escape(strtolower($lang)) . '"' : '';

        return '<pre><code' . $langAttr . '>' . Response::escape($code) . '</code></pre>';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderQuoteBlock(array $data): string
    {
        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '') {
            return '';
        }
        $cite = trim((string) ($data['citation'] ?? ''));
        $citeHtml = $cite !== '' ? '<cite>' . Response::escape($cite) . '</cite>' : '';

        return '<blockquote><p>' . $this->parseInline($text) . '</p>' . $citeHtml . '</blockquote>';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderImageBlock(array $data): string
    {
        $url = $this->sanitizeUrl((string) ($data['url'] ?? ''));
        if ($url === '') {
            return '';
        }
        $alt = Response::escape(trim((string) ($data['alt'] ?? '')));
        $caption = trim((string) ($data['caption'] ?? ''));
        $img = sprintf('<img src="%s" alt="%s" loading="lazy" decoding="async">', Response::escape($url), $alt);

        if ($caption !== '') {
            return '<figure>' . $img . '<figcaption>' . Response::escape($caption) . '</figcaption></figure>';
        }

        return '<figure>' . $img . '</figure>';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFaqBlock(array $data): string
    {
        $question = trim((string) ($data['question'] ?? ''));
        $answer = trim((string) ($data['answer'] ?? ''));
        if ($question === '' || $answer === '') {
            return '';
        }

        return sprintf(
            '<details class="faq-item"><summary>%s</summary><div class="faq-answer"><p>%s</p></div></details>',
            Response::escape($question),
            $this->parseInline($answer),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderEmbedBlock(array $data): string
    {
        $cleanUrl = HtmlSanitizer::cleanUrl((string) ($data['url'] ?? ''));
        if (!preg_match('#^https?://#i', $cleanUrl)) {
            return '';
        }

        $title = trim((string) ($data['title'] ?? ''));
        $label = $title !== '' ? $title : $cleanUrl;

        return sprintf(
            '<div class="hb-embed-placeholder" data-embed-url="%s" data-embed-title="%s">'
            . '<a href="%s" rel="noopener noreferrer nofollow" target="_blank">%s</a></div>',
            Response::escape($cleanUrl),
            Response::escape($title),
            Response::escape($cleanUrl),
            Response::escape($label),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function listBlockToMarkdown(array $data): string
    {
        $ordered = strtolower((string) ($data['style'] ?? 'unordered')) === 'ordered';
        $rawItems = $data['items'] ?? [];
        if (is_string($rawItems)) {
            $rawItems = preg_split('/\r?\n/', $rawItems) ?: [];
        }
        if (!is_array($rawItems)) {
            return '';
        }

        $lines = [];
        $idx = 1;
        foreach ($rawItems as $item) {
            $clean = trim((string) $item);
            if ($clean === '') {
                continue;
            }
            $lines[] = $ordered ? ($idx++ . '. ' . $clean) : ('- ' . $clean);
        }

        return implode("\n", $lines);
    }
}
