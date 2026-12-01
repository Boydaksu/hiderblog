<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Auth\User;
use Core\Config;
use Core\Content\PostRepository;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Enums\PostType;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationException;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use Core\Session;
use InvalidArgumentException;
use Modules\AiAssistant\AiAssistant;
use Modules\AiAssistant\AiProvider;
use RuntimeException;

/**
 * Admin Panel controller for BYOK AI Assistant (`modules/ai_assistant`):
 *  - Encrypted API key & model management for Gemini, OpenAI, and Claude
 *  - Live API connection testing
 *  - Unified JSON generation endpoint for SEO Meta, 30s TL;DR, FAQ JSON-LD, and Multilingual Translation
 */
final class AiAdminController
{
    private readonly AuthorizationPolicy $policy;

    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly AiAssistant $ai,
        private readonly PostRepository $posts,
        ?AuthorizationPolicy $policy = null,
    ) {
        $this->policy = $policy ?? new AuthorizationPolicy();
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $summary = $this->ai->settingsSummary();
        if ($request->wantsJson) {
            return Response::json(['settings' => $summary]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/ai';
        $csrf = $this->session->csrfToken;

        $enabledChecked = $summary['ai_enabled'] ? ' checked' : '';
        $activeProvider = $summary['ai_provider'];
        $tempVal = number_format($summary['ai_temperature'], 2, '.', '');
        $timeoutVal = (int) $summary['ai_timeout'];
        $configuredCount = 0;
        foreach ($summary['providers'] as $pInfo) {
            if ($pInfo['has_key']) {
                $configuredCount++;
            }
        }

        $providerOptions = '';
        $providerCards = '';
        foreach (AiProvider::cases() as $provider) {
            $pKey = $provider->value;
            $info = $summary['providers'][$pKey];
            $sel = $activeProvider === $pKey ? ' selected' : '';
            $providerOptions .= sprintf('<option value="%s"%s>%s</option>', $e($pKey), $sel, $e($provider->label()));

            $keyBadge = $info['has_key']
                ? '<span class="badge badge-ok">Anahtar Kayıtlı (' . $e($info['masked_key']) . ')</span>'
                : '<span class="badge badge-neutral">Anahtar Yok</span>';

            $suggestions = implode(', ', $info['suggested_models']);
            $clearCheckbox = $info['has_key']
                ? '<label class="checkbox-item"><input type="checkbox" name="clear_' . $e($provider->apiKeySettingKey()) . '" value="1"><span>Kayıtlı anahtarı sil</span></label>'
                : '';

            $providerCards .= $this->view->template('ai/index-provider-cards', compact('clearCheckbox', 'info', 'keyBadge', 'pKey', 'provider', 'suggestions'));
        }

        $statusBadge = $summary['is_configured']
            ? '<span class="badge badge-ok">Hazır (' . $e(AiProvider::fromString($activeProvider)->label()) . ')</span>'
            : '<span class="badge badge-warn">API Anahtarı Bekleniyor</span>';

        $inlineScript = str_replace('<script>', '<script' . $this->view->nonceAttr() . '>', <<<'JS'
<script>
document.addEventListener('DOMContentLoaded', () => {
    const testBtn = document.getElementById('ai-test-btn');
    const testResult = document.getElementById('ai-test-result');
    const providerSel = document.getElementById('ai-provider');

    if (testBtn && testResult && window.HiderAdmin) {
        testBtn.addEventListener('click', async () => {
            testBtn.disabled = true;
            testResult.textContent = 'Bağlantı test ediliyor...';
            try {
                const res = await window.HiderAdmin.request(testBtn.dataset.testUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ provider: providerSel ? providerSel.value : '' }),
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    testResult.textContent = 'Hata: ' + (data.error || 'Bağlantı başarısız.');
                } else {
                    testResult.textContent = 'Başarılı! ' + data.provider + ' (' + data.model + ') → "' + data.reply + '" (' + data.latency_ms + ' ms)';
                }
            } catch {
                testResult.textContent = 'İstek sırasında ağ hatası oluştu.';
            } finally {
                testBtn.disabled = false;
            }
        });
    }
});
</script>
JS);

        $activeProviderLabel = AiProvider::fromString($activeProvider)->label();
        $content = $this->view->template('ai/index', compact('activeProvider', 'activeProviderLabel', 'baseUrl', 'configuredCount', 'csrf', 'enabledChecked', 'inlineScript', 'providerCards', 'providerOptions', 'statusBadge', 'summary', 'tempVal', 'timeoutVal'));

        return $this->view->render('BYOK AI Asistanı', $content, $user, [
            'activeNav' => 'ai',
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        try {
            $this->ai->saveSettings($request->allInput());
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'ai.settings', 'settings', null, $this->ai->settingsSummary(), $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'settings' => $this->ai->settingsSummary()]);
            }

            $this->session->flash('success', 'BYOK AI Asistanı ayarları şifreli olarak kaydedildi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/ai', HttpStatus::SEE_OTHER);
    }

    public function testConnection(Request $request): Response
    {
        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                true,
                'Yapay zeka sağlayıcı bağlantı testi dış ağ koruması nedeniyle kapalıdır.',
            );
        }

        $rawProvider = trim((string) ($request->input('provider') ?? ''));
        $provider = $rawProvider !== '' ? AiProvider::tryFromString($rawProvider) : null;

        try {
            $result = $this->ai->testConnection($provider);

            return Response::json($result)->withNoCache();
        } catch (SafetyDisabledException $e) {
            return SafetyFlags::responseForException($e, true);
        } catch (RuntimeException|InvalidArgumentException $e) {
            return Response::json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], HttpStatus::UNPROCESSABLE_ENTITY)->withNoCache();
        }
    }

    /**
     * Unified Editor & Playground AI generation endpoint (`POST /ai/generate`).
     * Supports actions: `seo`, `tldr`, `faq`, `translate`, `translate_create`.
     */
    public function generate(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::error(HttpStatus::UNAUTHORIZED, 'Oturum gerekli.', true);
        }

        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                true,
                'Yapay zeka içerik üretimi dış ağ koruması nedeniyle kapalıdır.',
            );
        }

        $action = strtolower(trim((string) ($request->input('action') ?? '')));
        $title = (string) ($request->input('title') ?? '');
        $content = (string) ($request->input('content') ?? '');
        $lang = strtolower(trim((string) ($request->input('lang') ?? $this->config->defaultLocale)));
        $targetLang = strtolower(trim((string) ($request->input('target_lang') ?? 'en')));
        $rawProvider = trim((string) ($request->input('provider') ?? ''));
        $provider = $rawProvider !== '' ? AiProvider::tryFromString($rawProvider) : null;

        try {
            $result = match ($action) {
                'seo' => $this->ai->generateSeoMeta($title, $content, $lang, $provider),
                'tldr' => $this->ai->generateTldr($title, $content, $lang, $provider),
                'faq' => $this->ai->generateFaqJsonLd(
                    $title,
                    $content,
                    $lang,
                    max(2, min(8, (int) ($request->input('count') ?? 5))),
                    $provider,
                ),
                'translate' => $this->ai->translatePost(
                    title: $title,
                    content: $content,
                    sourceLang: $lang,
                    targetLang: $targetLang,
                    excerpt: (string) ($request->input('excerpt') ?? ''),
                    tldr: (string) ($request->input('tldr_summary') ?? ''),
                    seoTitle: (string) ($request->input('seo_title') ?? ''),
                    seoDescription: (string) ($request->input('seo_description') ?? ''),
                    provider: $provider,
                ),
                'translate_create' => $this->handleTranslateAndCreateDraft($request, $user, $title, $content, $lang, $targetLang, $provider),
                default => throw new InvalidArgumentException('Desteklenmeyen AI işlemi. Geçerli işlemler: seo, tldr, faq, translate, translate_create.'),
            };

            return Response::json(array_merge(['ok' => true, 'action' => $action], $result))->withNoCache();
        } catch (AuthorizationException $e) {
            return Response::json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], HttpStatus::FORBIDDEN)->withNoCache();
        } catch (SafetyDisabledException $e) {
            return SafetyFlags::responseForException($e, true);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return Response::json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], HttpStatus::UNPROCESSABLE_ENTITY)->withNoCache();
        }
    }

    /**
     * Translates a post and creates a linked draft sibling in `posts` (`translate_from`).
     *
     * @return array<string, mixed>
     */
    private function handleTranslateAndCreateDraft(
        Request $request,
        User $user,
        string $title,
        string $content,
        string $sourceLang,
        string $targetLang,
        ?AiProvider $provider,
    ): array {
        $sourcePostId = (int) ($request->input('post_id') ?? 0);
        $sourcePost = $sourcePostId > 0 ? $this->posts->findById($sourcePostId) : null;

        if ($sourcePostId > 0 && $sourcePost === null) {
            throw new InvalidArgumentException('Kaynak içerik bulunamadı.');
        }

        $canEditSource = false;
        if ($sourcePost !== null) {
            $this->policy->assertCan($user, 'post.view', $sourcePost);

            $targetGid = !empty($sourcePost['translation_group_id'])
                ? (int) $sourcePost['translation_group_id']
                : (int) $sourcePost['id'];

            $siblings = $this->posts->findTranslationGroupSiblings($targetGid);
            foreach ($siblings as $sibling) {
                $this->policy->assertCan($user, 'post.view', $sibling);
            }

            if (empty($sourcePost['translation_group_id'])) {
                $this->policy->assertCan($user, 'post.edit', $sourcePost);
                $canEditSource = true;
            }
        }

        $postType = PostType::fromString((string) ($request->input('type') ?? ($sourcePost['type'] ?? 'post')));
        $this->policy->assertCan($user, 'post.create', $postType->value);

        $translated = $this->ai->translatePost(
            title: $title !== '' ? $title : (string) ($sourcePost['title'] ?? ''),
            content: $content !== '' ? $content : (string) ($sourcePost['content'] ?? ''),
            sourceLang: $sourceLang,
            targetLang: $targetLang,
            excerpt: (string) ($request->input('excerpt') ?? ($sourcePost['excerpt'] ?? '')),
            tldr: (string) ($request->input('tldr_summary') ?? ($sourcePost['tldr_summary'] ?? '')),
            seoTitle: (string) ($request->input('seo_title') ?? ($sourcePost['seo_title'] ?? '')),
            seoDescription: (string) ($request->input('seo_description') ?? ($sourcePost['seo_description'] ?? '')),
            provider: $provider,
        );

        $contentFormat = (string) ($request->input('content_format') ?? ($sourcePost['content_format'] ?? 'markdown'));

        $newId = $this->posts->create([
            'type' => $postType->value,
            'status' => PostStatus::DRAFT->value,
            'lang' => $translated['target_lang'],
            'slug' => $translated['slug'],
            'title' => $translated['title'],
            'content' => $translated['content'],
            'content_format' => $contentFormat,
            'excerpt' => $translated['excerpt'],
            'tldr_summary' => $translated['tldr_summary'],
            'seo_title' => $translated['seo_title'],
            'seo_description' => $translated['seo_description'],
            'translate_from' => $sourcePostId > 0 ? $sourcePostId : null,
            'can_edit_source' => $canEditSource,
            'featured_image_id' => $sourcePost['featured_image_id'] ?? null,
        ], $user->id);

        $translated['created_post_id'] = $newId;
        $translated['edit_url'] = $this->config->adminPath . '/' . $postType->routeSegment() . '/' . $newId . '/edit';

        return $translated;
    }
}
