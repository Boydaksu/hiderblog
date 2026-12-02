<?php

declare(strict_types=1);

namespace Core;

/**
 * Zero-dependency PSR-4 Autoloader for PHP 8.4+.
 */
final class Autoloader
{
    /** @var array<string, list<string>> */
    public private(set) array $prefixes = [];

    public private(set) bool $registered = false;

    /**
     * Registers default project PSR-4 namespace mappings for the given root path.
     */
    public static function registerDefaults(string $rootPath): self
    {
        $root = rtrim(str_replace('\\', '/', $rootPath), '/');
        $loader = new self();
        $loader->addNamespace('Core', $root . '/core');
        $loader->addNamespace('Modules\\Analytics', $root . '/modules/analytics');
        $loader->addNamespace('Modules\\WpImporter', $root . '/modules/wp_importer');
        $loader->addNamespace('Modules\\Ads', $root . '/modules/ads');
        $loader->addNamespace('Modules\\Affiliate', $root . '/modules/affiliate');
        $loader->addNamespace('Modules\\AiAssistant', $root . '/modules/ai_assistant');
        $loader->addNamespace('Modules\\Newsletter', $root . '/modules/newsletter');
        $loader->addNamespace('Modules\\Webhooks', $root . '/modules/webhooks');
        $loader->addNamespace('Modules\\Contact', $root . '/modules/contact');
        $loader->addNamespace('Modules\\Reactions', $root . '/modules/reactions');
        $loader->addNamespace('Modules\\CodeEmbeds', $root . '/modules/code_embeds');
        $loader->addNamespace('Modules', $root . '/modules');
        $loader->addNamespace('Plugins', $root . '/plugins');
        $loader->addNamespace('Themes', $root . '/themes');
        $loader->register();

        return $loader;
    }

    /**
     * Adds a base directory for a namespace prefix.
     */
    public function addNamespace(string $prefix, string $baseDir, bool $prepend = false): self
    {
        $normalizedPrefix = trim($prefix, '\\') . '\\';
        $normalizedDir = rtrim(str_replace('\\', '/', $baseDir), '/') . '/';

        $this->prefixes[$normalizedPrefix] ??= [];

        if (!in_array($normalizedDir, $this->prefixes[$normalizedPrefix], true)) {
            if ($prepend) {
                array_unshift($this->prefixes[$normalizedPrefix], $normalizedDir);
            } else {
                $this->prefixes[$normalizedPrefix][] = $normalizedDir;
            }
        }

        return $this;
    }

    /**
     * Registers this autoloader with the SPL autoload stack.
     */
    public function register(bool $prepend = false): void
    {
        if ($this->registered) {
            return;
        }

        spl_autoload_register($this->loadClass(...), true, $prepend);
        $this->registered = true;
    }

    /**
     * Unregisters this autoloader from the SPL autoload stack.
     */
    public function unregister(): void
    {
        if (!$this->registered) {
            return;
        }

        spl_autoload_unregister($this->loadClass(...));
        $this->registered = false;
    }

    /**
     * Resolves and loads the file corresponding to a fully-qualified class name.
     */
    public function loadClass(string $class): bool
    {
        $normalizedClass = ltrim($class, '\\');
        if ($normalizedClass === '' || str_contains($normalizedClass, '..') || str_contains($normalizedClass, "\0")) {
            return false;
        }

        $prefix = $normalizedClass;

        while (($pos = strrpos($prefix, '\\')) !== false) {
            $namespacePrefix = substr($normalizedClass, 0, $pos + 1);
            $relativeClass = substr($normalizedClass, $pos + 1);

            if ($this->requireMappedFile($namespacePrefix, $relativeClass)) {
                return true;
            }

            $prefix = rtrim($namespacePrefix, '\\');
        }

        return false;
    }

    /**
     * Attempts to require the mapped file for a namespace prefix and relative class name.
     */
    private function requireMappedFile(string $prefix, string $relativeClass): bool
    {
        if (!isset($this->prefixes[$prefix])) {
            return false;
        }

        $relativePath = str_replace('\\', '/', $relativeClass) . '.php';

        foreach ($this->prefixes[$prefix] as $baseDir) {
            $file = $baseDir . $relativePath;
            if (is_file($file)) {
                require $file;
                return true;
            }
        }

        return false;
    }
}
