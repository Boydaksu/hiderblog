<?php

declare(strict_types=1);

namespace Core\Modules;

use Core\Config;
use Core\Database;
use Throwable;

/**
 * Single source of truth for which optional features are switched on.
 *
 * Precedence:
 *  1. Availability (release-excluded frozen modules without code are always off)
 *  2. Explicit config.php override (`modules.<id>` locks UI toggle)
 *  3. Database setting (`module_enabled_<id>` via SettingsAdminController)
 *  4. Tier default (`optional` => true, `frozen` => false)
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
        'contact' => ['label' => 'İletişim Formu & Gelen Kutusu', 'tier' => self::TIER_OPTIONAL, 'admin_prefixes' => ['/contact'], 'release_excluded' => false, 'probe_class' => null],
        'reactions' => ['label' => 'Okuyucu Tepkileri & Paylaşım', 'tier' => self::TIER_OPTIONAL, 'admin_prefixes' => ['/reactions'], 'release_excluded' => false, 'probe_class' => null],
        'code_embeds' => ['label' => 'Kod Vurgulama, Lightbox & Gömüler', 'tier' => self::TIER_OPTIONAL, 'admin_prefixes' => [], 'release_excluded' => false, 'probe_class' => null],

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

    /** @var array<string, bool>|null */
    private ?array $dbOverrides = null;

    public function __construct(
        private readonly Config $config,
        private readonly ?Database $db = null,
    ) {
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

        // A frozen module whose code is not shipped (release ZIP) cannot be switched on.
        if (!$this->isAvailable($id)) {
            return $this->resolved[$id] = false;
        }

        if ($this->config->has('modules.' . $id)) {
            return $this->resolved[$id] = $this->config->bool('modules.' . $id);
        }

        $overrides = $this->loadDbOverrides();
        if (array_key_exists($id, $overrides)) {
            return $this->resolved[$id] = $overrides[$id];
        }

        return $this->resolved[$id] = ($def['tier'] === self::TIER_OPTIONAL);
    }

    public function isAvailable(string $id): bool
    {
        $def = self::MODULES[$id] ?? throw new \InvalidArgumentException(sprintf('Unknown module "%s".', $id));

        return $def['probe_class'] === null || class_exists($def['probe_class']);
    }

    public function isConfigLocked(string $id): bool
    {
        if (!isset(self::MODULES[$id])) {
            throw new \InvalidArgumentException(sprintf('Unknown module "%s".', $id));
        }

        return $this->config->has('modules.' . $id);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        if (!isset(self::MODULES[$id])) {
            throw new \InvalidArgumentException(sprintf('Unknown module "%s".', $id));
        }
        if (!$this->isAvailable($id)) {
            throw new \RuntimeException(sprintf('"%s" modülü bu kurulumda yüklü değil.', self::MODULES[$id]['label']));
        }
        if ($this->isConfigLocked($id)) {
            throw new \RuntimeException(sprintf('"%s" modülü config.php üzerinden kilitlenmiş.', self::MODULES[$id]['label']));
        }
        if ($this->db === null) {
            throw new \RuntimeException('Modül durumunu kaydetmek için veritabanı bağlantısı gerekli.');
        }

        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'module_enabled_' . $id,
                'setting_value' => $enabled ? '1' : '0',
                'autoload' => 1,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );

        unset($this->resolved[$id]);
        if ($this->dbOverrides !== null) {
            $this->dbOverrides[$id] = $enabled;
        }
    }

    /**
     * Checks whether a sub-path under `admin_path` (e.g. `/plugins`, `/ai/generate`) belongs to an enabled module.
     * Paths that do not match any module prefix belong to core and are always enabled.
     */
    public function adminPathEnabled(string $adminRelativePath): bool
    {
        foreach (self::MODULES as $id => $def) {
            foreach ($def['admin_prefixes'] as $prefix) {
                if (
                    $adminRelativePath === $prefix
                    || str_starts_with($adminRelativePath, $prefix . '/')
                    || (str_ends_with($prefix, '-') && str_starts_with($adminRelativePath, $prefix))
                ) {
                    return $this->enabled($id);
                }
            }
        }

        return true;
    }

    /**
     * @return array<string, array{label: string, tier: string, enabled: bool, release_excluded: bool, available: bool, config_locked: bool}>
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
                'available' => $this->isAvailable($id),
                'config_locked' => $this->isConfigLocked($id),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, bool>
     */
    private function loadDbOverrides(): array
    {
        if ($this->dbOverrides !== null) {
            return $this->dbOverrides;
        }

        $this->dbOverrides = [];
        if ($this->db === null) {
            return $this->dbOverrides;
        }

        try {
            $rows = $this->db->fetchAll(
                "SELECT setting_key, setting_value FROM settings WHERE setting_key LIKE 'module_enabled_%'"
            );
            foreach ($rows as $row) {
                $key = (string) ($row['setting_key'] ?? '');
                if (!str_starts_with($key, 'module_enabled_')) {
                    continue;
                }
                $id = substr($key, strlen('module_enabled_'));
                if (isset(self::MODULES[$id])) {
                    $this->dbOverrides[$id] = ((string) ($row['setting_value'] ?? '0')) === '1';
                }
            }
        } catch (Throwable) {
            // Fresh install or test DB without settings table yet
        }

        return $this->dbOverrides;
    }
}
