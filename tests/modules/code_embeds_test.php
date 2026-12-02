<?php

declare(strict_types=1);

/**
 * Teknik Blog & Zengin İçerik Paketi (`code_embeds`, v2.2.0) doğrulama paketi:
 *  1. CodeHighlighter: PHP (PhpToken), JS, JSON, SQL, HTML, CSS, Bash + XSS koruması + boyut sınırı
 *  2. EmbedRenderer: YouTube (nocookie + zaman damgası), Vimeo (dnt=1), CodePen (sandbox) & güvensiz URL reddi
 *  3. HTTP render: .hb-code-block, data-code-copy, YouTube/CodePen iframe, <dialog id="hb-lightbox">, CSP
 *  4. Modül devre dışı (`code_embeds => false`): lightbox yok, embed güvenli bağlantıya düşer
 *  5. Feed yüzeyi (`surface => feed`) & HtmlSanitizer güvenilen/güvensiz iframe ayrımı
 */

use Core\App;
use Core\Config;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Database;
use Core\Database\Migrator;
use Core\Enums\HttpMethod;
use Core\Event;
use Core\Installer;
use Core\Request;
use Core\Security\HtmlSanitizer;
use Modules\CodeEmbeds\CodeHighlighter;
use Modules\CodeEmbeds\EmbedRenderer;

$repoRoot = str_replace('\\', '/', dirname(__DIR__, 2));
require_once $repoRoot . '/core/Autoloader.php';
Core\Autoloader::registerDefaults($repoRoot);

$checks = [];
$assert = static function (string $name, bool $cond, string $detail = '') use (&$checks): void {
    $checks[] = ['name' => $name, 'ok' => $cond, 'detail' => $detail];
};

$rmDir = static function (string $dir) use (&$rmDir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path) && !is_link($path)) {
            $rmDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
};

// ---------------------------------------------------------------------------
// 1. CodeHighlighter unit checks (languages, round-trip, XSS, MAX_BYTES)
// ---------------------------------------------------------------------------
$phpSnippet = "\$greeting = '<script>alert(1)</script>';\nreturn strtoupper(\$greeting);";
$phpHtml = CodeHighlighter::highlight($phpSnippet, 'php');
$phpRoundTrip = html_entity_decode(strip_tags($phpHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');

$jsHtml = CodeHighlighter::highlight("const x = 42;\n// comment\nfetchData(\"hi\");", 'javascript');
$jsonHtml = CodeHighlighter::highlight('{"enabled": true, "count": 5}', 'json');
$sqlHtml = CodeHighlighter::highlight("SELECT id, title FROM posts WHERE status = 'published';", 'sql');
$htmlSnippet = '<div class="card"><script>evil()</script></div>';
$htmlHighlighted = CodeHighlighter::highlight($htmlSnippet, 'html');
$cssHtml = CodeHighlighter::highlight(".btn { color: #ff0000; /* accent */ }", 'css');
$bashHtml = CodeHighlighter::highlight("# deploy\nphp tools/test_runner.php --json && echo \$HOME", 'sh');
$tooLarge = str_repeat('a', CodeHighlighter::MAX_BYTES + 10);
$tooLargeHtml = CodeHighlighter::highlight($tooLarge . '<', 'php');

$assert(
    'code_highlighter_tokens_xss_and_limit',
    str_contains($phpHtml, 'tok-var')
        && str_contains($phpHtml, 'tok-kw')
        && str_contains($phpHtml, 'tok-str')
        && !str_contains($phpHtml, '<script>')
        && $phpRoundTrip === $phpSnippet
        && str_contains($jsHtml, 'tok-kw') && str_contains($jsHtml, 'tok-com') && str_contains($jsHtml, 'tok-fn')
        && str_contains($jsonHtml, 'tok-attr') && str_contains($jsonHtml, 'tok-kw') && str_contains($jsonHtml, 'tok-num')
        && str_contains($sqlHtml, 'tok-kw') && str_contains($sqlHtml, 'tok-str')
        && str_contains($htmlHighlighted, 'tok-tag') && str_contains($htmlHighlighted, 'tok-attr') && !str_contains($htmlHighlighted, '<script>')
        && str_contains($cssHtml, 'tok-attr') && str_contains($cssHtml, 'tok-num') && str_contains($cssHtml, 'tok-com')
        && str_contains($bashHtml, 'tok-com') && str_contains($bashHtml, 'tok-var')
        && !str_contains($tooLargeHtml, '<span class="tok-') && str_ends_with($tooLargeHtml, '&lt;'),
);

// ---------------------------------------------------------------------------
// 2. EmbedRenderer unit checks (YouTube, Vimeo, CodePen, rejection)
// ---------------------------------------------------------------------------
$ytWatch = EmbedRenderer::resolve('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=45s');
$ytShort = EmbedRenderer::resolve('https://youtu.be/dQw4w9WgXcQ?t=12');
$ytShorts = EmbedRenderer::resolve('https://youtube.com/shorts/dQw4w9WgXcQ');
$vimeo = EmbedRenderer::resolve('https://vimeo.com/123456789');
$codepen = EmbedRenderer::resolve('https://codepen.io/hider/pen/abcXYZ');
$jsScheme = EmbedRenderer::resolve('javascript:alert(1)');
$jsRendered = EmbedRenderer::render('javascript:alert(1)');
$evilResolve = EmbedRenderer::resolve('https://evil.example/embed/1');
$evilRendered = EmbedRenderer::render('https://evil.example/embed/1', 'Harici link');

$assert(
    'embed_renderer_normalizes_and_rejects_unsafe',
    ($ytWatch['embed_url'] ?? '') === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?start=45'
        && ($ytShort['embed_url'] ?? '') === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?start=12'
        && ($ytShorts['embed_url'] ?? '') === 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'
        && ($vimeo['embed_url'] ?? '') === 'https://player.vimeo.com/video/123456789?dnt=1'
        && ($codepen['embed_url'] ?? '') === 'https://codepen.io/hider/embed/abcXYZ?default-tab=result'
        && ($codepen['sandbox'] ?? '') === 'allow-scripts allow-same-origin'
        && $jsScheme === null
        && $jsRendered === ''
        && $evilResolve === null
        && !str_contains($evilRendered, '<iframe')
        && str_contains($evilRendered, 'href="https://evil.example/embed/1"'),
);

// ---------------------------------------------------------------------------
// 3-5. Full HTTP integration + disabled module + feed + HtmlSanitizer
// ---------------------------------------------------------------------------
$siteDir = str_replace('\\', '/', sys_get_temp_dir()) . '/hb_code_embeds_' . bin2hex(random_bytes(4));
mkdir($siteDir, 0775, true);

try {
    foreach (['modules', 'plugins', 'storage/cache/pages', 'storage/logs', 'storage/sessions', 'public/uploads'] as $sub) {
        @mkdir($siteDir . '/' . $sub, 0775, true);
    }

    (new Installer($siteDir, $siteDir . '/public'))->install([
        'site_name' => 'CodeEmbedsTest',
        'site_url' => 'http://127.0.0.1',
        'timezone' => 'UTC',
        'locale' => 'tr',
        'db_driver' => 'sqlite',
        'sqlite_path' => 'storage/database.sqlite',
        'admin_path' => 'yonetim-ce',
        'admin_username' => 'ceadmin',
        'admin_email' => 'ce@example.test',
        'admin_display_name' => 'CE Admin',
        'admin_password' => 'StrongPassphrase!2026',
        'admin_password_confirm' => 'StrongPassphrase!2026',
    ], selfDestruct: false);

    $cfg = (array) require $siteDir . '/config.php';
    $cfg['paths']['themes'] = $repoRoot . '/themes';
    $cfg['app']['env'] = 'testing';
    $cfg['app']['debug'] = true;

    $bootApp = static function (array $override = []) use ($siteDir, $cfg): App {
        Event::clear();
        $merged = array_replace_recursive($cfg, $override);
        $app = new App($siteDir, new Config($siteDir, $merged, loadedFromFile: true), registerErrorHandlers: false);
        $app->boot();
        return $app;
    };

    $app = $bootApp();
    /** @var Database $db */
    $db = $app->make(Database::class);
    (new Migrator($db, $repoRoot . '/core/Database/migrations'))->migrate();

    /** @var PostRepository $posts */
    $posts = $app->make(PostRepository::class);
    $markdownBody = <<<'MD'
## Örnek Kod ve Gömü

```php
<?php
$name = 'HiderBlog';
echo strtoupper($name);
```

```javascript
const answer = 42;
console.log(answer);
```

:::embed https://www.youtube.com/watch?v=dQw4w9WgXcQ Tanıtım Videosu
:::

:::embed https://codepen.io/hider/pen/abcXYZ Etkileşimli Örnek
:::

![Mimari diyagram](/uploads/arch.webp)
MD;

    $posts->create([
        'type' => 'post',
        'status' => 'published',
        'lang' => 'tr',
        'title' => 'Teknik Kod ve Gömü Rehberi',
        'slug' => 'teknik-kod-rehberi',
        'excerpt' => 'Özet metni.',
        'content' => $markdownBody,
        'content_format' => 'markdown',
    ], 1);

    $srv = ['HTTP_HOST' => '127.0.0.1'];
    $res = $app->handle(Request::create(HttpMethod::GET, '/tr/teknik-kod-rehberi', server: $srv));
    $csp = (string) ($res->header('Content-Security-Policy') ?? '');

    $assert(
        'http_post_renders_code_embeds_lightbox_and_csp',
        $res->statusCode === 200
            && str_contains($res->body, 'class="hb-code-block" data-code-block')
            && str_contains($res->body, 'data-code-copy')
            && str_contains($res->body, 'tok-kw')
            && str_contains($res->body, 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ')
            && str_contains($res->body, 'https://codepen.io/hider/embed/abcXYZ?default-tab=result')
            && str_contains($res->body, '<dialog id="hb-lightbox" class="hb-lightbox" closedby="any"')
            && str_contains($csp, 'https://codepen.io')
            && str_contains($csp, 'https://www.youtube-nocookie.com'),
        sprintf('status=%d hasCode=%d hasYt=%d hasCp=%d hasLb=%d csp=%s', $res->statusCode, (int) str_contains($res->body, 'hb-code-block'), (int) str_contains($res->body, 'youtube-nocookie.com/embed/'), (int) str_contains($res->body, 'codepen.io/hider/embed/'), (int) str_contains($res->body, 'id="hb-lightbox"'), $csp),
    );

    // 4. Disabled module check
    $disabledApp = $bootApp(['modules' => ['code_embeds' => false]]);
    /** @var Core\Cache $cache */
    $cache = $disabledApp->make(Core\Cache::class);
    $cache->purgeAll();
    $disabledRes = $disabledApp->handle(Request::create(HttpMethod::GET, '/tr/teknik-kod-rehberi', server: $srv));
    $assert(
        'disabled_module_skips_lightbox_iframes_and_code_wrappers',
        $disabledRes->statusCode === 200
            && !str_contains($disabledRes->body, 'id="hb-lightbox"')
            && !str_contains($disabledRes->body, 'class="hb-code-block"')
            && !str_contains($disabledRes->body, '<iframe')
            && str_contains($disabledRes->body, 'class="hb-embed-placeholder"'),
    );

    // 5. Feed surface + HtmlSanitizer
    $enabledApp = $bootApp();
    /** @var ContentRenderer $renderer */
    $renderer = $enabledApp->make(ContentRenderer::class);
    $feedRendered = $renderer->render($markdownBody, 'markdown', ['context' => ['surface' => 'feed', 'lang' => 'tr']]);
    $sanitizedIframes = HtmlSanitizer::clean(
        '<iframe src="https://codepen.io/hider/embed/abcXYZ?default-tab=result"></iframe>'
        . '<iframe src="https://evil.example/embed/99"></iframe>',
    );
    $assert(
        'feed_surface_skips_ui_and_sanitizer_keeps_only_trusted_iframes',
        !str_contains($feedRendered->html, 'data-code-copy')
            && !str_contains($feedRendered->html, '<iframe')
            && str_contains($sanitizedIframes, 'https://codepen.io/hider/embed/abcXYZ')
            && !str_contains($sanitizedIframes, 'evil.example'),
    );
} finally {
    $rmDir($siteDir);
}

$passed = count(array_filter($checks, static fn(array $c): bool => $c['ok']));
$failed = count($checks) - $passed;
echo json_encode([
    'ok' => $failed === 0,
    'suite' => 'modules/code_embeds',
    'passed' => $passed,
    'failed' => $failed,
    'total' => count($checks),
    'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

exit($failed === 0 ? 0 : 1);
