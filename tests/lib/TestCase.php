<?php
declare(strict_types=1);

use Lighthouse\App;
use Lighthouse\Core\{Clock, Config, Db, Request, Util};
use Lighthouse\Modules\Setup;

final class AssertionFailed extends \RuntimeException {}
final class SkipTest extends \RuntimeException {}

/**
 * Base class: every test talks to the REAL router (App::handle) with Request objects, so authentication, device binding,
 * permissions and tenant checks are exercised exactly as over HTTP. The database is wiped between tests.
 */
abstract class TestCase
{
    private static int $phoneSeq = 100000;
    private static int $ipSeq = 1;
    public static string $driver = 'mysql';

    public function setUp(): void {}

    // ------------------------------------------------------------------ assertions
    protected function assertTrue(mixed $v, string $msg = ''): void { if ($v !== true) throw new AssertionFailed($msg ?: 'expected true, got ' . var_export($v, true)); }
    protected function assertFalse(mixed $v, string $msg = ''): void { if ($v !== false) throw new AssertionFailed($msg ?: 'expected false, got ' . var_export($v, true)); }
    protected function assertSame(mixed $exp, mixed $act, string $msg = ''): void
    {
        if ($exp !== $act) throw new AssertionFailed(($msg ? "$msg: " : '') . 'expected ' . self::show($exp) . ', got ' . self::show($act));
    }
    protected function assertContains(mixed $needle, array $hay, string $msg = ''): void { if (!in_array($needle, $hay, true)) throw new AssertionFailed(($msg ? "$msg: " : '') . self::show($needle) . ' not in ' . self::show($hay)); }
    protected function assertStatus(int $code, array $res, string $msg = ''): array
    {
        if ($res['status'] !== $code) throw new AssertionFailed(($msg ? "$msg: " : '') . "expected HTTP $code, got {$res['status']} " . self::show($res['body']['error'] ?? $res['body']));
        return $res['body']['data'] ?? $res['body'];
    }
    protected function assertDenied(array $res, string $msg = ''): void
    {
        if (!in_array($res['status'], [401, 403, 404], true)) throw new AssertionFailed(($msg ? "$msg: " : '') . "expected 401/403/404, got {$res['status']} " . self::show($res['body']));
    }
    protected function assertError(string $code, array $res, string $msg = ''): void
    {
        $got = $res['body']['error']['code'] ?? null;
        if ($got !== $code) throw new AssertionFailed(($msg ? "$msg: " : '') . "expected error $code, got HTTP {$res['status']} " . self::show($res['body']));
    }
    protected function assertStringNotContains(string $needle, string $hay, string $msg = ''): void { if (str_contains($hay, $needle)) throw new AssertionFailed($msg ?: "unexpected '$needle' found"); }
    protected function assertThrows(callable $fn, string $contains = '', string $msg = ''): \Throwable
    {
        try { $fn(); } catch (\Throwable $e) {
            if ($contains !== '' && !str_contains($e->getMessage(), $contains)) throw new AssertionFailed(($msg ? "$msg: " : '') . "exception '{$e->getMessage()}' does not contain '$contains'");
            return $e;
        }
        throw new AssertionFailed($msg ?: 'expected an exception');
    }
    private static function show(mixed $v): string { $s = json_encode($v, JSON_UNESCAPED_UNICODE); return mb_strlen((string)$s) > 400 ? mb_substr((string)$s, 0, 400) . '…' : (string)$s; }

    // ------------------------------------------------------------------ HTTP-level calls through the real router
    /** @return array{status:int, body:array, headers:array, file:?string} */
    protected function api(string $method, string $path, array $body = [], ?array $who = null, array $headers = [], array $query = [], array $files = [], ?string $ip = null): array
    {
        $h = [];
        if ($who) {
            $h['authorization'] = 'Bearer ' . $who['token'];
            if (!empty($who['device'])) $h['x-device-id'] = $who['device'];
        }
        foreach ($headers as $k => $v) $h[strtolower($k)] = $v;
        if (!isset($h['idempotency-key']) && $method === 'POST') $h['idempotency-key'] = 'k-' . bin2hex(random_bytes(8));
        $req = new Request($method, $path, $query, $body, $h, $files, $ip ?? '10.0.' . intdiv(self::$ipSeq, 250) % 250 . '.' . (self::$ipSeq++ % 250 + 1));
        $resp = App::handle($req);
        return ['status' => $resp->status, 'body' => $resp->body, 'headers' => $resp->headers, 'file' => $resp->rawFile];
    }
    protected function ok(string $method, string $path, array $body = [], ?array $who = null, array $headers = [], array $query = []): array
    {
        return $this->assertStatus(200, $this->api($method, $path, $body, $who, $headers, $query), "$method $path");
    }

    // ------------------------------------------------------------------ fixtures
    public static function phone(): string { return '9' . str_pad((string)(self::$phoneSeq++), 9, '0', STR_PAD_LEFT); }

    /** New firm with an active Admin (password set, no forced change). Returns ['tid','slug','admin'=>who]. */
    protected function firm(string $slug = 'firm-a', array $settings = []): array
    {
        $tid = Setup::createTenant($slug, "फर्म $slug", "Firm $slug", null, $settings);
        $phone = self::phone();
        $uid = Setup::addUser($tid, $phone, 'Admin ' . $slug, 'ADMIN', [], null, 'AdminPass123', false);
        $admin = $this->loginWeb($slug, $phone, 'AdminPass123');
        $admin['user_id'] = $uid;
        return ['tid' => $tid, 'slug' => $slug, 'admin' => $admin];
    }

    protected function loginWeb(string $slug, string $phone, string $secret): array
    {
        $d = $this->ok('POST', '/auth/login', ['firm' => $slug, 'phone' => $phone, 'secret' => $secret, 'client' => 'web']);
        return ['token' => $d['token'], 'phone' => $phone, 'slug' => $slug, 'user' => $d['user']];
    }

    protected function loginMobile(string $slug, string $phone, string $secret, ?string $device = null): array
    {
        $device ??= 'install-' . bin2hex(random_bytes(10));
        $d = $this->ok('POST', '/auth/login', ['firm' => $slug, 'phone' => $phone, 'secret' => $secret, 'client' => 'mobile', 'install_id' => $device, 'device_label' => 'Test phone']);
        return ['token' => $d['token'], 'device' => $device, 'phone' => $phone, 'slug' => $slug, 'user' => $d['user']];
    }

    /** Labour worker with a PIN login, logged in on a bound phone. */
    protected function labour(array $firm, int $ratePaise = 80000, string $name = 'राम'): array
    {
        $phone = self::phone();
        $pin = '4' . substr(str_shuffle('1235678901'), 0, 5);
        $d = $this->ok('POST', '/workers', ['name_hi' => $name, 'name_en' => 'Ram', 'phone' => $phone, 'rate_paise' => $ratePaise, 'rate_from' => '2026-01-01', 'create_login' => 1, 'pin' => $pin], $firm['admin']);
        $who = $this->loginMobile($firm['slug'], $phone, $pin);
        return $who + ['worker_id' => $d['worker']['id'], 'user_id' => $d['user_id'], 'pin' => $pin];
    }

    /** Worker without phone / login (feature-phone or none). */
    protected function worker(array $firm, int $ratePaise = 80000, string $name = 'श्याम'): string
    {
        return $this->ok('POST', '/workers', ['name_hi' => $name, 'phone_type' => 'NONE', 'rate_paise' => $ratePaise, 'rate_from' => '2026-01-01'], $firm['admin'])['worker']['id'];
    }

    /** Manager (web login) with capabilities; forced first password change is completed. */
    protected function manager(array $firm, string $template = 'site_manager', array $extra = [], bool $mobile = false): array
    {
        $phone = self::phone();
        $d = $this->ok('POST', '/staff', ['role' => 'MANAGER', 'name' => 'Manager', 'phone' => $phone, 'password' => 'TempPass123', 'template' => $template, 'capabilities' => $extra], $firm['admin']);
        $who = $mobile ? $this->loginMobile($firm['slug'], $phone, 'TempPass123') : $this->loginWeb($firm['slug'], $phone, 'TempPass123');
        $this->ok('POST', '/auth/secret/change', ['current' => 'TempPass123', 'new' => 'MgrPass4567'], $who);
        return $who + ['user_id' => $d['user_id']];
    }

    /** Venue + event + site for "today". Returns ids. */
    protected function site(array $firm, string $venue = 'Royal Garden', ?array $by = null, float $lat = 27.5530, float $lng = 76.6346, ?string $vendor = null): array
    {
        $by ??= $firm['admin'];
        $v = $this->ok('POST', '/venues', ['name_hi' => $venue, 'name_en' => $venue, 'lat' => $lat, 'lng' => $lng, 'radius_m' => 150], $by)['venue'];
        $e = $this->ok('POST', '/events', ['title' => "Wedding at $venue", 'start_date' => '2026-11-10', 'end_date' => '2026-11-11'], $by)['event'];
        $s = $this->ok('POST', '/sites', ['event_id' => $e['id'], 'venue_id' => $v['id'], 'starts_at' => '2026-11-10T02:00:00Z', 'ends_at' => '2026-11-11T18:00:00Z'] + ($vendor ? ['vendor_party_id' => $vendor] : []), $by)['site'];
        return ['venue_id' => $v['id'], 'event_id' => $e['id'], 'site_id' => $s['id']];
    }

    protected function item(array $firm, string $sku = 'PAR64', string $nameHi = 'पार लाइट', string $cat = 'PAR'): string
    {
        return $this->ok('POST', '/items', ['sku' => $sku, 'name_hi' => $nameHi, 'name_en' => 'PAR light', 'category' => $cat, 'aliases' => ['par', 'पार']], $firm['admin'])['item']['id'];
    }
    protected function vehicle(array $firm, string $reg = 'RJ02AB1234'): string { return $this->ok('POST', '/vehicles', ['reg_no' => $reg, 'label' => 'Tata Ace'], $firm['admin'])['vehicle']['id']; }
    protected function party(array $firm, string $kind, string $name): string { return $this->ok('POST', '/parties', ['kind' => $kind, 'name' => $name], $firm['admin'])['party']['id']; }

    protected function assign(array $firm, string $workerId, string $siteId, string $shift = 'DAY', string $date = '2026-11-10'): void
    {
        $this->ok('POST', '/assignments', ['worker_id' => $workerId, 'event_site_id' => $siteId, 'business_date' => $date, 'shift_kind' => $shift], $firm['admin']);
    }

    protected function onDuty(array $who, ?float $lat = 27.5531, ?float $lng = 76.6347): array
    {
        return $this->ok('POST', '/duty/start', ['consent' => \Lighthouse\Modules\Duty::CONSENT_VERSION] + ($lat !== null ? ['lat' => $lat, 'lng' => $lng, 'accuracy_m' => 12] : []), $who);
    }

    protected function db(): Db { return Db::get(); }

    /** Marks the install as having a confirmed protection check (normally done by the installer on the live host). */
    protected function installState(bool $protectionOk = true): void
    {
        Db::get()->insert('install_state', ['id' => 1, 'installed_at' => Clock::nowSql(), 'installed_by' => 'test@example.com', 'protection_check_json' => null,
            'last_protection_ok_at' => $protectionOk ? Clock::nowSql() : null, 'last_protection_fail_at' => null]);
    }

    protected function tmpDir(string $prefix): string
    {
        $d = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(5));
        mkdir($d, 0700, true);
        return $d;
    }

    /** Sample JPEG on disk (for photo uploads). */
    protected function jpeg(): array
    {
        $img = imagecreatetruecolor(64, 48); imagefill($img, 0, 0, imagecolorallocate($img, 200, 120, 30));
        $f = tempnam(sys_get_temp_dir(), 'lhimg'); imagejpeg($img, $f, 80); imagedestroy($img);
        return ['file' => ['name' => 'p.jpg', 'type' => 'image/jpeg', 'tmp_name' => $f, 'error' => UPLOAD_ERR_OK, 'size' => filesize($f)]];
    }
}
