<?php
declare(strict_types=1);

use Lighthouse\Core\{Clock, Util};

/**
 * v0.7.0: functional coverage for the routes that were only permission-tested before (route trace "PARTIAL").
 * Each test checks the happy path AND the role/tenant boundary of that route. Synthetic data only.
 */
final class RouteCoverageTest extends TestCase
{
    public function testLanguageIsPerUserAndValidated(): void
    {
        $f = $this->firm(); $l = $this->labour($f);
        $this->assertSame('en', $this->ok('POST', '/me/lang', ['lang' => 'en'], $l)['lang']);
        $this->assertSame('en', $this->ok('GET', '/me', [], $l)['user']['lang']);
        $this->assertSame('hi', $this->ok('GET', '/me', [], $f['admin'])['user']['lang'] ?? 'hi', 'other users unaffected');
        $this->assertSame(422, $this->api('POST', '/me/lang', ['lang' => 'fr'], $l)['status']);
    }

    public function testPendingAttendanceListIsScopedToTheManagersSites(): void
    {
        $f = $this->firm(); $s1 = $this->site($f, 'Royal Garden'); $s2 = $this->site($f, 'Krishna Resort', null, 27.58, 76.61);
        $w1 = $this->worker($f); $w2 = $this->worker($f, 80000, 'मोहन');
        foreach ([[$w1, $s1], [$w2, $s2]] as [$w, $s]) {
            $this->assign($f, $w, $s['site_id']);
            $this->ok('POST', '/attendance/assisted', ['worker_id' => $w, 'event_site_id' => $s['site_id'], 'verified_by' => 'KNOWN_PERSONALLY', 'shift_kind' => 'DAY', 'business_date' => '2026-11-10'], $f['admin']);
        }
        $all = $this->ok('GET', '/attendance/pending', [], $f['admin']);
        $this->assertSame(2, count($all['attendance'] ?? $all['pending'] ?? []), 'admin sees both');
        $m = $this->manager($f, 'site_manager');
        $this->ok('POST', '/manager-sites', ['user_id' => $m['user_id'], 'event_site_id' => $s1['site_id']], $f['admin']);
        $mine = $this->ok('GET', '/attendance/pending', [], $m);
        $rows = $mine['attendance'] ?? $mine['pending'] ?? [];
        $this->assertSame(1, count($rows), 'manager sees only the granted site');
        $this->assertSame($w1, $rows[0]['worker_id']);
        $this->assertDenied($this->api('GET', '/attendance/pending', [], $this->labour($f)));
    }

    public function testRepeatWorkerMatchingAndQuickOneDayNeverAutoMerge(): void
    {
        $f = $this->firm(); $s = $this->site($f);
        $phone = self::phone();
        $old = $this->ok('POST', '/workers', ['name_hi' => 'सुरेश', 'phone' => $phone, 'rate_paise' => 70000, 'rate_from' => '2026-01-01'], $f['admin'])['worker']['id'];
        $m = $this->ok('GET', '/workers/matches', [], $f['admin'], [], ['name' => 'सुरेश', 'phone' => '+91 ' . $phone]);
        $this->assertSame($old, $m['matches'][0]['worker']['id']);
        $this->assertContains('PHONE', $m['matches'][0]['evidence']);
        $q = $this->ok('POST', '/workers/quick-one-day', ['name_hi' => 'सुरेश', 'phone' => $phone, 'rate_paise' => 70000, 'rate_from' => '2026-01-01', 'event_site_id' => $s['site_id'], 'business_date' => '2026-11-10'], $f['admin']);
        $this->assertTrue($q['needs_decision'] ?? false, 'possible repeat worker → ask, never merge or duplicate silently');
        $before = (int)$this->db()->val('SELECT COUNT(*) FROM workers WHERE tenant_id = ?', [$f['tid']]);
        $n = $this->ok('POST', '/workers/quick-one-day', ['name_hi' => 'नया लेबर', 'phone_type' => 'NONE', 'rate_paise' => 60000, 'rate_from' => '2026-01-01', 'event_site_id' => $s['site_id'], 'business_date' => '2026-11-10'], $f['admin']);
        $this->assertSame('ONE_DAY', $n['worker']['category']);
        $this->assertSame($before + 1, (int)$this->db()->val('SELECT COUNT(*) FROM workers WHERE tenant_id = ?', [$f['tid']]));
        $this->assertSame(1, (int)$this->db()->val('SELECT COUNT(*) FROM assignments WHERE worker_id = ?', [$n['worker']['id']]), 'assigned to the site for that day');
        $g = $this->firm('firm-b');
        $this->assertSame([], $this->ok('GET', '/workers/matches', [], $g['admin'], [], ['phone' => $phone])['matches'], 'no cross-firm matches');
        $this->assertDenied($this->api('POST', '/workers/quick-one-day', ['name_hi' => 'x'], $this->manager($f)));
    }

    public function testWorkerCategoryAdminOnlyAndTenantScoped(): void
    {
        $f = $this->firm(); $w = $this->worker($f);
        $this->assertSame('TEMPORARY', $this->ok('POST', "/workers/$w/category", ['category' => 'TEMPORARY'], $f['admin'])['worker']['category']);
        $this->assertSame(422, $this->api('POST', "/workers/$w/category", ['category' => 'BOSS'], $f['admin'])['status']);
        $this->assertDenied($this->api('POST', "/workers/$w/category", ['category' => 'PERMANENT'], $this->manager($f)));
        $this->assertSame(404, $this->api('POST', "/workers/$w/category", ['category' => 'PERMANENT'], $this->firm('firm-b')['admin'])['status']);
    }

    public function testTripEndIsDriverOwnedIdempotentAndOdometerChecked(): void
    {
        $f = $this->firm(); $veh = $this->vehicle($f);
        $d = $this->manager($f, 'driver', [], true);
        $trip = $this->ok('POST', '/trips', ['vehicle_id' => $veh, 'client_submission_id' => 'rc-trip', 'odo_start' => 1000], $d)['trip'];
        $other = $this->manager($f, 'driver', [], true);
        $this->assertDenied($this->api('POST', "/trips/{$trip['id']}/end", ['odo_end' => 1100], $other), 'another driver cannot end my trip');
        $this->assertSame(422, $this->api('POST', "/trips/{$trip['id']}/end", ['odo_end' => 900], $d)['status'], 'odometer cannot go backwards');
        $e = $this->ok('POST', "/trips/{$trip['id']}/end", ['odo_end' => 1100], $d);
        $this->assertSame('ENDED', $e['trip']['status'] ?? null);
        $this->assertTrue($this->ok('POST', "/trips/{$trip['id']}/end", ['odo_end' => 1100], $d)['_already_ended'] ?? false, 'retry is harmless');
        $this->assertSame(404, $this->api('POST', "/trips/{$trip['id']}/end", [], $this->firm('firm-b')['admin'])['status']);
    }

    public function testAuditLogIsAdminOnlyOwnFirmAndHasNoSecrets(): void
    {
        $f = $this->firm(); $l = $this->labour($f); $g = $this->firm('firm-b');
        $this->ok('POST', "/users/{$l['user_id']}/secret", ['secret' => '730561'], $f['admin']);
        $a = $this->ok('GET', '/admin/audit', [], $f['admin'])['audit'];
        $this->assertTrue(count($a) > 0);
        $this->assertContains('secret.reset', array_column($a, 'action'));
        $this->assertStringNotContains('730561', json_encode($a), 'audit never stores a PIN');
        $this->assertSame([], array_values(array_filter($this->ok('GET', '/admin/audit', [], $g['admin'])['audit'], fn($r) => $r['action'] === 'secret.reset')), 'other firm sees none of it');
        $this->assertDenied($this->api('GET', '/admin/audit', [], $this->manager($f)));
    }

    public function testPlatformOperatorPlansAndFirmStatus(): void
    {
        $f = $this->firm();
        $this->db()->insert('platform_admins', ['id' => Util::uuid(), 'email' => 'ops-rc@example.com', 'password_hash' => password_hash('OpsPass12345', PASSWORD_DEFAULT), 'status' => 'ACTIVE', 'created_at' => Clock::nowSql()]);
        $op = ['token' => $this->ok('POST', '/platform/login', ['email' => 'ops-rc@example.com', 'password' => 'OpsPass12345'])['token']];
        $plan = $this->ok('POST', '/platform/plans', ['code' => 'basic', 'name' => 'Basic', 'price_paise' => 99900, 'trial_days' => 14], $op)['plan_id'];
        $this->assertTrue(Util::isUuid($plan));
        $this->assertDenied($this->api('POST', '/platform/plans', ['code' => 'x', 'name' => 'x'], $f['admin']), 'a firm Admin is not a platform operator');
        $this->ok('POST', "/platform/tenants/{$f['tid']}/status", ['status' => 'SUSPENDED'], $op);
        $this->assertSame(402, $this->api('GET', '/me', [], $f['admin'])['status'], 'suspended firm: existing sessions stop');
        $this->ok('POST', "/platform/tenants/{$f['tid']}/status", ['status' => 'ACTIVE'], $op);
        $this->assertSame(200, $this->api('GET', '/me', [], $f['admin'])['status'], 'reactivated, data intact');
        $this->assertSame(422, $this->api('POST', "/platform/tenants/{$f['tid']}/status", ['status' => 'DELETED'], $op)['status'], 'no delete action exists');
        $this->assertDenied($this->api('POST', "/platform/tenants/{$f['tid']}/status", ['status' => 'SUSPENDED'], $f['admin']));
    }

    /** Server speech-to-text is provider-dependent: without a configured provider the app gets a clear fallback. */
    public function testVoiceAudioWithoutProviderFallsBackSafely(): void
    {
        $f = $this->firm(); $l = $this->labour($f);
        $tmp = tempnam(sys_get_temp_dir(), 'aud');
        $pcm = str_repeat("\0\0", 8000); // 0.5 s of silence, 16 kHz mono 16-bit: a real WAV, no speech
        file_put_contents($tmp, 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($pcm)) . $pcm);
        $r = $this->api('POST', '/voice/audio', [], $l, [], [], ['audio' => ['name' => 'a.wav', 'type' => 'audio/wav', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($tmp)]]);
        $this->assertSame(200, $r['status']);
        $this->assertSame(false, $r['body']['data']['transcribed']);
        $this->assertSame('DEVICE_ASR_OR_TAP', $r['body']['data']['fallback']);
        $this->assertSame(0, (int)$this->db()->val('SELECT COUNT(*) FROM journal_entries WHERE tenant_id = ?', [$f['tid']]), 'nothing posted');
        $this->assertSame(422, $this->api('POST', '/voice/audio', [], $l)['status'], 'no file → validation error');
    }
}
