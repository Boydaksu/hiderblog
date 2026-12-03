<?php

declare(strict_types=1);

namespace Core;

use Core\Database\Migrator;
use Core\Enums\DatabaseDriver;
use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Http\Cookie;
use Core\Installer\RequirementCheck;
use Core\Security\InstallProfile;
use Core\Support\FilesystemProbe;
use DateTimeZone;
use RuntimeException;
use Throwable;

/**
 * One-click zero-dependency installation engine and browser wizard controller.
 *
 * Responsibilities:
 *  - Server compatibility audit (PHP 8.4+, PDO, MySQL/SQLite, GD/Imagick, write permissions)
 *  - Database connection test & full 17-table schema migration
 *  - Custom secret Admin URL configuration & first admin user creation (Argon2id/Bcrypt)
 *  - Atomic config.php generation & automatic install.php self-destruction
 */
final class Installer
{
    private const string CSRF_COOKIE = 'hb_install_csrf';

    private const array RESERVED_ADMIN_SLUGS = [
        'wp-admin',
        'wp-login',
        'wp-login.php',
        'wp-content',
        'wp-includes',
        'administrator',
        'install',
        'install.php',
        'index.php',
        'api',
        'assets',
        'uploads',
        'storage',
        'core',
        'modules',
        'plugins',
        'themes',
        'go',
        'tr',
        'en',
    ];

    public private(set) string $basePath;

    public private(set) string $publicPath;

    public string $configFilePath {
        get => $this->basePath . '/config.php';
    }

    public string $installLockPath {
        get => $this->basePath . '/storage/.installed.lock';
    }

    public string $installScriptPath {
        get => $this->basePath . '/install.php';
    }

    public string $publicInstallScriptPath {
        get => $this->publicPath . '/install.php';
    }

    public bool $isInstalled {
        get => InstallProfile::isInstalledAt($this->basePath);
    }

    public function __construct(string $basePath, ?string $publicPath = null)
    {
        $this->basePath = rtrim(str_replace('\\', '/', $basePath), '/');
        $this->publicPath = $publicPath !== null && trim($publicPath) !== ''
            ? rtrim(str_replace('\\', '/', $publicPath), '/')
            : $this->basePath . '/public';
    }

    /**
     * Evaluates server environment requirements and directory write permissions.
     *
     * @return list<RequirementCheck>
     */
    public function checkRequirements(): array
    {
        $checks = [];

        // 1. PHP Version 8.4+
        $checks[] = new RequirementCheck(
            id: 'php_version',
            label: 'PHP Sürümü',
            passed: PHP_VERSION_ID >= 80400,
            required: true,
            current: PHP_VERSION,
            expected: '8.4.0+',
            hint: 'Hosting panelinden PHP 8.4 veya üzerini seçin.',
        );

        // 2. PDO Core
        $hasPdo = extension_loaded('pdo');
        $checks[] = new RequirementCheck(
            id: 'ext_pdo',
            label: 'PDO Eklentisi',
            passed: $hasPdo,
            required: true,
            current: $hasPdo ? 'Aktif' : 'Eksik',
            expected: 'Aktif',
            hint: 'PHP PDO eklentisi veritabanı bağlantısı için zorunludur.',
        );

        // 3. PDO Drivers (MySQL and/or SQLite)
        $hasMysql = extension_loaded('pdo_mysql');
        $hasSqlite = extension_loaded('pdo_sqlite');
        $driversText = implode(', ', array_filter([
            $hasMysql ? 'MySQL/MariaDB' : null,
            $hasSqlite ? 'SQLite 3' : null,
        ])) ?: 'Yok';

        $checks[] = new RequirementCheck(
            id: 'ext_pdo_drivers',
            label: 'Veritabanı Sürücüsü (PDO MySQL / SQLite)',
            passed: $hasMysql || $hasSqlite,
            required: true,
            current: $driversText,
            expected: 'pdo_mysql veya pdo_sqlite',
            hint: 'En az bir PDO sürücüsü (pdo_mysql veya pdo_sqlite) etkin olmalıdır.',
        );

        // 4. Required core PHP extensions
        foreach (['mbstring' => 'mbstring', 'openssl' => 'OpenSSL', 'fileinfo' => 'Fileinfo', 'json' => 'JSON'] as $ext => $title) {
            $loaded = extension_loaded($ext);
            $checks[] = new RequirementCheck(
                id: 'ext_' . $ext,
                label: $title . ' Eklentisi',
                passed: $loaded,
                required: true,
                current: $loaded ? 'Aktif' : 'Eksik',
                expected: 'Aktif',
                hint: sprintf('PHP %s eklentisini etkinleştirin.', $ext),
            );
        }

        // 5. Image engine (GD / Imagick + WebP/AVIF diagnostics)
        $hasGd = extension_loaded('gd');
        $hasImagick = extension_loaded('imagick');
        $formats = [];
        if ($hasGd) {
            $gdInfo = gd_info();
            if (!empty($gdInfo['WebP Support'])) {
                $formats[] = 'WebP';
            }
            if (!empty($gdInfo['AVIF Support'])) {
                $formats[] = 'AVIF';
            }
        }
        $imgStatus = match (true) {
            $hasImagick && $hasGd => 'GD + Imagick' . ($formats !== [] ? ' (' . implode('/', $formats) . ')' : ''),
            $hasImagick => 'Imagick',
            $hasGd => 'GD' . ($formats !== [] ? ' (' . implode('/', $formats) . ')' : ''),
            default => 'Yok',
        };
        $checks[] = new RequirementCheck(
            id: 'ext_media',
            label: 'Görsel Motoru (GD / Imagick)',
            passed: $hasGd || $hasImagick,
            required: false,
            current: $imgStatus,
            expected: 'GD veya Imagick (WebP/AVIF)',
            hint: 'Otomatik WebP/AVIF dönüştürme için GD veya Imagick önerilir.',
        );

        // 6. Zip extension for 1-click backups
        $hasZip = extension_loaded('zip');
        $checks[] = new RequirementCheck(
            id: 'ext_zip',
            label: 'ZipArchive Eklentisi',
            passed: $hasZip,
            required: false,
            current: $hasZip ? 'Aktif' : 'Eksik',
            expected: 'Aktif (Tek tık yedekleme)',
            hint: 'Tek tık .zip yedekleme özelliği için zip eklentisi önerilir.',
        );

        // 7. Write permissions
        $writableTargets = [
            'perm_root' => ['label' => 'Kök Dizin (config.php yazımı)', 'path' => $this->basePath],
            'perm_storage' => ['label' => 'storage/ Yazma İzni', 'path' => $this->basePath . '/storage'],
            'perm_cache' => ['label' => 'storage/cache/ Yazma İzni', 'path' => $this->basePath . '/storage/cache'],
            'perm_logs' => ['label' => 'storage/logs/ Yazma İzni', 'path' => $this->basePath . '/storage/logs'],
            'perm_uploads' => ['label' => 'public/uploads/ Yazma İzni', 'path' => $this->publicPath . '/uploads'],
        ];

        foreach ($writableTargets as $id => $target) {
            $path = $target['path'];
            if (!is_dir($path)) {
                @mkdir($path, 0755, true);
            }
            $writable = false;
            if (is_dir($path)) {
                if (is_writable($path)) {
                    $writable = true;
                } else {
                    // Fallback active write probe for NTFS/ACL/CIFS mounts where stat() misreports directory writability
                    $probeFile = $path . '/.hb_write_probe_' . bin2hex(random_bytes(4));
                    if (@file_put_contents($probeFile, '1') !== false) {
                        @unlink($probeFile);
                        $writable = true;
                    }
                }
            }
            $checks[] = new RequirementCheck(
                id: $id,
                label: $target['label'],
                passed: $writable,
                required: true,
                current: $writable ? 'Yazılabilir' : 'Yazılamıyor',
                expected: 'Yazılabilir (0755)',
                hint: sprintf('"%s" dizinine yazma izni verin.', str_replace($this->basePath . '/', '', $path)),
            );
        }

        return $checks;
    }

    /**
     * Checks whether all mandatory server requirements passed.
     *
     * @param list<RequirementCheck>|null $checks
     */
    public function requirementsMet(?array $checks = null): bool
    {
        foreach ($checks ?? $this->checkRequirements() as $check) {
            if ($check->required && !$check->passed) {
                return false;
            }
        }

        return true;
    }

    /**
     * Generates a random, unpredictable secret Admin URL slug (e.g. "yonetim-k9x2m4").
     */
    public static function generateAdminPath(): string
    {
        return 'yonetim-' . substr(bin2hex(random_bytes(4)), 0, 6);
    }

    /**
     * Hashes a password using Argon2id when supported, falling back to Bcrypt.
     */
    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $options = $algo === PASSWORD_BCRYPT ? ['cost' => 12] : [];

        return password_hash($password, $algo, $options);
    }

    /**
     * Validates submitted installation parameters and returns field-keyed error messages.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    public function validateInput(array $input): array
    {
        $errors = [];

        $siteName = trim((string) ($input['site_name'] ?? ''));
        if ($siteName === '' || mb_strlen($siteName) > 120) {
            $errors['site_name'] = 'Site adı 1 ile 120 karakter arasında olmalıdır.';
        }

        $siteUrl = rtrim(trim((string) ($input['site_url'] ?? '')), '/');
        if (
            $siteUrl === ''
            || filter_var($siteUrl, FILTER_VALIDATE_URL) === false
            || (!str_starts_with($siteUrl, 'http://') && !str_starts_with($siteUrl, 'https://'))
        ) {
            $errors['site_url'] = 'Geçerli bir site adresi girin (örn. https://alanadiniz.com).';
        }

        $timezone = trim((string) ($input['timezone'] ?? 'Europe/Istanbul'));
        if (!in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = 'Geçerli bir zaman dilimi seçin.';
        }

        $locale = trim((string) ($input['locale'] ?? 'tr'));
        if (!in_array($locale, ['tr', 'en'], true)) {
            $errors['locale'] = 'Desteklenen bir varsayılan dil seçin (tr veya en).';
        }

        $driverRaw = strtolower(trim((string) ($input['db_driver'] ?? 'mysql')));
        if (!in_array($driverRaw, ['mysql', 'sqlite'], true)) {
            $errors['db_driver'] = 'Veritabanı sürücüsü mysql veya sqlite olmalıdır.';
        } elseif ($driverRaw === 'mysql') {
            if (!extension_loaded('pdo_mysql')) {
                $errors['db_driver'] = 'Sunucuda pdo_mysql eklentisi yüklü değil.';
            }
            if (trim((string) ($input['db_host'] ?? '')) === '') {
                $errors['db_host'] = 'MySQL sunucu adresi zorunludur.';
            }
            $port = (int) ($input['db_port'] ?? 3306);
            if ($port < 1 || $port > 65535) {
                $errors['db_port'] = 'Geçerli bir port numarası girin (1-65535).';
            }
            if (trim((string) ($input['db_name'] ?? '')) === '') {
                $errors['db_name'] = 'Veritabanı adı zorunludur.';
            }
            if (trim((string) ($input['db_user'] ?? '')) === '') {
                $errors['db_user'] = 'Veritabanı kullanıcı adı zorunludur.';
            }
        } else {
            if (!extension_loaded('pdo_sqlite')) {
                $errors['db_driver'] = 'Sunucuda pdo_sqlite eklentisi yüklü değil.';
            }
            $sqlitePath = trim((string) ($input['sqlite_path'] ?? 'storage/database.sqlite'));
            if ($sqlitePath === '' || str_contains($sqlitePath, '..') || str_contains($sqlitePath, "\0")) {
                $errors['sqlite_path'] = 'Geçerli ve güvenli bir SQLite dosya yolu girin.';
            }
        }

        $adminPath = strtolower(trim((string) ($input['admin_path'] ?? ''), "/ \t\r\n"));
        if (preg_match('/^[a-z0-9][a-z0-9\-]{2,46}[a-z0-9]$/', $adminPath) !== 1) {
            $errors['admin_path'] = 'Özel admin yolu 4-48 karakter olmalı ve yalnızca küçük harf, rakam ile tire (-) içermelidir.';
        } elseif (in_array($adminPath, self::RESERVED_ADMIN_SLUGS, true)) {
            $errors['admin_path'] = sprintf('"%s" güvenlik nedeniyle yasaklı veya ayrılmış bir yoldur. Farklı bir özel yol seçin.', $adminPath);
        }

        $username = trim((string) ($input['admin_username'] ?? ''));
        if (preg_match('/^[a-zA-Z0-9_.-]{3,60}$/', $username) !== 1) {
            $errors['admin_username'] = 'Kullanıcı adı 3-60 karakter olmalı (harf, rakam, _, ., -).';
        }

        $email = trim((string) ($input['admin_email'] ?? ''));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            $errors['admin_email'] = 'Geçerli bir e-posta adresi girin.';
        }

        $displayName = trim((string) ($input['admin_display_name'] ?? ''));
        if ($displayName === '' || mb_strlen($displayName) > 120) {
            $errors['admin_display_name'] = 'Görünen ad zorunludur (en fazla 120 karakter).';
        }

        $password = (string) ($input['admin_password'] ?? '');
        $passwordConfirm = (string) ($input['admin_password_confirm'] ?? '');
        if (strlen($password) < 10) {
            $errors['admin_password'] = 'Yönetici şifresi en az 10 karakter olmalıdır.';
        } elseif (!hash_equals($password, $passwordConfirm)) {
            $errors['admin_password_confirm'] = 'Şifreler birbiriyle eşleşmiyor.';
        }

        return $errors;
    }

    /**
     * Tests database connectivity with the supplied form fields without modifying any data.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, driver?: string, version?: string, error?: string}
     */
    public function testDatabase(array $input): array
    {
        $cleanupProbeFiles = [];

        try {
            $dbConfig = $this->extractDbConfig($input);
            $driverEnum = DatabaseDriver::fromString((string) ($dbConfig['driver'] ?? 'sqlite'));

            if ($driverEnum === DatabaseDriver::SQLITE) {
                $sqlitePath = (string) ($dbConfig['sqlite_path'] ?? ':memory:');
                if ($sqlitePath !== ':memory:' && !str_starts_with($sqlitePath, 'file:')) {
                    $dir = dirname($sqlitePath);
                    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                        return ['ok' => false, 'error' => sprintf('SQLite dizini oluşturulamadı: %s', $dir)];
                    }
                    if (!is_writable($dir)) {
                        return ['ok' => false, 'error' => sprintf('WAL yan dosyaları için dizin yazılabilir olmalıdır: %s', $dir)];
                    }
                    if (!is_file($sqlitePath)) {
                        $cleanupProbeFiles = [$sqlitePath, $sqlitePath . '-wal', $sqlitePath . '-shm'];
                    }
                }
            }

            $db = new Database($dbConfig);

            if (!$db->ping()) {
                return ['ok' => false, 'error' => 'Veritabanı yanıt vermedi.'];
            }

            $version = $db->serverVersion();
            $driver = $db->driver->value;
            $journalMode = null;

            if ($db->driver === DatabaseDriver::SQLITE) {
                $jm = $db->fetchColumn('PRAGMA journal_mode');
                $journalMode = is_scalar($jm) ? strtoupper((string) $jm) : 'UNKNOWN';
            }

            if ($db->driver === DatabaseDriver::SQLITE) {
                $pdo = $db->connect();
                $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
                $pdo->exec('PRAGMA optimize');
            }

            $db->disconnect();

            foreach ($cleanupProbeFiles as $probeFile) {
                if (is_file($probeFile)) {
                    @unlink($probeFile);
                }
            }

            $payload = [
                'ok' => true,
                'driver' => $driver,
                'version' => $version,
            ];
            if ($journalMode !== null) {
                $payload['journal_mode'] = $journalMode;
            }

            return $payload;
        } catch (Throwable $e) {
            foreach ($cleanupProbeFiles as $probeFile) {
                if (is_file($probeFile)) {
                    @unlink($probeFile);
                }
            }

            return [
                'ok' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Runs the complete installation workflow:
     * validates -> creates schema -> inserts admin & settings -> writes config.php -> self-destructs install.php.
     *
     * @param array<string, mixed> $input
     * @return array{
     *     ok: bool,
     *     errors?: array<string, string>,
     *     admin_url?: string,
     *     admin_path?: string,
     *     indexnow_key?: string,
     *     tables_executed?: int,
     *     self_destructed?: bool,
     *     warnings?: list<string>
     * }
     */
    public function install(array $input, bool $selfDestruct = true): array
    {
        if ($this->isInstalled) {
            return [
                'ok' => false,
                'errors' => ['_global' => 'Kurulum zaten tamamlanmış. Mevcut config.php veya kurulum kilidi silinmeden yeniden kurulum yapılamaz.'],
            ];
        }

        if (InstallProfile::hasActiveSetupTokenRequirement($this->basePath)) {
            $submittedSetupToken = (string) ($input['_setup_token'] ?? '');
            if (!InstallProfile::verifySetupToken($this->basePath, $submittedSetupToken)) {
                return [
                    'ok' => false,
                    'errors' => ['_setup_token' => 'Tek kullanımlık kurulum tokenı eksik veya geçersiz.'],
                ];
            }
        }

        $checks = $this->checkRequirements();
        if (!$this->requirementsMet($checks)) {
            return [
                'ok' => false,
                'errors' => ['_global' => 'Zorunlu sunucu gereksinimleri karşılanmıyor. Lütfen kırmızı maddeleri giderin.'],
            ];
        }

        $errors = $this->validateInput($input);
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors];
        }

        $siteName = trim((string) $input['site_name']);
        $siteUrl = rtrim(trim((string) $input['site_url']), '/');
        $timezone = trim((string) ($input['timezone'] ?? 'Europe/Istanbul'));
        $locale = trim((string) ($input['locale'] ?? 'tr'));
        $adminPath = strtolower(trim((string) $input['admin_path'], "/ \t\r\n"));
        $username = trim((string) $input['admin_username']);
        $email = strtolower(trim((string) $input['admin_email']));
        $displayName = trim((string) $input['admin_display_name']);
        $password = (string) $input['admin_password'];

        $dbConfig = $this->extractDbConfig($input);
        $appKey = bin2hex(random_bytes(32));
        $indexNowKey = bin2hex(random_bytes(16));
        $warnings = [];

        try {
            $db = new Database($dbConfig);
            $migrator = new Migrator($db, lockFile: $this->basePath . '/storage/cache/migrate.lock');
            $migration = $migrator->migrate();
            if (!$migration['ok']) {
                throw new RuntimeException('Veritabanı şeması kurulamadı: ' . (string) $migration['error']);
            }
            $tablesExecuted = count($migration['applied']);

            $db->transaction(function (Database $tx) use (
                $username,
                $email,
                $password,
                $displayName,
                $siteName,
                $siteUrl,
                $locale,
                $indexNowKey,
            ): void {
                $existingAdmin = $tx->table('users')
                    ->where('username', $username)
                    ->orWhere('email', $email)
                    ->first();

                if ($existingAdmin === null) {
                    $tx->insert('users', [
                        'username' => $username,
                        'email' => $email,
                        'password_hash' => self::hashPassword($password),
                        'display_name' => $displayName,
                        'role' => 'admin',
                    ]);
                } else {
                    $tx->table('users')
                        ->where('id', $existingAdmin['id'])
                        ->update([
                            'password_hash' => self::hashPassword($password),
                            'display_name' => $displayName,
                            'role' => 'admin',
                        ]);
                }

                $initialSettings = [
                    'site_name' => $siteName,
                    'site_url' => $siteUrl,
                    'default_locale' => $locale,
                    'active_theme' => 'default',
                    'indexnow_key' => $indexNowKey,
                    'markdown_endpoint' => '1',
                    'llms_txt_enabled' => '1',
                    'core_version' => App::VERSION,
                    'installed_at' => gmdate('c'),
                ];

                foreach ($initialSettings as $key => $val) {
                    $tx->table('settings')->upsert(
                        ['setting_key' => $key, 'setting_value' => $val, 'autoload' => 1],
                        ['setting_key'],
                        ['setting_value', 'autoload'],
                    );
                }
            });
            (new \Core\Content\AuthorRepository($db))->assignMissingSlugs();

            if ($db->driver === DatabaseDriver::SQLITE) {
                $pdo = $db->connect();
                $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
                $pdo->exec('PRAGMA optimize');
            }

            $db->disconnect();
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'errors' => ['_global' => 'Veritabanı kurulumu başarısız: ' . $e->getMessage()],
            ];
        }

        $configArray = [
            'app' => [
                'name' => $siteName,
                'env' => 'production',
                'debug' => false,
                'url' => $siteUrl,
                'timezone' => $timezone,
                'locale' => $locale,
                'locales' => ['tr', 'en'],
            ],
            'db' => $dbConfig,
            'cache' => [
                'enabled' => true,
                'page_ttl' => 3600,
                'litespeed_enabled' => true,
                'litespeed_ttl' => 3600,
            ],
            'safety' => [
                'allow_unsigned_updates' => false,
                'allow_locked_private_exports' => false,
                'allow_raw_html_preview' => false,
                'allow_outbound_http' => false,
                'allow_unverified_plugins' => false,
                'allow_outbound_dispatches' => false,
            ],
            'security' => [
                'admin_path' => $adminPath,
                'app_key' => $appKey,
                'app_key_id' => 'k1',
                'previous_app_keys' => [],
                'trusted_proxies' => [],
                'allowed_hosts' => [],
                'force_https' => str_starts_with($siteUrl, 'https://'),
                'force_https_admin' => str_starts_with($siteUrl, 'https://'),
                'csp_mode' => 'enforce',
                'csp_report_uri' => '',
                'csp' => null,
                'x_frame_options' => 'SAMEORIGIN',
                'hsts_enabled' => null,
                'hsts_max_age' => 31536000,
                'hsts_include_subdomains' => false,
            ],
            'session' => [
                'name' => 'hb_session',
                'lifetime' => 7200,
                'same_site' => 'Strict',
                'http_only' => true,
            ],
            'seo' => [
                'markdown_endpoint' => true,
                'llms_txt' => true,
                'indexnow_key' => $indexNowKey,
            ],
        ];

        if ($this->publicPath !== $this->basePath . '/public') {
            $configArray['paths'] = [
                'public' => $this->publicPath,
                'uploads' => $this->publicPath . '/uploads',
            ];
        }

        try {
            $this->writeConfigFile($configArray);
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'errors' => ['_global' => 'config.php yazılamadı: ' . $e->getMessage()],
            ];
        }

        // Write permanent setup lock (0600) so even config loss/partial edits fail-closed
        $lockPayload = json_encode([
            'installed_at' => gmdate('c'),
            'admin_path_hash' => hash('sha256', $adminPath),
            'db_driver' => $dbConfig['driver'] ?? 'sqlite',
        ], JSON_UNESCAPED_SLASHES);
        if (is_string($lockPayload)) {
            @file_put_contents($this->installLockPath, $lockPayload, LOCK_EX);
            @chmod($this->installLockPath, 0600);
        }

        // Remove temporary CSRF secret and consume one-time setup token
        $secretFile = $this->basePath . '/storage/.install_secret';
        if (is_file($secretFile)) {
            @unlink($secretFile);
        }
        $tokenFile = $this->basePath . '/storage/.install_token';
        if (is_file($tokenFile)) {
            @unlink($tokenFile);
        }
        $tokenNote = $this->basePath . '/' . InstallProfile::SETUP_TOKEN_NOTE;
        if (is_file($tokenNote)) {
            @unlink($tokenNote);
        }

        $selfDestructed = false;
        if ($selfDestruct) {
            $targets = array_values(array_unique([$this->publicInstallScriptPath, $this->installScriptPath]));
            $allRemoved = true;
            $anyRemoved = false;
            foreach ($targets as $scriptPath) {
                if (is_file($scriptPath)) {
                    if (@unlink($scriptPath)) {
                        $anyRemoved = true;
                    } else {
                        $allRemoved = false;
                    }
                }
            }
            $selfDestructed = $anyRemoved && $allRemoved;
            if (!$allRemoved) {
                $warnings[] = 'install.php dosya izinleri nedeniyle tamamen silinemedi. Güvenlik için FTP/dosya yöneticisinden hemen silin (kurulum kilidi etkinleştirildi).';
            }
        }

        return [
            'ok' => true,
            'admin_path' => '/' . $adminPath,
            'admin_url' => $siteUrl . '/' . $adminPath,
            'indexnow_key' => $indexNowKey,
            'tables_executed' => $tablesExecuted,
            'self_destructed' => $selfDestructed,
            'warnings' => $warnings,
        ];
    }

    /**
     * Handles HTTP GET/POST requests for the interactive installation wizard.
     */
    public function handle(Request $request): Response
    {
        if ($this->isInstalled) {
            return Response::error(
                HttpStatus::FORBIDDEN,
                'Kurulum zaten tamamlanmış. Güvenlik nedeniyle kurulum sihirbazı kilitlenmiştir.',
                $request->wantsJson,
            );
        }

        $csrfCookieValue = $request->cookie(self::CSRF_COOKIE);
        $csrfToken = is_string($csrfCookieValue) && $this->isValidSignedTokenFormat($csrfCookieValue)
            ? $csrfCookieValue
            : $this->generateSignedCsrfToken();

        $csrfCookie = new Cookie(
            name: self::CSRF_COOKIE,
            value: $csrfToken,
            expires: time() + 3600,
            path: '/',
            secure: $request->isSecure,
            httpOnly: true,
            sameSite: 'Strict',
        );

        if ($request->isMethod(HttpMethod::POST)) {
            $submittedToken = (string) ($request->input('_csrf') ?? $request->header('x-csrf-token') ?? '');
            if (!$this->verifyCsrfToken($csrfCookieValue, $submittedToken)) {
                if ($request->wantsJson) {
                    return Response::json([
                        'ok' => false,
                        'error' => 'Güvenlik doğrulaması (CSRF) geçersiz. Sayfayı yenileyip tekrar deneyin.',
                    ], HttpStatus::FORBIDDEN)->withNoCache();
                }

                return $this->renderWizardPage(
                    request: $request,
                    csrfToken: $csrfToken,
                    values: $this->extractSafeFormValues($request->allInput(), $request),
                    errors: ['_global' => 'Güvenlik doğrulaması (CSRF) geçersiz. Sayfayı yenileyip tekrar deneyin.'],
                    status: HttpStatus::FORBIDDEN,
                )->withCookie($csrfCookie);
            }

            if (InstallProfile::hasActiveSetupTokenRequirement($this->basePath)) {
                $setupToken = (string) ($request->input('_setup_token')
                    ?? $request->header('x-setup-token')
                    ?? $request->queryParam('setup_token')
                    ?? '');
                if (!InstallProfile::verifySetupToken($this->basePath, $setupToken)) {
                    if ($request->wantsJson) {
                        return Response::json([
                            'ok' => false,
                            'error' => 'Tek kullanımlık kurulum tokenı eksik veya geçersiz.',
                        ], HttpStatus::FORBIDDEN)->withNoCache();
                    }

                    return $this->renderWizardPage(
                        request: $request,
                        csrfToken: $csrfToken,
                        values: $this->extractSafeFormValues($request->allInput(), $request),
                        errors: ['_setup_token' => 'Tek kullanımlık kurulum tokenı eksik veya geçersiz.'],
                        status: HttpStatus::FORBIDDEN,
                    )->withCookie($csrfCookie);
                }
            }

            $action = (string) ($request->queryParam('action') ?? $request->input('action') ?? 'install');

            if ($action === 'test-db') {
                $probe = $this->testDatabase($request->allInput());
                return Response::json($probe, $probe['ok'] ? HttpStatus::OK : HttpStatus::UNPROCESSABLE_ENTITY)
                    ->withNoCache()
                    ->withCookie($csrfCookie);
            }

            $installInput = $request->allInput();
            if (!isset($installInput['_setup_token']) && $request->header('x-setup-token') !== null) {
                $installInput['_setup_token'] = (string) $request->header('x-setup-token');
            }
            $result = $this->install($installInput, selfDestruct: true);

            if ($result['ok']) {
                $expiredCookie = new Cookie(
                    name: self::CSRF_COOKIE,
                    value: '',
                    expires: time() - 3600,
                    path: '/',
                    secure: $request->isSecure,
                    httpOnly: true,
                    sameSite: 'Strict',
                );

                if ($request->wantsJson) {
                    return Response::json($result, HttpStatus::CREATED)
                        ->withNoCache()
                        ->withCookie($expiredCookie);
                }

                return $this->renderSuccessPage($result)
                    ->withCookie($expiredCookie);
            }

            if ($request->wantsJson) {
                return Response::json($result, HttpStatus::UNPROCESSABLE_ENTITY)
                    ->withNoCache()
                    ->withCookie($csrfCookie);
            }

            return $this->renderWizardPage(
                request: $request,
                csrfToken: $csrfToken,
                values: $this->extractSafeFormValues($request->allInput(), $request),
                errors: $result['errors'] ?? [],
                status: HttpStatus::UNPROCESSABLE_ENTITY,
            )->withCookie($csrfCookie);
        }

        return $this->renderWizardPage(
            request: $request,
            csrfToken: $csrfToken,
            values: $this->extractSafeFormValues([], $request),
            errors: [],
            status: HttpStatus::OK,
        )->withCookie($csrfCookie);
    }

    /**
     * Generates a signed CSRF token bound to an installer-local random secret.
     */
    public function generateSignedCsrfToken(): string
    {
        $nonce = bin2hex(random_bytes(16));
        $sig = hash_hmac('sha256', $nonce, $this->installerSecret());

        return $nonce . '.' . $sig;
    }

    /**
     * Verifies both the HMAC signature and double-submit equality using constant-time comparison.
     */
    public function verifyCsrfToken(?string $cookieToken, string $submittedToken): bool
    {
        if ($cookieToken === null || $cookieToken === '' || $submittedToken === '') {
            return false;
        }

        if (!hash_equals($cookieToken, $submittedToken)) {
            return false;
        }

        if (!$this->isValidSignedTokenFormat($submittedToken)) {
            return false;
        }

        [$nonce, $sig] = explode('.', $submittedToken, 2);
        $expectedSig = hash_hmac('sha256', $nonce, $this->installerSecret());

        return hash_equals($expectedSig, $sig);
    }

    private function isValidSignedTokenFormat(string $token): bool
    {
        return preg_match('/^[a-f0-9]{32}\.[a-f0-9]{64}$/', $token) === 1;
    }

    private function installerSecret(): string
    {
        $secretFile = $this->basePath . '/storage/.install_secret';

        if (FilesystemProbe::isReadableFile($secretFile)) {
            $existing = trim((string) @file_get_contents($secretFile));
            if (strlen($existing) >= 32) {
                return $existing;
            }
        }

        $secret = bin2hex(random_bytes(32));
        $dir = dirname($secretFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        @file_put_contents($secretFile, $secret, LOCK_EX);
        @chmod($secretFile, 0600);

        return $secret;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function extractDbConfig(array $input): array
    {
        $driver = DatabaseDriver::fromString((string) ($input['db_driver'] ?? 'mysql'));

        if ($driver === DatabaseDriver::SQLITE) {
            $rawPath = trim((string) ($input['sqlite_path'] ?? 'storage/database.sqlite'));
            $resolvedPath = str_starts_with($rawPath, '/') || $rawPath === ':memory:'
                ? $rawPath
                : $this->basePath . '/' . ltrim($rawPath, '/');

            return [
                'driver' => 'sqlite',
                'sqlite_path' => $resolvedPath,
                'sqlite' => [
                    'journal_mode' => 'WAL',
                    'synchronous' => 'NORMAL',
                    'busy_timeout' => 5000,
                    'cache_size' => -16384,
                    'temp_store' => 'MEMORY',
                    'foreign_keys' => true,
                    'wal_autocheckpoint' => 1000,
                ],
            ];
        }

        return [
            'driver' => 'mysql',
            'host' => trim((string) ($input['db_host'] ?? '127.0.0.1')),
            'port' => (int) ($input['db_port'] ?? 3306),
            'database' => trim((string) ($input['db_name'] ?? '')),
            'username' => trim((string) ($input['db_user'] ?? '')),
            'password' => (string) ($input['db_pass'] ?? ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
        ];
    }

    /**
     * Writes config.php atomically with strict_types header and restrictive file permissions.
     *
     * @param array<string, mixed> $config
     */
    private function writeConfigFile(array $config): void
    {
        $export = self::exportPhpArray($config, 0);
        $content = "<?php\n\ndeclare(strict_types=1);\n\n/**\n * Otomatik oluşturulan sistem konfigürasyonu (" . gmdate('c') . ").\n */\nreturn " . $export . ";\n";

        $tmpFile = $this->basePath . '/config.php.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmpFile, $content, LOCK_EX) === false) {
            throw new RuntimeException('Geçici konfigürasyon dosyası yazılamadı.');
        }

        @chmod($tmpFile, 0600);

        if (!rename($tmpFile, $this->configFilePath)) {
            @unlink($tmpFile);
            throw new RuntimeException('config.php hedef konuma taşınamadı.');
        }
    }

    /**
     * Formats an array into clean, modern short-syntax PHP array notation.
     *
     * @param array<int|string, mixed> $array
     */
    private static function exportPhpArray(array $array, int $indent): string
    {
        if ($array === []) {
            return '[]';
        }

        $pad = str_repeat('    ', $indent + 1);
        $closePad = str_repeat('    ', $indent);
        $isList = array_is_list($array);
        $lines = [];

        foreach ($array as $key => $value) {
            $exportedValue = match (true) {
                is_array($value) => self::exportPhpArray($value, $indent + 1),
                is_bool($value) => $value ? 'true' : 'false',
                $value === null => 'null',
                is_int($value), is_float($value) => (string) $value,
                default => var_export((string) $value, true),
            };

            if ($isList) {
                $lines[] = $pad . $exportedValue . ',';
            } else {
                $lines[] = $pad . var_export($key, true) . ' => ' . $exportedValue . ',';
            }
        }

        return "[\n" . implode("\n", $lines) . "\n" . $closePad . ']';
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private function extractSafeFormValues(array $input, Request $request): array
    {
        $detectedUrl = $request->scheme . '://' . $request->host;
        $defaultDriver = extension_loaded('pdo_sqlite') ? 'sqlite' : 'mysql';

        return [
            'site_name' => trim((string) ($input['site_name'] ?? 'HiderBlog')),
            'site_url' => trim((string) ($input['site_url'] ?? $detectedUrl)),
            'timezone' => trim((string) ($input['timezone'] ?? 'Europe/Istanbul')),
            'locale' => trim((string) ($input['locale'] ?? 'tr')),
            'db_driver' => strtolower(trim((string) ($input['db_driver'] ?? $defaultDriver))),
            'db_host' => trim((string) ($input['db_host'] ?? '127.0.0.1')),
            'db_port' => (string) ((int) ($input['db_port'] ?? 3306)),
            'db_name' => trim((string) ($input['db_name'] ?? '')),
            'db_user' => trim((string) ($input['db_user'] ?? '')),
            'sqlite_path' => trim((string) ($input['sqlite_path'] ?? 'storage/database.sqlite')),
            'admin_path' => trim((string) ($input['admin_path'] ?? self::generateAdminPath())),
            'admin_username' => trim((string) ($input['admin_username'] ?? 'admin')),
            'admin_email' => trim((string) ($input['admin_email'] ?? '')),
            'admin_display_name' => trim((string) ($input['admin_display_name'] ?? 'Site Yöneticisi')),
        ];
    }

    /**
     * Determines which wizard step (1-4) should be opened first when validation errors occur.
     *
     * @param array<string, string> $errors
     */
    private static function resolveInitialStep(array $errors, bool $canInstall): int
    {
        if (!$canInstall) {
            return 1;
        }

        if ($errors === []) {
            return 1;
        }

        $stepMap = [
            2 => ['db_driver', 'db_host', 'db_port', 'db_name', 'db_user', 'db_pass', 'sqlite_path'],
            3 => ['site_name', 'site_url', 'locale', 'timezone', 'admin_path'],
            4 => ['admin_username', 'admin_display_name', 'admin_email', 'admin_password', 'admin_password_confirm', '_setup_token'],
        ];

        foreach ($stepMap as $step => $fields) {
            foreach ($fields as $field) {
                if (isset($errors[$field])) {
                    return $step;
                }
            }
        }

        return isset($errors['_global']) ? 4 : 1;
    }

    /**
     * Renders the zero-dependency, 4-step HTML5 + CSS3 + Vanilla ES6+ installation wizard.
     *
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function renderWizardPage(
        Request $request,
        string $csrfToken,
        array $values,
        array $errors,
        HttpStatus $status,
    ): Response {
        $checks = $this->checkRequirements();
        $canInstall = $this->requirementsMet($checks);
        $initialStep = self::resolveInitialStep($errors, $canInstall);

        $e = static fn(string $v): string => Response::escape($v);
        $fieldErr = static function (string $key) use ($errors, $e): string {
            if (!isset($errors[$key])) {
                return '';
            }
            return '<span class="field-error" role="alert">' . $e($errors[$key]) . '</span>';
        };

        $passedCount = 0;
        $mandatoryTotal = 0;
        $mandatoryPassed = 0;
        $checksRows = '';
        foreach ($checks as $check) {
            if ($check->passed) {
                $passedCount++;
            }
            if ($check->required) {
                $mandatoryTotal++;
                if ($check->passed) {
                    $mandatoryPassed++;
                }
            }
            $badgeClass = $check->passed ? 'badge-ok' : ($check->required ? 'badge-fail' : 'badge-warn');
            $badgeText = $check->passed ? 'Uygun' : ($check->required ? 'Zorunlu Eksik' : 'Önerilen');
            $hintHtml = !$check->passed && $check->hint !== ''
                ? '<div class="check-hint">' . $e($check->hint) . '</div>'
                : '';

            $checksRows .= sprintf(
                '<tr><td><strong>%s</strong>%s</td><td>%s</td><td>%s</td><td><span class="badge %s">%s</span></td></tr>',
                $e($check->label),
                $hintHtml,
                $e($check->current),
                $e($check->expected),
                $badgeClass,
                $badgeText,
            );
        }

        $envSummaryHtml = $canInstall
            ? sprintf(
                '<div class="alert alert-ok" role="status"><strong>Sunucu hazır:</strong> Zorunlu gereksinimlerin tamamı (%d/%d) karşılanıyor. Kuruluma devam edebilirsiniz.</div>',
                $mandatoryPassed,
                $mandatoryTotal,
            )
            : sprintf(
                '<div class="alert alert-danger" role="alert"><strong>Eksik gereksinim:</strong> Zorunlu maddelerden %d/%d tanesi uygun. Devam etmek için kırmızı maddeleri giderin.</div>',
                $mandatoryPassed,
                $mandatoryTotal,
            );

        $globalErrorHtml = '';
        if (isset($errors['_global'])) {
            $globalErrorHtml = '<div class="alert alert-danger" role="alert">' . $e($errors['_global']) . '</div>';
        }

        $hasMysql = extension_loaded('pdo_mysql');
        $hasSqlite = extension_loaded('pdo_sqlite');
        $mysqlChecked = $values['db_driver'] === 'mysql' ? 'checked' : '';
        $sqliteChecked = $values['db_driver'] === 'sqlite' ? 'checked' : '';
        $mysqlDisabledAttr = $hasMysql ? '' : 'disabled';
        $sqliteDisabledAttr = $hasSqlite ? '' : 'disabled';
        $mysqlNote = $hasMysql ? 'Yüksek trafikli üretim sunucuları için.' : 'Sunucuda pdo_mysql yüklü değil.';
        $sqliteNote = $hasSqlite ? 'Tek dosya (WAL), harici sunucu gerekmez — hızlı başlangıç.' : 'Sunucuda pdo_sqlite yüklü değil.';

        $trSelected = $values['locale'] === 'tr' ? 'selected' : '';
        $enSelected = $values['locale'] === 'en' ? 'selected' : '';
        $nextDisabledAttr = $canInstall ? '' : 'disabled';
        $submitDisabled = $canInstall ? '' : 'disabled';

        $timezones = ['Europe/Istanbul', 'UTC', 'Europe/London', 'Europe/Berlin', 'America/New_York', 'America/Los_Angeles', 'Asia/Tokyo'];
        if (!in_array($values['timezone'], $timezones, true)) {
            array_unshift($timezones, $values['timezone']);
        }
        $tzOptions = '';
        foreach ($timezones as $tz) {
            $sel = $tz === $values['timezone'] ? ' selected' : '';
            $tzOptions .= '<option value="' . $e($tz) . '"' . $sel . '>' . $e($tz) . '</option>';
        }

        $safeCsrf = $e($csrfToken);
        $nonceAttr = $request->cspNonce !== '' ? ' nonce="' . $e($request->cspNonce) . '"' : '';
        $actionUrl = $e('/install.php');
        $reservedJson = (string) json_encode(self::RESERVED_ADMIN_SLUGS, JSON_UNESCAPED_SLASHES);
        $previewAdminUrl = rtrim($values['site_url'], '/') . '/' . ltrim($values['admin_path'], '/');
        $requiresSetupToken = InstallProfile::hasActiveSetupTokenRequirement($this->basePath);
        $prefilledSetupToken = (string) ($request->input('_setup_token') ?? $request->queryParam('setup_token') ?? '');
        $setupTokenFieldHtml = $requiresSetupToken
            ? '<div class="field full">'
                . '<label for="setup_token">Kurulum anahtarı</label>'
                . '<small>Güvenlik için kurulumu yalnızca dosyalara erişebilen kişi yapabilir. Barındırma panelinizin Dosya Yöneticisi\'nde <code>storage/kurulum-anahtari.txt</code> dosyasını açıp içindeki anahtarı buraya yapıştırın.</small>'
                . '<input id="setup_token" name="_setup_token" type="password" value="' . $e($prefilledSetupToken) . '" autocomplete="off" required>'
                . $fieldErr('_setup_token')
                . '</div>'
            : '';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>HiderBlog &mdash; Kurulum Sihirbazı</title>
<script{$nonceAttr}>document.documentElement.classList.add('js-wizard');</script>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--card:#ffffff;--subtle:#f1f5f9;--fg:#0f172a;--muted:#475569;--border:#e2e8f0;--accent:#2563eb;--accent-hover:#1d4ed8;--accent-soft:#eff6ff;--ok:#15803d;--ok-bg:#dcfce7;--warn:#a16207;--warn-bg:#fef9c3;--err:#b91c1c;--err-bg:#fee2e2;--input-bg:#ffffff;--shadow:0 12px 32px -16px rgba(15,23,42,.14)}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--card:#111827;--subtle:#0f172a;--fg:#f1f5f9;--muted:#94a3b8;--border:#1e293b;--accent:#3b82f6;--accent-hover:#60a5fa;--accent-soft:rgba(59,130,246,.14);--ok:#4ade80;--ok-bg:#052e16;--warn:#facc15;--warn-bg:#422006;--err:#f87171;--err-bg:#450a0a;--input-bg:#0f172a;--shadow:0 16px 36px -16px rgba(0,0,0,.55)}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;padding:2rem 1rem 3.5rem;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;line-height:1.55}
.shell{max-width:46rem;margin:0 auto;display:grid;gap:1.25rem}
header{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.75rem}
.brand h1{margin:0;font-size:1.55rem;letter-spacing:-.025em}
.brand p{margin:.2rem 0 0;color:var(--muted);font-size:.9rem}
.stepper{display:grid;grid-template-columns:repeat(4,1fr);gap:.5rem;padding:.55rem;background:var(--card);border:1px solid var(--border);border-radius:14px;box-shadow:var(--shadow)}
.step-tab{appearance:none;background:transparent;border:1px solid transparent;border-radius:10px;padding:.55rem .65rem;display:flex;align-items:center;gap:.55rem;text-align:left;color:var(--muted);font:inherit;cursor:pointer;transition:background .15s ease,border-color .15s ease,color .15s ease}
.step-tab:hover:not(:disabled){background:var(--subtle);color:var(--fg)}
.step-tab:disabled{opacity:.55;cursor:not-allowed}
.step-tab.is-active{background:var(--accent-soft);border-color:var(--accent);color:var(--fg)}
.step-tab.is-done{color:var(--fg)}
.step-tab.is-error{border-color:var(--err);color:var(--err)}
.step-dot{flex:0 0 auto;width:1.65rem;height:1.65rem;border-radius:999px;display:grid;place-items:center;font-size:.8rem;font-weight:700;background:var(--subtle);color:var(--muted);border:1px solid var(--border)}
.step-tab.is-active .step-dot{background:var(--accent);border-color:var(--accent);color:#fff}
.step-tab.is-done .step-dot{background:var(--ok);border-color:var(--ok);color:#fff}
.step-tab.is-error .step-dot{background:var(--err);border-color:var(--err);color:#fff}
.step-meta{display:flex;flex-direction:column;min-width:0}
.step-kicker{font-size:.68rem;text-transform:uppercase;letter-spacing:.05em;opacity:.75;line-height:1.1}
.step-label{font-size:.85rem;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.progress-track{height:4px;border-radius:999px;background:var(--border);overflow:hidden}
.progress-fill{height:100%;width:25%;background:var(--accent);border-radius:999px;transition:width .25s ease}
.card{background:var(--card);border:1px solid var(--border);border-radius:16px;padding:1.65rem;box-shadow:var(--shadow)}
.js-wizard .step-panel{display:none}
.js-wizard .step-panel.is-active{display:block;animation:stepIn .18s ease}
@keyframes stepIn{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:none}}
@media(prefers-reduced-motion:reduce){.js-wizard .step-panel.is-active{animation:none}.progress-fill{transition:none}}
.step-head{margin-bottom:1.25rem}
.step-head h2{margin:0;font-size:1.25rem;letter-spacing:-.015em}
.step-head p{margin:.3rem 0 0;color:var(--muted);font-size:.9rem}
table{width:100%;border-collapse:collapse;font-size:.88rem}
th,td{padding:.55rem .5rem;border-bottom:1px solid var(--border);text-align:left;vertical-align:top}
th{color:var(--muted);font-weight:600;font-size:.75rem;text-transform:uppercase;letter-spacing:.04em}
tr:last-child td{border-bottom:none}
.check-hint{font-size:.78rem;color:var(--muted);margin-top:.2rem}
.badge{display:inline-block;padding:.15rem .55rem;border-radius:999px;font-size:.76rem;font-weight:600;white-space:nowrap}
.badge-ok{background:var(--ok-bg);color:var(--ok)}
.badge-warn{background:var(--warn-bg);color:var(--warn)}
.badge-fail{background:var(--err-bg);color:var(--err)}
.driver-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(14rem,1fr));gap:.85rem;margin-bottom:1.15rem}
.driver-card{position:relative;display:flex;align-items:flex-start;gap:.75rem;padding:1rem;border:1.5px solid var(--border);border-radius:12px;background:var(--subtle);cursor:pointer;transition:border-color .15s ease,background .15s ease}
.driver-card:has(input:checked){border-color:var(--accent);background:var(--accent-soft)}
.driver-card:has(input:disabled){opacity:.5;cursor:not-allowed}
.driver-card input{width:auto;margin:.2rem 0 0;accent-color:var(--accent)}
.driver-title{display:block;font-weight:700;font-size:.95rem}
.driver-desc{display:block;font-size:.8rem;color:var(--muted);margin-top:.15rem}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(14rem,1fr));gap:1rem}
.field{display:flex;flex-direction:column;gap:.35rem}
.field.full{grid-column:1/-1}
.field label{font-size:.86rem;font-weight:600}
.field small{font-size:.78rem;color:var(--muted)}
input,select{width:100%;padding:.62rem .78rem;border:1px solid var(--border);border-radius:9px;background:var(--input-bg);color:var(--fg);font:inherit;font-size:.94rem}
input:focus,select:focus{outline:2px solid var(--accent);outline-offset:1px;border-color:var(--accent)}
input[aria-invalid="true"],select[aria-invalid="true"]{border-color:var(--err)}
.input-row{display:flex;gap:.5rem;align-items:stretch}
.input-row input{flex:1}
.security-box{margin-top:1rem;padding:1rem;border:1px solid var(--border);border-radius:12px;background:var(--subtle)}
.url-preview{display:inline-block;margin-top:.35rem;padding:.2rem .5rem;border-radius:6px;background:var(--card);border:1px solid var(--border);font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.8rem;word-break:break-all}
.summary-box{margin-top:1.15rem;padding:1rem 1.1rem;border:1px solid var(--border);border-radius:12px;background:var(--subtle)}
.summary-box h3{margin:0 0 .65rem;font-size:.86rem;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.summary-list{display:grid;grid-template-columns:auto 1fr;gap:.35rem 1rem;margin:0;font-size:.88rem}
.summary-list dt{color:var(--muted);font-weight:600}
.summary-list dd{margin:0;font-weight:600;word-break:break-all}
.pw-meter{height:5px;border-radius:999px;background:var(--border);overflow:hidden;margin-top:.2rem}
.pw-meter-bar{height:100%;width:0;border-radius:999px;transition:width .2s ease,background .2s ease}
.pw-hint{font-size:.78rem;color:var(--muted);min-height:1.1rem}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:.4rem;padding:.65rem 1.2rem;border:1px solid transparent;border-radius:10px;font:inherit;font-size:.92rem;font-weight:600;cursor:pointer;transition:background .15s ease,border-color .15s ease}
.btn-primary{background:var(--accent);color:#fff}
.btn-primary:hover:not(:disabled){background:var(--accent-hover)}
.btn-secondary{background:transparent;border-color:var(--border);color:var(--fg)}
.btn-secondary:hover:not(:disabled){background:var(--subtle)}
.btn-sm{padding:.48rem .85rem;font-size:.84rem}
.btn:disabled{opacity:.5;cursor:not-allowed}
.alert{padding:.85rem 1rem;border-radius:11px;font-size:.9rem;margin-bottom:1rem}
.alert-danger{background:var(--err-bg);color:var(--err)}
.alert-ok{background:var(--ok-bg);color:var(--ok)}
.field-error{font-size:.8rem;color:var(--err);font-weight:500}
.probe-bar{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:.75rem;margin-top:1rem;padding:.8rem .95rem;border:1px dashed var(--border);border-radius:11px;background:var(--subtle)}
.db-probe{font-size:.86rem;font-weight:500;flex:1;min-width:12rem}
.step-footer{display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:.75rem;margin-top:1.5rem;padding-top:1.15rem;border-top:1px solid var(--border)}
.step-footer-note{font-size:.8rem;color:var(--muted)}
.hidden{display:none!important}
@media(max-width:640px){
  .stepper{grid-template-columns:repeat(2,1fr)}
  .card{padding:1.2rem}
}
</style>
</head>
<body>
<main class="shell">
<header>
<div class="brand">
<h1>HiderBlog Kurulum Sihirbazı</h1>
<p>PHP 8.4+ Sıfır Bağımlılıklı Modüler Blog Motoru &mdash; 4 Adımda Hızlı Kurulum</p>
</div>
<span class="badge badge-ok">PHP {$e(PHP_VERSION)}</span>
</header>

<nav class="stepper" aria-label="Kurulum adımları" id="wizard-stepper">
<button type="button" class="step-tab is-active" data-step-target="1" aria-current="step">
<span class="step-dot">1</span>
<span class="step-meta"><span class="step-kicker">Adım 1</span><span class="step-label">Sunucu</span></span>
</button>
<button type="button" class="step-tab" data-step-target="2" {$nextDisabledAttr}>
<span class="step-dot">2</span>
<span class="step-meta"><span class="step-kicker">Adım 2</span><span class="step-label">Veritabanı</span></span>
</button>
<button type="button" class="step-tab" data-step-target="3" {$nextDisabledAttr}>
<span class="step-dot">3</span>
<span class="step-meta"><span class="step-kicker">Adım 3</span><span class="step-label">Site &amp; Güvenlik</span></span>
</button>
<button type="button" class="step-tab" data-step-target="4" {$nextDisabledAttr}>
<span class="step-dot">4</span>
<span class="step-meta"><span class="step-kicker">Adım 4</span><span class="step-label">Yönetici</span></span>
</button>
</nav>

<div class="progress-track" aria-hidden="true"><div class="progress-fill" id="wizard-progress"></div></div>

{$globalErrorHtml}

<form method="post" action="{$actionUrl}" id="install-form" data-initial-step="{$initialStep}" data-can-install="{$e($canInstall ? '1' : '0')}" novalidate>
<input type="hidden" name="_csrf" value="{$safeCsrf}">
<input type="hidden" name="action" value="install">

<!-- ADIM 1: SUNUCU KONTROLÜ -->
<section class="card step-panel is-active" data-step="1" aria-labelledby="heading-step-1">
<div class="step-head">
<h2 id="heading-step-1">1. Sunucu Uyumluluk Kontrolü</h2>
<p>Kuruluma başlamadan önce PHP sürümü, eklentiler ve klasör yazma izinleri doğrulandı ({$passedCount}/{$e((string) count($checks))} uygun).</p>
</div>
{$envSummaryHtml}
<div style="overflow-x:auto">
<table>
<thead><tr><th>Bileşen</th><th>Mevcut</th><th>Gereksinim</th><th>Durum</th></tr></thead>
<tbody>{$checksRows}</tbody>
</table>
</div>
<div class="step-footer">
<span class="step-footer-note">Tüm zorunlu maddeler yeşil olduğunda sonraki adıma geçebilirsiniz.</span>
<button type="button" class="btn btn-primary" data-next-step="2" {$nextDisabledAttr}>İleri: Veritabanı &rarr;</button>
</div>
</section>

<!-- ADIM 2: VERİTABANI -->
<section class="card step-panel" data-step="2" aria-labelledby="heading-step-2">
<div class="step-head">
<h2 id="heading-step-2">2. Veritabanı Yapılandırması</h2>
<p>Hızlı yerel/küçük kurulumlar için <strong>SQLite 3</strong>, yüksek trafikli sunucular için <strong>MySQL / MariaDB</strong> seçin.</p>
</div>

<div class="driver-grid" role="radiogroup" aria-label="Veritabanı sürücüsü">
<label class="driver-card">
<input type="radio" name="db_driver" value="sqlite" {$sqliteChecked} {$sqliteDisabledAttr}>
<span>
<span class="driver-title">SQLite 3 (Önerilen Hızlı Kurulum)</span>
<span class="driver-desc">{$e($sqliteNote)}</span>
</span>
</label>
<label class="driver-card">
<input type="radio" name="db_driver" value="mysql" {$mysqlChecked} {$mysqlDisabledAttr}>
<span>
<span class="driver-title">MySQL 8+ / MariaDB 10.6+</span>
<span class="driver-desc">{$e($mysqlNote)}</span>
</span>
</label>
</div>
{$fieldErr('db_driver')}

<div id="mysql-fields" class="grid">
<div class="field">
<label for="db_host">Sunucu (Host)</label>
<input id="db_host" name="db_host" type="text" value="{$e($values['db_host'])}" autocomplete="off" required>
{$fieldErr('db_host')}
</div>
<div class="field">
<label for="db_port">Port</label>
<input id="db_port" name="db_port" type="number" min="1" max="65535" value="{$e($values['db_port'])}" required>
{$fieldErr('db_port')}
</div>
<div class="field">
<label for="db_name">Veritabanı Adı</label>
<input id="db_name" name="db_name" type="text" value="{$e($values['db_name'])}" autocomplete="off" required>
{$fieldErr('db_name')}
</div>
<div class="field">
<label for="db_user">Veritabanı Kullanıcısı</label>
<input id="db_user" name="db_user" type="text" value="{$e($values['db_user'])}" autocomplete="off" required>
{$fieldErr('db_user')}
</div>
<div class="field full">
<label for="db_pass">Veritabanı Şifresi</label>
<input id="db_pass" name="db_pass" type="password" value="" autocomplete="new-password">
</div>
</div>

<div id="sqlite-fields" class="grid hidden">
<div class="field full">
<label for="sqlite_path">SQLite Dosya Yolu</label>
<input id="sqlite_path" name="sqlite_path" type="text" value="{$e($values['sqlite_path'])}" autocomplete="off" required>
<small>Önerilen: <code>storage/database.sqlite</code> (doğrudan web erişimine kapalı dizin)</small>
{$fieldErr('sqlite_path')}
</div>
</div>

<div class="probe-bar">
<button type="button" id="test-db-btn" class="btn btn-secondary btn-sm">Bağlantıyı Test Et</button>
<div id="db-probe-result" class="db-probe" aria-live="polite">Devam etmeden önce bağlantıyı test etmeniz önerilir.</div>
</div>

<div class="step-footer">
<button type="button" class="btn btn-secondary" data-prev-step="1">&larr; Geri</button>
<button type="button" class="btn btn-primary" data-next-step="3">İleri: Site &amp; Güvenlik &rarr;</button>
</div>
</section>

<!-- ADIM 3: SİTE & GİZLİ ADMİN YOLU -->
<section class="card step-panel" data-step="3" aria-labelledby="heading-step-3">
<div class="step-head">
<h2 id="heading-step-3">3. Site Bilgileri ve Gizli Admin Yolu</h2>
<p>Temel yayın ayarlarınızı ve klasik <code>/wp-admin</code> taramalarına karşı özel yönetim adresinizi belirleyin.</p>
</div>

<div class="grid">
<div class="field">
<label for="site_name">Site Adı</label>
<input id="site_name" name="site_name" type="text" value="{$e($values['site_name'])}" maxlength="120" required>
{$fieldErr('site_name')}
</div>
<div class="field">
<label for="site_url">Site Adresi (URL)</label>
<input id="site_url" name="site_url" type="url" value="{$e($values['site_url'])}" required>
{$fieldErr('site_url')}
</div>
<div class="field">
<label for="locale">Varsayılan Dil</label>
<select id="locale" name="locale">
<option value="tr" {$trSelected}>Türkçe (tr)</option>
<option value="en" {$enSelected}>English (en)</option>
</select>
{$fieldErr('locale')}
</div>
<div class="field">
<label for="timezone">Zaman Dilimi</label>
<select id="timezone" name="timezone">{$tzOptions}</select>
{$fieldErr('timezone')}
</div>
</div>

<div class="security-box">
<div class="field">
<label for="admin_path">Özel Gizli Admin URL Yolu</label>
<div class="input-row">
<input id="admin_path" name="admin_path" type="text" value="{$e($values['admin_path'])}" pattern="[a-z0-9][a-z0-9\-]{2,46}[a-z0-9]" autocomplete="off" required>
<button type="button" id="regen-admin-path" class="btn btn-secondary btn-sm">Rastgele Üret</button>
</div>
<small>Yönetim paneliniz şu adresten açılacaktır (not alın):</small>
<div><span class="url-preview" id="admin-url-preview">{$e($previewAdminUrl)}</span></div>
{$fieldErr('admin_path')}
</div>
</div>

<div class="step-footer">
<button type="button" class="btn btn-secondary" data-prev-step="2">&larr; Geri</button>
<button type="button" class="btn btn-primary" data-next-step="4">İleri: Yönetici Hesabı &rarr;</button>
</div>
</section>

<!-- ADIM 4: YÖNETİCİ HESABI & ONAY -->
<section class="card step-panel" data-step="4" aria-labelledby="heading-step-4">
<div class="step-head">
<h2 id="heading-step-4">4. Yönetici Hesabı ve Kurulum Onayı</h2>
<p>İlk süper yönetici hesabınızı oluşturun. Şifreniz Argon2id / Bcrypt ile güvenle özetlenir.</p>
</div>

<div class="grid">
<div class="field">
<label for="admin_username">Yönetici Kullanıcı Adı</label>
<input id="admin_username" name="admin_username" type="text" value="{$e($values['admin_username'])}" pattern="[a-zA-Z0-9_.\-]{3,60}" autocomplete="username" required>
{$fieldErr('admin_username')}
</div>
<div class="field">
<label for="admin_display_name">Görünen Ad</label>
<input id="admin_display_name" name="admin_display_name" type="text" value="{$e($values['admin_display_name'])}" maxlength="120" autocomplete="name" required>
{$fieldErr('admin_display_name')}
</div>
<div class="field full">
<label for="admin_email">Yönetici E-posta</label>
<input id="admin_email" name="admin_email" type="email" value="{$e($values['admin_email'])}" autocomplete="email" required>
{$fieldErr('admin_email')}
</div>
<div class="field">
<label for="admin_password">Yönetici Şifresi (en az 10 karakter)</label>
<div class="input-row">
<input id="admin_password" name="admin_password" type="password" minlength="10" autocomplete="new-password" required>
<button type="button" class="btn btn-secondary btn-sm" id="toggle-pw">Göster</button>
</div>
<div class="pw-meter" aria-hidden="true"><div class="pw-meter-bar" id="pw-meter-bar"></div></div>
<span class="pw-hint" id="pw-hint" aria-live="polite"></span>
{$fieldErr('admin_password')}
</div>
<div class="field">
<label for="admin_password_confirm">Şifre Tekrar</label>
<input id="admin_password_confirm" name="admin_password_confirm" type="password" minlength="10" autocomplete="new-password" required>
<span class="pw-hint" id="pw-match-hint" aria-live="polite"></span>
{$fieldErr('admin_password_confirm')}
</div>
{$setupTokenFieldHtml}
</div>

<div class="summary-box" aria-label="Kurulum özeti">
<h3>Kurulum Özeti</h3>
<dl class="summary-list">
<dt>Veritabanı</dt><dd id="sum-db">-</dd>
<dt>Site</dt><dd id="sum-site">-</dd>
<dt>Gizli Admin</dt><dd id="sum-admin">-</dd>
</dl>
</div>

<div class="step-footer">
<button type="button" class="btn btn-secondary" data-prev-step="3">&larr; Geri</button>
<div style="display:flex;align-items:center;gap:.85rem;flex-wrap:wrap">
<span class="step-footer-note">Kurulum sonunda <code>install.php</code> otomatik silinir.</span>
<button type="submit" id="submit-install" class="btn btn-primary" {$submitDisabled}>Kurulumu Tamamla</button>
</div>
</div>
</section>
</form>
</main>

<script{$nonceAttr}>
(() => {
  const form = document.getElementById('install-form');
  const panels = Array.from(form.querySelectorAll('.step-panel'));
  const tabs = Array.from(document.querySelectorAll('.step-tab'));
  const progressFill = document.getElementById('wizard-progress');
  const driverInputs = Array.from(form.querySelectorAll('input[name="db_driver"]'));
  const mysqlBox = document.getElementById('mysql-fields');
  const sqliteBox = document.getElementById('sqlite-fields');
  const testBtn = document.getElementById('test-db-btn');
  const probeEl = document.getElementById('db-probe-result');
  const siteNameEl = document.getElementById('site_name');
  const siteUrlEl = document.getElementById('site_url');
  const adminInput = document.getElementById('admin_path');
  const adminPreviewEl = document.getElementById('admin-url-preview');
  const regenBtn = document.getElementById('regen-admin-path');
  const pwInput = document.getElementById('admin_password');
  const pwConfirmInput = document.getElementById('admin_password_confirm');
  const togglePwBtn = document.getElementById('toggle-pw');
  const pwBar = document.getElementById('pw-meter-bar');
  const pwHint = document.getElementById('pw-hint');
  const pwMatchHint = document.getElementById('pw-match-hint');
  const submitBtn = document.getElementById('submit-install');
  const sumDb = document.getElementById('sum-db');
  const sumSite = document.getElementById('sum-site');
  const sumAdmin = document.getElementById('sum-admin');
  const canInstall = form.dataset.canInstall === '1';
  const reservedSlugs = new Set({$reservedJson});

  let currentStep = Math.min(4, Math.max(1, parseInt(form.dataset.initialStep || '1', 10)));
  let highestStep = currentStep;

  const getDriver = () => {
    const checked = driverInputs.find((el) => el.checked);
    return checked ? checked.value : 'sqlite';
  };

  const setFieldError = (input, message) => {
    const field = input.closest('.field');
    if (!field) return;
    let errEl = field.querySelector('.client-error');
    if (message) {
      input.setAttribute('aria-invalid', 'true');
      if (!errEl) {
        errEl = document.createElement('span');
        errEl.className = 'field-error client-error';
        errEl.setAttribute('role', 'alert');
        field.appendChild(errEl);
      }
      errEl.textContent = message;
    } else {
      input.removeAttribute('aria-invalid');
      if (errEl) errEl.remove();
    }
  };

  const clearStepErrors = (stepNum) => {
    const panel = panels[stepNum - 1];
    if (!panel) return;
    panel.querySelectorAll('.client-error').forEach((el) => el.remove());
    panel.querySelectorAll('[aria-invalid="true"]').forEach((el) => el.removeAttribute('aria-invalid'));
  };

  const syncDriverUI = () => {
    const isSqlite = getDriver() === 'sqlite';
    mysqlBox.classList.toggle('hidden', isSqlite);
    sqliteBox.classList.toggle('hidden', !isSqlite);
    mysqlBox.querySelectorAll('input').forEach((el) => { el.disabled = isSqlite; });
    sqliteBox.querySelectorAll('input').forEach((el) => { el.disabled = !isSqlite; });
    updateSummary();
  };

  const updateAdminPreview = () => {
    const base = (siteUrlEl.value || '').trim().replace(/\/+$/, '') || window.location.origin;
    const slug = (adminInput.value || '').trim().replace(/^\/+|\/+$/g, '');
    adminPreviewEl.textContent = base + '/' + (slug || 'ozel-panel');
    updateSummary();
  };

  const updateSummary = () => {
    const driver = getDriver();
    if (driver === 'sqlite') {
      const pathVal = (document.getElementById('sqlite_path').value || 'storage/database.sqlite').trim();
      sumDb.textContent = 'SQLite 3 (' + pathVal + ')';
    } else {
      const host = (document.getElementById('db_host').value || '127.0.0.1').trim();
      const dbName = (document.getElementById('db_name').value || '?').trim();
      sumDb.textContent = 'MySQL / MariaDB (' + host + ' / ' + dbName + ')';
    }
    const sName = (siteNameEl.value || '').trim() || '-';
    const sUrl = (siteUrlEl.value || '').trim().replace(/\/+$/, '') || '';
    sumSite.textContent = sUrl ? sName + ' (' + sUrl + ')' : sName;
    const slug = (adminInput.value || '').trim().replace(/^\/+|\/+$/g, '');
    sumAdmin.textContent = '/' + (slug || '...');
  };

  const validateStep = (stepNum) => {
    clearStepErrors(stepNum);
    if (stepNum === 1) {
      return canInstall;
    }

    const panel = panels[stepNum - 1];
    let firstInvalid = null;
    const fail = (input, msg) => {
      setFieldError(input, msg);
      if (!firstInvalid) firstInvalid = input;
    };

    if (stepNum === 2) {
      if (getDriver() === 'sqlite') {
        const sp = document.getElementById('sqlite_path');
        const v = sp.value.trim();
        if (!v || v.includes('..')) {
          fail(sp, 'Geçerli ve güvenli bir SQLite dosya yolu girin.');
        }
      } else {
        const host = document.getElementById('db_host');
        const port = document.getElementById('db_port');
        const dbName = document.getElementById('db_name');
        const dbUser = document.getElementById('db_user');
        if (!host.value.trim()) fail(host, 'MySQL sunucu adresi zorunludur.');
        const portNum = parseInt(port.value, 10);
        if (!portNum || portNum < 1 || portNum > 65535) fail(port, 'Geçerli bir port numarası girin (1-65535).');
        if (!dbName.value.trim()) fail(dbName, 'Veritabanı adı zorunludur.');
        if (!dbUser.value.trim()) fail(dbUser, 'Veritabanı kullanıcı adı zorunludur.');
      }
    }

    if (stepNum === 3) {
      const nameVal = siteNameEl.value.trim();
      if (!nameVal || nameVal.length > 120) fail(siteNameEl, 'Site adı 1 ile 120 karakter arasında olmalıdır.');
      const urlVal = siteUrlEl.value.trim();
      if (!/^https?:\/\/[^/\s]+/i.test(urlVal)) fail(siteUrlEl, 'Geçerli bir site adresi girin (örn. http://127.0.0.1:8080).');
      const slug = adminInput.value.trim().toLowerCase().replace(/^\/+|\/+$/g, '');
      adminInput.value = slug;
      if (!/^[a-z0-9][a-z0-9\-]{2,46}[a-z0-9]$/.test(slug)) {
        fail(adminInput, 'Özel admin yolu 4-48 karakter olmalı (küçük harf, rakam ve tire).');
      } else if (reservedSlugs.has(slug)) {
        fail(adminInput, '"' + slug + '" güvenlik nedeniyle yasaklı veya ayrılmış bir yoldur.');
      }
    }

    if (stepNum === 4) {
      const userEl = document.getElementById('admin_username');
      const dispEl = document.getElementById('admin_display_name');
      const mailEl = document.getElementById('admin_email');
      if (!/^[a-zA-Z0-9_.\-]{3,60}$/.test(userEl.value.trim())) {
        fail(userEl, 'Kullanıcı adı 3-60 karakter olmalı (harf, rakam, _, ., -).');
      }
      if (!dispEl.value.trim() || dispEl.value.trim().length > 120) {
        fail(dispEl, 'Görünen ad zorunludur.');
      }
      if (!mailEl.value.trim() || !mailEl.checkValidity()) {
        fail(mailEl, 'Geçerli bir e-posta adresi girin.');
      }
      if (pwInput.value.length < 10) {
        fail(pwInput, 'Yönetici şifresi en az 10 karakter olmalıdır.');
      } else if (pwInput.value !== pwConfirmInput.value) {
        fail(pwConfirmInput, 'Şifreler birbiriyle eşleşmiyor.');
      }
    }

    if (firstInvalid) {
      firstInvalid.focus();
      return false;
    }
    return true;
  };

  const goToStep = (targetStep, skipScroll = false) => {
    if (!canInstall && targetStep > 1) return;
    currentStep = Math.min(4, Math.max(1, targetStep));
    if (currentStep > highestStep) highestStep = currentStep;

    panels.forEach((panel, idx) => {
      const active = (idx + 1) === currentStep;
      panel.classList.toggle('is-active', active);
    });

    tabs.forEach((tab, idx) => {
      const num = idx + 1;
      const isActive = num === currentStep;
      const hasServerErr = panels[idx].querySelector('.field-error') !== null;
      const isDone = num < currentStep && !hasServerErr;
      tab.classList.toggle('is-active', isActive);
      tab.classList.toggle('is-done', isDone);
      tab.classList.toggle('is-error', hasServerErr && !isActive);
      if (isActive) {
        tab.setAttribute('aria-current', 'step');
      } else {
        tab.removeAttribute('aria-current');
      }
      const dot = tab.querySelector('.step-dot');
      if (dot) dot.textContent = isDone ? '✓' : String(num);
    });

    progressFill.style.width = (currentStep * 25) + '%';
    updateSummary();

    if (!skipScroll) {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    }
  };

  form.querySelectorAll('[data-next-step]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const next = parseInt(btn.getAttribute('data-next-step') || '1', 10);
      if (validateStep(currentStep)) {
        goToStep(next);
      }
    });
  });

  form.querySelectorAll('[data-prev-step]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const prev = parseInt(btn.getAttribute('data-prev-step') || '1', 10);
      goToStep(prev);
    });
  });

  tabs.forEach((tab) => {
    tab.addEventListener('click', () => {
      const target = parseInt(tab.getAttribute('data-step-target') || '1', 10);
      if (target === currentStep) return;
      if (target < currentStep) {
        goToStep(target);
        return;
      }
      for (let s = currentStep; s < target; s++) {
        if (!validateStep(s)) {
          goToStep(s);
          return;
        }
      }
      goToStep(target);
    });
  });

  form.addEventListener('keydown', (ev) => {
    if (ev.key === 'Enter' && ev.target instanceof HTMLInputElement && currentStep < 4) {
      ev.preventDefault();
      if (validateStep(currentStep)) {
        goToStep(currentStep + 1);
      }
    }
  });

  form.addEventListener('submit', (ev) => {
    for (let s = 1; s <= 4; s++) {
      if (!validateStep(s)) {
        ev.preventDefault();
        goToStep(s);
        return;
      }
    }
    submitBtn.disabled = true;
    submitBtn.textContent = 'Kuruluyor...';
  });

  driverInputs.forEach((el) => el.addEventListener('change', syncDriverUI));
  [siteNameEl, siteUrlEl, adminInput, document.getElementById('sqlite_path'), document.getElementById('db_host'), document.getElementById('db_name')]
    .forEach((el) => el && el.addEventListener('input', updateAdminPreview));

  regenBtn.addEventListener('click', () => {
    const bytes = new Uint8Array(4);
    crypto.getRandomValues(bytes);
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('').slice(0, 6);
    adminInput.value = 'yonetim-' + hex;
    setFieldError(adminInput, '');
    updateAdminPreview();
  });

  togglePwBtn.addEventListener('click', () => {
    const show = pwInput.type === 'password';
    pwInput.type = show ? 'text' : 'password';
    pwConfirmInput.type = show ? 'text' : 'password';
    togglePwBtn.textContent = show ? 'Gizle' : 'Göster';
  });

  const updatePasswordUI = () => {
    const val = pwInput.value;
    let score = 0;
    if (val.length >= 10) score++;
    if (val.length >= 14) score++;
    if (/[a-z]/.test(val) && /[A-Z]/.test(val)) score++;
    if (/\d/.test(val)) score++;
    if (/[^a-zA-Z0-9]/.test(val)) score++;

    if (!val) {
      pwBar.style.width = '0%';
      pwHint.textContent = '';
    } else if (val.length < 10) {
      pwBar.style.width = '25%';
      pwBar.style.background = 'var(--err)';
      pwHint.textContent = 'En az 10 karakter gerekli (' + (10 - val.length) + ' karakter kaldı).';
      pwHint.style.color = 'var(--err)';
    } else if (score <= 2) {
      pwBar.style.width = '50%';
      pwBar.style.background = 'var(--warn)';
      pwHint.textContent = 'Orta güçlükte — rakam veya sembol ekleyebilirsiniz.';
      pwHint.style.color = 'var(--warn)';
    } else {
      pwBar.style.width = score >= 4 ? '100%' : '75%';
      pwBar.style.background = 'var(--ok)';
      pwHint.textContent = score >= 4 ? 'Çok güçlü şifre.' : 'Güçlü şifre.';
      pwHint.style.color = 'var(--ok)';
    }

    if (pwConfirmInput.value) {
      if (pwConfirmInput.value === val) {
        pwMatchHint.textContent = 'Şifreler eşleşiyor.';
        pwMatchHint.style.color = 'var(--ok)';
      } else {
        pwMatchHint.textContent = 'Şifreler henüz eşleşmiyor.';
        pwMatchHint.style.color = 'var(--err)';
      }
    } else {
      pwMatchHint.textContent = '';
    }
  };
  pwInput.addEventListener('input', updatePasswordUI);
  pwConfirmInput.addEventListener('input', updatePasswordUI);

  testBtn.addEventListener('click', async () => {
    if (!validateStep(2)) return;
    testBtn.disabled = true;
    probeEl.textContent = 'Bağlantı test ediliyor...';
    probeEl.style.color = 'var(--muted)';
    try {
      const fd = new FormData(form);
      fd.set('action', 'test-db');
      const res = await fetch('/install.php?action=test-db', {
        method: 'POST',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: fd,
        credentials: 'same-origin',
      });
      const data = await res.json();
      if (data.ok) {
        const walInfo = data.journal_mode ? ' • ' + data.journal_mode + ' modu' : '';
        probeEl.textContent = 'Bağlantı başarılı (' + data.driver + ' ' + data.version + walInfo + ').';
        probeEl.style.color = 'var(--ok)';
      } else {
        probeEl.textContent = 'Hata: ' + (data.error || 'Bağlantı kurulamadı.');
        probeEl.style.color = 'var(--err)';
      }
    } catch (err) {
      probeEl.textContent = 'İstek başarısız: ' + (err instanceof Error ? err.message : String(err));
      probeEl.style.color = 'var(--err)';
    } finally {
      testBtn.disabled = false;
    }
  });

  syncDriverUI();
  updateAdminPreview();
  goToStep(currentStep, true);
})();
</script>
</body>
</html>
HTML;

        return Response::html($html, $status)->withNoCache();
    }

    /**
     * @param array<string, mixed> $result
     */
    private function renderSuccessPage(array $result): Response
    {
        $e = static fn(string $v): string => Response::escape($v);
        $adminUrl = $e((string) ($result['admin_url'] ?? '/'));
        $adminPath = $e((string) ($result['admin_path'] ?? '/'));
        $indexNowKey = $e((string) ($result['indexnow_key'] ?? ''));
        $tablesCount = (int) ($result['tables_executed'] ?? 0);
        $destructed = (bool) ($result['self_destructed'] ?? false);

        $destructBadge = $destructed
            ? '<span class="badge badge-ok">install.php otomatik olarak silindi</span>'
            : '<span class="badge badge-warn">install.php kilitlendi (manuel silmeniz önerilir)</span>';

        $warningsHtml = '';
        /** @var list<string> $warnings */
        $warnings = is_array($result['warnings'] ?? null) ? $result['warnings'] : [];
        foreach ($warnings as $warning) {
            $warningsHtml .= '<div class="alert alert-warn" role="alert">' . $e($warning) . '</div>';
        }

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Kurulum Tamamlandı &mdash; HiderBlog</title>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--card:#ffffff;--fg:#0f172a;--muted:#475569;--border:#e2e8f0;--accent:#2563eb;--ok:#15803d;--ok-bg:#dcfce7;--warn:#a16207;--warn-bg:#fef9c3}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--card:#111827;--fg:#f1f5f9;--muted:#94a3b8;--border:#1e293b;--accent:#3b82f6;--ok:#4ade80;--ok-bg:#052e16;--warn:#facc15;--warn-bg:#422006}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.5rem;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;line-height:1.6}
main{max-width:38rem;width:100%;background:var(--card);border:1px solid var(--border);border-radius:14px;padding:2rem;display:grid;gap:1rem}
h1{margin:0;font-size:1.55rem}
p{margin:0;color:var(--muted)}
dl{display:grid;grid-template-columns:auto 1fr;gap:.55rem 1rem;margin:0;padding:1rem 0;border-top:1px solid var(--border);border-bottom:1px solid var(--border);font-size:.92rem}
dt{font-weight:600}
dd{margin:0;word-break:break-all}
.badge{display:inline-block;padding:.2rem .6rem;border-radius:999px;font-size:.8rem;font-weight:600}
.badge-ok{background:var(--ok-bg);color:var(--ok)}
.badge-warn{background:var(--warn-bg);color:var(--warn)}
.alert-warn{background:var(--warn-bg);color:var(--warn);padding:.75rem 1rem;border-radius:10px;font-size:.88rem}
.actions{display:flex;gap:.75rem;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;padding:.65rem 1.15rem;border-radius:9px;text-decoration:none;font-weight:600}
.btn-primary{background:var(--accent);color:#fff}
.btn-secondary{border:1px solid var(--border);color:var(--fg)}
</style>
</head>
<body>
<main>
<h1>Kurulum Başarıyla Tamamlandı!</h1>
<p>Veritabanı şeması ({$tablesCount} ifade) kuruldu, yönetici hesabı oluşturuldu ve <code>config.php</code> güvenle kaydedildi.</p>
<div>{$destructBadge}</div>
{$warningsHtml}
<dl>
<dt>Özel Admin Yolu</dt><dd><code>{$adminPath}</code></dd>
<dt>Admin Paneli</dt><dd><a href="{$adminUrl}">{$adminUrl}</a></dd>
<dt>IndexNow Anahtarı</dt><dd><code>{$indexNowKey}</code></dd>
</dl>
<div class="actions">
<a href="{$adminPath}" class="btn btn-primary">Yönetim Paneline Git</a>
<a href="/" class="btn btn-secondary">Ana Sayfayı Görüntüle</a>
</div>
</main>
</body>
</html>
HTML;

        return Response::html($html, HttpStatus::CREATED)->withNoCache();
    }
}
