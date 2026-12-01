<?php

declare(strict_types=1);

namespace Core;

use Core\Enums\HttpMethod;
use Core\Enums\HttpStatus;
use Core\Http\Route;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;

/**
 * High-speed two-tier HTTP Router (O(1) static map + compiled regex dynamic routes)
 * supporting route groups, custom secret admin paths, route middlewares, named reverse URLs,
 * automatic HEAD/OPTIONS/405 handling, and Event lifecycle hooks.
 */
final class Router
{
    /** @var array<string, array<string, Route>> Static routes indexed by [METHOD][PATH] */
    private array $staticRoutes = [];

    /** @var array<string, list<Route>> Dynamic routes indexed by [METHOD] */
    private array $dynamicRoutes = [];

    /** @var array<string, Route> Named routes for reverse URL generation */
    private array $namedRoutes = [];

    /** @var list<Route> */
    public private(set) array $routes = [];

    public int $routeCount {
        get => count($this->routes);
    }

    /** @var list<array{prefix: string, middlewares: list<callable>, namePrefix: string}> */
    private array $groupStack = [];

    /** @var (callable|array{0: class-string, 1: string})|null */
    private mixed $fallbackHandler = null;

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     */
    public function add(
        HttpMethod|string $method,
        string $pattern,
        callable|array $handler,
        ?string $name = null,
        array $middlewares = [],
    ): Route {
        $httpMethod = $method instanceof HttpMethod ? $method : HttpMethod::fromString($method);
        $fullPattern = $this->applyGroupPrefix($pattern);
        $mergedMiddlewares = array_merge($this->currentGroupMiddlewares(), $middlewares);
        $fullName = $this->applyGroupNamePrefix($name);

        $route = new Route(
            method: $httpMethod,
            pattern: $fullPattern,
            handler: $handler,
            name: $fullName,
            middlewares: $mergedMiddlewares,
        );

        $methodKey = $httpMethod->value;

        if ($route->isStatic) {
            $this->staticRoutes[$methodKey][$route->pattern] = $route;
        } else {
            $this->dynamicRoutes[$methodKey][] = $route;
        }

        if ($fullName !== null) {
            $this->namedRoutes[$fullName] = $route;
        }

        $this->routes[] = $route;

        return $route;
    }

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     */
    public function get(string $pattern, callable|array $handler, ?string $name = null, array $middlewares = []): Route
    {
        return $this->add(HttpMethod::GET, $pattern, $handler, $name, $middlewares);
    }

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     */
    public function post(string $pattern, callable|array $handler, ?string $name = null, array $middlewares = []): Route
    {
        return $this->add(HttpMethod::POST, $pattern, $handler, $name, $middlewares);
    }

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     */
    public function put(string $pattern, callable|array $handler, ?string $name = null, array $middlewares = []): Route
    {
        return $this->add(HttpMethod::PUT, $pattern, $handler, $name, $middlewares);
    }

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     */
    public function patch(string $pattern, callable|array $handler, ?string $name = null, array $middlewares = []): Route
    {
        return $this->add(HttpMethod::PATCH, $pattern, $handler, $name, $middlewares);
    }

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     */
    public function delete(string $pattern, callable|array $handler, ?string $name = null, array $middlewares = []): Route
    {
        return $this->add(HttpMethod::DELETE, $pattern, $handler, $name, $middlewares);
    }

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     */
    public function options(string $pattern, callable|array $handler, ?string $name = null, array $middlewares = []): Route
    {
        return $this->add(HttpMethod::OPTIONS, $pattern, $handler, $name, $middlewares);
    }

    /**
     * Registers a route for multiple HTTP methods.
     *
     * @param list<HttpMethod|string> $methods
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     * @return list<Route>
     */
    public function match(
        array $methods,
        string $pattern,
        callable|array $handler,
        ?string $name = null,
        array $middlewares = [],
    ): array {
        $registered = [];
        foreach ($methods as $index => $method) {
            $registered[] = $this->add(
                $method,
                $pattern,
                $handler,
                $index === 0 ? $name : null,
                $middlewares,
            );
        }

        return $registered;
    }

    /**
     * Registers a route for GET, POST, PUT, PATCH, and DELETE.
     *
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     * @return list<Route>
     */
    public function any(string $pattern, callable|array $handler, ?string $name = null, array $middlewares = []): array
    {
        return $this->match(
            [HttpMethod::GET, HttpMethod::POST, HttpMethod::PUT, HttpMethod::PATCH, HttpMethod::DELETE],
            $pattern,
            $handler,
            $name,
            $middlewares,
        );
    }

    /**
     * Groups routes under a shared URL prefix, middleware stack, and optional name prefix.
     *
     * @param callable(self): void $callback
     * @param list<callable> $middlewares
     */
    public function group(
        string $prefix,
        callable $callback,
        array $middlewares = [],
        string $namePrefix = '',
    ): self {
        $this->groupStack[] = [
            'prefix' => $prefix,
            'middlewares' => $middlewares,
            'namePrefix' => $namePrefix,
        ];

        try {
            $callback($this);
        } finally {
            array_pop($this->groupStack);
        }

        return $this;
    }

    /**
     * Convenience wrapper that mounts admin routes under the configured secret admin path (never /wp-admin).
     *
     * @param callable(self): void $callback
     * @param list<callable> $middlewares
     */
    public function adminGroup(
        Config $config,
        callable $callback,
        array $middlewares = [],
        string $namePrefix = 'admin.',
    ): self {
        return $this->group($config->adminPath, $callback, $middlewares, $namePrefix);
    }

    /**
     * Registers a fallback handler invoked when no route matches (used by 301/410 redirects & 404 logger).
     *
     * @param callable|array{0: class-string, 1: string} $handler
     */
    public function fallback(callable|array $handler): self
    {
        $this->fallbackHandler = $handler;

        return $this;
    }

    /**
     * Generates a URL path for a named route with optional query parameters.
     *
     * @param array<string, string|int> $params
     * @param array<string, string|int|float|bool> $query
     */
    public function url(string $name, array $params = [], array $query = []): string
    {
        if (!isset($this->namedRoutes[$name])) {
            throw new InvalidArgumentException(sprintf('Named route "%s" is not defined.', $name));
        }

        $path = $this->namedRoutes[$name]->generateUrl($params);

        if ($query !== []) {
            $path .= '?' . http_build_query($query);
        }

        return $path;
    }

    public function hasNamedRoute(string $name): bool
    {
        return isset($this->namedRoutes[$name]);
    }

    /**
     * Matches a request against registered routes without executing it.
     *
     * @return array{route: Route, params: array<string, string>}|null
     */
    public function resolve(HttpMethod $method, string $path): ?array
    {
        $normalizedPath = self::normalizePattern($path);
        $matched = $this->findForMethod($method->value, $normalizedPath);

        if ($matched !== null) {
            return $matched;
        }

        // RFC 9110: HEAD falls back to matching GET routes automatically
        if ($method === HttpMethod::HEAD) {
            return $this->findForMethod(HttpMethod::GET->value, $normalizedPath);
        }

        return null;
    }

    /**
     * Dispatches an incoming HTTP Request through matched route middlewares, handler, and Event hooks.
     */
    public function dispatch(Request $request, ?App $app = null): Response
    {
        $path = $request->path;
        $match = $this->resolve($request->method, $path);

        if ($match === null) {
            $allowed = $this->allowedMethodsForPath($path);

            if ($allowed !== []) {
                if (in_array(HttpMethod::GET->value, $allowed, true) && !in_array(HttpMethod::HEAD->value, $allowed, true)) {
                    $allowed[] = HttpMethod::HEAD->value;
                }
                sort($allowed);
                $allowHeader = implode(', ', $allowed);

                if ($request->method === HttpMethod::OPTIONS) {
                    return Response::noContent()->withHeader('Allow', $allowHeader);
                }

                return Response::error(
                    HttpStatus::METHOD_NOT_ALLOWED,
                    sprintf('HTTP %s yöntemi bu yol için desteklenmiyor.', $request->method->value),
                    $request->wantsJson,
                )->withHeader('Allow', $allowHeader);
            }

            if ($this->fallbackHandler !== null) {
                $response = $this->invokeHandler($this->fallbackHandler, $request, $app);
                $filtered = Event::apply('router.response', $response, $request, null);

                return $filtered instanceof Response ? $filtered : $response;
            }

            Event::dispatch('router.not_found', $request);

            return Response::error(
                HttpStatus::NOT_FOUND,
                'Aradığınız sayfa bulunamadı.',
                $request->wantsJson,
            );
        }

        $route = $match['route'];
        $routedRequest = $request->withRouteParams($match['params']);

        if ($app !== null) {
            $app->instance(Request::class, $routedRequest);
            $app->instance('request', $routedRequest);
        }

        Event::dispatch('router.before_dispatch', $routedRequest, $route);

        $coreInvoke = fn(Request $req): Response => $this->invokeHandler($route->handler, $req, $app);

        $pipeline = array_reduce(
            array_reverse($route->middlewares),
            static fn(callable $next, callable $middleware): callable =>
                static fn(Request $req): Response => $middleware($req, $next),
            $coreInvoke,
        );

        $response = $pipeline($routedRequest);

        $filtered = Event::apply('router.response', $response, $routedRequest, $route);
        if ($filtered instanceof Response) {
            $response = $filtered;
        }

        Event::dispatch('router.after_dispatch', $routedRequest, $response, $route);

        return $response;
    }

    /**
     * @return array{route: Route, params: array<string, string>}|null
     */
    private function findForMethod(string $methodKey, string $path): ?array
    {
        if (isset($this->staticRoutes[$methodKey][$path])) {
            return [
                'route' => $this->staticRoutes[$methodKey][$path],
                'params' => [],
            ];
        }

        foreach ($this->dynamicRoutes[$methodKey] ?? [] as $route) {
            $params = $route->matchPath($path);
            if ($params !== null) {
                return [
                    'route' => $route,
                    'params' => $params,
                ];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function allowedMethodsForPath(string $path): array
    {
        $methods = [];

        foreach ($this->staticRoutes as $methodKey => $routes) {
            if (isset($routes[$path])) {
                $methods[$methodKey] = true;
            }
        }

        foreach ($this->dynamicRoutes as $methodKey => $routes) {
            if (isset($methods[$methodKey])) {
                continue;
            }
            foreach ($routes as $route) {
                if ($route->matchPath($path) !== null) {
                    $methods[$methodKey] = true;
                    break;
                }
            }
        }

        return array_keys($methods);
    }

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     */
    private function invokeHandler(callable|array $handler, Request $request, ?App $app): Response
    {
        if (is_array($handler) && count($handler) === 2 && is_string($handler[0]) && is_string($handler[1])) {
            [$class, $method] = $handler;

            if (!class_exists($class)) {
                throw new RuntimeException(sprintf('Controller class "%s" does not exist.', $class));
            }

            $controller = $this->instantiateController($class, $app);

            if (!method_exists($controller, $method)) {
                throw new RuntimeException(sprintf('Controller method "%s::%s" does not exist.', $class, $method));
            }

            $result = $controller->$method($request, $app);
        } elseif (is_callable($handler)) {
            $result = $handler($request, $app);
        } else {
            throw new RuntimeException('Invalid route handler.');
        }

        return match (true) {
            $result instanceof Response => $result,
            is_array($result) => Response::json($result),
            is_string($result) => Response::html($result),
            $result === null => Response::noContent(),
            default => throw new RuntimeException(sprintf(
                'Route handler must return Response, array, string, or null; got %s.',
                get_debug_type($result),
            )),
        };
    }

    /**
     * @param class-string $class
     */
    private function instantiateController(string $class, ?App $app): object
    {
        if ($app !== null && $app->has($class)) {
            $resolved = $app->make($class);
            if (is_object($resolved)) {
                return $resolved;
            }
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null || $constructor->getNumberOfRequiredParameters() === 0) {
            return $reflection->newInstance();
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $type = $param->getType();
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $type->getName();
                if ($typeName === App::class && $app !== null) {
                    $args[] = $app;
                    continue;
                }
                if ($app !== null && $app->has($typeName)) {
                    $args[] = $app->make($typeName);
                    continue;
                }
            }

            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            throw new RuntimeException(sprintf(
                'Cannot resolve constructor parameter "$%s" for controller "%s".',
                $param->getName(),
                $class,
            ));
        }

        return $reflection->newInstanceArgs($args);
    }

    private function applyGroupPrefix(string $pattern): string
    {
        $prefixParts = [];
        foreach ($this->groupStack as $group) {
            $trimmed = trim($group['prefix'], '/');
            if ($trimmed !== '') {
                $prefixParts[] = $trimmed;
            }
        }

        $trimmedPattern = trim($pattern, '/');
        if ($trimmedPattern !== '') {
            $prefixParts[] = $trimmedPattern;
        }

        return self::normalizePattern('/' . implode('/', $prefixParts));
    }

    /**
     * @return list<callable>
     */
    private function currentGroupMiddlewares(): array
    {
        $middlewares = [];
        foreach ($this->groupStack as $group) {
            foreach ($group['middlewares'] as $mw) {
                $middlewares[] = $mw;
            }
        }

        return $middlewares;
    }

    private function applyGroupNamePrefix(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        $prefix = '';
        foreach ($this->groupStack as $group) {
            $prefix .= $group['namePrefix'];
        }

        return $prefix . $name;
    }

    private static function normalizePattern(string $pattern): string
    {
        $clean = preg_replace('#/+#', '/', '/' . ltrim(trim($pattern), '/')) ?? '/';

        return $clean !== '/' ? rtrim($clean, '/') : '/';
    }
}
