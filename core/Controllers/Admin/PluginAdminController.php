<?php

declare(strict_types=1);

namespace Core\Controllers\Admin;

use Core\Admin\AdminView;
use Core\Auth;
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

        $e = static fn(string $v): string => Response::escape($v);
        $baseUrl = $this->config->adminPath . '/plugins';
        $csrf = $this->session->csrfToken;

        $rowsHtml = '';
        if ($manifests === []) {
            $rowsHtml = '<div class="empty-state"><code>plugins/</code> dizininde yüklü eklenti bulunmuyor.</div>';
        } else {
            $tbody = '';
            foreach ($manifests as $slug => $manifest) {
                $isActive = in_array($slug, $activeSlugs, true);
                $isQuarantined = isset($panicAlerts[$slug]);

                $statusBadge = match (true) {
                    $isQuarantined => '<span class="badge badge-err">Panic Shield Karantinasında</span>',
                    $isActive => '<span class="badge badge-ok">Aktif</span>',
                    default => '<span class="badge badge-neutral">Pasif</span>',
                };

                $hooksHtml = $manifest->hooks !== []
                    ? implode(' ', array_map(static fn(string $h): string => '<code>' . $e($h) . '</code>', $manifest->hooks))
                    : '<span class="sub-path">-</span>';

                if ($isActive) {
                    $actionForm = sprintf(
                        '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Devre Dışı Bırak</button></form>',
                        $e($baseUrl . '/' . $slug . '/deactivate'),
                        $e($csrf),
                    );
                } elseif ($isQuarantined) {
                    $actionForm = '<div class="chip-row">'
                        . sprintf(
                            '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Karantina Uyarısını Kapat</button></form>',
                            $e($baseUrl . '/' . $slug . '/dismiss-panic'),
                            $e($csrf),
                        )
                        . sprintf(
                            '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-primary btn-sm"%s>Yeniden Etkinleştir</button></form>',
                            $e($baseUrl . '/' . $slug . '/activate'),
                            $e($csrf),
                            $manifest->isPhpCompatible() ? '' : ' disabled',
                        )
                        . '</div>';
                } else {
                    $disabledAttr = $manifest->isPhpCompatible() ? '' : ' disabled';
                    $actionForm = sprintf(
                        '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-primary btn-sm"%s>Etkinleştir</button></form>',
                        $e($baseUrl . '/' . $slug . '/activate'),
                        $e($csrf),
                        $disabledAttr,
                    );
                }

                $tbody .= sprintf(
                    '<tr><td><strong>%s</strong> <span class="sub-path">v%s</span><div style="font-size:.82rem;color:var(--fg-muted)">%s</div><div class="sub-path">plugins/%s &bull; Min PHP %s &bull; %s</div></td><td>%s</td><td>%s</td><td>%s</td></tr>',
                    $e($manifest->name),
                    $e($manifest->version),
                    $e($manifest->description),
                    $e($slug),
                    $e($manifest->minPhp),
                    $e($manifest->author),
                    $hooksHtml,
                    $statusBadge,
                    $actionForm,
                );
            }
            $rowsHtml = '<div class="table-wrap"><table><thead><tr><th>Eklenti</th><th>Kancalar</th><th>Durum</th><th>İşlem</th></tr></thead><tbody>' . $tbody . '</tbody></table></div>';
        }

        $emergencySafe = $this->plugins->isEmergencySafeModeEnabled();
        $safeModeBanner = $this->plugins->isSafeModeActive()
            ? '<div class="alert alert-warn"><strong>Safe Mode Aktif:</strong> Eklentiler <strong>güvenilir PHP kodu</strong> modelinde aynı süreçte çalışır (OS/PHP sandbox değildir). İmzalı eklenti doğrulaması (R07) ve acil durum kilidi devrede olduğundan yürütme kapalıdır.</div>'
            : '';

        $safeModeBtnLabel = $emergencySafe ? 'Acil Safe Mode Kilidini Kaldır' : 'Acil Safe Mode Başlat';
        $safeModeToggleForm = sprintf(
            '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><input type="hidden" name="enabled" value="%s"><button type="submit" class="btn btn-ghost btn-sm">%s</button></form>',
            $e($baseUrl . '/safe-mode'),
            $e($csrf),
            $emergencySafe ? '0' : '1',
            $e($safeModeBtnLabel),
        );

        $content = <<<HTML
<section class="card stack-md">
<div class="card-header">
<h2 class="card-title">Eklenti Yöneticisi ({$e((string) count($manifests))})</h2>
<div class="chip-row">
<span class="badge badge-ok">Panic Shield Kurtarma Aktif (Güvenilir PHP)</span>
{$safeModeToggleForm}
</div>
</div>
{$safeModeBanner}
<p style="margin:0;color:var(--fg-muted);font-size:.9rem">Eklentiler izole bir sandbox değildir ve aynı PHP sürecinde <strong>güvenilir PHP kodu</strong> olarak çalışır (OS/PHP sandbox değildir); açılışta bütünlük özeti (SHA-256), süre bütçesi, aktivasyon rollback ve <code>shutdown</code> hata kurtarması (<code>storage/logs/panic.log</code>) uygulanır.</p>
{$rowsHtml}
</section>
HTML;

        return $this->view->render('Eklentiler & Panic Shield', $content, $user, [
            'activeNav' => 'plugins',
        ]);
    }

    public function activate(Request $request): Response
    {
        $slug = (string) $request->routeParam('slug', '');
        $result = $this->plugins->activate($slug);
        $user = $this->auth->user();

        if ($result['ok']) {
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
}
