<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80400) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Kurulum icin PHP 8.4 veya uzeri gerekir. Mevcut surum: ' . PHP_VERSION;
    exit(1);
}

require_once __DIR__ . '/bootstrap_profile.php';
$hbProfile = hb_resolve_public_profile(__DIR__);
$rootPath = $hbProfile['base_path'];

require $rootPath . '/core/Autoloader.php';

Core\Autoloader::registerDefaults($rootPath);

$response = Core\Security\InstallProfile::handleHttpEntrypoint($rootPath, $hbProfile['public_path']);
$response->send();
