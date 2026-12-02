<?php

declare(strict_types=1);

namespace Core;

use Core\Database\Migrator;
use Core\Security\SafeHttpClient;
use Core\Security\SafeHttpException;
use Core\Security\SafetyFlags;
use Core\Security\SecretVault;
use Core\Support\FilesystemProbe;
use Core\Updater\ReleaseInfo;
use Core\Updater\UpdateResult;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Zero-dependency One-Click Self-Updater powered by GitHub Releases.
 *
 * Security & Reliability Guarantees:
 *  - Pure PHP cURL + ZipArchive (no exec(), no shell_exec(), no Composer)
 *  - Strict HTTPS trusted-host validation for GitHub Releases & assets
 *  - Optional SHA-256 package checksum verification (from asset digest or release notes)
 *  - Mandatory automatic pre-update full backup (.sql + uploads/ -> .zip) via BackupManager
 *  - Safe entry-by-entry ZIP extraction rejecting path traversal, symlinks, and zip bombs
 *  - Replaces ONLY core/ via atomic same-filesystem directory swap with automatic rollback;
 *    never modifies config.php, storage/, public/uploads/, themes/, or plugins/
 *  - Automatically refreshes Security core/ SHA-256 integrity baseline and purges HTML page cache
 */
final class Updater
{
    public const string DEFAULT_REPO = 'Boydaksu/hiderblog';

    public const int CHECK_CACHE_TTL_SECONDS = 21600; // 6 hours

    public const int MAX_PACKAGE_BYTES = 67_108_864; // 64 MB

    public const int MAX_EXTRACTED_FILES = 5000;

    private const string TOKEN_ENC_PREFIX = 'enc:v1:';

    /** @var list<string> */
    private const array REQUIRED_CORE_SENTINELS = [
        'App.php',
        'Autoloader.php',
        'Config.php',
        'Database.php',
        'Router.php',
    ];

    /** @var list<string> */
    private const array TRUSTED_HOSTS = [
        'github.com',
        'api.github.com',
        'codeload.github.com',
        'objects.githubusercontent.com',
        'release-assets.githubusercontent.com',
    ];

    public private(set) string $coreDir;

    public private(set) string $workDir;

    public private(set) string $lockFile;

    public private(set) string $currentVersion;

    public bool $isZipSupported {
        get => extension_loaded('zip') && class_exists(ZipArchive::class);
    }

    public bool $isCurlSupported {
        get => extension_loaded('curl') && function_exists('curl_init');
    }

    public bool $isCoreWritable {
        get => is_dir($this->coreDir)
            && is_writable($this->coreDir)
            && is_writable(dirname($this->coreDir));
    }

    /**
     * @var (callable(string, array<string, string>, ?string): array{status: int, body: string, error?: string})|null
     */
    private mixed $httpTransport;

    /**
     * @var (callable(string): void)|null
     */
    private mixed $postSwapValidator;

    private readonly SafeHttpClient $safeHttp;
    private readonly SecretVault $vault;

    /**
     * @param (callable(string, array<string, string>, ?string): array{status: int, body: string, error?: string})|null $httpTransport
     * @param (callable(string): void)|null $postSwapValidator
     */
    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly BackupManager $backups,
        private readonly Security $security,
        private readonly Cache $cache,
        ?callable $httpTransport = null,
        ?string $currentVersion = null,
        ?callable $postSwapValidator = null,
        ?SafeHttpClient $safeHttp = null,
        ?SecretVault $vault = null,
    ) {
        $this->coreDir = rtrim(
            str_replace('\\', '/', $config->string('paths.core', $config->basePath . '/core')),
            '/',
        );
        $cacheRoot = rtrim(
            str_replace('\\', '/', $config->string('paths.cache', $config->basePath . '/storage/cache')),
            '/',
        );
        $this->workDir = $cacheRoot . '/updater';
        $this->lockFile = $cacheRoot . '/updater.lock';
        $this->currentVersion = $currentVersion ?? App::VERSION;
        $this->httpTransport = $httpTransport;
        $this->postSwapValidator = $postSwapValidator;
        $this->safeHttp = $safeHttp ?? new SafeHttpClient($this->config);
        $this->vault = $vault ?? new SecretVault($this->config);
    }

    // ========================================================================
    // 1. Settings & Encrypted Token Storage
    // ========================================================================

    /**
     * Returns safe updater settings summary (never exposes raw GitHub token).
     *
     * @return array{
     *     repo: string,
     *     channel: 'stable'|'prerelease',
     *     auto_check: bool,
     *     has_token: bool,
     *     current_version: string,
     *     zip_supported: bool,
     *     curl_supported: bool,
     *     core_writable: bool
     * }
     */
    public function settingsSummary(): array
    {
        $map = $this->loadSettingsMap();
        $repo = $this->sanitizeRepo($map['updater_repo'] ?? self::DEFAULT_REPO) ?? self::DEFAULT_REPO;
        $channel = ($map['updater_channel'] ?? 'stable') === 'prerelease' ? 'prerelease' : 'stable';
        $autoCheck = ($map['updater_auto_check'] ?? '1') !== '0';
        $hasToken = ($map['updater_github_token'] ?? '') !== '';

        return [
            'repo' => $repo,
            'channel' => $channel,
            'auto_check' => $autoCheck,
            'has_token' => $hasToken,
            'current_version' => $this->currentVersion,
            'zip_supported' => $this->isZipSupported,
            'curl_supported' => $this->isCurlSupported,
            'core_writable' => $this->isCoreWritable,
        ];
    }

    /**
     * Persists GitHub Releases updater settings.
     *
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $repoRaw = trim((string) ($input['updater_repo'] ?? self::DEFAULT_REPO));
        $repo = $this->sanitizeRepo($repoRaw);
        if ($repo === null) {
            throw new InvalidArgumentException('Geçersiz GitHub depo formatı. "sahip/depo" şeklinde girilmelidir.');
        }

        $channel = (string) ($input['updater_channel'] ?? 'stable') === 'prerelease' ? 'prerelease' : 'stable';
        $autoCheck = !empty($input['updater_auto_check']) && (string) $input['updater_auto_check'] !== '0';

        $this->upsertSetting('updater_repo', $repo);
        $this->upsertSetting('updater_channel', $channel);
        $this->upsertSetting('updater_auto_check', $autoCheck ? '1' : '0');

        $clearToken = !empty($input['clear_github_token']) && (string) $input['clear_github_token'] !== '0';
        $newToken = trim((string) ($input['updater_github_token'] ?? ''));

        if ($clearToken) {
            $this->upsertSetting('updater_github_token', '');
        } elseif ($newToken !== '') {
            $this->upsertSetting('updater_github_token', $this->encryptSecret($newToken));
        }

        // Invalidate cached release check when repo or channel changes
        $this->upsertSetting('updater_last_check_json', '');
    }

    /**
     * Returns the last cached release snapshot without making any network request.
     */
    public function lastCheckedRelease(): ?ReleaseInfo
    {
        $map = $this->loadSettingsMap();
        $raw = $map['updater_last_check_json'] ?? '';
        if ($raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        return ReleaseInfo::fromArray($decoded);
    }

    /**
     * Returns recent update history records (newest first, up to 10 entries).
     *
     * @return list<array<string, mixed>>
     */
    public function history(): array
    {
        $map = $this->loadSettingsMap();
        $raw = $map['updater_history_json'] ?? '';
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, static fn(mixed $item): bool => is_array($item)));
    }

    // ========================================================================
    // 2. GitHub Releases Version Check
    // ========================================================================

    /**
     * Checks GitHub Releases API for a newer engine version (uses 6h cache unless $force = true).
     *
     * @return array{
     *     ok: bool,
     *     from_cache: bool,
     *     current_version: string,
     *     update_available: bool,
     *     release: ?ReleaseInfo,
     *     error: ?string
     * }
     */
    public function checkForUpdates(bool $force = false, ?int $now = null): array
    {
        $ts = $now ?? time();

        if (!$force) {
            $cached = $this->lastCheckedRelease();
            if ($cached !== null) {
                $checkedTs = strtotime($cached->checkedAt);
                if ($checkedTs !== false && ($ts - $checkedTs) < self::CHECK_CACHE_TTL_SECONDS) {
                    return [
                        'ok' => true,
                        'from_cache' => true,
                        'current_version' => $this->currentVersion,
                        'update_available' => $cached->isNewerThan($this->currentVersion),
                        'release' => $cached,
                        'error' => null,
                    ];
                }
            }
        }

        $settings = $this->settingsSummary();
        $repo = $settings['repo'];
        $channel = $settings['channel'];

        if ($this->httpTransport === null && !SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            return [
                'ok' => false,
                'from_cache' => false,
                'blocked' => true,
                'current_version' => $this->currentVersion,
                'update_available' => false,
                'release' => $this->lastCheckedRelease(),
                'error' => SafetyFlags::fromConfig($this->config)
                    ->exceptionFor(SafetyFlags::ALLOW_OUTBOUND_HTTP, 'GitHub sürüm kontrolü için dış ağ isteği devre dışı.')
                    ->getMessage(),
            ];
        }

        $endpoint = $channel === 'prerelease'
            ? sprintf('https://api.github.com/repos/%s/releases?per_page=10', $repo)
            : sprintf('https://api.github.com/repos/%s/releases/latest', $repo);

        $headers = $this->buildGitHubHeaders();

        try {
            $resp = $this->performHttpRequest($endpoint, $headers, null);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'from_cache' => false,
                'current_version' => $this->currentVersion,
                'update_available' => false,
                'release' => $this->lastCheckedRelease(),
                'error' => 'GitHub API bağlantı hatası: ' . $e->getMessage(),
            ];
        }

        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            $errMsg = $resp['error'] ?? '';
            if ($errMsg === '' && $resp['body'] !== '') {
                $decodedErr = json_decode($resp['body'], true);
                if (is_array($decodedErr) && is_string($decodedErr['message'] ?? null)) {
                    $errMsg = $decodedErr['message'];
                }
            }

            return [
                'ok' => false,
                'from_cache' => false,
                'current_version' => $this->currentVersion,
                'update_available' => false,
                'release' => $this->lastCheckedRelease(),
                'error' => sprintf(
                    'GitHub Releases yanıtı başarısız (HTTP %d)%s.',
                    $resp['status'],
                    $errMsg !== '' ? ': ' . $errMsg : '',
                ),
            ];
        }

        $decoded = json_decode($resp['body'], true);
        if (!is_array($decoded)) {
            return [
                'ok' => false,
                'from_cache' => false,
                'current_version' => $this->currentVersion,
                'update_available' => false,
                'release' => $this->lastCheckedRelease(),
                'error' => 'GitHub API geçersiz JSON yanıtı döndürdü.',
            ];
        }

        $releasePayload = $this->selectReleasePayload($decoded, $channel);
        if ($releasePayload === null) {
            return [
                'ok' => false,
                'from_cache' => false,
                'current_version' => $this->currentVersion,
                'update_available' => false,
                'release' => null,
                'error' => 'Depoda yayınlanmış uygun sürüm (Release) bulunamadı.',
            ];
        }

        $release = $this->parseReleasePayload($releasePayload, gmdate('c', $ts));
        if ($release === null) {
            return [
                'ok' => false,
                'from_cache' => false,
                'current_version' => $this->currentVersion,
                'update_available' => false,
                'release' => null,
                'error' => 'Sürüm paketinde geçerli indirme bağlantısı bulunamadı.',
            ];
        }

        $this->upsertSetting(
            'updater_last_check_json',
            json_encode($release->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '',
        );

        $result = [
            'ok' => true,
            'from_cache' => false,
            'current_version' => $this->currentVersion,
            'update_available' => $release->isNewerThan($this->currentVersion),
            'release' => $release,
            'error' => null,
        ];

        Event::dispatch('updater.checked', $result);

        return $result;
    }

    // ========================================================================
    // 3. One-Click Safe Core Replacement
    // ========================================================================

    /**
     * Validates a downloaded release .zip archive without modifying any live files.
     *
     * @return array{valid: bool, core_prefix: string, file_count: int, total_bytes: int, error: ?string}
     */
    public function validatePackageZip(string $zipPath): array
    {
        if (!$this->isZipSupported) {
            return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'ZipArchive eklentisi eksik.'];
        }
        if (!FilesystemProbe::isReadableFile($zipPath)) {
            return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'ZIP paketi okunamadı.'];
        }
        $zipSize = (int) filesize($zipPath);
        if ($zipSize <= 0 || $zipSize > self::MAX_PACKAGE_BYTES) {
            return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'ZIP paket boyutu geçersiz veya 64 MB sınırını aşıyor.'];
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'ZIP arşivi bozuk veya açılamıyor.'];
        }

        try {
            $numFiles = $zip->numFiles;
            if ($numFiles <= 0) {
                return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'ZIP arşivi boş.'];
            }

            $entries = [];
            for ($i = 0; $i < $numFiles; $i++) {
                $rawName = $zip->getNameIndex($i);
                if (!is_string($rawName) || $rawName === '') {
                    continue;
                }

                // Reject null bytes, traversal, absolute paths, and Windows drive paths
                $normalized = str_replace('\\', '/', $rawName);
                if (
                    str_contains($normalized, "\0")
                    || str_starts_with($normalized, '/')
                    || preg_match('/^[A-Za-z]:/', $normalized) === 1
                ) {
                    return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'Güvenlik reddi: Arşivde geçersiz mutlak yol bulundu.'];
                }

                $segments = explode('/', rtrim($normalized, '/'));
                foreach ($segments as $seg) {
                    if ($seg === '..') {
                        return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'Güvenlik reddi: Arşivde dizin atlama (path traversal) tespit edildi.'];
                    }
                }

                // Reject Unix symbolic links inside archive
                $opsys = 0;
                $attr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr)) {
                    $unixMode = ($attr >> 16) & 0170000;
                    if ($unixMode === 0120000) {
                        return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'Güvenlik reddi: Arşivde sembolik bağlantı (symlink) desteklenmez.'];
                    }
                }

                $entries[] = ['index' => $i, 'name' => $normalized];
            }

            $corePrefix = $this->detectCorePrefix(array_column($entries, 'name'));
            if ($corePrefix === null) {
                return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'Sürüm paketi içinde geçerli core/ dizini bulunamadı.'];
            }

            $coreFileCount = 0;
            $totalBytes = 0;
            $foundSentinels = [];

            foreach ($entries as $entry) {
                $name = $entry['name'];
                if (str_ends_with($name, '/') || !str_starts_with($name, $corePrefix)) {
                    continue;
                }

                $rel = substr($name, strlen($corePrefix));
                if ($rel === '') {
                    continue;
                }

                $coreFileCount++;
                if ($coreFileCount > self::MAX_EXTRACTED_FILES) {
                    return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'Arşiv izin verilen maksimum dosya sayısını aşıyor.'];
                }

                $stat = $zip->statIndex($entry['index']);
                $size = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
                $totalBytes += max(0, $size);
                if ($totalBytes > self::MAX_PACKAGE_BYTES) {
                    return ['valid' => false, 'core_prefix' => '', 'file_count' => 0, 'total_bytes' => 0, 'error' => 'Arşiv açılmış boyut sınırını (64 MB) aşıyor.'];
                }

                if (in_array($rel, self::REQUIRED_CORE_SENTINELS, true)) {
                    $foundSentinels[$rel] = true;
                }
            }

            foreach (self::REQUIRED_CORE_SENTINELS as $sentinel) {
                if (!isset($foundSentinels[$sentinel])) {
                    return [
                        'valid' => false,
                        'core_prefix' => '',
                        'file_count' => 0,
                        'total_bytes' => 0,
                        'error' => sprintf('Arşivde zorunlu çekirdek dosyası eksik: core/%s', $sentinel),
                    ];
                }
            }

            return [
                'valid' => true,
                'core_prefix' => $corePrefix,
                'file_count' => $coreFileCount,
                'total_bytes' => $totalBytes,
                'error' => null,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * Executes a full one-click core update:
     *  1) Acquires exclusive flock() mutex
     *  2) Mandatory pre-update backup (.sql + uploads/ -> .zip)
     *  3) Downloads & verifies package (.zip + optional SHA-256)
     *  4) Extracts ONLY core/ into staging directory
     *  5) Performs atomic directory swap with automatic rollback on failure
     *  6) Refreshes Security core/ SHA-256 baseline & purges page cache
     */
    public function performUpdate(?ReleaseInfo $release = null, bool $allowSameOrDowngrade = false): UpdateResult
    {
        if (!SafetyFlags::fromConfig($this->config)->unsignedUpdatesAllowed()) {
            throw SafetyFlags::fromConfig($this->config)->exceptionFor(
                SafetyFlags::ALLOW_UNSIGNED_UPDATES,
                'Tek tık çekirdek güncellemesi duraklatıldı.',
            );
        }

        if (!$this->isZipSupported) {
            throw new RuntimeException('Güncelleme için PHP zip (ZipArchive) eklentisi gereklidir.');
        }
        if (!$this->isCoreWritable) {
            throw new RuntimeException('core/ dizini veya üst dizini yazılabilir değil; dosya izinlerini kontrol edin.');
        }

        $targetRelease = $release;
        if ($targetRelease === null) {
            $check = $this->checkForUpdates(force: true);
            if (!$check['ok'] || $check['release'] === null) {
                throw new RuntimeException($check['error'] ?? 'Yeni sürüm bilgisi alınamadı.');
            }
            $targetRelease = $check['release'];
        }

        if (!$allowSameOrDowngrade && !$targetRelease->isNewerThan($this->currentVersion)) {
            throw new RuntimeException(sprintf(
                'Sistem zaten güncel (mevcut: v%s, hedef: v%s).',
                $this->currentVersion,
                $targetRelease->version,
            ));
        }

        if (!$this->isTrustedDownloadUrl($targetRelease->downloadUrl)) {
            throw new RuntimeException('Güvenlik reddi: İndirme adresi güvenilir HTTPS GitHub alan adları dışında.');
        }

        if (!is_dir($this->workDir) && !@mkdir($this->workDir, 0750, true) && !is_dir($this->workDir)) {
            throw new RuntimeException('Güncelleme çalışma dizini oluşturulamadı.');
        }

        $lockHandle = @fopen($this->lockFile, 'c+');
        if ($lockHandle === false) {
            throw new RuntimeException('Güncelleme kilit dosyası açılamadı.');
        }
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            throw new RuntimeException('Başka bir güncelleme işlemi şu anda devam ediyor. Lütfen bekleyin.');
        }

        $runId = gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
        $runDir = $this->workDir . '/' . $runId;
        $parentDir = dirname($this->coreDir);
        $siblingNew = $parentDir . '/.hb_core_new_' . $runId;
        $siblingOld = $parentDir . '/.hb_core_old_' . $runId;
        $backupFilename = null;
        $rolledBack = false;

        try {
            if (!@mkdir($runDir, 0750, true) && !is_dir($runDir)) {
                throw new RuntimeException('Geçici güncelleme klasörü oluşturulamadı.');
            }

            // Step 1: Mandatory automatic pre-update backup
            $backup = $this->backups->createBackup(includeUploads: true);
            $backupFilename = $backup->filename;

            // Step 2: Download release ZIP package
            $zipPath = $runDir . '/release.zip';
            $this->downloadPackage($targetRelease->downloadUrl, $zipPath);

            // Optional SHA-256 verification
            if ($targetRelease->sha256 !== null) {
                $actualHash = @hash_file('sha256', $zipPath);
                if (!is_string($actualHash) || !hash_equals($targetRelease->sha256, strtolower($actualHash))) {
                    throw new RuntimeException('Güvenlik reddi: İndirilen paketin SHA-256 doğrulama özeti eşleşmedi.');
                }
            }

            // Step 3: Validate & extract ONLY core/ into sibling staging dir (same filesystem for atomic rename)
            $validation = $this->validatePackageZip($zipPath);
            if (!$validation['valid']) {
                throw new RuntimeException($validation['error'] ?? 'Sürüm paketi doğrulaması başarısız.');
            }

            $filesUpdated = $this->extractCoreOnly($zipPath, $validation['core_prefix'], $siblingNew);

            $appPhp = @file_get_contents($siblingNew . '/App.php');
            if (!is_string($appPhp) || !str_starts_with(ltrim($appPhp), '<?php')) {
                throw new RuntimeException('Çıkarılan core/App.php geçerli bir PHP dosyası değil.');
            }

            // Step 4: Atomic directory swap with rollback protection
            if (!@rename($this->coreDir, $siblingOld)) {
                throw new RuntimeException('Mevcut core/ dizini yedek konuma taşınamadı.');
            }

            try {
                if (!@rename($siblingNew, $this->coreDir)) {
                    throw new RuntimeException('Yeni core/ dizini hedef konuma yerleştirilemedi.');
                }

                if (!is_file($this->coreDir . '/App.php')) {
                    throw new RuntimeException('Değişim sonrası core/App.php doğrulanamadı.');
                }

                if ($this->postSwapValidator !== null) {
                    ($this->postSwapValidator)($this->coreDir);
                }
            } catch (Throwable $swapError) {
                // Automatic rollback: restore original core/
                if (is_dir($this->coreDir)) {
                    $failedDir = $parentDir . '/.hb_core_failed_' . $runId;
                    @rename($this->coreDir, $failedDir);
                    $this->removeDirectoryRecursive($failedDir);
                }
                if (is_dir($siblingOld)) {
                    $rolledBack = @rename($siblingOld, $this->coreDir);
                }

                $failedResult = new UpdateResult(
                    success: false,
                    previousVersion: $this->currentVersion,
                    targetVersion: $targetRelease->version,
                    backupFilename: $backupFilename,
                    filesUpdated: 0,
                    integrityRefreshed: false,
                    cachePurged: false,
                    rolledBack: $rolledBack,
                    message: 'Güncelleme başarısız oldu' . ($rolledBack ? ' ve önceki core/ dizini otomatik geri yüklendi: ' : ': ') . $swapError->getMessage(),
                    completedAt: gmdate('c'),
                );
                $this->appendHistory($failedResult);
                Event::dispatch('updater.failed', $failedResult);

                return $failedResult;
            }

            // Step 5: Clear opcache, refresh Security integrity baseline, purge static HTML cache
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            $this->security->saveIntegrityBaseline();
            $this->cache->purgeAll();

            $appliedMigrations = 0;
            if (is_dir($this->coreDir . '/Database/migrations')) {
                try {
                    $migReport = (new Migrator($this->db, $this->coreDir . '/Database/migrations'))->migrate();
                    $appliedMigrations = count((array) ($migReport['applied'] ?? []));
                } catch (Throwable) {
                    // Best-effort post-swap migration; CLI migrate.php / Database UI still exposes pending items.
                }
            }

            $result = new UpdateResult(
                success: true,
                previousVersion: $this->currentVersion,
                targetVersion: $targetRelease->version,
                backupFilename: $backupFilename,
                filesUpdated: $filesUpdated,
                integrityRefreshed: true,
                cachePurged: true,
                rolledBack: false,
                message: sprintf(
                    'Çekirdek başarıyla v%s sürümüne güncellendi (%d dosya yenilendi, güvenlik özeti güncellendi%s).',
                    $targetRelease->version,
                    $filesUpdated,
                    $appliedMigrations > 0 ? sprintf(', %d migration uygulandı', $appliedMigrations) : '',
                ),
                completedAt: gmdate('c'),
            );

            $this->appendHistory($result);
            Event::dispatch('updater.completed', $result);

            return $result;
        } finally {
            $this->removeDirectoryRecursive($siblingNew);
            $this->removeDirectoryRecursive($siblingOld);
            $this->removeDirectoryRecursive($runDir);
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Validates that a download URL strictly uses HTTPS on trusted GitHub hosts.
     */
    public function isTrustedDownloadUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        if (in_array($host, self::TRUSTED_HOSTS, true)) {
            return true;
        }

        return str_ends_with($host, '.githubusercontent.com');
    }

    // ========================================================================
    // Internal Helpers
    // ========================================================================

    private function sanitizeRepo(string $raw): ?string
    {
        $clean = trim($raw, " \t\n\r/");
        if (preg_match('/^[A-Za-z0-9._-]{1,64}\/[A-Za-z0-9._-]{1,100}$/', $clean) !== 1) {
            return null;
        }

        return $clean;
    }

    /**
     * @param array<int|string, mixed> $decoded
     * @return array<string, mixed>|null
     */
    private function selectReleasePayload(array $decoded, string $channel): ?array
    {
        if (isset($decoded['tag_name']) && is_string($decoded['tag_name'])) {
            return !empty($decoded['draft']) ? null : $decoded;
        }

        foreach ($decoded as $item) {
            if (!is_array($item) || !empty($item['draft'])) {
                continue;
            }
            if ($channel === 'stable' && !empty($item['prerelease'])) {
                continue;
            }
            if (is_string($item['tag_name'] ?? null) && $item['tag_name'] !== '') {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function parseReleasePayload(array $payload, string $checkedAt): ?ReleaseInfo
    {
        $tagName = trim((string) ($payload['tag_name'] ?? ''));
        if ($tagName === '') {
            return null;
        }

        $body = (string) ($payload['body'] ?? '');
        $downloadUrl = '';
        $sha256 = null;

        if (isset($payload['assets']) && is_array($payload['assets'])) {
            foreach ($payload['assets'] as $asset) {
                if (!is_array($asset)) {
                    continue;
                }
                $assetName = strtolower((string) ($asset['name'] ?? ''));
                $assetUrl = trim((string) ($asset['browser_download_url'] ?? ''));
                if ($assetUrl !== '' && str_ends_with($assetName, '.zip')) {
                    $downloadUrl = $assetUrl;
                    $digest = (string) ($asset['digest'] ?? '');
                    if (preg_match('/^sha256:([a-f0-9]{64})$/i', trim($digest), $m) === 1) {
                        $sha256 = strtolower($m[1]);
                    }
                    break;
                }
            }
        }

        if ($downloadUrl === '') {
            $downloadUrl = trim((string) ($payload['zipball_url'] ?? ''));
        }

        if ($downloadUrl === '') {
            return null;
        }

        if ($sha256 === null && preg_match('/\bsha256\s*[:=]\s*([a-f0-9]{64})\b/i', $body, $m) === 1) {
            $sha256 = strtolower($m[1]);
        }

        return new ReleaseInfo(
            tagName: $tagName,
            version: ReleaseInfo::normalizeVersion($tagName),
            name: trim((string) ($payload['name'] ?? $tagName)) ?: $tagName,
            body: $body,
            publishedAt: (string) ($payload['published_at'] ?? ''),
            htmlUrl: (string) ($payload['html_url'] ?? ''),
            downloadUrl: $downloadUrl,
            sha256: $sha256,
            prerelease: !empty($payload['prerelease']),
            checkedAt: $checkedAt,
        );
    }

    /**
     * Detects whether core/ sits at archive root ("core/") or inside a GitHub wrapper folder ("owner-repo-sha/core/").
     *
     * @param list<string> $entryNames
     */
    private function detectCorePrefix(array $entryNames): ?string
    {
        foreach ($entryNames as $name) {
            if (str_starts_with($name, 'core/')) {
                return 'core/';
            }
        }

        $topDirs = [];
        foreach ($entryNames as $name) {
            $slash = strpos($name, '/');
            if ($slash === false) {
                continue;
            }
            $topDirs[substr($name, 0, $slash)] = true;
        }

        if (count($topDirs) === 1) {
            $wrapper = (string) array_key_first($topDirs);
            $candidate = $wrapper . '/core/';
            foreach ($entryNames as $name) {
                if (str_starts_with($name, $candidate)) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Safely extracts ONLY entries under $corePrefix into $targetDir without using ZipArchive::extractTo().
     */
    private function extractCoreOnly(string $zipPath, string $corePrefix, string $targetDir): int
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Sürüm ZIP arşivi çıkarılmak üzere açılamadı.');
        }

        if (!@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
            $zip->close();
            throw new RuntimeException('Geçici çekirdek dizini oluşturulamadı.');
        }

        $extracted = 0;

        try {
            $numFiles = $zip->numFiles;
            for ($i = 0; $i < $numFiles; $i++) {
                $rawName = $zip->getNameIndex($i);
                if (!is_string($rawName)) {
                    continue;
                }
                $normalized = str_replace('\\', '/', $rawName);
                if (str_ends_with($normalized, '/') || !str_starts_with($normalized, $corePrefix)) {
                    continue;
                }

                $rel = substr($normalized, strlen($corePrefix));
                if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/')) {
                    continue;
                }

                $destPath = $targetDir . '/' . $rel;
                $destDir = dirname($destPath);
                if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
                    throw new RuntimeException('Hedef alt dizin oluşturulamadı: ' . $rel);
                }

                $bytes = $zip->getFromIndex($i);
                if (!is_string($bytes)) {
                    throw new RuntimeException('Arşiv girdisi okunamadı: ' . $rel);
                }

                if (@file_put_contents($destPath, $bytes) === false) {
                    throw new RuntimeException('Çekirdek dosyası yazılamadı: ' . $rel);
                }
                $extracted++;
            }
        } finally {
            $zip->close();
        }

        return $extracted;
    }

    private function downloadPackage(string $url, string $destPath): void
    {
        $headers = $this->buildGitHubHeaders(isDownload: true);
        $resp = $this->performHttpRequest($url, $headers, $destPath);

        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            throw new RuntimeException(sprintf(
                'Sürüm paketi indirilemedi (HTTP %d)%s.',
                $resp['status'],
                !empty($resp['error']) ? ': ' . $resp['error'] : '',
            ));
        }

        if (!is_file($destPath)) {
            if ($resp['body'] === '') {
                throw new RuntimeException('İndirilen sürüm paketi boş.');
            }
            if (@file_put_contents($destPath, $resp['body']) === false) {
                throw new RuntimeException('Sürüm paketi diske kaydedilemedi.');
            }
        }

        $size = (int) filesize($destPath);
        if ($size <= 0 || $size > self::MAX_PACKAGE_BYTES) {
            @unlink($destPath);
            throw new RuntimeException('İndirilen sürüm paketi boş veya 64 MB limitini aşıyor.');
        }
    }

    /**
     * @return array<string, string>
     */
    private function buildGitHubHeaders(bool $isDownload = false): array
    {
        $headers = [
            'User-Agent' => 'HiderBlog-Updater/' . $this->currentVersion,
            'Accept' => $isDownload ? 'application/octet-stream' : 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
        ];

        $token = $this->getDecryptedToken();
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $headers;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, error?: string}
     */
    private function performHttpRequest(string $url, array $headers, ?string $saveToFile): array
    {
        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($url, $headers, $saveToFile);
        }

        if (!SafetyFlags::fromConfig($this->config)->outboundHttpAllowed()) {
            throw SafetyFlags::fromConfig($this->config)->exceptionFor(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                'Güncelleyici dış ağ isteği engellendi.',
            );
        }

        try {
            $resp = $this->safeHttp->request([
                'url' => $url,
                'method' => 'GET',
                'headers' => $headers,
                'allowed_schemes' => ['https'],
                'allowed_ports' => [443],
                'allowed_hosts' => [
                    'api.github.com',
                    'github.com',
                    'codeload.github.com',
                    'objects.githubusercontent.com',
                    'release-assets.githubusercontent.com',
                ],
                'max_redirects' => 5,
                'connect_timeout' => 15,
                'timeout' => $saveToFile !== null ? 120 : 20,
                'max_bytes' => $saveToFile !== null ? 67_108_864 : 4_194_304,
                'save_to_file' => $saveToFile,
                'user_agent' => 'HiderBlog-Updater/1.0',
            ]);

            return [
                'status' => $resp->status,
                'body' => $resp->body,
                'error' => '',
            ];
        } catch (SafeHttpException $e) {
            return [
                'status' => $e->httpStatus,
                'body' => '',
                'error' => $e->getMessage(),
            ];
        }
    }

    private function appendHistory(UpdateResult $result): void
    {
        $history = $this->history();
        array_unshift($history, $result->toArray());
        $history = array_slice($history, 0, 10);

        $this->upsertSetting(
            'updater_history_json',
            json_encode($history, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
        );
    }

    /**
     * @return array<string, string>
     */
    private function loadSettingsMap(): array
    {
        $keys = [
            'updater_repo',
            'updater_channel',
            'updater_auto_check',
            'updater_github_token',
            'updater_last_check_json',
            'updater_history_json',
        ];
        $rows = $this->db->table('settings')
            ->select('setting_key', 'setting_value')
            ->whereIn('setting_key', $keys)
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['setting_key']] = (string) ($row['setting_value'] ?? '');
        }

        return $map;
    }

    private function upsertSetting(string $key, string $value): void
    {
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

    private function getDecryptedToken(): string
    {
        $map = $this->loadSettingsMap();
        $stored = $map['updater_github_token'] ?? '';
        if ($stored === '') {
            return '';
        }

        return $this->decryptSecret($stored);
    }

    private function encryptSecret(string $plain): string
    {
        return $this->vault->encrypt($plain, 'updater_github_token');
    }

    private function decryptSecret(string $stored): string
    {
        return $this->vault->decrypt($stored, 'updater_github_token', function (string $legacy): string {
            if (!str_starts_with($legacy, self::TOKEN_ENC_PREFIX) || !function_exists('openssl_decrypt')) {
                return $legacy;
            }
            $appKey = trim($this->config->string('security.app_key', ''));
            if ($appKey === '') {
                return '';
            }
            $raw = base64_decode(substr($legacy, strlen(self::TOKEN_ENC_PREFIX)), true);
            if (!is_string($raw) || strlen($raw) < 28) {
                return '';
            }
            $key = hash('sha256', 'hb_updater_secret|' . $appKey, true);
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return is_string($plain) ? $plain : '';
        });
    }

    private function removeDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
