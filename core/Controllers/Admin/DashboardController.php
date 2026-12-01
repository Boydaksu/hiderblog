<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Content\ContentDecayRadar;
use Core\Database;
use Core\Database\SqliteManager;
use Core\Enums\DatabaseDriver;
use Core\Enums\HttpStatus;
use Core\MaintenanceMode;
use Core\Database\SchemaUpdater;
use Core\Modules\ModuleRegistry;
use Core\Performance\SpeculationRules;
use Core\Request;
use Core\Response;
use Core\Security;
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
        private readonly ?ModuleRegistry $modules = null,
        private readonly ?SchemaUpdater $schema = null,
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

        $postsRows = '';
        if ($recentPosts === []) {
            $postsRows = '<div class="empty-state">Henüz içerik bulunmuyor. İlk yazınızı hemen oluşturabilirsiniz.</div>';
        } else {
            $rowsHtml = '';
            foreach ($recentPosts as $post) {
                $status = (string) ($post['status'] ?? 'draft');
                $badgeClass = match ($status) {
                    'published' => 'badge-ok',
                    'scheduled' => 'badge-warn',
                    'trash' => 'badge-err',
                    default => 'badge-neutral',
                };
                $segment = ((string) ($post['type'] ?? 'post')) === 'page' ? 'pages' : 'posts';
                $editHref = $this->config->adminPath . '/' . $segment . '/' . (int) $post['id'] . '/edit';
                $rowsHtml .= sprintf(
                    '<tr><td><a href="%s"><strong>%s</strong></a><div style="font-size:.78rem;color:var(--fg-muted)">/%s/%s</div></td><td><span class="badge %s">%s</span></td><td>%s</td></tr>',
                    $e($editHref),
                    $e((string) ($post['title'] ?? '')),
                    $e((string) ($post['lang'] ?? 'tr')),
                    $e((string) ($post['slug'] ?? '')),
                    $badgeClass,
                    $e($status),
                    $e((string) ($post['updated_at'] ?? '')),
                );
            }
            $postsRows = '<div class="table-wrap"><table><thead><tr><th>Başlık</th><th>Durum</th><th>Güncelleme</th></tr></thead><tbody>' . $rowsHtml . '</tbody></table></div>';
        }

        $auditRows = '';
        if ($recentAudits === []) {
            $auditRows = '<div class="empty-state">Henüz güvenlik günlüğü kaydı yok.</div>';
        } else {
            $rowsHtml = '';
            foreach ($recentAudits as $log) {
                $action = (string) ($log['action'] ?? '');
                $badgeClass = str_contains($action, 'failed') ? 'badge-err' : 'badge-ok';
                $rowsHtml .= sprintf(
                    '<tr><td><span class="badge %s">%s</span></td><td><code>%s</code></td><td>%s</td></tr>',
                    $badgeClass,
                    $e($action),
                    $e((string) ($log['ip_address'] ?? '')),
                    $e((string) ($log['created_at'] ?? '')),
                );
            }
            $auditRows = '<div class="table-wrap"><table><thead><tr><th>Olay</th><th>IP</th><th>Tarih (UTC)</th></tr></thead><tbody>' . $rowsHtml . '</tbody></table></div>';
        }

        $dbDriver = $e(strtoupper($this->db->driver->value));
        $dbVersion = $e($this->db->serverVersion());
        $dbHealthBadge = '';
        if ($this->db->driver === DatabaseDriver::SQLITE) {
            $sq = $this->sqlite->health();
            $jm = strtoupper((string) ($sq['journal_mode'] ?? 'unknown'));
            $badgeCls = !empty($sq['is_wal']) ? 'badge-ok' : 'badge-warn';
            $dbHealthBadge = sprintf(
                ' <a href="%s/database" class="badge %s">%s &bull; %s</a>',
                $e($this->config->adminPath),
                $badgeCls,
                $e($jm),
                $e((string) ($sq['db_size_human'] ?? '0 B')),
            );
        }
        $adminPath = $e($this->config->adminPath);
        $locale = $e($this->config->defaultLocale);
        $totpBadge = $user->totpEnabled
            ? '<span class="badge badge-ok">2FA Aktif</span>'
            : '<a href="' . $adminPath . '/security" class="badge badge-warn">2FA Kurulumu</a>';
        $specBadge = ($this->modules?->enabled('speculation') ?? true) === false ? '' : ($this->speculation->isEnabled
            ? '<a href="' . $adminPath . '/seo" class="badge badge-ok">0ms Speculation: ' . $e($this->speculation->mode . ' / ' . $this->speculation->eagerness) . '</a>'
            : '<a href="' . $adminPath . '/seo" class="badge badge-neutral">0ms Speculation: Kapalı</a>');
        $maintBadge = $this->maintenance->isEnabled
            ? '<a href="' . $adminPath . '/maintenance" class="badge badge-warn">Bakım Modu (503)</a>'
            : '<a href="' . $adminPath . '/maintenance" class="badge badge-ok">Yayında (200)</a>';
        $cacheStats = $this->cache->stats();
        $cacheKb = number_format($cacheStats['total_bytes'] / 1024, 1);
        $csrfToken = $e($this->session->csrfToken);

        $integrity = $this->security->verifyIntegrity(autoInitIfMissing: true);
        $integrityBanner = '';
        if ($integrity['status'] === 'alert') {
            $changedCount = count($integrity['modified']) + count($integrity['added']) + count($integrity['removed']);
            $integrityBanner = sprintf(
                '<div class="alert alert-err" role="alert"><span><strong>GÜVENLİK ALARMI:</strong> core/ dizininde %d adet beklenmeyen dosya değişikliği tespit edildi!</span><a href="%s/security" class="btn btn-danger-ghost btn-sm">İncele</a></div>',
                $changedCount,
                $adminPath,
            );
        }

        $schemaBanner = '';
        if ($this->schema !== null && $user->role->canManageSettings()) {
            $schemaStatus = $this->schema->status();
            if ($schemaStatus['pending'] !== [] || $schemaStatus['problems'] !== []) {
                $schemaBanner = sprintf(
                    '<div class="alert alert-warn" role="status"><span><strong>Veritabanı güncellemesi bekliyor:</strong> %d migration uygulanmadı. <a href="%s">Veritabanı sayfasından</a> yedek alıp güncelleyin.</span></div>',
                    count($schemaStatus['pending']),
                    $adminPath . '/database#schema-migrations', // $adminPath zaten escape edilmiş
                );
            }
        }

        $decayBanner = '';
        $decayOn = $this->modules?->enabled('decay') ?? true;
        $decaySummary = $decayOn ? $this->decay->scan(['limit' => 5])['summary'] : ['critical_count' => 0, 'high_count' => 0];
        $urgentDecay = $decaySummary['critical_count'] + $decaySummary['high_count'];
        if ($urgentDecay > 0 && $user->role->canPublish()) {
            $decayBanner = sprintf(
                '<div class="alert alert-warn" role="status"><span><strong>İçerik Tazeliği Radarı:</strong> %d yazıda güncelleme gereksinimi veya trafik düşüşü tespit edildi (%d kritik, %d yüksek risk).</span><a href="%s/content-decay" class="btn btn-ghost btn-sm">Radarı Aç</a></div>',
                $urgentDecay,
                $decaySummary['critical_count'],
                $decaySummary['high_count'],
                $adminPath,
            );
        }

        $content = <<<HTML
{$integrityBanner}
{$schemaBanner}
{$decayBanner}
<section class="stats-grid" aria-label="Özet İstatistikler">
<div class="stat-card">
<span class="stat-label">Yayındaki Yazılar</span>
<span class="stat-value">{$publishedPosts}</span>
<span class="stat-sub">{$draftPosts} taslak</span>
</div>
<div class="stat-card">
<span class="stat-label">Sayfalar</span>
<span class="stat-value">{$totalPages}</span>
<span class="stat-sub">{$totalTaxonomies} kategori / etiket</span>
</div>
<div class="stat-card">
<span class="stat-label">Medya Dosyaları</span>
<span class="stat-value">{$totalMedia}</span>
<span class="stat-sub">WebP / AVIF hazır</span>
</div>
<div class="stat-card">
<span class="stat-label">Bekleyen Yorumlar</span>
<span class="stat-value">{$pendingComments}</span>
<span class="stat-sub">Moderasyon kuyruğu</span>
</div>
</section>

<section class="grid-2">
<article class="card">
<div class="card-header">
<h2 class="card-title">Son İçerikler</h2>
<a href="{$adminPath}/posts/create" class="btn btn-primary btn-sm">+ Yeni Yazı</a>
</div>
{$postsRows}
</article>

<article class="card">
<div class="card-header">
<h2 class="card-title">Güvenlik &amp; Denetim Günlüğü</h2>
<div class="row-actions">
{$totpBadge}
<a href="{$adminPath}/audit-logs" class="btn btn-ghost btn-sm">Tüm Kayıtlar</a>
</div>
</div>
{$auditRows}
</article>
</section>

<section class="card">
<div class="card-header">
<h2 class="card-title">Sistem Sağlığı &amp; Önbellek</h2>
<div class="row-actions">
{$maintBadge}
{$specBadge}
<span class="badge badge-ok">LSCache Hazır</span>
<form method="post" action="{$adminPath}/cache/purge" style="margin:0">
<input type="hidden" name="_csrf" value="{$csrfToken}">
<button type="submit" class="btn btn-ghost btn-sm">Önbelleği Temizle ({$cacheStats['page_count']} sayfa / {$cacheKb} KB)</button>
</form>
</div>
</div>
<div class="table-wrap">
<table>
<tbody>
<tr><th>PHP Sürümü</th><td>{$e(PHP_VERSION)}</td><th>Veritabanı</th><td>{$dbDriver} {$dbVersion}{$dbHealthBadge}</td></tr>
<tr><th>Gizli Admin Yolu</th><td><code>{$adminPath}</code></td><th>Varsayılan Dil</th><td><code>{$locale}</code></td></tr>
<tr><th>Oturum Güvenliği</th><td><code>HttpOnly + SameSite=Strict</code></td><th>Son Giriş</th><td>{$e($user->lastLoginAt ?? 'İlk oturum')}</td></tr>
</tbody>
</table>
</div>
</section>
HTML;

        return $this->view->render('Kontrol Paneli', $content, $user, [
            'activeNav' => 'dashboard',
        ]);
    }
}
