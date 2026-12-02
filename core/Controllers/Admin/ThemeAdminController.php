<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\Request;
use Core\Response;
use Core\Session;
use Core\ThemeManager;

/**
 * Admin panel controller for discovering and activating Themes & Child-Themes.
 */
final class ThemeAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly ThemeManager $themes,
        private readonly Cache $cache,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $discovered = $this->themes->discover();
        $activeSlug = $this->themes->activeThemeSlug;

        if ($request->wantsJson) {
            $rows = [];
            foreach ($discovered as $slug => $m) {
                $item = $m->toArray();
                $item['active'] = $slug === $activeSlug;
                $rows[] = $item;
            }
            return Response::json(['themes' => $rows, 'active' => $activeSlug]);
        }

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/themes';
        $csrf = $this->session->csrfToken;

        $cards = '';
        foreach ($discovered as $slug => $manifest) {
            $isActive = $slug === $activeSlug;
            $badge = $isActive
                ? '<span class="badge badge-ok">Aktif Tema</span>'
                : ($manifest->isChild() ? '<span class="badge badge-neutral">Alt Tema (Child)</span>' : '<span class="badge badge-neutral">Ana Tema</span>');

            $parentInfo = $manifest->parent !== null
                ? '<div class="sub-path">Ebeveyn Tema: <code>' . $e($manifest->parent) . '</code></div>'
                : '';

            $action = $isActive
                ? '<span class="sub-path">Şu anda yayında</span>'
                : sprintf(
                    '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-primary btn-sm">Etkinleştir</button></form>',
                    $e($baseUrl . '/' . $slug . '/activate'),
                    $e($csrf),
                );

            $cards .= sprintf(
                '<article class="card stack-sm">'
                . '<div class="card-header"><h3 class="card-title">%s <span class="sub-path">v%s</span></h3>%s</div>'
                . '<p style="margin:0;color:var(--fg-muted);font-size:.88rem">%s</p>'
                . '%s'
                . '<div class="row-actions" style="justify-content:space-between;margin-top:.5rem"><span class="sub-path">themes/%s</span>%s</div>'
                . '</article>',
                $e($manifest->name),
                $e($manifest->version),
                $badge,
                $e($manifest->description),
                $parentInfo,
                $e($slug),
                $action,
            );
        }

        $appearance = $this->themes->appearance();
        $colorMode = $appearance['color_mode'];
        $colorModes = [
            'light' => 'Açık (önerilen)',
            'dark' => 'Koyu',
            'auto' => 'Otomatik — ziyaretçinin cihaz ayarına uyar',
        ];
        $footerLinksText = implode("\n", array_map(
            static fn(array $l): string => $l['label'] . ' | ' . $l['href'],
            $appearance['footer_links'],
        ));
        $content = $this->view->template('themes/index', compact('appearance', 'cards', 'discovered', 'colorMode', 'colorModes', 'footerLinksText', 'baseUrl', 'csrf'));

        return $this->view->render('Temalar', $content, $user, [
            'activeNav' => 'themes',
        ]);
    }

    public function activate(Request $request): Response
    {
        $slug = (string) $request->routeParam('slug', '');
        $result = $this->themes->activate($slug);

        if ($result['ok']) {
            $this->cache->purgeAll();
            $user = $this->auth->user();
            $this->auth->recordAudit($user?->id, 'theme.activate', 'theme', null, ['slug' => $slug], $request->ip);

            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'active_theme' => $slug]);
            }

            $this->session->flash('success', sprintf('"%s" teması etkinleştirildi ve sayfa önbelleği temizlendi.', $slug));
        } else {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $result['error'] ?? 'Hata'], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', (string) ($result['error'] ?? 'Tema etkinleştirilemedi.'));
        }

        return Response::redirect($this->config->adminPath . '/themes', HttpStatus::SEE_OTHER);
    }

    public function saveAppearance(Request $request): Response
    {
        $res = $this->themes->saveAppearance($request->allInput());
        if (!$res['ok']) {
            $err = (string) ($res['error'] ?? 'Geçersiz görünüm ayarı.');
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $err], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $err);

            return Response::redirect($this->config->adminPath . '/themes', HttpStatus::SEE_OTHER);
        }

        $this->cache->purgeAll();
        $user = $this->auth->user();
        $appearance = $this->themes->appearance();
        $this->auth->recordAudit($user?->id, 'theme.appearance', 'settings', null, [
            'color_mode' => $appearance['color_mode'],
            'has_logo' => $appearance['logo_url'] !== '',
            'accent_color' => $appearance['accent_color'],
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'color_mode' => $appearance['color_mode'], 'appearance' => $appearance]);
        }
        $this->session->flash('success', 'Tema görünüm ayarları kaydedildi ve sayfa önbelleği temizlendi.');

        return Response::redirect($this->config->adminPath . '/themes', HttpStatus::SEE_OTHER);
    }
}
