<?php

declare(strict_types=1);

namespace Core\Content;

use Core\App;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Database;
use Core\Enums\LockType;
use Core\Event;
use Core\Http\Cookie;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Security\SecretVault;
use Core\Session;
use Dom\Element;
use Dom\HTMLDocument;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Content Lock Engine (Lead Capture & Paywall) — v2.0 Faz 5.3:
 *  - Server-side HTML5 DOM truncation (zero locked-body leakage in HTML or .md endpoints)
 *  - Supports explicit `[paywall]` / `<!-- paywall -->` markers OR automatic N-paragraph teaser cutoff
 *  - E-mail Lead Capture into `newsletter_subscribers` with HMAC-SHA256 signed HttpOnly unlock cookies
 *  - Extensible Membership Paywall hooks (`paywall.can_access`, `paywall.render_member_gate`)
 *  - Google-compliant `isAccessibleForFree: false` JSON-LD annotation via `seo.json_ld` filter
 */
final class ContentLocker
{
    public const string LEAD_COOKIE_NAME = 'hb_lead_unlock';

    public const string MEMBER_COOKIE_NAME = 'hb_member_unlock';

    public const string MARKER_HTML = '<div class="hb-paywall-marker" data-paywall-break="1"></div>';

    private const string ROOT_ID = 'hb-paywall-split-root';

    private const array DEFAULT_SETTINGS = [
        'paywall_enabled' => '1',
        'paywall_preview_paragraphs' => '2',
        'paywall_cookie_days' => '30',
        'paywall_email_title' => 'Bu İçeriğin Devamını Ücretsiz Okuyun',
        'paywall_email_desc' => 'E-posta adresinizi bırakın; yazının tamamı anında açılsın ve yeni rehberlerimizden ilk siz haberdar olun.',
        'paywall_email_cta' => 'İçeriğin Kilidini Aç',
        'paywall_member_title' => 'Üyelere Özel Premium İçerik',
        'paywall_member_desc' => 'Bu yazının devamı yalnızca kayıtlı üyeler ve aboneler içindir. Devam etmek için giriş yapın veya üye olun.',
        'paywall_member_cta_text' => 'Üye Girişi Yap',
        'paywall_member_cta_url' => '',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    public bool $isEnabled {
        get => $this->setting('paywall_enabled', '1') === '1';
    }

    public int $previewParagraphs {
        get => max(1, min(20, (int) $this->setting('paywall_preview_paragraphs', '2')));
    }

    public int $cookieDays {
        get => max(1, min(365, (int) $this->setting('paywall_cookie_days', '30')));
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly ?Security $security = null,
        private readonly bool $moduleEnabled = true,
    ) {}

    // ========================================================================
    // 1. Lock Status & Access Evaluation
    // ========================================================================

    /**
     * Checks whether a post/page row has an active lock configured.
     *
     * @param array<string, mixed> $post
     */
    public function isPostLocked(array $post): bool
    {
        if (!$this->isEnabled) {
            return false;
        }

        $isLockedFlag = ((int) ($post['is_locked'] ?? 0)) === 1;
        $lockType = LockType::fromString((string) ($post['lock_type'] ?? 'none'));

        return $isLockedFlag && $lockType->isLocked();
    }

    /**
     * Resolves the effective LockType for a post row.
     *
     * @param array<string, mixed> $post
     */
    public function lockTypeFor(array $post): LockType
    {
        if (!$this->isPostLocked($post)) {
            return LockType::NONE;
        }

        return LockType::fromString((string) ($post['lock_type'] ?? 'none'));
    }

    /**
     * Evaluates whether the incoming request has access to view the full body of a locked post.
     *
     * @param array<string, mixed> $post
     */
    public function canAccess(array $post, Request $request, ?App $app = null): bool
    {
        $lockType = $this->lockTypeFor($post);
        if ($lockType === LockType::NONE) {
            return true;
        }

        // 1. Allow third-party membership / payment plugins to decide via filter hook
        $hookDecision = Event::apply('paywall.can_access', null, $post, $request);
        if (is_bool($hookDecision)) {
            return $hookDecision;
        }

        // 2. Authenticated panel/member session always gets access
        if ($this->hasAuthenticatedUser($request, $app)) {
            return true;
        }

        // 3. Valid signed member unlock cookie grants access to both member & email locks
        if ($this->verifySignedUnlockCookie($request->cookie(self::MEMBER_COOKIE_NAME), 'member') !== null) {
            return true;
        }

        // 4. For email locks, verify signed lead cookie and active subscriber status
        if ($lockType === LockType::EMAIL) {
            $payload = $this->verifySignedUnlockCookie($request->cookie(self::LEAD_COOKIE_NAME), 'email');
            if ($payload !== null) {
                $sid = (int) ($payload['sid'] ?? 0);
                $tokHash = (string) ($payload['tok_h'] ?? '');
                if ($sid > 0 && $tokHash !== '' && $this->isActiveSubscriberCookie($sid, $tokHash)) {
                    return true;
                }
            }
        }

        return false;
    }

    // ========================================================================
    // 2. Server-Side Content Truncation & Gate Rendering
    // ========================================================================

    /**
     * Truncates rendered HTML at the explicit paywall marker or after N top-level paragraphs,
     * discarding locked content completely on the server and appending the Lead/Paywall gate UI.
     *
     * @param array<string, mixed> $post
     */
    public function applyGateToHtml(string $html, array $post, Request $request): string
    {
        $lockType = $this->lockTypeFor($post);
        if ($lockType === LockType::NONE) {
            return $html;
        }

        $teaserHtml = $this->extractTeaserHtml($html, $this->previewParagraphs);
        $gateHtml = $this->renderGateCard($lockType, $post, $request);

        return '<div class="hb-paywall-teaser">' . $teaserHtml . '<div class="hb-paywall-fade" aria-hidden="true"></div></div>'
            . "\n" . $gateHtml;
    }

    /**
     * Removes visual paywall marker divs when a visitor has unlocked full access.
     */
    public function stripMarker(string $html): string
    {
        return str_replace(
            [self::MARKER_HTML, '<!-- paywall -->', '<!-- more -->'],
            '',
            $html,
        );
    }

    /**
     * Extracts a safe Markdown teaser for `.md` AI endpoints so locked content never leaks.
     *
     * @param array<string, mixed> $post
     */
    public function extractMarkdownTeaser(string $markdown, array $post): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($markdown));
        if ($normalized === '') {
            return '';
        }

        // Check explicit marker first
        if (preg_match('/^\s*(?:\[paywall\]|<!--\s*(?:paywall|more)\s*-->)\s*$/mi', $normalized, $m, PREG_OFFSET_CAPTURE) === 1) {
            $teaser = trim(substr($normalized, 0, (int) $m[0][1]));
        } else {
            $blocks = preg_split("/\n{2,}/", $normalized) ?: [];
            $kept = array_slice($blocks, 0, max(1, $this->previewParagraphs));
            $teaser = trim(implode("\n\n", $kept));
        }

        $lockType = $this->lockTypeFor($post);
        $notice = $lockType === LockType::MEMBER
            ? '> **Üyelere Özel İçerik:** Bu yazının devamı yalnızca kayıtlı üyeler için erişilebilirdir.'
            : '> **Kilitli İçerik:** Bu yazının devamını okumak için sayfa üzerinden e-posta adresinizle kilidi açabilirsiniz.';

        return ($teaser !== '' ? $teaser . "\n\n" : '') . $notice;
    }

    /**
     * Extracts teaser HTML up to the explicit paywall marker OR the N-th top-level paragraph.
     */
    public function extractTeaserHtml(string $html, int $maxParagraphs = 2): string
    {
        if (trim($html) === '') {
            return '';
        }

        // Normalize raw HTML paywall comments to our marker div before DOM parsing
        $prepared = preg_replace('/<!--\s*(?:paywall|more)\s*-->/i', self::MARKER_HTML, $html) ?? $html;

        if (class_exists(HTMLDocument::class)) {
            try {
                return $this->extractTeaserHtml5($prepared, max(1, $maxParagraphs));
            } catch (Throwable) {
                // Fall back cleanly to legacy DOMDocument below.
            }
        }

        return $this->extractTeaserLegacy($prepared, max(1, $maxParagraphs));
    }

    /**
     * Renders the Lead Capture (email) or Membership Paywall card HTML.
     *
     * @param array<string, mixed> $post
     */
    public function renderGateCard(LockType $lockType, array $post, Request $request): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $lang = strtolower((string) ($post['lang'] ?? 'tr'));
        $postId = (int) ($post['id'] ?? 0);
        $returnPath = '/' . $lang . '/' . (string) ($post['slug'] ?? '');
        $errorParam = trim((string) ($request->queryParam('lock_error') ?? ''));

        if ($lockType === LockType::MEMBER) {
            $title = $this->setting('paywall_member_title', self::DEFAULT_SETTINGS['paywall_member_title']);
            $desc = $this->setting('paywall_member_desc', self::DEFAULT_SETTINGS['paywall_member_desc']);
            $ctaText = $this->setting('paywall_member_cta_text', self::DEFAULT_SETTINGS['paywall_member_cta_text']);
            $ctaUrl = trim($this->setting('paywall_member_cta_url', ''));
            if ($ctaUrl === '') {
                $ctaUrl = $this->config->adminPath . '/login';
            }

            $badge = $lang === 'en' ? 'Members Only' : 'Üyelere Özel';
            $cardHtml = sprintf(
                '<section class="hb-paywall-gate hb-paywall-locked hb-paywall-member" data-lock-type="member" aria-label="%s">'
                . '<span class="hb-paywall-badge">%s</span>'
                . '<h3 class="hb-paywall-title">%s</h3>'
                . '<p class="hb-paywall-desc">%s</p>'
                . '<div class="hb-paywall-actions">'
                . '<a href="%s" class="hb-btn hb-paywall-cta">%s</a>'
                . '</div>'
                . '</section>',
                $e($badge),
                $e($badge),
                $e($title),
                $e($desc),
                $e($ctaUrl),
                $e($ctaText),
            );

            $filtered = Event::apply('paywall.render_member_gate', $cardHtml, $post, $request);

            return is_string($filtered) ? $filtered : $cardHtml;
        }

        if (!$this->moduleEnabled) {
            $badge = $lang === 'en' ? 'Protected Content' : 'Korumalı İçerik';
            $title = $lang === 'en' ? 'This content is protected' : 'Bu içerik korumalıdır';
            $desc = $lang === 'en'
                ? 'Unlocking is currently unavailable on this site.'
                : 'Bu içerik şu anda kilitli durumdadır.';
            $cardHtml = sprintf(
                '<section class="hb-paywall-gate hb-paywall-locked hb-paywall-email" data-lock-type="email" aria-label="%s">'
                . '<span class="hb-paywall-badge">%s</span>'
                . '<h3 class="hb-paywall-title">%s</h3>'
                . '<p class="hb-paywall-desc">%s</p>'
                . '</section>',
                $e($badge),
                $e($badge),
                $e($title),
                $e($desc),
            );

            $filtered = Event::apply('paywall.render_email_gate', $cardHtml, $post, $request);

            return is_string($filtered) ? $filtered : $cardHtml;
        }

        // Email Lead Capture Gate
        $title = $this->setting('paywall_email_title', self::DEFAULT_SETTINGS['paywall_email_title']);
        $desc = $this->setting('paywall_email_desc', self::DEFAULT_SETTINGS['paywall_email_desc']);
        $ctaText = $this->setting('paywall_email_cta', self::DEFAULT_SETTINGS['paywall_email_cta']);
        $badge = $lang === 'en' ? 'Free Unlock' : 'E-Posta ile Ücretsiz Aç';
        $placeholder = $lang === 'en' ? 'you@example.com' : 'ornek@eposta.com';
        $privacyNote = $lang === 'en'
            ? 'No spam. Unsubscribe anytime with one click.'
            : 'Spam göndermiyoruz. İstediğiniz zaman tek tıkla çıkabilirsiniz.';

        $errorHtml = '';
        if ($errorParam !== '') {
            $errorMsg = match ($errorParam) {
                'invalid_email' => 'Lütfen geçerli bir e-posta adresi girin.',
                'rate_limit' => 'Çok fazla deneme yapıldı. Lütfen birkaç dakika sonra tekrar deneyin.',
                default => 'Kilit açılırken bir sorun oluştu. Lütfen tekrar deneyin.',
            };
            $errorHtml = '<div class="hb-paywall-error" role="alert">' . $e($errorMsg) . '</div>';
        }

        $formToken = $this->createUnlockFormToken($postId);

        $cardHtml = sprintf(
            '<section class="hb-paywall-gate hb-paywall-locked hb-paywall-email" data-lock-type="email" aria-label="%s">'
            . '<span class="hb-paywall-badge">%s</span>'
            . '<h3 class="hb-paywall-title">%s</h3>'
            . '<p class="hb-paywall-desc">%s</p>'
            . '%s'
            . '<form method="post" action="/_hb/unlock" class="hb-paywall-form">'
            . '<input type="hidden" name="post_id" value="%d">'
            . '<input type="hidden" name="return_url" value="%s">'
            . '<input type="hidden" name="_lock_token" value="%s">'
            . '<div style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden" aria-hidden="true">'
            . '<label for="hb-hp-web">Website</label><input id="hb-hp-web" name="website_url" type="text" tabindex="-1" autocomplete="off">'
            . '</div>'
            . '<div class="hb-paywall-input-row">'
            . '<input type="email" name="email" placeholder="%s" autocomplete="email" required aria-label="E-posta adresi">'
            . '<button type="submit" class="hb-btn hb-paywall-cta">%s</button>'
            . '</div>'
            . '<label class="hb-paywall-consent" style="display:flex;align-items:center;gap:8px;font-size:0.875rem;margin-top:8px;cursor:pointer;">'
            . '<input type="checkbox" name="marketing_consent" value="1">'
            . '<span>Yeni yazılardan ve bültenden haberdar olmak istiyorum (isteğe bağlı).</span>'
            . '</label>'
            . '<p class="hb-paywall-note">%s</p>'
            . '</form>'
            . '</section>',
            $e($badge),
            $e($badge),
            $e($title),
            $e($desc),
            $errorHtml,
            $postId,
            $e($returnPath),
            $e($formToken),
            $e($placeholder),
            $e($ctaText),
            $e($privacyNote),
        );

        $filtered = Event::apply('paywall.render_email_gate', $cardHtml, $post, $request);

        return is_string($filtered) ? $filtered : $cardHtml;
    }

    // ========================================================================
    // 3. Lead Capture & Cookie Signing (`/_hb/unlock`)
    // ========================================================================

    /**
     * Validates an email unlock submission, records/reactivates the lead in `newsletter_subscribers`,
     * and returns an HMAC-SHA256 signed HttpOnly unlock Cookie.
     *
     * @return array{ok: bool, error?: string, error_code?: string, cookie?: Cookie, email?: string, subscriber_id?: int}
     */
    public function unlockWithEmail(
        string $rawEmail,
        int $postId,
        Request $request,
        ?string $honeypot = null,
        ?string $formToken = null,
        bool $marketingConsent = false,
    ): array {
        // Honeypot check
        if ($honeypot !== null && trim($honeypot) !== '') {
            return ['ok' => false, 'error' => 'Spam koruması tetiklendi.', 'error_code' => 'spam'];
        }

        // Form token is strictly mandatory; missing, null, or empty tokens are rejected fail-closed
        if ($formToken === null || trim($formToken) === '') {
            return ['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız (güvenlik belirteci eksik).', 'error_code' => 'missing_token'];
        }

        // Verify signed unlock form token (must match postId and not be expired)
        if (!$this->verifyUnlockFormToken($formToken, $postId)) {
            if ($this->security !== null) {
                $this->security->hitRateLimit('paywall_unlock', $request->ip);
            }
            return ['ok' => false, 'error' => 'Güvenlik doğrulaması başarısız veya süresi dolmuş. Sayfayı yenileyip tekrar deneyin.', 'error_code' => 'invalid_token'];
        }

        // Rate limit check
        if ($this->security !== null) {
            $rl = $this->security->checkRateLimit('paywall_unlock', $request->ip);
            if (!$rl['allowed']) {
                return ['ok' => false, 'error' => 'Çok fazla deneme yapıldı. Lütfen bekleyin.', 'error_code' => 'rate_limit'];
            }
        }

        $email = strtolower(trim($rawEmail));
        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            if ($this->security !== null) {
                $this->security->hitRateLimit('paywall_unlock', $request->ip);
            }
            return ['ok' => false, 'error' => 'Geçerli bir e-posta adresi girin.', 'error_code' => 'invalid_email'];
        }

        // Separate lead acquisition from marketing newsletter consent.
        // If user gave explicit consent, status is 'active'; if not, status is 'pending' (lead only).
        // Newsletter campaigns only target active subscribers, while isActiveSubscriberToken permits both.
        $existing = $this->db->table('newsletter_subscribers')
            ->where('email', $email)
            ->first();

        if ($existing !== null) {
            $subscriberId = (int) $existing['id'];
            $token = (string) ($existing['token'] ?? '');
            if ($token === '') {
                $token = bin2hex(random_bytes(32));
                $this->db->table('newsletter_subscribers')
                    ->where('id', $subscriberId)
                    ->update(['token' => $token]);
            }
            $currentStatus = (string) ($existing['status'] ?? '');
            if ($currentStatus === '') {
                $this->db->table('newsletter_subscribers')
                    ->where('id', $subscriberId)
                    ->update(['status' => 'pending']);
            }
        } else {
            $token = bin2hex(random_bytes(32));
            $targetStatus = $marketingConsent ? 'active' : 'pending';
            $subscriberId = $this->db->insert('newsletter_subscribers', [
                'email' => $email,
                'status' => $targetStatus,
                'token' => $token,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }

        $cookie = $this->createSignedLeadCookie($subscriberId, $token, $request->isSecure);

        Event::dispatch('paywall.unlocked', $postId, $email, 'email', $subscriberId);

        return [
            'ok' => true,
            'cookie' => $cookie,
            'email' => $email,
            'subscriber_id' => $subscriberId,
        ];
    }

    /**
     * Issues a signed membership unlock cookie (usable by membership/payment plugins).
     */
    public function issueMemberCookie(string $memberToken, bool $isSecure = false): Cookie
    {
        return $this->createSignedUnlockCookie(
            name: self::MEMBER_COOKIE_NAME,
            scope: 'member',
            token: $memberToken,
            isSecure: $isSecure,
        );
    }

    public function createUnlockFormToken(int $postId): string
    {
        $ts = (string) time();
        $sig = hash_hmac('sha256', 'unlock_form|' . $postId . '|' . $ts, $this->signingKey());

        return $ts . '.' . substr($sig, 0, 32);
    }

    public function verifyUnlockFormToken(string $token, int $postId): bool
    {
        $parts = explode('.', trim($token), 2);
        if (count($parts) !== 2 || !ctype_digit($parts[0])) {
            return false;
        }

        $ts = (int) $parts[0];
        $age = time() - $ts;
        if ($age < 0 || $age > 86400) {
            return false;
        }

        $expected = substr(hash_hmac('sha256', 'unlock_form|' . $postId . '|' . $parts[0], $this->signingKey()), 0, 32);

        return hash_equals($expected, $parts[1]);
    }

    // ========================================================================
    // 4. Admin Overview, Leads & Settings
    // ========================================================================

    /**
     * @return list<array<string, mixed>>
     */
    public function listLockedPosts(int $limit = 50): array
    {
        return $this->db->table('posts')
            ->select('id', 'type', 'status', 'lang', 'slug', 'title', 'is_locked', 'lock_type', 'published_at')
            ->where('is_locked', 1)
            ->where('lock_type', '!=', LockType::NONE->value)
            ->orderBy('updated_at', 'DESC')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listLeads(int $limit = 50): array
    {
        return $this->db->table('newsletter_subscribers')
            ->orderBy('id', 'DESC')
            ->limit(max(1, $limit))
            ->get();
    }

    public function deleteLead(int $id): bool
    {
        return $this->db->table('newsletter_subscribers')
            ->where('id', $id)
            ->delete() > 0;
    }

    /**
     * @return array{locked_total: int, email_locked: int, member_locked: int, leads_total: int, leads_active: int}
     */
    public function stats(): array
    {
        $lockedTotal = $this->db->table('posts')
            ->where('is_locked', 1)
            ->where('lock_type', '!=', LockType::NONE->value)
            ->count();
        $emailLocked = $this->db->table('posts')
            ->where('is_locked', 1)
            ->where('lock_type', LockType::EMAIL->value)
            ->count();
        $memberLocked = $this->db->table('posts')
            ->where('is_locked', 1)
            ->where('lock_type', LockType::MEMBER->value)
            ->count();
        $leadsTotal = $this->db->table('newsletter_subscribers')->count();
        $leadsActive = $this->db->table('newsletter_subscribers')
            ->where('status', 'active')
            ->count();

        return [
            'locked_total' => $lockedTotal,
            'email_locked' => $emailLocked,
            'member_locked' => $memberLocked,
            'leads_total' => $leadsTotal,
            'leads_active' => $leadsActive,
        ];
    }

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * @return array<string, string|int|bool>
     */
    public function settingsSummary(): array
    {
        return [
            'paywall_enabled' => $this->isEnabled,
            'paywall_preview_paragraphs' => $this->previewParagraphs,
            'paywall_cookie_days' => $this->cookieDays,
            'paywall_email_title' => $this->setting('paywall_email_title'),
            'paywall_email_desc' => $this->setting('paywall_email_desc'),
            'paywall_email_cta' => $this->setting('paywall_email_cta'),
            'paywall_member_title' => $this->setting('paywall_member_title'),
            'paywall_member_desc' => $this->setting('paywall_member_desc'),
            'paywall_member_cta_text' => $this->setting('paywall_member_cta_text'),
            'paywall_member_cta_url' => $this->setting('paywall_member_cta_url'),
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $ctaUrl = trim((string) ($input['paywall_member_cta_url'] ?? ''));
        if ($ctaUrl !== '' && !str_starts_with($ctaUrl, '/')) {
            $scheme = strtolower((string) (parse_url($ctaUrl, PHP_URL_SCHEME) ?: ''));
            if (!in_array($scheme, ['http', 'https'], true) || filter_var($ctaUrl, FILTER_VALIDATE_URL) === false) {
                throw new InvalidArgumentException('Üyelik CTA URL yalnızca göreceli yol (/...) veya http(s):// olmalıdır.');
            }
        }

        $pairs = [
            'paywall_enabled' => !empty($input['paywall_enabled']) && (string) $input['paywall_enabled'] !== '0' ? '1' : '0',
            'paywall_preview_paragraphs' => (string) max(1, min(20, (int) ($input['paywall_preview_paragraphs'] ?? 2))),
            'paywall_cookie_days' => (string) max(1, min(365, (int) ($input['paywall_cookie_days'] ?? 30))),
            'paywall_email_title' => mb_substr(trim((string) ($input['paywall_email_title'] ?? self::DEFAULT_SETTINGS['paywall_email_title'])), 0, 160),
            'paywall_email_desc' => mb_substr(trim((string) ($input['paywall_email_desc'] ?? self::DEFAULT_SETTINGS['paywall_email_desc'])), 0, 400),
            'paywall_email_cta' => mb_substr(trim((string) ($input['paywall_email_cta'] ?? self::DEFAULT_SETTINGS['paywall_email_cta'])), 0, 60),
            'paywall_member_title' => mb_substr(trim((string) ($input['paywall_member_title'] ?? self::DEFAULT_SETTINGS['paywall_member_title'])), 0, 160),
            'paywall_member_desc' => mb_substr(trim((string) ($input['paywall_member_desc'] ?? self::DEFAULT_SETTINGS['paywall_member_desc'])), 0, 400),
            'paywall_member_cta_text' => mb_substr(trim((string) ($input['paywall_member_cta_text'] ?? self::DEFAULT_SETTINGS['paywall_member_cta_text'])), 0, 60),
            'paywall_member_cta_url' => mb_substr($ctaUrl, 0, 255),
        ];

        foreach ($pairs as $key => $value) {
            $this->db->table('settings')->upsert(
                [
                    'setting_key' => $key,
                    'setting_value' => $value,
                    'autoload' => 1,
                ],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }

        $this->settingsCache = null;
        Event::dispatch('paywall_settings.after_save', $pairs);
    }

    // ========================================================================
    // 5. Core Event & SEO Structured Data Hooks
    // ========================================================================

    public function registerHooks(App $app): void
    {
        // Annotate locked articles in JSON-LD with Google Paywall schema (`isAccessibleForFree: false`)
        Event::filter('seo.json_ld', function (array $payload, array $post): array {
            if (!$this->isPostLocked($post)) {
                return $payload;
            }

            if (!isset($payload['@graph']) || !is_array($payload['@graph'])) {
                return $payload;
            }

            foreach ($payload['@graph'] as $idx => $node) {
                if (!is_array($node)) {
                    continue;
                }
                $type = (string) ($node['@type'] ?? '');
                if (in_array($type, ['Article', 'NewsArticle', 'HowTo', 'BlogPosting'], true)) {
                    $payload['@graph'][$idx]['isAccessibleForFree'] = false;
                    $payload['@graph'][$idx]['hasPart'] = [
                        '@type' => 'WebPageElement',
                        'isAccessibleForFree' => false,
                        'cssSelector' => '.hb-paywall-locked',
                    ];
                }
            }

            return $payload;
        }, priority: 15);

        // Protect `.md` AI endpoints from leaking full locked post bodies
        Event::filter('seo.markdown_body', function (string $bodyMd, array $post) use ($app): string {
            if (!$this->isPostLocked($post)) {
                return $bodyMd;
            }

            $request = $app->has(Request::class) ? $app->make(Request::class) : null;
            if ($request instanceof Request && $this->canAccess($post, $request, $app)) {
                return trim(preg_replace('/^\s*(?:\[paywall\]|<!--\s*(?:paywall|more)\s*-->)\s*$/mi', '', $bodyMd) ?? $bodyMd);
            }

            return $this->extractMarkdownTeaser($bodyMd, $post);
        }, priority: 15);

        // Purge cache when paywall settings change
        Event::listen('paywall_settings.after_save', static function () use ($app): void {
            if ($app->has(Cache::class)) {
                $cache = $app->make(Cache::class);
                if ($cache instanceof Cache) {
                    $cache->purgeAll();
                }
            }
        }, priority: 10);
    }

    // ========================================================================
    // Internal DOM Splitting & Crypto Helpers
    // ========================================================================

    private function extractTeaserHtml5(string $html, int $maxParagraphs): string
    {
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body><div id="' . self::ROOT_ID . '">' . $html . '</div></body></html>';
        $doc = HTMLDocument::createFromString($wrapped, LIBXML_NOERROR);
        $root = $doc->getElementById(self::ROOT_ID);
        if (!$root instanceof Element) {
            return $html;
        }

        // 1. Check if an explicit paywall marker exists anywhere at top-level
        $markerNode = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof Element && $child->getAttribute('data-paywall-break') === '1') {
                $markerNode = $child;
                break;
            }
        }

        if ($markerNode !== null) {
            $toRemove = [];
            $pastMarker = false;
            foreach ($root->childNodes as $child) {
                if ($child === $markerNode) {
                    $pastMarker = true;
                }
                if ($pastMarker) {
                    $toRemove[] = $child;
                }
            }
            foreach ($toRemove as $node) {
                $root->removeChild($node);
            }

            return trim($root->innerHTML);
        }

        // 2. Otherwise keep up to $maxParagraphs top-level <p> elements (and headings preceding them)
        $seenParagraphs = 0;
        $toRemove = [];
        $cut = false;
        foreach ($root->childNodes as $child) {
            if ($cut) {
                $toRemove[] = $child;
                continue;
            }
            if ($child instanceof Element && strtolower($child->tagName) === 'p') {
                $seenParagraphs++;
                if ($seenParagraphs >= $maxParagraphs) {
                    $cut = true;
                }
            }
        }

        foreach ($toRemove as $node) {
            $root->removeChild($node);
        }

        return trim($root->innerHTML);
    }

    private function extractTeaserLegacy(string $html, int $maxParagraphs): string
    {
        if (!class_exists(DOMDocument::class)) {
            return $html;
        }

        $prev = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument('1.0', 'UTF-8');
            $wrapped = '<?xml encoding="UTF-8"><div id="' . self::ROOT_ID . '">' . $html . '</div>';
            $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
            $root = $dom->getElementById(self::ROOT_ID);
            if (!$root instanceof DOMElement) {
                return $html;
            }

            $out = '';
            $hasMarker = false;
            foreach ($root->childNodes as $child) {
                if ($child instanceof DOMElement && $child->getAttribute('data-paywall-break') === '1') {
                    $hasMarker = true;
                    break;
                }
            }

            $seenParagraphs = 0;
            foreach ($root->childNodes as $child) {
                if ($hasMarker) {
                    if ($child instanceof DOMElement && $child->getAttribute('data-paywall-break') === '1') {
                        break;
                    }
                    $out .= $dom->saveHTML($child) ?: '';
                    continue;
                }

                $out .= $dom->saveHTML($child) ?: '';
                if ($child instanceof DOMElement && strtolower($child->tagName) === 'p') {
                    $seenParagraphs++;
                    if ($seenParagraphs >= $maxParagraphs) {
                        break;
                    }
                }
            }

            return trim($out);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private function createSignedLeadCookie(int $subscriberId, string $token, bool $isSecure): Cookie
    {
        return $this->createSignedPayloadCookie(
            name: self::LEAD_COOKIE_NAME,
            payload: [
                'sc' => 'email',
                'sid' => $subscriberId,
                'tok_h' => hash_hmac('sha256', 'lead_tok:' . $token, $this->signingKey()),
            ],
            isSecure: $isSecure,
        );
    }

    private function createSignedUnlockCookie(string $name, string $scope, string $token, bool $isSecure): Cookie
    {
        return $this->createSignedPayloadCookie(
            name: $name,
            payload: [
                'sc' => $scope,
                'tok' => $token,
            ],
            isSecure: $isSecure,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createSignedPayloadCookie(string $name, array $payload, bool $isSecure): Cookie
    {
        $expires = time() + ($this->cookieDays * 86400);
        $payload['exp'] = $expires;
        $payloadJson = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';
        $encoded = rtrim(strtr(base64_encode($payloadJson), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $encoded, $this->signingKey());

        return new Cookie(
            name: $name,
            value: $encoded . '.' . $sig,
            expires: $expires,
            path: '/',
            secure: $isSecure,
            httpOnly: true,
            sameSite: 'Lax',
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function verifySignedUnlockCookie(?string $cookieValue, string $expectedScope): ?array
    {
        if ($cookieValue === null || trim($cookieValue) === '') {
            return null;
        }

        $parts = explode('.', trim($cookieValue), 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encoded, $sig] = $parts;
        $expectedSig = hash_hmac('sha256', $encoded, $this->signingKey());
        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }

        $padded = strtr($encoded, '-_', '+/') . str_repeat('=', (4 - (strlen($encoded) % 4)) % 4);
        $decoded = base64_decode($padded, true);
        if (!is_string($decoded)) {
            return null;
        }

        $data = json_decode($decoded, true);
        if (!is_array($data)) {
            return null;
        }

        if (($data['sc'] ?? '') !== $expectedScope) {
            return null;
        }

        $exp = (int) ($data['exp'] ?? 0);
        if ($exp <= time()) {
            return null;
        }

        return $data;
    }

    private function isActiveSubscriberCookie(int $subscriberId, string $tokenHmac): bool
    {
        $row = $this->db->table('newsletter_subscribers')
            ->select('id', 'status', 'token')
            ->where('id', $subscriberId)
            ->first();

        if ($row === null || ($row['status'] ?? '') === 'unsubscribed') {
            return false;
        }

        $storedToken = (string) ($row['token'] ?? '');
        if ($storedToken === '') {
            return false;
        }

        $expectedHmac = hash_hmac('sha256', 'lead_tok:' . $storedToken, $this->signingKey());

        return hash_equals($expectedHmac, $tokenHmac);
    }

    private function hasAuthenticatedUser(Request $request, ?App $app): bool
    {
        if ($app === null || !$app->has(Session::class) || !$app->has(Auth::class)) {
            return false;
        }

        /** @var Session $session */
        $session = $app->make(Session::class);
        if (!$session->started) {
            if ($request->cookie($session->cookieName) === null) {
                return false;
            }
            $session->start($request);
        }

        /** @var Auth $auth */
        $auth = $app->make(Auth::class);

        return $auth->user() !== null;
    }

    private function signingKey(): string
    {
        $vault = new SecretVault($this->config);
        if ($vault->hasValidMasterKey()) {
            return $vault->deriveKey('paywall_cookie');
        }

        $appKey = trim($this->config->string('security.app_key', ''));
        if ($appKey !== '') {
            return hash('sha256', $appKey . '|paywall_cookie', true);
        }

        if ($this->config->loadedFromFile && $this->config->environment === 'production') {
            throw new RuntimeException('Üretim ortamında güvenlik anahtarı olmadan paywall imzalama anahtarı üretilemez.');
        }

        return hash('sha256', $this->config->basePath . '|paywall_ephemeral', true);
    }

    /**
     * @return array<string, string>
     */
    private function loadSettings(): array
    {
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }

        $loaded = self::DEFAULT_SETTINGS;

        try {
            $rows = $this->db->table('settings')
                ->where('setting_key', 'LIKE', 'paywall_%')
                ->get();

            foreach ($rows as $row) {
                $k = (string) ($row['setting_key'] ?? '');
                if ($k !== '' && array_key_exists('setting_value', $row) && $row['setting_value'] !== null) {
                    $loaded[$k] = (string) $row['setting_value'];
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to defaults during early bootstrap.
        }

        $this->settingsCache = $loaded;

        return $this->settingsCache;
    }
}
