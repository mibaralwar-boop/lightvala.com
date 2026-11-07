<?php
declare(strict_types=1);

/**
 * Labour on the website (lightvala.com): a real self-service dashboard, but ONLY the worker's own data, enforced by the
 * server (AuthService::LABOUR_WEB_ROUTES). Everything that needs the one Admin-approved phone (duty, GPS, attendance,
 * voice reports, photos) is refused in a web session, so the One Labour – One Device rule cannot be bypassed.
 */
final class LabourWebTest extends TestCase
{
    private function webLogin(array $l): array
    {
        $d = $this->ok('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'web']);
        return ['token' => $d['token'], 'user' => $d['user']];
    }

    public function testOwnDataReadable(): void
    {
        $f = $this->firm();
        $l = $this->labour($f, 90000, 'मोहन');
        $w = $this->webLogin($l);
        $this->assertSame('LABOUR', $w['user']['role']);
        $dash = $this->ok('GET', '/me/dashboard', [], $w);
        $this->assertTrue(array_key_exists('balance', $dash) && array_key_exists('duty', $dash) && array_key_exists('today_jobs', $dash));
        foreach (['/me', '/me/calendar', '/me/jobs', '/me/attendance', '/me/ledger', '/me/advances', '/me/media', '/me/notifications', '/duty/state'] as $p) {
            $this->ok('GET', $p, [], $w);
        }
    }

    public function testAdvanceRequestFromWebIsOwnAndIdempotent(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $other = $this->labour($f, 80000, 'सीता');
        $w = $this->webLogin($l);
        $body = ['amount_paise' => 50000, 'client_submission_id' => 'web-adv-1', 'worker_id' => $other['worker_id']];
        $a1 = $this->ok('POST', '/me/advances', $body, $w);
        $a2 = $this->ok('POST', '/me/advances', $body, $w);
        $this->assertSame($a1['advance_request']['id'], $a2['advance_request']['id'], 'same submission id → no duplicate request');
        $row = $this->db()->one('SELECT worker_id, status FROM advance_requests WHERE id = ?', [$a1['advance_request']['id']]);
        $this->assertSame($l['worker_id'], $row['worker_id'], 'a labour can only ask for themselves (worker_id in the body is ignored)');
        $this->assertSame(1, (int)$this->db()->val('SELECT COUNT(*) FROM advance_requests'));
        $this->assertSame(0, (int)$this->db()->val("SELECT COUNT(*) FROM journal_entries"), 'a request never moves money');
    }

    public function testDeviceBoundAndStaffActionsRefusedOnWeb(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $w = $this->webLogin($l);
        $deny = [
            ['POST', '/duty/start', []], ['POST', '/duty/stop', []], ['POST', '/duty/locations', ['points' => []]], ['POST', '/duty/confirm-site', []],
            ['POST', '/voice/reports', ['text' => 'बीस लाइट लग गई']], ['POST', '/voice/confirm', []], ['POST', '/media/photos', []],
            ['POST', '/attendance/assisted', []], ['GET', '/workers', []], ['GET', '/admin/overview', []], ['GET', '/approvals', []],
            ['GET', '/finance/cashbook', []], ['POST', '/advances/pay', []], ['GET', "/workers/{$l['worker_id']}/ledger", []], ['GET', '/users', []],
        ];
        foreach ($deny as [$m, $p, $b]) {
            $r = $this->api($m, $p, $b, $w);
            $this->assertSame(403, $r['status'], "$m $p must be refused on the web");
            $this->assertError('labour_app_only', $r, "$m $p");
        }
        // the same worker's phone session still works for duty (device binding untouched)
        $this->ok('GET', '/duty/state', [], $l);
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM device_bindings WHERE user_id = ? AND status = 'ACTIVE'", [$l['user_id']]));
    }

    public function testCannotSeeOtherPeoplesMediaOrFirms(): void
    {
        $a = $this->firm('firm-a'); $b = $this->firm('firm-b');
        $l = $this->labour($a);
        $w = $this->webLogin($l);
        $photoA = $this->assertStatus(200, $this->api('POST', '/media/photos', ['client_submission_id' => 'pa', 'purpose' => 'RECEIPT'], $a['admin'], [], [], $this->jpeg()))['media']['id'];
        $photoB = $this->assertStatus(200, $this->api('POST', '/media/photos', ['client_submission_id' => 'pb', 'purpose' => 'RECEIPT'], $b['admin'], [], [], $this->jpeg()))['media']['id'];
        $this->assertDenied($this->api('GET', "/media/$photoA/url", [], $w), 'admin receipt of own firm is not a labour\'s media');
        $this->assertDenied($this->api('GET', "/media/$photoB/url", [], $w), 'other firm media');
        $this->assertSame('firm-a', $this->ok('GET', '/me', [], $w)['user']['firm']['slug']);
    }

    public function testWebSessionShorterAndPinChangeWorks(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $w = $this->webLogin($l);
        $exp = (string)$this->db()->val('SELECT expires_at FROM sessions WHERE token_hash = ?', [\Lighthouse\Core\Util::sha($w['token'])]);
        $hours = (strtotime($exp . ' UTC') - \Lighthouse\Core\Clock::now()->getTimestamp()) / 3600;
        $this->assertTrue($hours > 7.9 && $hours <= 8.0, "labour web session lasts 8 h, got $hours");
        $this->ok('POST', '/auth/secret/change', ['current' => $l['pin'], 'new' => '482913'], $w);
        $this->ok('POST', '/auth/logout', [], $w);
        $this->assertSame(401, $this->api('GET', '/me', [], $w)['status']);
    }
}
