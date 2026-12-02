<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Modules\ModuleRegistry;
use Core\Request;
use Core\Response;
use Core\SeoEngine;
use Core\Session;

/**
 * Genel site ayarları (/settings) ve modül yönetimi (/settings/modules).
 */
final class SettingsAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly SeoEngine $seo,
        private readonly ModuleRegistry $modules,
        private readonly Cache $cache,
    ) {
    }

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $settings = [
            'site_name' => $this->seo->setting('site_name', $this->config->appName),
            'site_description' => $this->seo->setting('site_description', ''),
            'site_url' => $this->seo->setting('site_url', $this->config->baseUrl ?: 'http://localhost'),
            'posts_per_page' => max(1, min(50, (int) $this->seo->setting('posts_per_page', '12'))),
            'comments_enabled' => $this->seo->setting('comments_enabled', '1') !== '0',
            'default_og_image' => $this->seo->setting('default_og_image', ''),
            'robots_txt_extra' => $this->seo->setting('robots_txt_extra', ''),
            'ads_txt' => $this->seo->setting('ads_txt', ''),
        ];

        $moduleList = $this->modules->all();
        if ($request->wantsJson) {
            return Response::json([
                'settings' => $settings,
                'modules' => $moduleList,
            ]);
        }

        return $this->view->page('Genel Ayarlar & Modüller', 'settings/index', [
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'settings' => $settings,
            'modules' => $moduleList,
        ], $user, [
            'activeNav' => 'settings',
            'pageLead' => 'Site başlığı, arşiv sayfalama, yorum durumu, robots.txt/ads.txt ve isteğe bağlı modülleri yönetin.',
        ]);
    }

    public function saveGeneral(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $adminBase = $this->config->adminPath;
        $siteName = trim((string) ($request->input('site_name') ?? ''));
        if ($siteName === '') {
            $siteName = $this->config->appName;
        }
        $siteDescription = trim((string) ($request->input('site_description') ?? ''));

        $rawSiteUrl = rtrim(trim((string) ($request->input('site_url') ?? '')), '/');
        if ($rawSiteUrl !== '' && (!preg_match('#^https?://#i', $rawSiteUrl) || filter_var($rawSiteUrl, FILTER_VALIDATE_URL) === false)) {
            $this->session->flash('error', 'Geçerli bir Site URL adresi girin (http:// veya https:// ile başlamalı).');
            return Response::redirect($adminBase . '/settings', HttpStatus::SEE_OTHER);
        }

        $postsPerPage = max(1, min(50, (int) ($request->input('posts_per_page') ?? 12)));
        $commentsEnabled = ((string) ($request->input('comments_enabled') ?? '')) === '1' ? '1' : '0';

        $defaultOgImage = trim((string) ($request->input('default_og_image') ?? ''));
        if ($defaultOgImage !== '' && !str_starts_with($defaultOgImage, '/') && filter_var($defaultOgImage, FILTER_VALIDATE_URL) === false) {
            $this->session->flash('error', 'Varsayılan OG görsel yolu https://... veya / ile başlayan yerel bir yol olmalıdır.');
            return Response::redirect($adminBase . '/settings', HttpStatus::SEE_OTHER);
        }
        if (str_starts_with($defaultOgImage, '//')) {
            $defaultOgImage = '';
        }

        $robotsExtra = trim((string) ($request->input('robots_txt_extra') ?? ''));
        $robotsExtra = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $robotsExtra);

        $adsTxt = trim((string) ($request->input('ads_txt') ?? ''));
        $adsTxt = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $adsTxt);

        $pairs = [
            'site_name' => mb_substr($siteName, 0, 120),
            'site_description' => mb_substr($siteDescription, 0, 320),
            'posts_per_page' => (string) $postsPerPage,
            'comments_enabled' => $commentsEnabled,
            'default_og_image' => mb_substr($defaultOgImage, 0, 500),
            'robots_txt_extra' => mb_substr($robotsExtra, 0, 4000),
            'ads_txt' => mb_substr($adsTxt, 0, 16000),
        ];
        if ($rawSiteUrl !== '') {
            $pairs['site_url'] = $rawSiteUrl;
        }

        $this->seo->updateSettings($pairs);
        $this->cache->purgeAll();
        $this->auth->recordAudit($user->id, 'settings.general_updated', 'settings', null, [
            'posts_per_page' => $postsPerPage,
            'comments_enabled' => $commentsEnabled === '1',
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'settings' => $pairs]);
        }

        $this->session->flash('success', 'Genel site ayarları kaydedildi.');
        return Response::redirect($adminBase . '/settings', HttpStatus::SEE_OTHER);
    }

    public function saveModules(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $adminBase = $this->config->adminPath;
        $submitted = $request->input('modules');
        if (!is_array($submitted)) {
            $submitted = [];
        }

        $updated = [];
        foreach ($this->modules->all() as $id => $info) {
            if (!$info['available'] || $info['config_locked']) {
                continue;
            }
            $newState = isset($submitted[$id]) && (string) $submitted[$id] === '1';
            if ($newState !== $info['enabled']) {
                $this->modules->setEnabled($id, $newState);
                $updated[$id] = $newState;
            }
        }

        if ($updated !== []) {
            $this->cache->purgeAll();
            $this->auth->recordAudit($user->id, 'settings.modules_updated', 'settings', null, [
                'changes' => $updated,
            ], $request->ip);
        }

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'updated' => $updated, 'modules' => $this->modules->all()]);
        }

        $this->session->flash('success', 'Modül tercihleri kaydedildi.');
        return Response::redirect($adminBase . '/settings', HttpStatus::SEE_OTHER);
    }
}
