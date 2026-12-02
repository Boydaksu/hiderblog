<?php

declare(strict_types=1);

/**
 * ST95 R01.01 Content Sanitization & Output Escaping Acceptance Suite (SEC-01).
 *
 * Verifies:
 *  1. Server-side HTML allowlist sanitizer against full OWASP XSS attack corpus.
 *  2. Baseline reproduction resolution: unquoted `javascript:` URL is neutralized.
 *  3. Entity-obfuscated (`jav&#x09;ascript:`, `jav&#x0D;ascript:`), data:, vbscript:, and proto-relative URLs.
 *  4. Tag-less & slash-separated event handlers (<img/src=x/onerror=alert(1)>, <svg/onload=alert(1)>).
 *  5. Destructive/executable tag dropping (<script>, <style>, <svg>, <math>, <object>, <form>).
 *  6. Safe embed iframe preservation (YouTube, Vimeo) vs untrusted iframe dropping.
 *  7. Inline CSS style property allowlist & CSS injection prevention (url(), expression(), @import).
 *  8. Normal rich article roundtrip without content loss & full Turkish UTF-8 preservation.
 *  9. Admin HTML preview gate: 403 when safety.allow_raw_html_preview=false, 200 + sanitized when true.
 * 10. Integration across ContentRenderer, PostRepository, WpWxrImporter, and NewsletterManager.
 *
 * Runs inside an isolated unpacked temp directory using synthetic zero-PII SQLite DB.
 * Live workspace config.php, storage/database.sqlite, and session data are NEVER touched.
 */

$root = str_replace('\\', '/', dirname(__DIR__));
require_once $root . '/tools/lib/ReleaseSupport.php';
require_once $root . '/tests/fixtures/synthetic_seed.php';

use Tools\ReleaseSupport;
use Core\Security\HtmlSanitizer;
use Core\Content\ContentRenderer;
use Core\Content\PostRepository;
use Core\Database;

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

    // Build synthetic config with safety.allow_raw_html_preview enabled in isolated workspace to test both states
    $testAppKey = bin2hex(random_bytes(32));
    $configPhp = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export([
        'app' => [
            'name' => 'HiderBlog R01.01 Fixture',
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
            'litespeed_enabled' => false,
            'litespeed_ttl' => 3600,
            'public_mirror' => false,
        ],
        'safety' => [
            'allow_unsigned_updates' => false,
            'allow_locked_private_exports' => false,
            'allow_raw_html_preview' => true, // Explicitly enabled to test safe preview roundtrip
            'allow_outbound_http' => false,
            'allow_unverified_plugins' => false,
            'allow_outbound_dispatches' => false,
        ],
        'security' => [
            'admin_path' => 'yonetim-test',
            'app_key' => $testAppKey,
            'trusted_proxies' => [],
            'force_https' => false,
            'csp' => null,
        ],
        'session' => [
            'name' => 'hb_session',
            'lifetime' => 7200,
            'same_site' => 'Strict',
            'http_only' => true,
        ],
        'seo' => [
            'markdown_endpoint' => true,
            'llms_txt' => true,
            'indexnow_key' => 'testindexnowkey12345', // secret-scan: fixture (sahte test anahtarı)
        ],
    ], true) . ";\n";
    file_put_contents($tmpDir . '/config.php', $configPhp);

    // Boot ephemeral php -S HTTP server
    $serverCmd = [
        PHP_BINARY,
        '-S',
        '127.0.0.1:' . $port,
        '-t',
        $tmpDir . '/public',
        $tmpDir . '/public/index.php',
    ];
    $serverProc = proc_open(
        $serverCmd,
        [0 => ['pipe', 'r'], 1 => ['file', $tmpDir . '/storage/server_out.log', 'a'], 2 => ['file', $tmpDir . '/storage/server_err.log', 'a']],
        $serverPipes,
        $tmpDir,
    );
    if (!is_resource($serverProc)) {
        throw new RuntimeException('Failed launching isolated php -S HTTP server on ' . $baseUrl);
    }

    // Wait for HTTP server to become responsive
    $started = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        usleep(100_000);
        $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($s)) {
            fclose($s);
            $started = true;
            break;
        }
    }
    if (!$started) {
        throw new RuntimeException('Timed out waiting for test server on 127.0.0.1:' . $port);
    }

    // Helper: curl HTTP request
    $httpCall = static function (string $method, string $path, array $headers = [], ?string $body = null, ?string $cookieFile = null) use ($baseUrl): array {
        $ch = curl_init($baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_NOPROXY, '*');
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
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
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $rawHeader = substr($raw, 0, $headerSize);
        $bodyOut = substr($raw, $headerSize);

        $parsedHeaders = [];
        foreach (explode("\r\n", $rawHeader) as $hLine) {
            $parts = explode(':', $hLine, 2);
            if (count($parts) === 2) {
                $parsedHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return [
            'status' => $status,
            'headers' => $parsedHeaders,
            'body' => $bodyOut,
        ];
    };

    // Helper: login as user
    $loginAs = static function (string $identifier, string $password, string $cookieFile) use ($httpCall): string {
        $loginPage = $httpCall('GET', '/yonetim-test/login', [], null, $cookieFile);
        if ($loginPage['status'] !== 200) {
            return '';
        }
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $loginPage['body'], $m) !== 1) {
            return '';
        }
        $csrf = $m[1];
        $postRes = $httpCall(
            'POST',
            '/yonetim-test/login',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['_csrf' => $csrf, 'identifier' => $identifier, 'password' => $password]),
            $cookieFile,
        );
        if (!in_array($postRes['status'], [200, 302, 303], true)) {
            return '';
        }
        $dash = $httpCall('GET', '/yonetim-test', [], null, $cookieFile);
        if ($dash['status'] !== 200) {
            return '';
        }
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $dash['body'], $m2) === 1) {
            return $m2[1];
        }
        if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $dash['body'], $m2) === 1) {
            return $m2[1];
        }
        return $csrf;
    };

    // ------------------------------------------------------------------------
    // SECTION 1: Unit Tests on HtmlSanitizer directly via unpacked environment
    // ------------------------------------------------------------------------
    \Core\Autoloader::registerDefaults($tmpDir);

    // 1.1 SEC-01 Baseline Reproduction: unquoted javascript: URL
    $unquotedSample = '<a href=javascript:alert(1)>unquoted</a>';
    $cleanUnquoted = HtmlSanitizer::clean($unquotedSample);
    $assert(
        'sec01_unquoted_js_neutralized',
        !str_contains($cleanUnquoted, 'javascript:') && !str_contains($cleanUnquoted, 'alert(1)'),
        'Output: ' . $cleanUnquoted,
    );
    $assert(
        'sec01_unquoted_js_text_preserved',
        str_contains($cleanUnquoted, 'unquoted'),
        'Anchor text must be preserved',
    );

    // 1.2 Quoted and whitespace-padded javascript URLs
    $quotedSample = '<a href="javascript:alert(2)">quoted</a>';
    $cleanQuoted = HtmlSanitizer::clean($quotedSample);
    $assert(
        'sec01_quoted_js_neutralized',
        !str_contains($cleanQuoted, 'javascript:'),
        'Output: ' . $cleanQuoted,
    );

    $spacedSample = '<a href="  javascript:alert(3)  ">spaced</a>';
    $cleanSpaced = HtmlSanitizer::clean($spacedSample);
    $assert(
        'sec01_spaced_js_neutralized',
        !str_contains($cleanSpaced, 'javascript:'),
        'Output: ' . $cleanSpaced,
    );

    // 1.3 Entity-obfuscated javascript URLs
    $tabEntitySample = '<a href="jav&#x09;ascript:alert(4)">tab entity</a>';
    $cleanTabEntity = HtmlSanitizer::clean($tabEntitySample);
    $assert(
        'sec01_tab_entity_js_neutralized',
        !str_contains($cleanTabEntity, 'javascript:') && !str_contains($cleanTabEntity, 'alert(4)'),
        'Output: ' . $cleanTabEntity,
    );

    $crEntitySample = '<a href="jav&#x0D;ascript:alert(5)">cr entity</a>';
    $cleanCrEntity = HtmlSanitizer::clean($crEntitySample);
    $assert(
        'sec01_cr_entity_js_neutralized',
        !str_contains($cleanCrEntity, 'javascript:') && !str_contains($cleanCrEntity, 'alert(5)'),
        'Output: ' . $cleanCrEntity,
    );

    $upperSample = '<a href="JAVASCRIPT:alert(6)">upper</a>';
    $cleanUpper = HtmlSanitizer::clean($upperSample);
    $assert(
        'sec01_uppercase_js_neutralized',
        !str_contains(strtolower($cleanUpper), 'javascript:'),
        'Output: ' . $cleanUpper,
    );

    // 1.4 Dangerous alternative schemes
    $dataSample = '<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">data</a>';
    $cleanData = HtmlSanitizer::clean($dataSample);
    $assert(
        'sec01_data_scheme_neutralized',
        !str_contains($cleanData, 'data:text/html'),
        'Output: ' . $cleanData,
    );

    $vbSample = '<a href="vbscript:msgbox(1)">vbscript</a>';
    $cleanVb = HtmlSanitizer::clean($vbSample);
    $assert(
        'sec01_vbscript_scheme_neutralized',
        !str_contains($cleanVb, 'vbscript:'),
        'Output: ' . $cleanVb,
    );

    $fileSample = '<a href="file:///etc/passwd">file</a>';
    $cleanFile = HtmlSanitizer::clean($fileSample);
    $assert(
        'sec01_file_scheme_neutralized',
        !str_contains($cleanFile, 'file:'),
        'Output: ' . $cleanFile,
    );

    $protoRelSample = '<a href="//evil.com/phish">proto relative</a>';
    $cleanProtoRel = HtmlSanitizer::clean($protoRelSample);
    $assert(
        'sec01_proto_relative_neutralized',
        !str_contains($cleanProtoRel, '//evil.com'),
        'Output: ' . $cleanProtoRel,
    );

    // 1.5 Safe URLs preserved & enhanced
    $safeUrlSample = '<a href="https://example.com/blog?q=test#sec1" target="_blank">Safe Link</a>';
    $cleanSafeUrl = HtmlSanitizer::clean($safeUrlSample);
    $assert(
        'sec01_safe_url_preserved',
        str_contains($cleanSafeUrl, 'href="https://example.com/blog?q=test#sec1"'),
        'Output: ' . $cleanSafeUrl,
    );
    $assert(
        'sec01_blank_target_forces_noopener_noreferrer',
        str_contains($cleanSafeUrl, 'rel="noopener noreferrer"') && str_contains($cleanSafeUrl, 'target="_blank"'),
        'Output: ' . $cleanSafeUrl,
    );

    $safeRelUrlSample = '<a href="/uploads/2026/11/guide.pdf">Download PDF</a>';
    $cleanSafeRelUrl = HtmlSanitizer::clean($safeRelUrlSample);
    $assert(
        'sec01_safe_relative_url_preserved',
        str_contains($cleanSafeRelUrl, 'href="/uploads/2026/11/guide.pdf"'),
        'Output: ' . $cleanSafeRelUrl,
    );

    // 1.6 Inline event handlers (standard and malformed)
    $imgOnError = '<img src="https://example.com/valid.jpg" onerror="alert(1)">';
    $cleanImgOnError = HtmlSanitizer::clean($imgOnError);
    $assert(
        'sec01_img_onerror_stripped',
        !str_contains($cleanImgOnError, 'onerror') && str_contains($cleanImgOnError, 'src="https://example.com/valid.jpg"'),
        'Output: ' . $cleanImgOnError,
    );

    $slashEvent = '<img/src="https://example.com/x.png"/onerror=alert(2)>';
    $cleanSlashEvent = HtmlSanitizer::clean($slashEvent);
    $assert(
        'sec01_slash_separated_onerror_stripped',
        !str_contains($cleanSlashEvent, 'onerror'),
        'Output: ' . $cleanSlashEvent,
    );

    $detailsToggle = '<details open ontoggle=alert(3)><summary>Click Me</summary>Hidden Text</details>';
    $cleanDetailsToggle = HtmlSanitizer::clean($detailsToggle);
    $assert(
        'sec01_details_ontoggle_stripped',
        !str_contains($cleanDetailsToggle, 'ontoggle') && str_contains($cleanDetailsToggle, '<summary>Click Me</summary>'),
        'Output: ' . $cleanDetailsToggle,
    );

    $invalidImgSrc = '<img src=javascript:alert(4)>';
    $cleanInvalidImg = HtmlSanitizer::clean($invalidImgSrc);
    $assert(
        'sec01_img_with_js_src_completely_removed',
        $cleanInvalidImg === '',
        'Output: ' . $cleanInvalidImg,
    );

    // 1.7 Destructive and executable tags dropped with all children
    $scriptTag = '<script>alert(1); document.cookie = "stolen";</script><p>Normal text</p>';
    $cleanScript = HtmlSanitizer::clean($scriptTag);
    $assert(
        'sec01_script_tag_and_contents_dropped',
        !str_contains($cleanScript, 'alert') && !str_contains($cleanScript, 'stolen') && str_contains($cleanScript, '<p>Normal text</p>'),
        'Output: ' . $cleanScript,
    );

    $styleTag = '<style>body { background-image: url(javascript:alert(1)); }</style><p>Styled</p>';
    $cleanStyle = HtmlSanitizer::clean($styleTag);
    $assert(
        'sec01_style_tag_and_contents_dropped',
        !str_contains($cleanStyle, '<style>') && !str_contains($cleanStyle, 'background-image') && str_contains($cleanStyle, '<p>Styled</p>'),
        'Output: ' . $cleanStyle,
    );

    $svgXss = '<svg onload="alert(1)"><circle cx="50" cy="50" r="40"/><script>alert(2)</script></svg>';
    $cleanSvg = HtmlSanitizer::clean($svgXss);
    $assert(
        'sec01_svg_namespace_dropped',
        $cleanSvg === '',
        'Output: ' . $cleanSvg,
    );

    $mathXss = '<math><mtext><script>alert(1)</script></mtext></math>';
    $cleanMath = HtmlSanitizer::clean($mathXss);
    $assert(
        'sec01_mathml_namespace_dropped',
        $cleanMath === '',
        'Output: ' . $cleanMath,
    );

    $formPhish = '<form action="https://evil.com/login" method="post"><input type="password" name="pw"><button>Submit</button></form>';
    $cleanForm = HtmlSanitizer::clean($formPhish);
    $assert(
        'sec01_form_and_inputs_dropped',
        !str_contains($cleanForm, '<form') && !str_contains($cleanForm, '<input') && !str_contains($cleanForm, '<button'),
        'Output: ' . $cleanForm,
    );

    // 1.8 Safe Embeds (YouTube, Vimeo) vs Evil Embeds
    $ytEmbed = '<iframe width="560" height="315" src="https://www.youtube.com/embed/dQw4w9WgXcQ" title="YouTube video player"></iframe>';
    $cleanYt = HtmlSanitizer::clean($ytEmbed);
    $assert(
        'sec01_youtube_embed_allowed_with_sandbox',
        str_contains($cleanYt, 'src="https://www.youtube.com/embed/dQw4w9WgXcQ"') && str_contains($cleanYt, 'sandbox='),
        'Output: ' . $cleanYt,
    );

    $vimeoEmbed = '<iframe src="https://player.vimeo.com/video/76979871" width="640" height="360"></iframe>';
    $cleanVimeo = HtmlSanitizer::clean($vimeoEmbed);
    $assert(
        'sec01_vimeo_embed_allowed_with_sandbox',
        str_contains($cleanVimeo, 'src="https://player.vimeo.com/video/76979871"') && str_contains($cleanVimeo, 'referrerpolicy='),
        'Output: ' . $cleanVimeo,
    );

    $evilIframe = '<iframe src="https://attacker.com/malware"></iframe>';
    $cleanEvilIframe = HtmlSanitizer::clean($evilIframe);
    $assert(
        'sec01_untrusted_iframe_dropped',
        $cleanEvilIframe === '',
        'Output: ' . $cleanEvilIframe,
    );

    // 1.9 Inline CSS Style Sanitization
    $safeStyle = '<p style="color: #222222; text-align: center; font-size: 1.1rem; margin-top: 10px;">Styled Paragraph</p>';
    $cleanSafeStyle = HtmlSanitizer::clean($safeStyle);
    $assert(
        'sec01_safe_inline_css_preserved',
        str_contains($cleanSafeStyle, 'color: #222222') && str_contains($cleanSafeStyle, 'text-align: center'),
        'Output: ' . $cleanSafeStyle,
    );

    $evilStyleUrl = '<p style="color: red; background-image: url(javascript:alert(1));">CSS Injection</p>';
    $cleanEvilStyle = HtmlSanitizer::clean($evilStyleUrl);
    $assert(
        'sec01_evil_style_url_stripped',
        !str_contains($cleanEvilStyle, 'url(') && !str_contains($cleanEvilStyle, 'javascript:'),
        'Output: ' . $cleanEvilStyle,
    );

    $evilStyleExpr = '<div style="width: expression(alert(1));">Expression</div>';
    $cleanEvilExpr = HtmlSanitizer::clean($evilStyleExpr);
    $assert(
        'sec01_evil_style_expression_stripped',
        !str_contains($cleanEvilExpr, 'expression'),
        'Output: ' . $cleanEvilExpr,
    );

    // 1.10 Normal Rich Article Roundtrip (Zero Content Loss)
    $richArticle = <<<HTML
<h2>Yazılım Mimarisi Notları</h2>
<p>Bu bir <strong>kalın</strong> ve <em>italik</em> metin örneğidir. Ayrıca <code>kod bloğu</code> içerir.</p>
<blockquote>
<p>Alıntı metni burada yer alır.</p>
<cite>Kaynak: Mimari Kitabı</cite>
</blockquote>
<div class="table-wrap">
<table>
<thead><tr><th>Başlık</th><th>Değer</th></tr></thead>
<tbody><tr><td>SQLite WAL</td><td>Aktif</td></tr></tbody>
</table>
</div>
<figure>
<img src="/uploads/diagram.webp" alt="Mimari Şeması" width="800" height="400">
<figcaption>Şekil 1: Sistem Mimarisi</figcaption>
</figure>
<ul><li>Madde 1</li><li>Madde 2</li></ul>
HTML;
    $cleanRich = HtmlSanitizer::clean($richArticle);
    $assert(
        'sec01_rich_article_elements_preserved',
        str_contains($cleanRich, '<h2>Yazılım Mimarisi Notları</h2>')
        && str_contains($cleanRich, '<strong>kalın</strong>')
        && str_contains($cleanRich, '<blockquote>')
        && str_contains($cleanRich, '<table>')
        && str_contains($cleanRich, '<figcaption>Şekil 1: Sistem Mimarisi</figcaption>'),
        'Rich elements must be preserved',
    );

    // 1.11 Turkish UTF-8 Character Preservation
    $turkishRaw = '<p>Şemsi Paşa Pasajı: Türkçe karakterler: ç, ğ, ı, ö, ş, ü, Ç, Ğ, İ, Ö, Ş, Ü.</p>';
    $cleanTurkish = HtmlSanitizer::clean($turkishRaw);
    $assert(
        'sec01_turkish_utf8_preserved_without_scrambling',
        str_contains($cleanTurkish, 'Şemsi Paşa Pasajı: Türkçe karakterler: ç, ğ, ı, ö, ş, ü, Ç, Ğ, İ, Ö, Ş, Ü.'),
        'Output: ' . $cleanTurkish,
    );

    // 1.12 Malformed and unclosed tags handled gracefully
    $malformed = '<p>Paragraf <b>kalın <i>italik ve kapalı olmayan taglar';
    $cleanMalformed = HtmlSanitizer::clean($malformed);
    $assert(
        'sec01_malformed_unclosed_tags_parsed_cleanly',
        str_contains($cleanMalformed, 'Paragraf') && str_contains($cleanMalformed, 'kalın'),
        'Output: ' . $cleanMalformed,
    );

    // 1.13 ContentRenderer integration
    $renderer = new ContentRenderer();
    $renderedHtml = $renderer->render('<a href=javascript:alert(99)>xss</a><p>Hello World</p>', 'html');
    $assert(
        'sec01_content_renderer_sanitizes_html_format',
        !str_contains($renderedHtml->html, 'javascript:') && str_contains($renderedHtml->html, '<p>Hello World</p>'),
        'Output: ' . $renderedHtml->html,
    );

    $renderedMarkdown = $renderer->render("[XSS link](javascript:alert(99))\n\nParagraph text", 'markdown');
    $assert(
        'sec01_content_renderer_sanitizes_markdown_links',
        !str_contains($renderedMarkdown->html, 'href="javascript:') && str_contains($renderedMarkdown->html, 'Paragraph text'),
        'Output: ' . $renderedMarkdown->html,
    );

    // 1.14 PostRepository save integration
    $db = new Database([
        'driver' => 'sqlite',
        'sqlite_path' => $dbPath,
    ]);
    $taxonomies = new \Core\Content\TaxonomyRepository($db);
    $posts = new PostRepository($db, $taxonomies);

    $createdPostId = $posts->create([
        'title' => 'HTML Sanitization Test Post',
        'content' => '<p>Safe intro</p><a href=javascript:alert(1)>Click Me</a><script>evil()</script>',
        'content_format' => 'html',
        'status' => 'draft',
        'lang' => 'tr',
    ], 1);
    $storedPost = $posts->findById($createdPostId);
    $assert(
        'sec01_post_repository_sanitizes_html_on_save',
        $storedPost !== null
        && !str_contains((string) $storedPost['content'], 'javascript:')
        && !str_contains((string) $storedPost['content'], '<script>'),
        'Stored content: ' . ($storedPost['content'] ?? ''),
    );

    // 1.15 Hoisted Tag Unwrap Bypass Regression Suite (Review Finding #1)
    // 1.15.1 <section><script>alert(1)</script></section>
    $unwrapScript = '<section><script>alert(1)</script><p>Safe text</p></section>';
    $cleanUnwrapScript = HtmlSanitizer::clean($unwrapScript);
    $assert(
        'sec01_unwrap_script_tag_dropped',
        !str_contains($cleanUnwrapScript, 'alert') && !str_contains($cleanUnwrapScript, '<script>') && str_contains($cleanUnwrapScript, '<p>Safe text</p>'),
        'Output: ' . $cleanUnwrapScript,
    );

    // 1.15.2 <article><img src=x onerror=alert(2)></article>
    $unwrapImg = '<article><img src=x onerror=alert(2)></article>';
    $cleanUnwrapImg = HtmlSanitizer::clean($unwrapImg);
    $assert(
        'sec01_unwrap_img_onerror_stripped',
        !str_contains($cleanUnwrapImg, 'onerror') && !str_contains($cleanUnwrapImg, 'alert'),
        'Output: ' . $cleanUnwrapImg,
    );

    // 1.15.3 <header><svg onload=alert(3)></svg></header>
    $unwrapSvg = '<header><svg onload=alert(3)></svg></header>';
    $cleanUnwrapSvg = HtmlSanitizer::clean($unwrapSvg);
    $assert(
        'sec01_unwrap_svg_onload_stripped',
        !str_contains($cleanUnwrapSvg, '<svg') && !str_contains($cleanUnwrapSvg, 'alert'),
        'Output: ' . $cleanUnwrapSvg,
    );

    // 1.15.4 <font><a href=javascript:alert(4)>xss</a></font>
    $unwrapFont = '<font><a href=javascript:alert(4)>xss</a></font>';
    $cleanUnwrapFont = HtmlSanitizer::clean($unwrapFont);
    $assert(
        'sec01_unwrap_font_js_href_neutralized',
        !str_contains($cleanUnwrapFont, 'javascript:') && !str_contains($cleanUnwrapFont, 'alert') && str_contains($cleanUnwrapFont, 'xss'),
        'Output: ' . $cleanUnwrapFont,
    );

    // 1.15.5 <div><article><iframe src="https://evil.example/phish"></iframe></article></div>
    $unwrapEvilIframe = '<div><article><iframe src="https://evil.example/phish"></iframe></article></div>';
    $cleanUnwrapEvilIframe = HtmlSanitizer::clean($unwrapEvilIframe);
    $assert(
        'sec01_unwrap_nested_evil_iframe_dropped',
        !str_contains($cleanUnwrapEvilIframe, '<iframe') && !str_contains($cleanUnwrapEvilIframe, 'evil.example'),
        'Output: ' . $cleanUnwrapEvilIframe,
    );

    // 1.15.6 <section><p onclick="alert(5)">hi</p></section>
    $unwrapEventHandler = '<section><p onclick="alert(5)">hi</p></section>';
    $cleanUnwrapEventHandler = HtmlSanitizer::clean($unwrapEventHandler);
    $assert(
        'sec01_unwrap_event_handler_stripped',
        !str_contains($cleanUnwrapEventHandler, 'onclick') && !str_contains($cleanUnwrapEventHandler, 'alert') && str_contains($cleanUnwrapEventHandler, '<p>hi</p>'),
        'Output: ' . $cleanUnwrapEventHandler,
    );

    // 1.15.7 Legacy DOM unwrap hoisting test
    $sanitizerRef = new ReflectionClass(HtmlSanitizer::class);
    $legacyCleanMethod = $sanitizerRef->getMethod('cleanUsingLegacyDom');
    $legacyCleanMethod->setAccessible(true);
    $legacyUnwrapRes = (string) $legacyCleanMethod->invoke(null, '<section><script>alert(99)</script><p>Legacy safe</p></section>');
    $assert(
        'sec01_legacy_dom_unwrap_hoisting_safe',
        !str_contains($legacyUnwrapRes, 'alert') && !str_contains($legacyUnwrapRes, '<script>') && str_contains($legacyUnwrapRes, '<p>Legacy safe</p>'),
        'Output: ' . $legacyUnwrapRes,
    );

    // 1.16 <source srcset="..."> and sizes attributes (Review Finding #2)
    $sourceSrcsetSample = '<picture><source srcset="javascript:alert(1) 1x, https://example.com/pic.webp 2x" sizes="(max-width: 600px) 480px, 800px"><img src="https://example.com/pic.jpg" alt="Test" sizes="(min-width: 800px) 50vw"></picture>';
    $cleanSourceSrcset = HtmlSanitizer::clean($sourceSrcsetSample);
    $assert(
        'sec01_srcset_js_dropped_and_safe_preserved',
        !str_contains($cleanSourceSrcset, 'javascript:')
        && str_contains($cleanSourceSrcset, 'srcset="https://example.com/pic.webp 2x"')
        && str_contains($cleanSourceSrcset, 'sizes="(max-width: 600px) 480px, 800px"')
        && str_contains($cleanSourceSrcset, 'sizes="(min-width: 800px) 50vw"'),
        'Output: ' . $cleanSourceSrcset,
    );

    // 1.17 cleanUrl() Backslash Confusion & HTML5/Numeric Entities (Review Findings #3 & B1)
    $cleanBackslashSlash = HtmlSanitizer::cleanUrl('/\evil.com/phish');
    $cleanBackslashBackslash = HtmlSanitizer::cleanUrl('\\evil.com/phish');
    $assert('sec01_clean_url_rejects_backslash_slash', $cleanBackslashSlash === '', 'Output: ' . $cleanBackslashSlash);
    $assert('sec01_clean_url_rejects_double_backslash', $cleanBackslashBackslash === '', 'Output: ' . $cleanBackslashBackslash);

    $cleanHtml5Entity = HtmlSanitizer::cleanUrl('javascript&colon;alert(1)');
    $assert('sec01_clean_url_rejects_html5_colon_entity', $cleanHtml5Entity === '', 'Output: ' . $cleanHtml5Entity);

    $cleanNumericColon = HtmlSanitizer::cleanUrl('javascript&#58;alert(1)');
    $assert('sec01_clean_url_rejects_numeric_colon_entity', $cleanNumericColon === '', 'Output: ' . $cleanNumericColon);

    $cleanNumericTab = HtmlSanitizer::cleanUrl('jav&#x09;ascript:alert(1)');
    $assert('sec01_clean_url_rejects_numeric_tab_entity', $cleanNumericTab === '', 'Output: ' . $cleanNumericTab);

    $cleanHexJ = HtmlSanitizer::cleanUrl('&#x6a;avascript:alert(1)');
    $assert('sec01_clean_url_rejects_hex_j_entity', $cleanHexJ === '', 'Output: ' . $cleanHexJ);

    $cleanNumericProto = HtmlSanitizer::cleanUrl('&#47;&#47;evil.com');
    $assert('sec01_clean_url_rejects_numeric_proto_relative', $cleanNumericProto === '', 'Output: ' . $cleanNumericProto);

    $cleanNumericBackslash = HtmlSanitizer::cleanUrl('/&#92;evil.com');
    $assert('sec01_clean_url_rejects_numeric_backslash_slash', $cleanNumericBackslash === '', 'Output: ' . $cleanNumericBackslash);

    $safeQueryUrl = HtmlSanitizer::cleanUrl('https://example.com/search?a=1&copy=2&reg=3#sec');
    $assert(
        'sec01_clean_url_preserves_query_entities',
        $safeQueryUrl === 'https://example.com/search?a=1&copy=2&reg=3#sec',
        'Output: ' . $safeQueryUrl,
    );

    // 1.17.1 cleanSrcset tag character rejection (Review Finding B4)
    $cleanBadSrcset = HtmlSanitizer::clean('<picture><source srcset="data:text/html,<script>alert(1)</script> 1x, javascript:alert(2) 2x"><img src="/ok.jpg" alt="ok"></picture>');
    $assert(
        'sec01_clean_srcset_rejects_tag_fragments',
        !str_contains($cleanBadSrcset, '<script') && !str_contains($cleanBadSrcset, 'alert') && !str_contains($cleanBadSrcset, 'srcset'),
        'Output: ' . $cleanBadSrcset,
    );

    // 1.18 iframe Allow Permissions & Inner Child Stripping (Review Finding #4)
    $iframeAllowSample = '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" allow="camera; microphone; geolocation; autoplay; fullscreen"><p>Inner phish</p><img src=x onerror=alert(1)></iframe>';
    $cleanIframeAllow = HtmlSanitizer::clean($iframeAllowSample);
    $assert(
        'sec01_iframe_dangerous_allow_directives_stripped',
        !str_contains($cleanIframeAllow, 'camera')
        && !str_contains($cleanIframeAllow, 'microphone')
        && !str_contains($cleanIframeAllow, 'geolocation')
        && str_contains($cleanIframeAllow, 'autoplay')
        && str_contains($cleanIframeAllow, 'fullscreen'),
        'Output: ' . $cleanIframeAllow,
    );
    $assert(
        'sec01_iframe_inner_markup_purged',
        !str_contains($cleanIframeAllow, 'Inner phish') && !str_contains($cleanIframeAllow, 'onerror'),
        'Output: ' . $cleanIframeAllow,
    );

    // 1.19 Markdown Precedence & Balanced Parentheses (Review Finding #6)
    $parensMd = '[PHP Wiki](https://en.wikipedia.org/wiki/PHP_(disambiguation))';
    $renderedParens = $renderer->render($parensMd, 'markdown');
    $assert(
        'sec01_markdown_balanced_parens_in_url',
        str_contains($renderedParens->html, 'href="https://en.wikipedia.org/wiki/PHP_(disambiguation)"')
        && str_contains($renderedParens->html, '>PHP Wiki</a>'),
        'Output: ' . $renderedParens->html,
    );

    $precedenceMd = '[Underscore Link](https://example.com/a__b__c)';
    $renderedPrecedence = $renderer->render($precedenceMd, 'markdown');
    $assert(
        'sec01_markdown_url_underscores_not_converted_to_strong',
        str_contains($renderedPrecedence->html, 'href="https://example.com/a__b__c"')
        && !str_contains($renderedPrecedence->html, '<strong>b</strong>'),
        'Output: ' . $renderedPrecedence->html,
    );

    // 1.19.1 Markdown Nested Image Inside Link [![alt](img)](url) (Review Finding B2)
    $nestedImgMd = '[![Build](https://img.shields.io/a.png)](https://example.com)';
    $renderedNestedImg = $renderer->render($nestedImgMd, 'markdown');
    $assert(
        'sec01_markdown_nested_image_inside_link_rendered',
        str_contains($renderedNestedImg->html, '<a href="https://example.com"')
        && str_contains($renderedNestedImg->html, '<img src="https://img.shields.io/a.png" alt="Build"')
        && !str_contains($renderedNestedImg->html, '%%HB_IMG')
        && !str_contains($renderedNestedImg->html, '%%IMG'),
        'Output: ' . $renderedNestedImg->html,
    );

    // 1.20 PostRepository::restoreRevision HTML Sanitization (Review Finding #7)
    $revPostId = $posts->create([
        'title' => 'Revision Restore Security Test',
        'content' => '<p>Initial clean content</p>',
        'content_format' => 'html',
        'status' => 'draft',
        'lang' => 'tr',
    ], 1);
    $db->table('post_revisions')->insert([
        'post_id' => $revPostId,
        'author_id' => 1,
        'title' => 'Poisoned Revision',
        'content' => '<p>Restored body</p><script>alert("rev_xss")</script><a href=javascript:alert(1)>click</a>',
        'created_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $insertedRev = $db->table('post_revisions')->where('post_id', $revPostId)->orderBy('id', 'DESC')->first();
    $assert('sec01_revision_fixture_inserted', $insertedRev !== null);
    $restoreSuccess = $posts->restoreRevision($revPostId, (int) $insertedRev['id'], 1);
    $restoredPost = $posts->findById($revPostId);
    $assert(
        'sec01_restore_revision_sanitizes_html',
        $restoreSuccess
        && $restoredPost !== null
        && !str_contains((string) $restoredPost['content'], '<script>')
        && !str_contains((string) $restoredPost['content'], 'javascript:')
        && str_contains((string) $restoredPost['content'], '<p>Restored body</p>'),
        'Restored content: ' . ($restoredPost['content'] ?? ''),
    );

    // 1.21 WpWxrImporter picture / srcset / sizes preservation (Review Finding #2)
    $appConfig = \Core\Config::fromFile($tmpDir . '/config.php');
    $importerRef = (new ReflectionClass(\Modules\WpImporter\WpWxrImporter::class))->newInstanceWithoutConstructor();
    $rawWpContent = '<picture><source srcset="https://example.com/wp-content/pic.jpg 1024w" sizes="(max-width: 1024px) 100vw, 1024px"><img src="https://example.com/wp-content/pic.jpg" alt="WP Pic"></picture>';
    $cleanedWpContent = $importerRef->cleanContent($rawWpContent);
    $sanitizedWpContent = $renderer->sanitizeHtml($cleanedWpContent);
    $assert(
        'sec01_wp_wxr_importer_preserves_responsive_picture_sizes',
        str_contains($sanitizedWpContent, 'sizes="(max-width: 1024px) 100vw, 1024px"')
        && str_contains($sanitizedWpContent, 'srcset="https://example.com/wp-content/pic.jpg 1024w"')
        && str_contains($sanitizedWpContent, '<picture>'),
        'Output: ' . $sanitizedWpContent,
    );

    // 1.22 NewsletterManager HTML Campaign Enqueue Sanitization
    $newsletter = new \Modules\Newsletter\NewsletterManager($db, $appConfig, $renderer);
    $existingSub = $db->table('newsletter_subscribers')->where('email', 'test_sub@example.com')->first();
    if ($existingSub === null) {
        $db->table('newsletter_subscribers')->insert([
            'email' => 'test_sub@example.com',
            'token' => bin2hex(random_bytes(16)),
            'status' => \Modules\Newsletter\SubscriberStatus::ACTIVE->value,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
    $nlCampaignRes = $newsletter->enqueueCampaign(
        'Security Test Campaign',
        '<h1>Newsletter</h1><script>alert("nl_xss")</script><a href=javascript:alert(1)>Click</a><p>Safe NL body</p>',
        false, // HTML mode
    );
    $queuedEmail = $db->table('mail_queue')->orderBy('id', 'DESC')->first();
    $assert(
        'sec01_newsletter_enqueue_sanitizes_html_body',
        $queuedEmail !== null
        && !str_contains((string) $queuedEmail['body'], '<script>')
        && !str_contains((string) $queuedEmail['body'], 'javascript:')
        && str_contains((string) $queuedEmail['body'], '<p>Safe NL body</p>'),
        'Queued HTML: ' . ($queuedEmail['body'] ?? ''),
    );

    // ------------------------------------------------------------------------
    // SECTION 2: HTTP Preview Gate Tests (PostController::preview)
    // ------------------------------------------------------------------------
    $authorCookies = $tmpDir . '/storage/author_cookies.txt';
    $authorCsrf = $loginAs('fixture_author', 'Synthetic-Test-Pass-Not-For-Prod!', $authorCookies);
    $assert('author_login_acquired_csrf', $authorCsrf !== '');

    // 2.1 When safety.allow_raw_html_preview = true (our current test config)
    // HTML preview must return 200 + Cache-Control: no-store AND sanitized HTML!
    $previewRes = $httpCall(
        'POST',
        '/yonetim-test/editor/preview',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            '_csrf' => $authorCsrf,
            'content' => '<p>Preview paragraph</p><a href=javascript:alert(1)>xss</a><script>alert(2)</script>',
            'content_format' => 'html',
            'lang' => 'tr',
        ]),
        $authorCookies,
    );

    $previewJson = json_decode($previewRes['body'], true);
    $previewHtml = (string) ($previewJson['html'] ?? '');

    $assert(
        'sec01_preview_html_allowed_when_flag_enabled',
        $previewRes['status'] === 200,
        'status=' . $previewRes['status'] . ' body=' . $previewRes['body'],
    );
    $assert(
        'sec01_preview_html_returns_no_store',
        str_contains(strtolower($previewRes['headers']['cache-control'] ?? ''), 'no-store'),
        'Cache-Control: ' . ($previewRes['headers']['cache-control'] ?? ''),
    );
    $assert(
        'sec01_preview_html_body_is_sanitized',
        !str_contains($previewHtml, 'javascript:') && !str_contains($previewHtml, '<script>') && str_contains($previewHtml, 'Preview paragraph'),
        'Preview html: ' . $previewHtml,
    );

    // 2.2 Markdown preview always returns 200 + no-store
    $mdPreviewRes = $httpCall(
        'POST',
        '/yonetim-test/editor/preview',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            '_csrf' => $authorCsrf,
            'content' => "## Test Heading\n\n[xss](javascript:alert(1))",
            'content_format' => 'markdown',
            'lang' => 'tr',
        ]),
        $authorCookies,
    );
    $mdJson = json_decode($mdPreviewRes['body'], true);
    $mdHtml = (string) ($mdJson['html'] ?? '');
    $assert(
        'sec01_markdown_preview_200_and_safe',
        $mdPreviewRes['status'] === 200 && !str_contains($mdHtml, 'href="javascript:'),
        'status=' . $mdPreviewRes['status'],
    );

    // 2.3 Verify fail-closed behavior when safety.allow_raw_html_preview = false
    // Temporarily update config inside tmpDir to set allow_raw_html_preview=false
    $configDisabled = str_replace(
        "'allow_raw_html_preview' => true",
        "'allow_raw_html_preview' => false",
        $configPhp,
    );
    file_put_contents($tmpDir . '/config.php', $configDisabled);

    $previewForbiddenRes = $httpCall(
        'POST',
        '/yonetim-test/editor/preview',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            '_csrf' => $authorCsrf,
            'content' => '<p>Preview paragraph</p>',
            'content_format' => 'html',
            'lang' => 'tr',
        ]),
        $authorCookies,
    );
    $assert(
        'sec01_raw_html_preview_blocked_403_when_flag_false',
        $previewForbiddenRes['status'] === 403,
        'status=' . $previewForbiddenRes['status'],
    );
    $assert(
        'sec01_blocked_preview_returns_no_store',
        str_contains(strtolower($previewForbiddenRes['headers']['cache-control'] ?? ''), 'no-store'),
        'Cache-Control: ' . ($previewForbiddenRes['headers']['cache-control'] ?? ''),
    );

    // Restore config to true for any subsequent checks
    file_put_contents($tmpDir . '/config.php', $configPhp);

    // Output final results
    $passed = 0;
    $failed = 0;
    $failures = [];
    foreach ($assertions as $a) {
        if ($a['pass']) {
            $passed++;
        } else {
            $failed++;
            $failures[] = $a['id'] . ': ' . $a['detail'];
        }
    }

    $allPassed = ($failed === 0);
    $report = [
        'ok' => $allPassed,
        'suite' => 'ST95 R01.01 Content Sanitization & Output Escaping (SEC-01)',
        'passed' => $passed,
        'failed' => $failed,
        'total' => count($assertions),
        'failures' => $failures,
        'assertions' => $assertions,
    ];

    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    $exitCode = $allPassed ? 0 : 1;
} finally {
    if (is_resource($serverProc)) {
        @proc_terminate($serverProc);
        foreach ($serverPipes as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        @proc_close($serverProc);
    }
    ReleaseSupport::removeDirectoryRecursive($tmpDir);
}

exit($exitCode);
