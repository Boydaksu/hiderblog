<?php

declare(strict_types=1);

namespace Core\Support;

use Core\App;
use Core\BackupManager;
use Core\Cron;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\DatabaseDriver;
use Core\Installer;
use Core\Security\MaintenanceMode;
use Core\Security\TransactionalMailer;
use Core\SeoEngine;
use Throwable;

/**
 * Pre-launch / production health report ("php doctor.php").
 *
 * Each check is ok, warn (works but should be fixed) or fail (must be fixed before going live).
 * Nothing here changes the site.
 */
final class HealthCheck
{
    public const string OK = 'ok';
    public const string WARN = 'warn';
    public const string FAIL = 'fail';

    /** @var list<array{id: string, label: string, level: string, detail: string}> */
    private array $checks = [];

    public function __construct(private readonly App $app) {}

    /**
     * @return array{ok: bool, fails: int, warns: int, checks: list<array{id: string, label: string, level: string, detail: string}>}
     */
    public function run(): array
    {
        $this->checks = [];
        $config = $this->app->config;

        // --- server
        try {
            foreach ((new Installer($this->app->basePath(), AssetVersion::publicRoot($config)))->checkRequirements() as $req) {
                if (!$req->passed) {
                    $this->add('req_' . $req->id, $req->label, $req->required ? self::FAIL : self::WARN, trim($req->current . ' (beklenen: ' . $req->expected . ') ' . $req->hint));
                }
            }
            $this->add('requirements', 'Sunucu gereksinimleri', self::OK, 'PHP ' . PHP_VERSION);
        } catch (Throwable $e) {
            $this->add('requirements', 'Sunucu gereksinimleri', self::WARN, 'Kontrol edilemedi: ' . $e->getMessage());
        }

        // --- configuration
        $this->add('debug', 'Hata ayıklama kapalı', $config->bool('app.debug') ? self::FAIL : self::OK, $config->bool('app.debug') ? "config.php: 'debug' => false yapın; açıkken hata ayrıntıları ziyaretçiye görünür." : '');
        $env = $config->string('app.env', 'production');
        $this->add('env', 'Ortam: production', $env === 'production' ? self::OK : self::WARN, $env === 'production' ? '' : "app.env = '{$env}'");
        $key = $config->string('security.app_key', '');
        $this->add('app_key', 'Uygulama anahtarı', strlen($key) >= 64 ? self::OK : self::FAIL, strlen($key) >= 64 ? '' : 'security.app_key en az 64 karakter olmalı (kurulum sihirbazı otomatik üretir).');
        $url = $config->string('app.url', '');
        $isLocal = preg_match('#^https?://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?#i', $url) === 1;
        $this->add('https', 'HTTPS', str_starts_with($url, 'https://') || $isLocal ? self::OK : self::WARN, str_starts_with($url, 'https://') || $isLocal ? '' : "app.url '{$url}' https değil; hosting panelinden SSL açıp adresi https yapın.");
        $adminPath = trim($config->adminPath, '/');
        $guessable = in_array(strtolower($adminPath), ['admin', 'yonetim', 'panel', 'wp-admin', 'dashboard', 'yonetim-demo'], true);
        $this->add('admin_path', 'Yönetim adresi tahmin edilemez', $guessable ? self::WARN : self::OK, $guessable ? "'/{$adminPath}' kolay tahmin edilir; security.admin_path değerini değiştirin." : '');

        // --- filesystem
        $public = rtrim(AssetVersion::publicRoot($config), '/');
        $base = rtrim($this->app->basePath(), '/');
        $configInPublic = is_file($public . '/config.php') || realpath($base) === realpath($public);
        $this->add('web_root', 'Web kökü yalnızca public/', $configInPublic ? self::FAIL : self::OK, $configInPublic ? 'config.php ve core/ web kökünün dışında olmalı (deploy/ rehberine bakın).' : '');
        foreach ([
            'storage' => $this->app->storagePath(),
            'storage/cache' => $this->app->storagePath('cache'),
            'storage/backups' => $this->app->storagePath('backups'),
            'public/uploads' => $config->string('paths.uploads', $public . '/uploads'),
        ] as $label => $dir) {
            $ok = FilesystemProbe::isWritableDir($dir);
            $this->add('writable_' . str_replace('/', '_', $label), $label . ' yazılabilir', $ok ? self::OK : self::FAIL, $ok ? '' : $dir . ' yok ya da yazılamıyor (klasör izni 755/775).');
        }
        $uploadsGuard = is_file($config->string('paths.uploads', $public . '/uploads') . '/.htaccess');
        $this->add('uploads_guard', 'Yüklemelerde betik çalıştırma kapalı', $uploadsGuard ? self::OK : self::WARN, $uploadsGuard ? '' : 'public/uploads/.htaccess yok (Nginx kullanıyorsanız deploy/nginx örneğindeki kuralı ekleyin).');
        $configFile = $base . '/config.php';
        if (is_file($configFile) && (fileperms($configFile) & 0o002) !== 0) {
            $this->add('config_perms', 'config.php izinleri', self::WARN, 'config.php herkes tarafından yazılabilir; 640 ya da 600 yapın.');
        }

        // --- database
        try {
            /** @var Database $db */
            $db = $this->app->make(Database::class);
            $db->ping() ?: throw new \RuntimeException('bağlantı yok');
            $this->add('db', 'Veritabanı bağlantısı', self::OK, strtoupper($db->driver->value) . ' ' . $db->serverVersion());
            if ($db->driver === DatabaseDriver::SQLITE) {
                $qc = (string) $db->fetchColumn('PRAGMA quick_check');
                $this->add('db_integrity', 'Veritabanı bütünlüğü', $qc === 'ok' ? self::OK : self::FAIL, $qc === 'ok' ? '' : $qc);
            }
            /** @var Migrator $migrator */
            $migrator = $this->app->make(Migrator::class);
            $st = $migrator->status();
            $level = $st['problems'] !== [] ? self::FAIL : ($st['pending'] !== [] ? self::FAIL : self::OK);
            $detail = $st['problems'] !== [] ? implode(' ', $st['problems']) : ($st['pending'] !== [] ? count($st['pending']) . ' migration bekliyor: php migrate.php' : 'güncel');
            $this->add('schema', 'Veritabanı şeması', $level, $detail);
        } catch (Throwable $e) {
            $this->add('db', 'Veritabanı bağlantısı', self::FAIL, $e->getMessage());
        }

        // --- backups
        try {
            /** @var BackupManager $backups */
            $backups = $this->app->make(BackupManager::class);
            $latest = $backups->list()[0] ?? null;
            if ($latest === null) {
                $this->add('backup', 'Yedek', self::WARN, 'Hiç yedek yok: php backup.php create (ve yedeği sunucu dışına indirin).');
            } else {
                $age = (int) floor((time() - (int) strtotime($latest->createdAt)) / 86400);
                $this->add('backup', 'Yedek', $age > 7 ? self::WARN : self::OK, sprintf('Son yedek %d gün önce (%s)', $age, $latest->filename));
            }
        } catch (Throwable $e) {
            $this->add('backup', 'Yedek', self::WARN, $e->getMessage());
        }

        // --- cron
        try {
            /** @var Cron $cron */
            $cron = $this->app->make(Cron::class);
            $h = $cron->healthStatus();
            $this->add('cron', 'Zamanlanmış görevler (cron)', $h['warnings'] === [] ? self::OK : self::WARN, $h['warnings'] === [] ? 'gerçek cron çalışıyor' : implode(' ', $h['warnings']) . ' Öneri: */5 * * * * php ' . $base . '/cron.php');
        } catch (Throwable $e) {
            $this->add('cron', 'Zamanlanmış görevler (cron)', self::WARN, $e->getMessage());
        }

        // --- outgoing e-mail
        try {
            /** @var TransactionalMailer $mailer */
            $mailer = $this->app->make(TransactionalMailer::class);
            $mail = $mailer->deliveryStatus();
            $this->add('mail', 'E-posta gönderimi', $mail['state'] === 'driver' ? self::OK : self::WARN, $mail['detail']);
        } catch (Throwable $e) {
            $this->add('mail', 'E-posta gönderimi', self::WARN, $e->getMessage());
        }

        // --- pre-launch traps: hidden from search engines / maintenance mode
        try {
            if ($this->app->isInstalled && $this->app->has(Database::class)) {
                /** @var SeoEngine $seo */
                $seo = $this->app->make(SeoEngine::class);
                if ($seo->isHiddenFromSearch) {
                    $this->add('seo_hidden', 'Arama motoru görünürlüğü', self::WARN, 'Site arama motorlarından gizli (seo_hide_from_search = 1); canlıya almadan kapatın.');
                } else {
                    $this->add('seo_hidden', 'Arama motoru görünürlüğü', self::OK, 'indekslenmeye açık');
                }
            }
        } catch (Throwable $e) {
            $this->add('seo_hidden', 'Arama motoru görünürlüğü', self::WARN, $e->getMessage());
        }

        try {
            /** @var MaintenanceMode $maintenance */
            $maintenance = $this->app->make(MaintenanceMode::class);
            if ($maintenance->isEnabled) {
                $this->add('maintenance', 'Bakım modu', self::WARN, 'Bakım modu aktif; ziyaretçiler 503 alıyor.');
            } else {
                $this->add('maintenance', 'Bakım modu', self::OK, 'kapalı');
            }
        } catch (Throwable $e) {
            $this->add('maintenance', 'Bakım modu', self::WARN, $e->getMessage());
        }

        $fails = count(array_filter($this->checks, static fn(array $c): bool => $c['level'] === self::FAIL));
        $warns = count(array_filter($this->checks, static fn(array $c): bool => $c['level'] === self::WARN));

        return ['ok' => $fails === 0, 'fails' => $fails, 'warns' => $warns, 'checks' => $this->checks];
    }

    private function add(string $id, string $label, string $level, string $detail = ''): void
    {
        $this->checks[] = ['id' => $id, 'label' => $label, 'level' => $level, 'detail' => $detail];
    }
}
