<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Database;
use Core\Enums\PostStatus;
use Core\Support\Slugger;

/**
 * Public author profiles. Authors are addressed by `author_slug`, never by login username.
 */
final class AuthorRepository
{
    public function __construct(private readonly Database $db) {}

    /**
     * Public fields of an author (no email, role, password or 2FA data).
     *
     * @return array{id: int, slug: string, display_name: string, bio: string, avatar_url: string, social_links: array<string, string>}|null
     */
    public function findBySlug(string $slug): ?array
    {
        if (!$this->hasSlugColumn() || preg_match('/^[a-z0-9\-]{1,190}$/', $slug) !== 1) {
            return null;
        }
        $sql = 'SELECT id, author_slug, display_name, bio, avatar_url, social_links FROM users WHERE author_slug = ?';
        $row = $this->db->fetchOne($sql, [$slug]);
        if ($row === null && $this->assignMissingSlugs() > 0) {
            // Users created after migration 0005 (e.g. by the installer) get their slug now.
            $row = $this->db->fetchOne($sql, [$slug]);
        }

        return $row === null ? null : self::publicView($row);
    }

    /**
     * Slug for linking to an author; creates one on first use for users added after migration 0005.
     */
    public function slugFor(int $userId): ?string
    {
        if (!$this->hasSlugColumn() || $userId <= 0) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT display_name, author_slug FROM users WHERE id = ?', [$userId]);
        if ($row === null) {
            return null;
        }
        if (($row['author_slug'] ?? '') !== '' && $row['author_slug'] !== null) {
            return (string) $row['author_slug'];
        }

        $base = Slugger::slugify((string) $row['display_name'], 'yazar', 150);
        $slug = $base;
        $n = 2;
        while ($this->db->fetchColumn('SELECT 1 FROM users WHERE author_slug = ? AND id <> ?', [$slug, $userId]) !== false) {
            $slug = $base . '-' . $n++;
        }
        $this->db->execute('UPDATE users SET author_slug = ? WHERE id = ?', [$slug, $userId]);

        return $slug;
    }

    /** Gives every user without a slug one; returns how many were assigned. */
    public function assignMissingSlugs(): int
    {
        if (!$this->hasSlugColumn()) {
            return 0;
        }
        $ids = $this->db->fetchAll("SELECT id FROM users WHERE author_slug IS NULL OR author_slug = '' ORDER BY id");
        foreach ($ids as $row) {
            $this->slugFor((int) $row['id']);
        }

        return count($ids);
    }

    /**
     * Published posts by an author in a language, newest first.
     *
     * @return array{items: list<array<string, mixed>>, total: int, current_page: int, last_page: int}
     */
    public function publishedPosts(int $authorId, string $lang, int $page, int $perPage = 12): array
    {
        return $this->db->table('posts', 'p')
            ->select('p.id', 'p.lang', 'p.slug', 'p.title', 'p.excerpt', 'p.tldr_summary', 'p.featured_image_id', 'p.published_at')
            ->where('p.author_id', $authorId)
            ->where('p.status', PostStatus::PUBLISHED->value)
            ->where('p.type', 'post')
            ->where('p.lang', $lang)
            ->orderBy('p.published_at', 'DESC')
            ->paginate(max(1, $page), $perPage);
    }

    private function hasSlugColumn(): bool
    {
        static $cache = [];
        $key = spl_object_id($this->db);

        return $cache[$key] ??= (function (): bool {
            try {
                $this->db->fetchAll('SELECT author_slug FROM users WHERE 1 = 0');

                return true;
            } catch (\Throwable) {
                return false;
            }
        })();
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, slug: string, display_name: string, bio: string, avatar_url: string, social_links: array<string, string>}
     */
    private static function publicView(array $row): array
    {
        $links = [];
        $decoded = json_decode((string) ($row['social_links'] ?? ''), true);
        if (is_array($decoded)) {
            foreach ($decoded as $name => $item) {
                if (is_array($item)) {
                    $url = isset($item['url']) && is_string($item['url']) ? trim($item['url']) : '';
                    if ($url !== '' && preg_match('#^https?://#i', $url) === 1) {
                        $label = trim((string) ($item['label'] ?? ''));
                        if ($label === '') {
                            $label = (string) (parse_url($url, PHP_URL_HOST) ?? 'Bağlantı');
                        }
                        $links[$label] = $url;
                    }
                } elseif (is_string($item) && preg_match('#^https?://#i', $item) === 1) {
                    $links[(string) $name] = $item;
                }
            }
        }
        $avatar = (string) ($row['avatar_url'] ?? '');

        return [
            'id' => (int) $row['id'],
            'slug' => (string) $row['author_slug'],
            'display_name' => (string) $row['display_name'],
            'bio' => (string) ($row['bio'] ?? ''),
            'avatar_url' => preg_match('#^(https?://|/)#i', $avatar) === 1 ? $avatar : '',
            'social_links' => $links,
        ];
    }
}
