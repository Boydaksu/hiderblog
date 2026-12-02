<?php

declare(strict_types=1);

/**
 * Copies the source of release-excluded (frozen) modules into an unpacked release directory,
 * so suites that run against dist/hiderblog-release-clean.zip keep exercising that code.
 * Pair with tests/fixtures/modules_all_on.php in the site config.
 */
function hb_overlay_frozen_modules(string $repoRoot, string $targetDir): void
{
    $paths = [
        'modules/ai_assistant',
        'modules/webhooks',
        'core/Api',
        'core/Controllers/Api',
        'core/Updater',
        'core/Updater.php',
        'core/Controllers/Admin/AiAdminController.php',
        'core/Controllers/Admin/ApiAdminController.php',
        'core/Controllers/Admin/WebhookAdminController.php',
        'core/Controllers/Admin/UpdaterAdminController.php',
        'core/Admin/views/ai',
        'core/Admin/views/api',
        'core/Admin/views/webhooks',
        'core/Admin/views/updates',
        'plugins/example-plugin',
    ];

    foreach ($paths as $rel) {
        $src = $repoRoot . '/' . $rel;
        $dst = $targetDir . '/' . $rel;
        if (is_file($src)) {
            @mkdir(dirname($dst), 0775, true);
            copy($src, $dst);
            continue;
        }
        if (!is_dir($src)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $out = $dst . substr(str_replace('\\', '/', $file->getPathname()), strlen($src));
            @mkdir(dirname($out), 0775, true);
            copy($file->getPathname(), $out);
        }
    }
}
