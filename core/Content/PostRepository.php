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
    /** Default number of revisions kept per post (config: content.revisions_keep). */
    public const int MAX_REVISIONS = 50;

    /** Fields captured in a revision snapshot and restored from it. */
    public const array REVISION_FIELDS = ['title', 'excerpt', 'content', 'content_format', 'seo_title', 'seo_description', 'featured_image_id'];

    private const array ALLOWED_FORMATS = ['markdown', 'html', 'blocks'];

    private const array ALLOWED_SCHEMAS = ['Article', 'HowTo', 'FAQPage', 'NewsArticle'];

    private ?bool $fullRevisions = null;

    public function __construct(
        private readonly Database $db,
        private readonly TaxonomyRepository $taxonomies,
        private readonly int $revisionsKeep = self::MAX_REVISIONS,
        private readonly ?SearchEngine $search = null,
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
            $qb->whereContainsAny(['p.title'], trim($filters['search']));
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
            if (($sourcePostId > 0 || $explicitGroupId > 0) && !empty($created['translation_group_id'])) {
                Event::dispatch('post.translations_changed', ['group_id' => (int) $created['translation_group_id']]);
            }
            if (($created['status'] ?? '') === PostStatus::PUBLISHED->value) {
                Event::dispatch('post.published', $created, 'create');
            }
            Event::dispatch('post.after_save', $created, 'create');
        }

        return $newId;
    }

    /**
     * Updates an existing post or page. The previous state is kept as a full revision whenever
     * any revision field changes.
     *
     * Optimistic locking: pass the lock_version the editor loaded as $expectedVersion. If someone
     * saved in between, nothing is written and PostVersionConflict is thrown (no silent overwrite).
     *
     * @param array<string, mixed> $data
     * @throws PostVersionConflict
     */
    public function update(int $id, array $data, int $editorId, ?int $expectedVersion = null): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $versioned = array_key_exists('lock_version', $existing);
        $currentVersion = (int) ($existing['lock_version'] ?? 0);
        if ($versioned && $expectedVersion !== null && $expectedVersion !== $currentVersion) {
            throw new PostVersionConflict($existing);
        }

        $payload = $this->validateAndPrepare($data, $id, $existing);
        $payload['updated_at'] = gmdate('Y-m-d H:i:s');
        if ($versioned) {
            $payload['lock_version'] = $currentVersion + 1;
        }

        $hasTaxonomiesKey = array_key_exists('taxonomy_ids', $data);
        /** @var list<int> $taxonomyIds */
        $taxonomyIds = $hasTaxonomiesKey && is_array($data['taxonomy_ids'])
            ? array_map('intval', $data['taxonomy_ids'])
            : [];

        $contentChanged = false;
        foreach (self::REVISION_FIELDS as $field) {
            if (array_key_exists($field, $payload) && (string) ($existing[$field] ?? '') !== (string) ($payload[$field] ?? '')) {
                $contentChanged = true;
                break;
            }
        }

        $this->db->transaction(function (Database $tx) use ($id, $existing, $payload, $editorId, $contentChanged, $hasTaxonomiesKey, $taxonomyIds, $versioned, $currentVersion): void {
            $q = $tx->table('posts')->where('id', $id);
            if ($versioned) {
                // Atomic check: only succeeds if nobody saved since we read the row.
                $q->where('lock_version', $currentVersion);
            }
            if ($q->update($payload) === 0 && $versioned) {
                throw new PostVersionConflict($this->findById($id) ?? $existing);
            }

            if ($contentChanged) {
                $this->recordRevisionSnapshot($id, $editorId, $existing, 'update');
            }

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
     * Lists stored revisions for a post, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function revisions(int $postId, int $limit = 0): array
    {
        $cols = ['r.id', 'r.post_id', 'r.author_id', 'r.title', 'r.content', 'r.created_at', 'u.display_name AS author_name'];
        if ($this->hasFullRevisions()) {
            array_push($cols, 'r.excerpt', 'r.content_format', 'r.seo_title', 'r.seo_description', 'r.featured_image_id', 'r.reason');
        }

        return $this->db->table('post_revisions', 'r')
            ->select(...$cols)
            ->leftJoin('users', 'r.author_id', '=', 'u.id', 'u')
            ->where('r.post_id', $postId)
            ->orderBy('r.id', 'DESC')
            ->limit($limit > 0 ? $limit : $this->revisionsKeep)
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
            // The current state becomes a revision too, so a restore can itself be undone.
            $this->recordRevisionSnapshot($postId, $editorId, $post, 'before_restore');

            $restore = [
                'title' => (string) $revision['title'],
                'content' => (string) $revision['content'],
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ];
            // Older (pre-0004) revisions only stored title + content; keep other fields as they are.
            if (($revision['content_format'] ?? null) !== null) {
                foreach (['excerpt', 'content_format', 'seo_title', 'seo_description', 'featured_image_id'] as $field) {
                    $restore[$field] = $revision[$field] ?? null;
                }
            }
            $format = (string) ($restore['content_format'] ?? ($post['content_format'] ?? ''));
            if ($format === 'html') {
                $restore['content'] = HtmlSanitizer::clean($restore['content']);
            }
            if (array_key_exists('lock_version', $post)) {
                $restore['lock_version'] = (int) $post['lock_version'] + 1;
            }

            $tx->table('posts')->where('id', $postId)->update($restore);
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
     * Stores a full snapshot of $post and prunes the oldest beyond the retention limit.
     *
     * @param array<string, mixed> $post row as currently stored
     */
    private function recordRevisionSnapshot(int $postId, int $authorId, array $post, string $reason): void
    {
        $row = [
            'post_id' => $postId,
            'author_id' => $authorId,
            'title' => (string) ($post['title'] ?? ''),
            'content' => (string) ($post['content'] ?? ''),
        ];
        if ($this->hasFullRevisions()) {
            $row += [
                'excerpt' => $post['excerpt'] ?? null,
                'content_format' => $post['content_format'] ?? null,
                'seo_title' => $post['seo_title'] ?? null,
                'seo_description' => $post['seo_description'] ?? null,
                'featured_image_id' => isset($post['featured_image_id']) ? (int) $post['featured_image_id'] : null,
                'reason' => $reason,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ];
        }
        $this->db->insert('post_revisions', $row);

        $keep = max(1, $this->revisionsKeep);
        $keepIds = $this->db->table('post_revisions')
            ->select('id')
            ->where('post_id', $postId)
            ->orderBy('id', 'DESC')
            ->limit($keep)
            ->pluck('id');

        if (count($keepIds) >= $keep) {
            $this->db->table('post_revisions')
                ->where('post_id', $postId)
                ->whereNotIn('id', array_map('intval', $keepIds))
                ->delete();
        }
    }

    /**
     * Public site search over published posts and pages in one language (Turkish-normalized FTS5 / fallback).
     * Locked content is matched on title/excerpt only, so search cannot reveal what is behind a lock.
     *
     * @return array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int}
     */
    public function searchPublished(string $query, string $lang, int $page = 1, int $perPage = 12): array
    {
        $engine = $this->search ?? new SearchEngine($this->db);

        return $engine->search($query, $lang, $page, $perPage);
    }

    /**
     * Published posts with full body, summary, lock status, and taxonomies for RSS/JSON feeds.
     *
     * @return list<array<string, mixed>>
     */
    public function listForFeed(?string $lang = null, int $limit = 30): array
    {
        $limit = max(1, min(50, $limit));
        $qb = $this->db->table('posts', 'p')
            ->select(
                'p.id',
                'p.author_id',
                'p.type',
                'p.status',
                'p.lang',
                'p.slug',
                'p.title',
                'p.excerpt',
                'p.tldr_summary',
                'p.content',
                'p.content_format',
                'p.featured_image_id',
                'p.is_locked',
                'p.lock_type',
                'p.published_at',
                'p.updated_at',
                'p.created_at',
                'u.display_name AS author_name',
            )
            ->leftJoin('users', 'p.author_id', '=', 'u.id', 'u')
            ->where('p.type', 'post')
            ->where('p.status', PostStatus::PUBLISHED->value);

        if ($this->hasColumn('robots_noindex')) {
            $qb->where('p.robots_noindex', 0);
        }

        if ($lang !== null && trim($lang) !== '') {
            $qb->where('p.lang', $this->normalizeLang($lang));
        }

        $items = $qb->orderBy('p.published_at', 'DESC')
            ->orderBy('p.id', 'DESC')
            ->limit($limit)
            ->get();

        if ($items === []) {
            return [];
        }

        $taxMap = $this->taxonomies->forPosts(array_map(static fn(array $r): int => (int) ($r['id'] ?? 0), $items));
        foreach ($items as &$item) {
            $item['taxonomies'] = $taxMap[(int) ($item['id'] ?? 0)] ?? [];
        }
        unset($item);

        return $items;
    }

    /**
     * Published posts for public listings (home), with exactly the fields a post card needs.
     *
     * @return array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int}
     */
    public function publishedCards(string $lang, int $page = 1, int $perPage = 12): array
    {
        return $this->db->table('posts', 'p')
            ->select('p.id', 'p.lang', 'p.slug', 'p.title', 'p.excerpt', 'p.tldr_summary', 'p.featured_image_id', 'p.published_at')
            ->where('p.type', 'post')
            ->where('p.status', PostStatus::PUBLISHED->value)
            ->where('p.lang', $lang)
            ->orderBy('p.published_at', 'DESC')
            ->orderBy('p.id', 'DESC')
            ->paginate(max(1, $page), $perPage);
    }

    /**
     * Published posts marked "Editörün seçimi", newest first (empty before migration 0012).
     *
     * @return list<array<string, mixed>>
     */
    public function editorPicks(string $lang, int $limit = 4): array
    {
        if (!$this->hasColumn('is_featured')) {
            return [];
        }

        return $this->db->table('posts', 'p')
            ->select('p.id', 'p.lang', 'p.slug', 'p.title', 'p.excerpt', 'p.tldr_summary', 'p.featured_image_id', 'p.published_at')
            ->where('p.type', 'post')
            ->where('p.status', PostStatus::PUBLISHED->value)
            ->where('p.lang', $lang)
            ->where('p.is_featured', 1)
            ->orderBy('p.published_at', 'DESC')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Published post cards for the given ids, in the order given (unknown or other-language ids are skipped).
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function publishedCardsByIds(array $ids, string $lang): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT ' . self::CARD_COLUMNS . ' FROM posts p WHERE p.type = ? AND p.status = ? AND p.lang = ? AND p.id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')',
            ['post', PostStatus::PUBLISHED->value, $lang, ...$ids],
        );
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        return array_values(array_filter(array_map(static fn(int $id): ?array => $byId[$id] ?? null, $ids)));
    }

    /** Columns a post card needs (lists, related posts, previous/next). */
    private const string CARD_COLUMNS = 'p.id, p.lang, p.slug, p.title, p.excerpt, p.tldr_summary, p.featured_image_id, p.published_at';

    /**
     * First category of each post, for card kickers. One query for the whole list.
     *
     * @param list<int> $postIds
     * @return array<int, array{name: string, slug: string, lang: string}>
     */
    public function primaryCategories(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $rows = $this->db->fetchAll(
            'SELECT pt.post_id, t.name, t.slug, t.lang FROM post_taxonomies pt '
            . 'INNER JOIN taxonomies t ON t.id = pt.taxonomy_id '
            . "WHERE t.type = 'category' AND pt.post_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') '
            . 'ORDER BY pt.post_id, t.id',
            $ids,
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['post_id']] ??= ['name' => (string) $row['name'], 'slug' => (string) $row['slug'], 'lang' => (string) $row['lang']];
        }

        return $map;
    }

    /**
     * Published posts sharing the most categories/tags with the given post, topped up with the
     * latest posts in the same language when there are too few.
     *
     * @return list<array<string, mixed>>
     */
    public function relatedPublished(int $postId, string $lang, int $limit = 3): array
    {
        $limit = max(1, min(12, $limit));
        $cols = self::CARD_COLUMNS;
        $related = $this->db->fetchAll(
            "SELECT {$cols}, COUNT(*) AS shared FROM posts p "
            . 'INNER JOIN post_taxonomies pt ON pt.post_id = p.id '
            . 'WHERE pt.taxonomy_id IN (SELECT taxonomy_id FROM post_taxonomies WHERE post_id = ?) '
            . "AND p.id <> ? AND p.status = ? AND p.type = 'post' AND p.lang = ? "
            . "GROUP BY {$cols} "
            . 'ORDER BY shared DESC, p.published_at DESC, p.id DESC LIMIT ' . $limit,
            [$postId, $postId, PostStatus::PUBLISHED->value, $lang],
        );

        if (count($related) < $limit) {
            $exclude = array_merge([$postId], array_map(static fn(array $r): int => (int) $r['id'], $related));
            $fill = $this->db->fetchAll(
                "SELECT {$cols} FROM posts p "
                . "WHERE p.status = ? AND p.type = 'post' AND p.lang = ? "
                . 'AND p.id NOT IN (' . implode(',', array_fill(0, count($exclude), '?')) . ') '
                . 'ORDER BY p.published_at DESC, p.id DESC LIMIT ' . ($limit - count($related)),
                array_merge([PostStatus::PUBLISHED->value, $lang], $exclude),
            );
            $related = array_merge($related, $fill);
        }

        return array_values($related);
    }

    /**
     * The published posts just before and after the given one (same language), by publish date.
     *
     * @param array<string, mixed> $post
     * @return array{previous: ?array<string, mixed>, next: ?array<string, mixed>}
     */
    public function adjacentPublished(array $post): array
    {
        $publishedAt = (string) ($post['published_at'] ?? '');
        if ($publishedAt === '') {
            return ['previous' => null, 'next' => null];
        }

        $cols = self::CARD_COLUMNS;
        $base = "SELECT {$cols} FROM posts p WHERE p.status = ? AND p.type = 'post' AND p.lang = ? AND p.id <> ? ";
        $params = [PostStatus::PUBLISHED->value, (string) $post['lang'], (int) $post['id'], $publishedAt, $publishedAt, (int) $post['id']];

        $previous = $this->db->fetchAll(
            $base . 'AND (p.published_at < ? OR (p.published_at = ? AND p.id < ?)) ORDER BY p.published_at DESC, p.id DESC LIMIT 1',
            $params,
        );
        $next = $this->db->fetchAll(
            $base . 'AND (p.published_at > ? OR (p.published_at = ? AND p.id > ?)) ORDER BY p.published_at ASC, p.id ASC LIMIT 1',
            $params,
        );

        return ['previous' => $previous[0] ?? null, 'next' => $next[0] ?? null];
    }

    /** Editor fields an autosave may hold. */
    public const array AUTOSAVE_FIELDS = ['title', 'excerpt', 'content', 'content_format', 'seo_title', 'seo_description'];

    private const int AUTOSAVE_MAX_BYTES = 2_000_000;

    /**
     * Stores the editor's unsaved state for (post, user). Never touches the post itself, so a
     * published post is unchanged until the editor really saves.
     *
     * @param array<string, mixed> $input
     */
    public function saveAutosave(int $postId, int $userId, array $input, int $baseVersion): bool
    {
        if (!$this->db->tableExists('autosaves')) {
            return false;
        }
        $payload = array_intersect_key($input, array_flip(self::AUTOSAVE_FIELDS));
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || strlen($json) > self::AUTOSAVE_MAX_BYTES) {
            throw new InvalidArgumentException('Otomatik kayıt çok büyük.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('autosaves')->upsert(
            ['post_id' => $postId, 'user_id' => $userId, 'base_version' => $baseVersion, 'payload' => $json, 'updated_at' => $now],
            ['post_id', 'user_id'],
            ['base_version', 'payload', 'updated_at'],
        );

        return true;
    }

    /**
     * @return array{payload: array<string, mixed>, base_version: int, updated_at: string}|null
     */
    public function findAutosave(int $postId, int $userId): ?array
    {
        if (!$this->db->tableExists('autosaves')) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT payload, base_version, updated_at FROM autosaves WHERE post_id = ? AND user_id = ?', [$postId, $userId]);
        if ($row === null) {
            return null;
        }
        $payload = json_decode((string) $row['payload'], true);

        return ['payload' => is_array($payload) ? $payload : [], 'base_version' => (int) $row['base_version'], 'updated_at' => (string) $row['updated_at']];
    }

    public function clearAutosave(int $postId, int $userId): void
    {
        if ($this->db->tableExists('autosaves')) {
            $this->db->execute('DELETE FROM autosaves WHERE post_id = ? AND user_id = ?', [$postId, $userId]);
        }
    }

    /** Whether post_revisions has the full-snapshot columns (migration 0004). */
    private function hasFullRevisions(): bool
    {
        if ($this->fullRevisions === null) {
            try {
                $this->db->fetchAll('SELECT reason FROM post_revisions WHERE 1 = 0');
                $this->fullRevisions = true;
            } catch (\Throwable) {
                $this->fullRevisions = false;
            }
        }

        return $this->fullRevisions;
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

        // A partial update without a "slug" key keeps the current slug (published URLs must not move);
        // an explicitly empty slug is regenerated from the title.
        $rawSlug = trim((string) (array_key_exists('slug', $data) ? $data['slug'] : ($existing['slug'] ?? '')));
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
        if ($canonical !== null && (
            filter_var($canonical, FILTER_VALIDATE_URL) === false
            || (!str_starts_with(strtolower($canonical), 'http://') && !str_starts_with(strtolower($canonical), 'https://'))
        )) {
            throw new InvalidArgumentException('Canonical URL geçerli bir http:// veya https:// adresi olmalıdır.');
        }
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
        ] + ($this->hasColumn('robots_noindex') ? [
            'robots_noindex' => (string) ($data['robots_noindex'] ?? ($existing['robots_noindex'] ?? '0')) === '1' ? 1 : 0,
        ] : []) + ($this->hasColumn('is_featured') ? [
            'is_featured' => $type === PostType::POST && (string) ($data['is_featured'] ?? ($existing['is_featured'] ?? '0')) === '1' ? 1 : 0,
        ] : []) + ($this->hasColumn('editorial_note') ? [
            'editorial_note' => mb_substr(trim((string) ($data['editorial_note'] ?? ($existing['editorial_note'] ?? ''))), 0, 2000),
        ] : []);
    }

    /** Cached check for columns added by later migrations (so code runs before `php migrate.php`). */
    private function hasColumn(string $column): bool
    {
        static $cache = [];
        $key = spl_object_id($this->db) . ':' . $column;
        if (!isset($cache[$key])) {
            try {
                $this->db->fetchAll('SELECT ' . preg_replace('/[^a-z_]/', '', $column) . ' FROM posts WHERE 1 = 0');
                $cache[$key] = true;
            } catch (\Throwable) {
                $cache[$key] = false;
            }
        }

        return $cache[$key];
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
