<?php

declare(strict_types=1);

/**
 * E-posta gönderim durumu hiçbir zaman sessiz değil:
 *  - allow_outbound_dispatches kapalıyken TransactionalMailer::deliveryStatus() "off" der
 *  - doctor (HealthCheck) "mail" uyarısı verir
 *  - yönetici panel ana sayfasında ve iletişim gelen kutusunda uyarı görür
 *  - bayrak açık + SMTP yoksa "php_mail", SMTP girilince "driver" olur
 */

use Core\App;
use Core\Config;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Response;
use Core\Security\TransactionalMailer;
use Core\Support\HealthCheck;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$rmDir = static function (string $dir) use (&$rmDir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            $rmDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};

$extractCookie = static function (Response $res, string $name = 'hb_session'): string {
    foreach ($res->cookies as $c) {
        if ($c->name === $name) {
            return $c->value;
        }
    }
    return '';
};

$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_mailst_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    $adminPath = '/yonetim-mail';
    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'MailStatus',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => ltrim($adminPath, '/'),
        'admin_username' => 'mailadmin',
        'admin_email' => 'mail@example.test',
        'admin_display_name' => 'Mail Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);

    $cfg = (array) require $siteDir . '/config.php';
    $cfg['paths']['themes'] = $repoRoot . '/themes';
    $cfg['app']['env'] = 'testing';
    $cfg['app']['debug'] = true;

    $bootApp = static function (array $override = []) use ($siteDir, $cfg): App {
        Event::clear();
        $app = new App($siteDir, new Config($siteDir, array_replace_recursive($cfg, $override), loadedFromFile: true), registerErrorHandlers: false);
        $app->boot();

        return $app;
    };

    $app = $bootApp();
    /** @var Database $db */
    $db = $app->make(Database::class);
    (new Migrator($db, $repoRoot . '/core/Database/migrations'))->migrate();

    $assert('installer_keeps_dispatch_gate_closed', ($cfg['safety']['allow_outbound_dispatches'] ?? null) === false);

    /** @var TransactionalMailer $mailer */
    $mailer = $app->make(TransactionalMailer::class);
    $off = $mailer->deliveryStatus();
    $assert('status_off_when_gate_closed', $off['state'] === 'off' && str_contains($off['detail'], 'allow_outbound_dispatches'), $off['state']);

    $report = (new HealthCheck($app))->run();
    $mailCheck = array_values(array_filter($report['checks'], static fn(array $c): bool => $c['id'] === 'mail'))[0] ?? null;
    $assert('doctor_warns_mail_off', is_array($mailCheck) && $mailCheck['level'] === HealthCheck::WARN, json_encode($mailCheck, JSON_UNESCAPED_UNICODE) ?: '');

    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $extractCsrf = static fn(string $html): string => preg_match('/name="_csrf" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
    $loginGet = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/login', server: $srv));
    $sid = $extractCookie($loginGet);
    $loginPost = $app->handle(Request::create(
        HttpMethod::POST,
        $adminPath . '/login',
        cookies: ['hb_session' => $sid],
        post: ['_csrf' => $extractCsrf($loginGet->body), 'identifier' => 'mailadmin', 'password' => 'StrongPassphrase!2026'],
        server: $srv,
    ));
    $sid = $extractCookie($loginPost) ?: $sid;

    $dash = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/', cookies: ['hb_session' => $sid], server: $srv));
    $assert('dashboard_shows_mail_banner', $dash->statusCode === 200 && str_contains($dash->body, 'E-posta gönderilmiyor'), 'status=' . $dash->statusCode);

    $inbox = $app->handle(Request::create(HttpMethod::GET, $adminPath . '/contact', cookies: ['hb_session' => $sid], server: $srv));
    $assert('contact_inbox_shows_mail_warning', $inbox->statusCode === 200 && str_contains($inbox->body, 'Bildirimler şu an gönderilemez'), 'status=' . $inbox->statusCode);

    $openApp = $bootApp(['safety' => ['allow_outbound_dispatches' => true]]);
    /** @var TransactionalMailer $openMailer */
    $openMailer = $openApp->make(TransactionalMailer::class);
    $phpMail = $openMailer->deliveryStatus();
    $assert('status_php_mail_without_driver', $phpMail['state'] === (function_exists('mail') ? 'php_mail' : 'none'), $phpMail['state']);

    $db->table('settings')->upsert(['setting_key' => 'nl_driver', 'setting_value' => 'smtp', 'autoload' => 1], ['setting_key'], ['setting_value']);
    $db->table('settings')->upsert(['setting_key' => 'nl_smtp_host', 'setting_value' => 'smtp.example.test', 'autoload' => 1], ['setting_key'], ['setting_value']);
    $smtpApp = $bootApp(['safety' => ['allow_outbound_dispatches' => true]]);
    /** @var TransactionalMailer $smtpMailer */
    $smtpMailer = $smtpApp->make(TransactionalMailer::class);
    $smtp = $smtpMailer->deliveryStatus();
    $assert('status_driver_with_smtp', $smtp['state'] === 'driver' && str_contains($smtp['detail'], 'SMTP'), $smtp['state']);
    $smtpReport = (new HealthCheck($smtpApp))->run();
    $smtpCheck = array_values(array_filter($smtpReport['checks'], static fn(array $c): bool => $c['id'] === 'mail'))[0] ?? null;
    $assert('doctor_ok_with_smtp', is_array($smtpCheck) && $smtpCheck['level'] === HealthCheck::OK);

    // mail() fallback: Turkish subject and sender name are RFC 2047 encoded, no header injection.
    $captured = [];
    $fallback = new TransactionalMailer(
        new Config($siteDir, ['app' => ['name' => 'Hider Günlüğü', 'url' => 'https://ornek.test'], 'safety' => ['allow_outbound_dispatches' => true]]),
        null,
        null,
        null,
        static function (string $to, string $subject, string $message, string $headers) use (&$captured): bool {
            $captured = compact('to', 'subject', 'message', 'headers');

            return true;
        },
    );
    $sent = $fallback->send('okur@example.test', "Yeni İletişim Mesajı: Çağrı\r\nBcc: kurban@example.test", 'Gövde ğüşiöç');
    $decodedSubject = iconv_mime_decode((string) ($captured['subject'] ?? ''), 0, 'UTF-8');
    $assert(
        'mail_fallback_encodes_turkish_headers',
        ($sent['ok'] ?? false) === true
            && str_starts_with((string) ($captured['subject'] ?? ''), '=?UTF-8?B?')
            && $decodedSubject === 'Yeni İletişim Mesajı: ÇağrıBcc: kurban@example.test'
            && str_contains((string) ($captured['headers'] ?? ''), 'From: =?UTF-8?B?' . base64_encode('Hider Günlüğü') . '?= <noreply@ornek.test>')
            && str_contains((string) ($captured['headers'] ?? ''), 'MIME-Version: 1.0')
            && !preg_match('/^Bcc:/mi', (string) ($captured['headers'] ?? '')),
        (string) ($captured['subject'] ?? '') . ' | ' . str_replace("\r\n", ' / ', (string) ($captured['headers'] ?? '')),
    );
    $fallback->send('okur@example.test', 'Plain ASCII subject', 'x');
    $assert('mail_fallback_keeps_ascii_subject', ($captured['subject'] ?? '') === 'Plain ASCII subject');
} finally {
    Event::clear();
    $rmDir($siteDir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'core/mail_delivery_status',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
