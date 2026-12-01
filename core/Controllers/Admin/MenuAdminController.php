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

        $e = static fn(string $v): string => Response::escape($v);
        $locales = $this->locales();
        $rows = '';
        $padded = array_merge($items, array_fill(0, max(3, 6 - count($items)), ['label' => '', 'url' => '', 'lang' => '']));
        foreach (array_slice($padded, 0, SiteMenu::MAX_ITEMS) as $i => $item) {
            $langOptions = '<option value="">Tüm diller</option>';
            foreach ($locales as $loc) {
                $langOptions .= '<option value="' . $e($loc) . '"' . ($item['lang'] === $loc ? ' selected' : '') . '>' . $e(strtoupper($loc)) . '</option>';
            }
            $rows .= sprintf(
                '<tr><td>%d</td>'
                . '<td><input name="items[%d][label]" value="%s" maxlength="60" aria-label="Ad %d"></td>'
                . '<td><input name="items[%d][url]" value="%s" placeholder="/tr/category/php veya https://…" aria-label="Bağlantı %d"></td>'
                . '<td><select name="items[%d][lang]" aria-label="Dil %d">%s</select></td></tr>',
                $i + 1,
                $i, $e($item['label']), $i + 1,
                $i, $e($item['url']), $i + 1,
                $i, $i + 1, $langOptions,
            );
        }

        $csrf = $this->session->csrfToken;
        $action = $this->config->adminPath . '/menus';
        $content = <<<HTML
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Ana Menü</h2>
<span class="badge badge-neutral">{$e((string) count($items))} öğe</span>
</div>
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Sitenin üst menüsünde görünen bağlantılar, yukarıdan aşağıya sırayla gösterilir. Menü boşsa ilk 6 kategori otomatik gösterilir. Bir satırı silmek için adını ve bağlantısını boşaltın.</p>
<form method="post" action="{$e($action)}" class="stack-md">
<input type="hidden" name="_csrf" value="{$e($csrf)}">
<div class="table-wrap"><table>
<thead><tr><th>#</th><th>Ad</th><th>Bağlantı</th><th>Dil</th></tr></thead>
<tbody>{$rows}</tbody>
</table></div>
<div><button type="submit" class="btn btn-primary">Menüyü Kaydet</button></div>
</form>
</section>
HTML;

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
