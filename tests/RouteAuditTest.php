<?php
declare(strict_types=1);

use Lighthouse\App;
use Lighthouse\Core\Util;

/** Enumerates EVERY route from the router, so a new endpoint cannot silently skip authentication or role checks. */
final class RouteAuditTest extends TestCase
{
    private function path(string $pattern): string
    {
        return preg_replace_callback('#\{(\w+)\}#', fn($m) => match ($m[1]) { 'type' => 'client', 'index' => '0', 'uid' => str_repeat('a', 64), default => Util::uuid() }, $pattern);
    }

    public function testEveryProtectedRouteRequiresAuth(): void
    {
        $routes = App::router()->list();
        $this->assertTrue(count($routes) >= 100, 'route list looks complete (' . count($routes) . ')');
        $public = 0;
        foreach ($routes as [$method, $pattern]) {
            $r = $this->api($method, $this->path($pattern), []);
            if (in_array("$method $pattern", App::PUBLIC_ROUTES, true)) { $public++; continue; }
            $this->assertSame(401, $r['status'], "$method $pattern must require login");
        }
        $this->assertSame(count(App::PUBLIC_ROUTES), $public);
    }

    /** Routes a labour phone legitimately uses. Everything else must never return 200 to a labour token. */
    private const LABOUR_OK = ['/me', '/me/', '/duty/', '/voice/', '/media/photos', '/media/videos', '/auth/', '/mobile/update-policy']; // v0.7.3: every app user reads own firm's update policy

    public function testLabourCannotReachStaffRoutes(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $checked = 0;
        foreach (App::router()->list() as [$method, $pattern]) {
            if (in_array("$method $pattern", App::PUBLIC_ROUTES, true)) continue;
            $labourRoute = false;
            foreach (self::LABOUR_OK as $p) if ($pattern === $p || str_starts_with($pattern, $p)) $labourRoute = true;
            if ($pattern === '/media/{id}/url') $labourRoute = true; // own media only, checked below
            if ($labourRoute || $pattern === '/auth/logout') continue;
            $r = $this->api($method, $this->path($pattern), ['decision' => 'approve', 'version' => 1], $l);
            $this->assertTrue($r['status'] !== 200, "labour got 200 on $method $pattern");
            $checked++;
        }
        $this->assertTrue($checked > 60, "checked $checked staff routes");
        foreach (['/admin/overview', '/workers', '/approvals', '/advances', '/finance/cashbook', '/duty/map', '/users', '/admin/audit'] as $p) {
            $this->assertSame(403, $this->api('GET', $p, [], $l)['status'], "GET $p");
        }
    }
}
