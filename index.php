<?php

/**
 * Kneppetelt front controller: the only PHP file reachable from the web.
 *
 * Copyright (C) J.T. Stokkeland. Licensed under the GNU AGPL v3.0.
 * Source: https://github.com/stokkeland/kneppetelt
 */

declare(strict_types=1);

// PHP's built-in development server (`php -S localhost:8080 index.php`) has no
// .htaccess, so mimic it: serve only files in assets/ and themes/ directly.
if (PHP_SAPI === 'cli-server') {
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $static = '#^/(assets|themes)/[A-Za-z0-9_./-]+\.(css|js|png|jpe?g|gif|svg|webp|ico|woff2?)$#';
    if (preg_match($static, $path) === 1 && !str_contains($path, '..') && is_file(__DIR__ . $path)) {
        return false;
    }
}

require __DIR__ . '/src/bootstrap.php';

// Set by the root .htaccess; used only until app.base_url is configured.
$fallbackBase = (string) ($_SERVER['REDIRECT_KNEPPETELT_BASE'] ?? $_SERVER['KNEPPETELT_BASE'] ?? '');

\Kneppetelt\Core\App::create(__DIR__, $fallbackBase)->run();
