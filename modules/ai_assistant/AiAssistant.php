<?php

declare(strict_types=1);

namespace Modules\AiAssistant;

use Core\Config;
use Core\Database;
use Core\Event;
use Core\Security\SecretVault;
use Core\Support\Slugger;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Zero-dependency BYOK AI Operations Assistant (`modules/ai_assistant`) — v2.0 Faz 6.1:
 *  - Native cURL adapters for Google Gemini, OpenAI (GPT), and Anthropic Claude
 *  - AES-256-GCM encrypted API key storage in `settings`
 *  - One-click SEO Title/Meta, 30-Second TL;DR Summary, Schema.org FAQ JSON-LD, and Multilingual Translation
 */
final class AiAssistant
{
    private const string ENCRYPTION_PREFIX = 'enc:v1:';

    private const int MAX_CONTENT_CHARS = 18000;

    private const array DEFAULT_SETTINGS = [
        'ai_enabled' => '1',
        'ai_provider' => 'gemini',
        'ai_model_gemini' => 'gemini-2.5-flash',
        'ai_model_openai' => 'gpt-4o-mini',
        'ai_model_claude' => 'claude-3-5-haiku-latest',
        'ai_temperature' => '0.4',
        'ai_timeout' => '45',
        'ai_daily_limit' => '100',
    ];

    /** @var array<string, string>|null */
    private ?array $settingsCache = null;

    private readonly AiHttpClient $http;
    private readonly SecretVault $vault;

    public bool $isEnabled {
        get => $this->setting('ai_enabled', '1') === '1';
    }

    public AiProvider $activeProvider {
        get => AiProvider::fromString($this->setting('ai_provider', AiProvider::GEMINI->value));
    }

    public float $temperature {
        get => max(0.0, min(1.0, (float) $this->setting('ai_temperature', '0.4')));
    }

    public int $timeoutSeconds {
        get => max(10, min(120, (int) $this->setting('ai_timeout', '45')));
    }

    public int $dailyLimit {
        get => max(0, min(10000, (int) $this->setting('ai_daily_limit', '100')));
    }

    public bool $isConfigured {
        get => $this->isEnabled && $this->hasApiKey($this->activeProvider);
    }

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        ?AiHttpClient $http = null,
        ?SecretVault $vault = null,
    ) {
        $this->http = $http ?? new AiHttpClient(config: $config);
        $this->vault = $vault ?? new SecretVault($this->config);
    }

    // ========================================================================
    // 1. Settings & Encrypted BYOK Key Storage
    // ========================================================================

    public function setting(string $key, string $default = ''): string
    {
        $all = $this->loadSettings();

        return $all[$key] ?? (self::DEFAULT_SETTINGS[$key] ?? $default);
    }

    public function modelFor(AiProvider $provider): string
    {
        $configured = trim($this->setting($provider->modelSettingKey(), $provider->defaultModel()));

        return $configured !== '' ? $configured : $provider->defaultModel();
    }

    public function hasApiKey(AiProvider $provider): bool
    {
        return $this->getApiKey($provider) !== '';
    }

    public function maskedApiKey(AiProvider $provider): string
    {
        $key = $this->getApiKey($provider);
        if ($key === '') {
            return '';
        }

        $len = strlen($key);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }

        return substr($key, 0, 4) . '…' . substr($key, -4);
    }

    /**
     * Returns safe configuration metadata (never includes raw decrypted API keys).
     *
     * @return array{
     *     ai_enabled: bool,
     *     ai_provider: string,
     *     ai_temperature: float,
     *     ai_timeout: int,
     *     is_configured: bool,
     *     providers: array<string, array{label: string, model: string, default_model: string, suggested_models: list<string>, has_key: bool, masked_key: string}>
     * }
     */
    public function settingsSummary(): array
    {
        $providers = [];
        foreach (AiProvider::cases() as $provider) {
            $providers[$provider->value] = [
                'label' => $provider->label(),
                'model' => $this->modelFor($provider),
                'default_model' => $provider->defaultModel(),
                'suggested_models' => $provider->suggestedModels(),
                'has_key' => $this->hasApiKey($provider),
                'masked_key' => $this->maskedApiKey($provider),
            ];
        }

        return [
            'ai_enabled' => $this->isEnabled,
            'ai_provider' => $this->activeProvider->value,
            'ai_temperature' => $this->temperature,
            'ai_timeout' => $this->timeoutSeconds,
            'ai_daily_limit' => $this->dailyLimit,
            'daily_usage' => $this->dailyUsage(),
            'is_configured' => $this->isConfigured,
            'providers' => $providers,
        ];
    }

    /**
     * Returns UTC daily request usage and configured quota (`limit = 0` means unlimited).
     *
     * @return array{date: string, used: int, limit: int, remaining: ?int}
     */
    public function dailyUsage(?string $ymd = null): array
    {
        $date = $ymd ?? gmdate('Y-m-d');
        $limit = $this->dailyLimit;
        $used = 0;

        try {
            $raw = $this->db->table('settings')
                ->where('setting_key', 'ai_usage_' . $date)
                ->value('setting_value');
            if (is_string($raw) && is_numeric($raw)) {
                $used = max(0, (int) $raw);
            }
        } catch (Throwable) {
            // Early bootstrap
        }

        return [
            'date' => $date,
            'used' => $used,
            'limit' => $limit,
            'remaining' => $limit > 0 ? max(0, $limit - $used) : null,
        ];
    }

    public function consumeDailyQuota(?string $ymd = null): void
    {
        $usage = $this->dailyUsage($ymd);
        if ($usage['limit'] > 0 && $usage['used'] >= $usage['limit']) {
            throw new RuntimeException(sprintf(
                'Günlük AI kullanım kotası doldu (%d/%d). Yarın tekrar deneyin veya limit ayarını artırın.',
                $usage['used'],
                $usage['limit'],
            ));
        }

        $nextUsed = $usage['used'] + 1;
        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'ai_usage_' . $usage['date'],
                'setting_value' => (string) $nextUsed,
                'autoload' => 0,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    /**
     * Persists BYOK provider settings and encrypts submitted API keys with AES-256-GCM.
     *
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $enabled = !empty($input['ai_enabled']) && (string) $input['ai_enabled'] !== '0' ? '1' : '0';
        $provider = AiProvider::tryFromString((string) ($input['ai_provider'] ?? AiProvider::GEMINI->value));
        if ($provider === null) {
            throw new InvalidArgumentException('Geçersiz AI sağlayıcısı seçildi.');
        }

        $temp = max(0.0, min(1.0, (float) ($input['ai_temperature'] ?? 0.4)));
        $timeout = max(10, min(120, (int) ($input['ai_timeout'] ?? 45)));
        $dailyLimit = max(0, min(10000, (int) ($input['ai_daily_limit'] ?? 100)));

        $pairs = [
            'ai_enabled' => $enabled,
            'ai_provider' => $provider->value,
            'ai_temperature' => number_format($temp, 2, '.', ''),
            'ai_timeout' => (string) $timeout,
            'ai_daily_limit' => (string) $dailyLimit,
        ];

        foreach (AiProvider::cases() as $p) {
            $modelKey = $p->modelSettingKey();
            if (array_key_exists($modelKey, $input)) {
                $cleanModel = trim((string) $input[$modelKey]);
                $pairs[$modelKey] = $cleanModel !== '' ? mb_substr($cleanModel, 0, 100) : $p->defaultModel();
            }

            $clearFlag = 'clear_' . $p->apiKeySettingKey();
            if (!empty($input[$clearFlag])) {
                $pairs[$p->apiKeySettingKey()] = '';
                continue;
            }

            $keyField = $p->apiKeySettingKey();
            if (array_key_exists($keyField, $input)) {
                $rawKey = trim((string) $input[$keyField]);
                if ($rawKey !== '') {
                    $pairs[$keyField] = $this->encryptSecret($rawKey);
                }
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
        Event::dispatch('ai_settings.after_save', ['provider' => $provider->value, 'enabled' => $enabled === '1']);
    }

    // ========================================================================
    // 2. High-Level Publishing AI Operations
    // ========================================================================

    /**
     * Tests live API connectivity for the active (or specified) provider.
     *
     * @return array{ok: bool, provider: string, model: string, reply: string, latency_ms: float}
     */
    public function testConnection(?AiProvider $provider = null): array
    {
        $target = $provider ?? $this->activeProvider;
        $response = $this->complete(
            systemPrompt: 'You are a terse health-check assistant. Reply with only the word OK.',
            userPrompt: 'Ping',
            expectJson: false,
            provider: $target,
            maxTokens: 24,
            consumeQuota: false,
        );

        return [
            'ok' => true,
            'provider' => $response->provider->value,
            'model' => $response->model,
            'reply' => trim($response->text),
            'latency_ms' => $response->latencyMs,
        ];
    }

    /**
     * Generates click-worthy SEO Title (<= 60 chars), Meta Description (<= 160 chars), slug & keywords.
     *
     * @return array{
     *     seo_title: string,
     *     seo_description: string,
     *     slug_suggestion: string,
     *     keywords: list<string>,
     *     meta: array<string, mixed>
     * }
     */
    public function generateSeoMeta(
        string $title,
        string $content,
        string $lang = 'tr',
        ?AiProvider $provider = null,
    ): array {
        $this->assertInputPresent($title, $content);
        $langName = self::languageName($lang);
        $excerptedBody = $this->truncateForPrompt($content);

        $system = 'You are an expert 2026 technical SEO & GEO copywriter. Always respond with valid JSON only, no markdown fences.';
        $user = <<<PROMPT
Write SEO metadata in {$langName} for the following blog article.
Return strictly a JSON object with keys:
- "seo_title": compelling SEO title (strictly <= 60 characters)
- "seo_description": persuasive meta description (strictly 120-160 characters)
- "slug_suggestion": clean lowercase ASCII hyphenated URL slug
- "keywords": array of 5 concise focus keywords in {$langName}

Article Title: {$title}
Article Content:
{$excerptedBody}
PROMPT;

        $res = $this->complete($system, $user, expectJson: true, provider: $provider, maxTokens: 512);
        $json = $this->requireJsonObject($res);

        $seoTitle = mb_substr(trim((string) ($json['seo_title'] ?? $title)), 0, 255);
        $seoDesc = mb_substr(trim((string) ($json['seo_description'] ?? '')), 0, 320);
        $rawSlug = trim((string) ($json['slug_suggestion'] ?? $seoTitle));
        $slug = Slugger::slugify($rawSlug !== '' ? $rawSlug : $title, 'yazi', 120);

        $keywords = [];
        if (isset($json['keywords']) && is_array($json['keywords'])) {
            foreach ($json['keywords'] as $kw) {
                $clean = trim((string) $kw);
                if ($clean !== '') {
                    $keywords[] = $clean;
                }
            }
        }

        return [
            'seo_title' => $seoTitle,
            'seo_description' => $seoDesc,
            'slug_suggestion' => $slug,
            'keywords' => array_slice(array_values(array_unique($keywords)), 0, 8),
            'meta' => $res->meta(),
        ];
    }

    /**
     * Generates a 30-second executive TL;DR summary + key takeaways for GEO/AI citations.
     *
     * @return array{
     *     tldr_summary: string,
     *     excerpt: string,
     *     key_takeaways: list<string>,
     *     meta: array<string, mixed>
     * }
     */
    public function generateTldr(
        string $title,
        string $content,
        string $lang = 'tr',
        ?AiProvider $provider = null,
    ): array {
        $this->assertInputPresent($title, $content);
        $langName = self::languageName($lang);
        $excerptedBody = $this->truncateForPrompt($content);

        $system = 'You are an editorial summarizer specializing in 30-second TL;DR abstracts optimized for readers and LLM citation engines. Return valid JSON only.';
        $user = <<<PROMPT
Create a crisp 30-second TL;DR summary in {$langName} for this article.
Return strictly a JSON object with keys:
- "tldr_summary": 2-3 clear, factual sentences (max 380 characters) summarizing the core insight
- "excerpt": 1 short teaser sentence (max 180 characters) for post cards
- "key_takeaways": array of 3 concise bullet takeaways in {$langName}

Article Title: {$title}
Article Content:
{$excerptedBody}
PROMPT;

        $res = $this->complete($system, $user, expectJson: true, provider: $provider, maxTokens: 600);
        $json = $this->requireJsonObject($res);

        $tldr = trim((string) ($json['tldr_summary'] ?? ''));
        $excerpt = trim((string) ($json['excerpt'] ?? mb_substr($tldr, 0, 180)));

        $takeaways = [];
        if (isset($json['key_takeaways']) && is_array($json['key_takeaways'])) {
            foreach ($json['key_takeaways'] as $item) {
                $clean = trim((string) $item);
                if ($clean !== '') {
                    $takeaways[] = $clean;
                }
            }
        }

        return [
            'tldr_summary' => $tldr,
            'excerpt' => $excerpt,
            'key_takeaways' => array_slice($takeaways, 0, 6),
            'meta' => $res->meta(),
        ];
    }

    /**
     * Generates high-intent FAQ pairs, `posts.schema_data` payload (`{"faq": [...]}`),
     * ready-to-inspect Schema.org `FAQPage` JSON-LD, and optional Markdown FAQ block.
     *
     * @return array{
     *     faq: list<array{question: string, answer: string}>,
     *     schema_data: array{faq: list<array{question: string, answer: string}>},
     *     schema_data_json: string,
     *     json_ld: array<string, mixed>,
     *     markdown: string,
     *     meta: array<string, mixed>
     * }
     */
    public function generateFaqJsonLd(
        string $title,
        string $content,
        string $lang = 'tr',
        int $count = 5,
        ?AiProvider $provider = null,
    ): array {
        $this->assertInputPresent($title, $content);
        $safeCount = max(2, min(8, $count));
        $langName = self::languageName($lang);
        $excerptedBody = $this->truncateForPrompt($content);

        $system = 'You are an SEO structured-data specialist generating Schema.org FAQPage Q&A pairs. Return valid JSON only.';
        $user = <<<PROMPT
Generate {$safeCount} frequently asked questions and concise, accurate answers in {$langName} based strictly on the article below.
Return strictly a JSON object with key:
- "faq": array of objects, each containing "question" (string) and "answer" (string, plain text, 1-3 sentences)

Article Title: {$title}
Article Content:
{$excerptedBody}
PROMPT;

        $res = $this->complete($system, $user, expectJson: true, provider: $provider, maxTokens: 1200);
        $json = $this->requireJsonObject($res);

        $faq = [];
        $rawList = isset($json['faq']) && is_array($json['faq']) ? $json['faq'] : [];
        foreach ($rawList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $q = trim((string) ($item['question'] ?? ''));
            $a = trim((string) ($item['answer'] ?? ''));
            if ($q !== '' && $a !== '') {
                $faq[] = ['question' => $q, 'answer' => $a];
            }
        }

        if ($faq === []) {
            throw new RuntimeException('AI yanıtından geçerli SSS (FAQ) soru-cevap listesi çıkarılamadı.');
        }

        $schemaData = ['faq' => $faq];
        $schemaDataJson = json_encode($schemaData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{"faq":[]}';

        $mainEntity = array_map(static fn(array $pair): array => [
            '@type' => 'Question',
            'name' => $pair['question'],
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text' => $pair['answer'],
            ],
        ], $faq);

        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => $mainEntity,
        ];

        $mdLines = [$lang === 'en' ? '## Frequently Asked Questions' : '## Sıkça Sorulan Sorular', ''];
        foreach ($faq as $pair) {
            $mdLines[] = '### ' . $pair['question'];
            $mdLines[] = '';
            $mdLines[] = $pair['answer'];
            $mdLines[] = '';
        }

        return [
            'faq' => $faq,
            'schema_data' => $schemaData,
            'schema_data_json' => $schemaDataJson,
            'json_ld' => $jsonLd,
            'markdown' => trim(implode("\n", $mdLines)),
            'meta' => $res->meta(),
        ];
    }

    /**
     * Translates a post (title, body, excerpt, TL;DR, SEO fields, slug) into another language
     * while preserving Markdown formatting, code blocks, URLs, and `[paywall]` markers.
     *
     * @return array{
     *     target_lang: string,
     *     title: string,
     *     slug: string,
     *     content: string,
     *     excerpt: string,
     *     tldr_summary: string,
     *     seo_title: string,
     *     seo_description: string,
     *     meta: array<string, mixed>
     * }
     */
    public function translatePost(
        string $title,
        string $content,
        string $sourceLang,
        string $targetLang,
        ?string $excerpt = null,
        ?string $tldr = null,
        ?string $seoTitle = null,
        ?string $seoDescription = null,
        ?AiProvider $provider = null,
    ): array {
        $this->assertInputPresent($title, $content);
        $cleanTarget = strtolower(preg_replace('/[^a-zA-Z0-9\-]/', '', trim($targetLang)) ?? '');
        if ($cleanTarget === '') {
            throw new InvalidArgumentException('Hedef çeviri dili belirtilmelidir.');
        }

        $sourceName = self::languageName($sourceLang);
        $targetName = self::languageName($cleanTarget);
        $body = $this->truncateForPrompt($content);

        $payloadToTranslate = json_encode([
            'title' => $title,
            'content' => $body,
            'excerpt' => (string) ($excerpt ?? ''),
            'tldr_summary' => (string) ($tldr ?? ''),
            'seo_title' => (string) ($seoTitle ?? ''),
            'seo_description' => (string) ($seoDescription ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $system = 'You are a native-level technical translator. Translate faithfully while preserving all Markdown headings, links, fenced code blocks, HTML tags, and [paywall] markers intact. Return valid JSON only.';
        $user = <<<PROMPT
Translate the following JSON blog post fields from {$sourceName} to {$targetName}.
Keep code blocks, URLs, and [paywall] markers unchanged.
Return strictly a JSON object with keys:
- "title"
- "slug" (clean lowercase ASCII hyphenated slug in {$targetName})
- "content" (translated Markdown/HTML body)
- "excerpt"
- "tldr_summary"
- "seo_title" (<= 60 chars)
- "seo_description" (<= 160 chars)

Source JSON:
{$payloadToTranslate}
PROMPT;

        $res = $this->complete($system, $user, expectJson: true, provider: $provider, maxTokens: 4096);
        $json = $this->requireJsonObject($res);

        $translatedTitle = trim((string) ($json['title'] ?? ''));
        $translatedContent = trim((string) ($json['content'] ?? ''));
        if ($translatedTitle === '' || $translatedContent === '') {
            throw new RuntimeException('Çeviri yanıtı eksik başlık veya içerik döndürdü.');
        }

        $rawSlug = trim((string) ($json['slug'] ?? $translatedTitle));

        return [
            'target_lang' => substr($cleanTarget, 0, 10),
            'title' => mb_substr($translatedTitle, 0, 255),
            'slug' => Slugger::slugify($rawSlug !== '' ? $rawSlug : $translatedTitle, 'post', 140),
            'content' => $translatedContent,
            'excerpt' => trim((string) ($json['excerpt'] ?? '')),
            'tldr_summary' => trim((string) ($json['tldr_summary'] ?? '')),
            'seo_title' => mb_substr(trim((string) ($json['seo_title'] ?? $translatedTitle)), 0, 255),
            'seo_description' => mb_substr(trim((string) ($json['seo_description'] ?? '')), 0, 320),
            'meta' => $res->meta(),
        ];
    }

    // ========================================================================
    // 3. Low-Level Provider Dispatcher (Gemini / OpenAI / Claude)
    // ========================================================================

    public function complete(
        string $systemPrompt,
        string $userPrompt,
        bool $expectJson = false,
        ?AiProvider $provider = null,
        int $maxTokens = 1024,
        bool $consumeQuota = true,
    ): AiResponse {
        if (!$this->isEnabled) {
            throw new RuntimeException('BYOK AI Asistanı şu anda ayarlardan devre dışı bırakılmış.');
        }

        $targetProvider = $provider ?? $this->activeProvider;
        $apiKey = $this->getApiKey($targetProvider);
        if ($apiKey === '') {
            throw new RuntimeException(sprintf(
                '%s için API anahtarı tanımlı değil. Lütfen AI Asistanı ayarlarından anahtarınızı girin.',
                $targetProvider->label(),
            ));
        }

        if ($consumeQuota) {
            $this->consumeDailyQuota();
        }

        $model = $this->modelFor($targetProvider);

        $response = match ($targetProvider) {
            AiProvider::GEMINI => $this->callGemini($apiKey, $model, $systemPrompt, $userPrompt, $expectJson, $maxTokens),
            AiProvider::OPENAI => $this->callOpenAi($apiKey, $model, $systemPrompt, $userPrompt, $expectJson, $maxTokens),
            AiProvider::CLAUDE => $this->callClaude($apiKey, $model, $systemPrompt, $userPrompt, $expectJson, $maxTokens),
        };

        Event::dispatch('ai.completed', $response->meta());

        return $response;
    }

    private function callGemini(
        string $apiKey,
        string $model,
        string $systemPrompt,
        string $userPrompt,
        bool $expectJson,
        int $maxTokens,
    ): AiResponse {
        $genConfig = [
            'temperature' => $this->temperature,
            'maxOutputTokens' => $maxTokens,
        ];
        if ($expectJson) {
            $genConfig['responseMimeType'] = 'application/json';
        }

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $userPrompt]],
                ],
            ],
            'generationConfig' => $genConfig,
        ];

        $result = $this->http->postJson(
            url: AiProvider::GEMINI->endpoint($model),
            headers: ['x-goog-api-key' => $apiKey],
            payload: $payload,
            timeoutSeconds: $this->timeoutSeconds,
        );

        $textParts = [];
        $parts = $result['data']['candidates'][0]['content']['parts'] ?? [];
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $textParts[] = $part['text'];
                }
            }
        }

        $text = trim(implode("\n", $textParts));
        if ($text === '') {
            throw new RuntimeException('Google Gemini API boş yanıt döndürdü.');
        }

        $usage = is_array($result['data']['usageMetadata'] ?? null) ? $result['data']['usageMetadata'] : [];

        return new AiResponse(
            provider: AiProvider::GEMINI,
            model: $model,
            text: $text,
            parsedJson: $expectJson ? self::extractJsonObject($text) : null,
            inputTokens: (int) ($usage['promptTokenCount'] ?? 0),
            outputTokens: (int) ($usage['candidatesTokenCount'] ?? 0),
            latencyMs: $result['latency_ms'],
        );
    }

    private function callOpenAi(
        string $apiKey,
        string $model,
        string $systemPrompt,
        string $userPrompt,
        bool $expectJson,
        int $maxTokens,
    ): AiResponse {
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'temperature' => $this->temperature,
            'max_tokens' => $maxTokens,
        ];

        if ($expectJson) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $result = $this->http->postJson(
            url: AiProvider::OPENAI->endpoint($model),
            headers: ['Authorization' => 'Bearer ' . $apiKey],
            payload: $payload,
            timeoutSeconds: $this->timeoutSeconds,
        );

        $content = $result['data']['choices'][0]['message']['content'] ?? '';
        $text = is_string($content) ? trim($content) : '';
        if ($text === '') {
            throw new RuntimeException('OpenAI API boş yanıt döndürdü.');
        }

        $usage = is_array($result['data']['usage'] ?? null) ? $result['data']['usage'] : [];

        return new AiResponse(
            provider: AiProvider::OPENAI,
            model: $model,
            text: $text,
            parsedJson: $expectJson ? self::extractJsonObject($text) : null,
            inputTokens: (int) ($usage['prompt_tokens'] ?? 0),
            outputTokens: (int) ($usage['completion_tokens'] ?? 0),
            latencyMs: $result['latency_ms'],
        );
    }

    private function callClaude(
        string $apiKey,
        string $model,
        string $systemPrompt,
        string $userPrompt,
        bool $expectJson,
        int $maxTokens,
    ): AiResponse {
        $payload = [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'temperature' => $this->temperature,
            'system' => $systemPrompt,
            'messages' => [
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];

        $result = $this->http->postJson(
            url: AiProvider::CLAUDE->endpoint($model),
            headers: [
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
            ],
            payload: $payload,
            timeoutSeconds: $this->timeoutSeconds,
        );

        $textParts = [];
        $blocks = $result['data']['content'] ?? [];
        if (is_array($blocks)) {
            foreach ($blocks as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text' && is_string($block['text'] ?? null)) {
                    $textParts[] = $block['text'];
                }
            }
        }

        $text = trim(implode("\n", $textParts));
        if ($text === '') {
            throw new RuntimeException('Anthropic Claude API boş yanıt döndürdü.');
        }

        $usage = is_array($result['data']['usage'] ?? null) ? $result['data']['usage'] : [];

        return new AiResponse(
            provider: AiProvider::CLAUDE,
            model: $model,
            text: $text,
            parsedJson: $expectJson ? self::extractJsonObject($text) : null,
            inputTokens: (int) ($usage['input_tokens'] ?? 0),
            outputTokens: (int) ($usage['output_tokens'] ?? 0),
            latencyMs: $result['latency_ms'],
        );
    }

    // ========================================================================
    // 4. Secret Encryption (AES-256-GCM) & JSON Extraction Helpers
    // ========================================================================

    /**
     * Extracts a JSON object cleanly even if the LLM wrapped it in Markdown code fences.
     *
     * @return array<string, mixed>|null
     */
    public static function extractJsonObject(string $raw): ?array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        // Strip ```json ... ``` wrapper if present
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }

        try {
            $decoded = json_decode($trimmed, true, 64, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (JsonException) {
            // Try slicing outermost {...}
            $first = strpos($trimmed, '{');
            $last = strrpos($trimmed, '}');
            if ($first !== false && $last !== false && $last > $first) {
                try {
                    $slice = substr($trimmed, $first, $last - $first + 1);
                    $decoded = json_decode($slice, true, 64, JSON_THROW_ON_ERROR);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                } catch (JsonException) {
                    return null;
                }
            }
        }

        return null;
    }

    private function getApiKey(AiProvider $provider): string
    {
        $stored = trim($this->setting($provider->apiKeySettingKey(), ''));
        if ($stored === '') {
            return '';
        }

        return $this->decryptSecret($stored);
    }

    private function encryptSecret(string $plaintext): string
    {
        return $this->vault->encrypt($plaintext, 'ai_api_key');
    }

    private function decryptSecret(string $stored): string
    {
        return $this->vault->decrypt($stored, 'ai_api_key', function (string $legacy): string {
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
     * @return array<string, mixed>
     */
    private function requireJsonObject(AiResponse $res): array
    {
        if (is_array($res->parsedJson)) {
            return $res->parsedJson;
        }

        throw new RuntimeException('AI sağlayıcısı geçerli bir JSON yanıtı döndürmedi.');
    }

    private function assertInputPresent(string $title, string $content): void
    {
        if (trim($title) === '' && trim($content) === '') {
            throw new InvalidArgumentException('AI üretimi için en azından başlık veya içerik girilmelidir.');
        }
    }

    private function truncateForPrompt(string $content): string
    {
        $clean = trim($content);
        if (mb_strlen($clean) <= self::MAX_CONTENT_CHARS) {
            return $clean;
        }

        return mb_substr($clean, 0, self::MAX_CONTENT_CHARS) . "\n[...kısaltıldı...]";
    }

    private static function languageName(string $code): string
    {
        return match (strtolower(trim($code))) {
            'tr' => 'Turkish',
            'en' => 'English',
            'de' => 'German',
            'fr' => 'French',
            'es' => 'Spanish',
            'it' => 'Italian',
            'pt' => 'Portuguese',
            'ar' => 'Arabic',
            'ru' => 'Russian',
            'nl' => 'Dutch',
            default => strtoupper(trim($code)) ?: 'Turkish',
        };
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
                ->where('setting_key', 'LIKE', 'ai_%')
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
