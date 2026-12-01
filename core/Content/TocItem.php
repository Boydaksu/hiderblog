<?php

declare(strict_types=1);

namespace Core\Content;

/**
 * Immutable Table of Contents heading entry extracted server-side from H2/H3 tags.
 */
final readonly class TocItem
{
    public function __construct(
        public int $level,
        public string $id,
        public string $text,
    ) {}

    /**
     * @return array{level: int, id: string, text: string}
     */
    public function toArray(): array
    {
        return [
            'level' => $this->level,
            'id' => $this->id,
            'text' => $this->text,
        ];
    }
}
