<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Config;
use Core\Database;
use Core\Enums\PostStatus;
use Core\Event;
use Core\Response;
use Core\Security;
use Core\Security\SafeHttpClient;
use Core\Security\SafetyFlags;
use Throwable;

/**
 * Spam-protected threaded Comment Engine with:
 *  1. Hidden Honeypot trap (website_url)
 *  2. HMAC-signed submission timer (blocks instant bot submits < 3s & stale replays > 4h)
 *  3. Optional Cloudflare Turnstile verification
 *  4. Sliding-window IP rate limiting & salted ip_hash privacy storage
 */
final class CommentEngine
{
    public const int MIN_SUBMIT_SECONDS = 3;

    public const int MAX_FORM_AGE_SECONDS = 14400; // 4 hours

    public const int RATE_LIMIT_MAX = 5;

    public const int RATE_LIMIT_WINDOW = 600; // 10 minutes

    public string $turnstileSiteKey {
        get => trim($this->setting('turnstile_site_key', ''));
    }

    public string $turnstileSecretKey {
        get => trim($this->setting('turnstile_secret_key', ''));
    }

    public bool $isTurnstileEnabled {
        get => $this->turnstileSiteKey !== '' && $this->turnstileSecretKey !== '';
    }

    private readonly SafeHttpClient $safeHttp;

    /** @var array<string, string|null> */
    private array $settingsCache = [];

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly Security $security,
        ?SafeHttpClient $safeHttp = null,
    ) {
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
    }

    /**
     * Generates an HMAC-signed timestamp token embedded in public comment forms.
     *
     * @return array{ts: int, sig: string}
     */
    public function createTimerToken(?int $now = null): array
    {
        $ts = $now ?? time();
        $sig = hash_hmac('sha256', 'comment_ts:' . $ts, $this->hmacKey());

        return ['ts' => $ts, 'sig' => $sig];
    }

    /**
     * Verifies the signed form render timestamp and enforces minimum human typing time (>= 3s).
     *
     * @return array{ok: bool, error?: string}
     */
    public function verifyTimerToken(int $ts, string $sig, ?int $now = null): array
    {
        if ($ts <= 0 || $sig === '') {
            return ['ok' => false, 'error' => 'Form zamanlayıcı doğrulaması eksik.'];
        }

        $expected = hash_hmac('sha256', 'comment_ts:' . $ts, $this->hmacKey());
        if (!hash_equals($expected, $sig)) {
            return ['ok' => false, 'error' => 'Geçersiz form güvenlik imzası.'];
        }

        $elapsed = ($now ?? time()) - $ts;
        if ($elapsed < self::MIN_SUBMIT_SECONDS) {
            return ['ok' => false, 'error' => 'Yorum çok hızlı gönderildi. Lütfen birkaç saniye bekleyip tekrar deneyin.'];
        }

        if ($elapsed > self::MAX_FORM_AGE_SECONDS) {
            return ['ok' => false, 'error' => 'Formun süresi doldu. Sayfayı yenileyip tekrar gönderin.'];
        }

        return ['ok' => true];
    }

    /**
     * Verifies a Cloudflare Turnstile response token (with injectable HTTP client for testing).
     *
     * @param (callable(string, array<string, string>): array<string, mixed>)|null $httpClient
     */
    public function verifyTurnstile(string $token, string $ipAddress, ?callable $httpClient = null): bool
    {
        if (!$this->isTurnstileEnabled) {
            return true;
        }

        $trimmed = trim($token);
        if ($trimmed === '') {
            return false;
        }

        $payload = [
            'secret' => $this->turnstileSecretKey,
            'response' => $trimmed,
            'remoteip' => $ipAddress,
        ];

        try {
            if ($httpClient !== null) {
                $resp = $httpClient('https://challenges.cloudflare.com/turnstile/v0/siteverify', $payload);
                return !empty($resp['success']);
            }

            if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
                return false;
            }

            $resp = $this->safeHttp->request([
                'url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
                'method' => 'POST',
                'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
                'body' => http_build_query($payload),
                'timeout' => 4,
                'connect_timeout' => 3,
                'max_redirects' => 0,
                'max_bytes' => 65_536,
                'allowed_schemes' => ['https'],
                'allowed_ports' => [443],
                'allowed_hosts' => ['challenges.cloudflare.com'],
            ]);
            $decoded = $resp->body !== '' ? json_decode($resp->body, true) : null;

            return is_array($decoded) && !empty($decoded['success']);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Validates and persists a new public comment through Honeypot + Timer + Turnstile + Rate Limit.
     *
     * @param array<string, mixed> $input
     * @param (callable(string, array<string, string>): array<string, mixed>)|null $turnstileClient
     * @return array{ok: bool, id?: int, status?: string, error?: string, http_status?: int}
     */
    public function submit(
        int $postId,
        array $input,
        string $ipAddress,
        ?int $now = null,
        ?callable $turnstileClient = null,
    ): array {
        if ($this->setting('comments_enabled', '1') === '0') {
            return ['ok' => false, 'error' => 'Yorumlar site ayarlarından kapatılmıştır.', 'http_status' => 403];
        }

        // 1. Verify post exists and is published
        $post = $this->db->table('posts')
            ->select('id', 'status')
            ->where('id', $postId)
            ->where('status', PostStatus::PUBLISHED->value)
            ->first();

        if ($post === null) {
            return ['ok' => false, 'error' => 'Yorum yapılacak yazı bulunamadı.', 'http_status' => 404];
        }

        // 2. IP rate limiting (5 comments / 10 min)
        $rl = $this->security->consumeWindowLimit('comment_submit', $ipAddress, self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW, $now);
        if (!$rl['allowed']) {
            return ['ok' => false, 'error' => 'Çok fazla yorum gönderdiniz. Lütfen daha sonra tekrar deneyin.', 'http_status' => 429];
        }

        // 3. Validate author & content fields
        $name = trim((string) ($input['author_name'] ?? ''));
        $email = strtolower(trim((string) ($input['author_email'] ?? '')));
        $content = trim((string) ($input['content'] ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            return ['ok' => false, 'error' => 'Adınız 2 ile 100 karakter arasında olmalıdır.', 'http_status' => 422];
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            return ['ok' => false, 'error' => 'Geçerli bir e-posta adresi girin.', 'http_status' => 422];
        }
        if (mb_strlen($content) < 3 || mb_strlen($content) > 3000) {
            return ['ok' => false, 'error' => 'Yorum metni 3 ile 3000 karakter arasında olmalıdır.', 'http_status' => 422];
        }

        // 4. Honeypot trap (if bots fill the invisible website_url field, mark silently as spam)
        $honeypot = trim((string) ($input['website_url'] ?? ''));
        $isSpam = $honeypot !== '';

        // 5. Signed Timer check (blocks instant bot posts < 3s)
        if (!$isSpam) {
            $timer = $this->verifyTimerToken(
                (int) ($input['_ts'] ?? 0),
                (string) ($input['_ts_sig'] ?? ''),
                $now,
            );
            if (!$timer['ok']) {
                return ['ok' => false, 'error' => $timer['error'] ?? 'Zamanlayıcı doğrulaması başarısız.', 'http_status' => 422];
            }
        }

        // 6. Cloudflare Turnstile check (when configured)
        if (!$isSpam && $this->isTurnstileEnabled) {
            if ($turnstileClient === null && !SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
                return [
                    'ok' => false,
                    'error' => SafetyFlags::fromConfig($this->config)
                        ->exceptionFor(SafetyFlags::ALLOW_OUTBOUND_HTTP, 'Yorum robot doğrulaması (Turnstile) dış ağ kısıtı nedeniyle geçici olarak kapalıdır.')
                        ->getMessage(),
                    'http_status' => 503,
                ];
            }

            $tsToken = (string) ($input['cf-turnstile-response'] ?? '');
            if (!$this->verifyTurnstile($tsToken, $ipAddress, $turnstileClient)) {
                return ['ok' => false, 'error' => 'Robot doğrulaması (Turnstile) başarısız. Lütfen tekrar deneyin.', 'http_status' => 422];
            }
        }

        // 7. Link-spam heuristic (>= 4 URLs automatically quarantined as spam)
        if (!$isSpam && preg_match_all('/https?:\/\/\S+/i', $content) >= 4) {
            $isSpam = true;
        }

        // 8. Optional threaded parent_id verification
        $parentId = null;
        $rawParent = (int) ($input['parent_id'] ?? 0);
        if ($rawParent > 0) {
            $parentRow = $this->db->table('comments')
                ->select('id')
                ->where('id', $rawParent)
                ->where('post_id', $postId)
                ->first();
            if ($parentRow !== null) {
                $parentId = $rawParent;
            }
        }

        $status = $isSpam ? 'spam' : 'pending';
        $ipHash = hash_hmac('sha256', $ipAddress, $this->hmacKey());

        $commentId = $this->db->insert('comments', [
            'post_id' => $postId,
            'parent_id' => $parentId,
            'author_name' => $name,
            'author_email' => $email,
            'content' => $content,
            'status' => $status,
            'ip_hash' => $ipHash,
        ]);

        $created = $this->db->table('comments')->where('id', $commentId)->first();
        if ($created !== null) {
            Event::dispatch('comment.submitted', $created);
            if ($status !== 'spam') {
                Event::dispatch('comment.created', [
                    'id' => $commentId,
                    'post_id' => $postId,
                    'author_name' => $name,
                    'content' => $content,
                    'status' => $status,
                ]);
            }
        }

        return [
            'ok' => true,
            'id' => $commentId,
            'status' => $status,
            'http_status' => 201,
        ];
    }

    /**
     * Returns approved comments for a post organized as a threaded parent -> replies list.
     *
     * @return list<array<string, mixed>>
     */
    public function approvedForPost(int $postId): array
    {
        $rows = $this->db->table('comments')
            ->select('id', 'post_id', 'parent_id', 'author_name', 'content', 'created_at')
            ->where('post_id', $postId)
            ->where('status', 'approved')
            ->orderBy('id', 'ASC')
            ->get();

        $byId = [];
        foreach ($rows as $row) {
            $row['replies'] = [];
            $byId[(int) $row['id']] = $row;
        }

        $tree = [];
        foreach ($byId as $id => &$node) {
            $pid = isset($node['parent_id']) && is_numeric($node['parent_id']) ? (int) $node['parent_id'] : 0;
            if ($pid > 0 && isset($byId[$pid])) {
                $byId[$pid]['replies'][] = &$node;
            } else {
                $tree[] = &$node;
            }
        }
        unset($node);

        return $tree;
    }

    public function findApprovedAuthorName(int $postId, int $commentId): ?string
    {
        if ($postId <= 0 || $commentId <= 0) {
            return null;
        }

        $row = $this->db->table('comments')
            ->select('author_name')
            ->where('id', $commentId)
            ->where('post_id', $postId)
            ->where('status', 'approved')
            ->first();

        return $row !== null ? (string) ($row['author_name'] ?? '') : null;
    }

    /**
     * Lists comments for the Admin moderation queue joined with post title & slug.
     *
     * @return array{items: list<array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function listModeration(?string $status = null, int $page = 1, int $perPage = 25): array
    {
        $qb = $this->db->table('comments', 'c')
            ->select('c.id', 'c.post_id', 'c.parent_id', 'c.author_name', 'c.author_email', 'c.content', 'c.status', 'c.created_at', 'p.title AS post_title', 'p.lang AS post_lang', 'p.slug AS post_slug')
            ->leftJoin('posts', 'c.post_id', '=', 'p.id', 'p')
            ->orderBy('c.id', 'DESC');

        if ($status !== null && in_array($status, ['pending', 'approved', 'spam'], true)) {
            $qb->where('c.status', $status);
        }

        return $qb->paginate($page, $perPage);
    }

    public function setStatus(int $commentId, string $status): bool
    {
        if (!in_array($status, ['pending', 'approved', 'spam'], true)) {
            return false;
        }

        $comment = $this->db->table('comments')->where('id', $commentId)->first();
        if ($comment === null) {
            return false;
        }

        $this->db->table('comments')->where('id', $commentId)->update(['status' => $status]);
        Event::dispatch('comment.status_changed', $commentId, $status, (int) $comment['post_id']);

        return true;
    }

    public function delete(int $commentId): bool
    {
        $comment = $this->db->table('comments')->where('id', $commentId)->first();
        if ($comment === null) {
            return false;
        }

        $this->db->table('comments')->where('id', $commentId)->delete();
        Event::dispatch('comment.deleted', $commentId, (int) $comment['post_id']);

        return true;
    }

    public function saveTurnstileSettings(string $siteKey, string $secretKey): void
    {
        $pairs = [
            'turnstile_site_key' => trim($siteKey),
            'turnstile_secret_key' => trim($secretKey),
        ];

        foreach ($pairs as $k => $v) {
            $this->db->table('settings')->upsert(
                ['setting_key' => $k, 'setting_value' => $v, 'autoload' => 1],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }
    }

    /**
     * Renders an accessible, XSS-safe public comment form with Honeypot, signed Timer, and optional Turnstile.
     */
    public function renderCommentForm(
        int $postId,
        string $actionUrl = '/comments',
        ?int $now = null,
        string $lang = 'tr',
        int $replyToId = 0,
        ?string $replyToAuthor = null,
    ): string {
        $e = static fn(string $v): string => Response::escape($v);
        $timer = $this->createTimerToken($now);
        $isEn = strtolower($lang) === 'en';

        $turnstileHtml = '';
        if ($this->isTurnstileEnabled) {
            $turnstileHtml = '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'
                . '<div class="cf-turnstile" data-sitekey="' . $e($this->turnstileSiteKey) . '"></div>';
        }

        $parentHtml = '';
        $replyNoticeHtml = '';
        if ($replyToId > 0) {
            $parentHtml = '<input type="hidden" name="parent_id" value="' . $replyToId . '">';
            $targetName = ($replyToAuthor !== null && trim($replyToAuthor) !== '') ? trim($replyToAuthor) : ('#' . $replyToId);
            $replyNoticeHtml = $isEn
                ? '<div class="hb-reply-notice">Replying to <strong>' . $e($targetName) . '</strong> &mdash; <a href="?#comment-form">Cancel</a></div>'
                : '<div class="hb-reply-notice"><strong>' . $e($targetName) . '</strong> yorumuna yanıt veriyorsunuz &mdash; <a href="?#comment-form">İptal</a></div>';
        }

        $labelName = $isEn ? 'Your Name' : 'Adınız';
        $labelEmail = $isEn ? 'Email (not published)' : 'E-posta (yayınlanmaz)';
        $labelContent = $isEn ? 'Your Comment' : 'Yorumunuz';
        $btnSubmit = $isEn ? 'Post Comment' : 'Yorumu Gönder';

        return <<<HTML
<form id="comment-form" method="post" action="{$e($actionUrl)}" class="hb-comment-form">
<input type="hidden" name="post_id" value="{$postId}">
{$parentHtml}
<input type="hidden" name="_ts" value="{$timer['ts']}">
<input type="hidden" name="_ts_sig" value="{$e($timer['sig'])}">
{$replyNoticeHtml}
<div style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden" aria-hidden="true">
<label for="hb-website-url">Website</label>
<input id="hb-website-url" name="website_url" type="text" tabindex="-1" autocomplete="off" value="">
</div>
<div class="hb-field"><label for="hb-c-name">{$e($labelName)}</label><input id="hb-c-name" name="author_name" type="text" required maxlength="100"></div>
<div class="hb-field"><label for="hb-c-email">{$e($labelEmail)}</label><input id="hb-c-email" name="author_email" type="email" required maxlength="190"></div>
<div class="hb-field"><label for="hb-c-content">{$e($labelContent)}</label><textarea id="hb-c-content" name="content" rows="4" required maxlength="3000"></textarea></div>
{$turnstileHtml}
<button type="submit" class="hb-btn">{$e($btnSubmit)}</button>
</form>
HTML;
    }

    private function hmacKey(): string
    {
        $appKey = $this->config->string('security.app_key', '');

        return $appKey !== '' ? $appKey : hash('sha256', $this->config->basePath . '|hiderblog-comment');
    }

    private function setting(string $key, string $default = ''): string
    {
        if (array_key_exists($key, $this->settingsCache)) {
            return $this->settingsCache[$key] ?? $default;
        }

        try {
            $val = $this->db->table('settings')
                ->where('setting_key', $key)
                ->value('setting_value');
            $this->settingsCache[$key] = is_string($val) ? $val : null;

            return $this->settingsCache[$key] ?? $default;
        } catch (Throwable) {
            return $default;
        }
    }
}
