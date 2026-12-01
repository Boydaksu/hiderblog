<?php

declare(strict_types=1);

namespace Core\Content;

/**
 * Immutable result of server-side content rendering with Zero-JS TOC and reading metrics.
 */
final readonly class RenderedContent
{
    /**
     * @param list<TocItem> $tocItems
     */
    public function __construct(
        public string $html,
        public string $tocHtml,
        public array $tocItems,
        public int $wordCount,
        public int $readingTimeMinutes,
    ) {}

    /**
     * @return array{html: string, toc_html: string, toc_items: list<array{level: int, id: string, text: string}>, word_count: int, reading_time: int}
     */
    public function toArray(): array
    {
        return [
            'html' => $this->html,
            'toc_html' => $this->tocHtml,
            'toc_items' => array_map(static fn(TocItem $item): array => $item->toArray(), $this->tocItems),
            'word_count' => $this->wordCount,
            'reading_time' => $this->readingTimeMinutes,
        ];
    }
}
