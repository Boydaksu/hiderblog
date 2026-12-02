<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Auth\User;
use Core\Config;
use Core\Database;
use Core\Enums\DatabaseDriver;
use Core\Enums\HttpStatus;
use Core\Event;
use Core\Request;
use Core\Response;
use Core\Security\AuthorizationPolicy;

/**
 * Spotlight / VS Code-style `Ctrl + K` Admin Command Palette search & command registry (`v3.0 Faz 9.1`).
 *
 * Returns role-filtered quick actions (Cache Purge, New Post, SQLite WAL Checkpoint,
 * Backup, Cron, Theme Toggle) + navigation targets + live DB search across posts, pages, and taxonomies.
 */
final class CommandPaletteController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Database $db,
        private readonly Config $config,
        private readonly AuthorizationPolicy $authz,
        private readonly ?AdminView $view = null,
    ) {}

    public function items(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::error(HttpStatus::UNAUTHORIZED, 'Oturum gerekli.', true);
        }

        $query = trim((string) ($request->queryParam('q') ?? ''));
        $adminBase = $this->config->adminPath;

        $commands = $this->buildCommands($adminBase, $user);
        if ($this->view !== null) {
            $commands = $this->view->withoutDisabledModules($commands, $adminBase);
        }
        $contentResults = $this->searchContent($adminBase, $user, $query);

        /** @var array{commands: list<array<string, mixed>>, results: list<array<string, mixed>>} $payload */
        $payload = Event::apply('admin.command_palette', [
            'commands' => $commands,
            'results' => $contentResults,
        ], $user, $query);

        return Response::json([
            'ok' => true,
            'query' => $query,
            'commands' => $payload['commands'],
            'results' => $payload['results'],
        ])->withNoCache();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildCommands(string $adminBase, User $user): array
    {
        $commands = [
            [
                'id' => 'action.new_post',
                'group' => 'Hızlı İşlemler',
                'title' => 'Yeni Yazı Oluştur',
                'subtitle' => 'Hibrit Markdown / Blok editörünü aç',
                'keywords' => 'new post yeni yazi ekle yaz',
                'type' => 'navigate',
                'href' => $adminBase . '/posts/create',
                'badge' => 'Eylem',
            ],
            [
                'id' => 'action.new_page',
                'group' => 'Hızlı İşlemler',
                'title' => 'Yeni Sayfa Oluştur',
                'subtitle' => 'Sabit sayfa oluştur',
                'keywords' => 'new page yeni sayfa ekle',
                'type' => 'navigate',
                'href' => $adminBase . '/pages/create',
                'badge' => 'Eylem',
            ],
            [
                'id' => 'action.media_upload',
                'group' => 'Hızlı İşlemler',
                'title' => 'Medya Kütüphanesi / Görsel Yükle',
                'subtitle' => 'WebP/AVIF dönüşümü ve R2/S3 aktarımı',
                'keywords' => 'media upload gorsel resim yukle s3 r2',
                'type' => 'navigate',
                'href' => $adminBase . '/media',
                'badge' => 'Medya',
            ],
            [
                'id' => 'action.toggle_theme',
                'group' => 'Hızlı İşlemler',
                'title' => 'Admin Temasını Değiştir (Aydınlık / Karanlık)',
                'subtitle' => 'Anında karanlık veya aydınlık moda geç',
                'keywords' => 'theme dark light karanlik aydinlik tema',
                'type' => 'client',
                'action' => 'toggle-theme',
                'badge' => 'Arayüz',
            ],
            [
                'id' => 'action.view_site',
                'group' => 'Hızlı İşlemler',
                'title' => 'Site Ana Sayfasını Gör',
                'subtitle' => 'Ön yüzü yeni sekmede aç',
                'keywords' => 'site home frontend on yuz ac',
                'type' => 'navigate',
                'href' => '/',
                'new_tab' => true,
                'badge' => 'Ön Yüz',
            ],
        ];

        if ($this->authz->can($user, 'content.manage_others')) {
            $commands[] = [
                'id' => 'action.cache_purge',
                'group' => 'Hızlı İşlemler',
                'title' => 'Önbelleği Temizle (Cache Purge)',
                'subtitle' => 'Tüm statik HTML sayfalar, parçalar ve LSCache temizlenir',
                'keywords' => 'cache purge temizle litespeed onbellek hiz',
                'type' => 'post',
                'href' => $adminBase . '/cache/purge',
                'badge' => 'Çalıştır',
            ];
            $commands[] = [
                'id' => 'nav.decay',
                'group' => 'Gezinme',
                'title' => 'İçerik Tazeliği (Content Decay) Radarı',
                'subtitle' => '6-12+ ay eskimiş veya trafiği düşen yazılar',
                'keywords' => 'decay radar eskime guncelleme seo',
                'type' => 'navigate',
                'href' => $adminBase . '/content-decay',
                'badge' => 'Büyüme',
            ];
            $commands[] = [
                'id' => 'nav.seo',
                'group' => 'Gezinme',
                'title' => 'SEO, GEO, Speculation Rules & 301/404',
                'subtitle' => 'llms.txt, JSON Feed, Kırık Dış Link Avcısı ve Speculation Rules',
                'keywords' => 'seo geo llms indexnow redirect 301 404 og speculation feed json rss kirik broken link',
                'type' => 'navigate',
                'href' => $adminBase . '/seo',
                'badge' => 'SEO',
            ];
            $commands[] = [
                'id' => 'action.broken_links_scan',
                'group' => 'Hızlı İşlemler',
                'title' => 'Kırık Dış Linkleri Şimdi Tara',
                'subtitle' => 'Yayımlanmış yazılardaki bozuk dış bağlantıları denetle',
                'keywords' => 'broken link kirik dis baglanti seo tara scan',
                'type' => 'post',
                'href' => $adminBase . '/seo/broken-links/scan',
                'badge' => 'Çalıştır',
            ];
            $commands[] = [
                'id' => 'nav.newsletter',
                'group' => 'Gezinme',
                'title' => 'E-Bülten & Partili Mail Kuyruğu',
                'subtitle' => 'Aboneler ve SMTP/SES/Resend kampanyaları',
                'keywords' => 'newsletter e-bulten mail abone smtp',
                'type' => 'navigate',
                'href' => $adminBase . '/newsletter',
                'badge' => 'Büyüme',
            ];
            $commands[] = [
                'id' => 'nav.comments',
                'group' => 'Gezinme',
                'title' => 'Yorum Moderasyonu',
                'subtitle' => 'Bekleyen yorumları onayla veya spam işaretle',
                'keywords' => 'comments yorumlar moderasyon spam turnstile',
                'type' => 'navigate',
                'href' => $adminBase . '/comments',
                'badge' => 'İçerik',
            ];
            $commands[] = [
                'id' => 'nav.taxonomies',
                'group' => 'Gezinme',
                'title' => 'Kategoriler & Etiketler',
                'subtitle' => 'Taksonomi yönetimi',
                'keywords' => 'category tag kategori etiket taksonomi',
                'type' => 'navigate',
                'href' => $adminBase . '/taxonomies',
                'badge' => 'İçerik',
            ];
            $commands[] = [
                'id' => 'nav.series',
                'group' => 'Gezinme',
                'title' => 'Yazı Serileri (Kılavuz Modu)',
                'subtitle' => 'Çok bölümlü eğitim ve rehber serileri',
                'keywords' => 'series seri kilavuz rehber bolum',
                'type' => 'navigate',
                'href' => $adminBase . '/series',
                'badge' => 'İçerik',
            ];
            $commands[] = [
                'id' => 'nav.affiliate',
                'group' => 'Gezinme',
                'title' => 'Affiliate Link Maskeleme (/go/)',
                'subtitle' => 'Tıklama sayacı ve sponsored bağlantılar',
                'keywords' => 'affiliate go link tiklama gelir',
                'type' => 'navigate',
                'href' => $adminBase . '/affiliate',
                'badge' => 'Gelir',
            ];
        }

        if ($this->authz->can($user, 'settings.manage')) {
            $commands[] = [
                'id' => 'action.backup_create',
                'group' => 'Hızlı İşlemler',
                'title' => 'Tek Tıkla Yedek Oluştur (.zip)',
                'subtitle' => 'Veritabanı + uploads/ arşivi oluştur',
                'keywords' => 'backup yedek zip sql',
                'type' => 'post',
                'href' => $adminBase . '/backups/create',
                'payload' => ['include_uploads' => '1', 'download_now' => '0'],
                'badge' => 'Çalıştır',
            ];
            $commands[] = [
                'id' => 'action.cron_run',
                'group' => 'Hızlı İşlemler',
                'title' => 'Hibrit Cron Görevlerini Şimdi Çalıştır',
                'subtitle' => 'Zamanlanmış yazılar, mail kuyruğu ve bakım görevleri',
                'keywords' => 'cron calistir run gorev zamanlanmis',
                'type' => 'post',
                'href' => $adminBase . '/cron/run',
                'payload' => ['force' => '1'],
                'badge' => 'Çalıştır',
            ];
            $commands[] = [
                'id' => 'action.maintenance_toggle',
                'group' => 'Hızlı İşlemler',
                'title' => 'Bakım Modunu Aç / Kapat (503)',
                'subtitle' => 'SEO dostu 503 bakım modunu anında değiştir ve önbelleği temizle',
                'keywords' => 'maintenance bakim modu 503 ac kapat toggle',
                'type' => 'post',
                'href' => $adminBase . '/maintenance/toggle',
                'badge' => 'Çalıştır',
            ];

            if ($this->db->driver === DatabaseDriver::SQLITE) {
                $commands[] = [
                    'id' => 'action.sqlite_checkpoint',
                    'group' => 'Hızlı İşlemler',
                    'title' => 'SQLite WAL Checkpoint (TRUNCATE)',
                    'subtitle' => 'WAL günlüğünü ana veritabanına işle',
                    'keywords' => 'sqlite wal checkpoint veritabani',
                    'type' => 'post',
                    'href' => $adminBase . '/database/checkpoint',
                    'payload' => ['mode' => 'TRUNCATE'],
                    'badge' => 'Çalıştır',
                ];
                $commands[] = [
                    'id' => 'action.sqlite_integrity',
                    'group' => 'Hızlı İşlemler',
                    'title' => 'SQLite Bütünlük Testi (integrity_check)',
                    'subtitle' => 'Veritabanı sağlığını doğrula',
                    'keywords' => 'sqlite integrity check veritabani saglik',
                    'type' => 'post',
                    'href' => $adminBase . '/database/integrity',
                    'badge' => 'Çalıştır',
                ];
            }

            $adminNav = [
                ['nav.dashboard', 'Kontrol Paneli', 'Genel bakış ve sistem sağlığı', 'dashboard home panel', '/'],
                ['nav.posts', 'Tüm Yazılar', 'Yazı listesi ve filtreleme', 'posts yazilar taslak', '/posts'],
                ['nav.pages', 'Tüm Sayfalar', 'Sabit sayfalar', 'pages sayfalar', '/pages'],
                ['nav.analytics', 'Çerezsiz Analitik', 'Okuma süresi ve popüler sayfalar', 'analytics istatistik okuma', '/analytics'],
                ['nav.ads', 'Reklam Yöneticisi', 'Paragraf içi ve cihaz hedefli reklamlar', 'ads reklam slot', '/ads'],
                ['nav.paywall', 'İçerik Kilidi (Paywall)', 'Lead toplama ve üye duvarı', 'paywall kilit gelir', '/paywall'],
                ['nav.ai', 'AI Asistanı (BYOK)', 'Gemini, OpenAI ve Claude ayarları', 'ai yapay zeka gemini openai claude', '/ai'],
                ['nav.themes', 'Temalar & Child-Theme', 'Aktif tema seçimi', 'themes tema tasarim', '/themes'],
                ['nav.plugins', 'Eklentiler & Panic Shield', '3. parti eklenti yönetimi', 'plugins eklenti panic shield', '/plugins'],
                ['nav.import', 'WordPress Göç (WXR)', 'XML içe aktarım motoru', 'wordpress wxr xml import goc', '/import'],
                ['nav.backups', 'Yedekleme Merkezi', 'İndirilebilir .zip yedekler', 'backups yedek arsiv', '/backups'],
                ['nav.orphan_media', 'Yetim Medya (Orphan) Temizleyici', 'Kullanılmayan medya kayıtlarını ve disk dosyalarını temizle', 'orphan yetim medya temizle disk', '/media/orphans'],
                ['nav.database', 'Veritabanı & WAL Sağlığı', 'SQLite WAL, VACUUM ve PRAGMA araçları', 'database veritabani sqlite wal vacuum', '/database'],
                ['nav.cron', 'Hibrit Cron Ayarları', 'CLI, Pseudo-Cron ve Webhook token', 'cron zamanlayici webhook', '/cron'],
                ['nav.api', 'Headless REST API (/api/v1/)', 'Bearer token yönetimi', 'api token headless rest', '/api-tokens'],
                ['nav.webhooks', 'Webhook & Sosyal Medya Otopilotu', 'Discord, Slack, Telegram, n8n/Make bildirimleri', 'webhook discord slack telegram n8n make otopilot', '/webhooks'],
                ['nav.updates', 'Sistem Güncellemeleri', 'GitHub Releases tek tık güncelleme', 'updates guncelleme github', '/updates'],
                ['nav.maintenance', 'Bakım Modu (503) & Önizleme', '503 Retry-After ve gizli önizleme linki', 'maintenance bakim 503 onizleme preview', '/maintenance'],
                ['nav.security', 'Güvenlik Kalkanı & 2FA', 'TOTP 2FA, Core bütünlük ve CSP/HSTS', 'security guvenlik 2fa totp csp', '/security'],
                ['nav.audit', 'Denetim Günlüğü (Audit Log)', 'Tüm yönetici/editör işlemleri, IP geçmişi ve CSV/JSON dışa aktarım', 'audit log denetim gunlugu ip guvenlik export csv', '/audit-logs'],
            ];

            foreach ($adminNav as [$id, $title, $subtitle, $keywords, $suffix]) {
                $commands[] = [
                    'id' => $id,
                    'group' => 'Gezinme',
                    'title' => $title,
                    'subtitle' => $subtitle,
                    'keywords' => $keywords,
                    'type' => 'navigate',
                    'href' => $adminBase . ($suffix === '/' ? '' : $suffix),
                    'badge' => 'Sayfa',
                ];
            }
        } else {
            $commands[] = [
                'id' => 'nav.dashboard',
                'group' => 'Gezinme',
                'title' => 'Kontrol Paneli',
                'subtitle' => 'Genel bakış',
                'keywords' => 'dashboard home panel',
                'type' => 'navigate',
                'href' => $adminBase,
                'badge' => 'Sayfa',
            ];
            $commands[] = [
                'id' => 'nav.posts',
                'group' => 'Gezinme',
                'title' => 'Yazılar',
                'subtitle' => 'Yazı listesi',
                'keywords' => 'posts yazilar',
                'type' => 'navigate',
                'href' => $adminBase . '/posts',
                'badge' => 'Sayfa',
            ];
            $commands[] = [
                'id' => 'nav.pages',
                'group' => 'Gezinme',
                'title' => 'Sayfalar',
                'subtitle' => 'Sayfa listesi',
                'keywords' => 'pages sayfalar',
                'type' => 'navigate',
                'href' => $adminBase . '/pages',
                'badge' => 'Sayfa',
            ];
            $commands[] = [
                'id' => 'nav.analytics',
                'group' => 'Gezinme',
                'title' => 'Çerezsiz Analitik',
                'subtitle' => 'Okuma istatistikleri',
                'keywords' => 'analytics istatistik',
                'type' => 'navigate',
                'href' => $adminBase . '/analytics',
                'badge' => 'Sayfa',
            ];
        }

        return $commands;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchContent(string $adminBase, User $user, string $query): array
    {
        $results = [];

        $postsTable = $this->db->quoteIdentifier('posts');
        $whereParts = [];
        $params = [];

        if (!$this->authz->can($user, 'content.manage_others')) {
            $whereParts[] = 'author_id = ?';
            $params[] = $user->id;
        }

        if ($query !== '') {
            $needle = '%' . $query . '%';
            $whereParts[] = '(title LIKE ? OR slug LIKE ?)';
            $params[] = $needle;
            $params[] = $needle;
        }

        $whereSql = $whereParts !== [] ? 'WHERE ' . implode(' AND ', $whereParts) : '';
        $postRows = $this->db->fetchAll(
            "SELECT id, title, slug, lang, type, status FROM {$postsTable} {$whereSql} ORDER BY updated_at DESC LIMIT 6",
            $params,
        );

        foreach ($postRows as $post) {
            $type = (string) ($post['type'] ?? 'post');
            $seg = $type === 'page' ? 'pages' : 'posts';
            $id = (int) $post['id'];
            $status = (string) ($post['status'] ?? 'draft');
            $lang = (string) ($post['lang'] ?? 'tr');
            $slug = (string) ($post['slug'] ?? '');

            $results[] = [
                'id' => 'content.' . $type . '.' . $id,
                'group' => $query === '' ? 'Son İçerikler' : 'İçerikler',
                'title' => (string) ($post['title'] ?? ''),
                'subtitle' => sprintf('/%s/%s • %s', $lang, $slug, $status),
                'type' => 'navigate',
                'href' => $adminBase . '/' . $seg . '/' . $id . '/edit',
                'badge' => $type === 'page' ? 'Sayfa' : 'Yazı',
            ];
        }

        if ($query !== '' && $this->authz->can($user, 'content.manage_others')) {
            $needle = '%' . $query . '%';
            $taxTable = $this->db->quoteIdentifier('taxonomies');
            $taxRows = $this->db->fetchAll(
                "SELECT id, name, slug, type, lang FROM {$taxTable} WHERE (name LIKE ? OR slug LIKE ?) ORDER BY name ASC LIMIT 4",
                [$needle, $needle],
            );

            foreach ($taxRows as $tax) {
                $tType = (string) ($tax['type'] ?? 'category');
                $results[] = [
                    'id' => 'tax.' . (int) $tax['id'],
                    'group' => 'Kategoriler & Etiketler',
                    'title' => (string) ($tax['name'] ?? ''),
                    'subtitle' => sprintf('/%s/%s/%s', (string) ($tax['lang'] ?? 'tr'), $tType, (string) ($tax['slug'] ?? '')),
                    'type' => 'navigate',
                    'href' => $adminBase . '/taxonomies',
                    'badge' => $tType === 'tag' ? 'Etiket' : 'Kategori',
                ];
            }
        }

        return $results;
    }
}
