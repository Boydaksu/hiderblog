<?php

declare(strict_types=1);

namespace Tools;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Shared release allowlist, packaging, and secret-scanning helpers (ST95 R00.01 / SEC-05).
 */
final class ReleaseSupport
{
    /**
     * Loads and validates build/release-allowlist.json.
     *
     * @return array<string, mixed>
     */
    public static function loadAllowlist(string $allowlistPath): array
    {
        if (!is_file($allowlistPath)) {
            throw new RuntimeException('Allowlist file not found: ' . $allowlistPath);
        }

        $decoded = json_decode((string) file_get_contents($allowlistPath), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON in allowlist: ' . $allowlistPath);
        }

        return $decoded;
    }

    /**
     * Normalizes path separators and removes leading/trailing slashes.
     */
    public static function normalizeRelPath(string $path): string
    {
        return trim(str_replace('\\', '/', $path), '/');
    }

    /**
     * Checks whether a relative path matches any exclude pattern in the allowlist.
     *
     * @param list<string> $excludePatterns
     */
    public static function isExcluded(string $relPath, array $excludePatterns): bool
    {
        $norm = self::normalizeRelPath($relPath);
        foreach ($excludePatterns as $pattern) {
            if (preg_match('#' . $pattern . '#', $norm) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks strict membership in build/release-allowlist.json (files or directories).
     *
     * @param array<string, mixed> $allowlist
     */
    public static function isAllowlisted(string $relPath, array $allowlist, bool $isDir = false): bool
    {
        $norm = self::normalizeRelPath($relPath);
        if ($norm === '') {
            return false;
        }

        /** @var list<string> $excludePatterns */
        $excludePatterns = $allowlist['exclude_patterns'] ?? [];
        if (!$isDir && self::isExcluded($norm, $excludePatterns)) {
            return false;
        }

        $includeFiles = array_map(
            static fn(mixed $p): string => self::normalizeRelPath((string) $p),
            is_array($allowlist['include_files'] ?? null) ? $allowlist['include_files'] : [],
        );
        $includeDirs = array_map(
            static fn(mixed $p): string => self::normalizeRelPath((string) $p),
            is_array($allowlist['include_dirs'] ?? null) ? $allowlist['include_dirs'] : [],
        );

        if (!$isDir) {
            if (in_array($norm, $includeFiles, true)) {
                return true;
            }
            foreach ($includeDirs as $dir) {
                if ($dir !== '' && str_starts_with($norm, $dir . '/')) {
                    return true;
                }
            }
            return false;
        }

        // Directory is allowlisted if it equals or is an ancestor of an allowlisted file/dir,
        // or is a subdirectory inside an allowlisted include_dir (and not excluded).
        foreach ($includeDirs as $dir) {
            if ($dir === '') {
                continue;
            }
            if ($norm === $dir || str_starts_with($norm, $dir . '/') || str_starts_with($dir, $norm . '/')) {
                return !self::isExcluded($norm, $excludePatterns);
            }
        }
        foreach ($includeFiles as $file) {
            if (str_starts_with($file, $norm . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collects all allowlisted files from a workspace root, rejecting excluded files.
     *
     * @param array<string, mixed> $allowlist
     * @return list<string> Sorted relative paths
     */
    public static function collectAllowlistedFiles(string $root, array $allowlist): array
    {
        $rootNorm = rtrim(str_replace('\\', '/', $root), '/');
        /** @var list<string> $excludePatterns */
        $excludePatterns = $allowlist['exclude_patterns'] ?? [];
        $files = [];

        foreach ($allowlist['include_files'] ?? [] as $relFile) {
            $rel = self::normalizeRelPath((string) $relFile);
            $abs = $rootNorm . '/' . $rel;
            if (!is_file($abs)) {
                throw new RuntimeException('Allowlisted file missing: ' . $rel);
            }
            if (self::isExcluded($rel, $excludePatterns)) {
                throw new RuntimeException('Allowlisted file violates exclude_patterns: ' . $rel);
            }
            $files[$rel] = true;
        }

        foreach ($allowlist['include_dirs'] ?? [] as $relDir) {
            $dirRel = self::normalizeRelPath((string) $relDir);
            $absDir = $rootNorm . '/' . $dirRel;
            if (!is_dir($absDir)) {
                throw new RuntimeException('Allowlisted directory missing: ' . $dirRel);
            }

            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS),
            );
            foreach ($it as $entry) {
                if (!$entry->isFile()) {
                    continue;
                }
                $abs = str_replace('\\', '/', $entry->getPathname());
                $rel = ltrim(substr($abs, strlen($rootNorm)), '/');
                if (self::isExcluded($rel, $excludePatterns)) {
                    continue;
                }
                $files[$rel] = true;
            }
        }

        $list = array_keys($files);
        sort($list);

        return $list;
    }

    /**
     * Scans a directory for forbidden runtime/secret artifacts and sensitive content patterns.
     * Never returns raw matched secret values in findings.
     *
     * @return array{ok: bool, mode: string, scanned_files: int, findings: list<array{severity: string, rule: string, path: string, detail: string}>}
     */
    public static function scanDirectory(string $targetDir, string $mode = 'release'): array
    {
        $root = rtrim(str_replace('\\', '/', $targetDir), '/');
        if (!is_dir($root)) {
            throw new RuntimeException('Target directory does not exist: ' . $root);
        }

        $findings = [];
        $scanned = 0;

        // Source mode answers "could this be committed?": files the repo's .gitignore already
        // excludes (config.php, storage/*, .DS_Store …) cannot leak through git and are skipped.
        // Release mode scans everything in the artifact.
        $gitignore = $mode === 'source' && is_file($root . '/.gitignore')
            ? (string) file_get_contents($root . '/.gitignore')
            : '';

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $abs = str_replace('\\', '/', $file->getPathname());
            $rel = ltrim(substr($abs, strlen($root)), '/');

            if ($mode === 'source' && (
                str_starts_with($rel, '.local-private/')
                || str_starts_with($rel, 'dist/')
                || str_starts_with($rel, '.git/')
                || ($gitignore !== '' && self::matchesGitignore($gitignore, $rel))
            )) {
                continue;
            }

            $scanned++;
            self::checkFilePathRules($rel, $findings);

            if ($file->getSize() <= 2_097_152 && self::isTextScannable($rel)) {
                $content = (string) @file_get_contents($abs);
                self::checkContentRules($rel, $content, $mode, $findings);
            }
        }

        return [
            'ok' => $findings === [],
            'mode' => $mode,
            'scanned_files' => $scanned,
            'findings' => $findings,
        ];
    }

    /**
     * Scans a ZIP archive by extracting to a clean temporary directory and scanning it.
     *
     * @return array{ok: bool, mode: string, scanned_files: int, findings: list<array{severity: string, rule: string, path: string, detail: string}>}
     */
    public static function scanZip(string $zipPath, string $mode = 'release'): array
    {
        if (!is_file($zipPath)) {
            throw new RuntimeException('ZIP file not found: ' . $zipPath);
        }

        $tmpDir = self::extractZipToTemp($zipPath);
        try {
            return self::scanDirectory($tmpDir, $mode);
        } finally {
            self::removeDirectoryRecursive($tmpDir);
        }
    }

    /**
     * Extracts a ZIP archive safely to a temporary directory and returns its path.
     */
    public static function extractZipToTemp(string $zipPath): string
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Cannot open ZIP archive: ' . $zipPath);
        }

        $tmpDir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/')
            . '/hb_scan_' . bin2hex(random_bytes(6));

        if (!mkdir($tmpDir, 0750, true) && !is_dir($tmpDir)) {
            $zip->close();
            throw new RuntimeException('Cannot create temp directory: ' . $tmpDir);
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $norm = str_replace('\\', '/', $name);
                if (
                    $norm === ''
                    || str_contains($norm, "\0")
                    || str_starts_with($norm, '/')
                    || preg_match('/^[A-Za-z]:/', $norm) === 1
                    || str_contains($norm, '..')
                ) {
                    throw new RuntimeException('Unsafe ZIP entry path rejected: ' . $name);
                }

                $dest = $tmpDir . '/' . rtrim($norm, '/');
                if (str_ends_with($norm, '/')) {
                    if (!is_dir($dest)) {
                        mkdir($dest, 0750, true);
                    }
                    continue;
                }

                $parent = dirname($dest);
                if (!is_dir($parent)) {
                    mkdir($parent, 0750, true);
                }
                $bytes = $zip->getFromIndex($i);
                if ($bytes === false) {
                    throw new RuntimeException('Failed reading ZIP entry: ' . $name);
                }
                file_put_contents($dest, $bytes);
            }
        } catch (\Throwable $e) {
            $zip->close();
            self::removeDirectoryRecursive($tmpDir);
            throw $e;
        }

        $zip->close();

        return $tmpDir;
    }

    /**
     * Evaluates whether a .gitignore file ignores a given relative path (supports directory-prefix inheritance).
     */
    public static function matchesGitignore(string $gitignoreContent, string $relPath): bool
    {
        $norm = self::normalizeRelPath($relPath);
        if ($norm === '') {
            return false;
        }

        $segments = explode('/', $norm);
        $prefix = '';
        $count = count($segments);

        for ($i = 0; $i < $count; $i++) {
            $prefix = $prefix === '' ? $segments[$i] : $prefix . '/' . $segments[$i];
            $isDir = $i < $count - 1;
            if (self::evaluateGitignoreTarget($gitignoreContent, $prefix, $isDir)) {
                return true;
            }
        }

        return false;
    }

    private static function evaluateGitignoreTarget(string $gitignoreContent, string $target, bool $isDir): bool
    {
        $ignored = false;
        $lines = preg_split('/\R/', $gitignoreContent) ?: [];

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $negate = false;
            if (str_starts_with($line, '!')) {
                $negate = true;
                $line = substr($line, 1);
            }

            if (self::gitPatternMatches($line, $target, $isDir)) {
                $ignored = !$negate;
            }
        }

        return $ignored;
    }

    public static function removeDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }

    /**
     * @param list<array{severity: string, rule: string, path: string, detail: string}> $findings
     */
    private static function checkFilePathRules(string $rel, array &$findings): void
    {
        $rules = [
            'runtime_config_file' => '#^config\.php$#',
            'sqlite_database_file' => '#\.(sqlite|sqlite3|sqlite-wal|sqlite-shm|db)$#i',
            'session_file' => '#(^|/)storage/sessions/(?!\.gitkeep$)#i',
            'cache_runtime_file' => '#(^|/)storage/cache/(?!\.gitkeep$)#i',
            'public_cache_file' => '#(^|/)public/cache/#i',
            'backup_file' => '#(^|/)storage/backups/(?!\.gitkeep$)#i',
            'log_file' => '#(\.log$|(^|/)storage/logs/(?!\.gitkeep$))#i',
            'upload_runtime_file' => '#(^|/)public/uploads/(?!(\.gitkeep|\.htaccess)$)#i',
            'secret_or_key_file' => '#((^|/)\.env(\.[^/]+)?$|\.(env|key|pem|p12|hbenc)$)#i',
            'os_junk_file' => '#(^|/)(__MACOSX|\.DS_Store|Thumbs\.db|desktop\.ini)$#i',
        ];

        foreach ($rules as $rule => $pattern) {
            if (preg_match($pattern, $rel) === 1) {
                $findings[] = [
                    'severity' => 'critical',
                    'rule' => $rule,
                    'path' => $rel,
                    'detail' => 'Forbidden runtime, secret, or junk file present.',
                ];
            }
        }
    }

    /**
     * @param list<array{severity: string, rule: string, path: string, detail: string}> $findings
     */
    private static function checkContentRules(string $rel, string $content, string $mode, array &$findings): void
    {
        // Avoid self-flagging regex definitions inside the scanner itself during source mode
        if ($mode !== 'release' && $rel === 'tools/lib/ReleaseSupport.php') {
            return;
        }

        $contentRules = [
            'private_key_block' => '/-----BEGIN (?:RSA|EC|OPENSSH|PGP|PRIVATE) KEY-----/',
            'openai_like_token' => '/\bsk-[A-Za-z0-9]{20,}\b/',
            'github_pat_token' => '/\b(?:ghp|gho|ghu|ghs)_[A-Za-z0-9]{20,}\b/',
            'github_fine_pat' => '/\bgithub_pat_[A-Za-z0-9_]{20,}\b/',
            'google_api_key' => '/\bAIza[0-9A-Za-z\-_]{25,}\b/',
            'aws_access_key' => '/\bAKIA[0-9A-Z]{16}\b/',
            'slack_bot_token' => '/\bxox[baprs]-[0-9A-Za-z\-]{10,}\b/',
            'non_empty_app_key_literal' => "/'app_key'\\s*=>\\s*'[A-Za-z0-9+\\/=_-]{16,}'/",
            'non_empty_indexnow_key_literal' => "/'indexnow_key'\\s*=>\\s*'[A-Za-z0-9_-]{16,}'/",
        ];

        // Fake keys in tests may be marked line by line with "secret-scan: fixture". Only under
        // tests/ and only in source mode: production code and release ZIPs get no exemptions.
        $scanned = $content;
        if ($mode === 'source' && str_starts_with($rel, 'tests/') && str_contains($content, 'secret-scan: fixture')) {
            $scanned = implode("\n", array_filter(
                explode("\n", $content),
                static fn(string $line): bool => !str_contains($line, 'secret-scan: fixture'),
            ));
        }

        foreach ($contentRules as $rule => $pattern) {
            if (preg_match($pattern, $scanned) === 1) {
                $findings[] = [
                    'severity' => 'critical',
                    'rule' => $rule,
                    'path' => $rel,
                    'detail' => 'Sensitive secret or key literal detected (redacted).',
                ];
            }
        }

        if ($mode === 'release') {
            if (preg_match_all('/[A-Za-z0-9._%+\-]+@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/', $content, $matches) > 0) {
                $allowedDomains = ['example.com', 'example.org', 'example.net', 'example.invalid', 'localhost.localdomain', 'eposta.com', 'ornek.com'];
                foreach ($matches[1] as $domain) {
                    $lower = strtolower($domain);
                    if (!in_array($lower, $allowedDomains, true)) {
                        $findings[] = [
                            'severity' => 'high',
                            'rule' => 'non_example_email_in_release',
                            'path' => $rel,
                            'detail' => 'Non-example email domain found in release artifact: @' . $lower,
                        ];
                        break;
                    }
                }
            }
        }
    }

    private static function isTextScannable(string $rel): bool
    {
        $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));

        return in_array($ext, ['php', 'json', 'sql', 'js', 'css', 'html', 'txt', 'md', 'xml', 'yml', 'yaml', 'htaccess'], true)
            || str_ends_with($rel, '.htaccess');
    }

    private static function gitPatternMatches(string $pattern, string $path, bool $isDir): bool
    {
        $anchored = str_starts_with($pattern, '/');
        $dirOnly = str_ends_with($pattern, '/');
        $clean = trim($pattern, '/');

        if ($clean === '') {
            return false;
        }

        if ($dirOnly && !$isDir) {
            return false;
        }

        $regex = self::globToRegex($clean);

        if ($anchored) {
            return preg_match('#^' . $regex . '$#', $path) === 1;
        }

        return preg_match('#(^|/)' . $regex . '$#', $path) === 1;
    }

    private static function globToRegex(string $glob): string
    {
        $out = '';
        $len = strlen($glob);
        for ($i = 0; $i < $len; $i++) {
            $ch = $glob[$i];
            if ($ch === '*') {
                $out .= '[^/]*';
            } elseif ($ch === '?') {
                $out .= '[^/]';
            } else {
                $out .= preg_quote($ch, '#');
            }
        }

        return $out;
    }
}
