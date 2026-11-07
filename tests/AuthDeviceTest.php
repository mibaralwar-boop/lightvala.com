<?php
declare(strict_types=1);

use Lighthouse\Core\{Clock, Db};

/** Login security, sessions, forced secret change, single-device binding. */
final class AuthDeviceTest extends TestCase
{
    public function testHealthIsPublicAndNoOtpRoutes(): void
    {
        $d = $this->ok('GET', '/health');
        $this->assertSame('ok', $d['status']);
        $this->assertSame(404, $this->api('POST', '/auth/otp/request', ['phone' => '9876543210'])['status'], 'OTP route must not exist');
        $this->assertSame(404, $this->api('POST', '/auth/otp/verify', [])['status']);
    }

    public function testPasswordLoginLockoutNoEnumeration(): void
    {
        $f = $this->firm();
        $phone = $f['admin']['phone'];
        $unknown = $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => '9811111111', 'secret' => 'whatever123', 'client' => 'web']);
        $wrong = $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $phone, 'secret' => 'WrongPass999', 'client' => 'web']);
        $badFirm = $this->api('POST', '/auth/login', ['firm' => 'nope', 'phone' => $phone, 'secret' => 'AdminPass123', 'client' => 'web']);
        foreach ([$unknown, $wrong, $badFirm] as $r) { $this->assertSame(401, $r['status']); $this->assertSame('login_failed', $r['body']['error']['code']); }
        $this->assertSame($unknown['body']['error'], $wrong['body']['error'], 'unknown user and wrong password must look identical');
        for ($i = 0; $i < 7; $i++) $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $phone, 'secret' => 'WrongPass999', 'client' => 'web']);
        $locked = $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $phone, 'secret' => 'AdminPass123', 'client' => 'web']);
        $this->assertSame(423, $locked['status'], 'account locks after 8 failures even with the right password');
        Clock::advance('+16 minutes');
        $this->ok('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $phone, 'secret' => 'AdminPass123', 'client' => 'web']);
        $this->assertTrue((int)$this->db()->val("SELECT COUNT(*) FROM audit_log WHERE action = 'login.locked'") >= 1);
    }

    /** Regression guard: firm/phone/secret are trimmed by V::str, so paste/autofill spaces and +91 formatting never cause a login failure. */
    public function testEdgeWhitespaceFromPasteOrAutofillIsTolerated(): void
    {
        $f = $this->firm();
        $phone = $f['admin']['phone'];
        foreach (['AdminPass123 ', ' AdminPass123', "AdminPass123\t", '  AdminPass123  '] as $s) {
            $this->ok('POST', '/auth/login', ['firm' => ' Firm-A ', 'phone' => '+91 ' . substr($phone, 0, 5) . ' ' . substr($phone, 5), 'secret' => $s, 'client' => 'web']);
        }
        $this->assertSame(0, (int)$this->db()->val('SELECT failed_logins FROM users WHERE phone = ? AND role = ?', [$phone, 'ADMIN']));
        // inner characters still matter, and a whitespace-padded WRONG secret is still one generic failure
        foreach (['AdminPass 123', 'adminpass123 ', ' WrongPass999 ', '   '] as $s) {
            $r = $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $phone, 'secret' => $s, 'client' => 'web']);
            $this->assertSame(401, $r['status'], "must fail: [$s]");
            $this->assertSame('login_failed', $r['body']['error']['code']);
        }
        $this->assertSame(4, (int)$this->db()->val('SELECT failed_logins FROM users WHERE phone = ? AND role = ?', [$phone, 'ADMIN']), 'each failed attempt counts once');
    }

    public function testRateLimitPerIpAndAccount(): void
    {
        $f = $this->firm();
        $last = null;
        for ($i = 0; $i < 41; $i++) $last = $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => '98' . str_pad((string)$i, 8, '1'), 'secret' => 'x1234567890', 'client' => 'web'], null, [], [], [], '203.0.113.9');
        $this->assertSame(429, $last['status'], '41st attempt from one IP is rate limited');
    }

    public function testSecretsAreHashedAndNeverLogged(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $h = $this->db()->val('SELECT secret_hash FROM users WHERE id = ?', [$l['user_id']]);
        $this->assertTrue(str_starts_with((string)$h, '$2y$'), 'bcrypt hash');
        $this->assertTrue(password_verify($l['pin'], $h));
        $audit = json_encode($this->db()->all('SELECT * FROM audit_log'));
        foreach ([$l['pin'], 'AdminPass123', '$2y$'] as $secret) $this->assertStringNotContains($secret, (string)$audit, "audit log must not contain $secret");
        $tok = $this->db()->all('SELECT token_hash FROM sessions');
        foreach ($tok as $t) $this->assertSame(64, strlen($t['token_hash']), 'only sha256 of tokens is stored');
        $this->assertSame(0, (int)$this->db()->val('SELECT COUNT(*) FROM sessions WHERE token_hash = ?', [$l['token']]));
    }

    public function testWeakSecretsRefused(): void
    {
        $f = $this->firm();
        $w = $this->worker($f);
        foreach (['111111', '123456', '12345', 'abcdef'] as $pin) {
            $r = $this->api('POST', "/workers/$w/link-login", ['phone' => self::phone(), 'pin' => $pin], $f['admin']);
            $this->assertSame(422, $r['status'], "pin $pin");
        }
        $r = $this->api('POST', '/staff', ['role' => 'MANAGER', 'name' => 'M', 'phone' => self::phone(), 'password' => 'short1'], $f['admin']);
        $this->assertError('weak_password', $r);
    }

    public function testLabourWebSessionIsOwnDataOnly(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $bindings = (int)$this->db()->val('SELECT COUNT(*) FROM device_bindings');
        $d = $this->ok('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'web']);
        $this->assertSame('LABOUR', $d['user']['role']);
        $this->assertSame($bindings, (int)$this->db()->val('SELECT COUNT(*) FROM device_bindings'), 'a web login never creates or changes a device binding');
        $this->assertSame('WEB', $this->db()->val('SELECT kind FROM sessions WHERE token_hash = ?', [\Lighthouse\Core\Util::sha($d['token'])]));
        $this->assertError('labour_app_only', $this->api('POST', '/duty/start', [], ['token' => $d['token']]));
    }

    public function testMobileTokenNeedsItsDeviceId(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $this->ok('GET', '/me', [], $l);
        $this->assertSame(401, $this->api('GET', '/me', [], ['token' => $l['token']])['status'], 'no X-Device-Id');
        $this->assertSame(401, $this->api('GET', '/me', [], ['token' => $l['token'], 'device' => 'other-device-123456789'])['status'], 'wrong X-Device-Id');
    }

    public function testSecondDeviceBlockedUntilAdminApproval(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $this->onDuty($l);
        $phone2 = 'install-second-phone-' . bin2hex(random_bytes(4));
        $r = $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $phone2, 'device_label' => 'New phone']);
        $this->assertSame(403, $r['status']);
        $this->assertError('device_change_pending', $r);
        $this->assertFalse(isset($r['body']['data']['token']), 'no session for the new phone');
        $reqId = $r['body']['error']['request_id'];
        // repeat attempt does not create a second request
        $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $phone2]);
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM device_bindings WHERE user_id = ? AND status = 'PENDING'", [$l['user_id']]));
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'DEVICE_CHANGE'"), 'Admin notified once');
        // old phone still works until approval
        $this->ok('GET', '/me', [], $l);
        $mgr = $this->manager($f);
        $this->assertDenied($this->api('POST', "/admin/devices/$reqId/decide", ['decision' => 'approve'], $mgr), 'manager cannot approve devices');
        $list = $this->ok('GET', '/admin/devices', [], $f['admin']);
        $this->assertSame($reqId, $list['requests'][0]['id']);
        $d = $this->ok('POST', "/admin/devices/$reqId/decide", ['decision' => 'approve'], $f['admin']);
        $this->assertSame('ACTIVE', $d['status']);
        $this->assertSame(401, $this->api('GET', '/me', [], $l)['status'], 'old phone session revoked');
        $this->assertSame(0, (int)$this->db()->val("SELECT COUNT(*) FROM duty_sessions WHERE user_id = ? AND status = 'ACTIVE'", [$l['user_id']]), 'old phone duty ended');
        $new = $this->loginMobile('firm-a', $l['phone'], $l['pin'], $phone2);
        $this->ok('GET', '/me', [], $new);
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM device_bindings WHERE user_id = ? AND status = 'ACTIVE'", [$l['user_id']]));
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM audit_log WHERE action = 'device.approve'"));
    }

    public function testDeviceRejectKeepsOldPhone(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $r = $this->api('POST', '/auth/login', ['firm' => 'firm-a', 'phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => 'install-suspicious-0001']);
        $id = $r['body']['error']['request_id'];
        $this->ok('POST', "/admin/devices/$id/decide", ['decision' => 'reject', 'reason' => 'not his phone'], $f['admin']);
        $this->ok('GET', '/me', [], $l);
        $again = $this->api('POST', "/admin/devices/$id/decide", ['decision' => 'approve'], $f['admin']);
        $this->assertSame(409, $again['status'], 'cannot re-decide');
    }

    public function testSecretPolicyResetAndMustChange(): void
    {
        $f = $this->firm();
        $phone = self::phone();
        $staff = $this->ok('POST', '/staff', ['role' => 'MANAGER', 'name' => 'M', 'phone' => $phone, 'password' => 'TempPass123', 'template' => 'site_manager'], $f['admin']);
        $m = $this->loginWeb('firm-a', $phone, 'TempPass123');
        $this->assertTrue($m['user']['must_change_secret']);
        $this->assertError('secret_change_required', $this->api('GET', '/workers', [], $m));
        $this->ok('GET', '/me', [], $m);
        $this->assertSame(401, $this->api('POST', '/auth/secret/change', ['current' => 'nope', 'new' => 'NewPass12345'], $m)['status']);
        $this->ok('POST', '/auth/secret/change', ['current' => 'TempPass123', 'new' => 'NewPass12345'], $m);
        $this->ok('GET', '/workers', [], $m);
        // Admin reset revokes the manager's sessions; manager cannot reset anyone
        $this->assertDenied($this->api('POST', "/users/{$f['admin']['user_id']}/secret", ['secret' => 'Hijack12345'], $m));
        $this->ok('POST', "/users/{$staff['user_id']}/secret", ['secret' => 'Reset123456'], $f['admin']);
        $this->assertSame(401, $this->api('GET', '/me', [], $m)['status'], 'reset revokes sessions');
    }

    public function testLogoutRevokesServerSide(): void
    {
        $f = $this->firm();
        $this->ok('POST', '/auth/logout', [], $f['admin']);
        $this->assertSame(401, $this->api('GET', '/me', [], $f['admin'])['status']);
    }

    public function testSessionExpiry(): void
    {
        $f = $this->firm();
        Clock::advance('+13 hours');
        $this->assertSame(401, $this->api('GET', '/me', [], $f['admin'])['status'], 'web session lasts 12 h');
    }

    public function testSuspendedFirmAndExpiredPlan(): void
    {
        $f = $this->firm();
        $this->db()->exec("UPDATE tenants SET service_expires_at = ? WHERE id = ?", ['2026-11-01 00:00:00', $f['tid']]);
        $this->ok('GET', '/workers', [], $f['admin']);
        $this->assertSame(402, $this->api('POST', '/venues', ['name_hi' => 'x', 'name_en' => 'x'], $f['admin'])['status'], 'expired plan is read-only');
        $this->db()->exec("UPDATE tenants SET status = 'SUSPENDED' WHERE id = ?", [$f['tid']]);
        $this->assertSame(402, $this->api('GET', '/workers', [], $f['admin'])['status']);
    }

    public function testPlatformOperatorSeparateFromFirmRoles(): void
    {
        $f = $this->firm();
        $this->db()->insert('platform_admins', ['id' => \Lighthouse\Core\Util::uuid(), 'email' => 'owner@example.com', 'password_hash' => password_hash('PlatformPass99', PASSWORD_DEFAULT), 'status' => 'ACTIVE', 'created_at' => Clock::nowSql()]);
        $this->assertSame(401, $this->api('GET', '/platform/tenants', [], $f['admin'])['status'], 'firm admin token is not a platform session');
        $p = $this->ok('POST', '/platform/login', ['email' => 'owner@example.com', 'password' => 'PlatformPass99']);
        $list = $this->ok('GET', '/platform/tenants', [], ['token' => $p['token']]);
        $this->assertSame(1, count($list['tenants'] ?? $list));
        $this->assertSame(401, $this->api('GET', '/workers', [], ['token' => $p['token']])['status'], 'platform token cannot read firm data');
        $bad = $this->api('POST', '/platform/tenants', ['slug' => 'firm-b', 'name_hi' => 'b', 'name_en' => 'b', 'plan_id' => \Lighthouse\Core\Util::uuid(), 'admin_phone' => self::phone(), 'admin_name' => 'B', 'admin_password' => 'BAdmin12345'], ['token' => $p['token']]);
        $this->assertSame(404, $bad['status'], 'unknown plan id refused');
    }
}
