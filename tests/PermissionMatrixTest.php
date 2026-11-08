<?php
declare(strict_types=1);

use Lighthouse\App;
use Lighthouse\Core\Util;

/**
 * Empirical permission matrix: every route × {Admin, Manager (site_manager, no granted site), Driver template, Labour}.
 * Each call uses random UUIDs and an empty body, so "allowed" means the request passed authentication + role checks and
 * stopped at validation (422) / not-found (404) / success (200); "denied" means 401/403.
 * Writes JSON to $LH_MATRIX_OUT when set. Asserts the invariants that must never break.
 */
final class PermissionMatrixTest extends TestCase
{
    private function path(string $pattern): string
    {
        return preg_replace_callback('#\{(\w+)\}#', fn($m) => match ($m[1]) { 'type' => 'client', 'index' => '0', 'uid' => str_repeat('a', 64), default => Util::uuid() }, $pattern);
    }

    private static function cls(int $s): string
    {
        return match (true) { $s === 401 => 'DENY-401', $s === 403 => 'DENY-403', $s === 402 => 'DENY-402', $s === 404 => 'pass→404', $s === 405 => '405', $s === 409 => 'pass→409', $s === 422 => 'pass→422', $s === 429 => '429', $s >= 200 && $s < 300 => 'ALLOW-200', default => (string)$s };
    }

    public function testGeneratePermissionMatrix(): void
    {
        $f = $this->firm();
        $who = ['ADMIN' => $f['admin'], 'MANAGER' => $this->manager($f), 'DRIVER' => $this->manager($f, 'driver'), 'LABOUR' => $this->labour($f)];
        $rows = [];
        foreach (App::router()->list() as [$method, $pattern]) {
            if (in_array("$method $pattern", App::PUBLIC_ROUTES, true)) { $rows[] = ['route' => "$method $pattern", 'public' => true]; continue; }
            if (in_array($pattern, ['/auth/logout'], true)) { $rows[] = ['route' => "$method $pattern", 'note' => 'skipped: would end the session']; continue; }
            $row = ['route' => "$method $pattern"];
            foreach ($who as $role => $w) {
                $r = $this->api($method, $this->path($pattern), [], $w);
                $row[$role] = self::cls($r['status']);
            }
            $rows[] = $row;
        }
        // invariants
        $byRoute = [];
        foreach ($rows as $r) $byRoute[$r['route']] = $r;
        foreach (['POST /admin/settings', 'POST /workers/{id}/rate', 'POST /users/{id}/secret', 'GET /admin/security-check', 'POST /users/{id}/capabilities', 'POST /admin/ai', 'GET /users', 'POST /admin/devices/{id}/decide', 'POST /advances/pay', 'POST /payroll/settle', 'GET /finance/cashbook', 'GET /finance/trial-balance', 'POST /workers'] as $adminOnly) {
            foreach (['MANAGER', 'DRIVER', 'LABOUR'] as $role) $this->assertTrue(str_starts_with($byRoute[$adminOnly][$role], 'DENY'), "$role must be denied $adminOnly (got {$byRoute[$adminOnly][$role]})");
        }
        foreach ($rows as $r) {
            if (!isset($r['LABOUR'])) continue;
            $labourOk = str_starts_with($r['route'], 'GET /me') || str_starts_with($r['route'], 'POST /me') || str_contains($r['route'], '/duty/') || str_contains($r['route'], '/voice/') || str_contains($r['route'], '/media/') || str_contains($r['route'], '/auth/') || $r['route'] === 'GET /mobile/update-policy'; // own firm's app update policy (read only)
            if (!$labourOk) $this->assertTrue($r['LABOUR'] !== 'ALLOW-200', "labour got 200 on {$r['route']}");
        }
        foreach (['GET /workers/{id}/ledger', 'GET /payroll/preview', 'GET /finance/cashbook'] as $pay) $this->assertTrue(str_starts_with($byRoute[$pay]['DRIVER'], 'DENY'), "driver must not see pay: $pay");
        if ($out = getenv('LH_MATRIX_OUT')) file_put_contents($out, json_encode(['generated_at' => gmdate('c'), 'legend' => 'DENY-401/403/402 = refused before any data access; pass→422/404/409 = role allowed, request then failed validation/lookup (random ids, empty body); ALLOW-200 = succeeded with empty input', 'rows' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->assertTrue(count($rows) >= 100);
    }
}
