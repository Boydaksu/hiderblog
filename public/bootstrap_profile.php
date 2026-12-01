<?php

declare(strict_types=1);

/**
 * Shared public-root discovery helper (works without Autoloader for both public/index.php & public/install.php).
 *
 * @return array{base_path: string, public_path: string, profile: string}
 */
function hb_resolve_public_profile(string $publicDir): array
{
    $normPublic = rtrim(str_replace('\\', '/', $publicDir), '/');

    $envRoot = getenv('HIDERBLOG_PRIVATE_ROOT');
    if ((!is_string($envRoot) || trim($envRoot) === '') && isset($_SERVER['HIDERBLOG_PRIVATE_ROOT']) && is_string($_SERVER['HIDERBLOG_PRIVATE_ROOT'])) {
        $envRoot = $_SERVER['HIDERBLOG_PRIVATE_ROOT'];
    }

    if (is_string($envRoot) && trim($envRoot) !== '') {
        $candidate = rtrim(str_replace('\\', '/', trim($envRoot)), '/');
        if (is_file($candidate . '/core/Autoloader.php')) {
            return [
                'base_path' => $candidate,
                'public_path' => $normPublic,
                'profile' => 'env_override',
            ];
        }
    }

    $parent = rtrim(str_replace('\\', '/', dirname($normPublic)), '/');
    if (is_file($parent . '/core/Autoloader.php')) {
        return [
            'base_path' => $parent,
            'public_path' => $normPublic,
            'profile' => 'standard_public',
        ];
    }

    $siblingPrivate = $parent . '/private';
    if (is_file($siblingPrivate . '/core/Autoloader.php')) {
        return [
            'base_path' => $siblingPrivate,
            'public_path' => $normPublic,
            'profile' => 'cpanel_sibling',
        ];
    }

    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'HiderBlog private root could not be resolved. Configure HIDERBLOG_PRIVATE_ROOT or sibling private/ directory.';
    exit(1);
}
