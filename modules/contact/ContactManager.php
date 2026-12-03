<?php

declare(strict_types=1);

namespace Modules\Contact;

use Core\App;
use Core\Config;
use Core\Database;
use Core\Event;
use Core\Response;
use Core\Security;
use Core\Security\SafetyFlags;
use Core\Security\TransactionalMailer;
use Throwable;

/**
 * Built-in Contact Form & Inbox Module (`modules/contact/`).
 *
 * Anti-spam layers:
 *  - Hidden honeypot field (`website_url`)
 *  - Cache-friendly HMAC-signed form render timestamp (min 3s human fill, max 24h)
 *  - IP fixed-window rate limiting (`contact_submit`)
 */
final class ContactManager
{
    public const array ALLOWED_STATUSES = ['new', 'read', 'replied', 'spam'];

    public const int MIN_SUBMIT_SECONDS = 3;

    public const int MAX_FORM_AGE_SECONDS = 86400;

    public const int RATE_LIMIT_MAX = 5;

    public const int RATE_LIMIT_WINDOW = 600;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
        private readonly Security $security,
        private readonly ?TransactionalMailer $mailer = null,
    ) {}

    public function signTimestamp(int $ts): string
    {
        return hash_hmac('sha256', 'contact|' . $ts, $this->hmacKey());
    }

    /**
     * Renders an accessible, zero-JS contact form ready for embedding via `:::contact-form` or `[contact-form]`.
     */
    public function renderForm(
        string $lang = 'tr',
        string $pageUrl = '',
        ?string $notice = null,
        ?string $error = null,
    ): string {
        $e = static fn(string $v): string => Response::escape($v);
        $isEn = strtolower($lang) === 'en';
        $ts = time();
        $sig = $this->signTimestamp($ts);

        $banner = '';
        if ($notice !== null && $notice !== '') {
            $banner .= '<div class="contact-alert contact-alert-ok" role="status">' . $e($notice) . '</div>';
        }
        if ($error !== null && $error !== '') {
            $banner .= '<div class="contact-alert contact-alert-err" role="alert">' . $e($error) . '</div>';
        }

        $lblName = $isEn ? 'Your Name' : 'Adınız';
        $lblEmail = $isEn ? 'Email Address' : 'E-posta Adresiniz';
        $lblSubject = $isEn ? 'Subject' : 'Konu';
        $lblMsg = $isEn ? 'Your Message' : 'Mesajınız';
        $lblSubmit = $isEn ? 'Send Message' : 'Mesajı Gönder';

        return sprintf(
            '<section class="contact-form-wrap" aria-label="%s">%s'
            . '<form class="contact-form" method="post" action="/contact/submit">'
            . '<input type="hidden" name="_ts" value="%d">'
            . '<input type="hidden" name="_sig" value="%s">'
            . '<input type="hidden" name="lang" value="%s">'
            . '<input type="hidden" name="page_url" value="%s">'
            . '<div style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden" aria-hidden="true">'
            . '<label>Website <input type="text" name="website_url" tabindex="-1" autocomplete="off"></label>'
            . '</div>'
            . '<div class="contact-field"><label for="hb-contact-name">%s</label><input id="hb-contact-name" name="name" type="text" required minlength="2" maxlength="120"></div>'
            . '<div class="contact-field"><label for="hb-contact-email">%s</label><input id="hb-contact-email" name="email" type="email" required maxlength="190"></div>'
            . '<div class="contact-field"><label for="hb-contact-subject">%s</label><input id="hb-contact-subject" name="subject" type="text" maxlength="200"></div>'
            . '<div class="contact-field"><label for="hb-contact-message">%s</label><textarea id="hb-contact-message" name="message" rows="5" required minlength="5" maxlength="5000"></textarea></div>'
            . '<button type="submit" class="btn btn-primary">%s</button>'
            . '</form></section>',
            $e($isEn ? 'Contact Form' : 'İletişim Formu'),
            $banner,
            $ts,
            $e($sig),
            $e($isEn ? 'en' : 'tr'),
            $e($pageUrl),
            $e($lblName),
            $e($lblEmail),
            $e($lblSubject),
            $e($lblMsg),
            $e($lblSubmit),
        );
    }

    /**
     * Validates and stores a contact form submission.
     *
     * @param array<string, mixed> $input
     * @return array{ok: bool, id?: int, status?: string, error?: string, http_status?: int}
     */
    public function submit(
        array $input,
        string $ipAddress,
        string $userAgent = '',
        ?int $now = null,
    ): array {
        $rl = $this->security->consumeWindowLimit(
            'contact_submit',
            $ipAddress,
            self::RATE_LIMIT_MAX,
            self::RATE_LIMIT_WINDOW,
            $now,
        );
        if (!$rl['allowed']) {
            return [
                'ok' => false,
                'error' => 'Çok fazla iletişim formu gönderildi. Lütfen daha sonra tekrar deneyin.',
                'http_status' => 429,
            ];
        }

        // Hidden honeypot trap: reject immediately without inflating inbox.
        if (trim((string) ($input['website_url'] ?? '')) !== '') {
            return [
                'ok' => false,
                'error' => 'Spam koruması tarafından engellendi.',
                'http_status' => 422,
            ];
        }

        $ts = (int) ($input['_ts'] ?? 0);
        $sig = trim((string) ($input['_sig'] ?? ''));
        if ($ts <= 0 || $sig === '' || !hash_equals($this->signTimestamp($ts), $sig)) {
            return [
                'ok' => false,
                'error' => 'Form güvenlik imzası geçersiz.',
                'http_status' => 422,
            ];
        }

        $elapsed = ($now ?? time()) - $ts;
        if ($elapsed < self::MIN_SUBMIT_SECONDS) {
            return [
                'ok' => false,
                'error' => 'Form çok hızlı gönderildi. Lütfen birkaç saniye bekleyip tekrar deneyin.',
                'http_status' => 422,
            ];
        }
        if ($elapsed > self::MAX_FORM_AGE_SECONDS) {
            return [
                'ok' => false,
                'error' => 'Formun süresi doldu. Sayfayı yenileyip tekrar deneyin.',
                'http_status' => 422,
            ];
        }

        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $subject = trim((string) ($input['subject'] ?? ''));
        $message = trim((string) ($input['message'] ?? ''));
        $lang = strtolower(trim((string) ($input['lang'] ?? 'tr')));
        $lang = $lang === 'en' ? 'en' : 'tr';
        $pageUrl = mb_substr(trim((string) ($input['page_url'] ?? '')), 0, 500);

        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            return ['ok' => false, 'error' => 'Adınız 2 ile 120 karakter arasında olmalıdır.', 'http_status' => 422];
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 190) {
            return ['ok' => false, 'error' => 'Geçerli bir e-posta adresi girin.', 'http_status' => 422];
        }
        if (mb_strlen($subject) > 200) {
            $subject = mb_substr($subject, 0, 200);
        }
        if (mb_strlen($message) < 5 || mb_strlen($message) > 5000) {
            return ['ok' => false, 'error' => 'Mesajınız 5 ile 5000 karakter arasında olmalıdır.', 'http_status' => 422];
        }

        $nowStr = gmdate('Y-m-d H:i:s', $now ?? time());
        $ipHash = hash_hmac('sha256', $ipAddress, $this->hmacKey());

        $id = $this->db->insert('contact_messages', [
            'name' => $name,
            'email' => $email,
            'subject' => $subject,
            'message' => $message,
            'status' => 'new',
            'ip_hash' => $ipHash,
            'user_agent' => mb_substr(trim($userAgent), 0, 255),
            'page_url' => $pageUrl,
            'lang' => $lang,
            'created_at' => $nowStr,
            'updated_at' => $nowStr,
        ]);

        Event::dispatch('contact.submitted', [
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'subject' => $subject,
            'lang' => $lang,
        ]);

        $this->maybeSendNotification([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'subject' => $subject,
            'message' => $message,
        ]);

        return [
            'ok' => true,
            'id' => $id,
            'status' => 'new',
            'http_status' => 201,
        ];
    }

    /**
     * Replaces contact-form placeholders during public content rendering.
     */
    public function registerHooks(App $app): void
    {
        Event::filter('content.render', function (mixed $html, string $format = 'markdown', array $tocItems = [], array $context = []): mixed {
            if (!is_string($html)) {
                return $html;
            }
            if (($context['surface'] ?? '') !== 'frontend') {
                return $html;
            }
            if (!str_contains($html, 'hb-contact-placeholder') && !str_contains($html, '[contact-form]')) {
                return $html;
            }

            $lang = (string) ($context['lang'] ?? 'tr');
            $pageUrl = (string) ($context['page_url'] ?? '');
            $notice = ($context['contact_state'] ?? '') === 'sent'
                ? ($lang === 'en' ? 'Your message has been received. Thank you.' : 'Mesajınız alındı, en kısa sürede dönüş yapılacaktır.')
                : null;
            $error = ($context['contact_state'] ?? '') === 'error'
                ? ($lang === 'en' ? 'Message could not be sent. Please check your details.' : 'Mesaj gönderilemedi. Lütfen alanları kontrol edin.')
                : null;

            $formHtml = $this->renderForm($lang, $pageUrl, $notice, $error);

            $updated = preg_replace(
                '/<div\s+class="hb-contact-placeholder"[^>]*><\/div>/i',
                $formHtml,
                $html,
            );
            $result = is_string($updated) ? $updated : $html;

            return str_replace(['<p>[contact-form]</p>', '[contact-form]'], $formHtml, $result);
        }, priority: 15);
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
     */
    public function list(?string $status = null, string $search = '', int $page = 1, int $perPage = 25): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = [];
        $params = [];
        if ($status !== null && in_array($status, self::ALLOWED_STATUSES, true)) {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        $cleanSearch = trim($search);
        if ($cleanSearch !== '') {
            [$match, $matchParams] = $this->db->containsAnySql(['name', 'email', 'subject', 'message'], $cleanSearch);
            $where[] = $match;
            array_push($params, ...$matchParams);
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';
        $total = (int) $this->db->fetchColumn("SELECT COUNT(*) FROM contact_messages {$whereSql}", $params);
        $items = $this->db->fetchAll(
            "SELECT * FROM contact_messages {$whereSql} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}",
            $params,
        );

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /**
     * @return array{all: int, new: int, read: int, replied: int, spam: int}
     */
    public function countsByStatus(): array
    {
        $counts = ['all' => 0, 'new' => 0, 'read' => 0, 'replied' => 0, 'spam' => 0];
        $rows = $this->db->fetchAll('SELECT status, COUNT(*) AS cnt FROM contact_messages GROUP BY status');
        foreach ($rows as $row) {
            $st = (string) ($row['status'] ?? '');
            $c = (int) ($row['cnt'] ?? 0);
            $counts['all'] += $c;
            if (array_key_exists($st, $counts)) {
                $counts[$st] = $c;
            }
        }

        return $counts;
    }

    public function updateStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            return false;
        }

        return $this->db->table('contact_messages')
            ->where('id', $id)
            ->update([
                'status' => $status,
                'updated_at' => gmdate('Y-m-d H:i:s'),
            ]) > 0;
    }

    public function delete(int $id): bool
    {
        return $this->db->table('contact_messages')->where('id', $id)->delete() > 0;
    }

    /**
     * @return array{notify_enabled: bool, notify_email: string}
     */
    public function settings(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('contact_notify_enabled', 'contact_notify_email')"
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['setting_key']] = (string) ($row['setting_value'] ?? '');
        }

        return [
            'notify_enabled' => ($map['contact_notify_enabled'] ?? '0') === '1',
            'notify_email' => trim((string) ($map['contact_notify_email'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function saveSettings(array $input): void
    {
        $enabled = !empty($input['contact_notify_enabled']) ? '1' : '0';
        $email = strtolower(trim((string) ($input['contact_notify_email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $email = '';
        }

        foreach (['contact_notify_enabled' => $enabled, 'contact_notify_email' => $email] as $k => $v) {
            $this->db->table('settings')->upsert(
                ['setting_key' => $k, 'setting_value' => $v, 'autoload' => 0],
                ['setting_key'],
                ['setting_value', 'autoload'],
            );
        }
    }

    /**
     * @param array{id: int, name: string, email: string, subject: string, message: string} $msg
     */
    private function maybeSendNotification(array $msg): void
    {
        if ($this->mailer === null) {
            return;
        }
        $cfg = $this->settings();
        if (!$cfg['notify_enabled'] || $cfg['notify_email'] === '') {
            return;
        }
        if (!SafetyFlags::fromConfig($this->config)->outboundDispatchesAllowed()) {
            return;
        }

        try {
            $subject = '[' . $this->config->appName . '] Yeni İletişim Mesajı: ' . ($msg['subject'] !== '' ? $msg['subject'] : $msg['name']);
            $body = "Gönderen: {$msg['name']} <{$msg['email']}>\n"
                . "Konu: " . ($msg['subject'] !== '' ? $msg['subject'] : '-') . "\n"
                . "Kayıt No: #{$msg['id']}\n\n"
                . $msg['message'];
            $this->mailer->send($cfg['notify_email'], $subject, $body);
        } catch (Throwable) {
            // Never let mail failure break message storage.
        }
    }

    private function hmacKey(): string
    {
        $key = $this->config->string('security.app_key', '');
        if ($key !== '') {
            return $key;
        }

        return hash('sha256', __FILE__ . '|' . $this->config->basePath);
    }
}
