<?php

declare(strict_types=1);

namespace Modules\WpImporter;

/**
 * Immutable migration summary returned after a WordPress WXR (.xml) import run.
 */
final readonly class ImportReport
{
    /**
     * @param list<string> $warnings
     * @param list<string> $errors
     */
    public function __construct(
        public int $postsImported,
        public int $pagesImported,
        public int $taxonomiesImported,
        public int $mediaMigrated,
        public int $redirectsCreated,
        public int $commentsImported,
        public int $skipped,
        public array $warnings = [],
        public array $errors = [],
        public int $linksRewritten = 0,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'posts_imported' => $this->postsImported,
            'pages_imported' => $this->pagesImported,
            'taxonomies_imported' => $this->taxonomiesImported,
            'media_migrated' => $this->mediaMigrated,
            'redirects_created' => $this->redirectsCreated,
            'comments_imported' => $this->commentsImported,
            'skipped' => $this->skipped,
            'links_rewritten' => $this->linksRewritten,
            'warnings' => $this->warnings,
            'errors' => $this->errors,
        ];
    }
}
