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
        return Response::notice($title, $message, $isSuccess, $backPath, $this->config->appName, $status);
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
