<?php

declare(strict_types=1);

if (PHP_VERSION_ID < 80400) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Kurulum icin PHP 8.4 veya uzeri gerekir. Mevcut surum: ' . PHP_VERSION;
    exit(1);
}

$rootPath = __DIR__;

require $rootPath . '/core/Autoloader.php';

Core\Autoloader::registerDefaults($rootPath);

$response = Core\Security\InstallProfile::handleHttpEntrypoint($rootPath);
$response->send();
