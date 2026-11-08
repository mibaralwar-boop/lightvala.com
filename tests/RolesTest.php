<?php
declare(strict_types=1);

/** Exactly three firm roles. Manager = limited capabilities + site scope; driver = manager capability template. */
final class RolesTest extends TestCase
{
    public function testOnlyThreeRolesAndDriverIsNotARole(): void
    {
        $f = $this->firm();
        $r = $this->api('POST', '/staff', ['role' => 'DRIVER', 'name' => 'D', 'phone' => self::phone(), 'password' => 'TempPass123'], $f['admin']);
        $this->assertSame(422, $r['status'], 'DRIVER is not a role');
        $this->assertSame(422, $this->api('POST', '/staff', ['role' => 'LABOUR', 'name' => 'L', 'phone' => self::phone(), 'password' => 'TempPass123'], $f['admin'])['status']);
        $d = $this->manager($f, 'driver');
        $this->assertSame('MANAGER', $d['user']['role']);
        $this->assertSame(\Lighthouse\Auth\Perm::TEMPLATES['driver'], $this->db()->val('SELECT capabilities_json FROM users WHERE id = ?', [$d['user_id']]) ? json_decode($this->db()->val('SELECT capabilities_json FROM users WHERE id = ?', [$d['user_id']]), true) : null);
        $bad = $this->api('POST', "/users/{$d['user_id']}/capabilities", ['capabilities' => ['settings.edit']], $f['admin']);
        $this->assertSame(422, $bad['status'], 'admin-only powers are not grantable capabilities');
    }

    public function testManagerLimits(): void
    {
        $f = $this->firm();
        $m = $this->manager($f);
        $w = $this->worker($f);
        $calls = [
            ['POST', '/admin/settings', ['day_shift_start' => '07:00'], 'settings'],
            ['POST', "/workers/$w/rate", ['rate_paise' => 99900, 'effective_from' => '2026-11-01'], 'wage rate'],
            ['POST', "/users/{$f['admin']['user_id']}/secret", ['secret' => 'Hijack12345'], 'password reset'],
            ['GET', '/admin/security-check', [], 'security check'],
            ['POST', '/finance/vendor-payment', ['party_id' => $this->party($f, 'VENDOR', 'V'), 'amount_paise' => 1000, 'account' => 'CASH'], 'money without finance.post'],
            ['GET', '/users', [], 'users list'],
            ['POST', "/users/{$m['user_id']}/capabilities", ['capabilities' => ['finance.post']], 'self-grant'],
            ['POST', '/admin/ai', ['provider' => 'openai'], 'AI config'],
            ['POST', '/advances/pay', ['worker_id' => $w, 'amount_paise' => 10000, 'pay_account' => 'CASH'], 'pay advance'],
            ['GET', "/workers/$w/ledger", [], 'other worker pay'],
            ['POST', '/workers', ['name_hi' => 'x'], 'create worker'],
            ['GET', '/advances', [], 'advance list'],
        ];
        foreach ($calls as [$method, $path, $body, $what]) {
            $r = $method === 'GET' ? $this->api('GET', $path, [], $m) : $this->api('POST', $path, $body, $m);
            $this->assertSame(403, $r['status'], "manager: $what");
        }
    }

    public function testManagerSiteScope(): void
    {
        $f = $this->firm();
        $m = $this->manager($f);
        $own = $this->site($f, 'Own Site', $m);          // created by the manager -> granted
        $other = $this->site($f, 'Other Site');           // admin's site, not granted
        $w = $this->worker($f);
        $this->ok('POST', '/assignments', ['worker_id' => $w, 'event_site_id' => $own['site_id'], 'business_date' => '2026-11-10', 'shift_kind' => 'DAY'], $m);
        $this->assertSame(403, $this->api('POST', '/assignments', ['worker_id' => $w, 'event_site_id' => $other['site_id'], 'business_date' => '2026-11-10', 'shift_kind' => 'NIGHT'], $m)['status']);
        $this->assertSame(403, $this->api('GET', "/sites/{$other['site_id']}/close-check", [], $m)['status']);
        $this->assertSame(403, $this->api('POST', '/food/entries', ['event_site_id' => $other['site_id'], 'meal' => 'LUNCH', 'kind' => 'RECEIVED', 'count' => 5], $m)['status']);
        $this->ok('POST', '/manager-sites', ['user_id' => $m['user_id'], 'event_site_id' => $other['site_id']], $f['admin']);
        $this->ok('GET', "/sites/{$other['site_id']}/close-check", [], $m);
    }

    /** v0.2.1 fix 3.4: stock receipt at a site is limited to the manager's granted sites (and a driver's own trip). */
    public function testStockReceiveSiteScope(): void
    {
        $f = $this->firm();
        $item = $this->item($f); $veh = $this->vehicle($f);
        $m = $this->manager($f);                          // site_manager has stock.handoff
        $own = $this->site($f, 'Own Site', $m);
        $other = $this->site($f, 'Other Site');
        $this->ok('POST', '/stock/movements', ['kind' => 'STOCK_IN', 'item_id' => $item, 'qty' => 30, 'to' => ['kind' => 'WAREHOUSE']], $f['admin']);
        $this->ok('POST', '/stock/movements', ['kind' => 'DISPATCH', 'item_id' => $item, 'qty' => 30, 'from' => ['kind' => 'WAREHOUSE'], 'to' => ['kind' => 'VEHICLE', 'id' => $veh]], $f['admin']);
        $recv = fn(string $site, array $who, array $x = []) => $this->api('POST', '/stock/receive', $x + ['item_id' => $item, 'vehicle_id' => $veh, 'event_site_id' => $site, 'expected_qty' => 5, 'received_qty' => 5], $who);
        $this->assertSame(403, $recv($other['site_id'], $m)['status'], 'manager: site not granted');
        $this->assertSame(403, $recv($other['site_id'], $m, ['received_qty' => 0])['status'], 'manager: discrepancy-only path also scoped');
        $this->assertSame(0, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'MATERIAL_DISCREPANCY'"), 'refused receipt raised no discrepancy');
        $this->assertStatus(200, $recv($own['site_id'], $m), 'manager: own site');
        // driver: only with their own trip
        $drv = $this->manager($f, 'driver');
        $drv2 = $this->manager($f, 'driver');
        $this->assertSame(403, $recv($other['site_id'], $drv)['status'], 'driver without trip');
        $trip = $this->ok('POST', '/trips', ['vehicle_id' => $veh, 'client_submission_id' => 't1'], $drv)['trip']['id'];
        $this->assertSame(403, $recv($other['site_id'], $drv2, ['trip_id' => $trip])['status'], "driver with someone else's trip");
        $this->assertStatus(200, $recv($other['site_id'], $drv, ['trip_id' => $trip]), 'driver with own trip');
        $bal = $this->ok('GET', "/stock/sites/{$other['site_id']}/reconcile", [], $f['admin']);
        $this->assertTrue(is_array($bal));
        $this->assertSame(10, (int)$this->db()->val("SELECT COALESCE(SUM(qty),0) FROM stock_movements WHERE tenant_id = ? AND kind = 'RECEIVE'", [$f['tid']]), 'only the two allowed receipts moved stock');
    }

    public function testDriverLimits(): void
    {
        $f = $this->firm();
        $d = $this->manager($f, 'driver');
        $w = $this->worker($f);
        $this->assertSame(403, $this->api('GET', "/workers/$w/ledger", [], $d)['status'], 'driver sees no wages');
        $this->assertSame(403, $this->api('GET', '/payroll/preview', [], $d, [], ['worker_id' => $w])['status']);
        $this->assertSame(403, $this->api('POST', "/workers/$w/rate", ['rate_paise' => 50000, 'effective_from' => '2026-11-01'], $d)['status']);
        $this->assertSame(403, $this->api('GET', '/finance/cashbook', [], $d)['status']);
        $this->assertSame(403, $this->api('POST', '/events', ['title' => 'x', 'start_date' => '2026-11-10', 'end_date' => '2026-11-10'], $d)['status'], 'driver cannot create events');
        $s = $this->site($f);
        $this->assign($f, $w, $s['site_id']);
        $veh = $this->vehicle($f);
        $trip = $this->ok('POST', '/trips', ['vehicle_id' => $veh, 'client_submission_id' => 'trip-1'], $d)['trip']['id'];
        $restored = $this->ok('GET', '/duty/state', [], $d)['trip'];
        $this->assertSame($trip, $restored['id']);
        $otherDriver = $this->manager($f, 'driver');
        $this->assertSame(null, $this->ok('GET', '/duty/state', [], $otherDriver)['trip'], 'another driver cannot restore this trip');
        $man = json_encode($this->ok('GET', "/trips/$trip/manifest", [], $d));
        $this->assertStringNotContains('rate', (string)$man, 'manifest has no wage data');
        $this->assertStringNotContains('"phone"', (string)$man, 'manifest has no phone numbers');
    }

    public function testManagerCannotApproveOwnAssistedAttendance(): void
    {
        $f = $this->firm();
        $m = $this->manager($f);
        $s = $this->site($f, 'Own', $m);
        $w = $this->worker($f);
        $this->ok('POST', '/assignments', ['worker_id' => $w, 'event_site_id' => $s['site_id'], 'business_date' => '2026-11-10', 'shift_kind' => 'DAY'], $m);
        $a = $this->ok('POST', '/attendance/assisted', ['worker_id' => $w, 'event_site_id' => $s['site_id'], 'verified_by' => 'PHOTO_MATCH'], $m)['attendance'];
        $r = $this->api('POST', "/attendance/{$a['id']}/decide", ['decision' => 'approve', 'version' => 1], $m);
        $this->assertError('second_approver_required', $r);
        $this->ok('POST', "/attendance/{$a['id']}/decide", ['decision' => 'approve', 'version' => 1], $f['admin']);
    }
}
