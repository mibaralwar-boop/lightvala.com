<?php
declare(strict_types=1);

/**
 * v0.7.0 P0: the exact /auth/login contract the native Android app depends on (mobile/lib/screens/login_screen.dart,
 * mobile/lib/core/api.dart, mobile/lib/core/session.dart). If any field below changes, the app's login breaks.
 * Synthetic accounts only; no real PIN or customer data.
 */
final class MobileLoginContractTest extends TestCase
{
    private function mob(string $phone, string $secret, string $install, ?string $firm = null): array
    {
        $b = ['phone' => $phone, 'secret' => $secret, 'client' => 'mobile', 'install_id' => $install, 'device_label' => 'Android'];
        if ($firm !== null) $b['firm'] = $firm;
        return $this->api('POST', '/auth/login', $b);
    }

    /** Success shape read by Session.save(): token, user.role in the 3 roles, user.firm.slug, must_change_secret bool. */
    public function testFirmlessMobileLoginSuccessShapeAndDeviceHeader(): void
    {
        $f = $this->firm('lightvala-a');
        $l = $this->labour($f);
        $install = 'and-' . bin2hex(random_bytes(10));
        // the phone is already bound by labour(); log in again from that SAME installation without firm code
        $r = $this->mob($l['phone'], $l['pin'], $l['device']);
        $d = $this->assertStatus(200, $r);
        $this->assertTrue($r['body']['ok'] === true);
        $this->assertTrue(is_string($d['token']) && strlen($d['token']) >= 32, 'opaque bearer token');
        $this->assertTrue(is_int($d['expires_in']) && $d['expires_in'] > 0);
        $this->assertContains($d['user']['role'], ['ADMIN', 'MANAGER', 'LABOUR']);
        $this->assertSame('lightvala-a', $d['user']['firm']['slug']);
        $this->assertSame(false, $d['user']['must_change_secret']);
        $this->assertTrue(is_array($d['user']['capabilities']));
        $this->assertFalse(isset($d['user']['secret_hash']), 'no hash in the response');
        $this->assertStringNotContains($l['pin'], json_encode($r['body']), 'PIN never echoed');
        // GET /me needs the bound installation id (X-Device-Id); without it the token alone is useless
        $who = ['token' => $d['token'], 'device' => $l['device']];
        $this->assertSame(200, $this->api('GET', '/me', [], $who)['status']);
        $this->assertError('device_not_active', $this->api('GET', '/me', [], ['token' => $d['token']]));
        $this->assertError('device_not_active', $this->api('GET', '/me', [], ['token' => $d['token'], 'device' => $install]));
    }

    /** Pasted / typed formats the app and website both accept (same rule as mobile/lib/core/phone.dart). */
    public function testPhoneFormatsNormaliseToOneAccount(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $p = $l['phone'];
        foreach (['+91 ' . substr($p, 0, 5) . ' ' . substr($p, 5), '+91-' . $p, '91' . $p, '0' . $p, '(' . substr($p, 0, 5) . ') ' . substr($p, 5)] as $form) {
            $this->assertSame(200, $this->mob($form, $l['pin'], $l['device'])['status'], "format [$form]");
        }
        foreach (['12345', '5' . substr($p, 1), $p . '1', ''] as $bad) {
            $r = $this->mob($bad, $l['pin'], $l['device']);
            $this->assertSame(422, $r['status'], "bad phone [$bad]");
        }
    }

    /** P0 field cause: a Hindi keyboard types the correct PIN as Devanagari digits. */
    public function testDevanagariDigitPinIsTheSamePin(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $hindi = strtr($l['pin'], ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
        $this->assertSame(200, $this->mob($l['phone'], $hindi, $l['device'])['status'], 'Devanagari PIN accepted on mobile');
        $this->assertSame(200, $this->api('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $hindi, 'client' => 'web'])['status'], 'and on the website');
        $this->assertSame(0, (int)$this->db()->val('SELECT failed_logins FROM users WHERE id = ?', [$l['user_id']]));
        // Admin sets a new PIN with a Hindi keyboard; the labour logs in with ASCII digits
        $this->ok('POST', "/users/{$l['user_id']}/secret", ['secret' => '४७२९१८'], $f['admin']);
        $this->assertSame(200, $this->mob($l['phone'], '472918', $l['device'])['status']);
        // a password with letters is never altered: Devanagari digits there are NOT converted
        $this->assertSame('Abc१२३', \Lighthouse\Auth\AuthService::canonicalSecret('Abc१२३'));
        $this->assertSame('123456', \Lighthouse\Auth\AuthService::canonicalSecret('१२३४५६'));
        // wrong PIN in Devanagari is still one ordinary failure
        $this->assertError('login_failed', $this->mob($l['phone'], '१११२२२', $l['device']));
    }

    /** Errors the app turns into specific screens: field names and extra keys must stay exactly like this. */
    public function testErrorEnvelopeFieldsTheAppReads(): void
    {
        $f = $this->firm('firm-x');
        $l = $this->labour($f);
        // second phone -> 403 device_change_pending with request_id, no token
        $r = $this->mob($l['phone'], $l['pin'], 'and-' . bin2hex(random_bytes(10)));
        $this->assertSame(403, $r['status']);
        $this->assertSame('device_change_pending', $r['body']['error']['code']);
        $this->assertTrue(is_string($r['body']['error']['request_id'] ?? null), 'request_id at error level');
        $this->assertTrue($r['body']['error']['message_hi'] !== '' && $r['body']['error']['message_en'] !== '');
        $this->assertFalse(isset($r['body']['data']));
        // missing / too-short installation id -> 422 with field name
        $r = $this->api('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile']);
        $this->assertSame(422, $r['status']);
        $this->assertSame('missing_field', $r['body']['error']['code']);
        $this->assertSame('install_id', $r['body']['error']['field'] ?? null);
        $this->assertSame(422, $this->mob($l['phone'], $l['pin'], 'short')['status']);
        // same phone + same PIN in two firms -> 409 choose_firm with firms[{slug,name_hi,name_en}]
        $g = $this->firm('firm-y');
        $this->ok('POST', '/workers', ['name_hi' => 'राम', 'phone' => $l['phone'], 'rate_paise' => 80000, 'rate_from' => '2026-01-01', 'create_login' => 1, 'pin' => $l['pin']], $g['admin']);
        $r = $this->mob($l['phone'], $l['pin'], $l['device']);
        $this->assertSame(409, $r['status']);
        $this->assertSame('choose_firm', $r['body']['error']['code']);
        $slugs = array_column($r['body']['error']['firms'], 'slug'); sort($slugs);
        $this->assertSame(['firm-x', 'firm-y'], $slugs);
        foreach ($r['body']['error']['firms'] as $fm) $this->assertSame(['slug', 'name_hi', 'name_en'], array_keys($fm));
        $this->assertSame(200, $this->mob($l['phone'], $l['pin'], $l['device'], 'firm-x')['status'], 'chosen firm logs in on the bound phone');
        // wrong PIN -> 401 login_failed; after 8 failures -> 423 account_locked
        for ($i = 0; $i < 8; $i++) $this->assertError('login_failed', $this->mob($l['phone'], '9' . str_pad((string)$i, 5, '7'), $l['device'], 'firm-x'));
        $this->assertSame(423, $this->mob($l['phone'], $l['pin'], $l['device'], 'firm-x')['status'], 'locked even with the right PIN');
    }

    /** Admin approves a new phone -> old token dies, new phone logs in; rejection keeps the old phone. */
    public function testNewPhoneApprovalTransfersTheSession(): void
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $newInstall = 'and-' . bin2hex(random_bytes(10));
        $req = $this->mob($l['phone'], $l['pin'], $newInstall)['body']['error']['request_id'];
        $this->assertSame(1, count($this->ok('GET', '/admin/devices', [], $f['admin'])['requests']));
        $this->ok('POST', "/admin/devices/$req/decide", ['decision' => 'approve'], $f['admin']);
        $this->assertSame(401, $this->api('GET', '/me', [], $l)['status'], 'old phone token revoked');
        $this->assertSame(200, $this->mob($l['phone'], $l['pin'], $newInstall)['status'], 'new phone logs in');
        $this->assertError('device_change_pending', $this->mob($l['phone'], $l['pin'], $l['device']), 'old phone now needs approval itself');
    }
}
