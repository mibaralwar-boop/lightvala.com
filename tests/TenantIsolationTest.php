<?php
declare(strict_types=1);

use Lighthouse\Core\Util;

/** Firm A must never read firm B's data, nor store references to firm B's records (v0.2.1 High finding 3.6). */
final class TenantIsolationTest extends TestCase
{
    public function testCrossTenantReadsBlocked(): void
    {
        $a = $this->firm('firm-a');
        $b = $this->firm('firm-b');
        $lb = $this->labour($b);
        $sb = $this->site($b, 'B Palace');
        $wb = $lb['worker_id'];
        $photo = $this->assertStatus(200, $this->api('POST', '/media/photos', ['client_submission_id' => 'p1', 'purpose' => 'STOCK'], $b['admin'], [], [], $this->jpeg()))['media']['id'];
        $calls = [
            ['GET', "/workers/$wb/ledger"], ['GET', "/payroll/preview", ['worker_id' => $wb]], ['GET', "/sites/{$sb['site_id']}/close-check"], ['GET', "/food/sites/{$sb['site_id']}/summary", ['date' => '2026-11-10']],
            ['GET', "/stock/sites/{$sb['site_id']}/reconcile"], ['GET', "/finance/sites/{$sb['site_id']}/pnl"], ['GET', "/finance/party/worker/$wb"], ['GET', "/media/$photo/url"],
            ['POST', "/workers/$wb/rate", ['rate_paise' => 90000, 'effective_from' => '2026-11-01']], ['POST', "/sites/{$sb['site_id']}/status", ['status' => 'STAFFED']],
            ['POST', "/workers/$wb/link-login", ['phone' => self::phone(), 'pin' => '582947']], ['POST', "/users/{$lb['user_id']}/secret", ['secret' => '582947']],
        ];
        foreach ($calls as $c) {
            $r = $this->api($c[0], $c[1], $c[0] === 'POST' ? ($c[2] ?? []) : [], $a['admin'], [], $c[0] === 'GET' ? ($c[2] ?? []) : []);
            $this->assertDenied($r, "{$c[0]} {$c[1]}");
        }
        // lists only show own firm
        $this->assertSame(0, count($this->ok('GET', '/workers', [], $a['admin'])['workers']));
        $this->assertSame(0, count($this->ok('GET', '/lookups', [], $a['admin'])['venues']));
        // B's on-duty labour is invisible on A's map
        $this->onDuty($lb);
        $map = $this->ok('GET', '/duty/map', [], $a['admin']);
        $this->assertSame(0, count($map['on_duty']));
        // tampered signed media URL (tenant swapped) is refused
        $url = $this->ok('GET', "/media/$photo/url", [], $b['admin'])['url'];
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(200, $this->api('GET', "/media/$photo/file", [], null, [], $q)['status'], 'positive control: valid signed URL works');
        $q['t'] = $a['tid'];
        $this->assertSame(403, $this->api('GET', "/media/$photo/file", [], null, [], $q)['status']);
        // B's labour token gets nothing from A
        $sa = $this->site($a, 'A Garden');
        $this->assertDenied($this->api('POST', '/duty/confirm-site', ['event_site_id' => $sa['site_id']], $lb));
    }

    public function testCrossTenantReferenceIdsRefused(): void
    {
        $a = $this->firm('firm-a');
        $b = $this->firm('firm-b');
        $sa = $this->site($a, 'A Garden');
        $sb = $this->site($b, 'B Palace');
        $itemA = $this->item($a); $itemB = $this->item($b);
        $vehA = $this->vehicle($a); $vehB = $this->vehicle($b, 'RJ14ZZ9999');
        $vendorA = $this->party($a, 'VENDOR', 'Tent House'); $vendorB = $this->party($b, 'VENDOR', 'B Tent');
        $clientA = $this->party($a, 'CLIENT', 'Sharma ji');
        $photoB = $this->assertStatus(200, $this->api('POST', '/media/photos', ['client_submission_id' => 'pb', 'purpose' => 'RECEIPT'], $b['admin'], [], [], $this->jpeg()))['media']['id'];
        $photoA = $this->assertStatus(200, $this->api('POST', '/media/photos', ['client_submission_id' => 'pa', 'purpose' => 'RECEIPT'], $a['admin'], [], [], $this->jpeg()))['media']['id'];
        $shiftB = $this->db()->one('SELECT id FROM shift_instances WHERE tenant_id = ? LIMIT 1', [$b['tid']]) ?? \Lighthouse\Modules\Payroll::ensureShift($this->db()->one('SELECT * FROM tenants WHERE id = ?', [$b['tid']]), '2026-11-10', 'DAY');
        $shiftA = \Lighthouse\Modules\Payroll::ensureShift($this->db()->one('SELECT * FROM tenants WHERE id = ?', [$a['tid']]), '2026-11-10', 'DAY');
        $workerB = $this->worker($b);
        // B's trip (for trip_id references)
        $drvB = $this->manager($b, 'driver');
        $tripB = $this->ok('POST', '/trips', ['vehicle_id' => $vehB, 'client_submission_id' => 'tb'], $drvB)['trip']['id'];

        // expenses: receipt_media_id, trip_id, vendor_party_id
        $exp = fn(array $x) => $this->api('POST', '/expenses', $x + ['category' => 'FUEL', 'amount_paise' => 50000, 'client_submission_id' => 'e' . bin2hex(random_bytes(4)), 'event_site_id' => $sa['site_id']], $a['admin']);
        $this->assertSame(404, $exp(['receipt_media_id' => $photoB])['status'], 'expense receipt from firm B');
        $this->assertSame(404, $exp(['trip_id' => $tripB])['status'], 'expense trip from firm B');
        $this->assertSame(404, $exp(['vendor_party_id' => $vendorB])['status'], 'expense vendor from firm B');
        $this->assertSame(422, $exp(['vendor_party_id' => $clientA])['status'], 'a CLIENT party is not a vendor');
        $okExp = $this->assertStatus(200, $exp(['receipt_media_id' => $photoA, 'vendor_party_id' => $vendorA]), 'positive control');
        $this->assertSame($photoA, $okExp['receipt_media_id']);

        // food: shift_instance_id, vendor_party_id
        $food = fn(array $x) => $this->api('POST', '/food/entries', $x + ['event_site_id' => $sa['site_id'], 'meal' => 'LUNCH', 'kind' => 'RECEIVED', 'count' => 10], $a['admin']);
        $this->assertSame(404, $food(['shift_instance_id' => $shiftB['id']])['status'], 'food shift from firm B');
        $this->assertSame(404, $food(['vendor_party_id' => $vendorB])['status'], 'food vendor from firm B');
        $this->assertStatus(200, $food(['shift_instance_id' => $shiftA['id'], 'vendor_party_id' => $vendorA]), 'positive control');

        // stock: item, vehicle, site, trip, evidence
        $this->ok('POST', '/stock/movements', ['kind' => 'STOCK_IN', 'item_id' => $itemA, 'qty' => 50, 'to' => ['kind' => 'WAREHOUSE']], $a['admin']);
        $this->ok('POST', '/stock/movements', ['kind' => 'DISPATCH', 'item_id' => $itemA, 'qty' => 20, 'from' => ['kind' => 'WAREHOUSE'], 'to' => ['kind' => 'VEHICLE', 'id' => $vehA]], $a['admin']);
        $mv = fn(array $x) => $this->api('POST', '/stock/movements', $x + ['kind' => 'RECEIVE', 'item_id' => $itemA, 'qty' => 1, 'from' => ['kind' => 'VEHICLE', 'id' => $vehA], 'to' => ['kind' => 'SITE', 'id' => $sa['site_id']]], $a['admin']);
        $this->assertSame(404, $mv(['trip_id' => $tripB])['status'], 'movement trip from firm B');
        $this->assertSame(404, $mv(['evidence_media_id' => $photoB])['status'], 'movement evidence from firm B');
        $this->assertSame(404, $mv(['item_id' => $itemB])['status'], 'item from firm B');
        $this->assertSame(404, $mv(['to' => ['kind' => 'SITE', 'id' => $sb['site_id']]])['status'], 'site from firm B');
        $this->assertSame(404, $mv(['from' => ['kind' => 'VEHICLE', 'id' => $vehB]])['status'], 'vehicle from firm B');
        $this->assertStatus(200, $mv(['evidence_media_id' => $photoA]), 'positive control');
        $rc = fn(array $x) => $this->api('POST', '/stock/receive', $x + ['item_id' => $itemA, 'vehicle_id' => $vehA, 'event_site_id' => $sa['site_id'], 'expected_qty' => 2, 'received_qty' => 2], $a['admin']);
        $this->assertSame(404, $rc(['trip_id' => $tripB])['status'], 'receive trip from firm B');
        $this->assertSame(404, $rc(['evidence_media_id' => $photoB])['status'], 'receive evidence from firm B');
        $this->assertSame(404, $rc(['vehicle_id' => $vehB])['status'], 'receive vehicle from firm B');
        $this->assertSame(404, $rc(['item_id' => $itemB, 'received_qty' => 0])['status'], 'receive item from firm B (discrepancy-only path)');
        $this->assertStatus(200, $rc([]), 'positive control');

        // duty vehicle, staff worker link, event/site parties, assignments, assisted attendance
        $mgrA = $this->manager($a, 'driver', [], true);
        $this->assertSame(404, $this->api('POST', '/duty/start', ['consent' => 'gps-v1', 'mode' => 'DRIVER', 'vehicle_id' => $vehB], $mgrA)['status'], 'duty vehicle from firm B');
        $this->assertSame(404, $this->api('POST', '/staff', ['role' => 'MANAGER', 'name' => 'x', 'phone' => self::phone(), 'password' => 'TempPass123', 'worker_id' => $workerB], $a['admin'])['status'], 'staff worker_id from firm B');
        $this->assertSame(404, $this->api('POST', '/sites', ['event_id' => $sa['event_id'], 'venue_id' => $sa['venue_id'], 'vendor_party_id' => $vendorB, 'starts_at' => '2026-11-10T02:00:00Z', 'ends_at' => '2026-11-10T20:00:00Z'], $a['admin'])['status']);
        $this->assertSame(404, $this->api('POST', '/events', ['title' => 'x', 'start_date' => '2026-11-10', 'end_date' => '2026-11-10', 'client_party_id' => $this->party($b, 'CLIENT', 'B client')], $a['admin'])['status']);
        $this->assertSame(404, $this->api('POST', '/assignments', ['worker_id' => $workerB, 'event_site_id' => $sa['site_id'], 'business_date' => '2026-11-10', 'shift_kind' => 'DAY'], $a['admin'])['status']);
        $this->assertSame(404, $this->api('POST', '/attendance/assisted', ['worker_id' => $workerB, 'event_site_id' => $sa['site_id'], 'verified_by' => 'PHOTO_MATCH'], $a['admin'])['status']);
        $this->assertSame(404, $this->api('POST', '/advances/pay', ['worker_id' => $workerB, 'amount_paise' => 10000, 'pay_account' => 'CASH'], $a['admin'])['status']);
        $this->assertSame(404, $this->api('POST', '/finance/vendor-bill', ['party_id' => $vendorB, 'amount_paise' => 1000, 'category' => 'FOOD'], $a['admin'])['status']);

        // nothing from firm B was stored anywhere in firm A's rows
        $bIds = [$photoB, $tripB, $vendorB, $shiftB['id'], $itemB, $vehB, $workerB, $sb['site_id']];
        foreach (['expenses', 'food_entries', 'stock_movements', 'duty_sessions', 'users', 'event_sites', 'events'] as $t) {
            $dump = json_encode($this->db()->all("SELECT * FROM $t WHERE tenant_id = ?", [$a['tid']]));
            foreach ($bIds as $id) $this->assertStringNotContains($id, (string)$dump, "$t references firm B id $id");
        }
    }

    public function testLabourCannotSeeCoworkers(): void
    {
        $f = $this->firm();
        $l1 = $this->labour($f, 80000, 'राम');
        $l2 = $this->labour($f, 60000, 'मोहन');
        $s = $this->site($f);
        $this->assign($f, $l1['worker_id'], $s['site_id']); $this->assign($f, $l2['worker_id'], $s['site_id']);
        $photo2 = $this->assertStatus(200, $this->api('POST', '/media/photos', ['client_submission_id' => 'm2', 'purpose' => 'PROGRESS', 'event_site_id' => $s['site_id']], $l2, [], [], $this->jpeg()))['media']['id'];
        $this->assertDenied($this->api('GET', "/media/$photo2/url", [], $l1), 'coworker photo');
        $this->assertDenied($this->api('GET', "/workers/{$l2['worker_id']}/ledger", [], $l1));
        $this->assertDenied($this->api('GET', '/payroll/preview', [], $l1, [], ['worker_id' => $l2['worker_id']]));
        $this->assertDenied($this->api('GET', "/finance/party/worker/{$l2['worker_id']}", [], $l1));
        $dash = json_encode($this->ok('GET', '/me/dashboard', [], $l1) + $this->ok('GET', '/me/ledger', [], $l1) + $this->ok('GET', '/me/jobs', [], $l1));
        $this->assertStringNotContains('मोहन', (string)$dash, 'coworker name');
        $this->assertStringNotContains($l2['worker_id'], (string)$dash, 'coworker id');
        $this->assertStringNotContains('60000', (string)$dash, 'coworker rate');
    }
}
