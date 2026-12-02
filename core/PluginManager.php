<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\DatabaseDriver;
use Core\Plugins\PluginManifest;
use Core\Security\AuditLogger;
use Core\Security\SafetyFlags;
use Core\Support\FilesystemProbe;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Trusted In-Process Plugin Loader & Panic Shield Recovery Engine (ST95 R01.07 / SEC-15).
 *
 * Security & Execution Model:
 *  - Plugins run as TRUSTED IN-PROCESS PHP CODE (NOT an OS, container, or PHP sandbox).
 *    Cryptographic package signing is deferred to R07; until then `safety.allow_unverified_plugins` stays FALSE.
 *  - Pre-boot Safe Mode (`SafetyFlags::ALLOW_UNVERIFIED_PLUGINS === false`, `storage/.safe_mode`, or `HIDERBLOG_SAFE_MODE=1`)
 *    prevents any plugin code from executing before bootstrap.
 *  - Provides SHA-256 entry integrity drift detection, transactional activation rollback, boot time-budget enforcement,
 *    and shutdown fatal recovery tracking the currently booting plugin slug (`storage/disabled_plugins.json` + `panic.log`).
 */
final class PluginManager
{
    public private(set) string $pluginsDir;

    public private(set) string $disabledFilePath;

    public private(set) string $panicLogPath;

    public private(set) string $safeModeFlagPath;

    public private(set) string $hashRegistryPath;

    /** @var list<string> Slugs loaded cleanly during the current request */
    public private(set) array $loadedPlugins = [];

    public bool $hasPanicAlerts {
        get => $this->panicAlerts() !== [];
    }

    private bool $fatalHookRegistered = false;

    private ?string $currentlyBootingSlug = null;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly ?AuditLogger $audit = null,
    ) {
        $this->pluginsDir = rtrim(
            str_replace('\\', '/', $config->string('paths.plugins', $config->basePath . '/plugins')),
            '/',
        );
        $storageRoot = rtrim(
            str_replace('\\', '/', $config->string('paths.storage', $config->basePath . '/storage')),
            '/',
        );
        $this->disabledFilePath = $storageRoot . '/disabled_plugins.json';
        $this->panicLogPath = $storageRoot . '/logs/panic.log';
        $this->safeModeFlagPath = $storageRoot . '/.safe_mode';
        $this->hashRegistryPath = $storageRoot . '/.plugin_hashes.json';
    }

    /**
     * Discovers all valid plugin manifests under plugins/*.
     *
     * @return array<string, PluginManifest>
     */
    public function discover(): array
    {
        if (!is_dir($this->pluginsDir)) {
            return [];
        }

        $manifests = [];
        $entries = @scandir($this->pluginsDir) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $dir = $this->pluginsDir . '/' . $entry;
            if (!is_dir($dir)) {
                continue;
            }
            $manifest = PluginManifest::fromDirectory($entry, $dir);
            if ($manifest !== null) {
                $manifests[$manifest->slug] = $manifest;
            }
        }

        ksort($manifests);

        return $manifests;
    }

    public function isEmergencySafeModeEnabled(): bool
    {
        if (is_file($this->safeModeFlagPath)) {
            return true;
        }

        $envVal = getenv('HIDERBLOG_SAFE_MODE');
        if ($envVal === '1' || $envVal === 'true') {
            return true;
        }

        return in_array((string) ($_SERVER['HIDERBLOG_SAFE_MODE'] ?? ''), ['1', 'true'], true);
    }

    public function enableEmergencySafeMode(): void
    {
        $dir = dirname($this->safeModeFlagPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents($this->safeModeFlagPath, gmdate('c'), LOCK_EX);
        @chmod($this->safeModeFlagPath, 0640);
    }

    public function disableEmergencySafeMode(): void
    {
        if (is_file($this->safeModeFlagPath)) {
            @unlink($this->safeModeFlagPath);
        }
    }

    public function isSafeModeActive(): bool
    {
        return !SafetyFlags::fromConfig($this->config)->unverifiedPluginsAllowed()
            || $this->isEmergencySafeModeEnabled();
    }

    /**
     * Returns active plugin slugs persisted in the settings table.
     *
     * @return list<string>
     */
    public function activeSlugs(): array
    {
        try {
            $raw = $this->db->table('settings')
                ->where('setting_key', 'active_plugins')
                ->value('setting_value');
            if (!is_string($raw) || $raw === '') {
                return [];
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                return [];
            }
            return array_values(array_unique(array_filter($decoded, 'is_string')));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Activates a trusted plugin with manifest hash verification, migration execution,
     * optional dry-run boot verification, and automatic rollback + quarantine on failure.
     *
     * @return array{ok: bool, rolled_back?: bool, blocked?: bool, http_status?: int, error?: string}
     */
    public function activate(string $slug, ?App $app = null): array
    {
        if ($this->isSafeModeActive()) {
            return [
                'ok' => false,
                'blocked' => true,
                'http_status' => 403,
                'error' => SafetyFlags::fromConfig($this->config)
                    ->exceptionFor(SafetyFlags::ALLOW_UNVERIFIED_PLUGINS, 'Eklenti etkinleştirme duraklatıldı.')
                    ->getMessage(),
            ];
        }

        $manifests = $this->discover();
        if (!isset($manifests[$slug])) {
            return ['ok' => false, 'error' => 'Eklenti bulunamadı veya plugin.json geçersiz.'];
        }

        $manifest = $manifests[$slug];
        if (!$manifest->isPhpCompatible()) {
            return [
                'ok' => false,
                'error' => sprintf('Bu eklenti minimum PHP %s gerektirir (mevcut: %s).', $manifest->minPhp, PHP_VERSION),
            ];
        }

        $entryPath = $manifest->entryPath();
        if (!FilesystemProbe::isReadableFile($entryPath)) {
            return ['ok' => false, 'error' => sprintf('Eklenti giriş dosyası (%s) bulunamadı.', $manifest->entryFile)];
        }

        $actualHash = @hash_file('sha256', $entryPath);
        if (!is_string($actualHash)) {
            return ['ok' => false, 'error' => 'Eklenti giriş dosyası bütünlük özeti hesaplanamadı.'];
        }

        if ($manifest->sha256 !== null && !hash_equals($manifest->sha256, $actualHash)) {
            return [
                'ok' => false,
                'rolled_back' => true,
                'error' => 'Eklenti giriş dosyası plugin.json içindeki SHA-256 özetiyle eşleşmiyor.',
            ];
        }

        $previousActive = $this->activeSlugs();
        $migKey = 'plugin_migrated_' . $slug;
        $hadMigratedBefore = $this->db->table('settings')->where('setting_key', $migKey)->exists();

        try {
            $performDbStep = function () use ($slug, $manifest, $actualHash, $previousActive, $migKey, $hadMigratedBefore): void {
                if ($manifest->hasMigrations && !$hadMigratedBefore) {
                    $sql = @file_get_contents($manifest->migrationsPath());
                    if (is_string($sql) && trim($sql) !== '') {
                        $this->db->runSqlScript($sql);
                    }
                    $this->db->table('settings')->upsert(
                        ['setting_key' => $migKey, 'setting_value' => $manifest->version, 'autoload' => 0],
                        ['setting_key'],
                        ['setting_value', 'autoload'],
                    );
                }

                $this->db->table('settings')->upsert(
                    ['setting_key' => 'plugin_hash_' . $slug, 'setting_value' => $actualHash, 'autoload' => 0],
                    ['setting_key'],
                    ['setting_value', 'autoload'],
                );
                $this->recordEntryBaselineHash($slug, $actualHash);

                $nextActive = $previousActive;
                if (!in_array($slug, $nextActive, true)) {
                    $nextActive[] = $slug;
                }
                $this->saveActiveSlugs($nextActive);
            };

            if ($this->db->driver === DatabaseDriver::SQLITE) {
                $this->db->transaction(static function () use ($performDbStep): void {
                    $performDbStep();
                });
            } else {
                $performDbStep();
            }

            if ($app !== null) {
                $this->currentlyBootingSlug = $slug;
                try {
                    $this->requirePluginEntry($entryPath, $app, $manifest);
                } finally {
                    $this->currentlyBootingSlug = null;
                }
            }
        } catch (Throwable $e) {
            // Compensating rollback ensures failed migrations or bootstrap exceptions leave clean DB state
            try {
                $this->saveActiveSlugs($previousActive);
                if (!$hadMigratedBefore) {
                    $this->db->execute('DELETE FROM settings WHERE setting_key = ?', [$migKey]);
                }
                $this->db->execute('DELETE FROM settings WHERE setting_key = ?', ['plugin_hash_' . $slug]);
                $this->removeEntryBaselineHash($slug);
            } catch (Throwable) {
                // Best-effort DB rollback; quarantine below guarantees next boot safety.
            }

            $this->isolatePlugin(
                slug: $slug,
                message: 'Activation rollback (' . $e::class . '): ' . $e->getMessage(),
                file: $e->getFile(),
                line: $e->getLine(),
                auditAction: 'plugin.activation_rolled_back',
            );

            return [
                'ok' => false,
                'rolled_back' => true,
                'error' => 'Eklenti aktivasyonu geri alındı: ' . $e->getMessage(),
            ];
        }

        $this->dismissPanicAlert($slug);
        Event::dispatch('plugin.activated', $manifest);

        return ['ok' => true];
    }

    public function deactivate(string $slug): bool
    {
        $active = $this->activeSlugs();
        if (!in_array($slug, $active, true)) {
            return false;
        }

        $updated = array_values(array_filter($active, static fn(string $s): bool => $s !== $slug));
        $this->saveActiveSlugs($updated);
        Event::dispatch('plugin.deactivated', $slug);

        return true;
    }

    /**
     * Loads all active, non-quarantined trusted-PHP plugins with integrity, budget, and fatal recovery.
     */
    public function bootPlugins(App $app): void
    {
        if (!$this->fatalHookRegistered) {
            $this->fatalHookRegistered = true;
            $app->onFatalError(function (array $error): void {
                $file = (string) ($error['file'] ?? '');
                $slug = $this->currentlyBootingSlug ?? $this->detectPluginFromFile($file);
                if ($slug !== null) {
                    $this->isolatePlugin(
                        slug: $slug,
                        message: 'Fatal recovery: ' . (string) ($error['message'] ?? 'Fatal error'),
                        file: $file,
                        line: (int) ($error['line'] ?? 0),
                    );
                }
            });
        }

        if ($this->isSafeModeActive()) {
            return;
        }

        Event::setOwnerExceptionHandler(function (string $slug, Throwable $e, string $hook): void {
            $this->isolatePlugin(
                slug: $slug,
                message: sprintf('Runtime hook exception (%s): %s: %s', $hook, $e::class, $e->getMessage()),
                file: $e->getFile(),
                line: $e->getLine(),
            );
        });

        $active = $this->activeSlugs();
        if ($active === []) {
            return;
        }

        $manifests = $this->discover();
        $quarantined = $this->panicAlerts();
        $bootTimeoutMs = max(50, $this->config->int('security.plugin_boot_timeout_ms', 2000));

        foreach ($active as $slug) {
            if (isset($quarantined[$slug]) || !isset($manifests[$slug])) {
                continue;
            }

            $manifest = $manifests[$slug];
            $entryPath = $manifest->entryPath();
            if (!$manifest->isPhpCompatible() || !FilesystemProbe::isReadableFile($entryPath)) {
                continue;
            }

            $dbHashError = false;
            $dbHash = $this->storedEntryHash($slug, $dbHashError);
            $registryHash = $this->readBaselineHash($slug);
            $expectedHash = $dbHash ?? $registryHash ?? $manifest->sha256;
            $actualHash = @hash_file('sha256', $entryPath);

            if ($dbHashError) {
                $this->isolatePlugin(
                    slug: $slug,
                    message: 'Integrity baseline read error: plugin execution halted fail-closed',
                    file: $entryPath,
                    line: 0,
                );
                continue;
            }

            if (
                !is_string($actualHash)
                || ($expectedHash !== null && !hash_equals($expectedHash, $actualHash))
                || ($dbHash !== null && !hash_equals($dbHash, $actualHash))
                || ($registryHash !== null && !hash_equals($registryHash, $actualHash))
                || ($manifest->sha256 !== null && !hash_equals($manifest->sha256, $actualHash))
            ) {
                $this->isolatePlugin(
                    slug: $slug,
                    message: 'Integrity mismatch: plugin entry hash changed after activation',
                    file: $entryPath,
                    line: 0,
                );
                continue;
            }

            $this->currentlyBootingSlug = $slug;
            $startedNs = hrtime(true);
            try {
                $this->requirePluginEntry($entryPath, $app, $manifest);
                $elapsedMs = (hrtime(true) - $startedNs) / 1_000_000;
                if ($elapsedMs > $bootTimeoutMs) {
                    throw new RuntimeException(sprintf(
                        'Plugin boot budget exceeded (%.1fms > %dms).',
                        $elapsedMs,
                        $bootTimeoutMs,
                    ));
                }
                $this->loadedPlugins[] = $slug;
            } catch (Throwable $e) {
                $this->isolatePlugin(
                    slug: $slug,
                    message: $e::class . ': ' . $e->getMessage(),
                    file: $e->getFile(),
                    line: $e->getLine(),
                );
            } finally {
                $this->currentlyBootingSlug = null;
            }
        }
    }

    /**
     * Panic Shield: logs error to storage/logs/panic.log, writes quarantine entry in
     * storage/disabled_plugins.json, marks plugin inactive in DB, and records audit event.
     */
    public function isolatePlugin(
        string $slug,
        string $message,
        string $file = '',
        int $line = 0,
        string $auditAction = 'plugin.isolated',
    ): void {
        $now = gmdate('c');

        // 1. Write structured entry to storage/logs/panic.log
        $logDir = dirname($this->panicLogPath);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $logLine = json_encode([
            'timestamp' => $now,
            'plugin' => $slug,
            'message' => $message,
            'file' => $file,
            'line' => $line,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($logLine)) {
            @file_put_contents($this->panicLogPath, $logLine . PHP_EOL, FILE_APPEND | LOCK_EX);
        }

        // 2. Quarantine plugin in storage/disabled_plugins.json (works even if DB is down)
        $disabled = $this->readDisabledFile();
        $disabled[$slug] = [
            'slug' => $slug,
            'reason' => $message,
            'file' => $file,
            'line' => $line,
            'isolated_at' => $now,
        ];
        $this->writeDisabledFile($disabled);

        // 3. Deactivate plugin in DB settings
        try {
            $active = $this->activeSlugs();
            if (in_array($slug, $active, true)) {
                $this->saveActiveSlugs(array_values(array_filter($active, static fn(string $s): bool => $s !== $slug)));
            }
        } catch (Throwable) {
            // File quarantine already protects subsequent requests.
        }

        $this->audit?->record(null, $auditAction, 'plugin', null, [
            'slug' => $slug,
            'reason' => $message,
            'file' => $file,
            'line' => $line,
        ], '127.0.0.1');

        Event::dispatch('plugin.isolated', $slug, $message);
    }

    private function storedEntryHash(string $slug, bool &$readError = false): ?string
    {
        $readError = false;
        try {
            $val = $this->db->table('settings')
                ->where('setting_key', 'plugin_hash_' . $slug)
                ->value('setting_value');

            return is_string($val) && preg_match('/^[a-f0-9]{64}$/', $val) === 1 ? $val : null;
        } catch (Throwable) {
            $readError = true;
            return null;
        }
    }

    private function readBaselineHash(string $slug): ?string
    {
        if (!FilesystemProbe::isReadableFile($this->hashRegistryPath)) {
            return null;
        }

        $raw = @file_get_contents($this->hashRegistryPath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return null;
        }

        $hash = $decoded[$slug] ?? null;

        return is_string($hash) && preg_match('/^[a-f0-9]{64}$/', $hash) === 1 ? $hash : null;
    }

    private function recordEntryBaselineHash(string $slug, string $sha256): void
    {
        $map = [];
        if (FilesystemProbe::isReadableFile($this->hashRegistryPath)) {
            $decoded = json_decode((string) @file_get_contents($this->hashRegistryPath), true);
            if (is_array($decoded)) {
                $map = $decoded;
            }
        }
        $map[$slug] = $sha256;
        $dir = dirname($this->hashRegistryPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $encoded = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            @file_put_contents($this->hashRegistryPath, $encoded, LOCK_EX);
            @chmod($this->hashRegistryPath, 0600);
        }
    }

    private function removeEntryBaselineHash(string $slug): void
    {
        if (!is_file($this->hashRegistryPath)) {
            return;
        }
        $decoded = json_decode((string) @file_get_contents($this->hashRegistryPath), true);
        if (!is_array($decoded) || !isset($decoded[$slug])) {
            return;
        }
        unset($decoded[$slug]);
        if ($decoded === []) {
            @unlink($this->hashRegistryPath);
            return;
        }
        $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            @file_put_contents($this->hashRegistryPath, $encoded, LOCK_EX);
            @chmod($this->hashRegistryPath, 0600);
        }
    }

    /**
     * Detects whether a PHP error file path belongs to a plugin directory (/plugins/{slug}/...).
     */
    public function detectPluginFromFile(string $filePath): ?string
    {
        $normFile = str_replace('\\', '/', $filePath);
        $normPlugins = rtrim(str_replace('\\', '/', $this->pluginsDir), '/') . '/';

        if (str_starts_with($normFile, $normPlugins)) {
            $rest = substr($normFile, strlen($normPlugins));
            $parts = explode('/', $rest);
            $slug = $parts[0] ?? '';
            return preg_match('/^[a-z0-9][a-z0-9\-_]{0,63}$/', $slug) === 1 ? $slug : null;
        }

        if (preg_match('#/plugins/([a-z0-9][a-z0-9\-_]{0,63})/#i', $normFile, $m) === 1) {
            return strtolower($m[1]);
        }

        return null;
    }

    /**
     * Returns all Panic Shield quarantined plugins awaiting admin review.
     *
     * @return array<string, array{slug: string, reason: string, file: string, line: int, isolated_at: string}>
     */
    public function panicAlerts(): array
    {
        return $this->readDisabledFile();
    }

    public function dismissPanicAlert(string $slug): void
    {
        $disabled = $this->readDisabledFile();
        if (!isset($disabled[$slug])) {
            return;
        }

        unset($disabled[$slug]);
        if ($disabled === []) {
            if (is_file($this->disabledFilePath)) {
                @unlink($this->disabledFilePath);
            }
            return;
        }

        $this->writeDisabledFile($disabled);
    }

    /**
     * Executes plugin bootstrap in a clean lexical scope so plugins cannot mutate PluginManager internals.
     */
    private function requirePluginEntry(string $entryFile, App $app, PluginManifest $manifest): void
    {
        Event::setCurrentOwner($manifest->slug);
        try {
            (static function (string $__file, App $app, PluginManifest $plugin): void {
                $result = require $__file;
                if (is_callable($result)) {
                    $result($app, $plugin);
                }
            })($entryFile, $app, $manifest);
        } finally {
            Event::setCurrentOwner(null);
        }
    }

    /**
     * @param list<string> $slugs
     */
    private function saveActiveSlugs(array $slugs): void
    {
        $this->db->table('settings')->upsert(
            [
                'setting_key' => 'active_plugins',
                'setting_value' => json_encode(array_values(array_unique($slugs))) ?: '[]',
                'autoload' => 1,
            ],
            ['setting_key'],
            ['setting_value', 'autoload'],
        );
    }

    /**
     * @return array<string, array{slug: string, reason: string, file: string, line: int, isolated_at: string}>
     */
    private function readDisabledFile(): array
    {
        if (!FilesystemProbe::isReadableFile($this->disabledFilePath)) {
            return [];
        }

        $raw = @file_get_contents($this->disabledFilePath);
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        /** @var array<string, array{slug: string, reason: string, file: string, line: int, isolated_at: string}> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, array{slug: string, reason: string, file: string, line: int, isolated_at: string}> $data
     */
    private function writeDisabledFile(array $data): void
    {
        $dir = dirname($this->disabledFilePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return;
        }

        $tmp = $this->disabledFilePath . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
            @rename($tmp, $this->disabledFilePath);
        }
    }
}
