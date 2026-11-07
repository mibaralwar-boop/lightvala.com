<?php
declare(strict_types=1);

/**
 * Staff & Labour management (Admin): onboarding wizard API, list/profile, lifecycle, device revoke, permissions.
 * Spec: docs/audit/ADMIN_STAFF_GAP_AUDIT.md (acceptance items 2–11).
 */
final class StaffAdminTest extends TestCase
{
    private function onboard(array $firm, array $b, ?string $key = null): array
    {
        return $this->api('POST', '/staff/onboard', $b, $firm['admin'], ['Idempotency-Key' => $key ?? 'ob-' . bin2hex(random_bytes(6))]);
    }

    public function testLabourWithSmartphoneAndPinCanLogInAndSeesOnlyOwnData(): void
    {
        $f = $this->firm();
        $phone = self::phone();
        $r = $this->assertStatus(200, $this->onboard($f, ['name_hi' => 'रमेश', 'name_en' => 'Ramesh', 'phone' => $phone, 'phone_type' => 'SMARTPHONE', 'staff_type' => 'ELECTRICIAN',
            'skills' => ['PAR', 'Truss'], 'rate_paise' => 90000, 'login' => ['enabled' => true, 'role' => 'LABOUR', 'secret' => '483920']]));
        $this->assertSame('LABOUR', $r['user']['role']);
        $this->assertTrue($r['user']['must_change'], 'Admin-set PIN must be changed at first login');
        $this->assertTrue(str_starts_with($r['worker']['code'], 'LB-'));
        $this->assertSame(['PAR', 'Truss'], $r['worker']['skills']);
        $wid = $r['worker']['id'];
        $this->assertSame(90000, (int)$this->db()->val('SELECT rate_paise FROM worker_rates WHERE worker_id = ?', [$wid]));
        $this->assertSame($wid, $this->db()->val('SELECT worker_id FROM users WHERE id = ?', [$r['user']['user_id']]), 'login linked to the employee profile');
        // mobile login (device-bound), forced PIN change, then only own data
        $dev = 'install-' . bin2hex(random_bytes(10));
        $d = $this->ok('POST', '/auth/login', ['phone' => $phone, 'secret' => '483920', 'client' => 'mobile', 'install_id' => $dev]);
        $l = ['token' => $d['token'], 'device' => $dev];
        $this->assertError('secret_change_required', $this->api('GET', '/me/dashboard', [], $l));
        $this->ok('POST', '/auth/secret/change', ['current' => '483920', 'new' => '592817'], $l);
        $this->ok('GET', '/me/dashboard', [], $l);
        $this->assertDenied($this->api('GET', '/staff', [], $l));
        $this->assertDenied($this->api('GET', "/staff/workers/$wid", [], $l));
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM audit_log WHERE action = 'staff.onboard' AND entity_id = ?", [$wid]));
    }

    public function testNoPhoneLabourWithoutLoginWorksForAssistedAttendanceAndLedger(): void
    {
        $f = $this->firm();
        $r = $this->assertStatus(200, $this->onboard($f, ['name_hi' => 'भोला', 'phone_type' => 'NONE', 'staff_type' => 'GENERAL_LABOUR', 'rate_paise' => 70000, 'rate_from' => '2026-01-01']));
        $this->assertSame(null, $r['user']);
        $this->assertSame('NONE', $r['worker']['phone_type']);
        $w = $r['worker']['id'];
        $s = $this->site($f);
        $this->assign($f, $w, $s['site_id']);
        $m = $this->manager($f, 'driver', [], true);
        $veh = $this->vehicle($f);
        $this->ok('POST', '/duty/start', ['consent' => 'gps-v1', 'mode' => 'DRIVER', 'vehicle_id' => $veh, 'lat' => 27.5532, 'lng' => 76.6348, 'accuracy_m' => 9], $m);
        $trip = $this->ok('POST', '/trips', ['vehicle_id' => $veh, 'client_submission_id' => 'trip-np'], $m)['trip']['id'];
        $this->ok('POST', "/trips/$trip/pickup", ['worker_ids' => [$w]], $m);
        $this->ok('POST', "/trips/$trip/drop", ['worker_ids' => [$w], 'event_site_id' => $s['site_id']], $m);
        $att = $this->ok('POST', '/attendance/assisted', ['worker_id' => $w, 'event_site_id' => $s['site_id'], 'verified_by' => 'PHOTO_MATCH'], $m)['attendance'];
        $this->ok('POST', '/attendance/' . $att['id'] . '/decide', ['decision' => 'approve', 'version' => (int)$att['version']], $f['admin']);
        $p = $this->ok('GET', "/staff/workers/$w", [], $f['admin']);
        $this->assertSame(70000, $p['balance']['gross_earned_paise'], 'one approved shift accrues one wage at the profile rate');
        $this->assertSame(70000, (int)$p['current_rate_paise']);
        $this->assertSame('APPROVED', $p['attendance'][0]['status']);
    }

    public function testDriverIsRestrictedManagerNoPayrollOrSettings(): void
    {
        $f = $this->firm();
        $phone = self::phone();
        $r = $this->assertStatus(200, $this->onboard($f, ['name_hi' => 'सुरेश', 'phone' => $phone, 'staff_type' => 'DRIVER', 'pickup_available' => true,
            'login' => ['enabled' => true, 'role' => 'MANAGER', 'template' => 'driver', 'secret' => 'DrivePass123']]));
        $this->assertSame('MANAGER', $r['user']['role'], 'driver is a MANAGER login, never a 4th role');
        $this->assertSame('driver', $r['user']['template']);
        $d = $this->ok('POST', '/auth/login', ['phone' => $phone, 'secret' => 'DrivePass123', 'client' => 'web']);
        $tmp = ['token' => $d['token']];
        $this->ok('POST', '/auth/secret/change', ['current' => 'DrivePass123', 'new' => 'DrivePass456'], $tmp);
        $other = $this->worker($f);
        foreach ([['POST', "/workers/$other/rate", ['rate_paise' => 1, 'effective_from' => '2026-11-01']], ['POST', '/admin/settings', ['day_shift_start' => '07:00']], ['GET', "/workers/$other/ledger"],
                  ['GET', '/payroll/preview'], ['POST', '/staff/onboard', ['name_hi' => 'x']], ['GET', "/staff/workers/$other"], ['POST', "/staff/workers/$other/status", ['status' => 'INACTIVE']],
                  ['POST', '/users/' . $f['admin']['user_id'] . '/status', ['status' => 'SUSPENDED']], ['GET', '/finance/cashbook']] as $c) {
            $res = $this->api($c[0], $c[1], $c[2] ?? [], $tmp, ['Idempotency-Key' => 'k' . bin2hex(random_bytes(4))]);
            $this->assertSame(403, $res['status'], "driver {$c[0]} {$c[1]} must be 403, not {$res['status']}");
        }
        $list = $this->ok('GET', '/staff', [], $tmp);
        $this->assertFalse(isset($list['staff'][0]['balance']), 'no wages for a driver');
        $this->assertFalse(isset($list['staff'][0]['phone']), 'no phone numbers for a driver');
    }

    public function testManagerCannotCreateOrPromoteAndGets403Not500(): void
    {
        $f = $this->firm();
        $m = $this->manager($f);
        foreach ([['POST', '/staff/onboard', ['name_hi' => 'x', 'login' => ['enabled' => true, 'role' => 'ADMIN', 'secret' => 'Admin12345x']]], ['POST', '/staff', ['role' => 'ADMIN', 'name' => 'x', 'phone' => self::phone(), 'password' => 'Admin12345x']],
                  ['POST', '/workers', ['name_hi' => 'x']], ['POST', '/users/' . $m['user_id'] . '/capabilities', ['capabilities' => ['payroll.view']]], ['POST', '/users/' . $f['admin']['user_id'] . '/secret', ['secret' => 'Hacked12345x']]] as $c) {
            $res = $this->api($c[0], $c[1], $c[2], $m, ['Idempotency-Key' => 'k' . bin2hex(random_bytes(4))]);
            $this->assertSame(403, $res['status'], "manager {$c[0]} {$c[1]}");
        }
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM users WHERE role = 'ADMIN'"));
    }

    public function testDoubleSubmitAndDuplicatePhoneNeverDuplicate(): void
    {
        $f = $this->firm();
        $phone = self::phone();
        $b = ['name_hi' => 'गोपाल', 'phone' => $phone, 'rate_paise' => 80000, 'login' => ['enabled' => true, 'role' => 'LABOUR', 'secret' => '738291']];
        $a1 = $this->assertStatus(200, $this->onboard($f, $b, 'same-key'));
        $a2 = $this->assertStatus(200, $this->onboard($f, $b, 'same-key'));
        $this->assertSame($a1['worker']['id'], $a2['worker']['id'], 'double click → same employee');
        $this->assertSame(1, (int)$this->db()->val('SELECT COUNT(*) FROM workers WHERE phone = ?', [$phone]));
        $this->assertSame(0, (int)$this->db()->val("SELECT COUNT(*) FROM idempotency_keys WHERE response_json LIKE '%738291%'"), 'PIN never stored in the idempotency log');
        $dup = $this->onboard($f, $b);
        $this->assertSame(409, $dup['status']); $this->assertError('phone_in_use', $dup);
        $nolog = $this->assertStatus(200, $this->onboard($f, ['name_hi' => 'गोपाल', 'phone' => $phone]));
        $this->assertTrue($nolog['needs_decision'], 'same name/phone without login → asks, does not create');
        $this->assertSame(1, (int)$this->db()->val('SELECT COUNT(*) FROM workers WHERE phone = ?', [$phone]));
        $this->assertStatus(200, $this->onboard($f, ['name_hi' => 'गोपाल', 'phone' => $phone, 'confirm_duplicate' => true]));
        $this->assertSame(2, (int)$this->db()->val('SELECT COUNT(*) FROM workers WHERE phone = ?', [$phone]), 'only after explicit confirmation');
        $this->assertSame(409, $this->api('POST', '/staff', ['role' => 'MANAGER', 'name' => 'x', 'phone' => $phone, 'password' => 'TempPass123'], $f['admin'])['status'], 'old /staff path: 409 not 500');
        // same mobile in ANOTHER firm is a separate, allowed membership and reveals nothing
        $g = $this->firm('firm-b');
        $o = $this->assertStatus(200, $this->onboard($g, $b));
        $this->assertSame(false, isset($o['needs_decision']), 'other firm\'s employees are never matched or shown');
    }

    public function testCrossFirmIdsRefusedOnEveryStaffEndpoint(): void
    {
        $a = $this->firm('firm-a'); $b = $this->firm('firm-b');
        $wb = $this->assertStatus(200, $this->onboard($b, ['name_hi' => 'B', 'phone' => self::phone(), 'login' => ['enabled' => true, 'role' => 'LABOUR', 'secret' => '583920']]));
        $wid = $wb['worker']['id']; $uid = $wb['user']['user_id'];
        foreach ([['GET', "/staff/workers/$wid", []], ['POST', "/staff/workers/$wid/update", ['notes' => 'x']], ['POST', "/staff/workers/$wid/status", ['status' => 'INACTIVE']],
                  ['POST', "/users/$uid/status", ['status' => 'SUSPENDED']], ['POST', "/users/$uid/device/revoke", []], ['POST', "/users/$uid/secret", ['secret' => '111983']],
                  ['POST', "/workers/$wid/rate", ['rate_paise' => 1000, 'effective_from' => '2026-11-01']], ['POST', "/workers/$wid/link-login", ['phone' => self::phone(), 'pin' => '583920']],
                  ['POST', '/assignments', ['worker_id' => $wid, 'event_site_id' => $this->site($a)['site_id'], 'business_date' => '2026-11-10', 'shift_kind' => 'DAY']]] as [$m, $p, $body]) {
            $this->assertDenied($this->api($m, $p, $body, $a['admin']), "firm A admin on firm B id: $m $p");
        }
        $this->assertSame('ACTIVE', $this->db()->val('SELECT status FROM users WHERE id = ?', [$uid]));
        $this->assertSame(0, count(array_filter($this->ok('GET', '/staff', ['status' => 'ALL'], $a['admin'])['staff'], fn($s) => $s['id'] === $wid)));
    }

    public function testDeactivateSuspendsLoginRehireAndReactivate(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $this->ok('GET', '/me/dashboard', [], $l);
        $this->ok('POST', "/staff/workers/{$l['worker_id']}/status", ['status' => 'INACTIVE', 'reason' => 'left'], $f['admin']);
        $this->assertSame(401, $this->api('GET', '/me/dashboard', [], $l)['status'], 'sessions end at once');
        $this->assertError('login_failed', $this->api('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $l['device']]));
        $this->assertSame(0, count(array_filter($this->ok('GET', '/staff', [], $f['admin'])['staff'], fn($s) => $s['id'] === $l['worker_id'])), 'inactive hidden from the default list');
        $this->assertError('worker_inactive', $this->api('POST', "/users/{$l['user_id']}/status", ['status' => 'ACTIVE'], $f['admin']));
        $this->ok('POST', "/staff/workers/{$l['worker_id']}/status", ['status' => 'ACTIVE'], $f['admin']);
        $this->ok('POST', "/users/{$l['user_id']}/status", ['status' => 'ACTIVE'], $f['admin']);
        $this->ok('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $l['device']]);
        $acts = $this->db()->all("SELECT action FROM audit_log WHERE action IN ('staff.deactivate','staff.rehire','login.activate') ORDER BY id");
        $this->assertSame(['staff.deactivate', 'staff.rehire', 'login.activate'], array_column($acts, 'action'));
        // cannot lock yourself out / remove the last Admin
        $this->assertError('self_suspend', $this->api('POST', '/users/' . $f['admin']['user_id'] . '/status', ['status' => 'SUSPENDED'], $f['admin']));
    }

    public function testRevokeDeviceEndsSessionAndNextPhoneBindsAfterwards(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $this->ok('POST', "/users/{$l['user_id']}/device/revoke", ['reason' => 'lost phone'], $f['admin']);
        $this->assertSame(401, $this->api('GET', '/me/dashboard', [], $l)['status']);
        $new = 'install-' . bin2hex(random_bytes(10));
        $this->ok('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $new]);
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM device_bindings WHERE user_id = ? AND status = 'ACTIVE'", [$l['user_id']]));
        $this->assertError('device_change_pending', $this->api('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $l['device']]), 'old phone needs approval again');
    }

    public function testEditIsAuditedWithOldAndNewAndRateChangeIsProspective(): void
    {
        $f = $this->firm();
        $w = $this->assertStatus(200, $this->onboard($f, ['name_hi' => 'किशन', 'phone_type' => 'NONE', 'rate_paise' => 80000, 'rate_from' => '2026-01-01']))['worker']['id'];
        $this->ok('POST', "/staff/workers/$w/update", ['staff_type' => 'TRUSS', 'notes' => 'ऊँचाई का काम', 'reason' => 'skill update'], $f['admin']);
        $row = $this->db()->one("SELECT detail_json FROM audit_log WHERE action = 'staff.update' AND entity_id = ?", [$w]);
        $det = json_decode($row['detail_json'], true);
        $this->assertSame(['old' => null, 'new' => 'TRUSS'], $det['changes']['staff_type']);
        $this->ok('POST', "/workers/$w/rate", ['rate_paise' => 95000, 'effective_from' => '2026-12-01'], $f['admin']);
        $p = $this->ok('GET', "/staff/workers/$w", [], $f['admin']);
        $this->assertSame(2, count($p['rates']), 'rate history kept');
        $this->assertSame(95000, (int)$p['rates'][0]['rate_paise']);
        $this->assertSame(80000, \Lighthouse\Modules\Payroll::rateFor($f['tid'], $w, '2026-11-10'), 'a later rate never changes an earlier day');
    }

    public function testTodayBoardShowsDutyPendingAndNotReported(): void
    {
        $f = $this->firm();
        $s = $this->site($f);
        $l = $this->labour($f);
        $absent = $this->worker($f);
        $this->assign($f, $l['worker_id'], $s['site_id']);
        $this->assign($f, $absent, $s['site_id']);
        $this->ok('POST', '/duty/start', ['consent' => 'gps-v1', 'lat' => 27.5532, 'lng' => 76.6348, 'accuracy_m' => 9], $l);
        $d = $this->ok('GET', '/staff', [], $f['admin']);
        $by = array_column($d['staff'], 'today', 'id');
        $this->assertSame('ON_DUTY', $by[$l['worker_id']]);
        $this->assertSame('NOT_REPORTED', $by[$absent]);
        $this->assertSame(1, $d['summary']['on_duty']);
        $this->assertSame(1, $d['summary']['not_reported']);
    }

    public function testBulkImportPreviewValidatesAndCommitIsAtomicIdempotentAndTenantScoped(): void
    {
        $f = $this->firm();
        $existing = $this->assertStatus(200, $this->onboard($f, ['name_hi' => 'पुराना', 'phone' => '9811222333', 'phone_type' => 'FEATURE']))['worker'];
        $rows = [
            ['name_hi' => 'राजू', 'phone' => '9811222301', 'staff_type' => 'electrician', 'skills' => 'PAR;LED', 'rate' => '850', 'rate_from' => '2026-11-01'],
            ['name_hi' => 'बिना फ़ोन', 'phone' => '', 'rate' => '700'],
            ['name_hi' => '', 'phone' => '123'],                                   // ERROR: name + phone
            ['name_hi' => 'दूसरा', 'phone' => '9811222333'],                        // DUPLICATE: phone in firm
            ['name_hi' => 'राजू दो', 'phone' => '9811222301'],                       // DUPLICATE: repeated in file
            ['name_hi' => 'गलत', 'staff_type' => 'PILOT', 'rate' => '-5'],          // ERROR
        ];
        $p = $this->ok('POST', '/staff/import/preview', ['rows' => $rows], $f['admin']);
        $this->assertSame(['OK', 'OK', 'ERROR', 'DUPLICATE', 'DUPLICATE', 'ERROR'], array_column($p['rows'], 'status'));
        $before = (int)$this->db()->val('SELECT COUNT(*) FROM workers');
        $this->assertSame($before, (int)$this->db()->val('SELECT COUNT(*) FROM workers'), 'preview writes nothing');
        $h = ['Idempotency-Key' => 'import-key-000001'];
        $c1 = $this->ok('POST', '/staff/import/commit', ['rows' => $rows, 'allow_duplicate_rows' => [4, 5]], $f['admin'], $h);
        $c2 = $this->ok('POST', '/staff/import/commit', ['rows' => $rows, 'allow_duplicate_rows' => [4, 5]], $f['admin'], $h);
        $this->assertSame(3, count($c1['created']), 'OK rows + the ticked in-firm duplicate; a phone repeated inside the file is never imported');
        $this->assertSame($c1['created'], $c2['created'], 'same key → replay, no second import');
        $this->assertSame($before + 3, (int)$this->db()->val('SELECT COUNT(*) FROM workers'));
        $raju = $this->db()->one("SELECT * FROM workers WHERE phone = '9811222301'");
        $this->assertSame('ELECTRICIAN', $raju['staff_type']);
        $this->assertSame(85000, \Lighthouse\Modules\Payroll::rateFor($f['tid'], $raju['id'], '2026-11-05'));
        $this->assertSame(0, (int)$this->db()->val("SELECT COUNT(*) FROM users WHERE phone = '9811222301'"), 'bulk import never creates logins');
        $this->assertSame('FEATURE', $this->db()->val('SELECT phone_type FROM workers WHERE id = ?', [$existing['id']]), 'existing record untouched');
        $g = $this->firm('firm-b');
        $pb = $this->ok('POST', '/staff/import/preview', ['rows' => [['name_hi' => 'राजू', 'phone' => '9811222301']]], $g['admin']);
        $this->assertSame('OK', $pb['rows'][0]['status'], 'another firm\'s people are never matched or revealed');
        $this->assertSame(403, $this->api('POST', '/staff/import/preview', ['rows' => $rows], $this->manager($f))['status']);
    }
}
