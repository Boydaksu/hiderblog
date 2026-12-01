<?php

declare(strict_types=1);

/**
 * Test-only module switchboard: turns every frozen module back on so the existing security
 * suites keep covering that code (it stays in the repo and can be re-enabled).
 * Default-off behaviour is covered separately by tests/modules/module_registry_test.php.
 */
return [
    'ai' => true,
    'api' => true,
    'webhooks' => true,
    'updater' => true,
    'plugins' => true,
    'paywall' => true,
    's3' => true,
    'og_image' => true,
    'speculation' => true,
    'decay' => true,
];
