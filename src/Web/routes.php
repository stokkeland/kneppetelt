<?php

/**
 * Web routes. Each handler receives (Request, App) and returns a Response.
 *
 * Reserved URL prefixes (see docs/plan/05-sharing-and-receiving.md):
 *   /s/{token}   share links (guests, token recipients, public)
 *   /r/{token}   upload requests
 *   /app/...     pages for logged-in corp users
 *   /api/...     internal JSON API
 */

declare(strict_types=1);

use Kneppetelt\Core\App;
use Kneppetelt\Core\Router;
use Kneppetelt\Web\Controllers\HomeController;

return static function (Router $router, App $app): void {
    $home = new HomeController();

    $router->get('/', [$home, 'index']);
};
