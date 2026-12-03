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

        $baseUrl = $this->config->adminPath . '/seo';
        $csrf = $this->session->csrfToken;

        $llmsChecked = $this->seo->isLlmsTxtEnabled ? ' checked' : '';
        $mdChecked = $this->seo->isMarkdownEndpointEnabled ? ' checked' : '';
        $hiddenChecked = $this->seo->isHiddenFromSearch ? ' checked' : '';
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

        $logoChoices = [];
        foreach ($this->media->list(1, 50)['items'] as $m) {
            if ($m->isImage()) {
                $logoChoices[$m->id] = $m->filename;
            }
        }
        $ogCacheKb = number_format($ogStats['bytes'] / 1024, 1);
        $ogPreviewUrl = $baseUrl . '/og-preview.png?v=' . rawurlencode(substr(hash('sha256', implode('|', $ogSettings)), 0, 8));

        // Speculation Rules API (0ms Page Transitions) settings
        $spec = $this->speculation->settingsSummary();
        $specEnabledChecked = $spec['enabled'] ? ' checked' : '';
        $specModePrerender = $spec['mode'] === 'prerender' ? ' selected' : '';
        $specModePrefetch = $spec['mode'] === 'prefetch' ? ' selected' : '';
        $specModeBoth = $spec['mode'] === 'both' ? ' selected' : '';
        $specEagModerate = $spec['eagerness'] === 'moderate' ? ' selected' : '';
        $specEagConservative = $spec['eagerness'] === 'conservative' ? ' selected' : '';
        $specEagEager = $spec['eagerness'] === 'eager' ? ' selected' : '';
        $specPreviewJson = $this->speculation->renderJson(true);

        $brokenItems = $brokenReport['items'];
        $brokenCount = (int) ($brokenReport['broken_count'] ?? count($brokenItems));
        $brokenRows = [];
        foreach ($brokenItems as $item) {
            $statusCode = (int) ($item['status_code'] ?? 0);
            $brokenRows[] = [
                'url' => (string) ($item['url'] ?? ''),
                'status_label' => $statusCode > 0 ? 'HTTP ' . $statusCode : 'Ağ Hatası',
                'error' => trim((string) ($item['error'] ?? '')),
                'edit_url' => $this->config->adminPath . '/posts/' . (int) ($item['post_id'] ?? 0) . '/edit',
                'post_title' => (string) ($item['post_title'] ?? ''),
                'extra_posts' => (is_array($item['occurrences'] ?? null) ? count($item['occurrences']) : 1) - 1,
            ];
        }

        $ogEnabled = $this->modules === null || $this->modules->enabled('og_image');
        $speculationEnabled = $this->modules === null || $this->modules->enabled('speculation');

        $content = $this->view->template('seo/index', compact('baseUrl', 'brokenCount', 'brokenReport', 'brokenRows', 'csrf', 'hiddenChecked', 'indexNowKey', 'llmsChecked', 'logoChoices', 'ogLogoId', 'logs404', 'mdChecked', 'ogAccent', 'ogCacheKb', 'ogEnabled', 'ogEnabledChecked', 'ogModeAlwaysSel', 'ogModeFallbackSel', 'ogPreviewUrl', 'ogStats', 'ogThemeLightSel', 'ogThemeMidnightSel', 'ogThemeOceanSel', 'redirects', 'siteDesc', 'spec', 'specEagConservative', 'specEagEager', 'specEagModerate', 'specEnabledChecked', 'specModeBoth', 'specModePrefetch', 'specModePrerender', 'specPreviewJson', 'speculationEnabled'));

        return $this->view->render('SEO ve yönlendirmeler', $content, $user, [
            'activeNav' => 'seo',
        ]);
    }

    public function saveSettings(Request $request): Response
    {
        $llms = $request->input('llms_txt_enabled') ? '1' : '0';
        $md = $request->input('markdown_endpoint') ? '1' : '0';
        $hidden = $request->input('seo_hide_from_search') ? '1' : '0';
        $hiddenChanged = ($hidden === '1') !== $this->seo->isHiddenFromSearch;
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
            'seo_hide_from_search' => $hidden,
            'site_description' => mb_substr($siteDesc, 0, 320),
        ];
        if ($key !== '') {
            $pairs['indexnow_key'] = $key;
        }

        $this->seo->updateSettings($pairs);
        if ($hiddenChanged) {
            // Cached pages still carry the old robots meta.
            $this->cache->purgeAll();
        }

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'seo.settings', 'settings', null, [
            'llms_txt_enabled' => $llms === '1',
            'markdown_endpoint' => $md === '1',
            'hidden_from_search' => $hidden === '1',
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

    public function ogPreview(Request $request): Response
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
