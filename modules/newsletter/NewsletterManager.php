<?php

declare(strict_types=1);

namespace Modules\Newsletter;

use Core\Config;
use Core\Content\ContentRenderer;
use Core\Database;
use Core\Event;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Security\SafetyFlags;
use Core\Security\SecretVault;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Built-in Newsletter & Hourly-Batched SMTP/SES/Resend Queue Engine (`modules/newsletter`) — v2.0 Faz 7.1:
 *  - Double Opt-In & 1-click Unsubscribe over `newsletter_subscribers`
 *  - Hourly-staggered campaign queueing & rate-capped batch processor over `mail_queue`
 *    so shared hosting hourly email limits are strictly respected
 *  - AES-256-GCM encrypted credentials for SMTP, Resend API, and Amazon SES v2
 */
final class NewsletterManager
{
    private const string ENCRYPTION_PREFIX = 'enc:v1:';

    private const array DEFAULT_SETTINGS = [
        'nl_enabled' => '1',
        'nl_driver' => 'smtp',
        'nl_from_name' => '',
        'nl_from_email' => '',
        'nl_batch_size' => '50',
        'nl_hourly_limit' => '100',
        'nl_double_optin' => '1',
        'nl_max_attempts' => '3',
        'nl_smtp_host' => '',
        'nl_smtp_port' => '587',
        'nl_smtp_encryption' => 'tls',
        'nl_smtp_user' => '',
        'nl_smtp_pass' => '',
        'nl_resend_key' => '',
        'nl_ses_region' => 'eu-central-1',
        'nl_ses_access_key' => '',
        'nl_ses_secret_key' => '',
        'nl_digest_enabled' => '0',
        'nl_digest_days' => '7',
        'nl_digest_subject' => 'Haftalık Yeni Yazılar Özeti',
        'nl_digest_last_sent_at' => '',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    private readonly MailTransport $transport;
    private readonly SecretVault $vault;

    public bool $isEnabled {
        get => $this->setting('nl_enabled', '1') === '1';
    }

    public MailDriver $driver {
        get => MailDriver::fromString($this->setting('nl_driver', MailDriver::SMTP->value));
    }

    public int $batchSize {
        get => max(1, min(500, (int) $this->setting('nl_batch_size', '50')));
    }

    public int $hourlyLimit {
        get => max(1, min(10000, (int) $this->setting('nl_hourly_limit', '100')));
    }

    public bool $isDoubleOptIn {
        get => $this->setting('nl_double_optin', '1') === '1';
    }

    public int $maxAttempts {
        get => max(1, min(10, (int) $this->setting('nl_max_attempts', '3')));
    }

    public bool $digestEnabled {
        get => $this->setting('nl_digest_enabled', '0') === '1';
    }

    public int $digestDays {
        get => max(1, min(30, (int) $this->setting('nl_digest_days', '7')));
    }

    public string $digestSubject {
        get {
            $sub = trim($this->setting('nl_digest_subject', ''));

            return $sub !== '' ? $sub : 'Haftalık Yeni Yazılar Özeti';
        }
    }

    public string $digestLastSentAt {
        get => trim($this->setting('nl_digest_last_sent_at', ''));
    }

    public string $fromName {
        get {
            $name = trim($this->setting('nl_from_name', ''));

            return $name !== '' ? $name : $this->config->appName;
        }
    }

    public string $fromEmail {
        get {
            $email = trim($this->setting('nl_from_email', ''));
            if ($email !== '') {
                return $email;
            }
            $host = strtolower((string) (parse_url($this->config->string('app.url', ''), PHP_URL_HOST) ?: 'localhost'));

            return 'bulten@' . $host;
        }
    }

    public string $siteUrl {
        get => rtrim($this->config->string('app.url', ''), '/');
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly ContentRenderer $renderer,
        private readonly ?Security $security = null,
        ?MailTransport $transport = null,
        ?SecretVault $vault = null,
    ) {
        $this->transport = $transport ?? new MailTransport(config: $config);
        $this->vault = $vault ?? new SecretVault($this->config);
    }

    // ========================================================================
    // 1. Public Subscription, Double Opt-In Confirmation & Unsubscribe
    // ========================================================================

    /**
     * Subscribes an email address with honeypot + rate-limit protection and optional double opt-in.
     *
     * @return array{ok: bool, status?: string, error?: string, error_code?: string, subscriber_id?: int, queued_confirmation?: bool}
     */
    public function subscribe(string $rawEmail, Request $request, ?string $honeypot = null): array
    {
        if (!$this->isEnabled) {
            return ['ok' => false, 'error' => 'E-bülten aboneliği şu anda kapalı.', 'error_code' => 'disabled'];
        }

        if ($honeypot !== null && trim($honeypot) !== '') {
            return ['ok' => false, 'error' => 'Spam koruması tetiklendi.', 'error_code' => 'spam'];
        }

        if ($this->security !== null) {
            $rl = $this->security->checkRateLimit('newsletter_subscribe', $request->ip);
            if (!$rl['allowed']) {
                return ['ok' => false, 'error' => 'Çok fazla deneme yapıldı. Lütfen bekleyin.', 'error_code' => 'rate_limit'];
            }
        }

        $email = strtolower(trim($rawEmail));
        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            if ($this->security !== null) {
                $this->security->hitRateLimit('newsletter_subscribe', $request->ip);
            }
            return ['ok' => false, 'error' => 'Geçerli bir e-posta adresi girin.', 'error_code' => 'invalid_email'];
        }

        $existing = $this->db->table('newsletter_subscribers')
            ->where('email', $email)
            ->first();

        if ($existing !== null && ($existing['status'] ?? '') === SubscriberStatus::ACTIVE->value) {
            return [
                'ok' => true,
                'status' => SubscriberStatus::ACTIVE->value,
                'subscriber_id' => (int) $existing['id'],
                'queued_confirmation' => false,
            ];
        }

        $targetStatus = $this->isDoubleOptIn ? SubscriberStatus::PENDING : SubscriberStatus::ACTIVE;
        $token = bin2hex(random_bytes(32));

        if ($existing !== null) {
            $subscriberId = (int) $existing['id'];
            $this->db->table('newsletter_subscribers')
                ->where('id', $subscriberId)
                ->update([
                    'status' => $targetStatus->value,
                    'token' => $token,
                ]);
        } else {
            $subscriberId = $this->db->insert('newsletter_subscribers', [
                'email' => $email,
                'status' => $targetStatus->value,
                'token' => $token,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }

        $queuedConfirm = false;
        if ($targetStatus === SubscriberStatus::PENDING) {
            $confirmUrl = $this->siteUrl . '/newsletter/confirm/' . $token;
            $body = $this->wrapEmailLayout(
                title: $this->fromName . ' — Abonelik Onayı',
                innerHtml: '<p>Merhaba,</p>'
                    . '<p><strong>' . Response::escape($this->fromName) . '</strong> e-bültenine kaydolmak için aşağıdaki bağlantıya tıklayın:</p>'
                    . '<p style="margin:24px 0"><a href="' . Response::escape($confirmUrl) . '" style="display:inline-block;padding:12px 24px;background:#2563eb;color:#ffffff;text-decoration:none;border-radius:8px;font-weight:700">Aboneliğimi Onayla</a></p>'
                    . '<p style="font-size:13px;color:#64748b">Bu isteği siz yapmadıysanız bu e-postayı güvenle yok sayabilirsiniz.</p>',
                unsubscribeUrl: $this->siteUrl . '/newsletter/unsubscribe/' . $token,
            );

            $this->enqueueSingle($email, $this->fromName . ' — E-Bülten Aboneliğinizi Onaylayın', $body);
            $queuedConfirm = true;
        }

        Event::dispatch('newsletter.subscribed', $subscriberId, $email, $targetStatus->value);

        return [
            'ok' => true,
            'status' => $targetStatus->value,
            'subscriber_id' => $subscriberId,
            'queued_confirmation' => $queuedConfirm,
        ];
    }

    /**
     * Confirms a pending double opt-in subscriber via cryptographic token.
     */
    public function confirm(string $token): bool
    {
        $clean = strtolower(trim($token));
        if (preg_match('/^[a-f0-9]{32,64}$/', $clean) !== 1) {
            return false;
        }

        $row = $this->db->table('newsletter_subscribers')
            ->where('token', $clean)
            ->first();

        if ($row === null) {
            return false;
        }

        if (($row['status'] ?? '') !== SubscriberStatus::ACTIVE->value) {
            $this->db->table('newsletter_subscribers')
                ->where('id', (int) $row['id'])
                ->update(['status' => SubscriberStatus::ACTIVE->value]);
            Event::dispatch('newsletter.confirmed', (int) $row['id'], (string) $row['email']);
        }

        return true;
    }

    /**
     * Unsubscribes a user by token and cancels any unsent pending queue entries for that address.
     */
    public function unsubscribe(string $token): bool
    {
        $clean = strtolower(trim($token));
        if (preg_match('/^[a-f0-9]{32,64}$/', $clean) !== 1) {
            return false;
        }

        $row = $this->db->table('newsletter_subscribers')
            ->where('token', $clean)
            ->first();

        if ($row === null) {
            return false;
        }

        $this->db->table('newsletter_subscribers')
            ->where('id', (int) $row['id'])
            ->update(['status' => SubscriberStatus::UNSUBSCRIBED->value]);

        // Cancel any still-pending outbound emails for this unsubscribed address
        $this->db->table('mail_queue')
            ->where('to_email', (string) $row['email'])
            ->where('status', 'pending')
            ->delete();

        Event::dispatch('newsletter.unsubscribed', (int) $row['id'], (string) $row['email']);

        return true;
    }

    // ========================================================================
    // 2. Campaign Enqueueing & Shared-Hosting Hourly Batch Queue Processor
    // ========================================================================

    /**
     * Enqueues a single transactional/confirmation email into `mail_queue`.
     */
    public function enqueueSingle(string $toEmail, string $subject, string $htmlBody, ?string $scheduledAt = null): int
    {
        return $this->db->insert('mail_queue', [
            'to_email' => strtolower(trim($toEmail)),
            'subject' => mb_substr(trim($subject), 0, 255),
            'body' => $htmlBody,
            'status' => 'pending',
            'attempts' => 0,
            'scheduled_at' => $scheduledAt ?? gmdate('Y-m-d H:i:s'),
            'sent_at' => null,
        ]);
    }

    /**
     * Enqueues a newsletter campaign for all active subscribers, staggering `scheduled_at`
     * into hourly waves according to `hourlyLimit` so shared hosting limits are never breached.
     *
     * @return array{queued: int, waves: int, hourly_limit: int}
     */
    public function enqueueCampaign(
        string $subject,
        string $rawBody,
        bool $isMarkdown = true,
        ?int $hourlyLimit = null,
        ?int $startTs = null,
    ): array {
        $cleanSubject = trim($subject);
        $cleanBody = trim($rawBody);
        if ($cleanSubject === '' || mb_strlen($cleanSubject) > 255) {
            throw new InvalidArgumentException('Kampanya konusu 1 ile 255 karakter arasında olmalıdır.');
        }
        if ($cleanBody === '') {
            throw new InvalidArgumentException('Kampanya içeriği boş olamaz.');
        }

        $subscribers = $this->db->table('newsletter_subscribers')
            ->select('email', 'token')
            ->where('status', SubscriberStatus::ACTIVE->value)
            ->orderBy('id', 'ASC')
            ->get();

        if ($subscribers === []) {
            throw new InvalidArgumentException('Gönderim yapılacak aktif abone bulunmuyor.');
        }

        $renderedInner = $isMarkdown
            ? $this->renderer->markdownToHtml($cleanBody)
            : $this->renderer->sanitizeHtml($cleanBody);

        $perHour = max(1, $hourlyLimit ?? $this->hourlyLimit);
        $baseTs = $startTs ?? time();

        $rowsToInsert = [];
        foreach ($subscribers as $idx => $sub) {
            $waveIndex = intdiv($idx, $perHour);
            $scheduledAt = gmdate('Y-m-d H:i:s', $baseTs + ($waveIndex * 3600));
            $unsubUrl = $this->siteUrl . '/newsletter/unsubscribe/' . (string) $sub['token'];
            $fullHtml = $this->wrapEmailLayout($cleanSubject, $renderedInner, $unsubUrl);

            $rowsToInsert[] = [
                'to_email' => (string) $sub['email'],
                'subject' => $cleanSubject,
                'body' => $fullHtml,
                'status' => 'pending',
                'attempts' => 0,
                'scheduled_at' => $scheduledAt,
                'sent_at' => null,
            ];
        }

        // Insert in chunks of 100 (7 columns × 100 = 700 <= SQLite 999 variable limit)
        $this->db->transaction(function () use ($rowsToInsert): void {
            foreach (array_chunk($rowsToInsert, 100) as $chunk) {
                $this->db->table('mail_queue')->insertBatch($chunk);
            }
        });

        $totalQueued = count($rowsToInsert);
        $waves = (int) ceil($totalQueued / $perHour);

        Event::dispatch('newsletter.campaign_queued', $cleanSubject, $totalQueued, $waves);

        return [
            'queued' => $totalQueued,
            'waves' => $waves,
            'hourly_limit' => $perHour,
        ];
    }

    /**
     * Collects recent unlocked published posts from the last `$days` days into a Markdown newsletter digest.
     *
     * @return array{count: int, subject: string, body: string, posts: list<array<string, mixed>>}
     */
    public function buildWeeklyDigest(?int $days = null, ?int $nowTs = null): array
    {
        $windowDays = max(1, min(30, $days ?? $this->digestDays));
        $now = $nowTs ?? time();
        $cutoff = gmdate('Y-m-d H:i:s', $now - ($windowDays * 86400));
        $nowStr = gmdate('Y-m-d H:i:s', $now);

        $rows = $this->db->table('posts')
            ->select('id', 'title', 'slug', 'lang', 'excerpt', 'tldr_summary', 'published_at')
            ->where('type', 'post')
            ->where('status', 'published')
            ->where('is_locked', 0)
            ->where('published_at', '>=', $cutoff)
            ->where('published_at', '<=', $nowStr)
            ->orderBy('published_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(10)
            ->get();

        $subject = sprintf('%s (%s)', $this->digestSubject, gmdate('d.m.Y', $now));
        if ($rows === []) {
            return ['count' => 0, 'subject' => $subject, 'body' => '', 'posts' => []];
        }

        $baseUrl = $this->siteUrl;
        $lines = [
            sprintf('## Son %d Günün Öne Çıkan Yazıları', $windowDays),
            '',
        ];

        foreach ($rows as $row) {
            $title = trim((string) ($row['title'] ?? ''));
            $lang = trim((string) ($row['lang'] ?? 'tr')) ?: 'tr';
            $slug = trim((string) ($row['slug'] ?? ''));
            $url = ($baseUrl !== '' ? $baseUrl : '') . '/' . $lang . '/' . $slug;
            $summary = trim((string) ($row['tldr_summary'] ?? ''));
            if ($summary === '') {
                $summary = trim((string) ($row['excerpt'] ?? ''));
            }
            $lines[] = sprintf('### [%s](%s)', $title, $url);
            if ($summary !== '') {
                $lines[] = $summary;
            }
            $lines[] = '';
        }

        return [
            'count' => count($rows),
            'subject' => $subject,
            'body' => trim(implode("\n", $lines)),
            'posts' => $rows,
        ];
    }

    /**
     * Enqueues the automated periodic digest campaign if enabled and due (or when `$force = true`).
     *
     * @return array{ok: bool, skipped: ?string, queued: int, waves?: int, posts_count: int, subject?: string, last_sent_at?: string}
     */
    public function enqueueWeeklyDigest(?int $nowTs = null, bool $force = false): array
    {
        $now = $nowTs ?? time();

        if (!$force && !$this->digestEnabled) {
            return ['ok' => true, 'skipped' => 'disabled', 'queued' => 0, 'posts_count' => 0];
        }

        if (!$force && $this->digestLastSentAt !== '') {
            $lastTs = strtotime($this->digestLastSentAt . ' UTC');
            $minGap = max(3600, ($this->digestDays * 86400) - 3600);
            if ($lastTs !== false && ($now - $lastTs) < $minGap) {
                return [
                    'ok' => true,
                    'skipped' => 'not_due',
                    'queued' => 0,
                    'posts_count' => 0,
                    'last_sent_at' => $this->digestLastSentAt,
                ];
            }
        }

        $digest = $this->buildWeeklyDigest($this->digestDays, $now);
        if ($digest['count'] === 0) {
            return ['ok' => true, 'skipped' => 'no_posts', 'queued' => 0, 'posts_count' => 0];
        }

        $activeSubs = $this->db->table('newsletter_subscribers')
            ->where('status', SubscriberStatus::ACTIVE->value)
            ->count();
        if ($activeSubs === 0) {
            return ['ok' => true, 'skipped' => 'no_subscribers', 'queued' => 0, 'posts_count' => $digest['count']];
        }

        $res = $this->enqueueCampaign($digest['subject'], $digest['body'], true, null, $now);
        if ($res['queued'] > 0) {
            $sentAt = gmdate('Y-m-d H:i:s', $now);
            $this->db->table('settings')->upsert(
                [
                    'setting_key' => 'nl_digest_last_sent_at',
                    'setting_value' => $sentAt,
                    'autoload' => 0,
                ],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
            $this->settingsCache = null;
        }

        return [
            'ok' => true,
            'skipped' => null,
            'queued' => $res['queued'],
            'waves' => $res['waves'],
            'posts_count' => $digest['count'],
            'subject' => $digest['subject'],
        ];
    }

    /**
     * Processes one rate-capped batch of due `mail_queue` items (safe for Cron & Pseudo-Cron).
     *
     * @return array{
     *     processed: int,
     *     sent: int,
     *     failed: int,
     *     retried: int,
     *     throttled: bool,
     *     sent_last_hour: int,
     *     remaining_hourly: int,
     *     errors: list<string>
     * }
     */
    public function processQueueBatch(?int $limit = null, ?int $nowTs = null): array
    {
        if (!$this->transport->hasCustomSender() && !SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            $blockedMsg = SafetyFlags::fromConfig($this->config)
                ->exceptionFor(SafetyFlags::ALLOW_OUTBOUND_DISPATCHES, 'Otomatik e-bülten gönderimi duraklatıldı.')
                ->getMessage();

            return [
                'processed' => 0,
                'sent' => 0,
                'failed' => 0,
                'retried' => 0,
                'throttled' => false,
                'blocked' => true,
                'sent_last_hour' => 0,
                'remaining_hourly' => $this->hourlyLimit,
                'errors' => [$blockedMsg],
            ];
        }

        $ts = $nowTs ?? time();
        $nowSql = gmdate('Y-m-d H:i:s', $ts);
        $oneHourAgoSql = gmdate('Y-m-d H:i:s', $ts - 3600);

        $sentLastHour = $this->db->table('mail_queue')
            ->where('status', 'sent')
            ->where('sent_at', '>=', $oneHourAgoSql)
            ->count();

        $hourlyCap = $this->hourlyLimit;
        $remainingHourly = max(0, $hourlyCap - $sentLastHour);

        if ($remainingHourly === 0) {
            return [
                'processed' => 0,
                'sent' => 0,
                'failed' => 0,
                'retried' => 0,
                'throttled' => true,
                'sent_last_hour' => $sentLastHour,
                'remaining_hourly' => 0,
                'errors' => [],
            ];
        }

        $effectiveBatch = min(max(1, $limit ?? $this->batchSize), $remainingHourly);

        $dueRows = $this->db->table('mail_queue')
            ->where('status', 'pending')
            ->where('scheduled_at', '<=', $nowSql)
            ->orderBy('scheduled_at', 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($effectiveBatch)
            ->get();

        $driver = $this->driver;
        $driverConfig = $this->driverRuntimeConfig();
        $maxAttempts = $this->maxAttempts;

        $sent = 0;
        $failed = 0;
        $retried = 0;
        $errors = [];

        foreach ($dueRows as $row) {
            $id = (int) $row['id'];
            $attempts = (int) ($row['attempts'] ?? 0) + 1;
            $toEmail = (string) $row['to_email'];
            $subject = (string) $row['subject'];
            $body = (string) $row['body'];

            $unsubUrl = $this->extractUnsubscribeUrl($body);

            try {
                $this->transport->send($driver, [
                    'to' => $toEmail,
                    'subject' => $subject,
                    'html' => $body,
                    'from_email' => $this->fromEmail,
                    'from_name' => $this->fromName,
                    'unsubscribe_url' => $unsubUrl,
                ], $driverConfig);

                $this->db->table('mail_queue')
                    ->where('id', $id)
                    ->update([
                        'status' => 'sent',
                        'attempts' => $attempts,
                        'sent_at' => $nowSql,
                    ]);
                $sent++;
            } catch (Throwable $e) {
                $errors[] = sprintf('#%d (%s): %s', $id, $toEmail, $e->getMessage());

                if ($attempts >= $maxAttempts) {
                    $this->db->table('mail_queue')
                        ->where('id', $id)
                        ->update([
                            'status' => 'failed',
                            'attempts' => $attempts,
                        ]);
                    $failed++;
                } else {
                    // Exponential-style retry delay (5m, 10m, 15m...)
                    $retryAt = gmdate('Y-m-d H:i:s', $ts + ($attempts * 300));
                    $this->db->table('mail_queue')
                        ->where('id', $id)
                        ->update([
                            'status' => 'pending',
                            'attempts' => $attempts,
                            'scheduled_at' => $retryAt,
                        ]);
                    $retried++;
                }
            }
        }

        $report = [
            'processed' => count($dueRows),
            'sent' => $sent,
            'failed' => $failed,
            'retried' => $retried,
            'throttled' => false,
            'sent_last_hour' => $sentLastHour + $sent,
            'remaining_hourly' => max(0, $remainingHourly - $sent),
            'errors' => $errors,
        ];

        Event::dispatch('newsletter.batch_processed', $report);

        return $report;
    }

    /**
     * Sends an immediate test email via the active driver (bypasses queue to verify credentials live).
     */
    public function sendTestEmail(string $toEmail): void
    {
        $cleanEmail = strtolower(trim($toEmail));
        if ($cleanEmail === '' || filter_var($cleanEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Test gönderimi için geçerli bir alıcı e-posta adresi girin.');
        }

        $html = $this->wrapEmailLayout(
            title: $this->fromName . ' — Test E-Postası',
            innerHtml: '<p>Tebrikler! <strong>' . Response::escape($this->fromName) . '</strong> e-bülten gönderim sürücüsü (<code>'
                . Response::escape($this->driver->shortLabel()) . '</code>) sorunsuz çalışıyor.</p>'
                . '<p style="font-size:13px;color:#64748b">Gönderim zamanı (UTC): ' . gmdate('Y-m-d H:i:s') . '</p>',
            unsubscribeUrl: '',
        );

        $this->transport->send($this->driver, [
            'to' => $cleanEmail,
            'subject' => $this->fromName . ' — E-Bülten Test Gönderimi',
            'html' => $html,
            'from_email' => $this->fromEmail,
            'from_name' => $this->fromName,
        ], $this->driverRuntimeConfig());
    }

    // ========================================================================
    // 3. Admin Subscriber & Queue Management
    // ========================================================================

    /**
     * @return array{items: list<array<string, mixed>>, total: int, per_page: int, current_page: int, last_page: int}
     */
    public function listSubscribers(?string $status = null, ?string $search = null, int $page = 1, int $perPage = 25): array
    {
        $qb = $this->db->table('newsletter_subscribers');
        $validStatus = $status !== null ? SubscriberStatus::tryFromString($status) : null;
        if ($validStatus !== null) {
            $qb->where('status', $validStatus->value);
        }
        $cleanSearch = trim((string) $search);
        if ($cleanSearch !== '') {
            $qb->where('email', 'LIKE', '%' . $cleanSearch . '%');
        }

        return $qb->orderBy('id', 'DESC')->paginate(max(1, $page), max(1, min(100, $perPage)));
    }

    public function addSubscriberAdmin(string $rawEmail, SubscriberStatus $status = SubscriberStatus::ACTIVE): int
    {
        $email = strtolower(trim($rawEmail));
        if ($email === '' || mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Geçerli bir e-posta adresi girin.');
        }

        $existing = $this->db->table('newsletter_subscribers')->where('email', $email)->first();
        if ($existing !== null) {
            $id = (int) $existing['id'];
            $this->db->table('newsletter_subscribers')->where('id', $id)->update(['status' => $status->value]);
            return $id;
        }

        return $this->db->insert('newsletter_subscribers', [
            'email' => $email,
            'status' => $status->value,
            'token' => bin2hex(random_bytes(32)),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function updateSubscriberStatus(int $id, SubscriberStatus $status): bool
    {
        return $this->db->table('newsletter_subscribers')
            ->where('id', $id)
            ->update(['status' => $status->value]) > 0;
    }

    public function deleteSubscriber(int $id): bool
    {
        return $this->db->table('newsletter_subscribers')
            ->where('id', $id)
            ->delete() > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listQueue(?string $status = null, int $limit = 50): array
    {
        $qb = $this->db->table('mail_queue')
            ->select('id', 'to_email', 'subject', 'status', 'attempts', 'scheduled_at', 'sent_at');

        if ($status !== null && in_array($status, ['pending', 'sent', 'failed'], true)) {
            $qb->where('status', $status);
        }

        return $qb->orderBy('id', 'DESC')->limit(max(1, min(200, $limit)))->get();
    }

    public function retryFailed(): int
    {
        return $this->db->table('mail_queue')
            ->where('status', 'failed')
            ->update([
                'status' => 'pending',
                'attempts' => 0,
                'scheduled_at' => gmdate('Y-m-d H:i:s'),
            ]);
    }

    public function purgeSent(): int
    {
        return $this->db->table('mail_queue')
            ->where('status', 'sent')
            ->delete();
    }

    /**
     * @return array{
     *     subscribers_active: int,
     *     subscribers_pending: int,
     *     subscribers_unsubscribed: int,
     *     queue_pending: int,
     *     queue_sent: int,
     *     queue_failed: int,
     *     sent_last_hour: int,
     *     hourly_limit: int,
     *     batch_size: int
     * }
     */
    public function stats(): array
    {
        $oneHourAgo = gmdate('Y-m-d H:i:s', time() - 3600);

        return [
            'subscribers_active' => $this->db->table('newsletter_subscribers')->where('status', 'active')->count(),
            'subscribers_pending' => $this->db->table('newsletter_subscribers')->where('status', 'pending')->count(),
            'subscribers_unsubscribed' => $this->db->table('newsletter_subscribers')->where('status', 'unsubscribed')->count(),
            'queue_pending' => $this->db->table('mail_queue')->where('status', 'pending')->count(),
            'queue_sent' => $this->db->table('mail_queue')->where('status', 'sent')->count(),
            'queue_failed' => $this->db->table('mail_queue')->where('status', 'failed')->count(),
            'sent_last_hour' => $this->db->table('mail_queue')->where('status', 'sent')->where('sent_at', '>=', $oneHourAgo)->count(),
            'hourly_limit' => $this->hourlyLimit,
            'batch_size' => $this->batchSize,
        ];
    }

    // ========================================================================
    // 4. Settings & Encrypted Secret Storage (`settings` table)
    // ========================================================================

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    /**
     * Safe configuration summary (never leaks raw SMTP password / Resend / SES secrets).
     *
     * @return array<string, mixed>
     */
    public function settingsSummary(): array
    {
        return [
            'nl_enabled' => $this->isEnabled,
            'nl_driver' => $this->driver->value,
            'nl_from_name' => $this->fromName,
            'nl_from_email' => $this->fromEmail,
            'nl_batch_size' => $this->batchSize,
            'nl_hourly_limit' => $this->hourlyLimit,
            'nl_double_optin' => $this->isDoubleOptIn,
            'nl_max_attempts' => $this->maxAttempts,
            'nl_smtp_host' => $this->setting('nl_smtp_host'),
            'nl_smtp_port' => max(1, min(65535, (int) $this->setting('nl_smtp_port', '587'))),
            'nl_smtp_encryption' => $this->setting('nl_smtp_encryption', 'tls'),
            'nl_smtp_user' => $this->setting('nl_smtp_user'),
            'has_smtp_pass' => $this->decryptSecret($this->setting('nl_smtp_pass')) !== '',
            'has_resend_key' => $this->decryptSecret($this->setting('nl_resend_key')) !== '',
            'nl_ses_region' => $this->setting('nl_ses_region', 'eu-central-1'),
            'nl_ses_access_key' => $this->setting('nl_ses_access_key'),
            'has_ses_secret_key' => $this->decryptSecret($this->setting('nl_ses_secret_key')) !== '',
            'nl_digest_enabled' => $this->digestEnabled,
            'nl_digest_days' => $this->digestDays,
            'nl_digest_subject' => $this->digestSubject,
            'nl_digest_last_sent_at' => $this->digestLastSentAt,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $driver = MailDriver::tryFromString((string) ($input['nl_driver'] ?? MailDriver::SMTP->value));
        if ($driver === null) {
            throw new InvalidArgumentException('Geçersiz e-posta gönderim sürücüsü seçildi.');
        }

        $fromEmail = strtolower(trim((string) ($input['nl_from_email'] ?? '')));
        if ($fromEmail !== '' && filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Gönderen e-posta adresi geçersiz.');
        }

        $enc = strtolower(trim((string) ($input['nl_smtp_encryption'] ?? 'tls')));
        if (!in_array($enc, ['tls', 'ssl', 'none'], true)) {
            $enc = 'tls';
        }

        $pairs = [
            'nl_enabled' => !empty($input['nl_enabled']) && (string) $input['nl_enabled'] !== '0' ? '1' : '0',
            'nl_driver' => $driver->value,
            'nl_from_name' => mb_substr(trim((string) ($input['nl_from_name'] ?? '')), 0, 100),
            'nl_from_email' => mb_substr($fromEmail, 0, 190),
            'nl_batch_size' => (string) max(1, min(500, (int) ($input['nl_batch_size'] ?? 50))),
            'nl_hourly_limit' => (string) max(1, min(10000, (int) ($input['nl_hourly_limit'] ?? 100))),
            'nl_double_optin' => !empty($input['nl_double_optin']) && (string) $input['nl_double_optin'] !== '0' ? '1' : '0',
            'nl_max_attempts' => (string) max(1, min(10, (int) ($input['nl_max_attempts'] ?? 3))),
            'nl_smtp_host' => mb_substr(trim((string) ($input['nl_smtp_host'] ?? '')), 0, 190),
            'nl_smtp_port' => (string) max(1, min(65535, (int) ($input['nl_smtp_port'] ?? 587))),
            'nl_smtp_encryption' => $enc,
            'nl_smtp_user' => mb_substr(trim((string) ($input['nl_smtp_user'] ?? '')), 0, 190),
            'nl_ses_region' => preg_replace('/[^a-z0-9\-]/', '', strtolower(trim((string) ($input['nl_ses_region'] ?? 'eu-central-1')))) ?: 'eu-central-1',
            'nl_ses_access_key' => mb_substr(trim((string) ($input['nl_ses_access_key'] ?? '')), 0, 128),
            'nl_digest_enabled' => !empty($input['nl_digest_enabled']) && (string) $input['nl_digest_enabled'] !== '0' ? '1' : '0',
            'nl_digest_days' => (string) max(1, min(30, (int) ($input['nl_digest_days'] ?? 7))),
            'nl_digest_subject' => mb_substr(trim((string) ($input['nl_digest_subject'] ?? 'Haftalık Yeni Yazılar Özeti')) ?: 'Haftalık Yeni Yazılar Özeti', 0, 180),
        ];

        foreach (['nl_smtp_pass', 'nl_resend_key', 'nl_ses_secret_key'] as $secretKey) {
            if (!empty($input['clear_' . $secretKey])) {
                $pairs[$secretKey] = '';
            } elseif (array_key_exists($secretKey, $input) && trim((string) $input[$secretKey]) !== '') {
                $pairs[$secretKey] = $this->encryptSecret(trim((string) $input[$secretKey]));
            }
        }

        foreach ($pairs as $key => $value) {
            $this->db->table('settings')->upsert(
                [
                    'setting_key' => $key,
                    'setting_value' => $value,
                    'autoload' => 0,
                ],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }

        $this->settingsCache = null;
        Event::dispatch('newsletter_settings.after_save', ['driver' => $driver->value]);
    }

    /**
     * Renders a zero-JS public newsletter subscription box (embeddable in themes/sidebars).
     */
    public function renderSubscribeForm(string $lang = 'tr', string $returnPath = '/'): string
    {
        if (!$this->isEnabled) {
            return '';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $title = $lang === 'en' ? 'Subscribe to Newsletter' : 'E-Bültene Abone Olun';
        $placeholder = $lang === 'en' ? 'you@example.com' : 'ornek@eposta.com';
        $emailLabel = $lang === 'en' ? 'Email address' : 'E-posta';
        $cta = $lang === 'en' ? 'Subscribe' : 'Abone Ol';

        return sprintf(
            '<form method="post" action="/newsletter/subscribe" class="hb-newsletter-form" aria-label="%s">'
            . '<input type="hidden" name="return_url" value="%s">'
            . '<div style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden" aria-hidden="true">'
            . '<input type="text" name="website_url" tabindex="-1" autocomplete="off">'
            . '</div>'
            . '<input type="email" name="email" placeholder="%s" required autocomplete="email" aria-label="%s">'
            . '<button type="submit" class="hb-btn">%s</button>'
            . '</form>',
            $e($title),
            $e($returnPath),
            $e($placeholder),
            $e($emailLabel),
            $e($cta),
        );
    }

    // ========================================================================
    // Internal Email Shell, Crypto & Config Helpers
    // ========================================================================

    private function wrapEmailLayout(string $title, string $innerHtml, string $unsubscribeUrl): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $unsubHtml = $unsubscribeUrl !== ''
            ? '<p style="margin:12px 0 0;font-size:12px;color:#64748b">Bu bülteni almak istemiyorsanız <a href="' . $e($unsubscribeUrl) . '" style="color:#2563eb">tek tıkla abonelikten çıkabilirsiniz</a>.</p>'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>{$e($title)}</title></head>
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#0f172a;line-height:1.65">
<div style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden">
<div style="padding:20px 28px;border-bottom:1px solid #e2e8f0;background:#0f172a;color:#f8fafc">
<strong style="font-size:18px">{$e($this->fromName)}</strong>
</div>
<div style="padding:28px">
{$innerHtml}
</div>
<div style="padding:16px 28px;border-top:1px solid #e2e8f0;background:#f8fafc;font-size:12px;color:#64748b">
&copy; {$e(gmdate('Y'))} {$e($this->fromName)}
{$unsubHtml}
</div>
</div>
</body>
</html>
HTML;
    }

    /**
     * @return array<string, mixed>
     */
    private function driverRuntimeConfig(): array
    {
        return [
            'site_url' => $this->siteUrl,
            'smtp_host' => $this->setting('nl_smtp_host'),
            'smtp_port' => max(1, min(65535, (int) $this->setting('nl_smtp_port', '587'))),
            'smtp_encryption' => $this->setting('nl_smtp_encryption', 'tls'),
            'smtp_user' => $this->setting('nl_smtp_user'),
            'smtp_pass' => $this->decryptSecret($this->setting('nl_smtp_pass')),
            'resend_key' => $this->decryptSecret($this->setting('nl_resend_key')),
            'ses_region' => $this->setting('nl_ses_region', 'eu-central-1'),
            'ses_access_key' => $this->setting('nl_ses_access_key'),
            'ses_secret_key' => $this->decryptSecret($this->setting('nl_ses_secret_key')),
        ];
    }

    private function extractUnsubscribeUrl(string $html): string
    {
        if (preg_match('#href="([^"]+/newsletter/unsubscribe/[a-f0-9]{32,64})"#i', $html, $m) === 1) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return '';
    }

    private function encryptSecret(string $plaintext): string
    {
        return $this->vault->encrypt($plaintext, 'newsletter_secret');
    }

    private function decryptSecret(string $stored): string
    {
        return $this->vault->decrypt(trim($stored), 'newsletter_secret', function (string $legacy): string {
            if (!str_starts_with($legacy, self::ENCRYPTION_PREFIX) || !function_exists('openssl_decrypt')) {
                return $legacy;
            }
            $appKey = trim($this->config->string('security.app_key', ''));
            if ($appKey === '') {
                return '';
            }
            $raw = base64_decode(substr($legacy, strlen(self::ENCRYPTION_PREFIX)), true);
            if (!is_string($raw) || strlen($raw) <= 28) {
                return '';
            }
            $key = hash('sha256', $appKey, true);
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return is_string($plain) ? $plain : '';
        });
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
                ->where('setting_key', 'LIKE', 'nl_%')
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
