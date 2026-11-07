<?php
declare(strict_types=1);
namespace Lighthouse\Core;

final class Router
{
    /** @var array<int,array{0:string,1:string,2:callable,3:array}> */
    private array $routes = [];
    public function add(string $method, string $pattern, callable $handler, array $opts = []): void
    {
        $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[A-Za-z0-9\-_]+)', $pattern) . '$#';
        $this->routes[] = [$method, $re, $handler, $opts, $pattern];
    }
    /** @return array<int,array{0:string,1:string}> method + pattern (for the route-audit test) */
    public function list(): array { return array_map(fn($r) => [$r[0], $r[4]], $this->routes); }
    public function get(string $p, callable $h, array $o = []): void { $this->add('GET', $p, $h, $o); }
    public function post(string $p, callable $h, array $o = []): void { $this->add('POST', $p, $h, $o); }
    /** @return array{0:callable,1:array,2:array}|null */
    public function match(Request $r): ?array
    {
        $pathFound = false;
        foreach ($this->routes as [$m, $re, $h, $o, $_]) {
            if (preg_match($re, $r->path, $mm)) {
                $pathFound = true;
                if ($m !== $r->method) continue;
                return [$h, array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY), $o];
            }
        }
        if ($pathFound) throw new HttpError(405, 'method_not_allowed', 'यह तरीका मान्य नहीं है।', 'Method not allowed');
        return null;
    }
}
