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
use Core\Themes\SiteMenu;
use InvalidArgumentException;

/**
 * Admin editor for the site's primary navigation menu.
 */
final class MenuAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly SiteMenu $menu,
        private readonly Cache $cache,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $items = $this->menu->items();
        if ($request->wantsJson) {
            return Response::json(['items' => $items]);
        }

        $locales = $this->locales();
        $padded = array_merge($items, array_fill(0, max(3, 6 - count($items)), ['label' => '', 'url' => '', 'lang' => '']));
        $rows = array_slice($padded, 0, SiteMenu::MAX_ITEMS);

        $csrf = $this->session->csrfToken;
        $action = $this->config->adminPath . '/menus';
        $content = $this->view->template('menus/index', compact('action', 'csrf', 'items', 'locales', 'rows'));

        return $this->view->render('Menü', $content, $user, ['activeNav' => 'menus']);
    }

    public function save(Request $request): Response
    {
        $user = $this->auth->user();
        $raw = $request->input('items');
        $rows = is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];

        try {
            $this->menu->save($rows, $this->locales());
        } catch (InvalidArgumentException $ex) {
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $ex->getMessage()], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', $ex->getMessage());

            return Response::redirect($this->config->adminPath . '/menus', HttpStatus::SEE_OTHER);
        }

        // Every public page renders the menu.
        $this->cache->purgeAll();
        $this->auth->recordAudit($user?->id, 'menu.update', 'menu', null, ['items' => count($this->menu->items())], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'items' => $this->menu->items()]);
        }
        $this->session->flash('success', 'Menü kaydedildi.');

        return Response::redirect($this->config->adminPath . '/menus', HttpStatus::SEE_OTHER);
    }

    /**
     * @return list<string>
     */
    private function locales(): array
    {
        $locales = array_values(array_filter($this->config->array('app.locales', ['tr', 'en']), 'is_string'));

        return $locales !== [] ? $locales : ['tr'];
    }
}
