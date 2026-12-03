<?php

declare(strict_types=1);

/**
 * Yetki kararları tek yerde (AuthorizationPolicy):
 *  - content.manage_others, post.publish, taxonomy.manage: editör ve yönetici evet, yazar hayır
 *  - settings.manage: yalnızca yönetici
 *  - post.bypass_lock: yönetici ya da yazının sahibi
 *  - oturumsuz aktör hiçbir şeyi yapamaz
 *  - controller'larda satır içi rol karşılaştırması yok (kural koruması)
 */

use Core\Auth\User;
use Core\Enums\UserRole;
use Core\Security\AuthorizationPolicy;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$user = static fn(int $id, UserRole $role): User => new User($id, 'u' . $id, "u{$id}@example.test", 'U' . $id, $role);
$admin = $user(1, UserRole::ADMIN);
$editor = $user(2, UserRole::EDITOR);
$author = $user(3, UserRole::AUTHOR);
$policy = new AuthorizationPolicy();

$matrix = [
    'content.manage_others' => [true, true, false],
    'post.publish' => [true, true, false],
    'taxonomy.manage' => [true, true, false],
    'media.manage' => [true, true, false],
    'settings.manage' => [true, false, false],
];
foreach ($matrix as $action => [$a, $e, $w]) {
    $got = [$policy->can($admin, $action), $policy->can($editor, $action), $policy->can($author, $action)];
    $assert("matrix_{$action}", $got === [$a, $e, $w], json_encode($got) ?: '');
    $assert("guest_denied_{$action}", !$policy->can(null, $action));
}

$ownPost = ['id' => 10, 'author_id' => 3, 'status' => 'published'];
$otherPost = ['id' => 11, 'author_id' => 2, 'status' => 'published'];
$assert(
    'bypass_lock_owner_or_admin',
    $policy->can($author, 'post.bypass_lock', $ownPost)
        && !$policy->can($author, 'post.bypass_lock', $otherPost)
        && !$policy->can($editor, 'post.bypass_lock', $ownPost)
        && $policy->can($editor, 'post.bypass_lock', $otherPost)
        && $policy->can($admin, 'post.bypass_lock', $ownPost)
        && !$policy->can(null, 'post.bypass_lock', $ownPost)
        && !$policy->can($author, 'post.bypass_lock', null),
);

// Rule guard: role decisions live in AuthorizationPolicy, not in controllers.
// UserAdminController manages roles themselves (choosing/protecting a role), so it is exempt.
$offenders = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repoRoot . '/core/Controllers', FilesystemIterator::SKIP_DOTS)) as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    if (!str_ends_with($path, '.php') || str_ends_with($path, '/UserAdminController.php')) {
        continue;
    }
    foreach (file($path) ?: [] as $no => $line) {
        if (preg_match('/->role->(can[A-Z]\w*|isAtLeast)\(|->role\s*[!=]==\s*UserRole::/', $line) === 1) {
            $offenders[] = substr($path, strlen($repoRoot) + 1) . ':' . ($no + 1);
        }
    }
}
$assert('no_inline_role_checks_in_controllers', $offenders === [], implode(', ', $offenders));

$postCtrlSrc = (string) file_get_contents($repoRoot . '/core/Controllers/Admin/PostController.php');
$apiCtrlSrc = (string) file_get_contents($repoRoot . '/core/Controllers/Api/ApiV1Controller.php');
$assert(
    'editorial_and_paywall_fields_guarded_by_policy',
    str_contains($postCtrlSrc, 'sanitizeEditorialAndLockInput')
        && str_contains($apiCtrlSrc, 'sanitizeEditorialAndLockInput'),
);

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'security/authorization_actions',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
