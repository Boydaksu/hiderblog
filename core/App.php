<?php

declare(strict_types=1);

namespace Core;

use Core\Bootstrap\CoreServices;
use Core\Bootstrap\HttpRoutes;
use Core\Bootstrap\ModuleHooks;
use Core\Bootstrap\ModuleServices;
use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Modules\ModuleRegistry;
use Core\Security\AuditLogger;
use Core\Security\InstallProfile;
use Core\Security\SecretVault;
use Core\Security\SecurityHeadersPolicy;
use Core\Themes\FrontRoutes;
use ErrorException;
use RuntimeException;
use Throwable;

/**
 * Core application lifecycle manager and lightweight zero-dependency service container.
 */
final class App
{
    public const string VERSION = '2.4.0';

    public private(set) string $basePath;

    public private(set) Config $config;

    public private(set) bool $booted = false;

    public private(set) int $startTimeNs;

    public bool $isInstalled {
        get => $this->config->loadedFromFile || InstallProfile::isInstalledAt($this->basePath);
    }

    public bool $isDebug {
        get => $this->config->isDebug;
    }

    public string $environment {
        get => $this->config->environment;
    }

    public float $uptimeMs {
        get => round((hrtime(true) - $this->startTimeNs) / 1_000_000, 3);
    }

    /** @var array<string, array{factory: callable(self): mixed, shared: bool}> */
    private array $bindings = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /** @var list<callable(self): void> */
    private array $bootCallbacks = [];

    /** @var list<callable(Request, Response, self): void> */
    private array $terminateCallbacks = [];

    /** @var list<callable(array<string, mixed>, self): void> */
    private array $fatalCallbacks = [];

    /** @var list<callable(Request, callable(Request): Response): Response> */
    private array $middlewares = [];

    /** @var (callable(Request, self): Response)|null */
    private mixed $requestHandler = null;

    private bool $registerErrorHandlers;

    private bool $errorHandlersRegistered = false;

    public function __construct(
        string $basePath,
        ?Config $config = null,
        ?int $startTimeNs = null,
        bool $registerErrorHandlers = true,
    ) {
        if (PHP_VERSION_ID < 80400) {
            throw new RuntimeException('PHP 8.4 or higher is required.');
        }

        $this->basePath = rtrim(str_replace('\\', '/', $basePath), '/');
        $this->startTimeNs = $startTimeNs ?? hrtime(true);
        $this->config = $config ?? Config::fromFile($this->basePath);
        $this->registerErrorHandlers = $registerErrorHandlers;

        $this->instance(self::class, $this);
        $this->instance('app', $this);
        $this->instance(Config::class, $this->config);
        $this->instance('config', $this->config);

        CoreServices::register($this);
        ModuleServices::register($this);
    }

    /**
     * Registers a transient factory binding in the service container.
     *
     * @param callable(self): mixed $factory
     */
    public function bind(string $id, callable $factory): self
    {
        $this->bindings[$id] = ['factory' => $factory, 'shared' => false];
        unset($this->instances[$id]);

        return $this;
    }

    /**
     * Registers a lazily-instantiated singleton binding in the service container.
     *
     * @param callable(self): mixed $factory
     */
    public function singleton(string $id, callable $factory): self
    {
        $this->bindings[$id] = ['factory' => $factory, 'shared' => true];
        unset($this->instances[$id]);

        return $this;
    }

    /**
     * Registers a pre-built object or value directly in the service container.
     */
    public function instance(string $id, mixed $instance): self
    {
        $this->instances[$id] = $instance;

        return $this;
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->instances) || isset($this->bindings[$id]);
    }

    /**
     * Resolves a service from the container.
     */
    public function make(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        if (!isset($this->bindings[$id])) {
            throw new RuntimeException(sprintf('Service "%s" is not registered in the container.', $id));
        }

        $entry = $this->bindings[$id];
        $resolved = ($entry['factory'])($this);

        if ($entry['shared']) {
            $this->instances[$id] = $resolved;
        }

        return $resolved;
    }

    /**
     * Registers a callback to execute during application boot.
     *
     * @param callable(self): void $callback
     */
    public function onBoot(callable $callback): self
    {
        if ($this->booted) {
            $callback($this);
            return $this;
        }

        $this->bootCallbacks[] = $callback;

        return $this;
    }

    /**
     * Registers a post-response callback (e.g. pseudo-cron, async logging, analytics flush).
     *
     * @param callable(Request, Response, self): void $callback
     */
    public function onTerminate(callable $callback): self
    {
        $this->terminateCallbacks[] = $callback;

        return $this;
    }

    /**
     * Registers a fatal shutdown hook (used by Panic Shield for plugin crash isolation).
     *
     * @param callable(array<string, mixed>, self): void $callback
     */
    public function onFatalError(callable $callback): self
    {
        $this->fatalCallbacks[] = $callback;

        return $this;
    }

    /**
     * Appends an HTTP middleware to the request pipeline.
     *
     * @param callable(Request, callable(Request): Response): Response $middleware
     */
    public function addMiddleware(callable $middleware): self
    {
        $this->middlewares[] = $middleware;

        return $this;
    }

    /**
     * Sets the primary HTTP request dispatcher (e.g. Router::dispatch).
     *
     * @param callable(Request, self): Response $handler
     */
    public function setRequestHandler(callable $handler): self
    {
        $this->requestHandler = $handler;

        return $this;
    }

    /**
     * Initializes runtime settings, error handlers, storage folders, and boot hooks.
     */
    public function boot(): self
    {
        if ($this->booted) {
            return $this;
        }

        $this->configureRuntime();

        if ($this->registerErrorHandlers && !$this->errorHandlersRegistered) {
            $this->registerErrorHandling();
        }

        // Fail-closed master key check in installed production environments
        /** @var SecretVault $vault */
        $vault = $this->make(SecretVault::class);
        $vault->assertProductionReady();

        $this->ensureStorageDirectories();

        if ($this->isInstalled && !$this->router()->hasNamedRoute('admin.login')) {
            /** @var ModuleRegistry $modules */
            $modules = $this->make(ModuleRegistry::class);

            HttpRoutes::register($this, $modules);

            // Boot plugins before wildcard FrontRoutes and Cron::registerDefaultJobs() so plugins
            // can register custom frontend routes and attach `cron.register` tasks cleanly.
            if ($modules->enabled('plugins')) {
                /** @var PluginManager $plugins */
                $plugins = $this->make(PluginManager::class);
                $plugins->bootPlugins($this);
            }

            FrontRoutes::register($this->router());

            ModuleHooks::register($this, $modules);

            $this->registerMiddleware();
        }

        foreach ($this->bootCallbacks as $callback) {
            $callback($this);
        }

        $this->booted = true;

        return $this;
    }

    /**
     * Executes the full HTTP lifecycle for an incoming or synthetic request.
     */
    public function handle(Request $request): Response
    {
        $this->boot();
        $this->instance(Request::class, $request);
        $this->instance('request', $request);

        /** @var SecurityHeadersPolicy $headersPolicy */
        $headersPolicy = $this->make(SecurityHeadersPolicy::class);
        $headersPolicy->bindRequest($request);

        /** @var AuditLogger $auditLogger */
        $auditLogger = $this->make(AuditLogger::class);
        $auditLogger->bindRequest($request);

        try {
            if (!$headersPolicy->isHostAllowed($request)) {
                return $this->finalizeResponse(
                    Response::error(HttpStatus::BAD_REQUEST, 'Güvenilmeyen veya geçersiz Host başlığı.', $request->wantsJson),
                    $request,
                );
            }

            if (InstallProfile::isSensitiveProbePath($request->path)) {
                return $this->finalizeResponse(
                    Response::error(HttpStatus::FORBIDDEN, 'Bu kaynağa doğrudan erişim yasaktır.', $request->wantsJson),
                    $request,
                );
            }

            if ($this->config->bool('security.force_https', false) && !$request->isSecure) {
                $targetHost = $this->resolveForceHttpsHost($request);
                if ($targetHost !== null) {
                    $httpsUrl = 'https://' . $targetHost . $request->uri;

                    return $this->finalizeResponse(
                        Response::redirect($httpsUrl, HttpStatus::MOVED_PERMANENTLY),
                        $request,
                    );
                }
            }

            if ($headersPolicy->requiresHttpsForAdmin($request)) {
                return $this->finalizeResponse(
                    Response::error(
                        HttpStatus::FORBIDDEN,
                        'Yönetim paneli ve kurulum sihirbazı üretim ortamında yalnızca HTTPS üzerinden erişilebilir.',
                        $request->wantsJson,
                    ),
                    $request,
                );
            }

            $pipeline = array_reduce(
                array_reverse($this->middlewares),
                static fn(callable $next, callable $middleware): callable =>
                    static fn(Request $req): Response => $middleware($req, $next),
                fn(Request $req): Response => $this->dispatch($req),
            );

            $response = $pipeline($request);

            return $this->finalizeResponse($response, $request);
        } catch (Throwable $e) {
            $this->log('error', $e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'method' => $request->method->value,
                'path' => $request->path,
            ]);

            return $this->finalizeResponse($this->renderExceptionResponse($e, $request), $request);
        }
    }

    /**
     * Runs post-response termination callbacks, flushing the client connection first when supported.
     */
    public function terminate(Request $request, Response $response): void
    {
        if (PHP_SAPI !== 'cli') {
            if (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            } elseif (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
        }

        foreach ($this->terminateCallbacks as $callback) {
            try {
                $callback($request, $response, $this);
            } catch (Throwable $e) {
                $this->log('error', 'Termination callback failed: ' . $e->getMessage(), [
                    'exception' => $e::class,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
            }
        }
    }

    /**
     * Full Front Controller entry point: boot -> capture -> handle -> send -> terminate.
     */
    public function run(?Request $request = null): void
    {
        $this->boot();

        /** @var list<string> $trustedProxies */
        $trustedProxies = array_values(array_filter(
            $this->config->array('security.trusted_proxies', []),
            static fn(mixed $item): bool => is_string($item) && $item !== '',
        ));

        $incoming = $request ?? Request::capture($trustedProxies);
        $response = $this->handle($incoming);
        $response->send($incoming->isMethod(HttpMethod::HEAD));
        $this->terminate($incoming, $response);
    }

    /**
     * Appends a structured JSON log line to storage/logs/{channel}.log without throwing on failure.
     *
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = [], string $channel = 'error'): void
    {
        $safeChannel = preg_replace('/[^a-zA-Z0-9_-]/', '', $channel) ?: 'error';
        $logDir = $this->storagePath('logs');

        if (!is_dir($logDir) && !@mkdir($logDir, 0755, true) && !is_dir($logDir)) {
            return;
        }

        $correlationId = '';
        if ($this->has(Request::class)) {
            $req = $this->make(Request::class);
            if ($req instanceof Request) {
                $correlationId = $req->correlationId;
            }
        }

        $record = [
            'timestamp' => gmdate('c'),
            'level' => strtolower($level),
            'correlation_id' => $correlationId,
            'message' => $message,
            'context' => SecretVault::sanitizeForLog($context),
        ];

        $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($line)) {
            return;
        }

        $targetFile = $logDir . '/' . $safeChannel . '.log';
        clearstatcache(true, $targetFile);
        if (is_file($targetFile) && (@filesize($targetFile) ?: 0) >= 5 * 1024 * 1024) {
            for ($gen = 2; $gen >= 1; $gen--) {
                $older = $targetFile . '.' . $gen;
                if (is_file($older)) {
                    @rename($older, $targetFile . '.' . ($gen + 1));
                }
            }
            @rename($targetFile, $targetFile . '.1');
        }

        @file_put_contents($targetFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    public function basePath(string $subPath = ''): string
    {
        return self::joinPath($this->basePath, $subPath);
    }

    public function corePath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.core', $this->basePath . '/core'), $subPath);
    }

    public function publicPath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.public', $this->basePath . '/public'), $subPath);
    }

    public function storagePath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.storage', $this->basePath . '/storage'), $subPath);
    }

    public function modulesPath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.modules', $this->basePath . '/modules'), $subPath);
    }

    public function pluginsPath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.plugins', $this->basePath . '/plugins'), $subPath);
    }

    public function themesPath(string $subPath = ''): string
    {
        return self::joinPath($this->config->string('paths.themes', $this->basePath . '/themes'), $subPath);
    }

    /**
     * Returns the shared Router singleton registered in the container.
     */
    public function router(): Router
    {
        $router = $this->make(Router::class);
        if (!$router instanceof Router) {
            throw new RuntimeException('Registered router service must be an instance of Core\\Router.');
        }

        return $router;
    }

    private function resolveForceHttpsHost(Request $request): ?string
    {
        $configuredHost = strtolower(trim((string) (parse_url($this->config->baseUrl, PHP_URL_HOST) ?? '')));
        if ($configuredHost !== '') {
            $configuredPort = parse_url($this->config->baseUrl, PHP_URL_PORT);

            return is_int($configuredPort) && $configuredPort > 0 && $configuredPort !== 443
                ? $configuredHost . ':' . $configuredPort
                : $configuredHost;
        }

        $allowedHosts = array_values(array_filter(
            $this->config->array('security.allowed_hosts', []),
            static fn(mixed $item): bool => is_string($item) && trim($item) !== '',
        ));

        return $allowedHosts !== [] ? $request->host : null;
    }

    private function dispatch(Request $request): Response
    {
        if ($this->requestHandler !== null) {
            return ($this->requestHandler)($request, $this);
        }

        if ($request->path === '/install.php') {
            if ($this->isInstalled) {
                return Response::error(
                    HttpStatus::FORBIDDEN,
                    'Kurulum zaten tamamlanmış. Güvenlik nedeniyle install.php kilitlenmiştir.',
                    $request->wantsJson,
                );
            }

            \Core\Security\InstallProfile::ensureSetupToken($this->basePath);

            return (new Installer($this->basePath, $this->publicPath()))->handle($request);
        }

        if (!$this->isInstalled && (is_file($this->basePath('install.php')) || is_file($this->publicPath('install.php')))) {
            return Response::redirect('/install.php', HttpStatus::FOUND);
        }

        $router = $this->router();
        if ($router->routeCount > 0) {
            return $router->dispatch($request, $this);
        }

        return $this->renderBootstrapResponse($request);
    }

    private function finalizeResponse(Response $response, Request $request): Response
    {
        /** @var SecurityHeadersPolicy $headersPolicy */
        $headersPolicy = $this->make(SecurityHeadersPolicy::class);
        $finalized = $headersPolicy->apply($response, $request)
            ->withHeader('X-Correlation-ID', $request->correlationId);

        if (
            $this->isInstalled
            && $this->has(Database::class)
            && !$headersPolicy->isAdminOrInstallerPath($request->path)
            && !str_starts_with($request->path, '/assets/')
            && !str_starts_with($request->path, '/theme-assets/')
            && !$finalized->hasHeader('X-Robots-Tag')
        ) {
            try {
                /** @var SeoEngine $seo */
                $seo = $this->make(SeoEngine::class);
                if ($seo->isHiddenFromSearch) {
                    $finalized = $finalized->withHeader('X-Robots-Tag', 'noindex, nofollow');
                }
            } catch (Throwable) {
                // Database or settings table may not be initialized yet (e.g. during install/recovery).
            }
        }

        if ($this->isDebug) {
            $finalized = $finalized->withHeader('X-Response-Time', sprintf('%.3fms', $this->uptimeMs));
        }

        return $finalized;
    }

    /**
     * Request middleware, outermost last: maintenance (503), page cache, security headers.
     */
    private function registerMiddleware(): void
    {
        /** @var MaintenanceMode $maintenance */
        $maintenance = $this->make(MaintenanceMode::class);
        $this->addMiddleware($maintenance->middleware());

        /** @var Cache $cache */
        $cache = $this->make(Cache::class);
        if (!$cache->publicMirrorEnabled) {
            $cache->purgePublicMirror();
        }
        $cache->registerHooks();
        Event::listen('comment.status_changed', static function (int $cid, string $status, int $postId) use ($cache): void {
            $cache->purgeTags(['post:' . $postId]);
        }, priority: 10);
        Event::listen('comment.deleted', static function (int $cid, int $postId) use ($cache): void {
            $cache->purgeTags(['post:' . $postId]);
        }, priority: 10);
        $this->addMiddleware($cache->pageCacheMiddleware());

        /** @var Security $security */
        $security = $this->make(Security::class);
        $this->addMiddleware($security->headersMiddleware());
    }

    private function configureRuntime(): void
    {
        if (function_exists('mb_internal_encoding')) {
            mb_internal_encoding('UTF-8');
        }

        $timezone = $this->config->timezone;
        if (!@date_default_timezone_set($timezone)) {
            date_default_timezone_set('UTC');
        }

        error_reporting(E_ALL);
        ini_set('display_errors', $this->isDebug ? '1' : '0');
        ini_set('log_errors', '1');
    }

    private function registerErrorHandling(): void
    {
        $this->errorHandlersRegistered = true;

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $severity, $file, $line);
        });

        set_exception_handler(function (Throwable $e): void {
            $this->log('critical', $e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, sprintf("[%s] %s in %s:%d\n", $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
                return;
            }

            $request = $this->has(Request::class)
                ? $this->make(Request::class)
                : Request::create();

            $response = $this->renderExceptionResponse($e, $request instanceof Request ? $request : Request::create());
            $response->send();
        });

        register_shutdown_function(function (): void {
            $error = error_get_last();
            if ($error === null) {
                return;
            }

            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
            if (!in_array($error['type'], $fatalTypes, true)) {
                return;
            }

            $this->log('emergency', $error['message'], [
                'type' => $error['type'],
                'file' => $error['file'],
                'line' => $error['line'],
            ], 'panic');

            foreach ($this->fatalCallbacks as $callback) {
                try {
                    $callback($error, $this);
                } catch (Throwable) {
                    // Never allow shutdown hooks to cascade another fatal error.
                }
            }

            // Out of memory / time limit: the visitor would get a blank page or half a page with
            // status 200 (which a CDN could even cache). Send a plain 500 page when still possible.
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                while (ob_get_level() > 0) {
                    @ob_end_clean();
                }
                http_response_code(500);
                header('Content-Type: text/html; charset=utf-8');
                header('Cache-Control: no-store');
                echo '<!DOCTYPE html><html lang="tr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                    . '<title>Geçici bir sorun oluştu</title><body style="font-family:system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 1.25rem;color:#222">'
                    . '<h1 style="font-size:1.4rem">Geçici bir sorun oluştu</h1><p>Sayfa şu anda gösterilemiyor. Birkaç dakika sonra yeniden deneyin.</p></body></html>';
            }
        });
    }

    private function ensureStorageDirectories(): void
    {
        foreach (['cache', 'logs', 'backups', 'sessions'] as $subDir) {
            $dir = $this->storagePath($subDir);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }
    }

    private function renderBootstrapResponse(Request $request): Response
    {
        $payload = [
            'engine' => $this->config->appName,
            'version' => self::VERSION,
            'php' => PHP_VERSION,
            'installed' => $this->isInstalled,
            'status' => 'ready',
            'path' => $request->path,
        ];

        if ($request->wantsJson) {
            return Response::json($payload, HttpStatus::OK)->withNoCache();
        }

        $appName = Response::escape($this->config->appName);
        $version = Response::escape(self::VERSION);
        $phpVersion = Response::escape(PHP_VERSION);
        $stateText = $this->isInstalled ? 'Kurulu ve Hazır' : 'Kurulum Bekleniyor';
        $safeState = Response::escape($stateText);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{$appName} &mdash; Çekirdek Durumu</title>
<style>
:root{color-scheme:light dark;--bg:#f8fafc;--fg:#0f172a;--muted:#475569;--card:#ffffff;--border:#e2e8f0;--accent:#2563eb}
@media(prefers-color-scheme:dark){:root{--bg:#0b1120;--fg:#f1f5f9;--muted:#94a3b8;--card:#111827;--border:#1e293b;--accent:#60a5fa}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:grid;place-items:center;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;padding:1.5rem}
main{max-width:34rem;width:100%;background:var(--card);border:1px solid var(--border);border-radius:14px;padding:2rem}
h1{margin:0 0 .75rem;font-size:1.5rem}
p{margin:0 0 1rem;color:var(--muted);line-height:1.6}
dl{display:grid;grid-template-columns:auto 1fr;gap:.5rem 1rem;margin:0;padding-top:1rem;border-top:1px solid var(--border);font-size:.925rem}
dt{font-weight:600}
dd{margin:0;color:var(--muted)}
.badge{display:inline-block;padding:.15rem .55rem;border-radius:999px;background:color-mix(in srgb,var(--accent) 15%,transparent);color:var(--accent);font-weight:600;font-size:.8rem}
</style>
</head>
<body>
<main>
<h1>{$appName}</h1>
<p>PHP 8.4+ sıfır bağımlılıklı modüler blog motoru çekirdeği aktif.</p>
<dl>
<dt>Durum</dt><dd><span class="badge">{$safeState}</span></dd>
<dt>Sürüm</dt><dd>{$version}</dd>
<dt>PHP</dt><dd>{$phpVersion}</dd>
</dl>
</main>
</body>
</html>
HTML;

        return Response::html($html, HttpStatus::OK)->withNoCache();
    }

    private function renderExceptionResponse(Throwable $e, Request $request): Response
    {
        if (!$this->isDebug) {
            return Response::error(
                HttpStatus::INTERNAL_SERVER_ERROR,
                'Sunucu tarafında beklenmeyen bir hata oluştu.',
                $request->wantsJson,
            );
        }

        if ($request->wantsJson) {
            return Response::json([
                'error' => true,
                'status' => HttpStatus::INTERNAL_SERVER_ERROR->value,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => explode("\n", $e->getTraceAsString()),
            ], HttpStatus::INTERNAL_SERVER_ERROR)->withNoCache();
        }

        $class = Response::escape($e::class);
        $msg = Response::escape($e->getMessage());
        $file = Response::escape($e->getFile());
        $line = $e->getLine();
        $trace = Response::escape($e->getTraceAsString());

        $html = <<<HTML
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>500 &mdash; {$class}</title>
<style>
body{margin:0;padding:2rem;background:#0b1120;color:#e2e8f0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
main{max-width:60rem;margin:0 auto;background:#111827;border:1px solid #334155;border-radius:12px;padding:1.5rem}
h1{margin:0 0 .5rem;color:#f87171;font-size:1.35rem}
p{margin:.25rem 0;color:#cbd5e1}
pre{margin:1rem 0 0;padding:1rem;background:#020617;border:1px solid #1e293b;border-radius:8px;overflow:auto;font-size:.825rem;line-height:1.5;color:#93c5fd}
</style>
</head>
<body>
<main>
<h1>{$class}</h1>
<p><strong>Mesaj:</strong> {$msg}</p>
<p><strong>Konum:</strong> {$file}:{$line}</p>
<pre>{$trace}</pre>
</main>
</body>
</html>
HTML;

        return Response::html($html, HttpStatus::INTERNAL_SERVER_ERROR)->withNoCache();
    }

    private static function joinPath(string $base, string $subPath): string
    {
        $cleanBase = rtrim(str_replace('\\', '/', $base), '/');
        $cleanSub = ltrim(str_replace('\\', '/', $subPath), '/');

        return $cleanSub === '' ? $cleanBase : $cleanBase . '/' . $cleanSub;
    }
}
