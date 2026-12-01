<?php

declare(strict_types=1);

namespace Core\Modules;

use Core\Config;

/**
 * Single source of truth for which optional features are switched on.
 *
 * Tiers:
 *  - optional: shipped and enabled by default, can be switched off with `modules.<id> => false`.
 *  - frozen:   code is kept but disabled by default (no routes, hooks, cron work or admin UI).
 *              Can be re-enabled for development with `modules.<id> => true`; modules marked
 *              `release_excluded` are also left out of the production ZIP, so enabling them on a
 *              release install has no effect (the registry reports them as unavailable).
 *
 * Anything not listed here is core and always on.
 */
final class ModuleRegistry
{
    public const string TIER_OPTIONAL = 'optional';
    public const string TIER_FROZEN = 'frozen';

    /**
     * @var array<string, array{label: string, tier: string, admin_prefixes: list<string>, release_excluded: bool, probe_class: ?string}>
     */
    private const array MODULES = [
        // --- optional (on by default) ---
        'ads' => ['label' => 'Reklam Yöneticisi', 'tier' => self::TIER_OPTIONAL, 'admin_prefixes' => ['/ads'], 'release_excluded' => false, 'probe_class' => null],
        'affiliate' => ['label' => 'Affiliate', 'tier' => self::TIER_OPTIONAL, 'admin_prefixes' => ['/affiliate'], 'release_excluded' => false, 'probe_class' => null],
        'newsletter' => ['label' => 'E-Bülten', 'tier' => self::TIER_OPTIONAL, 'admin_prefixes' => ['/newsletter'], 'release_excluded' => false, 'probe_class' => null],
        'wp_import' => ['label' => 'WordPress İçe Aktarma', 'tier' => self::TIER_OPTIONAL, 'admin_prefixes' => ['/import'], 'release_excluded' => false, 'probe_class' => null],
        'analytics' => ['label' => 'Çerezsiz Analitik', 'tier' => self::TIER_OPTIONAL, 'admin_prefixes' => ['/analytics'], 'release_excluded' => false, 'probe_class' => null],

        // --- frozen (off by default) ---
        'ai' => ['label' => 'AI Asistanı', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/ai'], 'release_excluded' => true, 'probe_class' => \Modules\AiAssistant\AiAssistant::class],
        'api' => ['label' => 'REST API v1', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/api-tokens'], 'release_excluded' => true, 'probe_class' => \Core\Controllers\Api\ApiV1Controller::class],
        'webhooks' => ['label' => 'Webhook & Sosyal Dağıtım', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/webhooks'], 'release_excluded' => true, 'probe_class' => \Modules\Webhooks\WebhookDispatcher::class],
        'updater' => ['label' => 'Otomatik Güncelleyici', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/updates'], 'release_excluded' => true, 'probe_class' => \Core\Updater::class],
        'plugins' => ['label' => 'Eklenti Sistemi', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/plugins'], 'release_excluded' => false, 'probe_class' => null],
        'paywall' => ['label' => 'İçerik Kilidi (Paywall)', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/paywall'], 'release_excluded' => false, 'probe_class' => null],
        's3' => ['label' => 'S3/R2 Medya Offload', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/media/storage'], 'release_excluded' => false, 'probe_class' => null],
        'og_image' => ['label' => 'Dinamik OG Görseli', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/seo/og-'], 'release_excluded' => false, 'probe_class' => null],
        'speculation' => ['label' => 'Speculation Rules', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/seo/speculation-'], 'release_excluded' => false, 'probe_class' => null],
        'decay' => ['label' => 'İçerik Tazeliği Radarı', 'tier' => self::TIER_FROZEN, 'admin_prefixes' => ['/content-decay'], 'release_excluded' => false, 'probe_class' => null],
    ];

    /** @var array<string, bool> */
    private array $resolved = [];

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @throws \InvalidArgumentException for unknown module ids (catches typos at the call site)
     */
    public function enabled(string $id): bool
    {
        if (isset($this->resolved[$id])) {
            return $this->resolved[$id];
        }

        $def = self::MODULES[$id] ?? throw new \InvalidArgumentException(sprintf('Unknown module "%s".', $id));
        $default = $def['tier'] === self::TIER_OPTIONAL;
        $on = $this->config->bool('modules.' . $id, $default);

        // A frozen module whose code is not shipped (release ZIP) cannot be switched on.
        if ($on && $def['probe_class'] !== null && !class_exists($def['probe_class'])) {
            $on = false;
        }

        return $this->resolved[$id] = $on;
    }

    /**
     * Whether an admin-relative path (e.g. "/ai/settings") belongs to an enabled module.
     * Paths that no module claims are core and always allowed.
     */
    public function adminPathEnabled(string $relativePath): bool
    {
        $path = '/' . ltrim($relativePath, '/');
        foreach (self::MODULES as $id => $def) {
            foreach ($def['admin_prefixes'] as $prefix) {
                // "/ai" claims "/ai" and "/ai/..." but not "/aiso"; a prefix ending in "-" ("/seo/og-") is a stem.
                $matches = $path === $prefix
                    || str_starts_with($path, $prefix . '/')
                    || (str_ends_with($prefix, '-') && str_starts_with($path, $prefix));
                if ($matches) {
                    return $this->enabled($id);
                }
            }
        }

        return true;
    }

    /**
     * @return array<string, array{label: string, tier: string, enabled: bool, release_excluded: bool}>
     */
    public function all(): array
    {
        $out = [];
        foreach (self::MODULES as $id => $def) {
            $out[$id] = [
                'label' => $def['label'],
                'tier' => $def['tier'],
                'enabled' => $this->enabled($id),
                'release_excluded' => $def['release_excluded'],
            ];
        }

        return $out;
    }
}
