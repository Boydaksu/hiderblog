<?php

declare(strict_types=1);

namespace Core\Controllers;

use Core\Config;
use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Modules\Newsletter\NewsletterManager;

/**
 * Public Newsletter endpoints: `/newsletter/subscribe`, `/newsletter/confirm/{token}`, and `/newsletter/unsubscribe/{token}`.
 */
final class NewsletterController
{
    public function __construct(
        private readonly NewsletterManager $newsletter,
        private readonly Config $config,
    ) {}

    public function subscribe(Request $request): Response
    {
        $email = (string) ($request->input('email') ?? '');
        $honeypot = (string) ($request->input('website_url') ?? '');
        $returnPath = $this->sanitizeReturnPath((string) ($request->input('return_url') ?? '/'));

        $result = $this->newsletter->subscribe($email, $request, $honeypot);

        if (!$result['ok']) {
            $status = ($result['error_code'] ?? '') === 'rate_limit'
                ? HttpStatus::TOO_MANY_REQUESTS
                : HttpStatus::UNPROCESSABLE_ENTITY;

            if ($request->wantsJson) {
                return Response::json($result, $status)->withNoCache();
            }

            return $this->renderStatusPage(
                title: 'Abonelik Hatası',
                message: (string) ($result['error'] ?? 'Abonelik tamamlanamadı.'),
                isSuccess: false,
                backPath: $returnPath,
                status: $status,
            );
        }

        if ($request->wantsJson) {
            return Response::json($result, HttpStatus::OK)->withNoCache();
        }

        $msg = ($result['status'] ?? '') === 'pending'
            ? 'Kaydınız alındı! Aboneliğinizi tamamlamak için e-posta kutunuzdaki onay bağlantısına tıklayın.'
            : 'E-bülten aboneliğiniz başarıyla aktifleştirildi.';

        return $this->renderStatusPage(
            title: 'E-Bülten Aboneliği',
            message: $msg,
            isSuccess: true,
            backPath: $returnPath,
        );
    }

    public function confirm(Request $request): Response
    {
        $token = (string) $request->routeParam('token', '');
        $ok = $this->newsletter->confirm($token);

        if ($request->wantsJson) {
            return Response::json(['ok' => $ok], $ok ? HttpStatus::OK : HttpStatus::NOT_FOUND)->withNoCache();
        }

        return $this->renderStatusPage(
            title: $ok ? 'Abonelik Onaylandı' : 'Geçersiz Onay Bağlantısı',
            message: $ok
                ? 'E-bülten aboneliğiniz başarıyla onaylandı. Yeni içeriklerimizden haberdar olacaksınız.'
                : 'Bu onay bağlantısı geçersiz veya süresi dolmuş.',
            isSuccess: $ok,
            backPath: '/',
            status: $ok ? HttpStatus::OK : HttpStatus::NOT_FOUND,
        );
    }

    public function unsubscribe(Request $request): Response
    {
        $token = (string) $request->routeParam('token', '');
        $ok = $this->newsletter->unsubscribe($token);

        if ($request->wantsJson) {
            return Response::json(['ok' => $ok], $ok ? HttpStatus::OK : HttpStatus::NOT_FOUND)->withNoCache();
        }

        // RFC 8058 Section 3.1 one-click POST from mail clients expects a quick 200 acknowledgement
        if ($request->isMethod(HttpMethod::POST)) {
            return Response::text($ok ? 'Unsubscribed' : 'Not Found', $ok ? HttpStatus::OK : HttpStatus::NOT_FOUND)->withNoCache();
        }

        return $this->renderStatusPage(
            title: $ok ? 'Abonelikten Çıkıldı' : 'Geçersiz Bağlantı',
            message: $ok
                ? 'E-bülten listemizden başarıyla ayrıldınız. Artık e-posta almayacaksınız.'
                : 'Abonelikten çıkış bağlantısı geçersiz veya bulunamadı.',
            isSuccess: $ok,
            backPath: '/',
            status: $ok ? HttpStatus::OK : HttpStatus::NOT_FOUND,
        );
    }

    private function renderStatusPage(
        string $title,
        string $message,
        bool $isSuccess,
        string $backPath,
        HttpStatus $status = HttpStatus::OK,
    ): Response {
        $e = static fn(string $v): string => Response::escape($v);
        $siteName = $this->config->appName;
        $badgeColor = $isSuccess ? '#15803d' : '#b91c1c';
        $badgeText = $isSuccess ? 'Başarılı' : 'Uyarı';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>{$e($title)} &mdash; {$e($siteName)}</title>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--card:#ffffff;--fg:#0f172a;--muted:#475569;--border:#e2e8f0;--accent:#2563eb}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--card:#111827;--fg:#f1f5f9;--muted:#94a3b8;--border:#1e293b;--accent:#60a5fa}}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:1.5rem;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
main{max-width:32rem;width:100%;padding:2rem;background:var(--card);border:1px solid var(--border);border-radius:14px;text-align:center}
.pill{display:inline-block;padding:.2rem .65rem;border-radius:999px;font-size:.78rem;font-weight:700;color:#fff;background:{$badgeColor}}
h1{margin:.9rem 0 .6rem;font-size:1.45rem}
p{margin:0 0 1.5rem;color:var(--muted);line-height:1.6}
a{display:inline-block;padding:.6rem 1.2rem;border-radius:8px;background:var(--accent);color:#fff;text-decoration:none;font-weight:600}
</style>
</head>
<body>
<main>
<span class="pill">{$e($badgeText)}</span>
<h1>{$e($title)}</h1>
<p>{$e($message)}</p>
<a href="{$e($backPath)}">&larr; Siteye Dön</a>
</main>
</body>
</html>
HTML;

        return Response::html($html, $status)->withNoCache();
    }

    private function sanitizeReturnPath(string $raw): string
    {
        $clean = trim(str_replace(["\0", "\r", "\n"], '', $raw));
        if ($clean === '' || !str_starts_with($clean, '/') || str_starts_with($clean, '//')) {
            return '/';
        }

        $parsed = parse_url($clean, PHP_URL_PATH);

        return is_string($parsed) && str_starts_with($parsed, '/') ? $parsed : '/';
    }
}
