<?php
declare(strict_types=1);

/**
 * v0.7.3 Admin Control Center: Android update policy (per firm), strict operations settings, read-only DB upgrade
 * check on Admin login. Tenant isolation, role denial, validation, audit before/after, concurrency-safe merge.
 */
final class AdminControlsTest extends TestCase
{
    private function policy(array $over = []): array
    {
        return $over + ['enabled' => true, 'force_update' => false, 'latest_build' => 73, 'minimum_build' => 70,
            'download_url' => 'https://play.google.com/store/apps/details?id=com.lightvala.lighthouse',
            'message_hi' => 'नया ऐप आया है।', 'message_en' => 'New app available.'];
    }

    public function testPolicyIsPerFirmAdminOnlyAndReachesTheMobileUser(): void
    {
        $a = $this->firm('firm-a'); $b = $this->firm('firm-b');
        $l = $this->labour($a); $m = $this->manager($a);
        $this->ok('POST', '/admin/mobile-updates', $this->policy(), $a['admin']);
        $got = $this->ok('GET', '/admin/mobile-updates', [], $a['admin']);
        $this->assertSame(73, $got['latest_build']);
        $this->assertSame(1, count($got['history']), 'change history with before/after');
        $this->assertSame(false, $got['history'][0]['before']['enabled']);
        // the Labour's app sees its own firm's policy
        $p = $this->ok('GET', '/mobile/update-policy', [], $l, [], ['build' => '70']);
        $this->assertSame(true, $p['update_available']);
        $this->assertSame(false, $p['must_update']);
        // the other firm is untouched and cannot be changed from firm A
        $this->assertSame(false, $this->ok('GET', '/admin/mobile-updates', [], $b['admin'])['enabled']);
        $this->assertDenied($this->api('POST', '/admin/mobile-updates', $this->policy(), $m), 'Manager cannot change it');
        $this->assertDenied($this->api('GET', '/admin/mobile-updates', [], $l));
        $this->assertDenied($this->api('POST', '/admin/mobile-updates', $this->policy(), $l));
        // successful mobile login carries the policy for the first check
        $d = $this->ok('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $l['device']]);
        $this->assertSame(73, $d['mobile_update']['latest_build']);
        $this->assertSame(422, $this->api('GET', '/mobile/update-policy', [], $l, [], ['build' => '7x'])['status']);
        $this->assertSame(401, $this->api('GET', '/mobile/update-policy', [], null, [], ['build' => '70'])['status'], 'not public');
    }

    public function testForcedUpdateNeedsTrustedLinkTestedBuildAndBlocksOnlyBelowMinimum(): void
    {
        $a = $this->firm(); $l = $this->labour($a);
        $this->assertError('confirm_required', $this->api('POST', '/admin/mobile-updates', $this->policy(['force_update' => true, 'minimum_build' => 73]), $a['admin']));
        $this->assertError('invalid_build', $this->api('POST', '/admin/mobile-updates', $this->policy(['force_update' => true, 'minimum_build' => 1, 'latest_build' => 1, 'confirm_tested_build' => true]), $a['admin']));
        $this->assertError('missing_url', $this->api('POST', '/admin/mobile-updates', $this->policy(['download_url' => '']), $a['admin']));
        $this->assertError('invalid_field', $this->api('POST', '/admin/mobile-updates', $this->policy(['enabled' => false, 'force_update' => true, 'confirm_tested_build' => true]), $a['admin']));
        foreach (['http://lightvala.com/app.apk', 'https://evil.example/app.apk', 'https://lightvala.com.evil.io/x', 'https://user:pw@lightvala.com/x', 'https://lightvala.com:8443/x',
                     'https://play.google.com/store/apps/details?id=com.other.app', 'https://play.google.com/store/search?q=lightvala', 'javascript:alert(1)'] as $bad) {
            $this->assertError('invalid_url', $this->api('POST', '/admin/mobile-updates', $this->policy(['download_url' => $bad]), $a['admin']), $bad);
        }
        $this->assertError('invalid_field', $this->api('POST', '/admin/mobile-updates', $this->policy(['apk_base64' => 'AAAA']), $a['admin']), 'no unknown fields / no binary upload');
        $this->ok('POST', '/admin/mobile-updates', $this->policy(['force_update' => true, 'minimum_build' => 73, 'download_url' => 'https://lightvala.com/download/lightvala-73.apk', 'confirm_tested_build' => true]), $a['admin']);
        $stored = \Lighthouse\Core\Util::dejson($this->db()->val('SELECT settings_json FROM tenants WHERE id = ?', [$a['tid']]), []);
        $this->assertFalse(array_key_exists('confirm_tested_build', $stored['android_update']), 'confirmation is not stored');
        foreach ([[72, true], [73, false], [74, false]] as [$build, $must]) {
            $this->assertSame($must, $this->ok('GET', '/mobile/update-policy', [], $l, [], ['build' => (string)$build])['must_update'], "build $build");
        }
        $this->assertSame(false, $this->ok('GET', '/mobile/update-policy', [], $l)['must_update'], 'unknown build is never locked out');
        // turning it off releases everybody at once
        $this->ok('POST', '/admin/mobile-updates', $this->policy(['enabled' => false, 'download_url' => '']), $a['admin']);
        $this->assertSame(false, $this->ok('GET', '/mobile/update-policy', [], $l, [], ['build' => '1'])['must_update']);
    }

    public function testOperationsSettingsStrictValidationAuditAndNoLostUpdate(): void
    {
        $a = $this->firm();
        $this->ok('POST', '/admin/mobile-updates', $this->policy(), $a['admin']);
        $s = $this->ok('POST', '/admin/settings', ['gps_interval_moving_sec' => 45, 'day_shift_start' => '07:30'], $a['admin']);
        $this->assertSame(45, $s['settings']['gps_interval_moving_sec']);
        $this->assertSame(73, $s['settings']['android_update']['latest_build'], 'settings save keeps the update policy');
        $cur = $this->ok('GET', '/admin/settings', [], $a['admin'])['settings'];
        $this->assertSame('07:30', $cur['day_shift_start']);
        $this->assertFalse(isset($cur['android_update']), 'settings view shows only operational keys');
        foreach ([['gps_interval_moving_sec' => 5], ['gps_interval_moving_sec' => '45'], ['day_shift_start' => '25:00'], ['food_wage_deduction' => 'yes'],
                     ['partial_shift_policy' => 'AUTO_HALF_DAY'], ['DB_PASS' => 'x'], ['android_update' => []], ['role' => 'ADMIN']] as $bad) {
            $this->assertSame(422, $this->api('POST', '/admin/settings', $bad, $a['admin'])['status'], json_encode($bad));
        }
        $this->assertSame(45, $this->ok('GET', '/admin/settings', [], $a['admin'])['settings']['gps_interval_moving_sec'], 'rejected input changed nothing');
        $audit = $this->db()->one("SELECT detail_json FROM audit_log WHERE tenant_id = ? AND action = 'settings.update' ORDER BY id DESC LIMIT 1", [$a['tid']]);
        $d = json_decode($audit['detail_json'], true);
        $this->assertSame(30, $d['before']['gps_interval_moving_sec']);
        $this->assertSame(45, $d['after']['gps_interval_moving_sec']);
        $this->assertDenied($this->api('POST', '/admin/settings', ['map_poll_sec' => 30], $this->manager($a)));
        $this->assertDenied($this->api('GET', '/admin/settings', [], $this->labour($a)));
        $b = $this->firm('firm-b');
        $this->assertSame(30, $this->ok('GET', '/admin/settings', [], $b['admin'])['settings']['gps_interval_moving_sec'], 'other firm unchanged');
    }

    public function testAdminLoginOnlyChecksUpgradeStatusAndNeverMigrates(): void
    {
        $a = $this->firm();
        $before = (int)$this->db()->val('SELECT COUNT(*) FROM schema_migrations');
        $d = $this->ok('POST', '/auth/login', ['phone' => $a['admin']['phone'], 'secret' => 'AdminPass123', 'client' => 'web']);
        $this->assertSame(true, $d['db_upgrade']['check_on_login']);
        $this->assertSame(false, $d['db_upgrade']['pending']);
        $this->assertSame('cron', $d['db_upgrade']['runner']);
        for ($i = 0; $i < 3; $i++) $this->ok('POST', '/auth/login', ['phone' => $a['admin']['phone'], 'secret' => 'AdminPass123', 'client' => 'web']);
        $this->assertSame($before, (int)$this->db()->val('SELECT COUNT(*) FROM schema_migrations'), 'repeat logins make zero schema changes');
        $l = $this->labour($a);
        $this->assertFalse(isset($this->ok('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'web'])['db_upgrade']), 'only Admins get the upgrade diagnostic');
        $sys = $this->ok('GET', '/admin/system', [], $a['admin']);
        $this->assertSame('none', $sys['auto_upgrade']['next_action']);
    }

    public function testStaffImportRejectsImpossibleDatesAndInFileDuplicateNames(): void
    {
        $a = $this->firm();
        $r = $this->ok('POST', '/staff/import/preview', ['rows' => [
            ['name_hi' => 'रमेश', 'rate_from' => '2026-02-30'],
            ['name_hi' => 'सुनील'], ['name_hi' => 'सुनील'],
            ['name_hi' => 'गोपाल', 'phone' => '९८७६५४३२१०'],
        ]], $a['admin']);
        $rows = $r['rows'] ?? $r['preview'] ?? [];
        $this->assertSame('ERROR', $rows[0]['status'], 'Feb 30 refused');
        $this->assertSame('DUPLICATE', $rows[2]['status'], 'same name twice in one file');
        $this->assertSame('9876543210', $rows[3]['data']['phone'], 'Devanagari phone digits normalised');
    }
}
