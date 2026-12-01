<?php

declare(strict_types=1);

/**
 * ST95 R01.02 Centralized Authorization & Publication State Transitions Acceptance Suite (SEC-02).
 *
 * Verifies:
 *  1. Centralized AuthorizationPolicy (actor, action, resource, context) across roles and actions.
 *  2. PublicationService state transitions:
 *     - Author permitted: draft -> draft, draft -> pending_review, pending_review -> draft, draft -> trash, trash -> draft.
 *     - Author forbidden: draft -> published, draft -> scheduled, pending_review -> published, published -> trash, unpublishing.
 *     - Editor / Admin permitted: full editorial transition capabilities.
 *     - Concurrency conflict detection via expectedVersion.
 *  3. Admin PostController authorization:
 *     - Author attempting to create post with status=published or scheduled -> 403 Forbidden.
 *     - Author attempting to update own draft to status=published -> 403 Forbidden.
 *     - Author attempting to view/edit another author's draft (IDOR) -> 403 Forbidden.
 *     - Author attempting to trash another author's post or a published post -> 403 Forbidden.
 *     - Author attempting permanent post delete -> 403 Forbidden.
 *     - Status dropdown for Author presents only 'draft' and 'pending_review'.
 *     - Editor successfully transitions post to published.
 *     - Admin successfully deletes post permanently.
 *  4. Headless REST API v1 (ApiV1Controller) authorization:
 *     - Author token creating post with status=published -> 403 Forbidden.
 *     - Author token creating post with status=scheduled -> 403 Forbidden.
 *     - Author token creating post with status=draft or pending_review -> 201 Created.
 *     - Author token updating own draft to status=published -> 403 Forbidden.
 *     - Author token updating another author's post -> 403 Forbidden.
 *     - Author token deleting another author's post -> 403 Forbidden.
 *     - Author token viewing another author's draft by ID or slug -> 404 Not Found (IDOR prevented).
 *     - Author token listing non-published posts -> strictly scoped to author's own drafts.
 *     - Public read or read-only token querying non-published status -> strictly returns published posts only.
 *     - WRITE token alone does NOT bypass content locks on posts not owned by the token user.
 *     - Editor token successfully transitions author's post to published.
 *     - Admin token successfully deletes post with ?force=1.
 *
 * Runs inside an isolated unpacked temp directory using synthetic zero-PII SQLite DB.
 * Live workspace config.php, storage/database.sqlite, and session data are NEVER touched.
 */

$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/tools/lib/ReleaseSupport.php';
require_once $root . '/tests/fixtures/synthetic_seed.php';

use Tools\ReleaseSupport;
use Core\Auth\User;
use Core\Database;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Enums\PostType;
use Core\Enums\UserRole;
use Core\Security\AuthorizationException;
use Core\Security\AuthorizationPolicy;
use Core\Content\PublicationException;
use Core\Content\PublicationService;
use Core\Content\PostRepository;

$zipPath = $root . '/dist/hiderblog-release-clean.zip';
if (!is_file($zipPath)) {
    fwrite(STDERR, "Missing clean release ZIP: {$zipPath}\n");
    exit(2);
}

// Reserve an ephemeral TCP port for isolated php -S HTTP smoke
$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!is_resource($sock)) {
    fwrite(STDERR, "Failed allocating ephemeral TCP port: {$errstr}\n");
    exit(2);
}
$sockName = (string) stream_socket_get_name($sock, false);
fclose($sock);
$port = (int) substr($sockName, strrpos($sockName, ':') + 1);
$baseUrl = 'http://127.0.0.1:' . $port;

$tmpDir = ReleaseSupport::extractZipToTemp($zipPath);
require_once $root . '/tests/fixtures/frozen_modules_overlay.php';
hb_overlay_frozen_modules($root, $tmpDir);
$serverProc = null;
$serverPipes = [];
$exitCode = 1;

$assertions = [];
$assert = static function (string $id, bool $condition, string $detail = '') use (&$assertions): void {
    $assertions[] = [
        'id' => $id,
        'pass' => $condition,
        'detail' => $detail,
    ];
};

try {
    $dbPath = $tmpDir . '/storage/fixture.sqlite';
    $seedRes = hb_seed_synthetic_sqlite($root, $dbPath);

    // Build synthetic config in isolated workspace
    $testAppKey = bin2hex(random_bytes(32));
    $configPhp = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export([
        'app' => [
            'name' => 'HiderBlog R01.02 Fixture',
            'env' => 'production',
            'debug' => false,
            'url' => $baseUrl,
            'timezone' => 'Europe/Istanbul',
            'locale' => 'tr',
            'locales' => ['tr', 'en'],
        ],
        'db' => [
            'driver' => 'sqlite',
            'sqlite_path' => $dbPath,
            'sqlite' => [
                'journal_mode' => 'WAL',
                'synchronous' => 'NORMAL',
                'busy_timeout' => 5000,
                'cache_size' => -16384,
                'temp_store' => 'MEMORY',
                'foreign_keys' => true,
                'wal_autocheckpoint' => 1000,
            ],
        ],
        'cache' => [
            'enabled' => false,
            'page_ttl' => 3600,
            'litespeed_enabled' => false,
            'litespeed_ttl' => 3600,
            'public_mirror' => false,
        ],
        'admin' => [
            'path' => '/admin',
        ],
        'modules' => require __DIR__ . '/fixtures/modules_all_on.php',
        'security' => [
            'app_key' => $testAppKey,
        ],
        'safety' => [
            'allow_raw_html_preview' => true,
            'allow_locked_private_exports' => true,
        ],
    ], true) . ";\n";
    file_put_contents($tmpDir . '/config.php', $configPhp);

    // Connect to isolated database
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db = new Database([
        'driver' => 'sqlite',
        'sqlite_path' => $dbPath,
    ]);

    // Seed test users: Admin(1), Editor(2), Author 1(3), Author 2(4)
    $passwordHash = password_hash('SecretPassword123!', PASSWORD_BCRYPT);
    $pdo->exec("DELETE FROM users");
    $insertUserStmt = $pdo->prepare("INSERT INTO users (id, username, email, password_hash, display_name, role) VALUES (?, ?, ?, ?, ?, ?)");
    $insertUserStmt->execute([1, 'admin_user', 'admin@example.com', $passwordHash, 'Site Admin', 'admin']);
    $insertUserStmt->execute([2, 'editor_user', 'editor@example.com', $passwordHash, 'Senior Editor', 'editor']);
    $insertUserStmt->execute([3, 'author_one', 'author1@example.com', $passwordHash, 'Author One', 'author']);
    $insertUserStmt->execute([4, 'author_two', 'author2@example.com', $passwordHash, 'Author Two', 'author']);

    $adminUser = User::fromRow(['id' => 1, 'username' => 'admin_user', 'email' => 'admin@example.com', 'display_name' => 'Site Admin', 'role' => 'admin']);
    $editorUser = User::fromRow(['id' => 2, 'username' => 'editor_user', 'email' => 'editor@example.com', 'display_name' => 'Senior Editor', 'role' => 'editor']);
    $author1User = User::fromRow(['id' => 3, 'username' => 'author_one', 'email' => 'author1@example.com', 'display_name' => 'Author One', 'role' => 'author']);
    $author2User = User::fromRow(['id' => 4, 'username' => 'author_two', 'email' => 'author2@example.com', 'display_name' => 'Author Two', 'role' => 'author']);

    // Seed test posts
    $pdo->exec("DELETE FROM posts");
    $insertPostStmt = $pdo->prepare("INSERT INTO posts (id, author_id, type, status, lang, slug, title, content, is_locked, lock_type, published_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    // Post 1: Admin Published
    $insertPostStmt->execute([1, 1, 'post', 'published', 'tr', 'admin-post', 'Admin Published Post', 'Content by Admin', 0, 'none', '2026-01-01 10:00:00', '2026-01-01 10:00:00']);
    // Post 2: Author 1 Draft
    $insertPostStmt->execute([2, 3, 'post', 'draft', 'tr', 'author1-draft', 'Author 1 Draft Post', 'Draft Content by Author 1', 0, 'none', null, '2026-01-02 10:00:00']);
    // Post 3: Author 1 Pending Review
    $insertPostStmt->execute([3, 3, 'post', 'pending_review', 'tr', 'author1-pending', 'Author 1 Pending Review Post', 'Pending Content by Author 1', 0, 'none', null, '2026-01-03 10:00:00']);
    // Post 4: Author 1 Published
    $insertPostStmt->execute([4, 3, 'post', 'published', 'tr', 'author1-published', 'Author 1 Published Post', 'Published Content by Author 1', 0, 'none', '2026-01-04 10:00:00', '2026-01-04 10:00:00']);
    // Post 5: Author 2 Draft
    $insertPostStmt->execute([5, 4, 'post', 'draft', 'tr', 'author2-draft', 'Author 2 Draft Post', 'Draft Content by Author 2', 0, 'none', null, '2026-01-05 10:00:00']);
    // Post 6: Author 2 Locked Post (Email gate)
    $insertPostStmt->execute([6, 4, 'post', 'published', 'tr', 'author2-locked', 'Author 2 Locked Post', "Intro teaser paragraph.\n\n<!-- lock -->\n\nSecret premium locked body paragraph.", 1, 'email', '2026-01-06 10:00:00', '2026-01-06 10:00:00']);

    // Seed Bearer API Tokens
    $tokenAuthor1 = 'hb_live_' . bin2hex(random_bytes(24));
    $tokenAuthor2 = 'hb_live_' . bin2hex(random_bytes(24));
    $tokenEditor = 'hb_live_' . bin2hex(random_bytes(24));
    $tokenAdmin = 'hb_live_' . bin2hex(random_bytes(24));
    $tokenReadOnly = 'hb_live_' . bin2hex(random_bytes(24));

    $apiTokensData = [
        [
            'id' => 'tok_author1',
            'name' => 'Author 1 Write Token',
            'prefix' => substr($tokenAuthor1, 0, 14),
            'hash' => hash('sha256', $tokenAuthor1),
            'scope' => 'write',
            'user_id' => 3,
            'is_active' => true,
            'created_at' => '2026-01-01 00:00:00',
            'last_used_at' => null,
            'expires_at' => null,
        ],
        [
            'id' => 'tok_author2',
            'name' => 'Author 2 Write Token',
            'prefix' => substr($tokenAuthor2, 0, 14),
            'hash' => hash('sha256', $tokenAuthor2),
            'scope' => 'write',
            'user_id' => 4,
            'is_active' => true,
            'created_at' => '2026-01-01 00:00:00',
            'last_used_at' => null,
            'expires_at' => null,
        ],
        [
            'id' => 'tok_editor',
            'name' => 'Editor Write Token',
            'prefix' => substr($tokenEditor, 0, 14),
            'hash' => hash('sha256', $tokenEditor),
            'scope' => 'write',
            'user_id' => 2,
            'is_active' => true,
            'created_at' => '2026-01-01 00:00:00',
            'last_used_at' => null,
            'expires_at' => null,
        ],
        [
            'id' => 'tok_admin',
            'name' => 'Admin Token',
            'prefix' => substr($tokenAdmin, 0, 14),
            'hash' => hash('sha256', $tokenAdmin),
            'scope' => 'admin',
            'user_id' => 1,
            'is_active' => true,
            'created_at' => '2026-01-01 00:00:00',
            'last_used_at' => null,
            'expires_at' => null,
        ],
        [
            'id' => 'tok_readonly',
            'name' => 'Read Only Token',
            'prefix' => substr($tokenReadOnly, 0, 14),
            'hash' => hash('sha256', $tokenReadOnly),
            'scope' => 'read',
            'user_id' => 3,
            'is_active' => true,
            'created_at' => '2026-01-01 00:00:00',
            'last_used_at' => null,
            'expires_at' => null,
        ],
    ];

    $pdo->exec("DELETE FROM settings WHERE setting_key = 'api_tokens_json'");
    $insertSettingStmt = $pdo->prepare("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES (?, ?)");
    $insertSettingStmt->execute(['api_tokens_json', json_encode($apiTokensData)]);
    $insertSettingStmt->execute(['api_enabled', '1']);
    $insertSettingStmt->execute(['api_public_read', '1']);

    $policy = new AuthorizationPolicy($db);
    $taxonomies = new \Core\Content\TaxonomyRepository($db);
    $postsRepo = new PostRepository($db, $taxonomies);
    $publicationService = new PublicationService($db, $postsRepo, $policy);

    // ========================================================================
    // SECTION 1: AuthorizationPolicy Unit Decisions
    // ========================================================================

    // 1.1 Unauthenticated actor
    $assert('sec02_policy_guest_deny', !$policy->can(null, 'post.create'), 'Guest cannot create post');
    $assert('sec02_policy_guest_published', $policy->can(null, 'post.view', ['status' => 'published']), 'Guest can view published post');
    $assert('sec02_policy_guest_draft_deny', !$policy->can(null, 'post.view', ['status' => 'draft', 'author_id' => 3]), 'Guest cannot view draft');

    // 1.2 Author role boundaries
    $authorPostDraft = ['id' => 2, 'author_id' => 3, 'status' => 'draft', 'type' => 'post'];
    $authorPublishedPost = ['id' => 4, 'author_id' => 3, 'status' => 'published', 'type' => 'post'];
    $otherAuthorDraft = ['id' => 5, 'author_id' => 4, 'status' => 'draft', 'type' => 'post'];

    $assert('sec02_policy_author_create_post', $policy->can($author1User, 'post.create', 'post'), 'Author can create post');
    $assert('sec02_policy_author_create_page_deny', !$policy->can($author1User, 'post.create', 'page'), 'Author cannot create page');
    $assert('sec02_policy_author_create_page_case_insensitive', !$policy->can($author1User, 'post.create', 'PAGE'), 'Author cannot create page even with uppercase PAGE');
    $assert('sec02_policy_author_publish_deny', !$policy->can($author1User, 'post.publish'), 'Author cannot publish');
    $assert('sec02_policy_author_schedule_deny', !$policy->can($author1User, 'post.schedule'), 'Author cannot schedule');
    $assert('sec02_policy_author_delete_deny', !$policy->can($author1User, 'post.delete'), 'Author cannot permanently delete');
    $assert('sec02_policy_author_settings_deny', !$policy->can($author1User, 'settings.manage'), 'Author cannot manage settings');
    $assert('sec02_policy_author_edit_published_deny', !$policy->can($author1User, 'post.edit', $authorPublishedPost), 'Author cannot edit own published post');

    // 1.3 IDOR protection for Author
    $assert('sec02_policy_author_view_own_draft', $policy->can($author1User, 'post.view', $authorPostDraft), 'Author can view own draft');
    $assert('sec02_policy_author_view_other_draft_deny', !$policy->can($author1User, 'post.view', $otherAuthorDraft), 'Author cannot view other author draft (IDOR denied)');
    $assert('sec02_policy_author_edit_own_draft', $policy->can($author1User, 'post.edit', $authorPostDraft), 'Author can edit own draft');
    $assert('sec02_policy_author_edit_other_draft_deny', !$policy->can($author1User, 'post.edit', $otherAuthorDraft), 'Author cannot edit other author draft (IDOR denied)');

    // 1.4 Editor & Admin authority
    $assert('sec02_policy_editor_create_page', $policy->can($editorUser, 'post.create', 'page'), 'Editor can create page');
    $assert('sec02_policy_editor_publish', $policy->can($editorUser, 'post.publish'), 'Editor can publish');
    $assert('sec02_policy_editor_schedule', $policy->can($editorUser, 'post.schedule'), 'Editor can schedule');
    $assert('sec02_policy_editor_view_any_draft', $policy->can($editorUser, 'post.view', $otherAuthorDraft), 'Editor can view any draft');
    $assert('sec02_policy_editor_edit_any_draft', $policy->can($editorUser, 'post.edit', $otherAuthorDraft), 'Editor can edit any draft');
    $assert('sec02_policy_editor_delete_deny', !$policy->can($editorUser, 'post.delete'), 'Editor cannot permanently delete');

    $assert('sec02_policy_admin_all_actions', $policy->can($adminUser, 'post.delete') && $policy->can($adminUser, 'settings.manage'), 'Admin has full capabilities');

    // ========================================================================
    // SECTION 2: PublicationService State Transitions
    // ========================================================================

    // 2.1 Author creation status restrictions
    $assert('sec02_pub_author_create_draft', $publicationService->prepareStatusForCreation($author1User, 'draft') === PostStatus::DRAFT, 'Author creation draft allowed');
    $assert('sec02_pub_author_create_pending', $publicationService->prepareStatusForCreation($author1User, 'pending_review') === PostStatus::PENDING_REVIEW, 'Author creation pending_review allowed');

    $authorPublishCreateThrew = false;
    try {
        $publicationService->prepareStatusForCreation($author1User, 'published');
    } catch (PublicationException $e) {
        $authorPublishCreateThrew = $e->errorCode === 'AUTHOR_CANNOT_PUBLISH';
    }
    $assert('sec02_pub_author_create_publish_blocked', $authorPublishCreateThrew, 'Author creation status=published blocked');

    $authorScheduleCreateThrew = false;
    try {
        $publicationService->prepareStatusForCreation($author1User, 'scheduled');
    } catch (PublicationException $e) {
        $authorScheduleCreateThrew = $e->errorCode === 'AUTHOR_CANNOT_SCHEDULE';
    }
    $assert('sec02_pub_author_create_schedule_blocked', $authorScheduleCreateThrew, 'Author creation status=scheduled blocked');

    $authorTrashCreateThrew = false;
    try {
        $publicationService->prepareStatusForCreation($author1User, 'trash');
    } catch (PublicationException $e) {
        $authorTrashCreateThrew = $e->errorCode === 'INVALID_INITIAL_STATUS';
    }
    $assert('sec02_pub_author_create_trash_blocked', $authorTrashCreateThrew, 'Author creation status=trash blocked');

    // 2.2 Author transition rules from DRAFT
    $assert('sec02_pub_author_draft_to_pending', $publicationService->canTransition($author1User, PostStatus::DRAFT, PostStatus::PENDING_REVIEW, $authorPostDraft), 'Author draft -> pending allowed');
    $assert('sec02_pub_author_draft_to_trash', $publicationService->canTransition($author1User, PostStatus::DRAFT, PostStatus::TRASH, $authorPostDraft), 'Author draft -> trash allowed');
    $assert('sec02_pub_author_draft_to_published_deny', !$publicationService->canTransition($author1User, PostStatus::DRAFT, PostStatus::PUBLISHED, $authorPostDraft), 'Author draft -> published blocked');
    $assert('sec02_pub_author_draft_to_scheduled_deny', !$publicationService->canTransition($author1User, PostStatus::DRAFT, PostStatus::SCHEDULED, $authorPostDraft), 'Author draft -> scheduled blocked');

    // 2.3 Author transition rules from PENDING_REVIEW
    $authorPendingPost = ['id' => 3, 'author_id' => 3, 'status' => 'pending_review', 'type' => 'post'];
    $assert('sec02_pub_author_pending_to_draft', $publicationService->canTransition($author1User, PostStatus::PENDING_REVIEW, PostStatus::DRAFT, $authorPendingPost), 'Author pending -> draft allowed');
    $assert('sec02_pub_author_pending_to_published_deny', !$publicationService->canTransition($author1User, PostStatus::PENDING_REVIEW, PostStatus::PUBLISHED, $authorPendingPost), 'Author pending -> published blocked');

    // 2.4 Author cannot modify or unpublish published post
    $authorPublishedPost = ['id' => 4, 'author_id' => 3, 'status' => 'published', 'type' => 'post'];
    $assert('sec02_pub_author_unpublish_deny', !$publicationService->canTransition($author1User, PostStatus::PUBLISHED, PostStatus::DRAFT, $authorPublishedPost), 'Author published -> draft blocked');
    $assert('sec02_pub_author_trash_published_deny', !$publicationService->canTransition($author1User, PostStatus::PUBLISHED, PostStatus::TRASH, $authorPublishedPost), 'Author published -> trash blocked');
    $assert('sec02_pub_author_tamper_published_deny', !$publicationService->canTransition($author1User, PostStatus::PUBLISHED, PostStatus::PUBLISHED, $authorPublishedPost), 'Author published -> published tampering blocked');

    // 2.5 Author IDOR check on status transition
    $assert('sec02_pub_author_idor_transition_deny', !$publicationService->canTransition($author1User, PostStatus::DRAFT, PostStatus::TRASH, $otherAuthorDraft), 'Author cannot trash other author draft');

    // 2.6 Invalid status string handling (no silent downgrade)
    $assert('sec02_pub_tryfrom_invalid_null', PostStatus::tryFromString('publsihed') === null, 'PostStatus::tryFromString returns null on invalid status string');
    $typoCreateThrew = false;
    try {
        $publicationService->prepareStatusForCreation($editorUser, 'publsihed');
    } catch (\InvalidArgumentException $e) {
        $typoCreateThrew = $e->getCode() === 422;
    }
    $assert('sec02_pub_typo_creation_throws_422', $typoCreateThrew, 'Typo in status throws 422 InvalidArgumentException on creation');

    $typoUpdateThrew = false;
    try {
        $publicationService->prepareStatusForUpdate($editorUser, PostStatus::PUBLISHED, 'publsihed');
    } catch (\InvalidArgumentException $e) {
        $typoUpdateThrew = $e->getCode() === 422;
    }
    $assert('sec02_pub_typo_update_throws_422', $typoUpdateThrew, 'Typo in status throws 422 InvalidArgumentException on update');

    // 2.7 Editor transition authority
    $assert('sec02_pub_editor_draft_to_published', $publicationService->canTransition($editorUser, PostStatus::DRAFT, PostStatus::PUBLISHED, $authorPostDraft), 'Editor can transition draft -> published');
    $assert('sec02_pub_editor_pending_to_published', $publicationService->canTransition($editorUser, PostStatus::PENDING_REVIEW, PostStatus::PUBLISHED, $authorPendingPost), 'Editor can transition pending -> published');
    $assert('sec02_pub_editor_unpublish', $publicationService->canTransition($editorUser, PostStatus::PUBLISHED, PostStatus::DRAFT, $authorPublishedPost), 'Editor can unpublish post');

    // 2.8 Optimistic concurrency conflict check & dual-parameter ordering via transition()
    $conflictThrew = false;
    try {
        $publicationService->transition($editorUser, 3, PostStatus::PUBLISHED, '2020-01-01 00:00:00'); // Stale version
    } catch (PublicationException $e) {
        $conflictThrew = $e->errorCode === 'CONCURRENCY_CONFLICT';
    }
    $assert('sec02_pub_concurrency_conflict_caught', $conflictThrew, 'Concurrency conflict caught when expectedVersion is stale');

    $contractOrderOk = true;
    try {
        $publicationService->transition($editorUser, 2, PostStatus::DRAFT, null);
        $publicationService->transition($editorUser, 2, null, PostStatus::DRAFT);
    } catch (\Throwable) {
        $contractOrderOk = false;
    }
    $assert('sec02_pub_contract_param_order_parity', $contractOrderOk, 'PublicationService::transition supports both target/expectedVersion and expectedVersion/target orders');

    // ========================================================================
    // SECTION 3: Isolated php -S Server & Headless REST API v1 Smoke
    // ========================================================================

    $serverCmd = [
        PHP_BINARY,
        '-S',
        '127.0.0.1:' . $port,
        '-t',
        $tmpDir . '/public',
        $tmpDir . '/public/index.php',
    ];
    $serverOutLog = $tmpDir . '/storage/server_out.log';
    $serverErrLog = $tmpDir . '/storage/server_err.log';
    $serverProc = proc_open($serverCmd, [
        0 => ['pipe', 'r'],
        1 => ['file', $serverOutLog, 'a'],
        2 => ['file', $serverErrLog, 'a'],
    ], $serverPipes, $tmpDir);

    if (!is_resource($serverProc)) {
        throw new RuntimeException("Failed starting ephemeral test server on port {$port}");
    }

    // Wait up to 5s for server readiness
    $ready = false;
    $startWait = microtime(true);
    while (microtime(true) - $startWait < 5.0) {
        $testConn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($testConn)) {
            fclose($testConn);
            $ready = true;
            break;
        }
        usleep(50000);
    }
    $assert('sec02_http_server_boot', $ready, "Ephemeral test server booted on port {$port}");

    if (!$ready) {
        throw new RuntimeException("Test server failed to respond on port {$port}");
    }

    $httpReq = static function (string $method, string $path, ?array $jsonBody = null, ?string $token = null) use ($baseUrl): array {
        $url = $baseUrl . $path;
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_NOPROXY, '*');
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_TIMEOUT, 8);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);

        $headers = ['Accept: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($jsonBody));
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $json = json_decode($body, true);
        return [
            'status' => $status,
            'body' => $body,
            'json' => is_array($json) ? $json : null,
        ];
    };

    // 3.1 Author API cannot create post with status=published
    $resPub = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Author Rogue Published Post',
        'content' => 'Maliciously published content',
        'status' => 'published',
    ], $tokenAuthor1);
    $assert('sec02_api_author_create_published_forbidden', $resPub['status'] === 403 && empty($resPub['json']['ok']), 'API: Author creating status=published returns 403');

    // 3.2 Author API cannot create post with status=scheduled
    $resSched = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Author Rogue Scheduled Post',
        'content' => 'Maliciously scheduled content',
        'status' => 'scheduled',
    ], $tokenAuthor1);
    $assert('sec02_api_author_create_scheduled_forbidden', $resSched['status'] === 403 && empty($resSched['json']['ok']), 'API: Author creating status=scheduled returns 403');

    // 3.3 Author API can create post with status=draft
    $resDraft = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Author Valid Draft Post',
        'content' => 'Valid draft content',
        'status' => 'draft',
    ], $tokenAuthor1);
    $createdDraftId = (int) ($resDraft['json']['data']['id'] ?? 0);
    $assert('sec02_api_author_create_draft_ok', $resDraft['status'] === 201 && $createdDraftId > 0, 'API: Author creating status=draft succeeds with 201');

    // 3.4 Author API can create post with status=pending_review
    $resPending = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Author Valid Review Post',
        'content' => 'Valid review content',
        'status' => 'pending_review',
    ], $tokenAuthor1);
    $createdPendingId = (int) ($resPending['json']['data']['id'] ?? 0);
    $assert('sec02_api_author_create_pending_ok', $resPending['status'] === 201 && $createdPendingId > 0, 'API: Author creating status=pending_review succeeds with 201');

    // 3.5 Author API cannot update own draft to published
    $resUpdateToPub = $httpReq('PUT', '/api/v1/posts/' . $createdDraftId, [
        'status' => 'published',
    ], $tokenAuthor1);
    $assert('sec02_api_author_update_published_forbidden', $resUpdateToPub['status'] === 403, 'API: Author updating draft to status=published returns 403');

    // 3.6 Author API cannot update another author's draft (IDOR)
    $resIdorUpdate = $httpReq('PUT', '/api/v1/posts/5', [ // Post 5 belongs to Author 2
        'title' => 'Tampered Title',
    ], $tokenAuthor1);
    $assert('sec02_api_author_idor_update_forbidden', $resIdorUpdate['status'] === 403, 'API: Author updating other author post returns 403');

    // 3.7 Author API cannot view another author's draft by ID (IDOR)
    $resIdorShow = $httpReq('GET', '/api/v1/posts/5', null, $tokenAuthor1);
    $assert('sec02_api_author_idor_show_not_found', $resIdorShow['status'] === 404, 'API: Author viewing other author draft returns 404 (IDOR neutralized)');

    // 3.8 Author API can view own draft by ID
    $resOwnShow = $httpReq('GET', '/api/v1/posts/2', null, $tokenAuthor1);
    $assert('sec02_api_author_show_own_draft_ok', $resOwnShow['status'] === 200 && ($resOwnShow['json']['data']['id'] ?? 0) === 2, 'API: Author can view own draft');

    // 3.9 Author API cannot trash another author's post
    $resIdorTrash = $httpReq('DELETE', '/api/v1/posts/5', null, $tokenAuthor1);
    $assert('sec02_api_author_idor_delete_forbidden', $resIdorTrash['status'] === 403, 'API: Author deleting other author post returns 403');

    // 3.10 Author API cannot trash a published post
    $resTrashPub = $httpReq('DELETE', '/api/v1/posts/4', null, $tokenAuthor1); // Post 4 is Author 1's published post
    $assert('sec02_api_author_trash_published_forbidden', $resTrashPub['status'] === 403, 'API: Author trashing published post returns 403');

    // 3.11 Author API cannot force permanently delete post
    $resForceDel = $httpReq('DELETE', '/api/v1/posts/' . $createdDraftId . '?force=1', null, $tokenAuthor1);
    $assert('sec02_api_author_force_delete_forbidden', $resForceDel['status'] === 403, 'API: Author permanent delete (?force=1) returns 403');

    // 3.12 Author non-published listing query strictly scopes to author's own drafts
    $resDraftList = $httpReq('GET', '/api/v1/posts?status=draft', null, $tokenAuthor1);
    $draftItems = $resDraftList['json']['data'] ?? [];
    $allOwn = true;
    foreach ($draftItems as $item) {
        if (($item['author_id'] ?? null) !== null && (int) $item['author_id'] !== 3) {
            $allOwn = false;
        }
    }
    // Also verify Post 5 (Author 2's draft) is NOT in Author 1's list
    $hasOtherDraft = false;
    foreach ($draftItems as $item) {
        if ((int) ($item['id'] ?? 0) === 5) {
            $hasOtherDraft = true;
        }
    }
    $assert('sec02_api_author_list_scoped_to_own', $allOwn && !$hasOtherDraft, 'API: Author query for drafts returns only own posts');

    // 3.13 Read-only token querying drafts gets ONLY published posts
    $resRoList = $httpReq('GET', '/api/v1/posts?status=draft', null, $tokenReadOnly);
    $roItems = $resRoList['json']['data'] ?? [];
    $hasUnpublishedInRo = false;
    foreach ($roItems as $item) {
        if ((int) ($item['id'] ?? 0) === 2 || (int) ($item['id'] ?? 0) === 5) {
            $hasUnpublishedInRo = true;
        }
    }
    $assert('sec02_api_readonly_cannot_see_drafts', !$hasUnpublishedInRo, 'API: Read-only token cannot view draft items via ?status=draft');

    // 3.14 Fail-closed content lock: WRITE token alone does NOT bypass content lock on post owned by another author
    $resLockedByAuthor1 = $httpReq('GET', '/api/v1/posts/6', null, $tokenAuthor1);
    $lockedHtml = (string) ($resLockedByAuthor1['json']['data']['content_html'] ?? '');
    $secretLeaked = str_contains($lockedHtml, 'Secret premium locked body paragraph');
    $assert('sec02_api_write_token_fails_closed_on_lock', !$secretLeaked, 'API: Write token does NOT leak locked body of another user (lock bypass denied)');

    // 3.15 Editor token successfully transitions author's post to published
    $resEditorPub = $httpReq('PUT', '/api/v1/posts/' . $createdPendingId, [
        'status' => 'published',
    ], $tokenEditor);
    $assert('sec02_api_editor_publish_ok', $resEditorPub['status'] === 200, 'API: Editor successfully transitions review post to published');

    // 3.16 Admin token successfully force-deletes post
    $resAdminDel = $httpReq('DELETE', '/api/v1/posts/' . $createdDraftId . '?force=1', null, $tokenAdmin);
    $assert('sec02_api_admin_force_delete_ok', $resAdminDel['status'] === 200, 'API: Admin permanent delete (?force=1) succeeds with 200');

    // 3.17 Author API cannot edit own published post
    $resAuthorEditPub = $httpReq('PUT', '/api/v1/posts/4', [
        'title' => 'Tampered Live Post Title',
    ], $tokenAuthor1);
    $assert('sec02_api_author_edit_published_forbidden', $resAuthorEditPub['status'] === 403, 'API: Author cannot edit own published post (tampering blocked)');

    // 3.18 Author API cannot create page even with uppercase "PAGE"
    $resAuthorPage = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Rogue Page Creation',
        'content' => 'Static page body',
        'type' => 'PAGE',
    ], $tokenAuthor1);
    $assert('sec02_api_author_create_page_case_insensitive_forbidden', $resAuthorPage['status'] === 403, 'API: Author cannot create page even with uppercase type PAGE');

    // 3.19 Post type is immutable on update (cannot convert post to page)
    $resAuthorConvert = $httpReq('PUT', '/api/v1/posts/2', [
        'title' => 'Author Draft 2',
        'type' => 'page',
    ], $tokenAuthor1);
    $assert('sec02_api_type_immutable_on_update', ($resAuthorConvert['json']['data']['type'] ?? '') === 'post', 'API: Post type is immutable on update (cannot convert post to page)');

    // 3.20 Cross-Author IDOR via translate_from neutralized
    $resAuthorCrossTrans = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Unauthorized Translation Link',
        'content' => 'Content',
        'translate_from' => 5,
    ], $tokenAuthor1);
    $crossGroupId = $resAuthorCrossTrans['json']['data']['translation_group_id'] ?? null;
    $assert('sec02_api_author_cross_translation_blocked', $crossGroupId !== 5, 'API: Author cannot link translation to another author draft');

    // 3.20.1 Cross-Author IDOR via direct translation_group_id injection blocked
    $resAuthorDirectGroup = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Author Direct Group Attempt',
        'content' => 'Trying to attach to another author draft via group id',
        'lang' => 'en',
        'translation_group_id' => 5,
    ], $tokenAuthor1);
    $directGroupId = $resAuthorDirectGroup['json']['data']['translation_group_id'] ?? null;
    $assert('sec02_api_author_translation_group_injection_blocked', $directGroupId !== 5, 'API: Author cannot inject translation_group_id pointing to another author draft');

    // 3.20.2 Mixed-group sibling draft leak prevented in API
    $pdo->exec("UPDATE posts SET translation_group_id = 1 WHERE id IN (1, 5)");
    $resAuthorMixedGroup = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Author Mixed Group Attempt',
        'content' => 'Trying to link to mixed group 1',
        'lang' => 'fr',
        'translation_group_id' => 1,
    ], $tokenAuthor1);
    $mixedGroupId = $resAuthorMixedGroup['json']['data']['translation_group_id'] ?? null;
    $mixedTrans = $resAuthorMixedGroup['json']['data']['translations'] ?? [];
    $hasAuthor2Draft = false;
    foreach ($mixedTrans as $mt) {
        if (($mt['id'] ?? 0) === 5 || str_contains((string) ($mt['title'] ?? ''), 'Author 2 Draft Post')) {
            $hasAuthor2Draft = true;
            break;
        }
    }
    $assert('sec02_api_author_mixed_group_draft_leak_blocked', $mixedGroupId !== 1 && !$hasAuthor2Draft, 'API: Author cannot join mixed group containing another author draft or leak draft in translations');

    // 3.21 Read-only token querying non-published draft by ID returns 404
    $resRoShowDraft = $httpReq('GET', '/api/v1/posts/2', null, $tokenReadOnly);
    $assert('sec02_api_readonly_show_draft_404', $resRoShowDraft['status'] === 404, 'API: Read-only token querying draft by ID returns 404');

    // 3.22 Author token cannot create taxonomy (Editor+ required)
    $resAuthorTax = $httpReq('POST', '/api/v1/taxonomies', [
        'name' => 'Unauthorized Category',
        'type' => 'category',
    ], $tokenAuthor1);
    $assert('sec02_api_author_create_taxonomy_forbidden', $resAuthorTax['status'] === 403, 'API: Author cannot create taxonomy (Editor+ required)');

    // 3.23 Comments on unpublished draft return 404
    $resDraftComments = $httpReq('GET', '/api/v1/posts/2/comments', null, null);
    $assert('sec02_api_unauthorized_list_draft_comments_404', $resDraftComments['status'] === 404, 'API: Listing comments on unpublished draft returns 404');

    $resPostDraftComment = $httpReq('POST', '/api/v1/posts/2/comments', [
        'author_name' => 'Visitor',
        'author_email' => 'visitor@example.com',
        'content' => 'Comment on unpublished draft',
    ], $tokenAuthor2);
    $assert('sec02_api_unauthorized_create_draft_comment_404', $resPostDraftComment['status'] === 404, 'API: Creating comment on unpublished draft returns 404');

    // 3.24 Invalid status string returns 422 (no silent downgrade)
    $resTypoStatus = $httpReq('PUT', '/api/v1/posts/1', [
        'status' => 'publsihed',
    ], $tokenAdmin);
    $assert('sec02_api_typo_status_returns_422', $resTypoStatus['status'] === 422, 'API: Typo in status returns 422 Unprocessable Entity');

    // ========================================================================
    // SECTION 4: Admin PostController HTTP Session & Workflow Verification
    // ========================================================================

    $httpAdminCall = static function (string $method, string $path, array $headers = [], ?string $body = null, ?string $cookieFile = null) use ($baseUrl): array {
        $ch = curl_init($baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_NOPROXY, '*');
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 8);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if ($headers !== []) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        if ($cookieFile !== null) {
            curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
        }
        $respBody = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['status' => $status, 'body' => $respBody];
    };

    $loginAdminAs = static function (string $identifier, string $password, string $cookieFile) use ($httpAdminCall): string {
        $loginPage = $httpAdminCall('GET', '/admin/login', [], null, $cookieFile);
        if ($loginPage['status'] !== 200) {
            return '';
        }
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $loginPage['body'], $m) !== 1) {
            return '';
        }
        $csrf = $m[1];
        $postRes = $httpAdminCall(
            'POST',
            '/admin/login',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['_csrf' => $csrf, 'identifier' => $identifier, 'password' => $password]),
            $cookieFile,
        );
        if (!in_array($postRes['status'], [200, 302, 303], true)) {
            return '';
        }
        $dash = $httpAdminCall('GET', '/admin', [], null, $cookieFile);
        if ($dash['status'] !== 200) {
            return '';
        }
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $dash['body'], $m2) === 1) {
            return $m2[1];
        }
        return $csrf;
    };

    // 4.1 Author Session Verification
    $cookieAuthor1 = $tmpDir . '/storage/author1_cookies.txt';
    $csrfAuthor1 = $loginAdminAs('author_one', 'SecretPassword123!', $cookieAuthor1);
    $assert('sec02_admin_author_login_ok', $csrfAuthor1 !== '', 'Admin: Author successfully logged in with session & CSRF');

    // 4.2 Author Form Status Dropdown: only draft and pending_review allowed
    $formPage = $httpAdminCall('GET', '/admin/posts/create', [], null, $cookieAuthor1);
    $hasPublishedOpt = str_contains($formPage['body'], 'value="published"');
    $hasScheduledOpt = str_contains($formPage['body'], 'value="scheduled"');
    $hasDraftOpt = str_contains($formPage['body'], 'value="draft"');
    $hasPendingOpt = str_contains($formPage['body'], 'value="pending_review"');
    $assert('sec02_admin_author_form_status_options', !$hasPublishedOpt && !$hasScheduledOpt && $hasDraftOpt && $hasPendingOpt, 'Admin: Author create form dropdown only contains draft and pending_review');

    // 4.3 Author Session Store with status=published -> 403 Forbidden
    $resAdminStorePub = $httpAdminCall(
        'POST',
        '/admin/posts',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            '_csrf' => $csrfAuthor1,
            'title' => 'Author Rogue Post Via Form',
            'content' => 'Some content',
            'status' => 'published',
        ]),
        $cookieAuthor1,
    );
    $assert('sec02_admin_author_store_publish_forbidden', $resAdminStorePub['status'] === 403, 'Admin: Author form store with status=published returns 403 Forbidden');

    // 4.4 Author Session Store with status=draft -> 302/303 Redirect to edit
    $resAdminStoreDraft = $httpAdminCall(
        'POST',
        '/admin/posts',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            '_csrf' => $csrfAuthor1,
            'title' => 'Author Valid Post Via Form',
            'content' => 'Some content',
            'status' => 'draft',
        ]),
        $cookieAuthor1,
    );
    $assert('sec02_admin_author_store_draft_redirect', in_array($resAdminStoreDraft['status'], [302, 303], true), 'Admin: Author form store with status=draft redirects with success');

    // 4.5 Author Session IDOR edit protection: Cannot edit Post 5 (Author 2)
    $resAdminIdorEdit = $httpAdminCall('GET', '/admin/posts/5/edit', [], null, $cookieAuthor1);
    $assert('sec02_admin_author_idor_edit_forbidden', $resAdminIdorEdit['status'] === 403, 'Admin: Author accessing another author edit form returns 403 Forbidden (IDOR)');

    // 4.6 Author Session IDOR update protection: Cannot update Post 5
    $resAdminIdorUpdate = $httpAdminCall(
        'POST',
        '/admin/posts/5',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            '_csrf' => $csrfAuthor1,
            'title' => 'Hacked Title',
        ]),
        $cookieAuthor1,
    );
    $assert('sec02_admin_author_idor_update_forbidden', $resAdminIdorUpdate['status'] === 403, 'Admin: Author updating another author post returns 403 Forbidden (IDOR)');

    // 4.7 Author Session cannot trash a published post (Post 4)
    $resAdminTrashPub = $httpAdminCall(
        'POST',
        '/admin/posts/4/trash',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['_csrf' => $csrfAuthor1]),
        $cookieAuthor1,
    );
    $assert('sec02_admin_author_trash_published_forbidden', $resAdminTrashPub['status'] === 403, 'Admin: Author trashing published post returns 403 Forbidden');

    // 4.8 Author Session cannot permanently delete post (Post 2)
    $resAdminDelPerm = $httpAdminCall(
        'POST',
        '/admin/posts/2/delete',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['_csrf' => $csrfAuthor1]),
        $cookieAuthor1,
    );
    $assert('sec02_admin_author_delete_permanent_forbidden', $resAdminDelPerm['status'] === 403, 'Admin: Author permanently deleting post returns 403 Forbidden');

    // 4.9 Editor Session can publish review post (Post 3)
    $cookieEditor = $tmpDir . '/storage/editor_cookies.txt';
    $csrfEditor = $loginAdminAs('editor_user', 'SecretPassword123!', $cookieEditor);
    $assert('sec02_admin_editor_login_ok', $csrfEditor !== '', 'Admin: Editor successfully logged in');

    $resEditorPub = $httpAdminCall(
        'POST',
        '/admin/posts/3',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            '_csrf' => $csrfEditor,
            'title' => 'Author 1 Pending Review Post - Approved',
            'content' => 'Approved content',
            'status' => 'published',
        ]),
        $cookieEditor,
    );
    $assert('sec02_admin_editor_publish_redirect', in_array($resEditorPub['status'], [302, 303], true), 'Admin: Editor successfully publishes review post');

    // 4.10 Editor Session can trash post
    $resEditorTrash = $httpAdminCall(
        'POST',
        '/admin/posts/3/trash',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['_csrf' => $csrfEditor]),
        $cookieEditor,
    );
    $assert('sec02_admin_editor_trash_redirect', in_array($resEditorTrash['status'], [302, 303], true), 'Admin: Editor successfully trashes post');

    // 4.11 Admin Session can permanently delete post
    $cookieAdmin = $tmpDir . '/storage/admin_cookies.txt';
    $csrfAdmin = $loginAdminAs('admin_user', 'SecretPassword123!', $cookieAdmin);
    $assert('sec02_admin_admin_login_ok', $csrfAdmin !== '', 'Admin: Admin successfully logged in');

    $resAdminDelete = $httpAdminCall(
        'POST',
        '/admin/posts/3/delete',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['_csrf' => $csrfAdmin]),
        $cookieAdmin,
    );
    $assert('sec02_admin_admin_delete_permanent_redirect', in_array($resAdminDelete['status'], [302, 303], true), 'Admin: Admin successfully deletes post permanently');

    // 4.12 Author Session cannot update live published post (Post 4)
    $resAdminUpdatePub = $httpAdminCall(
        'POST',
        '/admin/posts/4',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            '_csrf' => $csrfAuthor1,
            'title' => 'Tampered Live Post Form',
            'content' => 'Tampered content',
        ]),
        $cookieAuthor1,
    );
    $assert('sec02_admin_author_update_published_forbidden', $resAdminUpdatePub['status'] === 403, 'Admin: Author updating live published post returns 403 Forbidden');

    // 4.13 Author Session cannot restore revision on live published post
    $resAdminRestoreRev = $httpAdminCall(
        'POST',
        '/admin/posts/4/revisions/1/restore',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['_csrf' => $csrfAuthor1]),
        $cookieAuthor1,
    );
    $assert('sec02_admin_author_restore_revision_published_forbidden', $resAdminRestoreRev['status'] === 403, 'Admin: Author restoring revision on live published post returns 403 Forbidden');

    // 4.14 Author create form with ?translate_from=5 does NOT leak other author draft title
    $formTranslateCross = $httpAdminCall('GET', '/admin/posts/create?translate_from=5', [], null, $cookieAuthor1);
    $assert('sec02_admin_author_cross_translate_leak_prevented', !str_contains($formTranslateCross['body'], 'Author 2 Draft Post'), 'Admin: Author translate_from does not leak another author draft title');

    // 4.14.1 Author Session direct translation_group_id injection does NOT link or leak victim draft
    $resAdminTgroup = $httpAdminCall(
        'POST',
        '/admin/posts',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            '_csrf' => $csrfAuthor1,
            'title' => 'Author Rogue Tgroup Post',
            'content' => 'Trying to inject translation_group_id=5',
            'status' => 'draft',
            'lang' => 'en',
            'translation_group_id' => 5,
        ]),
        $cookieAuthor1,
    );
    $latestAuthorPost = $pdo->query("SELECT id, translation_group_id FROM posts WHERE title = 'Author Rogue Tgroup Post' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $latestPostId = (int) ($latestAuthorPost['id'] ?? 0);
    $latestGroupId = (int) ($latestAuthorPost['translation_group_id'] ?? 0);
    $editPage = $httpAdminCall('GET', '/admin/posts/' . $latestPostId . '/edit', [], null, $cookieAuthor1);
    $hasLeakedVictimInEdit = str_contains($editPage['body'], 'Author 2 Draft Post');
    $assert('sec02_admin_author_translation_group_leak_blocked', $latestGroupId !== 5 && !$hasLeakedVictimInEdit, 'Admin: Author cannot inject translation_group_id pointing to another author draft');

    // 4.14.2 Author translate_from on Admin post with translation_group_id=NULL does NOT mutate source post
    $pdo->exec("UPDATE posts SET translation_group_id = NULL WHERE id = 1");
    $resAdminTransNull = $httpAdminCall(
        'POST',
        '/admin/posts',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            '_csrf' => $csrfAuthor1,
            'title' => 'Author Translate Admin Null Post',
            'content' => 'Trying to translate admin post with null translation_group_id',
            'status' => 'draft',
            'lang' => 'de',
            'translate_from' => 1,
        ]),
        $cookieAuthor1,
    );
    $adminPostAfter = $pdo->query("SELECT translation_group_id FROM posts WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $adminGroupIdAfter = $adminPostAfter['translation_group_id'];
    $assert('sec02_admin_author_translate_null_does_not_mutate_source', $adminGroupIdAfter === null, 'Admin: Author translate_from on Admin post with NULL translation_group_id does not mutate source post');

    // 4.14.3 Positive Test: Author translating own post with NULL translation_group_id succeeds without 500
    $pdo->exec("UPDATE posts SET translation_group_id = NULL WHERE id = 2");
    $resAuthorOwnTrans = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Author Own Translation from Null Group',
        'content' => 'Valid translation content by owner',
        'lang' => 'en',
        'translate_from' => 2,
    ], $tokenAuthor1);
    $authorTransCreated = $resAuthorOwnTrans['status'] === 201;
    $post2After = $pdo->query("SELECT translation_group_id FROM posts WHERE id = 2")->fetch(PDO::FETCH_ASSOC);
    $assert('sec02_author_translate_own_null_group_success', $authorTransCreated && (int) ($post2After['translation_group_id'] ?? 0) === 2, 'API: Author translating own post with NULL translation_group_id succeeds without 500');

    // 4.14.4 Positive Test: Editor translating post with NULL translation_group_id succeeds without 500
    $pdo->exec("UPDATE posts SET translation_group_id = NULL WHERE id = 1");
    $resEditorTrans = $httpReq('POST', '/api/v1/posts', [
        'title' => 'Editor Translation from Null Group',
        'content' => 'Valid translation content by editor',
        'lang' => 'en',
        'translate_from' => 1,
    ], $tokenEditor);
    $editorTransCreated = $resEditorTrans['status'] === 201;
    $post1After = $pdo->query("SELECT translation_group_id FROM posts WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $assert('sec02_editor_translate_null_group_success', $editorTransCreated && (int) ($post1After['translation_group_id'] ?? 0) === 1, 'API: Editor translating post with NULL translation_group_id succeeds without 500');

    // 4.14.5 Admin JSON index filters unpublished sibling drafts
    $pdo->exec("UPDATE posts SET translation_group_id = 1 WHERE id IN (1, 5)");
    $jsonIndexRes = $httpAdminCall('GET', '/admin/posts', ['Accept: application/json'], null, $cookieAuthor1);
    $jsonIndexData = json_decode($jsonIndexRes['body'], true);
    $hasLeakedA2InJson = false;
    if (is_array($jsonIndexData['items'] ?? null)) {
        foreach ($jsonIndexData['items'] as $it) {
            $trans = is_array($it['translations'] ?? null) ? $it['translations'] : [];
            foreach ($trans as $tr) {
                if (($tr['id'] ?? 0) === 5 || str_contains((string) ($tr['title'] ?? ''), 'Author 2 Draft Post')) {
                    $hasLeakedA2InJson = true;
                    break 2;
                }
            }
        }
    }
    $assert('sec02_admin_json_index_filters_unauthorized_translations', $jsonIndexRes['status'] === 200 && !$hasLeakedA2InJson, 'Admin: wantsJson index filters unpublished sibling drafts for Author session');

    // 4.15 Author post list hides forbidden trash/delete action buttons for live content
    $postsListPage = $httpAdminCall('GET', '/admin/posts', [], null, $cookieAuthor1);
    $assert('sec02_admin_author_index_hides_forbidden_actions', !str_contains($postsListPage['body'], '/admin/posts/4/trash') && !str_contains($postsListPage['body'], 'Kalıcı Sil'), 'Admin: Author post index hides forbidden trash/delete buttons for live content');

    $testConfig = \Core\Config::fromFile($tmpDir);
    $session = new \Core\Session($testConfig);
    $authService = new \Core\Auth($db, $session, $testConfig);
    $view = new \Core\Admin\AdminView($testConfig, $session);

    // Test AdminView & PostController form options for Author role
    $postController = new \Core\Controllers\Admin\PostController(
        auth: $authService,
        session: $session,
        config: $testConfig,
        view: $view,
        posts: $postsRepo,
        taxonomies: $taxonomies,
        renderer: new \Core\Content\ContentRenderer(),
        media: new \Core\MediaEngine($db, $testConfig),
        series: new \Core\Content\SeriesRepository($db),
        policy: $policy,
        publicationService: $publicationService,
    );

    // Verify reflection / method capability
    $assert('sec02_controller_instantiated', $postController instanceof \Core\Controllers\Admin\PostController, 'PostController instantiated with AuthorizationPolicy & PublicationService');

    $allPassed = true;
    $passedCount = 0;
    $failedCount = 0;
    foreach ($assertions as $a) {
        if ($a['pass']) {
            $passedCount++;
        } else {
            $allPassed = false;
            $failedCount++;
        }
    }

    $outSummary = [
        'ok' => $allPassed,
        'suite' => 'r01_02_acceptance_test',
        'passed' => $passedCount,
        'failed' => $failedCount,
        'total' => count($assertions),
        'assertions' => $assertions,
    ];

    echo json_encode($outSummary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $exitCode = $allPassed ? 0 : 1;

} catch (\Throwable $e) {
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
        'assertions' => $assertions,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $exitCode = 1;
} finally {
    // Terminate ephemeral test server
    if (is_resource($serverProc)) {
        if (isset($serverPipes[0]) && is_resource($serverPipes[0])) { fclose($serverPipes[0]); }
        if (isset($serverPipes[1]) && is_resource($serverPipes[1])) { fclose($serverPipes[1]); }
        if (isset($serverPipes[2]) && is_resource($serverPipes[2])) { fclose($serverPipes[2]); }
        proc_terminate($serverProc);
        proc_close($serverProc);
    }

    // Clean up temporary extracted directory
    ReleaseSupport::removeDirectoryRecursive($tmpDir);
}

exit($exitCode);
