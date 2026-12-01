<?php

declare(strict_types=1);

use Core\App;
use Core\Event;
use Core\Plugins\PluginManifest;

/**
 * Reference plugin entry point demonstrating the Event::filter() hook API.
 */
return static function (App $app, PluginManifest $plugin): void {
    Event::filter('content.render', static function (string $html) use ($plugin): string {
        return $html . "\n<!-- plugin:" . $plugin->slug . '@' . $plugin->version . ' -->';
    }, priority: 30);
};
