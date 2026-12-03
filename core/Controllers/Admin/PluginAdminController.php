<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\App;
use Core\Auth;
use Core\Cache;
use Core\Config;
use Core\Enums\HttpStatus;
use Core\PluginManager;
use Core\Request;
use Core\Response;
use Core\Security\SafetyFlags;
use Core\Session;

/**
 * Admin panel controller for managing plugins and inspecting Panic Shield quarantine alerts.
 */
final class PluginAdminController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AdminView $view,
        private readonly PluginManager $plugins,
        private readonly ?App $app = null,
        private readonly ?Cache $cache = null,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return Response::redirect($this->config->adminPath . '/login', HttpStatus::FOUND);
        }

        $manifests = $this->plugins->discover();
        $activeSlugs = $this->plugins->activeSlugs();
        $panicAlerts = $this->plugins->panicAlerts();

        if ($request->wantsJson) {
            $list = [];
            foreach ($manifests as $slug => $m) {
                $row = $m->toArray();
                $row['active'] = in_array($slug, $activeSlugs, true);
                $row['quarantined'] = isset($panicAlerts[$slug]);
                $list[] = $row;
            }
            return Response::json([
                'safe_mode' => $this->plugins->isSafeModeActive(),
                'plugins' => $list,
                'panic_alerts' => array_values($panicAlerts),
            ]);
        }

        $baseUrl = $this->config->adminPath . '/plugins';
        $csrf = $this->session->csrfToken;

        $pluginRows = [];
        foreach ($manifests as $slug => $manifest) {
            $pluginRows[] = [
                'slug' => (string) $slug,
                'name' => $manifest->name,
                'version' => $manifest->version,
                'description' => $manifest->description,
                'min_php' => $manifest->minPhp,
                'author' => $manifest->author,
                'hooks' => $manifest->hooks,
                'php_ok' => $manifest->isPhpCompatible(),
                'active' => in_array($slug, $activeSlugs, true),
                'quarantined' => isset($panicAlerts[$slug]),
            ];
        }

        $emergencySafe = $this->plugins->isEmergencySafeModeEnabled();
        $safeModeActive = $this->plugins->isSafeModeActive();

        $content = $this->view->template('plugins/index', compact('baseUrl', 'csrf', 'emergencySafe', 'manifests', 'pluginRows', 'safeModeActive'));

        return $this->view->render('Eklentiler & Panic Shield', $content, $user, [
            'activeNav' => 'plugins',
        ]);
    }

    public function activate(Request $request): Response
    {
        $slug = (string) $request->routeParam('slug', '');
        $result = $this->plugins->activate($slug, $this->app);
        $user = $this->auth->user();

        if ($result['ok']) {
            $this->purgeSiteCache();
            $this->auth->recordAudit($user?->id, 'plugin.activate', 'plugin', null, ['slug' => $slug], $request->ip);
            if ($request->wantsJson) {
                return Response::json(['ok' => true, 'slug' => $slug]);
            }
            $this->session->flash('success', sprintf('"%s" eklentisi etkinleştirildi.', $slug));
        } else {
            if (!empty($result['blocked'])) {
                return SafetyFlags::fromConfig($this->config)->blockedResponse(
                    SafetyFlags::ALLOW_UNVERIFIED_PLUGINS,
                    $request->wantsJson,
                    'Eklenti etkinleştirilemedi.',
                );
            }
            if ($request->wantsJson) {
                return Response::json(['ok' => false, 'error' => $result['error'] ?? 'Hata'], HttpStatus::UNPROCESSABLE_ENTITY);
            }
            $this->session->flash('error', (string) ($result['error'] ?? 'Eklenti etkinleştirilemedi.'));
        }

        return Response::redirect($this->config->adminPath . '/plugins', HttpStatus::SEE_OTHER);
    }

    public function deactivate(Request $request): Response
    {
        $slug = (string) $request->routeParam('slug', '');
        $this->plugins->deactivate($slug);
        $this->purgeSiteCache();
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'plugin.deactivate', 'plugin', null, ['slug' => $slug], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'slug' => $slug]);
        }

        $this->session->flash('success', sprintf('"%s" eklentisi devre dışı bırakıldı.', $slug));

        return Response::redirect($this->config->adminPath . '/plugins', HttpStatus::SEE_OTHER);
    }

    public function dismissPanic(Request $request): Response
    {
        $slug = (string) $request->routeParam('slug', '');
        $this->plugins->dismissPanicAlert($slug);
        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'plugin.panic_dismissed', 'plugin', null, ['slug' => $slug], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'dismissed' => $slug]);
        }

        $this->session->flash('success', sprintf('"%s" için Panic Shield uyarısı kapatıldı.', $slug));

        return Response::redirect($this->config->adminPath . '/plugins', HttpStatus::SEE_OTHER);
    }

    public function toggleSafeMode(Request $request): Response
    {
        $enable = (string) ($request->input('enabled') ?? '1') === '1';
        if ($enable) {
            $this->plugins->enableEmergencySafeMode();
        } else {
            $this->plugins->disableEmergencySafeMode();
        }
        $this->purgeSiteCache();

        $user = $this->auth->user();
        $this->auth->recordAudit($user?->id, 'plugin.safe_mode_toggled', 'plugin', null, [
            'emergency_safe_mode' => $enable,
        ], $request->ip);

        if ($request->wantsJson) {
            return Response::json(['ok' => true, 'emergency_safe_mode' => $enable, 'safe_mode_active' => $this->plugins->isSafeModeActive()]);
        }

        $this->session->flash('success', $enable ? 'Acil Safe Mode kilidi etkinleştirildi.' : 'Acil Safe Mode kilidi kaldırıldı.');

        return Response::redirect($this->config->adminPath . '/plugins', HttpStatus::SEE_OTHER);
    }

    private function purgeSiteCache(): void
    {
        $cache = $this->cache ?? ($this->app !== null && $this->app->has(Cache::class) ? $this->app->make(Cache::class) : null);
        $cache?->purgeAll();
    }
}
