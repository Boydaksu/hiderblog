<?php

declare(strict_types=1);

/**
 * Publishing core: full revisions + retention, optimistic locking (no silent overwrite), autosave,
 * Markdown ":::" blocks, site search, author pages, menu, archive pagination, scheduled publishing.
 */

use Core\App;
use Core\Config;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Content\PostVersionConflict;
use Core\Content\TaxonomyRepository;
use Core\Cron;
use Core\Database;
use Core\Enums\HttpMethod;
use Core\Installer;
use Core\Request;
use Core\Session;
use Core\Themes\SiteMenu;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$tmpRoot = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/hb_publishing_' . bin2hex(random_bytes(5));
@mkdir($tmpRoot, 0775, true);

$rmDir = static function (string $dir) use (&$rmDir): void {
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
};

try {
    $siteDir = $tmpRoot . '/site';
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'storage/backups', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }
    @symlink($repoRoot . '/themes', $siteDir . '/themes');
    $install = (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'Yayın Testi', 'site_url' => 'http://127.0.0.1', 'timezone' => 'Europe/Istanbul', 'locale' => 'tr',
        'db_driver' => 'sqlite', 'sqlite_path' => 'storage/database.sqlite', 'admin_path' => 'yonetim-pub',
        'admin_username' => 'gizli_giris_adi', 'admin_email' => 'admin@example.com', 'admin_display_name' => 'Ayşe Yılmaz',
        'admin_password' => 'StrongPassphrase!2026', 'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);
    $assert('site_installed', ($install['ok'] ?? false) === true);
    $cfg = (array) require $siteDir . '/config.php';
    $cfg['content']['revisions_keep'] = 3;
    if (!is_dir($siteDir . '/themes')) {
        $cfg['paths']['themes'] = $repoRoot . '/themes';
    }

    Core\Event::clear();
    $app = new App($siteDir, new Config($siteDir, $cfg, true), registerErrorHandlers: false);
    $app->boot();
    /** @var Database $db */
    $db = $app->make(Database::class);
    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $adminId = (int) $db->fetchColumn('SELECT id FROM users ORDER BY id LIMIT 1');

    $newPost = static function (array $over = []) use ($posts, $adminId): int {
        static $n = 0;
        $n++;

        return $posts->create(array_merge([
            'type' => 'post', 'status' => 'published', 'lang' => 'tr', 'slug' => 'yazi-' . $n, 'title' => 'Yazı ' . $n,
            'excerpt' => 'Özet ' . $n, 'content' => 'İçerik ' . $n, 'content_format' => 'markdown', 'published_at' => gmdate('Y-m-d H:i:s', time() - 3600 * $n),
        ], $over), $adminId);
    };

    // ------------------------------------------------------------------ revisions
    $pid = $newPost(['title' => 'İlk başlık', 'excerpt' => 'ilk özet', 'seo_title' => 'İlk SEO']);
    $v0 = (int) $posts->findById($pid)['lock_version'];
    $posts->update($pid, ['title' => 'İkinci başlık', 'excerpt' => 'ikinci özet', 'seo_title' => 'İkinci SEO'], $adminId, $v0);
    $revs = $posts->revisions($pid);
    $assert(
        'revision_is_full_snapshot',
        count($revs) === 1 && $revs[0]['title'] === 'İlk başlık' && $revs[0]['excerpt'] === 'ilk özet' && $revs[0]['seo_title'] === 'İlk SEO' && $revs[0]['content_format'] === 'markdown',
        json_encode($revs[0] ?? []) ?: '',
    );
    $posts->update($pid, ['excerpt' => 'yalnız özet değişti'], $adminId);
    $assert('excerpt_only_change_is_revisioned', count($posts->revisions($pid)) === 2);
    for ($i = 3; $i <= 6; $i++) {
        $posts->update($pid, ['title' => 'Başlık ' . $i], $adminId);
    }
    $assert('retention_limit_respected', count($posts->revisions($pid)) === 3 && (int) $db->fetchColumn('SELECT COUNT(*) FROM post_revisions WHERE post_id = ?', [$pid]) === 3);

    $target = $posts->revisions($pid)[2];
    $posts->restoreRevision($pid, (int) $target['id'], $adminId);
    $restored = $posts->findById($pid);
    $latestRev = $posts->revisions($pid)[0];
    $assert(
        'restore_brings_back_all_fields_and_is_undoable',
        $restored['title'] === $target['title'] && $restored['excerpt'] === $target['excerpt'] && $latestRev['reason'] === 'before_restore' && $latestRev['title'] === 'Başlık 6',
        json_encode([$restored['title'], $target['title'], $latestRev['reason'] ?? null]) ?: '',
    );

    // ------------------------------------------------------------------ optimistic locking
    $lockPid = $newPost(['title' => 'Kilit testi']);
    $loaded = (int) $posts->findById($lockPid)['lock_version'];
    $posts->update($lockPid, ['content' => 'Sekme A kaydetti'], $adminId, $loaded);
    $conflict = false;
    try {
        $posts->update($lockPid, ['content' => 'Sekme B kaydetti'], $adminId, $loaded);
    } catch (PostVersionConflict) {
        $conflict = true;
    }
    $assert('stale_save_rejected_without_overwrite', $conflict && $posts->findById($lockPid)['content'] === 'Sekme A kaydetti');

    // ------------------------------------------------------------------ HTTP: login helper
    $cookie = $app->config->string('session.name', 'hb_session');
    $app->handle(new Request(HttpMethod::GET, '/yonetim-pub/login'));
    $sess = $app->make(Session::class);
    $sid = (string) ($sess->id ?? '');
    $login = $app->handle(new Request(HttpMethod::POST, '/yonetim-pub/login', post: ['_csrf' => $sess->csrfToken, 'identifier' => 'gizli_giris_adi', 'password' => 'StrongPassphrase!2026'], cookies: [$cookie => $sid]));
    foreach ($login->cookies as $ck) {
        if ($ck->name === $cookie && $ck->value !== '') {
            $sid = $ck->value;
        }
    }
    if ($app->make(Session::class)->id !== null) {
        $sid = (string) $app->make(Session::class)->id;
    }
    $csrf = $app->make(Session::class)->csrfToken;
    $http = static function (HttpMethod $m, string $path, array $post = [], bool $json = false, array $query = []) use ($app, $cookie, &$sid, &$csrf): Core\Response {
        return $app->handle(new Request($m, $path, query: $query, post: $post + ['_csrf' => $csrf], cookies: [$cookie => $sid], headers: $json ? ['accept' => 'application/json'] : []));
    };

    $current = $posts->findById($lockPid);
    $stale = $http(HttpMethod::POST, '/yonetim-pub/posts/' . $lockPid, ['title' => 'Kilit testi', 'slug' => (string) $current['slug'], 'lang' => 'tr', 'status' => 'published', 'content_format' => 'markdown', 'content' => 'Benim metnim kaybolmasın', 'expected_version' => (string) $loaded]);
    $assert(
        'http_conflict_409_keeps_editor_text',
        $stale->statusCode === 409 && str_contains($stale->body, 'Benim metnim kaybolmasın') && str_contains($stale->body, 'name="expected_version" value="' . (int) $current['lock_version'] . '"')
            && $posts->findById($lockPid)['content'] === 'Sekme A kaydetti',
        'status=' . $stale->statusCode,
    );
    $ok = $http(HttpMethod::POST, '/yonetim-pub/posts/' . $lockPid, ['title' => 'Kilit testi', 'slug' => (string) $current['slug'], 'lang' => 'tr', 'status' => 'published', 'content_format' => 'markdown', 'content' => 'Benim metnim kaybolmasın', 'expected_version' => (string) $current['lock_version']]);
    $assert('deliberate_resave_wins_and_keeps_other_in_history', $ok->statusCode === 303 && $posts->findById($lockPid)['content'] === 'Benim metnim kaybolmasın' && $posts->revisions($lockPid)[0]['content'] === 'Sekme A kaydetti');

    // ------------------------------------------------------------------ autosave
    $before = $posts->findById($lockPid);
    $as = $http(HttpMethod::POST, '/yonetim-pub/posts/' . $lockPid . '/autosave', ['title' => 'Taslak başlık', 'content' => 'Yarım kalan metin', 'status' => 'trash'], true);
    $asJson = json_decode($as->body, true);
    $after = $posts->findById($lockPid);
    $assert('autosave_stored_without_touching_post', $as->statusCode === 200 && ($asJson['ok'] ?? false) === true && $after['content'] === $before['content'] && $after['status'] === 'published' && $after['lock_version'] === $before['lock_version']);
    $draft = $posts->findAutosave($lockPid, $adminId);
    $assert('autosave_keeps_only_editor_fields', $draft !== null && ($draft['payload']['content'] ?? '') === 'Yarım kalan metin' && !isset($draft['payload']['status']));
    $db->execute('UPDATE autosaves SET updated_at = ? WHERE post_id = ?', [gmdate('Y-m-d H:i:s', time() + 60), $lockPid]);
    $editPage = $http(HttpMethod::GET, '/yonetim-pub/posts/' . $lockPid . '/edit');
    $assert('edit_page_offers_autosave_restore', $editPage->statusCode === 200 && str_contains($editPage->body, 'data-autosave-restore') && str_contains($editPage->body, 'autosave.js'));
    $http(HttpMethod::POST, '/yonetim-pub/posts/' . $lockPid . '/autosave', ['discard' => '1'], true);
    $assert('autosave_discard', $posts->findAutosave($lockPid, $adminId) === null);
    $http(HttpMethod::POST, '/yonetim-pub/posts/' . $lockPid . '/autosave', ['content' => 'x'], true);
    $cur = $posts->findById($lockPid);
    $http(HttpMethod::POST, '/yonetim-pub/posts/' . $lockPid, ['title' => 'Kilit testi', 'slug' => (string) $cur['slug'], 'lang' => 'tr', 'status' => 'published', 'content_format' => 'markdown', 'content' => 'Son hali', 'expected_version' => (string) $cur['lock_version']]);
    $assert('real_save_clears_autosave', $posts->findAutosave($lockPid, $adminId) === null);

    // ------------------------------------------------------------------ markdown blocks
    /** @var ContentRenderer $renderer */
    $renderer = $app->make(ContentRenderer::class);
    $md = ":::tip Dikkat\nBir **ipucu** <script>alert(1)</script>\n:::\n\n:::faq\n### Soru?\nCevap.\n:::\n\n:::warning\n:::summary\niç içe\n:::\n:::\n\n:::bilinmeyen\nmetin\n:::\nSon paragraf";
    $html = $renderer->markdownToHtml($md);
    $assert('directive_tip_renders_escaped', str_contains($html, '<aside class="callout callout-tip"><strong class="callout-title">Dikkat</strong>') && !str_contains($html, '<script>'));
    $assert('directive_faq_renders_details', str_contains($html, '<details class="faq-item"><summary>Soru?</summary>'));
    $assert('directive_nesting', preg_match('#callout-warning.*summary-box.*iç içe.*</aside>\s*</aside>#s', $html) === 1);
    $assert('unknown_directive_is_plain_text', str_contains($html, ':::bilinmeyen') && str_contains($html, 'Son paragraf'));

    // ------------------------------------------------------------------ search
    $newPost(['title' => 'PHP önbellek rehberi', 'content' => 'Ayrıntılı anlatım', 'slug' => 'php-onbellek']);
    $newPost(['title' => 'Başka konu', 'content' => 'Burada gizli-kelime geçiyor', 'slug' => 'baska-konu']);
    $newPost(['title' => 'Kilitli yazı', 'content' => 'kilitli-icerik-kelimesi', 'slug' => 'kilitli', 'lock_type' => 'email']);
    $newPost(['title' => 'Taslak PHP', 'status' => 'draft', 'slug' => 'taslak-php']);
    $newPost(['title' => 'Yüzde %100 garanti', 'slug' => 'yuzde']);
    $newPost(['title' => 'English PHP post', 'lang' => 'en', 'slug' => 'english-php']);
    $s1 = $posts->searchPublished('önbellek', 'tr');
    $s2 = $posts->searchPublished('gizli-kelime', 'tr');
    $s3 = $posts->searchPublished('kilitli-icerik-kelimesi', 'tr');
    $s4 = $posts->searchPublished('PHP', 'tr');
    $s5 = $posts->searchPublished('%', 'tr');
    $assert('search_title_and_body', $s1['total'] === 1 && $s2['total'] === 1);
    $assert('search_skips_locked_body', $s3['total'] === 0);
    $assert('search_excludes_drafts_and_other_langs', $s4['total'] === 1 && $s4['items'][0]['slug'] === 'php-onbellek', json_encode(array_column($s4['items'], 'slug')) ?: '');
    $assert('search_like_wildcards_are_literal', $s5['total'] === 0 && $posts->searchPublished('%100', 'tr')['total'] === 1);
    $searchPage = $app->handle(new Request(HttpMethod::GET, '/tr/ara', query: ['q' => 'önbellek']));
    $assert('search_page_noindex_and_results', $searchPage->statusCode === 200 && str_contains($searchPage->body, 'PHP önbellek rehberi') && str_contains((string) $searchPage->header('X-Robots-Tag'), 'noindex'));
    $xss = $app->handle(new Request(HttpMethod::GET, '/tr/ara', query: ['q' => '<script>alert(1)</script>']));
    $assert('search_query_escaped', !str_contains($xss->body, '<script>alert(1)</script>'));

    // ------------------------------------------------------------------ author page
    $slug = (string) $db->fetchColumn('SELECT author_slug FROM users WHERE id = ?', [$adminId]);
    $db->execute('UPDATE users SET bio = ?, social_links = ? WHERE id = ?', ['Yazar biyografisi', json_encode(['mastodon' => 'https://example.social/@ayse', 'kotu' => 'javascript:alert(1)']), $adminId]);
    $authorPage = $app->handle(new Request(HttpMethod::GET, '/tr/author/' . $slug));
    $assert(
        'author_page_by_slug_without_username',
        $slug === 'ayse-yilmaz' && $authorPage->statusCode === 200 && str_contains($authorPage->body, 'Ayşe Yılmaz') && str_contains($authorPage->body, 'Yazar biyografisi')
            && !str_contains($authorPage->body, 'gizli_giris_adi') && !str_contains($authorPage->body, 'admin@example.com') && !str_contains($authorPage->body, 'javascript:alert'),
        'slug=' . $slug . ' status=' . $authorPage->statusCode,
    );
    $assert('unknown_author_404', $app->handle(new Request(HttpMethod::GET, '/tr/author/yok-boyle'))->statusCode === 404);
    $single = $app->handle(new Request(HttpMethod::GET, '/tr/php-onbellek'));
    $assert('single_links_to_author', $single->statusCode === 200 && str_contains($single->body, 'href="/tr/author/ayse-yilmaz" rel="author"'));

    // ------------------------------------------------------------------ menu
    /** @var SiteMenu $menu */
    $menu = $app->make(SiteMenu::class);
    $bad = $http(HttpMethod::POST, '/yonetim-pub/menus', ['items' => [['label' => 'Kötü', 'url' => 'javascript:alert(1)', 'lang' => '']]], true);
    $assert('menu_rejects_unsafe_url', $bad->statusCode === 422 && $menu->items() === []);
    $home = $app->handle(new Request(HttpMethod::GET, '/tr'));
    $saved = $http(HttpMethod::POST, '/yonetim-pub/menus', ['items' => [
        ['label' => 'Hakkımda', 'url' => '/tr/hakkimda', 'lang' => 'tr'],
        ['label' => 'About', 'url' => '/en/about', 'lang' => 'en'],
        ['label' => 'GitHub', 'url' => 'https://github.com/ornek', 'lang' => ''],
        ['label' => '', 'url' => '', 'lang' => ''],
    ]], true);
    $homeAfter = $app->handle(new Request(HttpMethod::GET, '/tr'));
    $assert('menu_saved_and_rendered_per_language', $saved->statusCode === 200 && count($menu->items()) === 3 && str_contains($homeAfter->body, '>Hakkımda</a>') && str_contains($homeAfter->body, 'https://github.com/ornek') && !str_contains($homeAfter->body, '>About</a>'));
    $menuPage = $http(HttpMethod::GET, '/yonetim-pub/menus');
    $assert('menu_admin_page', $menuPage->statusCode === 200 && str_contains($menuPage->body, 'Hakkımda'));

    // ------------------------------------------------------------------ archive pagination
    /** @var TaxonomyRepository $tax */
    $tax = $app->make(TaxonomyRepository::class);
    $catId = $tax->create(['type' => 'category', 'lang' => 'tr', 'name' => 'Uzun Kategori', 'slug' => 'uzun-kategori']);
    for ($i = 0; $i < 13; $i++) {
        $newPost(['taxonomy_ids' => [$catId], 'slug' => 'kategori-yazi-' . $i]);
    }
    $arch = $app->handle(new Request(HttpMethod::GET, '/tr/category/uzun-kategori'));
    $arch2 = $app->handle(new Request(HttpMethod::GET, '/tr/category/uzun-kategori', query: ['page' => '2']));
    $assert('archive_has_pagination_links', str_contains($arch->body, 'href="/tr/category/uzun-kategori?page=2"') && str_contains($arch2->body, 'aria-current="page" class="current">2<'));

    // ------------------------------------------------------------------ scheduled publishing
    $due = $newPost(['status' => 'scheduled', 'slug' => 'zamani-gelen', 'published_at' => gmdate('Y-m-d H:i:s', time() - 120)]);
    $future = $newPost(['status' => 'scheduled', 'slug' => 'gelecek', 'published_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
    $assert('scheduled_not_public_before_cron', $app->handle(new Request(HttpMethod::GET, '/tr/zamani-gelen'))->statusCode === 404);
    /** @var Cron $cron */
    $cron = $app->make(Cron::class);
    $cron->runDue(trigger: 'cli', force: true, onlyJob: 'publish_scheduled_posts');
    $assert(
        'cron_publishes_due_posts_only',
        $posts->findById($due)['status'] === 'published' && $posts->findById($future)['status'] === 'scheduled'
            && $app->handle(new Request(HttpMethod::GET, '/tr/zamani-gelen'))->statusCode === 200
            && $app->handle(new Request(HttpMethod::GET, '/tr/gelecek'))->statusCode === 404,
    );

    // SearchEngine listens to post.after_delete + post.status_changed; CommentEngine dispatches sanitized comment.created.
    $search = $app->make(Core\Content\SearchEngine::class);
    $search->syncPost($posts->findById($due));
    Core\Event::dispatch('post.after_delete', ['id' => $due]);
    $ftsRemaining = $search->isFtsAvailable() ? (int) $db->fetchColumn('SELECT COUNT(*) FROM posts_fts WHERE post_id = ?', [$due]) : 0;
    $assert('search_engine_removes_on_post_after_delete', $ftsRemaining === 0);

    $commentCreatedPayload = null;
    Core\Event::listen('comment.created', static function (array $payload) use (&$commentCreatedPayload): void {
        $commentCreatedPayload = $payload;
    });
    $comments = $app->make(Core\Content\CommentEngine::class);
    $t0 = time() - 10;
    $timer = $comments->createTimerToken($t0);
    $cRes = $comments->submit(
        $due,
        [
            'author_name' => 'Okur',
            'author_email' => 'okur@example.test',
            'content' => 'Güzel yazı, teşekkürler!',
            '_ts' => $timer['ts'],
            '_ts_sig' => $timer['sig'],
        ],
        '198.51.100.7',
        now: $t0 + 5,
    );
    $assert(
        'comment_submit_dispatches_sanitized_webhook_event',
        !empty($cRes['ok']) && is_array($commentCreatedPayload)
            && ($commentCreatedPayload['author_name'] ?? '') === 'Okur'
            && !array_key_exists('author_email', $commentCreatedPayload)
            && !array_key_exists('ip_hash', $commentCreatedPayload),
    );
} finally {
    Core\Event::clear();
    $rmDir($tmpRoot);
}

$failed = count(array_filter($checks, static fn(array $c): bool => !$c['ok']));
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'content/publishing',
    'passed' => count($checks) - $failed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
