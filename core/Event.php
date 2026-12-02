<?php

declare(strict_types=1);

namespace Core;

use Throwable;

/**
 * Priority-ordered, zero-dependency Action (Event) and Filter (Hook) dispatcher.
 *
 * Lower priority values execute first (e.g. priority 5 runs before priority 10).
 * Equal priorities preserve registration order (FIFO).
 */
final class Event
{
    /**
     * @var array<string, list<array{id: string, callback: callable, priority: int, order: int, once: bool, owner: ?string}>>
     */
    private static array $listeners = [];

    /**
     * @var array<string, list<array{id: string, callback: callable, priority: int, order: int, owner: ?string}>>
     */
    private static array $filters = [];

    /** @var array<string, bool> */
    private static array $listenersSorted = [];

    /** @var array<string, bool> */
    private static array $filtersSorted = [];

    /** @var array<string, int> */
    private static array $dispatchCounts = [];

    private static int $sequence = 0;

    private static ?string $currentOwner = null;

    /** @var (callable(string, Throwable, string): void)|null */
    private static mixed $ownerExceptionHandler = null;

    public static function setCurrentOwner(?string $owner): void
    {
        self::$currentOwner = $owner !== null && $owner !== '' ? $owner : null;
    }

    /**
     * @param (callable(string, Throwable, string): void)|null $handler
     */
    public static function setOwnerExceptionHandler(?callable $handler): void
    {
        self::$ownerExceptionHandler = $handler;
    }

    /**
     * Registers an action listener for an event (supports wildcard patterns like "post.*" or "*").
     *
     * @return string Unique listener ID for selective removal via forget().
     */
    public static function listen(
        string $event,
        callable $listener,
        int $priority = 10,
        bool $once = false,
    ): string {
        $name = trim($event);
        $id = 'evt_' . (++self::$sequence);

        self::$listeners[$name][] = [
            'id' => $id,
            'callback' => $listener,
            'priority' => $priority,
            'order' => self::$sequence,
            'once' => $once,
            'owner' => self::$currentOwner,
        ];
        self::$listenersSorted[$name] = false;

        return $id;
    }

    /**
     * Registers a one-time action listener that automatically unregisters after its first execution.
     */
    public static function once(string $event, callable $listener, int $priority = 10): string
    {
        return self::listen($event, $listener, $priority, true);
    }

    /**
     * Dispatches an event to all matching listeners in ascending priority order.
     *
     * @return list<mixed> Non-null return values collected from listeners.
     */
    public static function dispatch(string $event, mixed ...$payload): array
    {
        $name = trim($event);
        self::$dispatchCounts[$name] = (self::$dispatchCounts[$name] ?? 0) + 1;

        $matched = self::resolveMatchingListeners($name);
        if ($matched === []) {
            return [];
        }

        $results = [];
        foreach ($matched as $entry) {
            if ($entry['once']) {
                self::forget($entry['source'], $entry['id']);
            }

            $owner = $entry['owner'] ?? null;
            if ($owner !== null && self::$ownerExceptionHandler !== null) {
                try {
                    $result = ($entry['callback'])(...$payload);
                    if ($result !== null) {
                        $results[] = $result;
                    }
                } catch (Throwable $e) {
                    (self::$ownerExceptionHandler)($owner, $e, $name);
                }
                continue;
            }

            $result = ($entry['callback'])(...$payload);
            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }

    /**
     * Dispatches an event while isolating listener exceptions (used by plugin/Panic Shield boundaries).
     *
     * @param callable(Throwable, string, string): void $onError Receives ($exception, $eventName, $listenerId).
     * @return list<mixed>
     */
    public static function dispatchIsolated(string $event, callable $onError, mixed ...$payload): array
    {
        $name = trim($event);
        self::$dispatchCounts[$name] = (self::$dispatchCounts[$name] ?? 0) + 1;

        $matched = self::resolveMatchingListeners($name);
        if ($matched === []) {
            return [];
        }

        $results = [];
        foreach ($matched as $entry) {
            if ($entry['once']) {
                self::forget($entry['source'], $entry['id']);
            }

            try {
                $result = ($entry['callback'])(...$payload);
                if ($result !== null) {
                    $results[] = $result;
                }
            } catch (Throwable $e) {
                $onError($e, $name, $entry['id']);
            }
        }

        return $results;
    }

    /**
     * Registers a value-transforming filter hook with priority ordering.
     *
     * @return string Unique filter ID for selective removal via forgetFilter().
     */
    public static function filter(string $hook, callable $callback, int $priority = 10): string
    {
        $name = trim($hook);
        $id = 'flt_' . (++self::$sequence);

        self::$filters[$name][] = [
            'id' => $id,
            'callback' => $callback,
            'priority' => $priority,
            'order' => self::$sequence,
            'owner' => self::$currentOwner,
        ];
        self::$filtersSorted[$name] = false;

        return $id;
    }

    /**
     * Pipes a value through all registered filters for a hook in ascending priority order.
     */
    public static function apply(string $hook, mixed $value, mixed ...$args): mixed
    {
        $name = trim($hook);
        $matched = self::resolveMatchingFilters($name);

        if ($matched === []) {
            return $value;
        }

        $current = $value;
        foreach ($matched as $entry) {
            $owner = $entry['owner'] ?? null;
            if ($owner !== null && self::$ownerExceptionHandler !== null) {
                try {
                    $current = ($entry['callback'])($current, ...$args);
                } catch (Throwable $e) {
                    (self::$ownerExceptionHandler)($owner, $e, $name);
                }
                continue;
            }
            $current = ($entry['callback'])($current, ...$args);
        }

        return $current;
    }

    /**
     * Applies filters while isolating exceptions so a faulty filter preserves the last valid value.
     *
     * @param callable(Throwable, string, string): void $onError
     */
    public static function applyIsolated(
        string $hook,
        mixed $value,
        callable $onError,
        mixed ...$args,
    ): mixed {
        $name = trim($hook);
        $matched = self::resolveMatchingFilters($name);

        if ($matched === []) {
            return $value;
        }

        $current = $value;
        foreach ($matched as $entry) {
            try {
                $current = ($entry['callback'])($current, ...$args);
            } catch (Throwable $e) {
                $onError($e, $name, $entry['id']);
            }
        }

        return $current;
    }

    public static function hasListeners(string $event): bool
    {
        return self::resolveMatchingListeners(trim($event)) !== [];
    }

    public static function hasFilters(string $hook): bool
    {
        return self::resolveMatchingFilters(trim($hook)) !== [];
    }

    public static function listenerCount(string $event): int
    {
        return count(self::resolveMatchingListeners(trim($event)));
    }

    public static function filterCount(string $hook): int
    {
        return count(self::resolveMatchingFilters(trim($hook)));
    }

    /**
     * Removes either a single listener by ID or all listeners registered under an event name.
     */
    public static function forget(string $event, ?string $id = null): void
    {
        $name = trim($event);
        if (!isset(self::$listeners[$name])) {
            return;
        }

        if ($id === null) {
            unset(self::$listeners[$name], self::$listenersSorted[$name]);
            return;
        }

        self::$listeners[$name] = array_values(array_filter(
            self::$listeners[$name],
            static fn(array $entry): bool => $entry['id'] !== $id,
        ));

        if (self::$listeners[$name] === []) {
            unset(self::$listeners[$name], self::$listenersSorted[$name]);
        }
    }

    /**
     * Removes either a single filter by ID or all filters registered under a hook name.
     */
    public static function forgetFilter(string $hook, ?string $id = null): void
    {
        $name = trim($hook);
        if (!isset(self::$filters[$name])) {
            return;
        }

        if ($id === null) {
            unset(self::$filters[$name], self::$filtersSorted[$name]);
            return;
        }

        self::$filters[$name] = array_values(array_filter(
            self::$filters[$name],
            static fn(array $entry): bool => $entry['id'] !== $id,
        ));

        if (self::$filters[$name] === []) {
            unset(self::$filters[$name], self::$filtersSorted[$name]);
        }
    }

    /**
     * Returns dispatch counts per event name (useful for diagnostics and testing).
     *
     * @return array<string, int>
     */
    public static function dispatchCounts(): array
    {
        return self::$dispatchCounts;
    }

    /**
     * Resets all listeners, filters, and counters.
     */
    public static function clear(): void
    {
        self::$listeners = [];
        self::$filters = [];
        self::$listenersSorted = [];
        self::$filtersSorted = [];
        self::$dispatchCounts = [];
        self::$sequence = 0;
        self::$currentOwner = null;
        self::$ownerExceptionHandler = null;
    }

    /**
     * @return list<array{id: string, callback: callable, priority: int, order: int, once: bool, source: string}>
     */
    private static function resolveMatchingListeners(string $event): array
    {
        $collected = [];

        foreach (self::$listeners as $registered => $entries) {
            if ($registered !== $event && !self::matchesWildcard($registered, $event)) {
                continue;
            }

            if (!(self::$listenersSorted[$registered] ?? false)) {
                self::sortEntries(self::$listeners[$registered]);
                self::$listenersSorted[$registered] = true;
            }

            foreach (self::$listeners[$registered] as $entry) {
                $entry['source'] = $registered;
                $collected[] = $entry;
            }
        }

        if (count($collected) > 1) {
            self::sortEntries($collected);
        }

        return $collected;
    }

    /**
     * @return list<array{id: string, callback: callable, priority: int, order: int}>
     */
    private static function resolveMatchingFilters(string $hook): array
    {
        $collected = [];

        foreach (self::$filters as $registered => $entries) {
            if ($registered !== $hook && !self::matchesWildcard($registered, $hook)) {
                continue;
            }

            if (!(self::$filtersSorted[$registered] ?? false)) {
                self::sortEntries(self::$filters[$registered]);
                self::$filtersSorted[$registered] = true;
            }

            foreach (self::$filters[$registered] as $entry) {
                $collected[] = $entry;
            }
        }

        if (count($collected) > 1) {
            self::sortEntries($collected);
        }

        return $collected;
    }

    /**
     * @param list<array{priority: int, order: int}> $entries
     */
    private static function sortEntries(array &$entries): void
    {
        usort(
            $entries,
            static fn(array $a, array $b): int => ($a['priority'] <=> $b['priority']) ?: ($a['order'] <=> $b['order']),
        );
    }

    private static function matchesWildcard(string $pattern, string $subject): bool
    {
        if (!str_contains($pattern, '*')) {
            return false;
        }

        if ($pattern === '*') {
            return true;
        }

        $escaped = preg_quote($pattern, '#');
        $regex = '#^' . str_replace('\*', '.*', $escaped) . '$#';

        return preg_match($regex, $subject) === 1;
    }
}
