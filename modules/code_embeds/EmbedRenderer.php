<?php

declare(strict_types=1);

namespace Modules\CodeEmbeds;

use Core\Response;
use Core\Security\HtmlSanitizer;

/**
 * Validates and renders trusted third-party embeds (`YouTube`, `Vimeo`, `CodePen`)
 * with privacy-enhanced URL normalization and CSP-aligned iframe attributes.
 */
final class EmbedRenderer
{
    /**
     * Resolves an arbitrary embed/watch URL into a normalized, CSP-trusted embed specification.
     *
     * @return array{provider: string, embed_url: string, sandbox: ?string, default_title: string}|null
     */
    public static function resolve(string $rawUrl): ?array
    {
        $clean = HtmlSanitizer::cleanUrl($rawUrl);
        if (!preg_match('#^https?://#i', $clean)) {
            return null;
        }

        $parts = parse_url($clean);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $host = strtolower((string) $parts['host']);
        $path = (string) ($parts['path'] ?? '/');
        $query = [];
        if (isset($parts['query']) && is_string($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        // 1. YouTube (youtube.com, youtu.be, youtube-nocookie.com)
        if (in_array($host, [
            'youtube.com',
            'www.youtube.com',
            'm.youtube.com',
            'youtube-nocookie.com',
            'www.youtube-nocookie.com',
            'youtu.be',
            'www.youtu.be',
        ], true)) {
            $videoId = '';
            if (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
                if (preg_match('#^/([a-zA-Z0-9_-]{11})(?:/.*)?$#', $path, $m) === 1) {
                    $videoId = $m[1];
                }
            } else {
                $v = isset($query['v']) && is_string($query['v']) ? $query['v'] : '';
                if (preg_match('/^[a-zA-Z0-9_-]{11}$/', $v) === 1) {
                    $videoId = $v;
                } elseif (preg_match('#^/(?:embed|shorts|live)/([a-zA-Z0-9_-]{11})(?:/.*)?$#', $path, $m) === 1) {
                    $videoId = $m[1];
                }
            }

            if ($videoId === '') {
                return null;
            }

            $startSeconds = self::parseTimestampSeconds((string) ($query['start'] ?? ($query['t'] ?? '')));
            $embedUrl = 'https://www.youtube-nocookie.com/embed/' . $videoId;
            if ($startSeconds > 0) {
                $embedUrl .= '?start=' . $startSeconds;
            }

            return [
                'provider' => 'youtube',
                'embed_url' => $embedUrl,
                'sandbox' => null,
                'default_title' => 'YouTube videosu',
            ];
        }

        // 2. Vimeo (vimeo.com/{id}, player.vimeo.com/video/{id})
        if (in_array($host, ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'], true)) {
            $videoId = '';
            if ($host === 'player.vimeo.com') {
                if (preg_match('#^/video/(\d{1,12})(?:/.*)?$#', $path, $m) === 1) {
                    $videoId = $m[1];
                }
            } elseif (preg_match('#^/(\d{1,12})(?:/.*)?$#', $path, $m) === 1) {
                $videoId = $m[1];
            }

            if ($videoId === '') {
                return null;
            }

            return [
                'provider' => 'vimeo',
                'embed_url' => 'https://player.vimeo.com/video/' . $videoId . '?dnt=1',
                'sandbox' => null,
                'default_title' => 'Vimeo videosu',
            ];
        }

        // 3. CodePen (codepen.io/{user}/pen|embed/{slug})
        if (in_array($host, ['codepen.io', 'www.codepen.io'], true)) {
            if (preg_match('#^/([a-zA-Z0-9_-]{1,64})/(?:pen|embed)/([a-zA-Z0-9_-]{1,64})(?:/.*)?$#', $path, $m) === 1) {
                return [
                    'provider' => 'codepen',
                    'embed_url' => 'https://codepen.io/' . $m[1] . '/embed/' . $m[2] . '?default-tab=result',
                    'sandbox' => 'allow-scripts allow-same-origin',
                    'default_title' => 'CodePen örneği',
                ];
            }

            return null;
        }

        return null;
    }

    /**
     * Renders a responsive, accessible `<figure>` iframe embed or safe fallback link.
     */
    public static function render(string $rawUrl, string $title = '', string $lang = 'tr'): string
    {
        $resolved = self::resolve($rawUrl);
        $cleanTitle = trim($title);

        if ($resolved === null) {
            $safeUrl = HtmlSanitizer::cleanUrl($rawUrl);
            if (!preg_match('#^https?://#i', $safeUrl)) {
                return '';
            }

            $label = $cleanTitle !== '' ? $cleanTitle : $safeUrl;

            return sprintf(
                '<p class="hb-embed-fallback"><a href="%s" rel="noopener noreferrer nofollow" target="_blank">%s</a></p>',
                Response::escape($safeUrl),
                Response::escape($label),
            );
        }

        $isEn = strtolower(trim($lang)) === 'en';
        $defaultTitle = match ($resolved['provider']) {
            'youtube' => $isEn ? 'YouTube video' : $resolved['default_title'],
            'vimeo' => $isEn ? 'Vimeo video' : $resolved['default_title'],
            'codepen' => $isEn ? 'CodePen demo' : $resolved['default_title'],
            default => $isEn ? 'Embedded media' : 'Gömülü içerik',
        };
        $iframeTitle = $cleanTitle !== '' ? $cleanTitle : $defaultTitle;

        $sandboxAttr = $resolved['sandbox'] !== null
            ? ' sandbox="' . Response::escape($resolved['sandbox']) . '"'
            : '';

        $captionHtml = $cleanTitle !== ''
            ? '<figcaption>' . Response::escape($cleanTitle) . '</figcaption>'
            : '';

        return sprintf(
            '<figure class="hb-embed hb-embed-%s"><div class="hb-embed-frame">'
            . '<iframe src="%s" title="%s" loading="lazy" referrerpolicy="strict-origin-when-cross-origin" '
            . 'allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" '
            . 'allowfullscreen%s></iframe></div>%s</figure>',
            Response::escape($resolved['provider']),
            Response::escape($resolved['embed_url']),
            Response::escape($iframeTitle),
            $sandboxAttr,
            $captionHtml,
        );
    }

    private static function parseTimestampSeconds(string $raw): int
    {
        $trim = strtolower(trim($raw));
        if ($trim === '') {
            return 0;
        }
        if (ctype_digit($trim)) {
            return min(86400, (int) $trim);
        }
        if (preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $trim, $m) === 1) {
            $seconds = ((int) ($m[1] ?? 0) * 3600)
                + ((int) ($m[2] ?? 0) * 60)
                + (int) ($m[3] ?? 0);

            return min(86400, max(0, $seconds));
        }

        return 0;
    }
}
