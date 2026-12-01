<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80400) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Bu sistem PHP 8.4 veya uzeri bir surum gerektirir. Mevcut surum: ' . PHP_VERSION;
    exit(1);
}

define('APP_START', hrtime(true));

// Resolve private application root (supports <root>/public, cPanel ../private, and HIDERBLOG_PRIVATE_ROOT)
require_once __DIR__ . '/bootstrap_profile.php';
$hbProfile = hb_resolve_public_profile(__DIR__);
define('APP_ROOT', $hbProfile['base_path']);
define('APP_PUBLIC_ROOT', $hbProfile['public_path']);

require APP_ROOT . '/core/Autoloader.php';

Core\Autoloader::registerDefaults(APP_ROOT);

if (PHP_SAPI === 'cli-server') {
    $uriPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $candidate = __DIR__ . $uriPath;
    if (
        $uriPath !== '/'
        && !Core\Security\InstallProfile::isSensitiveProbePath($uriPath)
        && !str_ends_with(strtolower($uriPath), '.php')
        && !str_contains($uriPath, '..')
        && is_file($candidate)
    ) {
        return false;
    }
}

$config = Core\Config::fromFile(APP_ROOT);
if ($hbProfile['public_path'] !== APP_ROOT . '/public') {
    $config->set('paths.public', $hbProfile['public_path']);
    $config->set('paths.uploads', $hbProfile['public_path'] . '/uploads');
}

$app = new Core\App(
    basePath: APP_ROOT,
    config: $config,
    startTimeNs: APP_START,
);

$app->run();
