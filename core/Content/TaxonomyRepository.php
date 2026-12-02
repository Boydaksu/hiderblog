<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Database;
use Core\Enums\TaxonomyType;
use Core\Event;
use Core\Support\Slugger;
use InvalidArgumentException;

/**
 * PDO repository for Categories and Tags with multilingual (lang) support and post counts.
 */
final class TaxonomyRepository
{
    public function __construct(
        private readonly Database $db,
    ) {}

    /**
     * Lists taxonomies with optional type and language filters, including attached post counts.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?TaxonomyType $type = null, ?string $lang = null): array
    {
        $conditions = [];
        $params = [];

        if ($type !== null) {
            $conditions[] = 't.type = ?';
            $params[] = $type->value;
        }

        if ($lang !== null && $lang !== '') {
            $conditions[] = 't.lang = ?';
            $params[] = strtolower(trim($lang));
        }

        $whereSql = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';

        $sql = 'SELECT t.id, t.type, t.lang, t.slug, t.name, t.description, t.parent_id, '
            . 'p.name AS parent_name, COUNT(pt.post_id) AS post_count '
            . 'FROM taxonomies t '
            . 'LEFT JOIN taxonomies p ON p.id = t.parent_id '
            . 'LEFT JOIN post_taxonomies pt ON pt.taxonomy_id = t.id'
            . $whereSql
            . ' GROUP BY t.id, t.type, t.lang, t.slug, t.name, t.description, t.parent_id, p.name '
            . 'ORDER BY t.type ASC, t.lang ASC, t.name ASC';

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        return $this->db->table('taxonomies')->where('id', $id)->first();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySlug(TaxonomyType $type, string $lang, string $slug): ?array
    {
        return $this->db->table('taxonomies')
            ->where('type', $type->value)
            ->where('lang', strtolower(trim($lang)))
            ->where('slug', strtolower(trim($slug)))
            ->first();
    }

    /**
     * Returns all taxonomies attached to a specific post.
     *
     * @return list<array<string, mixed>>
     */
    public function forPost(int $postId): array
    {
        return $this->db->table('taxonomies', 't')
            ->select('t.id', 't.type', 't.lang', 't.slug', 't.name', 't.parent_id')
            ->join('post_taxonomies', 't.id', '=', 'pt.taxonomy_id', 'INNER', 'pt')
            ->where('pt.post_id', $postId)
            ->orderBy('t.type', 'ASC')
            ->orderBy('t.name', 'ASC')
            ->get();
    }

    /**
     * Batch-loads attached taxonomies for multiple post IDs in a single query.
     *
     * @param list<int> $postIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function forPosts(array $postIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn(int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($cleanIds), '?'));
        $rows = $this->db->fetchAll(
            'SELECT pt.post_id, t.id, t.type, t.lang, t.slug, t.name, t.parent_id '
            . 'FROM taxonomies t '
            . 'INNER JOIN post_taxonomies pt ON pt.taxonomy_id = t.id '
            . "WHERE pt.post_id IN ({$placeholders}) "
            . 'ORDER BY t.type ASC, t.name ASC',
            $cleanIds,
        );

        $grouped = [];
        foreach ($rows as $row) {
            $pid = (int) ($row['post_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            unset($row['post_id']);
            $grouped[$pid][] = $row;
        }

        return $grouped;
    }

    /**
     * Creates a new category or tag with automatic unique (type, lang, slug) resolution.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $type = TaxonomyType::fromString((string) ($data['type'] ?? 'category'));
        $lang = $this->normalizeLang((string) ($data['lang'] ?? 'tr'));
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Ad 1 ile 150 karakter arasında olmalıdır.');
        }

        $rawSlug = trim((string) ($data['slug'] ?? ''));
        $slug = Slugger::unique(
            $rawSlug !== '' ? $rawSlug : $name,
            fn(string $candidate): bool => $this->slugExists($type, $lang, $candidate),
            fallback: $type->value,
        );

        $parentId = $this->validateParentId($type, $lang, $data['parent_id'] ?? null, null);
        $description = trim((string) ($data['description'] ?? ''));

        $id = $this->db->insert('taxonomies', [
            'type' => $type->value,
            'lang' => $lang,
            'slug' => $slug,
            'name' => $name,
            'description' => $description !== '' ? $description : null,
            'parent_id' => $parentId,
        ]);

        Event::dispatch('taxonomy.after_save', $this->findById($id), 'create');

        return $id;
    }

    /**
     * Updates an existing category or tag safely without circular parenting.
     *
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $type = TaxonomyType::fromString((string) ($data['type'] ?? $existing['type']));
        $lang = $this->normalizeLang((string) ($data['lang'] ?? $existing['lang']));
        $name = trim((string) ($data['name'] ?? $existing['name']));

        if ($name === '' || mb_strlen($name) > 150) {
            throw new InvalidArgumentException('Ad 1 ile 150 karakter arasında olmalıdır.');
        }

        $rawSlug = trim((string) ($data['slug'] ?? ''));
        $slug = Slugger::unique(
            $rawSlug !== '' ? $rawSlug : $name,
            fn(string $candidate): bool => $this->slugExists($type, $lang, $candidate, $id),
            fallback: $type->value,
        );

        $parentId = $this->validateParentId($type, $lang, $data['parent_id'] ?? null, $id);
        $description = trim((string) ($data['description'] ?? ''));

        $this->db->table('taxonomies')
            ->where('id', $id)
            ->update([
                'type' => $type->value,
                'lang' => $lang,
                'slug' => $slug,
                'name' => $name,
                'description' => $description !== '' ? $description : null,
                'parent_id' => $parentId,
            ]);

        Event::dispatch('taxonomy.after_save', $this->findById($id), 'update');

        return true;
    }

    /**
     * Deletes a taxonomy, detaching any child categories first.
     */
    public function delete(int $id): bool
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return false;
        }

        $this->db->transaction(static function (Database $tx) use ($id): void {
            $tx->table('taxonomies')->where('parent_id', $id)->update(['parent_id' => null]);
            $tx->table('post_taxonomies')->where('taxonomy_id', $id)->delete();
            $tx->table('taxonomies')->where('id', $id)->delete();
        });

        Event::dispatch('taxonomy.after_delete', $existing);

        return true;
    }

    /**
     * Replaces all taxonomy assignments for a post inside the current transaction.
     *
     * @param list<int> $taxonomyIds
     */
    public function syncForPost(int $postId, array $taxonomyIds): void
    {
        $cleanIds = array_values(array_unique(array_filter(
            array_map('intval', $taxonomyIds),
            static fn(int $tid): bool => $tid > 0,
        )));

        $this->db->table('post_taxonomies')->where('post_id', $postId)->delete();

        if ($cleanIds === []) {
            return;
        }

        // Only attach IDs that actually exist in taxonomies table
        $validRows = $this->db->table('taxonomies')
            ->select('id')
            ->whereIn('id', $cleanIds)
            ->get();

        $rowsToInsert = [];
        foreach ($validRows as $row) {
            $rowsToInsert[] = [
                'post_id' => $postId,
                'taxonomy_id' => (int) $row['id'],
            ];
        }

        if ($rowsToInsert !== []) {
            $this->db->table('post_taxonomies')->insertBatch($rowsToInsert);
        }
    }

    private function slugExists(TaxonomyType $type, string $lang, string $slug, ?int $excludeId = null): bool
    {
        $qb = $this->db->table('taxonomies')
            ->where('type', $type->value)
            ->where('lang', $lang)
            ->where('slug', $slug);

        if ($excludeId !== null) {
            $qb->where('id', '!=', $excludeId);
        }

        return $qb->exists();
    }

    private function validateParentId(TaxonomyType $type, string $lang, mixed $rawParentId, ?int $selfId): ?int
    {
        if ($type !== TaxonomyType::CATEGORY) {
            return null;
        }

        $parentId = is_numeric($rawParentId) ? (int) $rawParentId : 0;
        if ($parentId <= 0 || ($selfId !== null && $parentId === $selfId)) {
            return null;
        }

        $parent = $this->findById($parentId);
        if ($parent === null || $parent['type'] !== TaxonomyType::CATEGORY->value || $parent['lang'] !== $lang) {
            return null;
        }

        return $parentId;
    }

    private function normalizeLang(string $lang): string
    {
        $clean = strtolower(preg_replace('/[^a-zA-Z0-9\-]/', '', trim($lang)) ?? 'tr');

        return $clean !== '' ? substr($clean, 0, 10) : 'tr';
    }
}
