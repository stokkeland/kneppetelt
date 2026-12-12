<?php

declare(strict_types=1);

namespace Kneppetelt\Web\Controllers;

use Kneppetelt\Core\App;
use Kneppetelt\Core\Request;
use Kneppetelt\Core\Response;

/** The start page. In phase 1 this becomes the login page / dashboard. */
final class HomeController
{
    public function index(Request $request, App $app): Response
    {
        return $app->render('home');
    }
}
