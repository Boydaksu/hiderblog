<?php

declare(strict_types=1);

namespace Core\Http;

use Core\Enums\HttpMethod;
use InvalidArgumentException;

/**
 * Immutable compiled HTTP Route definition supporting static O(1) routes and constrained regex parameters.
 *
 * Examples:
 *  - /llms.txt (static)
 *  - /go/{slug} (default [^/]+ constraint)
 *  - /{lang:[a-z]{2}}/{slug:[a-z0-9\-]+} (inline regex constraints with nested braces)
 *  - /{key:[a-zA-Z0-9]+}.txt (IndexNow dynamic key endpoint)
 */
final readonly class Route
{
    public bool $isStatic;

    public ?string $regex;

    /** @var list<string> */
    public array $paramNames;

    /**
     * @param callable|array{0: class-string, 1: string} $handler
     * @param list<callable> $middlewares
     */
    public function __construct(
        public HttpMethod $method,
        public string $pattern,
        public mixed $handler,
        public ?string $name = null,
        public array $middlewares = [],
    ) {
        if (!str_contains($pattern, '{')) {
            $this->isStatic = true;
            $this->regex = null;
            $this->paramNames = [];
            return;
        }

        [$regex, $paramNames] = self::compilePattern($pattern);
        $this->isStatic = false;
        $this->regex = $regex;
        $this->paramNames = $paramNames;
    }

    /**
     * Matches a normalized request path against this route and extracts decoded parameters.
     *
     * @return array<string, string>|null
     */
    public function matchPath(string $path): ?array
    {
        if ($this->isStatic) {
            return $path === $this->pattern ? [] : null;
        }

        if ($this->regex === null || preg_match($this->regex, $path, $matches) !== 1) {
            return null;
        }

        $params = [];
        foreach ($this->paramNames as $name) {
            if (isset($matches[$name])) {
                $params[$name] = $matches[$name];
            }
        }

        return $params;
    }

    /**
     * Builds a URL path from this route pattern using the supplied parameter values.
     *
     * @param array<string, string|int> $params
     */
    public function generateUrl(array $params = []): string
    {
        if ($this->isStatic) {
            return $this->pattern;
        }

        $tokens = self::tokenize($this->pattern);
        $result = '';

        foreach ($tokens as $token) {
            if ($token['type'] === 'literal') {
                $result .= $token['value'];
                continue;
            }

            $paramName = $token['name'];
            if (!array_key_exists($paramName, $params)) {
                throw new InvalidArgumentException(sprintf(
                    'Missing required route parameter "%s" for pattern "%s".',
                    $paramName,
                    $this->pattern,
                ));
            }

            $value = (string) $params[$paramName];
            if (preg_match('#^' . $token['constraint'] . '$#u', $value) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Parameter "%s" value "%s" does not match constraint "%s".',
                    $paramName,
                    $value,
                    $token['constraint'],
                ));
            }

            $result .= str_contains($token['constraint'], '/')
                ? implode('/', array_map('rawurlencode', explode('/', $value)))
                : rawurlencode($value);
        }

        return $result;
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private static function compilePattern(string $pattern): array
    {
        $tokens = self::tokenize($pattern);
        $regex = '#^';
        $paramNames = [];

        foreach ($tokens as $token) {
            if ($token['type'] === 'literal') {
                $regex .= preg_quote($token['value'], '#');
                continue;
            }

            $name = $token['name'];
            if (in_array($name, $paramNames, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Duplicate route parameter "{%s}" in pattern "%s".',
                    $name,
                    $pattern,
                ));
            }

            $paramNames[] = $name;
            $regex .= '(?P<' . $name . '>' . $token['constraint'] . ')';
        }

        $regex .= '$#u';

        if (@preg_match($regex, '') === false) {
            throw new InvalidArgumentException(sprintf('Invalid regex constraint in route pattern "%s".', $pattern));
        }

        return [$regex, $paramNames];
    }

    /**
     * Tokenizes a route pattern into literals and {name[:regex]} parameters, supporting nested quantifiers like {2}.
     *
     * @return list<array{type: 'literal', value: string}|array{type: 'param', name: string, constraint: string}>
     */
    private static function tokenize(string $pattern): array
    {
        $tokens = [];
        $len = strlen($pattern);
        $literal = '';
        $i = 0;

        while ($i < $len) {
            if ($pattern[$i] !== '{') {
                $literal .= $pattern[$i];
                $i++;
                continue;
            }

            if ($literal !== '') {
                $tokens[] = ['type' => 'literal', 'value' => $literal];
                $literal = '';
            }

            $depth = 0;
            $start = $i + 1;
            $end = null;

            for ($j = $i; $j < $len; $j++) {
                if ($pattern[$j] === '{') {
                    $depth++;
                } elseif ($pattern[$j] === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $j;
                        break;
                    }
                }
            }

            if ($end === null) {
                throw new InvalidArgumentException(sprintf('Unclosed route parameter in pattern "%s".', $pattern));
            }

            $inner = substr($pattern, $start, $end - $start);
            $colonPos = strpos($inner, ':');
            if ($colonPos === false) {
                $paramName = trim($inner);
                $constraint = '[^/]+';
            } else {
                $paramName = trim(substr($inner, 0, $colonPos));
                $constraint = trim(substr($inner, $colonPos + 1));
            }

            if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $paramName) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid route parameter name "%s" in pattern "%s".',
                    $paramName,
                    $pattern,
                ));
            }

            if ($constraint === '') {
                $constraint = '[^/]+';
            }

            $tokens[] = [
                'type' => 'param',
                'name' => $paramName,
                'constraint' => $constraint,
            ];

            $i = $end + 1;
        }

        if ($literal !== '') {
            $tokens[] = ['type' => 'literal', 'value' => $literal];
        }

        return $tokens;
    }
}
