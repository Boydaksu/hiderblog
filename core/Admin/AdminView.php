<?php

declare(strict_types=1);

namespace Core\Admin;

use Core\App;
use Core\Auth;
use Core\Auth\User;
use Core\Config;
use Core\Event;
use Core\MaintenanceMode;
use Core\Modules\ModuleRegistry;
use Core\PluginManager;
use Core\Support\AssetVersion;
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
        /** @var (\Closure(): bool)|null true while the site is hidden from search engines */
        private readonly ?\Closure $hiddenFromSearch = null,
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

    /** Versioned URL (?v=content hash) for a file under the public root, e.g. "/assets/admin.css". */
    public function asset(string $webPath): string
    {
        return AssetVersion::publicUrl(AssetVersion::publicRoot($this->config), $webPath);
    }

    /**
     * Renders core/Admin/views/{$name}.php with $data as local variables.
     * Templates get $e (HTML escape) and $view (this object, for nested $view->template()).
     *
     * @param array<string, mixed> $data
     */
    public function template(string $name, array $data = []): string
    {
        if (preg_match('#^[a-z0-9_\-/]+$#', $name) !== 1 || str_contains($name, '..')) {
            throw new \InvalidArgumentException('Invalid admin template name: ' . $name);
        }
        $file = __DIR__ . '/views/' . $name . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Admin template not found: ' . $name);
        }

        $render = static function (string $__file, array $__data, callable $e, self $view): string {
            extract($__data, EXTR_SKIP);
            ob_start();
            try {
                require $__file;

                return (string) ob_get_clean();
            } catch (\Throwable $t) {
                ob_end_clean();
                throw $t;
            }
        };

        return $render($file, $data, static fn(mixed $v): string => Response::escape((string) $v), $this);
    }

    /**
     * Renders an inline step-up re-authentication form banner when the 10-minute critical-action window has expired.
     */
    public function stepupBanner(Auth $auth, string $returnTo, string $actionNote): string
    {
        if ($auth->hasRecentStepUp(600)) {
            return '';
        }

        return $this->template('partials/stepup-banner', [
            'adminBase' => $this->config->adminPath,
            'csrf' => $this->session->csrfToken,
            'returnTo' => $returnTo,
            'actionNote' => $actionNote,
        ]);
    }

    /**
     * Template-based admin page: renders views/{$name}.php and wraps it in the admin layout.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options same as render()
     */
    public function page(string $title, string $name, array $data, User $user, array $options = []): Response
    {
        return $this->render($title, $this->template($name, $data + ['user' => $user]), $user, $options);
    }

    /**
     * Renders a page inside the authenticated Admin Panel layout (sidebar, topbar, flash banners).
     *
     * @param array<string, mixed> $options Optional: 'activeNav' => string, 'scripts' => list of /assets/… paths (loaded deferred, versioned)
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
        $scripts = array_values(array_map(fn(mixed $p): string => $this->asset((string) $p), (array) ($options['scripts'] ?? [])));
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
        $maintenanceBannerHtml = $this->renderMaintenanceBanner($adminBase, $user) . $this->renderHiddenFromSearchBanner($adminBase);
        $themeInitScript = self::themeInitScript($this->cspNonce());

        $html = $this->template('layout', [
            'user' => $user,
            'title' => $title,
            'siteName' => $siteName,
            'adminBase' => $adminBase,
            'csrfToken' => $csrfToken,
            'navHtml' => $navHtml,
            'scripts' => $scripts,
            'themeInitScript' => $themeInitScript,
            'panicBannerHtml' => $panicBannerHtml,
            'maintenanceBannerHtml' => $maintenanceBannerHtml,
            'flashHtml' => $flashHtml,
            'contentHtml' => $contentHtml,
        ]);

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
<link rel="stylesheet" href="{$e($this->asset('/assets/admin.css'))}">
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
<a href="{$e($adminBase . '/forgot-password')}">Şifremi Unuttum</a>
</div>
</section>
</main>
<script src="{$e($this->asset('/assets/admin.js'))}" defer></script>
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
<link rel="stylesheet" href="{$e($this->asset('/assets/admin.css'))}">
</head>
<body>
<main class="auth-page">
<section class="auth-card" aria-labelledby="tfa-heading">
<div class="auth-head">
<div>
<span class="brand-mark">2FA</span>
<h1 id="tfa-heading">İki Adımlı Doğrulama</h1>
<p>Uygulamanızdaki 6 haneli kodu veya tek kullanımlık kurtarma kodunuzu girin</p>
</div>
<button type="button" class="btn btn-ghost" data-theme-toggle aria-pressed="false">Karanlık</button>
</div>

{$errorHtml}

<form method="post" action="{$e($adminBase . '/2fa')}" class="auth-form">
<input type="hidden" name="_csrf" value="{$e($csrfToken)}">
<div class="field">
<label for="totp-code">Doğrulama veya Kurtarma Kodu</label>
<input id="totp-code" name="code" type="text" maxlength="32" autocomplete="one-time-code" placeholder="000000 veya XXXX-XXXX-XXXX" autofocus required style="font-size:1.15rem;letter-spacing:.12em;text-align:center">
</div>
<button type="submit" class="btn btn-primary" style="width:100%;padding:.72rem">Doğrula ve Giriş Yap</button>
</form>

<div class="auth-foot">
<a href="{$e($adminBase . '/login')}">&larr; Giriş Ekranına Dön</a>
<span>RFC 6238 TOTP</span>
</div>
</section>
</main>
<script src="{$e($this->asset('/assets/admin.js'))}" defer></script>
</body>
</html>
HTML;

        return Response::html($html)->withNoCache();
    }

    public function renderForgotPassword(?string $notice = null, ?string $error = null): Response
    {
        $e = static fn(string $v): string => Response::escape($v);
        $adminBase = $this->config->adminPath;
        $siteName = $this->config->appName;
        $csrfToken = $this->session->csrfToken;
        $themeInitScript = self::themeInitScript($this->cspNonce());
        $noticeHtml = $notice !== null && $notice !== ''
            ? '<div class="alert alert-ok" role="status"><span>' . $e($notice) . '</span></div>'
            : '';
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
<title>Şifremi Unuttum &mdash; {$e($siteName)}</title>
{$themeInitScript}
<link rel="stylesheet" href="{$e($this->asset('/assets/admin.css'))}">
</head>
<body>
<main class="auth-page">
<section class="auth-card" aria-labelledby="forgot-heading">
<div class="auth-head">
<div>
<span class="brand-mark">H</span>
<h1 id="forgot-heading">Şifre Sıfırlama</h1>
<p>Hesabınıza kayıtlı e-posta adresini girin</p>
</div>
<button type="button" class="btn btn-ghost" data-theme-toggle aria-pressed="false">Karanlık</button>
</div>

{$noticeHtml}
{$errorHtml}

<form method="post" action="{$e($adminBase . '/forgot-password')}" class="auth-form">
<input type="hidden" name="_csrf" value="{$e($csrfToken)}">
<div class="field">
<label for="reset-email">E-posta Adresi</label>
<input id="reset-email" name="email" type="email" autocomplete="email" autofocus required>
</div>
<button type="submit" class="btn btn-primary" style="width:100%;padding:.72rem">Sıfırlama Bağlantısı Gönder</button>
</form>

<div class="auth-foot">
<a href="{$e($adminBase . '/login')}">&larr; Giriş Ekranına Dön</a>
<span>15 dk geçerli tek kullanımlık bağlantı</span>
</div>
</section>
</main>
<script src="{$e($this->asset('/assets/admin.js'))}" defer></script>
</body>
</html>
HTML;

        return Response::html($html)->withNoCache();
    }

    public function renderResetPassword(int $uid, string $token, ?string $error = null): Response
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
<title>Yeni Şifre Belirle &mdash; {$e($siteName)}</title>
{$themeInitScript}
<link rel="stylesheet" href="{$e($this->asset('/assets/admin.css'))}">
</head>
<body>
<main class="auth-page">
<section class="auth-card" aria-labelledby="reset-heading">
<div class="auth-head">
<div>
<span class="brand-mark">H</span>
<h1 id="reset-heading">Yeni Şifre Belirle</h1>
<p>En az 12 karakterli güçlü bir şifre seçin</p>
</div>
<button type="button" class="btn btn-ghost" data-theme-toggle aria-pressed="false">Karanlık</button>
</div>

{$errorHtml}

<form method="post" action="{$e($adminBase . '/reset-password')}" class="auth-form">
<input type="hidden" name="_csrf" value="{$e($csrfToken)}">
<input type="hidden" name="uid" value="{$uid}">
<input type="hidden" name="token" value="{$e($token)}">
<div class="field">
<label for="new-password">Yeni Şifre</label>
<div class="password-wrap">
<input id="new-password" name="password" type="password" minlength="12" autocomplete="new-password" autofocus required>
<button type="button" class="password-toggle" data-password-toggle="new-password" aria-pressed="false">Göster</button>
</div>
</div>
<div class="field">
<label for="new-password-confirm">Yeni Şifre (Tekrar)</label>
<div class="password-wrap">
<input id="new-password-confirm" name="password_confirm" type="password" minlength="12" autocomplete="new-password" required>
<button type="button" class="password-toggle" data-password-toggle="new-password-confirm" aria-pressed="false">Göster</button>
</div>
</div>
<button type="submit" class="btn btn-primary" style="width:100%;padding:.72rem">Şifreyi Güncelle</button>
</form>

<div class="auth-foot">
<a href="{$e($adminBase . '/login')}">&larr; Giriş Ekranına Dön</a>
<span>Tüm cihaz oturumları yenilenir</span>
</div>
</section>
</main>
<script src="{$e($this->asset('/assets/admin.js'))}" defer></script>
</body>
</html>
HTML;

        return Response::html($html)->withNoCache();
    }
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
                'id' => 'profile',
                'section' => 'Genel',
                'label' => 'Profilim',
                'href' => $adminBase . '/profile',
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
                'id' => 'calendar',
                'section' => 'İçerik',
                'label' => 'Yayın Takvimi',
                'href' => $adminBase . '/calendar',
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
                'label' => 'Medya',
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
            $items[] = [
                'id' => 'contact',
                'section' => 'İçerik',
                'label' => 'İletişim mesajları',
                'href' => $adminBase . '/contact',
            ];
        }

        if ($user->role->canManageSettings()) {
            $items[] = [
                'id' => 'ads',
                'section' => 'Gelir',
                'label' => 'Reklamlar',
                'href' => $adminBase . '/ads',
            ];
        }

        if ($user->role->canPublish()) {
            $items[] = [
                'id' => 'affiliate',
                'section' => 'Gelir',
                'label' => 'Affiliate linkleri',
                'href' => $adminBase . '/affiliate',
            ];
        }

        if ($user->role->canManageSettings()) {
            $items[] = [
                'id' => 'paywall',
                'section' => 'Gelir',
                'label' => 'İçerik Kilidi (Paywall)',
                'href' => $adminBase . '/paywall',
            ];
        }

        $items[] = [
            'id' => 'analytics',
            'section' => 'Büyüme',
            'label' => 'İstatistikler',
            'href' => $adminBase . '/analytics',
        ];

        if ($user->role->canPublish()) {
            $items[] = [
                'id' => 'newsletter',
                'section' => 'Büyüme',
                'label' => 'E-bülten',
                'href' => $adminBase . '/newsletter',
            ];
            $items[] = [
                'id' => 'decay',
                'section' => 'Büyüme',
                'label' => 'İçerik tazeliği',
                'href' => $adminBase . '/content-decay',
            ];
            $items[] = [
                'id' => 'seo',
                'section' => 'Büyüme',
                'label' => 'SEO ve yönlendirmeler',
                'href' => $adminBase . '/seo',
            ];
        }

        if ($user->role->canManageSettings()) {
            $items[] = [
                'id' => 'settings',
                'section' => 'Site',
                'label' => 'Genel ayarlar',
                'href' => $adminBase . '/settings',
            ];
            $items[] = [
                'id' => 'ai',
                'section' => 'Site',
                'label' => 'AI Asistanı (BYOK)',
                'href' => $adminBase . '/ai',
            ];
            $items[] = [
                'id' => 'themes',
                'section' => 'Site',
                'label' => 'Temalar',
                'href' => $adminBase . '/themes',
            ];
            $items[] = [
                'id' => 'plugins',
                'section' => 'Site',
                'label' => 'Eklentiler',
                'href' => $adminBase . '/plugins',
            ];
            $items[] = [
                'id' => 'import',
                'section' => 'Bakım',
                'label' => 'WordPress\'ten aktar',
                'href' => $adminBase . '/import',
            ];
            $items[] = [
                'id' => 'backups',
                'section' => 'Bakım',
                'label' => 'Yedekler',
                'href' => $adminBase . '/backups',
            ];
            $items[] = [
                'id' => 'database',
                'section' => 'Bakım',
                'label' => 'Veritabanı',
                'href' => $adminBase . '/database',
            ];
            $items[] = [
                'id' => 'cron',
                'section' => 'Bakım',
                'label' => 'Zamanlanmış görevler',
                'href' => $adminBase . '/cron',
            ];
            $items[] = [
                'id' => 'api',
                'section' => 'Bakım',
                'label' => 'Headless REST API',
                'href' => $adminBase . '/api-tokens',
            ];
            $items[] = [
                'id' => 'webhooks',
                'section' => 'Bakım',
                'label' => 'Webhook & Otopilot',
                'href' => $adminBase . '/webhooks',
            ];
            $items[] = [
                'id' => 'updates',
                'section' => 'Bakım',
                'label' => 'Güncellemeler',
                'href' => $adminBase . '/updates',
            ];
            $items[] = [
                'id' => 'maintenance',
                'section' => 'Bakım',
                'label' => 'Bakım modu',
                'href' => $adminBase . '/maintenance',
            ];
            $items[] = [
                'id' => 'users',
                'section' => 'Güvenlik',
                'label' => 'Kullanıcılar',
                'href' => $adminBase . '/users',
            ];
            $items[] = [
                'id' => 'security',
                'section' => 'Güvenlik',
                'label' => 'Güvenlik ayarları',
                'href' => $adminBase . '/security',
            ];
            $items[] = [
                'id' => 'audit',
                'section' => 'Güvenlik',
                'label' => 'Denetim günlüğü',
                'href' => $adminBase . '/audit-logs',
            ];
            $items[] = [
                'id' => 'logs',
                'section' => 'Güvenlik',
                'label' => 'Hata günlükleri',
                'href' => $adminBase . '/logs',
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
        $pluginsEnabled = $this->modules === null || $this->modules->enabled('plugins');
        $html = '';

        foreach ($alerts as $slug => $alert) {
            $dismissForm = $pluginsEnabled
                ? sprintf(
                    '<form method="post" action="%s" style="margin:0"><input type="hidden" name="_csrf" value="%s"><button type="submit" class="btn btn-danger-ghost btn-sm">Uyarıyı Kapat</button></form>',
                    $e($adminBase . '/plugins/' . $slug . '/dismiss-panic'),
                    $e($csrfToken),
                )
                : '';

            $html .= sprintf(
                '<div class="alert alert-err" role="alert">'
                . '<div><strong>PANIC SHIELD UYARISI:</strong> <code>%s</code> eklentisi kritik hata nedeniyle otomatik devre dışı bırakıldı &mdash; %s</div>'
                . '%s'
                . '</div>',
                $e($slug),
                $e((string) ($alert['reason'] ?? 'Bilinmeyen hata')),
                $dismissForm,
            );
        }

        return $html;
    }

    private function renderHiddenFromSearchBanner(string $adminBase): string
    {
        try {
            $hidden = $this->hiddenFromSearch !== null && ($this->hiddenFromSearch)();
        } catch (\Throwable) {
            $hidden = false;
        }
        if (!$hidden) {
            return '';
        }

        return '<div class="alert alert-warn" role="status"><span><strong>Site arama motorlarından gizli:</strong> '
            . 'robots.txt her şeyi kapatıyor ve sayfalar noindex. Yayına çıkarken SEO ayarlarından kapatın.</span>'
            . '<a href="' . Response::escape($adminBase . '/seo') . '" class="btn btn-ghost btn-sm">SEO ayarları</a></div>';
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
