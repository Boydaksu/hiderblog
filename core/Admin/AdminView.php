<?php

declare(strict_types=1);

namespace Core\Admin;

use Core\App;
use Core\Auth\User;
use Core\Config;
use Core\Event;
use Core\MaintenanceMode;
use Core\Modules\ModuleRegistry;
use Core\PluginManager;
use Core\Response;
use Core\Security\SecurityHeadersPolicy;
use Core\Session;

/**
 * Zero-dependency, XSS-safe Admin Panel shell and standalone Login renderer.
 */
final class AdminView
{
    public function __construct(
        private readonly Config $config,
        private readonly Session $session,
        private readonly ?PluginManager $plugins = null,
        private readonly ?MaintenanceMode $maintenance = null,
        private readonly ?SecurityHeadersPolicy $headersPolicy = null,
        private readonly ?ModuleRegistry $modules = null,
    ) {}

    /**
     * Drops entries whose admin href belongs to a disabled module (menu, palette, quick links).
     *
     * @template T of array<string, mixed>
     * @param list<T> $items
     * @return list<T>
     */
    public function withoutDisabledModules(array $items, string $adminBase): array
    {
        if ($this->modules === null) {
            return $items;
        }

        $modules = $this->modules;

        return array_values(array_filter($items, static function (array $item) use ($modules, $adminBase): bool {
            $href = (string) ($item['href'] ?? '');
            if ($adminBase === '' || !str_starts_with($href, $adminBase)) {
                return true;
            }

            return $modules->adminPathEnabled(substr($href, strlen($adminBase)) ?: '/');
        }));
    }

    public function cspNonce(): string
    {
        return $this->headersPolicy?->currentNonce ?? '';
    }

    public function nonceAttr(): string
    {
        $nonce = $this->cspNonce();

        return $nonce !== '' ? ' nonce="' . Response::escape($nonce) . '"' : '';
    }

    /**
     * Renders a page inside the authenticated Admin Panel layout (sidebar, topbar, flash banners).
     *
     * @param array<string, mixed> $options Optional: 'activeNav' => string, 'headExtra' => string
     */
    public function render(
        string $title,
        string $contentHtml,
        User $user,
        array $options = [],
    ): Response {
        $e = static fn(string $v): string => Response::escape($v);
        $adminBase = $this->config->adminPath;
        $siteName = $this->config->appName;
        $activeNav = (string) ($options['activeNav'] ?? 'dashboard');
        $headExtra = (string) ($options['headExtra'] ?? '');
        $csrfToken = $this->session->csrfToken;

        $menuItems = $this->withoutDisabledModules($this->buildMenuItems($adminBase, $user), $adminBase);
        /** @var list<array{id: string, section?: string, label: string, href: string, badge?: string, disabled?: bool}> $filteredMenu */
        $filteredMenu = Event::apply('admin.menu', $menuItems, $user);

        $navHtml = '';
        $lastSection = null;
        foreach ($filteredMenu as $item) {
            $section = $item['section'] ?? null;
            if ($section !== null && $section !== $lastSection) {
                $navHtml .= '<div class="nav-section">' . $e($section) . '</div>';
                $lastSection = $section;
            }

            $classes = ['nav-item'];
            if ($item['id'] === $activeNav) {
                $classes[] = 'active';
            }
            if (!empty($item['disabled'])) {
                $classes[] = 'disabled';
            }

            $badgeHtml = isset($item['badge']) && $item['badge'] !== ''
                ? '<span class="badge badge-neutral">' . $e((string) $item['badge']) . '</span>'
                : '';

            $ariaCurrent = $item['id'] === $activeNav ? ' aria-current="page"' : '';
            $navHtml .= sprintf(
                '<a href="%s" class="%s"%s><span class="nav-label">%s</span>%s</a>',
                $e($item['href']),
                implode(' ', $classes),
                $ariaCurrent,
                $e($item['label']),
                $badgeHtml,
            );
        }

        $flashHtml = $this->renderFlashBanners();
        $panicBannerHtml = $this->renderPanicShieldBanners($adminBase, $csrfToken);
        $maintenanceBannerHtml = $this->renderMaintenanceBanner($adminBase, $user);
        $themeInitScript = self::themeInitScript($this->cspNonce());

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf-token" content="{$e($csrfToken)}">
<meta name="admin-base" content="{$e($adminBase)}">
<title>{$e($title)} &mdash; {$e($siteName)}</title>
{$themeInitScript}
<link rel="stylesheet" href="/assets/admin.css">
{$headExtra}
</head>
<body>
<div class="admin-shell">
<aside class="admin-sidebar" id="admin-sidebar" aria-label="Yönetim Menüsü">
<div class="sidebar-brand">
<a href="{$e($adminBase)}" class="brand-link">
<span class="brand-mark">H</span>
<span>{$e($siteName)}</span>
</a>
</div>
<nav class="sidebar-nav">{$navHtml}</nav>
<div class="sidebar-footer">
<span>v{$e(App::VERSION)}</span>
<span>PHP {$e(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)}</span>
</div>
</aside>
<div class="sidebar-backdrop" id="sidebar-backdrop" aria-hidden="true"></div>

<div class="admin-main-wrap">
<header class="admin-topbar">
<div class="topbar-left">
<button type="button" id="mobile-menu-btn" class="btn btn-ghost btn-icon mobile-menu-btn" aria-label="Menüyü aç/kapat" aria-controls="admin-sidebar" aria-expanded="false">&#9776;</button>
<h1 class="topbar-title">{$e($title)}</h1>
</div>
<div class="topbar-right">
<button type="button" class="btn btn-ghost cmdk-trigger" id="cmdk-trigger" aria-haspopup="dialog" aria-controls="cmdk-dialog" title="Komut Paleti (Ctrl+K)">
<span>Hızlı Ara / Komutlar</span>
<kbd class="cmdk-kbd" id="cmdk-shortcut-hint">Ctrl+K</kbd>
</button>
<a href="/" target="_blank" rel="noopener" class="btn btn-ghost topbar-optional">Siteyi Gör</a>
<button type="button" class="btn btn-ghost topbar-optional" data-theme-toggle aria-pressed="false">Karanlık</button>
<div class="user-pill topbar-optional">
<span class="user-avatar" aria-hidden="true">{$e($user->initials())}</span>
<span class="user-meta">
<strong>{$e($user->displayName)}</strong>
<span class="user-role">{$e($user->role->label())}</span>
</span>
</div>
<form method="post" action="{$e($adminBase . '/logout')}" style="margin:0">
<input type="hidden" name="_csrf" value="{$e($csrfToken)}">
<button type="submit" class="btn btn-danger-ghost">Çıkış</button>
</form>
</div>
</header>

<main class="admin-content">
{$panicBannerHtml}
{$maintenanceBannerHtml}
{$flashHtml}
{$contentHtml}
</main>
</div>
</div>
<script src="/assets/admin.js" defer></script>
<dialog class="cmdk-dialog" id="cmdk-dialog" aria-labelledby="cmdk-title">
<div class="cmdk-head">
<span class="cmdk-icon" aria-hidden="true">&#8984;</span>
<input type="search" id="cmdk-input" class="cmdk-input" placeholder="Komut çalıştır, yazı veya sayfa ara..." autocomplete="off" spellcheck="false" aria-label="Komut Paleti Arama">
<kbd class="cmdk-kbd">Esc</kbd>
</div>
<h2 id="cmdk-title" class="sr-only">Hızlı Komut Paleti</h2>
<div class="cmdk-list" id="cmdk-list" role="listbox" aria-label="Komut Sonuçları"></div>
<div class="cmdk-foot">
<span><kbd class="cmdk-kbd">&uarr;&darr;</kbd> Gezin</span>
<span><kbd class="cmdk-kbd">Enter</kbd> Çalıştır</span>
<span><kbd class="cmdk-kbd">Esc</kbd> Kapat</span>
</div>
</dialog>
<div class="cmdk-toast-region" id="cmdk-toast-region" aria-live="polite"></div>
</body>
</html>
HTML;

        return Response::html($html)->withNoCache();
    }

    /**
     * Renders the standalone CSRF-protected Admin Login screen.
     */
    public function renderLogin(string $identifier = '', ?string $error = null): Response
    {
        $e = static fn(string $v): string => Response::escape($v);
        $adminBase = $this->config->adminPath;
        $siteName = $this->config->appName;
        $csrfToken = $this->session->csrfToken;
        $themeInitScript = self::themeInitScript($this->cspNonce());

        $flashHtml = $this->renderFlashBanners();
        $errorHtml = $error !== null && $error !== ''
            ? '<div class="alert alert-err" role="alert"><span>' . $e($error) . '</span></div>'
            : '';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf-token" content="{$e($csrfToken)}">
<title>Giriş &mdash; {$e($siteName)}</title>
{$themeInitScript}
<link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
<main class="auth-page">
<section class="auth-card" aria-labelledby="login-heading">
<div class="auth-head">
<div>
<span class="brand-mark">H</span>
<h1 id="login-heading">{$e($siteName)}</h1>
<p>Yönetim paneline güvenli giriş</p>
</div>
<button type="button" class="btn btn-ghost" data-theme-toggle aria-pressed="false">Karanlık</button>
</div>

{$flashHtml}
{$errorHtml}

<form method="post" action="{$e($adminBase . '/login')}" class="auth-form">
<input type="hidden" name="_csrf" value="{$e($csrfToken)}">

<div class="field">
<label for="identifier">Kullanıcı Adı veya E-posta</label>
<input id="identifier" name="identifier" type="text" value="{$e($identifier)}" autocomplete="username" autofocus required>
</div>

<div class="field">
<label for="password">Şifre</label>
<div class="password-wrap">
<input id="password" name="password" type="password" autocomplete="current-password" required>
<button type="button" class="password-toggle" data-password-toggle="password" aria-pressed="false">Göster</button>
</div>
</div>

<button type="submit" class="btn btn-primary" style="width:100%;padding:.72rem">Giriş Yap</button>
</form>

<div class="auth-foot">
<a href="/">&larr; Siteye Dön</a>
<span>HttpOnly &bull; SameSite=Strict</span>
</div>
</section>
</main>
<script src="/assets/admin.js" defer></script>
</body>
</html>
HTML;

        return Response::html($html)->withNoCache();
    }

    /**
     * Renders the standalone 6-digit TOTP 2FA verification challenge screen.
     */
    public function renderTwoFactorChallenge(?string $error = null): Response
    {
        $e = static fn(string $v): string => Response::escape($v);
        $adminBase = $this->config->adminPath;
        $siteName = $this->config->appName;
        $csrfToken = $this->session->csrfToken;
        $themeInitScript = self::themeInitScript($this->cspNonce());
        $errorHtml = $error !== null && $error !== ''
            ? '<div class="alert alert-err" role="alert"><span>' . $e($error) . '</span></div>'
            : '';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf-token" content="{$e($csrfToken)}">
<title>İki Adımlı Doğrulama (2FA) &mdash; {$e($siteName)}</title>
{$themeInitScript}
<link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
<main class="auth-page">
<section class="auth-card" aria-labelledby="tfa-heading">
<div class="auth-head">
<div>
<span class="brand-mark">2FA</span>
<h1 id="tfa-heading">İki Adımlı Doğrulama</h1>
<p>Google Authenticator uygulamanızdaki 6 haneli kodu girin</p>
</div>
<button type="button" class="btn btn-ghost" data-theme-toggle aria-pressed="false">Karanlık</button>
</div>

{$errorHtml}

<form method="post" action="{$e($adminBase . '/2fa')}" class="auth-form">
<input type="hidden" name="_csrf" value="{$e($csrfToken)}">
<div class="field">
<label for="totp-code">6 Haneli Doğrulama Kodu</label>
<input id="totp-code" name="code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" autofocus required style="font-size:1.35rem;letter-spacing:.35em;text-align:center">
</div>
<button type="submit" class="btn btn-primary" style="width:100%;padding:.72rem">Doğrula ve Giriş Yap</button>
</form>

<div class="auth-foot">
<a href="{$e($adminBase . '/login')}">&larr; Giriş Ekranına Dön</a>
<span>RFC 6238 TOTP</span>
</div>
</section>
</main>
<script src="/assets/admin.js" defer></script>
</body>
</html>
HTML;

        return Response::html($html)->withNoCache();
    }

    /**
     * @return list<array{id: string, section: string, label: string, href: string, badge?: string, disabled?: bool}>
     */
    private function buildMenuItems(string $adminBase, User $user): array
    {
        $items = [
            [
                'id' => 'dashboard',
                'section' => 'Genel',
                'label' => 'Kontrol Paneli',
                'href' => $adminBase,
            ],
            [
                'id' => 'posts',
                'section' => 'İçerik',
                'label' => 'Yazılar',
                'href' => $adminBase . '/posts',
            ],
            [
                'id' => 'pages',
                'section' => 'İçerik',
                'label' => 'Sayfalar',
                'href' => $adminBase . '/pages',
            ],
            [
                'id' => 'taxonomies',
                'section' => 'İçerik',
                'label' => 'Kategoriler & Etiketler',
                'href' => $adminBase . '/taxonomies',
            ],
            [
                'id' => 'media',
                'section' => 'İçerik',
                'label' => 'Medya Kütüphanesi',
                'href' => $adminBase . '/media',
            ],
        ];

        if ($user->role->canPublish()) {
            $items[] = [
                'id' => 'series',
                'section' => 'İçerik',
                'label' => 'Yazı Serileri',
                'href' => $adminBase . '/series',
            ];
            $items[] = [
                'id' => 'menus',
                'section' => 'İçerik',
                'label' => 'Menü',
                'href' => $adminBase . '/menus',
            ];
            $items[] = [
                'id' => 'comments',
                'section' => 'İçerik',
                'label' => 'Yorumlar',
                'href' => $adminBase . '/comments',
            ];
        }

        if ($user->role->canManageSettings()) {
            $items[] = [
                'id' => 'ads',
                'section' => 'Gelir Motoru',
                'label' => 'Reklam Yöneticisi',
                'href' => $adminBase . '/ads',
            ];
        }

        if ($user->role->canPublish()) {
            $items[] = [
                'id' => 'affiliate',
                'section' => 'Gelir Motoru',
                'label' => 'Affiliate (/go/)',
                'href' => $adminBase . '/affiliate',
            ];
        }

        if ($user->role->canManageSettings()) {
            $items[] = [
                'id' => 'paywall',
                'section' => 'Gelir Motoru',
                'label' => 'İçerik Kilidi (Paywall)',
                'href' => $adminBase . '/paywall',
            ];
        }

        $items[] = [
            'id' => 'analytics',
            'section' => 'Büyüme & Sistem',
            'label' => 'Çerezsiz Analitik',
            'href' => $adminBase . '/analytics',
        ];

        if ($user->role->canPublish()) {
            $items[] = [
                'id' => 'newsletter',
                'section' => 'Büyüme & Sistem',
                'label' => 'E-Bülten & Kuyruk',
                'href' => $adminBase . '/newsletter',
            ];
            $items[] = [
                'id' => 'decay',
                'section' => 'Büyüme & Sistem',
                'label' => 'İçerik Tazeliği Radarı',
                'href' => $adminBase . '/content-decay',
            ];
            $items[] = [
                'id' => 'seo',
                'section' => 'Büyüme & Sistem',
                'label' => 'SEO, GEO & 301/404',
                'href' => $adminBase . '/seo',
            ];
        }

        if ($user->role->canManageSettings()) {
            $items[] = [
                'id' => 'ai',
                'section' => 'Büyüme & Sistem',
                'label' => 'AI Asistanı (BYOK)',
                'href' => $adminBase . '/ai',
            ];
            $items[] = [
                'id' => 'themes',
                'section' => 'Büyüme & Sistem',
                'label' => 'Temalar',
                'href' => $adminBase . '/themes',
            ];
            $items[] = [
                'id' => 'plugins',
                'section' => 'Büyüme & Sistem',
                'label' => 'Eklentiler',
                'href' => $adminBase . '/plugins',
            ];
            $items[] = [
                'id' => 'import',
                'section' => 'Büyüme & Sistem',
                'label' => 'WP Göç (WXR)',
                'href' => $adminBase . '/import',
            ];
            $items[] = [
                'id' => 'backups',
                'section' => 'Büyüme & Sistem',
                'label' => 'Yedekleme (.zip)',
                'href' => $adminBase . '/backups',
            ];
            $items[] = [
                'id' => 'database',
                'section' => 'Büyüme & Sistem',
                'label' => 'Veritabanı (WAL)',
                'href' => $adminBase . '/database',
            ];
            $items[] = [
                'id' => 'cron',
                'section' => 'Büyüme & Sistem',
                'label' => 'Hibrit Cron',
                'href' => $adminBase . '/cron',
            ];
            $items[] = [
                'id' => 'api',
                'section' => 'Büyüme & Sistem',
                'label' => 'Headless REST API',
                'href' => $adminBase . '/api-tokens',
            ];
            $items[] = [
                'id' => 'webhooks',
                'section' => 'Büyüme & Sistem',
                'label' => 'Webhook & Otopilot',
                'href' => $adminBase . '/webhooks',
            ];
            $items[] = [
                'id' => 'updates',
                'section' => 'Büyüme & Sistem',
                'label' => 'Güncellemeler',
                'href' => $adminBase . '/updates',
            ];
            $items[] = [
                'id' => 'maintenance',
                'section' => 'Büyüme & Sistem',
                'label' => 'Bakım Modu (503)',
                'href' => $adminBase . '/maintenance',
            ];
            $items[] = [
                'id' => 'security',
                'section' => 'Büyüme & Sistem',
                'label' => 'Güvenlik & 2FA',
                'href' => $adminBase . '/security',
            ];
            $items[] = [
                'id' => 'audit',
                'section' => 'Büyüme & Sistem',
                'label' => 'Denetim Günlüğü',
                'href' => $adminBase . '/audit-logs',
            ];
        }

        return $items;
    }

    private function renderFlashBanners(): string
    {
        $e = static fn(string $v): string => Response::escape($v);
        $html = '';

        $map = [
            'success' => 'alert-ok',
            'error' => 'alert-err',
            'warning' => 'alert-warn',
        ];

        foreach ($map as $key => $cssClass) {
            $msg = $this->session->getFlash($key);
            if (!is_string($msg) || $msg === '') {
                continue;
            }
            $html .= sprintf(
                '<div class="alert %s" role="status"><span>%s</span><button type="button" class="alert-close" data-dismiss-alert aria-label="Kapat">&times;</button></div>',
                $cssClass,
                $e($msg),
            );
        }

        return $html;
    }

    /**
     * Renders global red Panic Shield warning banners across the Admin Panel when any plugin was auto-isolated.
     */
    private function renderPanicShieldBanners(string $adminBase, string $csrfToken): string
    {
        if ($this->plugins === null) {
            return '';
        }

        $alerts = $this->plugins->panicAlerts();
        if ($alerts === []) {
            return '';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $html = '';

        foreach ($alerts as $slug => $alert) {
            $html .= sprintf(
                '<div class="alert alert-err" role="alert">'
                . '<div><strong>PANIC SHIELD UYARISI:</strong> <code>%s</code> eklentisi kritik hata nedeniyle otomatik devre dışı bırakıldı &mdash; %s</div>'
                . '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Uyarıyı Kapat</button></form>'
                . '</div>',
                $e($slug),
                $e((string) ($alert['reason'] ?? 'Bilinmeyen hata')),
                $e($adminBase . '/plugins/' . $slug . '/dismiss-panic'),
                $e($csrfToken),
            );
        }

        return $html;
    }

    private function renderMaintenanceBanner(string $adminBase, User $user): string
    {
        if ($this->maintenance === null || !$this->maintenance->isEnabled) {
            return '';
        }

        $e = static fn(string $v): string => Response::escape($v);
        $actionLink = $user->role->canManageSettings()
            ? '<a href="' . $e($adminBase . '/maintenance') . '" class="btn btn-ghost btn-sm">Yönet / Kapat</a>'
            : '';

        return sprintf(
            '<div class="alert alert-warn" role="status">'
            . '<div><strong>BAKIM MODU AKTİF (HTTP 503):</strong> Ziyaretçilere ve arama motorlarına <code>503 Service Unavailable</code> (<code>Retry-After: %d</code>) döndürülüyor.</div>'
            . '%s</div>',
            $this->maintenance->retryAfterSeconds,
            $actionLink,
        );
    }

    /**
     * Inline pre-paint theme script to prevent light/dark flash of unstyled content (FOUC).
     */
    private static function themeInitScript(string $cspNonce = ''): string
    {
        $nonceAttr = $cspNonce !== '' ? ' nonce="' . Response::escape($cspNonce) . '"' : '';

        return '<script' . $nonceAttr . '>(function(){try{var t=localStorage.getItem("hb_admin_theme");if(t==="dark"||t==="light"){document.documentElement.setAttribute("data-theme",t);}}catch(e){}})();</script>';
    }
}
