<?php

declare(strict_types=1);

namespace Modules\Reactions;

use Core\Config;
use Core\Database;
use Core\Enums\DatabaseDriver;
use Core\Enums\PostStatus;
use Core\Event;
use Core\Response;
use Core\Security;

/**
 * Cookieless Post Reactions Engine (`clap`, `helpful`, `insightful`) with
 * daily salted file-flag deduplication and atomic SQL upsert increments.
 */
final class ReactionManager
{
    public const array ALLOWED = ['clap', 'helpful', 'insightful'];

    private readonly string $flagDir;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly Security $security,
    ) {
        $cacheRoot = rtrim(
            str_replace('\\', '/', $config->string('paths.cache', $config->basePath . '/storage/cache')),
            '/',
        );
        $this->flagDir = $cacheRoot . '/reactions';
    }

    /**
     * @return array{clap: int, helpful: int, insightful: int}
     */
    public function countsForPost(int $postId): array
    {
        $counts = ['clap' => 0, 'helpful' => 0, 'insightful' => 0];
        if ($postId <= 0 || !$this->db->tableExists('post_reactions')) {
            return $counts;
        }

        $rows = $this->db->fetchAll(
            'SELECT reaction, count FROM post_reactions WHERE post_id = ?',
            [$postId],
        );
        foreach ($rows as $row) {
            $r = (string) ($row['reaction'] ?? '');
            if (array_key_exists($r, $counts)) {
                $counts[$r] = max(0, (int) ($row['count'] ?? 0));
            }
        }

        return $counts;
    }

    /**
     * Records a cookieless visitor reaction with daily deduplication and rate limiting.
     *
     * @return array{ok: bool, counts: array{clap: int, helpful: int, insightful: int}, duplicate?: bool, error?: string, http_status?: int}
     */
    public function record(int $postId, string $reaction, string $ipAddress, ?int $now = null): array
    {
        $cleanReaction = strtolower(trim($reaction));
        if ($postId <= 0 || !in_array($cleanReaction, self::ALLOWED, true)) {
            return [
                'ok' => false,
                'counts' => $this->countsForPost($postId),
                'error' => 'Geçersiz tepki türü.',
                'http_status' => 422,
            ];
        }

        $rl = $this->security->consumeWindowLimit('post_react', $ipAddress, 30, 60, $now);
        if (!$rl['allowed']) {
            return [
                'ok' => false,
                'counts' => $this->countsForPost($postId),
                'error' => 'Çok hızlı tepki gönderildi. Lütfen bekleyin.',
                'http_status' => 429,
            ];
        }

        $post = $this->db->table('posts')
            ->select('id')
            ->where('id', $postId)
            ->where('status', PostStatus::PUBLISHED->value)
            ->first();
        if ($post === null) {
            return [
                'ok' => false,
                'counts' => ['clap' => 0, 'helpful' => 0, 'insightful' => 0],
                'error' => 'Yazı bulunamadı.',
                'http_status' => 404,
            ];
        }

        $ts = $now ?? time();
        $ymd = gmdate('Ymd', $ts);
        if (!$this->claimDailyToken($postId, $cleanReaction, $ipAddress, $ymd)) {
            return [
                'ok' => true,
                'duplicate' => true,
                'counts' => $this->countsForPost($postId),
                'http_status' => 200,
            ];
        }

        $nowSql = gmdate('Y-m-d H:i:s', $ts);
        if ($this->db->driver === DatabaseDriver::SQLITE) {
            $this->db->execute(
                'INSERT INTO post_reactions (post_id, reaction, count, updated_at) VALUES (?, ?, 1, ?)
                 ON CONFLICT(post_id, reaction) DO UPDATE SET count = count + 1, updated_at = excluded.updated_at',
                [$postId, $cleanReaction, $nowSql],
            );
        } else {
            $this->db->execute(
                'INSERT INTO post_reactions (post_id, reaction, count, updated_at) VALUES (?, ?, 1, ?)
                 ON DUPLICATE KEY UPDATE count = count + 1, updated_at = VALUES(updated_at)',
                [$postId, $cleanReaction, $nowSql],
            );
        }

        $counts = $this->countsForPost($postId);
        Event::dispatch('post.reacted', ['post_id' => $postId, 'reaction' => $cleanReaction, 'counts' => $counts]);

        return [
            'ok' => true,
            'duplicate' => false,
            'counts' => $counts,
            'http_status' => 200,
        ];
    }

    /**
     * Renders the zero-inline-script reaction bar and copy-link button for single posts.
     */
    public function renderWidget(int $postId, string $lang, string $postUrl, string $postTitle = ''): string
    {
        $counts = $this->countsForPost($postId);
        $isEn = strtolower($lang) === 'en';
        $e = static fn(string $v): string => Response::escape($v);

        $labels = [
            'clap' => ['emoji' => '👏', 'label' => $isEn ? 'Applaud' : 'Alkışla'],
            'helpful' => ['emoji' => '💡', 'label' => $isEn ? 'Helpful' : 'Faydalı'],
            'insightful' => ['emoji' => '🔖', 'label' => $isEn ? 'Insightful' : 'İlham Verici'],
        ];

        $buttons = '';
        foreach ($labels as $key => $meta) {
            $buttons .= sprintf(
                '<button type="button" class="reaction-btn" data-reaction-btn data-post-id="%d" data-reaction="%s" data-endpoint="/_hb/react" aria-pressed="false">'
                . '<span class="reaction-emoji" aria-hidden="true">%s</span>'
                . '<span class="reaction-label">%s</span>'
                . '<span class="reaction-count" data-reaction-count="%s">%d</span>'
                . '</button>',
                $postId,
                $e($key),
                $meta['emoji'],
                $e($meta['label']),
                $e($key),
                $counts[$key],
            );
        }

        $copyLabel = $isEn ? 'Copy link' : 'Bağlantıyı kopyala';
        $copiedLabel = $isEn ? 'Copied!' : 'Kopyalandı!';
        $heading = $isEn ? 'Was this article helpful?' : 'Bu yazı faydalı oldu mu?';

        return sprintf(
            '<section class="reaction-bar" aria-label="%s" data-post-reactions="%d">'
            . '<div class="reaction-heading">%s</div>'
            . '<div class="reaction-actions">%s'
            . '<button type="button" class="reaction-btn reaction-copy" data-copy-url="%s" data-copied-label="%s">'
            . '<span class="reaction-emoji" aria-hidden="true">🔗</span>'
            . '<span class="reaction-label" data-copy-label>%s</span>'
            . '</button></div></section>',
            $e($heading),
            $postId,
            $e($heading),
            $buttons,
            $e($postUrl),
            $e($copiedLabel),
            $e($copyLabel),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function topPosts(int $limit = 10): array
    {
        if (!$this->db->tableExists('post_reactions')) {
            return [];
        }
        $safeLimit = max(1, min(50, $limit));

        return $this->db->fetchAll(
            "SELECT p.id, p.title, p.slug, p.lang, SUM(pr.count) AS total_reactions
             FROM post_reactions pr
             INNER JOIN posts p ON p.id = pr.post_id
             WHERE p.status = 'published'
             GROUP BY p.id, p.title, p.slug, p.lang
             ORDER BY total_reactions DESC
             LIMIT {$safeLimit}",
        );
    }

    /**
     * Deletes flag files from before yesterday (UTC). A flag only blocks a repeat reaction on the
     * same day, so older ones are dead weight: one file per IP × post × reaction × day otherwise
     * piles up forever.
     */
    public function purgeOldFlags(?int $now = null): int
    {
        if (!is_dir($this->flagDir)) {
            return 0;
        }

        $keepFrom = gmdate('Ymd', ($now ?? time()) - 86400);
        $removed = 0;
        foreach (new \DirectoryIterator($this->flagDir) as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            if (preg_match('/^(\d{8})_[a-f0-9]{64}\.flag$/', $name, $m) === 1 && $m[1] < $keepFrom && @unlink($file->getPathname())) {
                $removed++;
            }
        }

        return $removed;
    }

    private function claimDailyToken(int $postId, string $reaction, string $ipAddress, string $ymd): bool
    {
        // Fail closed: without a writable flag directory repeat votes cannot be detected,
        // so count nothing rather than let one visitor inflate a post without limit.
        if (!is_dir($this->flagDir) && !@mkdir($this->flagDir, 0750, true) && !is_dir($this->flagDir)) {
            return false;
        }

        $salt = $this->config->string('security.app_key', __FILE__);
        $hash = hash_hmac('sha256', $ymd . '|' . $postId . '|' . $reaction . '|' . $ipAddress, $salt);
        $file = $this->flagDir . '/' . $ymd . '_' . $hash . '.flag';

        if (is_file($file)) {
            return false;
        }

        $fp = @fopen($file, 'xb');
        if ($fp === false) {
            return false;
        }
        @fclose($fp);

        return true;
    }
}
