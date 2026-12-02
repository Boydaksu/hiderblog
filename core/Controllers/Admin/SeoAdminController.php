<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Media\OgImageGenerator;
use Core\MediaEngine;
use Core\Modules\ModuleRegistry;
use Core\Performance\SpeculationRules;
use Core\Request;
use Core\Response;
use Core\Security\SafetyDisabledException;
use Core\Security\SafetyFlags;
use Core\Seo\BrokenLinkChecker;
use Core\SeoEngine;
use Core\Session;
use InvalidArgumentException;

/**
 * Admin panel controller for 2026 SEO/GEO settings, Dynamic 1200x630 OG Image Generator,
 * 301/410 Redirect Manager, 404 Hunter, Broken External Link Hunter, and Smart Internal Linking Assistant.
 */
final class SeoAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly SeoEngine $seo,
        private readonly OgImageGenerator $og,
        private readonly MediaEngine $media,
        private readonly SpeculationRules $speculation,
        private readonly BrokenLinkChecker $brokenLinks,
        private readonly Cache $cache,
        private readonly ?ModuleRegistry $modules = null,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $redirects = $this->seo->listRedirects();
        $logs404 = $this->seo->list404Logs();
        $brokenReport = $this->brokenLinks->latestReport();

        if ($request->wantsJson) {
            return Response::json([
                'settings' => [
                    'llms_txt_enabled' => $this->seo->isLlmsTxtEnabled,
                    'markdown_endpoint' => $this->seo->isMarkdownEndpointEnabled,
                    'indexnow_key' => $this->seo->indexNowKey,
                ],
                'speculation' => $this->speculation->settingsSummary(),
                'redirects' => $redirects,
                'logs_404' => $logs404,
                'broken_links' => $brokenReport,
            ]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/seo';
        $csrf = $this->session->csrfToken;

        $llmsChecked = $this->seo->isLlmsTxtEnabled ? ' checked' : '';
        $mdChecked = $this->seo->isMarkdownEndpointEnabled ? ' checked' : '';
        $indexNowKey = $this->seo->indexNowKey;
        $siteDesc = $this->seo->setting('site_description', '');

        // Dynamic OG (1200x630) settings & media logo choices
        $ogSettings = $this->og->settingsSummary();
        $ogStats = $this->og->stats();
        $ogEnabledChecked = $ogSettings['og_enabled'] ? ' checked' : '';
        $ogModeFallbackSel = $ogSettings['og_mode'] === OgImageGenerator::MODE_FALLBACK ? ' selected' : '';
        $ogModeAlwaysSel = $ogSettings['og_mode'] === OgImageGenerator::MODE_ALWAYS ? ' selected' : '';
        $ogThemeMidnightSel = $ogSettings['og_theme'] === 'midnight' ? ' selected' : '';
        $ogThemeOceanSel = $ogSettings['og_theme'] === 'ocean' ? ' selected' : '';
        $ogThemeLightSel = $ogSettings['og_theme'] === 'light' ? ' selected' : '';
        $ogAccent = $ogSettings['og_accent_color'];
        $ogLogoId = $ogSettings['og_logo_media_id'];

        $logoOptions = '<option value="0">Varsayılan Site Monogramı</option>';
        foreach ($this->media->list(1, 50)['items'] as $m) {
            if (!$m->isImage()) {
                continue;
            }
            $sel = $ogLogoId === $m->id ? ' selected' : '';
            $logoOptions .= '<option value="' . $m->id . '"' . $sel . '>' . $e($m->filename) . '</option>';
        }
        $ogCacheKb = number_format($ogStats['bytes'] / 1024, 1);
        $ogPreviewUrl = $baseUrl . '/og-preview.png?v=' . rawurlencode(substr(hash('sha256', implode('|', $ogSettings)), 0, 8));

        // Speculation Rules API (0ms Page Transitions) settings
        $spec = $this->speculation->settingsSummary();
        $specEnabledChecked = $spec['enabled'] ? ' checked' : '';
        $specBadge = $spec['enabled']
            ? '<span class="badge badge-ok">Aktif (' . $e($spec['mode'] . ' / ' . $spec['eagerness']) . ')</span>'
            : '<span class="badge badge-neutral">Kapalı</span>';
        $specModePrerender = $spec['mode'] === 'prerender' ? ' selected' : '';
        $specModePrefetch = $spec['mode'] === 'prefetch' ? ' selected' : '';
        $specModeBoth = $spec['mode'] === 'both' ? ' selected' : '';
        $specEagModerate = $spec['eagerness'] === 'moderate' ? ' selected' : '';
        $specEagConservative = $spec['eagerness'] === 'conservative' ? ' selected' : '';
        $specEagEager = $spec['eagerness'] === 'eager' ? ' selected' : '';
        $specPreviewJson = $this->speculation->renderJson(true);

        $redirectRows = '';
        if ($redirects === []) {
            $redirectRows = '<div class="empty-state">Henüz tanımlı 301/410 yönlendirme yok. Yayınlanmış bir yazının slug\'ı değiştiğinde otomatik 301 oluşturulur.</div>';
        } else {
            $tr = '';
            foreach ($redirects as $r) {
                $id = (int) $r['id'];
                $code = (int) $r['status_code'];
                $badgeCls = $code === 410 ? 'badge-err' : 'badge-ok';
                $tr .= sprintf(
                    '<tr><td><code>%s</code></td><td>%s</td><td><span class="badge %s">%d</span></td><td>%d</td><td><form method="post" action="%s" style="margin:0" data-confirm="Bu yönlendirmeyi silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form></td></tr>',
                    $e((string) $r['source_path']),
                    $r['target_url'] !== null ? '<code>' . $e((string) $r['target_url']) . '</code>' : '<span class="sub-path">Kalıcı Kaldırıldı</span>',
                    $badgeCls,
                    $code,
                    (int) ($r['hits'] ?? 0),
                    $e($baseUrl . '/redirects/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $redirectRows = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Kaynak Yol</th><th>Hedef URL</th><th>Kod</th><th>Hit</th><th>İşlem</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        $logs404Rows = '';
        if ($logs404 === []) {
            $logs404Rows = '<div class="empty-state">404 Avcısı temiz! Henüz kaydedilmiş kırık URL yok.</div>';
        } else {
            $tr = '';
            foreach ($logs404 as $log) {
                $id = (int) $log['id'];
                $tr .= sprintf(
                    '<tr><td><code>%s</code><div class="sub-path">%s</div></td><td><strong>%d</strong></td><td>%s</td><td>'
                    . '<form method="post" action="%s" class="row-actions" style="margin:0">'
                    . '<input type="hidden" name="_csrf" value="%s">'
                    . '<input type="text" name="target_url" placeholder="/tr/hedef-yazi" style="width:170px;padding:.3rem .5rem;font-size:.82rem">'
                    . '<button type="submit" class="btn btn-primary btn-sm">301 Yap</button>'
                    . '</form>'
                    . '</td><td>'
                    . '<form method="post" action="%s" style="margin:0" data-confirm="Bu 404 kaydını silmek istediğinize emin misiniz?"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Sil</button></form>'
                    . '</td></tr>',
                    $e((string) $log['path']),
                    $e((string) ($log['referrer'] ?? 'Doğrudan')),
                    (int) ($log['hits'] ?? 0),
                    $e((string) ($log['last_seen_at'] ?? '')),
                    $e($baseUrl . '/404/' . $id . '/redirect'),
                    $e($csrf),
                    $e($baseUrl . '/404/' . $id . '/delete'),
                    $e($csrf),
                );
            }
            $logs404Rows = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Kırık Yol / Referrer</th><th>Hit</th><th>Son Görülme</th><th>Hızlı 301 Dönüştür</th><th>Sil</th></tr></thead><tbody>' . $tr . '</tbody></table></div>';
        }

        $brokenItems = $brokenReport['items'];
        $brokenCount = (int) ($brokenReport['broken_count'] ?? count($brokenItems));
        $brokenBadge = $brokenReport['scanned_at'] === null
            ? '<span class="badge badge-info">Henüz taranmadı</span>'
            : ($brokenCount > 0
                ? '<span class="badge badge-danger">' . $brokenCount . ' kırık link</span>'
                : '<span class="badge badge-success">Tüm linkler sağlıklı</span>');

        $brokenMeta = $brokenReport['scanned_at'] !== null
            ? sprintf(
                'Son tarama: %s — %d yazı, %d/%d benzersiz dış URL denetlendi.',
                $e((string) $brokenReport['scanned_at']),
                (int) $brokenReport['posts_scanned'],
                (int) $brokenReport['unique_urls_checked'],
                (int) $brokenReport['unique_urls_total'],
            )
            : 'Yayımlanmış yazılardaki dış bağlantılar HTTP HEAD / Range GET ile taranır (yerel/özel ağ adresleri hariç tutulur).';

        $brokenRows = '<p class="empty-state">Kırık dış bağlantı tespit edilmedi.</p>';
        if ($brokenItems !== []) {
            $bTr = '';
            foreach ($brokenItems as $item) {
                $url = (string) ($item['url'] ?? '');
                $statusCode = (int) ($item['status_code'] ?? 0);
                $statusLabel = $statusCode > 0 ? 'HTTP ' . $statusCode : 'Ağ Hatası';
                $err = trim((string) ($item['error'] ?? ''));
                $postId = (int) ($item['post_id'] ?? 0);
                $postTitle = (string) ($item['post_title'] ?? '');
                $occCount = is_array($item['occurrences'] ?? null) ? count($item['occurrences']) : 1;

                $bTr .= sprintf(
                    '<tr>'
                    . '<td><code style="word-break:break-all">%s</code>%s</td>'
                    . '<td><span class="badge badge-danger">%s</span></td>'
                    . '<td><a href="%s">%s</a>%s</td>'
                    . '<td><form method="post" action="%s" class="inline-form" style="margin:0"><input type="hidden" name="_csrf" value="%s"><input type="hidden" name="post_id" value="%d"><input type="hidden" name="old_url" value="%s"><input type="url" name="new_url" placeholder="https://yeni-adres..." required style="min-width:190px"><button type="submit" class="btn btn-primary btn-sm">Güncelle</button></form></td>'
                    . '<td><form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><input type="hidden" name="url" value="%s"><button type="submit" class="btn btn-ghost btn-sm">Yoksay</button></form></td>'
                    . '</tr>',
                    $e($url),
                    $err !== '' ? '<div class="muted" style="font-size:.76rem">' . $e($err) . '</div>' : '',
                    $e($statusLabel),
                    $e($this->config->adminPath . '/posts/' . $postId . '/edit'),
                    $e($postTitle),
                    $occCount > 1 ? ' <span class="muted">(+' . ($occCount - 1) . ' yazı)</span>' : '',
                    $e($baseUrl . '/broken-links/replace'),
                    $e($csrf),
                    0,
                    $e($url),
                    $e($baseUrl . '/broken-links/dismiss'),
                    $e($csrf),
                    $e($url),
                );
            }
            $brokenRows = '<div class="table-wrap"><table class="table-cards"><thead><tr><th>Kırık Dış URL</th><th>Durum</th><th>Bulunduğu Yazı</th><th>URL Değiştir</th><th>Yoksay</th></tr></thead><tbody>' . $bTr . '</tbody></table></div>';
        }

        $ogEnabled = $this->modules === null || $this->modules->enabled('og_image');
        $speculationEnabled = $this->modules === null || $this->modules->enabled('speculation');

        $content = $this->view->template('seo/index', compact('baseUrl', 'brokenBadge', 'brokenCount', 'brokenMeta', 'brokenRows', 'csrf', 'indexNowKey', 'llmsChecked', 'logoOptions', 'logs404', 'logs404Rows', 'mdChecked', 'ogAccent', 'ogCacheKb', 'ogEnabled', 'ogEnabledChecked', 'ogModeAlwaysSel', 'ogModeFallbackSel', 'ogPreviewUrl', 'ogStats', 'ogThemeLightSel', 'ogThemeMidnightSel', 'ogThemeOceanSel', 'redirectRows', 'redirects', 'siteDesc', 'spec', 'specBadge', 'specEagConservative', 'specEagEager', 'specEagModerate', 'specEnabledChecked', 'specModeBoth', 'specModePrefetch', 'specModePrerender', 'specPreviewJson', 'speculationEnabled'));

        return $this->view->render('SEO & GEO Motoru', $content, $user, [
            'activeNav' => 'seo',
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        $llms = $request->input('llms_txt_enabled') ? '1' : '0';
        $md = $request->input('markdown_endpoint') ? '1' : '0';
        $siteDesc = trim((string) ($request->input('site_description') ?? ''));
        $key = trim((string) ($request->input('indexnow_key') ?? ''));

        if ($key !== '' && preg_match('/^[a-fA-F0-9]{16,64}$/', $key) !== 1) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => 'IndexNow anahtarı 16-64 karakter hex olmalıdır.'], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', 'IndexNow anahtarı 16-64 karakter hex olmalıdır.');
            return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
        }

        $pairs = [
            'llms_txt_enabled' => $llms,
            'markdown_endpoint' => $md,
            'site_description' => mb_substr($siteDesc, 0, 320),
        ];
        if ($key !== '') {
            $pairs['indexnow_key'] = $key;
        }

        $this->seo->updateSettings($pairs);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'seo.settings', 'settings', null, [
            'llms_txt_enabled' => $llms === '1',
            'markdown_endpoint' => $md === '1',
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true]);
        }

        $this->session->flash('success', 'SEO & GEO ayarları kaydedildi.');

        return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
    }

    public function storeRedirect(Request $request): Response
    {
        $source = (string) ($request->input('source_path') ?? '');
        $target = (string) ($request->input('target_url') ?? '');
        $code = (int) ($request->input('status_code') ?? 301);

        try {
            $id = $this->seo->createRedirect($source, $target, $code);
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'seo.redirect_create', 'redirect', $id, [
                'source' => $source,
                'target' => $target,
                'status_code' => $code,
            ], $request->ip);
            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'id' => $id], HttpStatus::CREATED);
            }
            $this->session->flash('success', 'Yönlendirme kuralı eklendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
    }

    public function deleteRedirect(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $this->seo->deleteRedirect($id);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'seo.redirect_delete', 'redirect', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', 'Yönlendirme silindi.');

        return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
    }

    public function convert404(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $target = (string) ($request->input('target_url') ?? '');
        $code = (int) ($request->input('status_code') ?? 301);

        try {
            $redirectId = $this->seo->convert404ToRedirect($id, $target, $code);
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'seo.404_convert', 'redirect', $redirectId, [
                'log_id' => $id,
                'target' => $target,
                'status_code' => $code,
            ], $request->ip);
            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'redirect_id' => $redirectId], HttpStatus::CREATED);
            }
            $this->session->flash('success', '404 kaydı kalıcı yönlendirmeye dönüştürüldü.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
    }

    public function delete404(Request $request): Response
    {
        $id = (int) $request->routeParam('id', 0);
        $this->seo->delete404Log($id);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'seo.404_delete', 'error_404', $id, [], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'deleted' => $id]);
        }

        $this->session->flash('success', '404 kaydı silindi.');

        return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
    }

    public function saveOgSettings(Request $request): Response
    {
        try {
            $this->og->saveSettings($request->allInput());
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'seo.og_settings', 'settings', null, $this->og->settingsSummary(), $request->ip);
            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'settings' => $this->og->settingsSummary()]);
            }
            $this->session->flash('success', 'Dinamik OG görsel ayarları kaydedildi ve OG önbelleği yenilendi.');
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
    }

    public function purgeOgCache(Request $request): Response
    {
        $removed = $this->og->purgeAll();
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'seo.og_purge', 'cache', null, ['removed' => $removed], $request->ip);
        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'removed' => $removed]);
        }

        $this->session->flash('success', sprintf('%d adet önbellekli OG görseli temizlendi.', $removed));

        return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
    }

    public function ogPreview(): Response
    {
        $generated = $this->og->generatePreview();

        return (new Response($generated['bytes'], HttpStatus::OK, [
            'Content-Type' => 'image/png',
        ]))->withNoCache();
    }

    public function saveSpeculationSettings(Request $request): Response
    {
        $this->speculation->saveSettings($request->allInput());
        $this->cache->purgeAll();

        $user = $this->auth->user();
        $summary = $this->speculation->settingsSummary();
        $this->auth->recordAudit($user?->id, 'seo.speculation_settings', 'settings', null, $summary, $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'speculation' => $summary]);
        }

        $this->session->flash('success', 'Speculation Rules (0ms Sayfa Geçişi) ayarları kaydedildi ve sayfa önbelleği yenilendi.');

        return Response::redirect($this->config->adminPath . '/seo', HttpStatus::SEE_OTHER);
    }

    /**
     * Smart Internal Linking Assistant JSON endpoint used inside the Post Editor.
     */
    public function suggestInternalLinks(Request $request): Response
    {
        $title = (string) ($request->input('title') ?? '');
        $content = (string) ($request->input('content') ?? '');
        $lang = (string) ($request->input('lang') ?? $this->config->defaultLocale);
        $excludeId = (int) ($request->input('post_id') ?? 0);

        $suggestions = $this->seo->suggestInternalLinks(
            draftText: $title . "\n" . $content,
            lang: $lang,
            excludePostId: $excludeId > 0 ? $excludeId : null,
            limit: 6,
        );

        return Response::json([
            'ok' => true,
            'suggestions' => $suggestions,
        ]);
    }

    public function scanBrokenLinks(Request $request): Response
    {
        $limit = max(1, min(100, (int) ($request->input('limit') ?? 30)));
        try {
            $report = $this->brokenLinks->scanBatch($limit);
        } catch (SafetyDisabledException) {
            return SafetyFlags::fromConfig($this->config)->blockedResponse(
                SafetyFlags::ALLOW_OUTBOUND_HTTP,
                $request->wantsJson,
                'Kırık dış bağlantı taraması geçici olarak duraklatıldı.',
            );
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'seo.broken_links_scan', 'settings', null, [
            'checked' => $report['unique_urls_checked'],
            'broken' => $report['broken_count'],
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'report' => $report]);
        }

        $this->session->flash(
            $report['broken_count'] > 0 ? 'warning' : 'success',
            sprintf('%d dış URL tarandı; %d kırık bağlantı bulundu.', $report['unique_urls_checked'], $report['broken_count']),
        );

        return Response::redirect($this->config->adminPath . '/seo#broken-links', HttpStatus::SEE_OTHER);
    }

    public function replaceBrokenLink(Request $request): Response
    {
        $postId = (int) ($request->input('post_id') ?? 0);
        $oldUrl = (string) ($request->input('old_url') ?? '');
        $newUrl = (string) ($request->input('new_url') ?? '');

        try {
            $updated = $this->brokenLinks->replaceUrl($postId, $oldUrl, $newUrl);
            if ($updated > 0) {
                $this->cache->purgeAll();
            }

            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'seo.broken_link_replace', 'post', $postId > 0 ? $postId : null, [
                'old_url' => $oldUrl,
                'new_url' => $newUrl,
                'updated_posts' => $updated,
            ], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'updated_posts' => $updated]);
            }

            $this->session->flash(
                $updated > 0 ? 'success' : 'info',
                $updated > 0
                    ? sprintf('%d yazıda kırık URL güncellendi ve önbellek temizlendi.', $updated)
                    : 'Eşleşen yazı bulunamadı.',
            );
        } catch (InvalidArgumentException $e) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $e->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $e->getMessage());
        }

        return Response::redirect($this->config->adminPath . '/seo#broken-links', HttpStatus::SEE_OTHER);
    }

    public function dismissBrokenLink(Request $request): Response
    {
        $url = (string) ($request->input('url') ?? '');
        $this->brokenLinks->dismissUrl($url);

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'seo.broken_link_dismiss', 'settings', null, [
            'url' => $url,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true]);
        }

        $this->session->flash('info', 'Bağlantı kırık link taramalarından hariç tutuldu.');

        return Response::redirect($this->config->adminPath . '/seo#broken-links', HttpStatus::SEE_OTHER);
    }
}
