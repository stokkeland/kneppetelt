<?php

declare(strict_types=1);

namespace Kneppetelt\Tests\Unit;

use Kneppetelt\Core\RouteMatch;
use Kneppetelt\Core\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function testMatchesStaticAndParameterRoutes(): void
    {
        $router = new Router();
        $home = static fn () => 'home';
        $share = static fn () => 'share';
        $router->get('/', $home);
        $router->get('/s/{token}', $share);

        $match = $router->match('GET', '/');
        $this->assertSame(RouteMatch::FOUND, $match->status);
        $this->assertSame($home, $match->handler);

        $match = $router->match('GET', '/s/AbC-_123');
        $this->assertSame(RouteMatch::FOUND, $match->status);
        $this->assertSame(['token' => 'AbC-_123'], $match->params);
    }

    public function testParameterDoesNotCrossSlashesUnlessAllowed(): void
    {
        $router = new Router();
        $router->get('/s/{token}', static fn () => null);
        $router->get('/app/spaces/{slug}/{path:.*}', static fn () => null);

        $this->assertSame(RouteMatch::NOT_FOUND, $router->match('GET', '/s/a/b')->status);

        $match = $router->match('GET', '/app/spaces/accounting/2026/reports/q1.pdf');
        $this->assertSame(['slug' => 'accounting', 'path' => '2026/reports/q1.pdf'], $match->params);
    }

    public function testHeadIsAllowedForGetRoutes(): void
    {
        $router = new Router();
        $router->get('/', static fn () => null);

        $this->assertSame(RouteMatch::FOUND, $router->match('HEAD', '/')->status);
    }

    public function testWrongMethodReportsAllowedMethods(): void
    {
        $router = new Router();
        $router->get('/', static fn () => null);

        $match = $router->match('POST', '/');
        $this->assertSame(RouteMatch::METHOD_NOT_ALLOWED, $match->status);
        $this->assertSame(['GET', 'HEAD'], $match->allowedMethods);
    }

    public function testLiteralCharactersAreEscaped(): void
    {
        $router = new Router();
        $router->get('/health.json', static fn () => null);

        $this->assertSame(RouteMatch::FOUND, $router->match('GET', '/health.json')->status);
        $this->assertSame(RouteMatch::NOT_FOUND, $router->match('GET', '/healthXjson')->status);
    }
}
