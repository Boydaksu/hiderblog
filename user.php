<?php

declare(strict_types=1);

/**
 * HiderBlog user tools (CLI) — for when you are locked out of the admin panel.
 *
 *   php user.php list                      users (id, username, role)
 *   php user.php reset-password <username> asks for a new password (hidden input, twice)
 *   php user.php disable-2fa <username>    disables TOTP 2FA and revokes active sessions
 *
 * Resetting a password or disabling 2FA signs the user out everywhere and is written to the audit log.
 * The password is never accepted as a command-line argument (it would end up in shell history).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "CLI only.\n";
    exit(1);
}

$rootPath = __DIR__;
require $rootPath . '/core/Autoloader.php';
\Core\Autoloader::registerDefaults($rootPath);

use Core\App;
use Core\Auth;
use Core\Database;
use Core\Installer;
use Core\Security;

$args = array_slice($argv ?? [], 1);
$command = $args[0] ?? 'help';

$app = new App($rootPath, registerErrorHandlers: false);
if (!$app->isInstalled) {
    fwrite(STDERR, "HiderBlog kurulu değil (config.php yok).\n");
    exit(2);
}
/** @var Database $db */
$db = $app->make(Database::class);

$askHidden = static function (string $prompt): string {
    fwrite(STDOUT, $prompt);
    $tty = stream_isatty(STDIN) && PHP_OS_FAMILY !== 'Windows';
    if ($tty) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    }

    return rtrim((string) $line, "\r\n");
};

switch ($command) {
    case 'list':
        foreach ($db->fetchAll('SELECT id, username, display_name, role FROM users ORDER BY id') as $u) {
            printf("%d  %-20s %-10s %s\n", $u['id'], $u['username'], $u['role'], $u['display_name']);
        }
        exit(0);

    case 'reset-password':
        $username = (string) ($args[1] ?? '');
        $user = $username !== '' ? $db->fetchOne('SELECT id, username FROM users WHERE username = ? OR email = ?', [$username, strtolower($username)]) : null;
        if ($user === null) {
            fwrite(STDERR, "Kullanıcı bulunamadı. Kullanıcıları görmek için: php user.php list\n");
            exit(2);
        }

        $password = $askHidden('Yeni parola (en az 10 karakter, ekranda görünmez): ');
        if (mb_strlen($password) < 10) {
            fwrite(STDERR, "Parola en az 10 karakter olmalı. Hiçbir şey değişmedi.\n");
            exit(1);
        }
        if ($askHidden('Yeni parola (tekrar): ') !== $password) {
            fwrite(STDERR, "Parolalar eşleşmiyor. Hiçbir şey değişmedi.\n");
            exit(1);
        }

        $id = (int) $user['id'];
        $db->execute('UPDATE users SET password_hash = ? WHERE id = ?', [Installer::hashPassword($password), $id]);
        /** @var Auth $auth */
        $auth = $app->make(Auth::class);
        $auth->revokeAllUserSessions($id, '127.0.0.1', 'auth.password_reset_cli');

        printf("Parola güncellendi: %s. Bu kullanıcının açık oturumları kapatıldı.\n", $user['username']);
        exit(0);

    case 'disable-2fa':
        $username = (string) ($args[1] ?? '');
        $user = $username !== '' ? $db->fetchOne('SELECT id, username FROM users WHERE username = ? OR email = ?', [$username, strtolower($username)]) : null;
        if ($user === null) {
            fwrite(STDERR, "Kullanıcı bulunamadı. Kullanıcıları görmek için: php user.php list\n");
            exit(2);
        }

        $id = (int) $user['id'];
        /** @var Security $security */
        $security = $app->make(Security::class);
        $security->disableUserTotp($id);
        /** @var Auth $auth */
        $auth = $app->make(Auth::class);
        $auth->revokeAllUserSessions($id, '127.0.0.1', 'auth.2fa_disabled_cli');

        printf("2FA devre dışı bırakıldı: %s. Bu kullanıcının açık oturumları kapatıldı.\n", $user['username']);
        exit(0);

    default:
        echo "Kullanım: php user.php list | php user.php reset-password <kullanıcı> | php user.php disable-2fa <kullanıcı>\n";
        exit($command === 'help' ? 0 : 2);
}
