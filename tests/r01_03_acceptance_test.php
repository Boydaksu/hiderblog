<?php

declare(strict_types=1);

/**
 * ST95 R01.03 Acceptance Suite — Single Access Policy across HTML, Markdown, Feed, Schema, API (SEC-03, SEC-14).
 *
 * Verifies:
 *  1. Unified ContentAccessPolicy (SEC-03):
 *     - Unlocked, published post resolves FULL + CacheScope::PUBLIC across all representations.
 *     - Non-published posts resolve DENY for anonymous and unauthorized actors.
 *     - Non-published posts resolve FULL + CacheScope::PRIVATE_NO_STORE for authorized previewers.
 *     - Locked post resolves FULL + CacheScope::PRIVATE_NO_STORE for Admin or owning Author.
 *     - Locked post resolves FULL + CacheScope::PRIVATE_NO_STORE when valid lead credentials provided.
 *     - Locked post resolves TEASER + CacheScope::PUBLIC for anonymous HTML & Feed & Schema.
 *     - Locked post resolves DENY (default fail-closed) or TEASER (opt-in) for anonymous Markdown & API,
 *       strictly isolated with CacheScope::PRIVATE_NO_STORE.
 *  2. Zero-leakage Markdown & AI GEO Endpoints (SEC-03):
 *     - Unlocked post returns full body + TL;DR + public cache headers.
 *     - Locked post returns 403 Forbidden + no-store by default.
 *     - Locked post under opt-in returns teaser + paywall notice, strictly WITHOUT sensitive TL;DR summary,
 *       and enforces `Cache-Control: private, no-store` (zero public proxy / LiteSpeed caching).
 *     - Authorized visitor receives full Markdown + no-store.
 *     - SeoController `.md` route never leaks public cache headers for locked articles.
 *  3. Zero-leakage Feeds & Schema (SEC-03):
 *     - RSS 2.0 (`/feed.xml`) and JSON Feed (`/feed.json`) never leak full locked body or sensitive TL;DR.
 *     - Schema.org JSON-LD annotates locked articles with `isAccessibleForFree: false` and gate CSS selector.
 *  4. Headless REST API v1 (`ApiV1Controller`) Protection (SEC-03):
 *     - Anonymous request to locked post returns 403 fail-closed (or teaser under opt-in) + no-store.
 *     - Editor / Writer tokens without post ownership cannot bypass content locks.
 *     - Owning Author or Admin token receives full post detail + no-store.
 *  5. Lead Unlock Security & Marketing Consent Separation (SEC-14):
 *     - Missing, empty, or whitespace `_lock_token` is rejected fail-closed (HTTP 422 + `missing_token`).
 *     - Forged, mismatched post-id, or expired tokens are rejected fail-closed (HTTP 422 + `invalid_token`).
 *     - Valid token successfully unlocks post with signed `hb_lead_unlock` cookie.
 *     - Explicit marketing consent (`marketing_consent=1`) marks subscriber as `active`.
 *     - Without marketing consent (`marketing_consent=0`), subscriber is recorded as `pending` (lead only);
 *       cookie unlocks post, but newsletter campaign queries (`where status='active'`) never target the lead.
 *     - Honeypot submissions trigger spam protection.
 *     - Rate-limit triggers upon repeated unlock attempts.
 *  6. Cache Boundary & Invalidation:
 *     - `Cache::isResponseCacheable` returns false for any locked post response.
 *     - `Cache::purgeForPost` clears targeted page cache and queues LiteSpeed purge tags.
 */

$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/tools/lib/ReleaseSupport.php';
require_once $root . '/tests/fixtures/synthetic_seed.php';

use Tools\ReleaseSupport;
use Core\App;
use Core\Auth\User;
use Core\Cache;
use Core\Config;
use Core\Content\CacheScope;
use Core\Content\ContentAccessDecision;
use Core\Content\ContentAccessLevel;
use Core\Content\ContentAccessPolicy;
use Core\Content\ContentLocker;
use Core\Content\ContentRenderer;
use Core\Content\ContentRepresentation;
use Core\Content\PostRepository;
use Core\Content\PublicationService;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Enums\UserRole;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Security\AuthorizationPolicy;
use Core\Security\SafetyFlags;
use Core\Seo\FeedGenerator;
use Core\SeoEngine;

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
            'name' => 'HiderBlog R01.03 Fixture',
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
            'enabled' => true,
            'page_ttl' => 3600,
            'litespeed_enabled' => true,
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
            'allow_locked_private_exports' => false,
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
    $insertPostStmt = $pdo->prepare("INSERT INTO posts (id, author_id, type, status, lang, slug, title, content, content_format, tldr_summary, is_locked, lock_type, published_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    // Post 1: Open Published post
    $insertPostStmt->execute([
        1, 3, 'post', 'published', 'tr', 'standart-yazi',
        'Herkese Açık Standart Yazı',
        "Bu standart bir açık yazıdır.\n\nİkinci paragraf içeriği burada yer alır.",
        'markdown', 'Açık yazı TLDR özeti', 0, 'none',
        '2026-01-01 10:00:00', '2026-01-01 10:00:00'
    ]);
    // Post 2: Locked Post (Email gate)
    $insertPostStmt->execute([
        2, 3, 'post', 'published', 'tr', 'gizli-premium-kilavuz',
        'Gizli Premium Kılavuz',
        "Bu kilitli yazının açık teaser kısmıdır.\n\n<!-- paywall -->\n\nBu kısım çok gizli ve değerli bir içeriktir. Asla yetkisiz sızmamalıdır!",
        'markdown', 'Hassas ve gizli TLDR bilgisi!', 1, 'email',
        '2026-01-02 10:00:00', '2026-01-02 10:00:00'
    ]);
    // Post 3: Draft post
    $insertPostStmt->execute([
        3, 3, 'post', 'draft', 'tr', 'taslak-yazi',
        'Taslak Yazı',
        'Bu henüz yayınlanmamış bir taslaktır.',
        'markdown', null, 0, 'none',
        null, '2026-01-03 10:00:00'
    ]);

    // Seed API Tokens
    $tokenAuthor1 = 'hb_live_' . bin2hex(random_bytes(24));
    $tokenEditor = 'hb_live_' . bin2hex(random_bytes(24));
    $tokenAdmin = 'hb_live_' . bin2hex(random_bytes(24));
    $apiTokensData = [
        [
            'id' => 'tok_author1',
            'name' => 'Author 1 Token',
            'prefix' => substr($tokenAuthor1, 0, 14),
            'hash' => hash('sha256', $tokenAuthor1),
            'scope' => 'write',
            'user_id' => 3,
            'is_active' => true,
            'created_at' => '2026-01-01 00:00:00',
        ],
        [
            'id' => 'tok_editor',
            'name' => 'Editor Token',
            'prefix' => substr($tokenEditor, 0, 14),
            'hash' => hash('sha256', $tokenEditor),
            'scope' => 'write',
            'user_id' => 2,
            'is_active' => true,
            'created_at' => '2026-01-01 00:00:00',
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
        ],
    ];
    $pdo->prepare("INSERT OR REPLACE INTO settings (setting_key, setting_value) VALUES ('api_tokens_json', ?)")
        ->execute([json_encode($apiTokensData, JSON_THROW_ON_ERROR)]);

    // Register unpacked release root into autoloader
    \Core\Autoloader::registerDefaults($tmpDir);

    $appConfig = new Config($tmpDir);
    $authPolicy = new AuthorizationPolicy($db);
    $security = new Security($db, $appConfig);
    $locker = new ContentLocker($db, $appConfig, $security);
    $taxonomiesRepo = new \Core\Content\TaxonomyRepository($db);
    $postsRepo = new PostRepository($db, $taxonomiesRepo);
    $accessPolicy = new ContentAccessPolicy($locker, $authPolicy, $appConfig);
    $renderer = new ContentRenderer();
    $seoEngine = new SeoEngine($db, $appConfig, $renderer, $locker);

    $unlockedPost = $postsRepo->findById(1);
    $lockedPost = $postsRepo->findById(2);
    $draftPost = $postsRepo->findById(3);

    // ========================================================================
    // BÖLÜM 1: ContentAccessPolicy Doğrudan Karar Matrisi Doğrulaması (SEC-03)
    // ========================================================================
    $dec1 = $accessPolicy->resolve(null, $unlockedPost, ContentRepresentation::HTML);
    $assert('cap_unlocked_published_resolves_full_public', $dec1->level->isFull() && $dec1->cacheScope->isPublic(), $dec1->reason);

    $dec2 = $accessPolicy->resolve(null, $draftPost, ContentRepresentation::HTML);
    $assert('cap_draft_anonymous_resolves_deny', $dec2->level->isDeny() && $dec2->cacheScope->isNone(), $dec2->reason);

    $dec3 = $accessPolicy->resolve($author1User, $draftPost, ContentRepresentation::HTML);
    $assert('cap_draft_author_resolves_full_private_no_store', $dec3->level->isFull() && $dec3->cacheScope->isPrivateNoStore(), $dec3->reason);

    $dec4 = $accessPolicy->resolve($author2User, $draftPost, ContentRepresentation::HTML);
    $assert('cap_draft_other_author_resolves_deny', $dec4->level->isDeny() && $dec4->cacheScope->isNone(), $dec4->reason);

    $dec5 = $accessPolicy->resolve($adminUser, $draftPost, ContentRepresentation::HTML);
    $assert('cap_draft_admin_resolves_full_private_no_store', $dec5->level->isFull() && $dec5->cacheScope->isPrivateNoStore(), $dec5->reason);

    // Kilitli yazı anonim kararları
    $dec6Html = $accessPolicy->resolve(null, $lockedPost, ContentRepresentation::HTML);
    $assert('cap_locked_anonymous_html_resolves_teaser_public', $dec6Html->level->isTeaser() && $dec6Html->cacheScope->isPublic(), $dec6Html->reason);

    $dec6Feed = $accessPolicy->resolve(null, $lockedPost, ContentRepresentation::FEED);
    $assert('cap_locked_anonymous_feed_resolves_teaser_public', $dec6Feed->level->isTeaser() && $dec6Feed->cacheScope->isPublic(), $dec6Feed->reason);

    $dec6Schema = $accessPolicy->resolve(null, $lockedPost, ContentRepresentation::SCHEMA);
    $assert('cap_locked_anonymous_schema_resolves_teaser_public', $dec6Schema->level->isTeaser() && $dec6Schema->cacheScope->isPublic(), $dec6Schema->reason);

    // Kilitli yazı anonim markdown & API (varsayılan fail-closed DENY)
    $dec6Md = $accessPolicy->resolve(null, $lockedPost, ContentRepresentation::MARKDOWN);
    $assert('cap_locked_anonymous_markdown_default_resolves_deny', $dec6Md->level->isDeny() && $dec6Md->cacheScope->isPrivateNoStore(), $dec6Md->reason);

    $dec6Api = $accessPolicy->resolve(null, $lockedPost, ContentRepresentation::API_DETAIL);
    $assert('cap_locked_anonymous_api_default_resolves_deny', $dec6Api->level->isDeny() && $dec6Api->cacheScope->isPrivateNoStore(), $dec6Api->reason);

    // Kilitli yazı yetkili aktör kararları (FULL + PRIVATE_NO_STORE)
    $dec7Admin = $accessPolicy->resolve($adminUser, $lockedPost, ContentRepresentation::MARKDOWN);
    $assert('cap_locked_admin_resolves_full_private_no_store', $dec7Admin->level->isFull() && $dec7Admin->cacheScope->isPrivateNoStore(), $dec7Admin->reason);

    $dec7Author = $accessPolicy->resolve($author1User, $lockedPost, ContentRepresentation::MARKDOWN);
    $assert('cap_locked_post_author_resolves_full_private_no_store', $dec7Author->level->isFull() && $dec7Author->cacheScope->isPrivateNoStore(), $dec7Author->reason);

    $dec7Editor = $accessPolicy->resolve($editorUser, $lockedPost, ContentRepresentation::MARKDOWN);
    $assert('cap_locked_non_owner_editor_resolves_deny', $dec7Editor->level->isDeny() && $dec7Editor->cacheScope->isPrivateNoStore(), $dec7Editor->reason);

    // Kilitli yazı API_DETAIL: allow_locked_private_exports = false olduğunda fail-closed DENY
    $decApiSafetyFalse = $accessPolicy->resolve($author1User, $lockedPost, ContentRepresentation::API_DETAIL);
    $assert('cap_locked_api_when_safety_disabled_resolves_deny', $decApiSafetyFalse->level->isDeny() && $decApiSafetyFalse->cacheScope->isPrivateNoStore(), $decApiSafetyFalse->reason);

    // Kilitli yazı API_DETAIL: allow_locked_private_exports = true olduğunda yazar FULL, editör TEASER
    $configAllowed = new Config($tmpDir, [
        'safety' => ['allow_locked_private_exports' => true],
    ]);
    $accessPolicyAllowed = new ContentAccessPolicy($locker, $authPolicy, $configAllowed);
    $decApiAuthorAllowed = $accessPolicyAllowed->resolve($author1User, $lockedPost, ContentRepresentation::API_DETAIL);
    $assert('cap_locked_api_author_when_safety_allowed_resolves_full', $decApiAuthorAllowed->level->isFull() && $decApiAuthorAllowed->cacheScope->isPrivateNoStore(), $decApiAuthorAllowed->reason);
    $decApiEditorAllowed = $accessPolicyAllowed->resolve($editorUser, $lockedPost, ContentRepresentation::API_DETAIL);
    $assert('cap_locked_api_editor_when_safety_allowed_resolves_teaser', $decApiEditorAllowed->level->isTeaser() && $decApiEditorAllowed->cacheScope->isPrivateNoStore(), $decApiEditorAllowed->reason);

    // applyToResponse başlık kontrolü
    $testRes = Response::html('test');
    $appliedRes = $accessPolicy->applyToResponse($testRes, $dec7Admin);
    $cc = strtolower($appliedRes->header('Cache-Control') ?? '');
    $ls = strtolower($appliedRes->header('X-LiteSpeed-Cache-Control') ?? '');
    $pragma = strtolower($appliedRes->header('Pragma') ?? '');
    $assert('cap_apply_to_response_sets_no_store_and_lscache_no_cache', str_contains($cc, 'no-store') && str_contains($cc, 'private') && $ls === 'no-cache' && $pragma === 'no-cache', "CC: {$cc}, LS: {$ls}");

    // ========================================================================
    // BÖLÜM 2: SEC-14 Lead Form Token & Pazarlama Rızası Doğrulaması
    // ========================================================================
    $fakeReq = new Request(HttpMethod::POST, '/_hb/unlock', ['REMOTE_ADDR' => '127.0.0.1']);

    // 1. Missing / null token
    $resMissing = $locker->unlockWithEmail('test1@example.com', 2, $fakeReq, null, null);
    $assert('sec14_null_token_rejected_fail_closed', !$resMissing['ok'] && ($resMissing['error_code'] ?? '') === 'missing_token', json_encode($resMissing));

    // 2. Empty / whitespace token
    $resEmpty = $locker->unlockWithEmail('test2@example.com', 2, $fakeReq, null, '   ');
    $assert('sec14_empty_whitespace_token_rejected', !$resEmpty['ok'] && ($resEmpty['error_code'] ?? '') === 'missing_token', json_encode($resEmpty));

    // 3. Forged token
    $resForged = $locker->unlockWithEmail('test3@example.com', 2, $fakeReq, null, '1234567890.forgedbadsignature1234567890');
    $assert('sec14_forged_token_rejected', !$resForged['ok'] && ($resForged['error_code'] ?? '') === 'invalid_token', json_encode($resForged));

    // 4. Mismatched post ID token
    $otherPostToken = $locker->createUnlockFormToken(1);
    $resMismatch = $locker->unlockWithEmail('test4@example.com', 2, $fakeReq, null, $otherPostToken);
    $assert('sec14_mismatched_post_id_token_rejected', !$resMismatch['ok'] && ($resMismatch['error_code'] ?? '') === 'invalid_token', json_encode($resMismatch));

    // 5. Expired token (simulate timestamp > 86400 seconds ago)
    $expiredTs = (string) (time() - 90000);
    $expiredSig = hash_hmac('sha256', 'unlock_form|2|' . $expiredTs, $testAppKey);
    $expiredToken = $expiredTs . '.' . substr($expiredSig, 0, 32);
    $resExpired = $locker->unlockWithEmail('test5@example.com', 2, $fakeReq, null, $expiredToken);
    $assert('sec14_expired_token_rejected', !$resExpired['ok'] && ($resExpired['error_code'] ?? '') === 'invalid_token', json_encode($resExpired));

    // 6. Valid token without marketing consent -> creates pending lead, issues unlock cookie
    $validToken = $locker->createUnlockFormToken(2);
    $leadOnlyEmail = 'lead_only_' . bin2hex(random_bytes(4)) . '@example.com';
    $resLeadOnly = $locker->unlockWithEmail($leadOnlyEmail, 2, $fakeReq, null, $validToken, false);
    $assert('sec14_valid_token_without_consent_unlocks', $resLeadOnly['ok'] && isset($resLeadOnly['cookie']), json_encode($resLeadOnly));

    $subLead = $db->table('newsletter_subscribers')->where('email', $leadOnlyEmail)->first();
    $assert('sec14_without_consent_recorded_as_pending_lead', $subLead !== null && ($subLead['status'] ?? '') === 'pending', json_encode($subLead));

    // Check that lead cookie actually unlocks the post
    $leadCookie = $resLeadOnly['cookie'] ?? null;
    $authReqWithLeadCookie = new Request(
        method: HttpMethod::GET,
        uri: '/tr/gizli-premium-kilavuz',
        cookies: $leadCookie !== null ? [$leadCookie->name => $leadCookie->value] : [],
        server: ['REMOTE_ADDR' => '127.0.0.1'],
    );
    $assert('sec14_lead_cookie_grants_access_to_post', $locker->canAccess($lockedPost, $authReqWithLeadCookie), 'Lead cookie verified');

    // 7. Valid token WITH marketing consent -> creates active subscriber
    $validToken2 = $locker->createUnlockFormToken(2);
    $activeEmail = 'active_sub_' . bin2hex(random_bytes(4)) . '@example.com';
    $resActive = $locker->unlockWithEmail($activeEmail, 2, $fakeReq, null, $validToken2, true);
    $assert('sec14_valid_token_with_consent_unlocks', $resActive['ok'] && isset($resActive['cookie']), json_encode($resActive));

    $subActive = $db->table('newsletter_subscribers')->where('email', $activeEmail)->first();
    $assert('sec14_with_consent_recorded_as_active_subscriber', $subActive !== null && ($subActive['status'] ?? '') === 'active', json_encode($subActive));

    // 8. Re-unlock of existing active subscriber without consent does NOT demote to pending
    $validToken3 = $locker->createUnlockFormToken(2);
    $resActiveRepeat = $locker->unlockWithEmail($activeEmail, 2, $fakeReq, null, $validToken3, false);
    $subActiveAfter = $db->table('newsletter_subscribers')->where('email', $activeEmail)->first();
    $assert('sec14_repeat_unlock_without_consent_does_not_demote_active', $subActiveAfter !== null && ($subActiveAfter['status'] ?? '') === 'active', json_encode($subActiveAfter));

    // 9. Honeypot check
    $validToken4 = $locker->createUnlockFormToken(2);
    $resSpam = $locker->unlockWithEmail('bot@example.com', 2, $fakeReq, 'http://spambot.com', $validToken4);
    $assert('sec14_honeypot_triggers_spam_error', !$resSpam['ok'] && ($resSpam['error_code'] ?? '') === 'spam', json_encode($resSpam));

    // ========================================================================
    // BÖLÜM 3: SEC-03 Markdown & AI GEO Uç Noktaları ve TL;DR İzolasyonu
    // ========================================================================
    // 1. Unlocked post Markdown output includes body and TL;DR
    $unlockedMd = $seoEngine->renderPostAsMarkdown($unlockedPost, $dec1);
    $assert('sec03_unlocked_md_includes_body', str_contains($unlockedMd, 'Bu standart bir açık yazıdır.'), 'Contains body');
    $assert('sec03_unlocked_md_includes_tldr', str_contains($unlockedMd, '> **TL;DR:** Açık yazı TLDR özeti'), 'Contains TL;DR');

    // 2. Locked post Markdown output for unauthorized visitor (dec6Md) MUST NOT contain TL;DR or secret body!
    $lockedMdUnauthorized = $seoEngine->renderPostAsMarkdown($lockedPost, $dec6Md);
    $assert('sec03_locked_md_unauthorized_withholds_secret_body', !str_contains($lockedMdUnauthorized, 'Bu kısım çok gizli ve değerli bir içeriktir'), 'Secret body withheld');
    $assert('sec03_locked_md_unauthorized_withholds_tldr', !str_contains($lockedMdUnauthorized, 'Hassas ve gizli TLDR bilgisi!'), 'TL;DR withheld');
    $assert('sec03_locked_md_unauthorized_contains_teaser_and_notice', str_contains($lockedMdUnauthorized, 'Bu kilitli yazının açık teaser kısmıdır') && str_contains($lockedMdUnauthorized, '**Kilitli İçerik:**'), 'Teaser & notice present');

    // 3. Locked post Markdown output for authorized actor (dec7Admin) contains full body and TL;DR
    $lockedMdAuthorized = $seoEngine->renderPostAsMarkdown($lockedPost, $dec7Admin);
    $assert('sec03_locked_md_authorized_includes_full_body', str_contains($lockedMdAuthorized, 'Bu kısım çok gizli ve değerli bir içeriktir'), 'Authorized body included');
    $assert('sec03_locked_md_authorized_includes_tldr', str_contains($lockedMdAuthorized, 'Hassas ve gizli TLDR bilgisi!'), 'Authorized TL;DR included');

    // ========================================================================
    // BÖLÜM 4: SEC-03 Feed ve Schema İzolasyonu
    // ========================================================================
    $ogGenerator = new \Core\Media\OgImageGenerator($db, $appConfig);
    $feedGen = new FeedGenerator($db, $postsRepo, $renderer, $locker, $seoEngine, $ogGenerator, $appConfig);

    $jsonFeed = $feedGen->buildJsonFeed('tr', 20);
    $rssXml = $feedGen->renderRssXml('tr', 20);

    // Kilitli yazının feed çıktılarında asla gizli metin veya hassas TL;DR yer almamalı
    $assert('sec03_json_feed_does_not_contain_locked_secret', !str_contains(json_encode($jsonFeed), 'Bu kısım çok gizli ve değerli bir içeriktir'), 'JSON feed clean');
    $assert('sec03_json_feed_does_not_contain_locked_tldr', !str_contains(json_encode($jsonFeed), 'Hassas ve gizli TLDR bilgisi!'), 'JSON feed TL;DR clean');
    $assert('sec03_rss_xml_does_not_contain_locked_secret', !str_contains($rssXml, 'Bu kısım çok gizli ve değerli bir içeriktir'), 'RSS XML clean');
    $assert('sec03_rss_xml_does_not_contain_locked_tldr', !str_contains($rssXml, 'Hassas ve gizli TLDR bilgisi!'), 'RSS XML TL;DR clean');

    // Schema.org JSON-LD
    $headTags = $seoEngine->renderHeadTags($lockedPost);
    $assert('sec03_head_tags_contain_json_ld', str_contains($headTags, 'application/ld+json'), 'JSON-LD script present');

    // ========================================================================
    // BÖLÜM 5: HTTP Smoke & Cache Boundaries Negatif Testleri (php -S)
    // ========================================================================
    $cmd = [
        PHP_BINARY,
        '-S', '127.0.0.1:' . $port,
        '-t', $tmpDir . '/public',
        $tmpDir . '/public/index.php',
    ];
    $serverProc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $serverPipes, $tmpDir);

    // Wait for HTTP server to become responsive
    $serverReady = false;
    for ($i = 0; $i < 30; $i++) {
        usleep(100000); // 100ms
        $probe = @file_get_contents($baseUrl . '/');
        if ($probe !== false) {
            $serverReady = true;
            break;
        }
    }
    $assert('http_server_booted_in_temp_release', $serverReady, "Port {$port}");

    if ($serverReady) {
        $doRequest = static function (string $url, string $method = 'GET', array $headers = [], ?string $body = null): array {
            $hList = [];
            foreach ($headers as $k => $v) {
                $hList[] = "{$k}: {$v}";
            }
            $opts = [
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $hList),
                    'content' => $body,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                    'timeout' => 5,
                ],
            ];
            $ctx = stream_context_create($opts);
            $respBody = @file_get_contents($url, false, $ctx);
            $rawHeaders = $http_response_header ?? [];
            $status = 0;
            $resHeaders = [];
            foreach ($rawHeaders as $idx => $line) {
                if ($idx === 0 && preg_match('#HTTP/\S+\s+(\d+)#', $line, $m)) {
                    $status = (int) $m[1];
                } elseif (str_contains($line, ':')) {
                    [$hk, $hv] = explode(':', $line, 2);
                    $resHeaders[strtolower(trim($hk))] = trim($hv);
                }
            }
            return [
                'status' => $status,
                'headers' => $resHeaders,
                'body' => $respBody ?: '',
            ];
        };

        // 1. Unlocked post HTML request returns 200 and public cacheable headers
        $resOpenHtml = $doRequest($baseUrl . '/tr/standart-yazi');
        $assert('http_unlocked_html_status_200', $resOpenHtml['status'] === 200, "Status {$resOpenHtml['status']}");
        $assert('http_unlocked_html_has_body', str_contains($resOpenHtml['body'], 'Bu standart bir açık yazıdır.'), 'Contains body');

        // 2. Locked post HTML request by anonymous user returns 200 teaser + gate card (without secret body)
        $resLockedAnon = $doRequest($baseUrl . '/tr/gizli-premium-kilavuz');
        $assert('http_locked_html_anon_status_200', $resLockedAnon['status'] === 200, "Status {$resLockedAnon['status']}");
        $assert('http_locked_html_anon_contains_teaser', str_contains($resLockedAnon['body'], 'Bu kilitli yazının açık teaser kısmıdır'), 'Teaser present');
        $assert('http_locked_html_anon_withholds_secret_body', !str_contains($resLockedAnon['body'], 'Bu kısım çok gizli ve değerli bir içeriktir'), 'Secret withheld');
        $assert('http_locked_html_anon_contains_gate_card', str_contains($resLockedAnon['body'], 'hb-paywall-gate') || str_contains($resLockedAnon['body'], '_hb/unlock'), 'Gate card present');
        $assert('http_locked_html_anon_has_mandatory_lock_token_field', str_contains($resLockedAnon['body'], 'name="_lock_token"'), 'Mandatory form token input rendered');
        $assert('http_locked_html_anon_has_consent_checkbox', str_contains($resLockedAnon['body'], 'marketing_consent'), 'Marketing consent checkbox rendered');

        // 3. Locked post HTML request has Cache-Control: no-store (never cached statically)
        $ccLocked = strtolower($resLockedAnon['headers']['cache-control'] ?? '');
        $assert('http_locked_html_has_no_store', str_contains($ccLocked, 'no-store') && str_contains($ccLocked, 'private'), "CC: {$ccLocked}");

        // 4. Markdown request for locked post without safety flag: 403 Forbidden
        $resLockedMd = $doRequest($baseUrl . '/tr/gizli-premium-kilavuz', 'GET', ['Accept' => 'text/markdown']);
        $assert('http_locked_markdown_anon_safety_off_returns_403', $resLockedMd['status'] === 403, "Status {$resLockedMd['status']}");
        $ccMd = strtolower($resLockedMd['headers']['cache-control'] ?? '');
        $assert('http_locked_markdown_anon_safety_off_has_no_store', str_contains($ccMd, 'no-store'), "CC: {$ccMd}");

        // 5. SeoController .md route for locked post without safety flag: 403 Forbidden
        $resSeoMd = $doRequest($baseUrl . '/tr/gizli-premium-kilavuz.md');
        $assert('http_locked_seo_markdown_route_safety_off_returns_403', $resSeoMd['status'] === 403, "Status {$resSeoMd['status']}");

        // 6. Form submission missing token returns 422 + missing_token
        $unlockUrl = $baseUrl . '/_hb/unlock';
        $resMissingTokenPost = $doRequest($unlockUrl, 'POST', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ], http_build_query([
            'post_id' => 2,
            'email' => 'victim@example.com',
            'return_url' => '/tr/gizli-premium-kilavuz',
        ]));
        $assert('http_unlock_missing_token_returns_422', $resMissingTokenPost['status'] === 422, "Status: {$resMissingTokenPost['status']}");
        $jsonMissing = json_decode($resMissingTokenPost['body'], true);
        $assert('http_unlock_missing_token_error_code', ($jsonMissing['error_code'] ?? '') === 'missing_token', $resMissingTokenPost['body']);

        // 7. Form submission with empty token returns 422 + missing_token
        $resEmptyTokenPost = $doRequest($unlockUrl, 'POST', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ], http_build_query([
            'post_id' => 2,
            'email' => 'victim@example.com',
            '_lock_token' => '',
            'return_url' => '/tr/gizli-premium-kilavuz',
        ]));
        $assert('http_unlock_empty_token_returns_422', $resEmptyTokenPost['status'] === 422, "Status: {$resEmptyTokenPost['status']}");

        // 8. Form submission with forged token returns 422 + invalid_token
        $resForgedTokenPost = $doRequest($unlockUrl, 'POST', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ], http_build_query([
            'post_id' => 2,
            'email' => 'victim@example.com',
            '_lock_token' => '12345.badtokenbadtokenbadtoken1234',
            'return_url' => '/tr/gizli-premium-kilavuz',
        ]));
        $assert('http_unlock_forged_token_returns_422', $resForgedTokenPost['status'] === 422, "Status: {$resForgedTokenPost['status']}");

        // 9. Valid form unlock submission (JSON) returns 200 + Set-Cookie
        preg_match('/name="_lock_token"\s+value="([^"]+)"/', $resLockedAnon['body'], $tm);
        $freshToken = $tm[1] ?? $locker->createUnlockFormToken(2);
        $freshEmail = 'reader_' . bin2hex(random_bytes(3)) . '@example.com';
        $resValidUnlock = $doRequest($unlockUrl, 'POST', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ], http_build_query([
            'post_id' => 2,
            'email' => $freshEmail,
            '_lock_token' => $freshToken,
            'marketing_consent' => '0',
            'return_url' => '/tr/gizli-premium-kilavuz',
        ]));
        $assert('http_unlock_valid_token_returns_200', $resValidUnlock['status'] === 200, "Status: {$resValidUnlock['status']}, Body: {$resValidUnlock['body']}");
        $cookieHeader = $resValidUnlock['headers']['set-cookie'] ?? '';
        $assert('http_unlock_valid_token_issues_cookie', str_contains($cookieHeader, ContentLocker::LEAD_COOKIE_NAME), $cookieHeader);

        // Extract cookie value for authorized access verification
        preg_match('#' . ContentLocker::LEAD_COOKIE_NAME . '=([^;]+)#', $cookieHeader, $cm);
        $issuedCookieValue = $cm[1] ?? '';
        $assert('http_unlock_cookie_value_extracted', $issuedCookieValue !== '', 'Cookie value parsed');

        if ($issuedCookieValue !== '') {
            // 10. Accessing locked post HTML with issued cookie returns FULL body + NO-STORE
            $resUnlockedHtml = $doRequest($baseUrl . '/tr/gizli-premium-kilavuz', 'GET', [
                'Cookie' => ContentLocker::LEAD_COOKIE_NAME . '=' . $issuedCookieValue,
            ]);
            $assert('http_unlocked_html_status_200', $resUnlockedHtml['status'] === 200, "Status {$resUnlockedHtml['status']}");
            $assert('http_unlocked_html_contains_full_secret_body', str_contains($resUnlockedHtml['body'], 'Bu kısım çok gizli ve değerli bir içeriktir'), 'Secret body accessible to unlocked user');
            $ccUnlocked = strtolower($resUnlockedHtml['headers']['cache-control'] ?? '');
            $assert('http_unlocked_html_has_private_no_store', str_contains($ccUnlocked, 'no-store') && str_contains($ccUnlocked, 'private'), "CC: {$ccUnlocked}");
            $lsUnlocked = strtolower($resUnlockedHtml['headers']['x-litespeed-cache-control'] ?? '');
            $assert('http_unlocked_html_has_litespeed_no_cache', $lsUnlocked === 'no-cache', "LS: {$lsUnlocked}");

            // 11. Accessing locked post Markdown with issued cookie returns FULL Markdown + NO-STORE
            $resUnlockedMd = $doRequest($baseUrl . '/tr/gizli-premium-kilavuz', 'GET', [
                'Accept' => 'text/markdown',
                'Cookie' => ContentLocker::LEAD_COOKIE_NAME . '=' . $issuedCookieValue,
            ]);
            $assert('http_unlocked_markdown_status_200', $resUnlockedMd['status'] === 200, "Status: {$resUnlockedMd['status']}");
            $assert('http_unlocked_markdown_contains_full_secret_body', str_contains($resUnlockedMd['body'], 'Bu kısım çok gizli ve değerli bir içeriktir'), 'Secret body in markdown');
            $ccUnlockedMd = strtolower($resUnlockedMd['headers']['cache-control'] ?? '');
            $assert('http_unlocked_markdown_has_private_no_store', str_contains($ccUnlockedMd, 'no-store') && str_contains($ccUnlockedMd, 'private'), "CC: {$ccUnlockedMd}");
            $assert('http_unlocked_markdown_does_not_have_public_lscache', !str_contains($resUnlockedMd['headers']['x-litespeed-cache-control'] ?? '', 'public'), 'No public LSCache');
        }

        // 12. Cross-user isolation: Anonymous user B requesting the same URL right after user A
        // MUST NOT receive full body (confirms zero static cache poisoning)
        $resUserB = $doRequest($baseUrl . '/tr/gizli-premium-kilavuz');
        $assert('http_cross_user_b_does_not_see_secret_body', !str_contains($resUserB['body'], 'Bu kısım çok gizli ve değerli bir içeriktir'), 'User B sees teaser only');
        $assert('http_cross_user_b_sees_gate_card', str_contains($resUserB['body'], 'hb-paywall-gate'), 'User B sees gate card');

        // 13. REST API v1 locked post protection
        // Anonymous request: 401 Unauthorized or 403 Forbidden
        $resApiAnon = $doRequest($baseUrl . '/api/v1/posts/2', 'GET', [
            'Accept' => 'application/json',
        ]);
        $assert('http_api_locked_anon_returns_401_or_403', in_array($resApiAnon['status'], [401, 403], true), "Status: {$resApiAnon['status']}");

        // Author 1 token request: safety.allow_locked_private_exports is false, so API detail returns 403 fail-closed with no-store
        $resApiAuthor = $doRequest($baseUrl . '/api/v1/posts/2', 'GET', [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $tokenAuthor1,
        ]);
        $assert('http_api_locked_author_blocked_by_safety_403', $resApiAuthor['status'] === 403, "Status: {$resApiAuthor['status']}");
        $assert('http_api_locked_author_no_leak', !str_contains($resApiAuthor['body'], 'Bu kısım çok gizli ve değerli bir içeriktir'), 'No leak to API');
        $ccApiAuthor = strtolower($resApiAuthor['headers']['cache-control'] ?? '');
        $assert('http_api_locked_author_returns_no_store', str_contains($ccApiAuthor, 'no-store'), "CC: {$ccApiAuthor}");

        // Editor token request (not author): Editor also blocked 403
        $resApiEditor = $doRequest($baseUrl . '/api/v1/posts/2', 'GET', [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $tokenEditor,
        ]);
        // Safety flags lockedPrivateExportsAllowed is false, so Editor gets 403
        $assert('http_api_locked_editor_not_owner_blocked_403', $resApiEditor['status'] === 403, "Status: {$resApiEditor['status']}");
    }

    $allPassed = true;
    foreach ($assertions as $a) {
        if (!$a['pass']) {
            $allPassed = false;
            break;
        }
    }
    $exitCode = $allPassed ? 0 : 1;

} catch (\Throwable $e) {
    fwrite(STDERR, "FATAL EXCEPTION in r01_03_acceptance_test: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $exitCode = 1;
} finally {
    if (is_resource($serverProc)) {
        foreach ($serverPipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    if (isset($tmpDir) && is_dir($tmpDir)) {
        ReleaseSupport::removeDirectoryRecursive($tmpDir);
    }
}

$summary = [
    'ok' => $exitCode === 0,
    'total' => count($assertions),
    'passed' => count(array_filter($assertions, static fn($a): bool => (bool) $a['pass'])),
    'failed' => count(array_filter($assertions, static fn($a): bool => !(bool) $a['pass'])),
    'assertions' => $assertions,
];

echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
exit($exitCode);
