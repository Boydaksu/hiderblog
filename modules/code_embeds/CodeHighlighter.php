<?php

declare(strict_types=1);

namespace Modules\CodeEmbeds;

use Core\Response;
use PhpToken;
use Throwable;

/**
 * Zero-dependency server-side syntax highlighter (`modules/code_embeds`).
 *
 * Uses PHP 8.4's native `PhpToken::tokenize()` for PHP and linear non-backtracking
 * token scanners for web/CLI languages. Every input byte is HTML-escaped via
 * `Response::escape()` so DOM `textContent` remains byte-identical for clipboard copy.
 */
final class CodeHighlighter
{
    public const int MAX_BYTES = 65536;

    private const array LANGUAGE_ALIASES = [
        'phtml' => 'php',
        'php8' => 'php',
        'javascript' => 'js',
        'mjs' => 'js',
        'cjs' => 'js',
        'typescript' => 'ts',
        'shell' => 'bash',
        'sh' => 'bash',
        'zsh' => 'bash',
        'ps1' => 'powershell',
        'pwsh' => 'powershell',
        'py' => 'python',
        'yml' => 'yaml',
        'svg' => 'html',
        'xml' => 'html',
        'xhtml' => 'html',
        'scss' => 'css',
        'sass' => 'css',
        'mysql' => 'sql',
        'mariadb' => 'sql',
        'sqlite' => 'sql',
        'postgres' => 'sql',
        'postgresql' => 'sql',
    ];

    private const array DISPLAY_LABELS = [
        'php' => 'PHP',
        'js' => 'JavaScript',
        'ts' => 'TypeScript',
        'jsx' => 'JSX',
        'tsx' => 'TSX',
        'json' => 'JSON',
        'sql' => 'SQL',
        'html' => 'HTML',
        'css' => 'CSS',
        'bash' => 'Bash',
        'powershell' => 'PowerShell',
        'python' => 'Python',
        'yaml' => 'YAML',
    ];

    private const array PHP_KEYWORD_WORDS = [
        'abstract', 'and', 'array', 'as', 'bool', 'break', 'callable', 'case', 'catch', 'class',
        'clone', 'const', 'continue', 'declare', 'default', 'do', 'echo', 'else', 'elseif',
        'empty', 'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'enum',
        'extends', 'false', 'final', 'finally', 'float', 'fn', 'for', 'foreach', 'function',
        'global', 'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof',
        'int', 'interface', 'isset', 'iterable', 'list', 'match', 'mixed', 'namespace', 'never',
        'new', 'null', 'object', 'or', 'parent', 'print', 'private', 'protected', 'public',
        'readonly', 'require', 'require_once', 'return', 'self', 'static', 'string', 'switch',
        'throw', 'trait', 'true', 'try', 'unset', 'use', 'var', 'void', 'while', 'xor', 'yield',
    ];

    public static function normalizeLanguage(string $lang): string
    {
        $clean = strtolower(trim($lang));
        $clean = preg_replace('/[^a-z0-9_-]/', '', $clean) ?? '';
        if ($clean === '') {
            return '';
        }

        return self::LANGUAGE_ALIASES[$clean] ?? $clean;
    }

    public static function displayLabel(string $lang): string
    {
        $norm = self::normalizeLanguage($lang);
        if ($norm === '') {
            return 'Kod';
        }

        return self::DISPLAY_LABELS[$norm] ?? strtoupper($norm);
    }

    /**
     * Highlights raw source code into `<span class="tok-*">` markup with strict HTML escaping.
     */
    public static function highlight(string $code, string $lang = ''): string
    {
        if ($code === '' || strlen($code) > self::MAX_BYTES) {
            return Response::escape($code);
        }

        $norm = self::normalizeLanguage($lang);
        if ($norm === '') {
            return Response::escape($code);
        }

        return match ($norm) {
            'php' => self::highlightPhp($code),
            'json' => self::highlightWithRegex(
                $code,
                '/(?<attr>"(?:[^"\\\\]|\\\\.)*"(?=\s*:))|(?<str>"(?:[^"\\\\]|\\\\.)*")|(?<num>-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)|(?<kw>\b(?:true|false|null)\b)/',
            ),
            'html' => self::highlightWithRegex(
                $code,
                '/(?<com><!--[^-]*(?:-(?!->)[^-]*)*-->)|(?<tag><\/?[a-zA-Z][a-zA-Z0-9:-]*|\/?>)|(?<attr>\b[a-zA-Z_:][a-zA-Z0-9_.:-]*(?=\s*=))|(?<str>"[^"]*"|\'[^\']*\')/',
            ),
            'css' => self::highlightWithRegex(
                $code,
                '/(?<com>\/\*[^*]*(?:\*(?!\/)[^*]*)*\*\/)|(?<str>"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')|(?<kw>@[a-zA-Z_-]+)|(?<var>--[a-zA-Z0-9_-]+)|(?<attr>\b[a-z-]+(?=\s*:))|(?<num>-?(?:\d+(?:\.\d+)?|\.\d+)(?:px|rem|em|vh|vw|%|s|ms|deg|fr)?|#[0-9a-fA-F]{3,8}\b)/',
            ),
            'js', 'ts', 'jsx', 'tsx' => self::highlightWithRegex(
                $code,
                '/(?<com>\/\*[^*]*(?:\*(?!\/)[^*]*)*\*\/|\/\/[^\n]*)|(?<str>"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|`(?:[^`\\\\]|\\\\.)*`)|(?<kw>\b(?:async|await|break|case|catch|class|const|continue|debugger|default|delete|do|else|enum|export|extends|false|finally|for|from|function|if|implements|import|in|instanceof|interface|let|new|null|of|package|private|protected|public|readonly|return|static|super|switch|this|throw|true|try|type|typeof|undefined|var|void|while|with|yield)\b)|(?<num>\b\d+(?:\.\d+)?\b)|(?<fn>\b[a-zA-Z_$][a-zA-Z0-9_$]*(?=\s*\())/',
            ),
            'python' => self::highlightWithRegex(
                $code,
                '/(?<com>#[^\n]*)|(?<str>"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')|(?<kw>\b(?:and|as|assert|async|await|break|class|continue|def|del|elif|else|except|False|finally|for|from|global|if|import|in|is|lambda|None|nonlocal|not|or|pass|raise|return|True|try|while|with|yield)\b)|(?<num>\b\d+(?:\.\d+)?\b)|(?<fn>\b[a-zA-Z_][a-zA-Z0-9_]*(?=\s*\())/',
            ),
            'sql' => self::highlightWithRegex(
                $code,
                '/(?<com>\/\*[^*]*(?:\*(?!\/)[^*]*)*\*\/|--[^\n]*)|(?<str>\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")|(?<kw>\b(?:ADD|ALL|ALTER|AND|AS|ASC|AUTO_INCREMENT|AUTOINCREMENT|BETWEEN|BY|CASCADE|CASE|CHECK|COLUMN|CONSTRAINT|CREATE|DATABASE|DEFAULT|DELETE|DESC|DISTINCT|DROP|ELSE|END|EXISTS|FOREIGN|FROM|FULL|GROUP|HAVING|IF|IN|INDEX|INNER|INSERT|INTEGER|INTO|IS|JOIN|KEY|LEFT|LIKE|LIMIT|NOT|NULL|OFFSET|ON|OR|ORDER|OUTER|PRIMARY|REFERENCES|REPLACE|RETURNING|RIGHT|SELECT|SET|TABLE|TEXT|THEN|TRUE|FALSE|UNION|UNIQUE|UPDATE|USING|VALUES|VARCHAR|WHEN|WHERE|WITH)\b)|(?<num>\b\d+(?:\.\d+)?\b)/i',
            ),
            'bash', 'powershell' => self::highlightWithRegex(
                $code,
                '/(?<com>#[^\n]*)|(?<str>"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\')|(?<var>\$(?:\{[a-zA-Z0-9_:-]+\}|[a-zA-Z_][a-zA-Z0-9_]*))|(?<kw>\b(?:case|do|done|elif|else|esac|export|fi|for|function|if|in|local|readonly|return|select|set|shift|then|until|while|sudo|cd|echo|printf|curl|git|php|npm|composer)\b)|(?<num>\b\d+\b)/',
            ),
            'yaml' => self::highlightWithRegex(
                $code,
                '/(?<com>#[^\n]*)|(?<attr>^[ \t]*[a-zA-Z0-9_.-]+(?=\s*:))|(?<str>"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\')|(?<kw>\b(?:true|false|yes|no|null)\b)|(?<num>\b\d+(?:\.\d+)?\b)/m',
            ),
            default => Response::escape($code),
        };
    }

    private static function highlightPhp(string $code): string
    {
        $syntheticPrefix = '';
        $source = $code;
        if (!str_contains($code, '<?')) {
            $syntheticPrefix = "<?php\n";
            $source = $syntheticPrefix . $code;
        }

        try {
            $tokens = PhpToken::tokenize($source);
        } catch (Throwable) {
            return Response::escape($code);
        }

        $out = '';
        $skipFirstOpenTag = $syntheticPrefix !== '';

        foreach ($tokens as $idx => $token) {
            if ($skipFirstOpenTag && $idx === 0 && $token->id === T_OPEN_TAG) {
                $skipFirstOpenTag = false;
                continue;
            }

            $escaped = Response::escape($token->text);
            $cls = self::classifyPhpToken($token);
            if ($cls === null) {
                $out .= $escaped;
            } else {
                $out .= '<span class="tok-' . $cls . '">' . $escaped . '</span>';
            }
        }

        return $out;
    }

    private static function classifyPhpToken(PhpToken $token): ?string
    {
        return match ($token->id) {
            T_COMMENT, T_DOC_COMMENT => 'com',
            T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE => 'str',
            T_LNUMBER, T_DNUMBER => 'num',
            T_VARIABLE => 'var',
            T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG => 'tag',
            default => in_array(strtolower($token->text), self::PHP_KEYWORD_WORDS, true) ? 'kw' : null,
        };
    }

    private static function highlightWithRegex(string $code, string $pattern): string
    {
        if (@preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return Response::escape($code);
        }

        $len = strlen($code);
        $cursor = 0;
        $out = '';
        $groups = ['com', 'str', 'num', 'kw', 'fn', 'tag', 'attr', 'var'];

        foreach ($matches as $m) {
            $full = $m[0][0] ?? '';
            $offset = (int) ($m[0][1] ?? 0);
            if ($full === '' || $offset < $cursor) {
                continue;
            }

            if ($offset > $cursor) {
                $out .= Response::escape(substr($code, $cursor, $offset - $cursor));
            }

            $cls = null;
            foreach ($groups as $g) {
                if (isset($m[$g][0]) && $m[$g][0] !== '' && ((int) ($m[$g][1] ?? -1)) >= 0) {
                    $cls = $g;
                    break;
                }
            }

            $escaped = Response::escape($full);
            $out .= $cls !== null ? '<span class="tok-' . $cls . '">' . $escaped . '</span>' : $escaped;
            $cursor = $offset + strlen($full);
        }

        if ($cursor < $len) {
            $out .= Response::escape(substr($code, $cursor));
        }

        return $out;
    }
}
