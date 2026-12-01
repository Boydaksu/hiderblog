<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Database;
use Core\Enums\LockType;
use Core\Enums\PostStatus;
use Core\Enums\PostType;
use Core\Event;
use Core\Security\HtmlSanitizer;
use Core\Support\Slugger;
use InvalidArgumentException;

/**
 * PDO repository for Posts & Pages with i18n translation_group_id linking
 * and lightweight revision history capped strictly at the latest 5 revisions.
 */
final class PostRepository
{
    public const int MAX_REVISIONS = 5;

    private const array ALLOWED_FORMATS = ['markdown', 'html', 'blocks'];

    private const array ALLOWED_SCHEMAS = ['Article', 'HowTo', 'FAQPage', 'NewsArticle'];

    public function __construct(
        private readonly Database $db,
        private readonly TaxonomyRepository $taxonomies,
    ) {}

    /**
     * Lists posts/pages with filters, author display name, and pagination metadata.
     *
     * @param array{type?: string, status?: string, lang?: string, search?: string, author_id?: int} $filters
     * @return array{items: list<array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function list(array $filters = [], int $page = 1, int $perPage = 20): array
    {
        $qb = $this->db->table('posts', 'p')
            ->select(
                'p.id',
                'p.author_id',
                'p.type',
                'p.status',
                'p.lang',
                'p.translation_group_id',
                'p.slug',
                'p.title',
                'p.content_format',
                'p.published_at',
                'p.updated_at',
                'p.created_at',
                'u.display_name AS author_name',
            )
            ->leftJoin('users', 'p.author_id', '=', 'u.id', 'u');

        if (isset($filters['type']) && $filters['type'] !== '') {
            $qb->where('p.type', PostType::fromString($filters['type'])->value);
        }

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== 'all') {
            $qb->where('p.status', PostStatus::fromString($filters['status'])->value);
        } elseif (($filters['status'] ?? '') === '') {
            $qb->where('p.status', '!=', PostStatus::TRASH->value);
        }

        if (isset($filters['lang']) && $filters['lang'] !== '' && $filters['lang'] !== 'all') {
            $qb->where('p.lang', $this->normalizeLang($filters['lang']));
        }

        if (isset($filters['author_id']) && $filters['author_id'] > 0) {
            $qb->where('p.author_id', $filters['author_id']);
        }

        if (isset($filters['search']) && trim($filters['search']) !== '') {
            $needle = '%' . trim($filters['search']) . '%';
            $qb->where('p.title', 'LIKE', $needle);
        }

        $qb->orderBy('p.updated_at', 'DESC')->orderBy('p.id', 'DESC');

        $result = $qb->paginate($page, $perPage);

        // Hydrate sibling translation locales for listed items in a single query
        $groupIds = [];
        foreach ($result['items'] as $item) {
            if (!empty($item['translation_group_id'])) {
                $groupIds[] = (int) $item['translation_group_id'];
            }
        }

        $groupMap = $this->translationsByGroups($groupIds);
        foreach ($result['items'] as &$item) {
            $gid = (int) ($item['translation_group_id'] ?? 0);
            $item['translations'] = $gid > 0 ? ($groupMap[$gid] ?? []) : [];
        }
        unset($item);

        return $result;
    }

    /**
     * Finds a single post/page by ID along with attached taxonomy IDs and translation siblings.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $post = $this->db->table('posts', 'p')
            ->select('p.*', 'u.display_name AS author_name')
            ->leftJoin('users', 'p.author_id', '=', 'u.id', 'u')
            ->where('p.id', $id)
            ->first();

        if ($post === null) {
            return null;
        }

        $attached = $this->taxonomies->forPost($id);
        $post['taxonomies'] = $attached;
        $post['taxonomy_ids'] = array_map(static fn(array $t): int => (int) $t['id'], $attached);

        $groupId = (int) ($post['translation_group_id'] ?? 0);
        $post['translations'] = $groupId > 0 ? $this->translations($groupId) : [];

        return $post;
    }

    /**
     * Finds a post/page by language and slug (used by public frontend routes like /{lang}/{slug}).
     *
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $lang, string $slug, ?PostStatus $status = PostStatus::PUBLISHED): ?array
    {
        $qb = $this->db->table('posts', 'p')
            ->select('p.*', 'u.display_name AS author_name', 'u.bio AS author_bio', 'u.avatar_url AS author_avatar')
            ->leftJoin('users', 'p.author_id', '=', 'u.id', 'u')
            ->where('p.lang', $this->normalizeLang($lang))
            ->where('p.slug', strtolower(trim($slug)));

        if ($status !== null) {
            $qb->where('p.status', $status->value);
        }

        $post = $qb->first();
        if ($post === null) {
            return null;
        }

        $id = (int) $post['id'];
        $post['taxonomies'] = $this->taxonomies->forPost($id);
        $groupId = (int) ($post['translation_group_id'] ?? 0);
        if ($groupId > 0) {
            $allTrans = $this->translations($groupId);
            $post['translations'] = array_filter(
                $allTrans,
                static fn(array $t): bool => ($t['status'] ?? '') === PostStatus::PUBLISHED->value,
            );
        } else {
            $post['translations'] = [];
        }

        return $post;
    }

    /**
     * Creates a new post or page, initializes/links translation_group_id, and syncs taxonomies.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data, int $authorId): int
    {
        $payload = $this->validateAndPrepare($data, null);
        $payload['author_id'] = $authorId;

        $sourcePostId = is_numeric($data['translate_from'] ?? null) ? (int) $data['translate_from'] : 0;
        $explicitGroupId = is_numeric($data['translation_group_id'] ?? null) ? (int) $data['translation_group_id'] : 0;

        /** @var list<int> $taxonomyIds */
        $taxonomyIds = is_array($data['taxonomy_ids'] ?? null) ? array_map('intval', $data['taxonomy_ids']) : [];
        $canEditSource = !empty($data['can_edit_source']);

        $newId = $this->db->transaction(function (Database $tx) use ($payload, $sourcePostId, $explicitGroupId, $taxonomyIds, $authorId, $canEditSource): int {
            $groupId = null;

            if ($sourcePostId > 0) {
                $source = $tx->table('posts')->select('id', 'translation_group_id', 'author_id')->where('id', $sourcePostId)->first();
                if ($source !== null) {
                    $groupId = !empty($source['translation_group_id'])
                        ? (int) $source['translation_group_id']
                        : (int) $source['id'];

                    if (empty($source['translation_group_id']) && ($canEditSource || (int) $source['author_id'] === $authorId)) {
                        $tx->table('posts')
                            ->where('id', (int) $source['id'])
                            ->update(['translation_group_id' => $groupId]);
                    }
                }
            } elseif ($explicitGroupId > 0) {
                $groupId = $explicitGroupId;
            }

            $payload['translation_group_id'] = $groupId;
            $insertedId = $tx->insert('posts', $payload);

            // Every standalone post initializes its own translation_group_id so future translations link effortlessly
            if ($groupId === null) {
                $tx->table('posts')
                    ->where('id', $insertedId)
                    ->update(['translation_group_id' => $insertedId]);
            }

            $this->taxonomies->syncForPost($insertedId, $taxonomyIds);

            return $insertedId;
        });

        $created = $this->findById($newId);
        if ($created !== null) {
            if (($created['status'] ?? '') === PostStatus::PUBLISHED->value) {
                Event::dispatch('post.published', $created, 'create');
            }
            Event::dispatch('post.after_save', $created, 'create');
        }

        return $newId;
    }

    /**
     * Updates an existing post or page, recording a lightweight revision (max 5 kept) when title/content changes.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data, int $editorId): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $payload = $this->validateAndPrepare($data, $id, $existing);
        $payload['updated_at'] = gmdate('Y-m-d H:i:s');

        $hasTaxonomiesKey = array_key_exists('taxonomy_ids', $data);
        /** @var list<int> $taxonomyIds */
        $taxonomyIds = $hasTaxonomiesKey && is_array($data['taxonomy_ids'])
            ? array_map('intval', $data['taxonomy_ids'])
            : [];

        $contentChanged = ($existing['title'] !== $payload['title']) || ($existing['content'] !== $payload['content']);

        $this->db->transaction(function (Database $tx) use ($id, $existing, $payload, $editorId, $contentChanged, $hasTaxonomiesKey, $taxonomyIds): void {
            if ($contentChanged) {
                $this->recordRevisionSnapshot(
                    postId: $id,
                    authorId: $editorId,
                    title: (string) $existing['title'],
                    content: (string) $existing['content'],
                );
            }

            $tx->table('posts')->where('id', $id)->update($payload);

            if ($hasTaxonomiesKey) {
                $this->taxonomies->syncForPost($id, $taxonomyIds);
            }
        });

        $updated = $this->findById($id);
        if ($updated !== null) {
            if (
                ($existing['status'] === PostStatus::PUBLISHED->value || $updated['status'] === PostStatus::PUBLISHED->value)
                && (($existing['slug'] !== $updated['slug']) || ($existing['lang'] !== $updated['lang']))
            ) {
                Event::dispatch(
                    'post.slug_changed',
                    '/' . (string) $existing['lang'] . '/' . (string) $existing['slug'],
                    '/' . (string) $updated['lang'] . '/' . (string) $updated['slug'],
                    $updated,
                );
            }

            if (($existing['status'] ?? '') !== PostStatus::PUBLISHED->value && ($updated['status'] ?? '') === PostStatus::PUBLISHED->value) {
                Event::dispatch('post.published', $updated, 'update');
            }

            Event::dispatch('post.after_save', $updated, 'update');
        }

        return true;
    }

    /**
     * Moves a post/page to trash (soft delete).
     */
    public function trash(int $id): bool
    {
        $affected = $this->db->table('posts')
            ->where('id', $id)
            ->update([
                'status' => PostStatus::TRASH->value,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

        if ($affected > 0) {
            $post = $this->findById($id);
            if ($post !== null) {
                Event::dispatch('post.after_save', $post, 'trash');
            }
        }

        return $affected > 0;
    }

    /**
     * Restores a trashed post/page back to draft status.
     */
    public function restore(int $id): bool
    {
        $affected = $this->db->table('posts')
            ->where('id', $id)
            ->update([
                'status' => PostStatus::DRAFT->value,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]);

        if ($affected > 0) {
            $post = $this->findById($id);
            if ($post !== null) {
                Event::dispatch('post.after_save', $post, 'restore');
            }
        }

        return $affected > 0;
    }

    /**
     * Permanently deletes a post/page along with its revisions and taxonomy links.
     */
    public function deletePermanently(int $id): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $this->db->transaction(static function (Database $tx) use ($id): void {
            $tx->table('post_revisions')->where('post_id', $id)->delete();
            $tx->table('post_taxonomies')->where('post_id', $id)->delete();
            $tx->table('posts')->where('id', $id)->delete();
        });

        Event::dispatch('post.after_delete', $existing);

        return true;
    }

    /**
     * Lists the stored revisions for a post (at most MAX_REVISIONS = 5, newest first).
     *
     * @return list<array<string, mixed>>
     */
    public function revisions(int $postId): array
    {
        return $this->db->table('post_revisions', 'r')
            ->select('r.id', 'r.post_id', 'r.author_id', 'r.title', 'r.content', 'r.created_at', 'u.display_name AS author_name')
            ->leftJoin('users', 'r.author_id', '=', 'u.id', 'u')
            ->where('r.post_id', $postId)
            ->orderBy('r.id', 'DESC')
            ->limit(self::MAX_REVISIONS)
            ->get();
    }

    /**
     * Restores a previous revision's title and content, preserving the current state in revision history.
     */
    public function restoreRevision(int $postId, int $revisionId, int $editorId): bool
    {
        $post = $this->findById($postId);
        if ($post === null) {
            return false;
        }

        $revision = $this->db->table('post_revisions')
            ->where('id', $revisionId)
            ->where('post_id', $postId)
            ->first();

        if ($revision === null) {
            return false;
        }

        $this->db->transaction(function (Database $tx) use ($postId, $post, $revision, $editorId): void {
            $this->recordRevisionSnapshot(
                postId: $postId,
                authorId: $editorId,
                title: (string) $post['title'],
                content: (string) $post['content'],
            );

            $contentToRestore = (string) $revision['content'];
            if (($post['content_format'] ?? '') === 'html') {
                $contentToRestore = HtmlSanitizer::clean($contentToRestore);
            }

            $tx->table('posts')
                ->where('id', $postId)
                ->update([
                    'title' => (string) $revision['title'],
                    'content' => $contentToRestore,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]);
        });

        $updated = $this->findById($postId);
        if ($updated !== null) {
            Event::dispatch('post.after_save', $updated, 'restore_revision');
        }

        return true;
    }

    /**
     * Returns all sibling posts belonging to the specified translation group (or matching id).
     *
     * @return list<array<string, mixed>>
     */
    public function findTranslationGroupSiblings(int $groupId): array
    {
        if ($groupId <= 0) {
            return [];
        }

        return $this->db->table('posts')
            ->select('id', 'author_id', 'status', 'type', 'lang', 'slug', 'title', 'translation_group_id')
            ->where('translation_group_id', $groupId)
            ->orWhere('id', $groupId)
            ->get();
    }

    /**
     * Returns all language siblings sharing a translation_group_id keyed by locale (e.g. ['tr' => ..., 'en' => ...]).
     *
     * @return array<string, array<string, mixed>>
     */
    public function translations(int $translationGroupId): array
    {
        if ($translationGroupId <= 0) {
            return [];
        }

        $rows = $this->db->table('posts')
            ->select('id', 'lang', 'slug', 'title', 'status', 'type', 'translation_group_id', 'author_id')
            ->where('translation_group_id', $translationGroupId)
            ->orderBy('lang', 'ASC')
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['lang']] = $row;
        }

        return $map;
    }

    /**
     * Links two posts under a shared translation_group_id for multilingual /tr/ <-> /en/ pairing.
     */
    public function linkTranslation(int $postId, int $targetPostId): bool
    {
        $source = $this->db->table('posts')->select('id', 'lang', 'translation_group_id')->where('id', $postId)->first();
        $target = $this->db->table('posts')->select('id', 'lang', 'translation_group_id')->where('id', $targetPostId)->first();

        if ($source === null || $target === null || $source['lang'] === $target['lang']) {
            return false;
        }

        $groupId = !empty($target['translation_group_id'])
            ? (int) $target['translation_group_id']
            : (!empty($source['translation_group_id']) ? (int) $source['translation_group_id'] : (int) $target['id']);

        $this->db->transaction(static function (Database $tx) use ($postId, $targetPostId, $groupId): void {
            $tx->table('posts')->where('id', $targetPostId)->update(['translation_group_id' => $groupId]);
            $tx->table('posts')->where('id', $postId)->update(['translation_group_id' => $groupId]);
        });

        return true;
    }

    /**
     * Detaches a post from its translation group into its own standalone group.
     */
    public function unlinkTranslation(int $postId): bool
    {
        return $this->db->table('posts')
            ->where('id', $postId)
            ->update(['translation_group_id' => $postId]) > 0;
    }

    /**
     * Inserts a revision snapshot and immediately prunes oldest snapshots beyond MAX_REVISIONS (5).
     */
    private function recordRevisionSnapshot(int $postId, int $authorId, string $title, string $content): void
    {
        $this->db->insert('post_revisions', [
            'post_id' => $postId,
            'author_id' => $authorId,
            'title' => $title,
            'content' => $content,
        ]);

        // Keep strictly the latest MAX_REVISIONS (5) entries per post
        $keepIds = $this->db->table('post_revisions')
            ->select('id')
            ->where('post_id', $postId)
            ->orderBy('id', 'DESC')
            ->limit(self::MAX_REVISIONS)
            ->pluck('id');

        if (count($keepIds) >= self::MAX_REVISIONS) {
            $this->db->table('post_revisions')
                ->where('post_id', $postId)
                ->whereNotIn('id', array_map('intval', $keepIds))
                ->delete();
        }
    }

    /**
     * @param list<int> $groupIds
     * @return array<int, array<string, array<string, mixed>>>
     */
    private function translationsByGroups(array $groupIds): array
    {
        $uniqueIds = array_values(array_unique(array_filter($groupIds, static fn(int $id): bool => $id > 0)));
        if ($uniqueIds === []) {
            return [];
        }

        $rows = $this->db->table('posts')
            ->select('id', 'lang', 'slug', 'title', 'status', 'translation_group_id', 'author_id')
            ->whereIn('translation_group_id', $uniqueIds)
            ->orderBy('lang', 'ASC')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $gid = (int) $row['translation_group_id'];
            $grouped[$gid][(string) $row['lang']] = $row;
        }

        return $grouped;
    }

    /**
     * Validates and normalizes post/page fields for INSERT or UPDATE.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    private function validateAndPrepare(array $data, ?int $excludeId, ?array $existing = null): array
    {
        $title = trim((string) ($data['title'] ?? ($existing['title'] ?? '')));
        if ($title === '' || mb_strlen($title) > 255) {
            throw new InvalidArgumentException('Başlık 1 ile 255 karakter arasında olmalıdır.');
        }

        $type = PostType::fromString((string) ($data['type'] ?? ($existing['type'] ?? 'post')));
        $status = PostStatus::fromString((string) ($data['status'] ?? ($existing['status'] ?? 'draft')));
        $lang = $this->normalizeLang((string) ($data['lang'] ?? ($existing['lang'] ?? 'tr')));

        $rawSlug = trim((string) ($data['slug'] ?? ''));
        $slugSource = $rawSlug !== '' ? $rawSlug : $title;
        $slug = Slugger::unique(
            $slugSource,
            fn(string $candidate): bool => $this->slugExists($lang, $candidate, $excludeId),
            fallback: $type->value,
        );

        $format = strtolower(trim((string) ($data['content_format'] ?? ($existing['content_format'] ?? 'markdown'))));
        if (!in_array($format, self::ALLOWED_FORMATS, true)) {
            $format = 'markdown';
        }

        $schemaType = trim((string) ($data['schema_type'] ?? ($existing['schema_type'] ?? 'Article')));
        if (!in_array($schemaType, self::ALLOWED_SCHEMAS, true)) {
            $schemaType = 'Article';
        }

        $schemaData = $this->normalizeJsonField(
            array_key_exists('schema_data', $data) ? $data['schema_data'] : ($existing['schema_data'] ?? null),
        );

        $content = (string) ($data['content'] ?? ($existing['content'] ?? ''));
        if ($format === 'html') {
            $content = HtmlSanitizer::clean($content);
        }
        $excerpt = $this->nullableTrim($data['excerpt'] ?? ($existing['excerpt'] ?? null));
        $seoTitle = $this->nullableTrim($data['seo_title'] ?? ($existing['seo_title'] ?? null), 255);
        $seoDesc = $this->nullableTrim($data['seo_description'] ?? ($existing['seo_description'] ?? null), 320);
        $canonical = $this->nullableTrim($data['canonical_url'] ?? ($existing['canonical_url'] ?? null), 255);
        $tldr = $this->nullableTrim($data['tldr_summary'] ?? ($existing['tldr_summary'] ?? null));

        $publishedAt = $this->normalizeDateTime($data['published_at'] ?? ($existing['published_at'] ?? null));
        if ($status === PostStatus::PUBLISHED && $publishedAt === null) {
            $publishedAt = gmdate('Y-m-d H:i:s');
        }

        $rawFeatured = $data['featured_image_id'] ?? ($existing['featured_image_id'] ?? null);
        $featuredImageId = is_numeric($rawFeatured) && (int) $rawFeatured > 0 ? (int) $rawFeatured : null;

        $rawSeriesId = array_key_exists('series_id', $data) ? $data['series_id'] : ($existing['series_id'] ?? null);
        $seriesId = is_numeric($rawSeriesId) && (int) $rawSeriesId > 0 ? (int) $rawSeriesId : null;
        if ($seriesId !== null && !$this->db->table('series')->where('id', $seriesId)->exists()) {
            $seriesId = null;
        }
        $rawSeriesOrder = array_key_exists('series_order', $data) ? $data['series_order'] : ($existing['series_order'] ?? 0);
        $seriesOrder = max(0, (int) $rawSeriesOrder);

        $lockType = LockType::fromString((string) ($data['lock_type'] ?? ($existing['lock_type'] ?? 'none')));
        if (array_key_exists('is_locked', $data) && empty($data['is_locked']) && (string) $data['is_locked'] === '0') {
            $lockType = LockType::NONE;
        }
        $isLocked = $lockType->isLocked() ? 1 : 0;

        return [
            'type' => $type->value,
            'status' => $status->value,
            'lang' => $lang,
            'slug' => $slug,
            'title' => $title,
            'excerpt' => $excerpt,
            'content' => $content,
            'content_format' => $format,
            'featured_image_id' => $featuredImageId,
            'series_id' => $seriesId,
            'series_order' => $seriesOrder,
            'seo_title' => $seoTitle,
            'seo_description' => $seoDesc,
            'canonical_url' => $canonical,
            'schema_type' => $schemaType,
            'schema_data' => $schemaData,
            'tldr_summary' => $tldr,
            'is_locked' => $isLocked,
            'lock_type' => $lockType->value,
            'published_at' => $publishedAt,
        ];
    }

    private function slugExists(string $lang, string $slug, ?int $excludeId = null): bool
    {
        $qb = $this->db->table('posts')
            ->where('lang', $lang)
            ->where('slug', $slug);

        if ($excludeId !== null) {
            $qb->where('id', '!=', $excludeId);
        }

        return $qb->exists();
    }

    private function normalizeLang(string $lang): string
    {
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9\-]/', '', trim($lang)) ?? 'tr');

        return $clean !== '' ? substr($clean, 0, 10) : 'tr';
    }

    private function nullableTrim(mixed $value, ?int $maxLen = null): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }
        if ($maxLen !== null && mb_strlen($trimmed) > $maxLen) {
            return mb_substr($trimmed, 0, $maxLen);
        }
        return $trimmed;
    }

    private function normalizeDateTime(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }
        // Accept HTML datetime-local (YYYY-MM-DDTHH:MM) or standard SQL DATETIME
        $normalized = str_replace('T', ' ', $raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $normalized) === 1) {
            $normalized .= ':00';
        }
        $ts = strtotime($normalized);

        return $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : null;
    }

    private function normalizeJsonField(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return is_string($encoded) ? $encoded : null;
        }
        if (!is_scalar($value)) {
            return null;
        }
        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }
        $decoded = json_decode($trimmed, true);
        if (!is_array($decoded)) {
            return null;
        }
        $reencoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($reencoded) ? $reencoded : null;
    }
}
