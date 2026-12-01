<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Config;
use Core\Enums\HttpStatus;
use Core\Response;

/**
 * Centralized ST95 fail-closed safety gate registry.
 *
 * Every high-risk surface disabled during R00 stabilization defaults to FALSE
 * unless explicitly re-enabled after its owning security phase completes.
 */
final class SafetyFlags
{
    public const string CACHE_PUBLIC_MIRROR = 'cache.public_mirror';
    public const string ALLOW_UNSIGNED_UPDATES = 'safety.allow_unsigned_updates';
    public const string ALLOW_LOCKED_PRIVATE_EXPORTS = 'safety.allow_locked_private_exports';
    public const string ALLOW_RAW_HTML_PREVIEW = 'safety.allow_raw_html_preview';
    public const string ALLOW_OUTBOUND_HTTP = 'safety.allow_outbound_http';
    public const string ALLOW_UNVERIFIED_PLUGINS = 'safety.allow_unverified_plugins';
    public const string ALLOW_OUTBOUND_DISPATCHES = 'safety.allow_outbound_dispatches';

    public function __construct(
        private readonly ?Config $config = null,
    ) {}

    public static function fromConfig(?Config $config = null): self
    {
        return new self($config);
    }

    public function isEnabled(string $flag): bool
    {
        if (!array_key_exists($flag, self::definitions())) {
            return false;
        }

        return $this->config?->bool($flag, false) ?? false;
    }

    public function publicMirrorEnabled(): bool
    {
        return $this->isEnabled(self::CACHE_PUBLIC_MIRROR);
    }

    public function unsignedUpdatesAllowed(): bool
    {
        return $this->isEnabled(self::ALLOW_UNSIGNED_UPDATES);
    }

    public function lockedPrivateExportsAllowed(): bool
    {
        return $this->isEnabled(self::ALLOW_LOCKED_PRIVATE_EXPORTS);
    }

    public function rawHtmlPreviewAllowed(): bool
    {
        return $this->isEnabled(self::ALLOW_RAW_HTML_PREVIEW);
    }

    public function outboundHttpAllowed(): bool
    {
        return $this->isEnabled(self::ALLOW_OUTBOUND_HTTP);
    }

    public function unverifiedPluginsAllowed(): bool
    {
        return $this->isEnabled(self::ALLOW_UNVERIFIED_PLUGINS);
    }

    public function outboundDispatchesAllowed(): bool
    {
        return $this->isEnabled(self::ALLOW_OUTBOUND_DISPATCHES);
    }

    public function exceptionFor(string $flag, string $contextMessage = ''): SafetyDisabledException
    {
        $defs = self::definitions();
        $meta = $defs[$flag] ?? [
            'label' => $flag,
            'owner_phase' => 'R01.01',
            'requirements' => ['SEC-01'],
            'http_status' => HttpStatus::SERVICE_UNAVAILABLE,
            're_enable_condition' => 'İlgili güvenlik kontrolü tamamlanana kadar kapalıdır.',
        ];

        $prefix = $contextMessage !== '' ? rtrim($contextMessage) . ' ' : '';
        $message = sprintf(
            '%s[Güvenlik Kısıtı / %s] %s Yeniden açma koşulu: %s (%s).',
            $prefix,
            $meta['owner_phase'],
            $meta['label'],
            $meta['re_enable_condition'],
            implode(', ', $meta['requirements']),
        );

        return new SafetyDisabledException(
            message: $message,
            flag: $flag,
            ownerPhase: $meta['owner_phase'],
            reEnableCondition: $meta['re_enable_condition'],
            httpStatus: $meta['http_status'],
        );
    }

    public function blockedResponse(string $flag, bool $wantsJson, string $contextMessage = ''): Response
    {
        return self::responseForException($this->exceptionFor($flag, $contextMessage), $wantsJson);
    }

    public static function responseForException(SafetyDisabledException $ex, bool $wantsJson): Response
    {
        if ($wantsJson) {
            return Response::json($ex->toArray(), $ex->httpStatus)->withNoCache();
        }

        return Response::error($ex->httpStatus, $ex->getMessage(), false)->withNoCache();
    }

    /**
     * Returns full runtime & governance inventory for all fail-closed safety flags.
     *
     * @return list<array{
     *     flag: string,
     *     enabled: bool,
     *     fail_closed_default: false,
     *     http_status: int,
     *     owner_phase: string,
     *     requirements: list<string>,
     *     label: string,
     *     re_enable_condition: string,
     *     surfaces: list<string>
     * }>
     */
    public function inventory(): array
    {
        $out = [];
        foreach (self::definitions() as $flag => $meta) {
            $out[] = [
                'flag' => $flag,
                'enabled' => $this->isEnabled($flag),
                'fail_closed_default' => false,
                'http_status' => $meta['http_status']->value,
                'owner_phase' => $meta['owner_phase'],
                'requirements' => $meta['requirements'],
                'label' => $meta['label'],
                're_enable_condition' => $meta['re_enable_condition'],
                'surfaces' => $meta['surfaces'],
            ];
        }

        return $out;
    }

    /**
     * @return array<string, array{
     *     label: string,
     *     owner_phase: string,
     *     requirements: list<string>,
     *     http_status: HttpStatus,
     *     re_enable_condition: string,
     *     surfaces: list<string>
     * }>
     */
    private static function definitions(): array
    {
        return [
            self::CACHE_PUBLIC_MIRROR => [
                'label' => 'public/cache/pages statik HTML aynası PHP yetki/kilitleme katmanını baypas edebildiği için devre dışı bırakıldı.',
                'owner_phase' => 'R01.08',
                'requirements' => ['SEC-13', 'PERF-05'],
                'http_status' => HttpStatus::SERVICE_UNAVAILABLE,
                're_enable_condition' => 'Cache key partitioning (device/session/paywall) ve Apache/LiteSpeed public mirror doğrulaması tamamlandığında açılır',
                'surfaces' => [
                    'core/Cache.php::storePage',
                    'public/.htaccess',
                ],
            ],
            self::ALLOW_UNSIGNED_UPDATES => [
                'label' => 'İmzasız tek tık çekirdek güncellemesi (Ed25519 imza doğrulaması yokken) güvenlik nedeniyle devre dışı bırakıldı.',
                'owner_phase' => 'R02.04',
                'requirements' => ['SEC-08'],
                'http_status' => HttpStatus::SERVICE_UNAVAILABLE,
                're_enable_condition' => 'Ed25519 manifest imza doğrulaması ve zorunlu SHA-256 doğrulaması uygulandığında açılır',
                'surfaces' => [
                    'core/Updater.php::performUpdate',
                    'core/Controllers/Admin/UpdaterAdminController.php::apply',
                ],
            ],
            self::ALLOW_LOCKED_PRIVATE_EXPORTS => [
                'label' => 'Korumalı/kilitli içerikler için önbellekli Markdown ve doğrulanmamış API kilit atlatma çıktıları geçici olarak kapatıldı.',
                'owner_phase' => 'R01.03',
                'requirements' => ['SEC-03', 'SEC-11', 'SEC-13'],
                'http_status' => HttpStatus::FORBIDDEN,
                're_enable_condition' => 'Tek ContentAccessPolicy (HTML, Markdown, Feed, API ortak) ve Cache-Control: private/no-store zorunluluğu tamamlandığında açılır',
                'surfaces' => [
                    'core/Controllers/FrontController.php::single',
                    'core/Controllers/SeoController.php::postMarkdown',
                    'core/Controllers/SeoController.php::postMarkdownDefaultLang',
                    'core/Controllers/Api/ApiV1Controller.php::showPost',
                    'core/Controllers/Api/ApiV1Controller.php::showPostBySlug',
                    'core/Seo/FeedGenerator.php::fetchPublishedPosts',
                ],
            ],
            self::ALLOW_RAW_HTML_PREVIEW => [
                'label' => 'Sunucu tarafı HTML allowlist temizleyicisi eklenene kadar ham HTML canlı önizlemesi devre dışı bırakıldı.',
                'owner_phase' => 'R01.01',
                'requirements' => ['SEC-01'],
                'http_status' => HttpStatus::FORBIDDEN,
                're_enable_condition' => 'HTML allowlist sanitizer tüm public/admin/preview hatlarına uygulandığında (safety.allow_raw_html_preview=true) açılır',
                'surfaces' => [
                    'core/Controllers/Admin/PostController.php::preview',
                ],
            ],
            self::ALLOW_OUTBOUND_HTTP => [
                'label' => 'Merkezi SSRF korumalı SafeHttpClient eklenene kadar doğrudan dış HTTP istekleri geçici olarak kapatıldı.',
                'owner_phase' => 'R01.04',
                'requirements' => ['SEC-04'],
                'http_status' => HttpStatus::SERVICE_UNAVAILABLE,
                're_enable_condition' => 'DNS pinning, özel IP/link-local/metadata bloklama ve yönlendirme doğrulamalı SafeHttpClient devreye alındığında açılır',
                'surfaces' => [
                    'core/Seo/BrokenLinkChecker.php::probeUrl',
                    'core/Controllers/Admin/SeoAdminController.php::scanBrokenLinks',
                    'modules/wp_importer/WpWxrImporter.php::downloadRemoteImage',
                    'core/Media/S3StorageClient.php::sendHttp',
                    'core/Controllers/Admin/MediaController.php::testStorage',
                    'core/Controllers/Admin/MediaController.php::offloadLocal',
                    'modules/ai_assistant/AiHttpClient.php::postJson',
                    'core/Controllers/Admin/AiAdminController.php::testConnection',
                    'core/Controllers/Admin/AiAdminController.php::generate',
                    'core/Updater.php::checkForUpdates',
                    'core/Controllers/Admin/UpdaterAdminController.php::check',
                    'core/Content/CommentEngine.php::verifyTurnstile',
                ],
            ],
            self::ALLOW_UNVERIFIED_PLUGINS => [
                'label' => 'Eklenti izin sınırı ve güvenli yaşam döngüsü uygulanana kadar üçüncü parti eklenti çalıştırma (Safe Mode) kapatıldı.',
                'owner_phase' => 'R01.07',
                'requirements' => ['SEC-15'],
                'http_status' => HttpStatus::FORBIDDEN,
                're_enable_condition' => 'Eklenti yetki bildirimi, dosya bütünlüğü ve güvenli mod yaşam döngüsü tamamlandığında açılır',
                'surfaces' => [
                    'core/PluginManager.php::bootPlugins',
                    'core/PluginManager.php::activate',
                    'core/Controllers/Admin/PluginAdminController.php::activate',
                ],
            ],
            self::ALLOW_OUTBOUND_DISPATCHES => [
                'label' => 'Otomatik dış bildirimler (Webhook, IndexNow, toplu/test e-posta gönderimi) güvenli istemci ve kuyruk politikası gelene kadar duraklatıldı.',
                'owner_phase' => 'R02.01',
                'requirements' => ['SEC-12', 'PUB-05'],
                'http_status' => HttpStatus::SERVICE_UNAVAILABLE,
                're_enable_condition' => 'SafeHttpClient ve güvenli kuyruk teslimat politikası (imzalı webhook + güvenli SMTP/API) doğrulandığında açılır',
                'surfaces' => [
                    'modules/webhooks/WebhookDispatcher.php::flushQueue',
                    'modules/webhooks/WebhookDispatcher.php::sendTest',
                    'core/Controllers/Admin/WebhookAdminController.php::test',
                    'core/SeoEngine.php::pingIndexNow',
                    'modules/newsletter/MailTransport.php::send',
                    'modules/newsletter/NewsletterManager.php::processQueueBatch',
                    'modules/newsletter/NewsletterManager.php::sendTestEmail',
                    'core/Controllers/Admin/NewsletterAdminController.php::processBatch',
                    'core/Controllers/Admin/NewsletterAdminController.php::sendTest',
                    'core/Cron.php::process_mail_queue',
                    'core/Cron.php::check_broken_external_links',
                ],
            ],
        ];
    }
}
