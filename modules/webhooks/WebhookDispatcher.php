<?php

declare(strict_types=1);

namespace Modules\Webhooks;

use Core\App;
use Core\Config;
use Core\Database;
use Core\Enums\PostStatus;
use Core\Event;
use Core\Jobs\JobQueue;
use Core\Media\OgImageGenerator;
use Core\Request;
use Core\Response;
use Core\Security\SafeHttpClient;
use Core\Security\SafeHttpException;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use Core\Security\SecretVault;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Webhook & Social Media Autopilot Engine (`v3.0 Faz 10.1`).
 *
 * Dispatches asynchronous JSON notifications after response flush (`App::onTerminate()`)
 * to Discord, Slack, Telegram, and custom n8n / Make / Zapier endpoints with optional
 * HMAC-SHA256 payload signatures and AES-256-GCM encrypted credentials.
 */
final class WebhookDispatcher
{
    public const array ALLOWED_EVENTS = [
        'post.published',
        'post.updated',
        'post.deleted',
        'comment.created',
        'contact.submitted',
    ];

    private const string SETTING_ENDPOINTS = 'webhooks_endpoints';

    private const string SETTING_LOGS = 'webhooks_recent_logs';

    private const string ENCRYPTION_PREFIX = 'enc:gcm:';

    private const int MAX_LOGS = 25;

    /** @var list<array{event: string, post: array<string, mixed>}> */
    private array $pendingQueue = [];

    /** @var array<string, true> */
    private array $queuedKeys = [];

    /** @var (callable(string, array<int, string>, string): array{status: int, body: string})|null */
    private mixed $httpTransport;

    private readonly SafeHttpClient $safeHttp;
    private readonly SecretVault $vault;

    /**
     * @param (callable(string, array<int, string>, string): array{status: int, body: string})|null $httpTransport
     */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?callable $httpTransport = null,
        ?SafeHttpClient $safeHttp = null,
        ?SecretVault $vault = null,
    ) {
        $this->httpTransport = $httpTransport;
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
        $this->vault = $vault ?? new SecretVault($this->config);
    }

    /**
     * Registers event listeners for `post.published`, `post.after_save`, `post.after_delete`,
     * and flushes queued webhook deliveries asynchronously inside `App::onTerminate()`.
     */
    public function registerHooks(App $app): void
    {
        Event::listen('post.published', function (array $post): void {
            $this->enqueue('post.published', $post);
        }, priority: 20);

        Event::listen('post.after_save', function (array $post, string $action = 'save'): void {
            if ($action !== 'update') {
                return;
            }
            if (($post['status'] ?? '') !== PostStatus::PUBLISHED->value) {
                return;
            }
            $id = (int) ($post['id'] ?? 0);
            // If `post.published` was already queued in this same request (status transition), avoid double notify
            if (isset($this->queuedKeys['post.published:' . $id])) {
                return;
            }
            $this->enqueue('post.updated', $post);
        }, priority: 20);

        Event::listen('post.after_delete', function (array $post): void {
            $this->enqueue('post.deleted', $post);
        }, priority: 20);

        Event::listen('comment.created', function (array $comment): void {
            $this->enqueue('comment.created', $comment);
        }, priority: 20);

        Event::listen('contact.submitted', function (array $contact): void {
            $this->enqueue('contact.submitted', $contact);
        }, priority: 20);

        $app->onTerminate(function (Request $request, Response $response): void {
            $this->flushQueue();
        });
    }

    /**
     * Queues a post lifecycle event for post-response delivery.
     *
     * @param array<string, mixed> $post
     */
    public function enqueue(string $event, array $post): void
    {
        if (!in_array($event, self::ALLOWED_EVENTS, true)) {
            return;
        }

        $id = (int) ($post['id'] ?? 0);
        $dedupKey = $event . ':' . ($id > 0 ? (string) $id : md5(json_encode($post) ?: ''));
        if (isset($this->queuedKeys[$dedupKey])) {
            return;
        }

        $this->queuedKeys[$dedupKey] = true;
        $this->pendingQueue[] = ['event' => $event, 'post' => $post];
    }

    /**
     * Enqueues durable background webhook delivery jobs (with retry/dead-letter support).
     *
     * @param array<string, mixed> $payload
     * @return list<int>
     */
    public function enqueueDurable(JobQueue $jobs, string $event, array $payload): array
    {
        if (!in_array($event, self::ALLOWED_EVENTS, true)) {
            return [];
        }

        $endpoints = $this->loadRawEndpoints();
        $jobIds = [];

        foreach ($endpoints as $ep) {
            if (empty($ep['active'])) {
                continue;
            }
            $events = is_array($ep['events'] ?? null) ? $ep['events'] : [];
            if (!in_array($event, $events, true)) {
                continue;
            }

            $epId = (string) ($ep['id'] ?? '');
            if ($epId === '') {
                continue;
            }

            $jobIds[] = $jobs->enqueue(WebhookDeliveryJob::TYPE, [
                'event' => $event,
                'endpoint_id' => $epId,
                'data' => $payload,
            ]);
        }

        return $jobIds;
    }

    /**
     * Executes a single queued webhook delivery (called by WebhookDeliveryJob).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function deliverQueued(string $event, array $payload, string $endpointId): array
    {
        $ep = $this->findRawEndpoint($endpointId);
        if ($ep === null) {
            return ['ok' => false, 'error' => 'Webhook uç noktası bulunamadı.', 'endpoint_id' => $endpointId];
        }

        if ($this->httpTransport === null && !SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            return [
                'ok' => false,
                'error' => SafetyFlags::fromConfig($this->config)->exceptionFor(
                    SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                    'Dış ağ bildirimleri güvenlik politikası ile duraklatıldı.',
                )->getMessage(),
                'endpoint_id' => $endpointId,
            ];
        }

        $res = $this->deliverToEndpoint($ep, $event, $payload, $this->resolvedSiteUrl(), isTest: false);
        $this->appendLog($res);

        return $res;
    }

    /**
     * Delivers all queued webhook events synchronously (typically inside `App::onTerminate()`).
     *
     * @return list<array<string, mixed>>
     */
    public function flushQueue(): array
    {
        if ($this->pendingQueue === []) {
            return [];
        }

        $batch = $this->pendingQueue;
        $this->pendingQueue = [];
        $this->queuedKeys = [];

        if ($this->httpTransport === null && !SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            return [];
        }

        $reports = [];
        foreach ($batch as $item) {
            foreach ($this->dispatchNow($item['event'], $item['post']) as $res) {
                $reports[] = $res;
            }
        }

        return $reports;
    }

    /**
     * Lists configured webhook endpoints with masked secrets (safe for Admin UI / JSON).
     *
     * @return list<array<string, mixed>>
     */
    public function listEndpoints(): array
    {
        $raw = $this->loadRawEndpoints();
        $out = [];

        foreach ($raw as $ep) {
            $provider = WebhookProvider::tryFrom((string) ($ep['provider'] ?? 'custom')) ?? WebhookProvider::CUSTOM;
            $url = $this->decryptSecret((string) ($ep['url'] ?? ''));
            $out[] = [
                'id' => (string) ($ep['id'] ?? ''),
                'name' => (string) ($ep['name'] ?? ''),
                'provider' => $provider->value,
                'provider_label' => $provider->label(),
                'masked_target' => $provider === WebhookProvider::TELEGRAM
                    ? 'Chat: ' . (string) ($ep['chat_id'] ?? '')
                    : self::maskUrl($url),
                'chat_id' => (string) ($ep['chat_id'] ?? ''),
                'has_secret' => trim((string) ($ep['secret'] ?? '')) !== '',
                'events' => is_array($ep['events'] ?? null) ? array_values($ep['events']) : ['post.published'],
                'active' => !empty($ep['active']),
                'created_at' => (string) ($ep['created_at'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Creates a new webhook / social autopilot endpoint.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createEndpoint(array $input): array
    {
        $name = mb_substr(trim((string) ($input['name'] ?? '')), 0, 100);
        if ($name === '') {
            throw new InvalidArgumentException('Webhook adı zorunludur.');
        }

        $provider = WebhookProvider::fromString((string) ($input['provider'] ?? 'custom'));

        /** @var list<string> $rawEvents */
        $rawEvents = is_array($input['events'] ?? null) ? $input['events'] : ['post.published'];
        $events = array_values(array_intersect(
            self::ALLOWED_EVENTS,
            array_map(static fn(mixed $v): string => trim((string) $v), $rawEvents),
        ));
        if ($events === []) {
            $events = ['post.published'];
        }

        $url = '';
        $botToken = '';
        $chatId = '';
        $secret = trim((string) ($input['secret'] ?? ''));

        if ($provider === WebhookProvider::TELEGRAM) {
            $botToken = trim((string) ($input['bot_token'] ?? ''));
            $chatId = trim((string) ($input['chat_id'] ?? ''));
            if ($botToken === '' || !preg_match('/^[0-9]{5,}:[A-Za-z0-9_\-]{20,}$/', $botToken)) {
                throw new InvalidArgumentException('Geçerli bir Telegram Bot Token girin (örn. 123456:ABC-DEF...).');
            }
            if ($chatId === '' || preg_match('/^(@[A-Za-z0-9_]{4,}|-?[0-9]{5,})$/', $chatId) !== 1) {
                throw new InvalidArgumentException('Geçerli bir Telegram Chat ID veya @kanal_adi girin.');
            }
        } else {
            $url = trim((string) ($input['url'] ?? ''));
            if (
                $url === ''
                || filter_var($url, FILTER_VALIDATE_URL) === false
                || (!str_starts_with($url, 'https://') && !str_starts_with($url, 'http://'))
            ) {
                throw new InvalidArgumentException('Geçerli bir Webhook URL (https://...) girin.');
            }
        }

        $id = bin2hex(random_bytes(8));
        $record = [
            'id' => $id,
            'name' => $name,
            'provider' => $provider->value,
            'url' => $url !== '' ? $this->encryptSecret($url) : '',
            'bot_token' => $botToken !== '' ? $this->encryptSecret($botToken) : '',
            'chat_id' => $chatId,
            'secret' => $secret !== '' ? $this->encryptSecret($secret) : '',
            'events' => $events,
            'active' => true,
            'created_at' => gmdate('c'),
        ];

        $all = $this->loadRawEndpoints();
        $all[] = $record;
        $this->saveRawEndpoints($all);

        return [
            'id' => $id,
            'name' => $name,
            'provider' => $provider->value,
            'events' => $events,
            'active' => true,
        ];
    }

    public function toggleEndpoint(string $id): ?bool
    {
        $all = $this->loadRawEndpoints();
        $newState = null;

        foreach ($all as &$ep) {
            if ((string) ($ep['id'] ?? '') === $id) {
                $newState = empty($ep['active']);
                $ep['active'] = $newState;
                break;
            }
        }
        unset($ep);

        if ($newState === null) {
            return null;
        }

        $this->saveRawEndpoints($all);

        return $newState;
    }

    public function deleteEndpoint(string $id): bool
    {
        $all = $this->loadRawEndpoints();
        $filtered = array_values(array_filter(
            $all,
            static fn(array $ep): bool => (string) ($ep['id'] ?? '') !== $id,
        ));

        if (count($filtered) === count($all)) {
            return false;
        }

        $this->saveRawEndpoints($filtered);

        return true;
    }

    /**
     * Sends a synthetic test payload to a single configured endpoint and logs the result.
     *
     * @return array<string, mixed>
     */
    public function sendTest(string $id): array
    {
        $ep = $this->findRawEndpoint($id);
        if ($ep === null) {
            throw new RuntimeException('Webhook uç noktası bulunamadı.');
        }

        if ($this->httpTransport === null && !SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            throw SafetyFlags::fromConfig($this->config)->exceptionFor(
                SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                'Webhook test gönderimi engellendi.',
            );
        }

        $siteUrl = $this->resolvedSiteUrl();
        $samplePost = [
            'id' => 0,
            'type' => 'post',
            'status' => PostStatus::PUBLISHED->value,
            'lang' => $this->config->defaultLocale,
            'slug' => 'webhook-test-bildirimi',
            'title' => $this->config->appName . ' Webhook Test Bildirimi',
            'excerpt' => 'Bu mesaj Webhook & Sosyal Medya Otopilotu bağlantı testidir.',
            'tldr_summary' => 'Bu mesaj Webhook & Sosyal Medya Otopilotu bağlantı testidir.',
            'published_at' => gmdate('Y-m-d H:i:s'),
            'taxonomies' => [],
        ];

        $result = $this->deliverToEndpoint($ep, 'post.published', $samplePost, $siteUrl, isTest: true);
        $this->appendLog($result);

        return $result;
    }

    /**
     * Dispatches a lifecycle event immediately to all matching active endpoints.
     *
     * @param array<string, mixed> $post
     * @return list<array<string, mixed>>
     */
    public function dispatchNow(string $event, array $post): array
    {
        $endpoints = $this->loadRawEndpoints();
        if ($endpoints === []) {
            return [];
        }

        $siteUrl = $this->resolvedSiteUrl();
        $results = [];

        foreach ($endpoints as $ep) {
            if (empty($ep['active'])) {
                continue;
            }
            $events = is_array($ep['events'] ?? null) ? $ep['events'] : [];
            if (!in_array($event, $events, true)) {
                continue;
            }

            $res = $this->deliverToEndpoint($ep, $event, $post, $siteUrl, isTest: false);
            $this->appendLog($res);
            $results[] = $res;
        }

        return $results;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentLogs(): array
    {
        try {
            $raw = $this->db->table('settings')
                ->where('setting_key', self::SETTING_LOGS)
                ->value('setting_value');
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    /** @var list<array<string, mixed>> $decoded */
                    return $decoded;
                }
            }
        } catch (Throwable) {
            // Ignore during early bootstrap.
        }

        return [];
    }

    public function clearLogs(): void
    {
        $this->db->table('settings')->upsert(
            ['setting_key' => self::SETTING_LOGS, 'setting_value' => '[]', 'autoload' => 0],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    /**
     * Builds provider-specific JSON payload and target URL + headers.
     *
     * @param array<string, mixed> $endpoint
     * @param array<string, mixed> $post
     * @return array{url: string, headers: list<string>, body: string}
     */
    public function buildDeliveryRequest(
        array $endpoint,
        string $event,
        array $post,
        string $siteUrl,
        bool $isTest = false,
    ): array {
        $provider = WebhookProvider::tryFrom((string) ($endpoint['provider'] ?? 'custom')) ?? WebhookProvider::CUSTOM;
        $lang = (string) ($post['lang'] ?? $this->config->defaultLocale);
        $slug = (string) ($post['slug'] ?? '');
        $title = match ($event) {
            'comment.created' => 'Yeni Yorum: ' . (string) ($post['author_name'] ?? 'Ziyaretçi'),
            'contact.submitted' => 'İletişim Formu: ' . (string) ($post['subject'] ?? ($post['name'] ?? 'Yeni Mesaj')),
            default => (string) ($post['title'] ?? 'Yeni İçerik'),
        };
        $postUrl = $slug !== '' ? rtrim($siteUrl, '/') . '/' . $lang . '/' . $slug : rtrim($siteUrl, '/') . '/';
        $summary = trim((string) ($post['tldr_summary'] ?? ($post['excerpt'] ?? '')));
        if ($summary === '' && $event === 'contact.submitted') {
            $summary = trim((string) ($post['name'] ?? '') . ' <' . (string) ($post['email'] ?? '') . '>');
        }
        if ($summary === '') {
            $plain = trim(strip_tags((string) ($post['content'] ?? '')));
            $summary = mb_substr(preg_replace('/\s+/', ' ', $plain) ?? '', 0, 220);
        }

        $imageUrl = $this->resolvePostImageUrl($post, $siteUrl);
        $eventLabel = match ($event) {
            'post.updated' => 'Yazı Güncellendi',
            'post.deleted' => 'Yazı Silindi',
            'comment.created' => 'Yeni Yorum Alındı',
            'contact.submitted' => 'Yeni İletişim Mesajı',
            default => 'Yeni Yazı Yayınlandı',
        };

        if ($provider === WebhookProvider::DISCORD) {
            $embed = [
                'title' => $title,
                'url' => $postUrl,
                'description' => $summary,
                'color' => $event === 'post.deleted' ? 15158332 : 2450411,
                'timestamp' => gmdate('c'),
                'footer' => ['text' => $this->config->appName . ' • ' . $eventLabel],
            ];
            if ($imageUrl !== '') {
                $embed['image'] = ['url' => $imageUrl];
            }
            $payload = [
                'username' => $this->config->appName,
                'content' => $isTest ? '[TEST] ' . $eventLabel . ': ' . $title : $eventLabel . ': ' . $postUrl,
                'embeds' => [$embed],
            ];
            $targetUrl = $this->decryptSecret((string) ($endpoint['url'] ?? ''));
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return [
                'url' => $targetUrl,
                'headers' => ['Content-Type: application/json'],
                'body' => $body,
            ];
        }

        if ($provider === WebhookProvider::SLACK) {
            $blocks = [
                [
                    'type' => 'header',
                    'text' => ['type' => 'plain_text', 'text' => ($isTest ? '[TEST] ' : '') . $eventLabel],
                ],
                [
                    'type' => 'section',
                    'text' => [
                        'type' => 'mrkdwn',
                        'text' => sprintf("*<%s|%s>*\n%s", $postUrl, $title, $summary),
                    ],
                ],
            ];
            $payload = [
                'text' => $eventLabel . ': ' . $title . ' — ' . $postUrl,
                'blocks' => $blocks,
            ];
            $targetUrl = $this->decryptSecret((string) ($endpoint['url'] ?? ''));
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return [
                'url' => $targetUrl,
                'headers' => ['Content-Type: application/json'],
                'body' => $body,
            ];
        }

        if ($provider === WebhookProvider::TELEGRAM) {
            $botToken = $this->decryptSecret((string) ($endpoint['bot_token'] ?? ''));
            $chatId = (string) ($endpoint['chat_id'] ?? '');
            $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

            $text = sprintf(
                "%s<b>%s</b>\n%s%s\n<a href=\"%s\">%s</a>",
                $isTest ? "[TEST] " : '',
                $e($title),
                $summary !== '' ? "\n" . $e($summary) . "\n" : '',
                '',
                $e($postUrl),
                $e($postUrl),
            );

            $payload = [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => false,
            ];
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return [
                'url' => 'https://api.telegram.org/bot' . $botToken . '/sendMessage',
                'headers' => ['Content-Type: application/json'],
                'body' => $body,
            ];
        }

        // Custom JSON Webhook (n8n / Make / Zapier)
        $categories = [];
        $tags = [];
        foreach (($post['taxonomies'] ?? []) as $tax) {
            if (!is_array($tax)) {
                continue;
            }
            $tName = (string) ($tax['name'] ?? '');
            if ($tName === '') {
                continue;
            }
            if (($tax['type'] ?? '') === 'tag') {
                $tags[] = $tName;
            } else {
                $categories[] = $tName;
            }
        }

        $payload = [
            'event' => $event,
            'test' => $isTest,
            'timestamp' => gmdate('c'),
            'site' => [
                'name' => $this->config->appName,
                'url' => rtrim($siteUrl, '/'),
            ],
            'data' => $post,
            'post' => [
                'id' => (int) ($post['id'] ?? 0),
                'type' => (string) ($post['type'] ?? 'post'),
                'status' => (string) ($post['status'] ?? 'published'),
                'lang' => $lang,
                'slug' => $slug,
                'title' => $title,
                'url' => $postUrl,
                'markdown_url' => $slug !== '' ? $postUrl . '.md' : $postUrl,
                'excerpt' => (string) ($post['excerpt'] ?? ''),
                'tldr_summary' => (string) ($post['tldr_summary'] ?? ''),
                'image_url' => $imageUrl !== '' ? $imageUrl : null,
                'categories' => $categories,
                'tags' => $tags,
                'published_at' => $post['published_at'] ?? null,
            ],
        ];

        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $deliveryId = bin2hex(random_bytes(12));
        $headers = [
            'Content-Type: application/json',
            'X-HiderBlog-Event: ' . $event,
            'X-HiderBlog-Delivery: ' . $deliveryId,
        ];

        $secret = $this->decryptSecret((string) ($endpoint['secret'] ?? ''));
        if ($secret !== '') {
            $sig = hash_hmac('sha256', $body, $secret);
            $headers[] = 'X-HiderBlog-Signature: sha256=' . $sig;
        }

        return [
            'url' => $this->decryptSecret((string) ($endpoint['url'] ?? '')),
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * @param array<string, mixed> $endpoint
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function deliverToEndpoint(
        array $endpoint,
        string $event,
        array $post,
        string $siteUrl,
        bool $isTest,
    ): array {
        $startNs = hrtime(true);
        $provider = (string) ($endpoint['provider'] ?? 'custom');
        $name = (string) ($endpoint['name'] ?? '');

        try {
            $req = $this->buildDeliveryRequest($endpoint, $event, $post, $siteUrl, $isTest);
            $res = $this->sendPost($req['url'], $req['headers'], $req['body']);
            $latencyMs = round((hrtime(true) - $startNs) / 1_000_000, 1);
            $ok = $res['status'] >= 200 && $res['status'] < 300;

            return [
                'ok' => $ok,
                'endpoint_id' => (string) ($endpoint['id'] ?? ''),
                'name' => $name,
                'provider' => $provider,
                'event' => $event,
                'is_test' => $isTest,
                'status' => $res['status'],
                'latency_ms' => $latencyMs,
                'error' => $ok ? null : self::extractErrorSnippet($res['body'], $res['status']),
                'sent_at' => gmdate('c'),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'endpoint_id' => (string) ($endpoint['id'] ?? ''),
                'name' => $name,
                'provider' => $provider,
                'event' => $event,
                'is_test' => $isTest,
                'status' => 0,
                'latency_ms' => round((hrtime(true) - $startNs) / 1_000_000, 1),
                'error' => $e->getMessage(),
                'sent_at' => gmdate('c'),
            ];
        }
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string}
     */
    private function sendPost(string $url, array $headers, string $body): array
    {
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($url, $headers, $body);
        }

        if (!SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            throw SafetyFlags::fromConfig($this->config)->exceptionFor(
                SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                'Otomatik webhook HTTP isteği engellendi.',
            );
        }

        try {
            $resp = $this->safeHttp->request([
                'url' => $url,
                'method' => 'POST',
                'headers' => $headers,
                'body' => $body,
                'connect_timeout' => 5,
                'timeout' => 12,
                'max_redirects' => 0,
                'max_bytes' => 1_048_576,
                'allowed_schemes' => ['https', 'http'],
                'allowed_ports' => [80, 443],
                'safety_flag' => SafetyFlags::ALLOW_OUTBOUND_DISPATCHES,
                'user_agent' => 'HiderBlog-Webhook/1.0',
            ]);

            return [
                'status' => $resp->status,
                'body' => $resp->body,
            ];
        } catch (SafeHttpException $e) {
            throw new RuntimeException('Webhook ağ hatası: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    private function resolvePostImageUrl(array $post, string $siteUrl): string
    {
        $fid = (int) ($post['featured_image_id'] ?? 0);
        if ($fid > 0) {
            try {
                $path = $this->db->table('media')->where('id', $fid)->value('path');
                if (is_string($path) && $path !== '') {
                    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                        return $path;
                    }

                    return rtrim($siteUrl, '/') . '/' . ltrim($path, '/');
                }
            } catch (Throwable) {
                // Fall back to dynamic OG URL if enabled.
            }
        }

        $lang = (string) ($post['lang'] ?? $this->config->defaultLocale);
        $slug = (string) ($post['slug'] ?? '');
        if ($slug !== '' && class_exists(OgImageGenerator::class)) {
            try {
                $ogEnabled = $this->db->table('settings')->where('setting_key', 'og_enabled')->value('setting_value');
                if ($ogEnabled === '1') {
                    return rtrim($siteUrl, '/') . '/og/' . $lang . '/' . $slug . '.png';
                }
            } catch (Throwable) {
                // Ignore if DB not ready.
            }
        }

        return '';
    }

    private function resolvedSiteUrl(): string
    {
        try {
            $val = $this->db->table('settings')
                ->where('setting_key', 'site_url')
                ->value('setting_value');
            if (is_string($val) && trim($val) !== '') {
                return rtrim(trim($val), '/');
            }
        } catch (Throwable) {
            // Ignore.
        }

        return $this->config->baseUrl ?: 'http://localhost';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadRawEndpoints(): array
    {
        try {
            $raw = $this->db->table('settings')
                ->where('setting_key', self::SETTING_ENDPOINTS)
                ->value('setting_value');
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    /** @var list<array<string, mixed>> $decoded */
                    return $decoded;
                }
            }
        } catch (Throwable) {
            // Fall back cleanly.
        }

        return [];
    }

    /**
     * @param list<array<string, mixed>> $endpoints
     */
    private function saveRawEndpoints(array $endpoints): void
    {
        $encoded = json_encode(array_values($endpoints), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->db->table('settings')->upsert(
            [
                'setting_key' => self::SETTING_ENDPOINTS,
                'setting_value' => $encoded,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRawEndpoint(string $id): ?array
    {
        foreach ($this->loadRawEndpoints() as $ep) {
            if ((string) ($ep['id'] ?? '') === $id) {
                return $ep;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function appendLog(array $entry): void
    {
        $logs = $this->recentLogs();
        array_unshift($logs, $entry);
        $logs = array_slice($logs, 0, self::MAX_LOGS);

        try {
            $encoded = json_encode($logs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                $this->db->table('settings')->upsert(
                    ['setting_key' => self::SETTING_LOGS, 'setting_value' => $encoded, 'autoload' => 0],
                    ['setting_key'],
                    ['setting_value', 'autoload'],
                );
            }
        } catch (Throwable) {
            // Never allow log persistence failure to interrupt termination.
        }
    }

    private function encryptSecret(string $plaintext): string
    {
        return $this->vault->encrypt($plaintext, 'webhook_secret');
    }

    private function decryptSecret(string $stored): string
    {
        return $this->vault->decrypt($stored, 'webhook_secret', function (string $legacy): string {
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

    private static function maskUrl(string $url): string
    {
        if ($url === '') {
            return '';
        }

        $parsed = parse_url($url);
        if (!is_array($parsed) || empty($parsed['host'])) {
            return '***';
        }

        $scheme = (string) ($parsed['scheme'] ?? 'https');
        $host = (string) $parsed['host'];
        $path = (string) ($parsed['path'] ?? '');

        if (strlen($path) > 14) {
            $path = substr($path, 0, 10) . '...';
        }

        return $scheme . '://' . $host . $path;
    }

    private static function extractErrorSnippet(string $body, int $status): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');

        return $clean !== '' ? sprintf('HTTP %d: %s', $status, mb_substr($clean, 0, 160)) : sprintf('HTTP %d', $status);
    }
}
