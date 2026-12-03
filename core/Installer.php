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
        } else {
            $urlPath = trim((string) (parse_url($siteUrl, PHP_URL_PATH) ?? ''), '/');
            if ($urlPath !== '') {
                $errors['site_url'] = 'Alt klasör kurulumu (ör. /blog) desteklenmez; kök alan adı veya alt alan adı (ör. https://blog.alanadiniz.com) kullanın.';
            }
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
            $sqliteErr = self::validateSqlitePath((string) ($input['sqlite_path'] ?? 'storage/database.sqlite'));
            if ($sqliteErr !== null) {
                $errors['sqlite_path'] = $sqliteErr;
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
            $driver = DatabaseDriver::fromString((string) ($input['db_driver'] ?? 'mysql'));
            if ($driver === DatabaseDriver::SQLITE) {
                $sqliteErr = self::validateSqlitePath((string) ($input['sqlite_path'] ?? 'storage/database.sqlite'));
                if ($sqliteErr !== null) {
                    return ['ok' => false, 'error' => $sqliteErr];
                }
            }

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
                'allowed_hosts' => self::deriveAllowedHosts($siteUrl),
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
     * Ensures SQLite DB stays strictly inside storage/ as a relative .sqlite/.sqlite3 file.
     */
    private static function validateSqlitePath(string $rawPath): ?string
    {
        $normalized = str_replace('\\', '/', trim($rawPath));
        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('#^[a-zA-Z]:/#', $normalized) === 1
            || str_contains($normalized, "\0")
            || str_contains($normalized, '..')
            || str_starts_with($normalized, 'file:')
            || !str_starts_with($normalized, 'storage/')
            || preg_match('/\.(?:sqlite|sqlite3)$/i', $normalized) !== 1
        ) {
            return 'SQLite yolu storage/ klasörü içinde göreli ve .sqlite/.sqlite3 uzantılı olmalıdır (örn. storage/database.sqlite).';
        }

        return null;
    }

    /**
     * Derives initial allowed_hosts from the installed site URL.
     *
     * @return list<string>
     */
    private static function deriveAllowedHosts(string $siteUrl): array
    {
        $host = strtolower(trim((string) (parse_url($siteUrl, PHP_URL_HOST) ?? ''), '[]'));
        if ($host === '') {
            return [];
        }

        if (in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            return ['127.0.0.1', 'localhost', '[::1]'];
        }

        $hosts = [$host];
        $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        if ($bare !== '' && str_contains($bare, '.')) {
            if (!str_starts_with($host, 'www.') && substr_count($bare, '.') === 1) {
                $hosts[] = 'www.' . $bare;
            } elseif (str_starts_with($host, 'www.')) {
                $hosts[] = $bare;
            }
        }

        return array_values(array_unique($hosts));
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

        $html = $this->view('wizard', compact('actionUrl', 'canInstall', 'checks', 'checksRows', 'e', 'enSelected', 'envSummaryHtml', 'fieldErr', 'globalErrorHtml', 'initialStep', 'mysqlChecked', 'mysqlDisabledAttr', 'mysqlNote', 'nextDisabledAttr', 'nonceAttr', 'passedCount', 'previewAdminUrl', 'reservedJson', 'safeCsrf', 'setupTokenFieldHtml', 'sqliteChecked', 'sqliteDisabledAttr', 'sqliteNote', 'submitDisabled', 'trSelected', 'tzOptions', 'values'));

        return Response::html($html, $status)->withNoCache();
    }

    /**
     * Renders core/Installer/views/{$name}.php with $vars as local variables.
     *
     * @param array<string, mixed> $vars
     */
    private function view(string $name, array $vars): string
    {
        $render = static function (string $__file, array $__vars): string {
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                require $__file;

                return (string) ob_get_clean();
            } catch (\Throwable $t) {
                ob_end_clean();
                throw $t;
            }
        };

        return $render(__DIR__ . '/Installer/views/' . $name . '.php', $vars);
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

        $html = $this->view('success', compact('adminPath', 'adminUrl', 'destructBadge', 'indexNowKey', 'tablesCount', 'warningsHtml'));

        return Response::html($html, HttpStatus::CREATED)->withNoCache();
    }
}
