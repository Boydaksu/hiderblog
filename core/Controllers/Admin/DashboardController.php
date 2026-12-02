<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Content\ContentDecayRadar;
use Core\Database;
use Core\Database\SchemaUpdater;
use Core\Database\SqliteManager;
use Core\Enums\DatabaseDriver;
use Core\Enums\HttpStatus;
use Core\Enums\PostStatus;
use Core\Event;
use Core\MaintenanceMode;
use Core\Modules\ModuleRegistry;
use Core\Performance\SpeculationRules;
use Core\Request;
use Core\Response;
use Core\Security;
use Core\Security\AuthorizationPolicy;
use Core\Security\TransactionalMailer;
use Core\Session;

/**
 * Renders the core Admin Dashboard with live content metrics, system health, and audit activity.
 */
final class DashboardController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Database $db,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly Cache $cache,
        private readonly Session $session,
        private readonly Security $security,
        private readonly ContentDecayRadar $decay,
        private readonly SqliteManager $sqlite,
        private readonly SpeculationRules $speculation,
        private readonly MaintenanceMode $maintenance,
        private readonly AuthorizationPolicy $authz,
        private readonly ?ModuleRegistry $modules = null,
        private readonly ?SchemaUpdater $schema = null,
        private readonly ?TransactionalMailer $mailer = null,
    ) {}

    public function purgeCache(Request $request): Response
    {
        $cleared = $this->cache->purgeAll();
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'cache.purge_all', 'cache', null, $cleared, $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'cleared' => $cleared]);
        }

        $this->session->flash(
            'success',
            sprintf('Önbellek temizlendi (%d statik sayfa, %d parça + LiteSpeed Purge).', $cleared['pages'], $cleared['fragments']),
        );

        return Response::redirect($this->config->adminPath, HttpStatus::SEE_OTHER);
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $publishedPosts = $this->db->table('posts')->where('type', 'post')->where('status', 'published')->count();
        $draftPosts = $this->db->table('posts')->where('type', 'post')->where('status', 'draft')->count();
        $totalPages = $this->db->table('posts')->where('type', 'page')->count();
        $totalMedia = $this->db->table('media')->count();
        $pendingComments = $this->db->table('comments')->where('status', 'pending')->count();
        $totalTaxonomies = $this->db->table('taxonomies')->count();

        $recentPosts = $this->db->table('posts')
            ->select('id', 'title', 'slug', 'lang', 'type', 'status', 'updated_at')
            ->orderBy('updated_at', 'DESC')
            ->limit(5)
            ->get();

        $recentAudits = $this->db->table('audit_logs')
            ->select('action', 'ip_address', 'created_at')
            ->orderBy('id', 'DESC')
            ->limit(6)
            ->get();

        if ($request->wantsJson) {
            return Response::json([
                'stats' => [
                    'published_posts' => $publishedPosts,
                    'draft_posts' => $draftPosts,
                    'pages' => $totalPages,
                    'taxonomies' => $totalTaxonomies,
                    'media' => $totalMedia,
                    'pending_comments' => $pendingComments,
                ],
                'recent_posts' => $recentPosts,
                'recent_audits' => $recentAudits,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $adminPath = $e($this->config->adminPath);

        $myDrafts = $this->db->table('posts')
            ->select('id', 'title', 'type', 'updated_at')
            ->where('author_id', $user->id)
            ->where('status', 'draft')
            ->orderBy('updated_at', 'DESC')
            ->limit(5)
            ->get();

        $editUrl = fn(array $p): string => $this->config->adminPath . '/' . (((string) ($p['type'] ?? 'post')) === 'page' ? 'pages' : 'posts') . '/' . (int) $p['id'] . '/edit';
        $recent = array_map(static function (array $p) use ($editUrl): array {
            $st = PostStatus::fromString((string) ($p['status'] ?? 'draft'));

            return [
                'title' => (string) ($p['title'] ?? ''),
                'path' => '/' . (string) ($p['lang'] ?? 'tr') . '/' . (string) ($p['slug'] ?? ''),
                'edit_url' => $editUrl($p),
                'status_label' => $st->label(),
                'status_class' => $st->badgeClass(),
                'updated_at' => (string) ($p['updated_at'] ?? ''),
            ];
        }, $recentPosts);
        $drafts = array_map(static fn(array $p): array => [
            'title' => (string) ($p['title'] ?? ''),
            'edit_url' => $editUrl($p),
            'updated_at' => (string) ($p['updated_at'] ?? ''),
        ], $myDrafts);

        $isAdmin = $this->authz->can($user, 'settings.manage');
        $system = null;
        if ($isAdmin) {
            $dbInfo = strtoupper($this->db->driver->value) . ' ' . $this->db->serverVersion();
            if ($this->db->driver === DatabaseDriver::SQLITE) {
                $dbInfo .= ' · ' . (string) ($this->sqlite->health()['db_size_human'] ?? '');
            }
            $cacheStats = $this->cache->stats();
            $system = [
                'maintenance' => $this->maintenance->isEnabled,
                'php' => PHP_VERSION,
                'db' => $dbInfo,
                'cache_pages' => (int) $cacheStats['page_count'],
                'cache_kb' => number_format($cacheStats['total_bytes'] / 1024, 1, ',', '.'),
                'last_login' => (string) ($user->lastLoginAt ?? ''),
            ];
        }

        $integrity = $this->security->verifyIntegrity(autoInitIfMissing: true);
        $integrityBanner = '';
        if ($integrity['status'] === 'alert') {
            $changedCount = count($integrity['modified']) + count($integrity['added']) + count($integrity['removed']);
            $integrityBanner = sprintf(
                '<div class="alert alert-err" role="alert"><span><strong>Güvenlik uyarısı:</strong> core/ dizininde %d beklenmeyen dosya değişikliği var.</span><a href="%s/security" class="btn btn-danger-ghost btn-sm">İncele</a></div>',
                $changedCount,
                $adminPath,
            );
        }

        $schemaBanner = '';
        if ($this->schema !== null && $isAdmin) {
            $schemaStatus = $this->schema->status();
            if ($schemaStatus['pending'] !== [] || $schemaStatus['problems'] !== []) {
                $schemaBanner = sprintf(
                    '<div class="alert alert-warn" role="status"><span><strong>Veritabanı güncellemesi bekliyor:</strong> %d migration uygulanmadı. <a href="%s">Veritabanı sayfasından</a> yedek alıp güncelleyin.</span></div>',
                    count($schemaStatus['pending']),
                    $adminPath . '/database#schema-migrations', // $adminPath zaten escape edilmiş
                );
            }
        }

        $mailBanner = '';
        if ($this->mailer !== null && $isAdmin) {
            $mail = $this->mailer->deliveryStatus();
            if ($mail['state'] === 'off' || $mail['state'] === 'none') {
                $mailBanner = sprintf(
                    '<div class="alert alert-warn" role="status"><span><strong>E-posta gönderilmiyor:</strong> %s</span></div>',
                    Response::escape($mail['detail']),
                );
            }
        }

        $decayBanner = '';
        $decayOn = $this->modules?->enabled('decay') ?? true;
        $decaySummary = $decayOn ? $this->decay->scan(['limit' => 5])['summary'] : ['critical_count' => 0, 'high_count' => 0];
        $urgentDecay = $decaySummary['critical_count'] + $decaySummary['high_count'];
        if ($urgentDecay > 0 && $this->authz->can($user, 'content.manage_others')) {
            $decayBanner = sprintf(
                '<div class="alert alert-warn" role="status"><span><strong>İçerik tazeliği:</strong> %d yazı güncellenmeyi bekliyor.</span><a href="%s/content-decay" class="btn btn-ghost btn-sm">Aç</a></div>',
                $urgentDecay,
                $adminPath,
            );
        }

        $rawWidgets = Event::apply('admin.dashboard.widgets', [], $user);
        $widgets = [];
        if (is_array($rawWidgets)) {
            foreach ($rawWidgets as $w) {
                if (is_array($w) && isset($w['title'], $w['html'])) {
                    $widgets[] = [
                        'title' => (string) $w['title'],
                        'html' => (string) $w['html'],
                    ];
                }
            }
        }

        return $this->view->page('Kontrol Paneli', 'dashboard', [
            'banners' => $integrityBanner . $schemaBanner . $mailBanner . $decayBanner,
            'widgets' => $widgets,
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'stats' => [
                'published' => $publishedPosts,
                'drafts' => $draftPosts,
                'pages' => $totalPages,
                'taxonomies' => $totalTaxonomies,
                'media' => $totalMedia,
                'pending_comments' => $pendingComments,
            ],
            'recent' => $recent,
            'drafts' => $drafts,
            'audits' => $isAdmin ? $recentAudits : [],
            'isAdmin' => $isAdmin,
            'canModerate' => $this->authz->can($user, 'content.manage_others'),
            'totpEnabled' => $user->totpEnabled,
            'system' => $system,
        ], $user, ['activeNav' => 'dashboard']);
    }
}
