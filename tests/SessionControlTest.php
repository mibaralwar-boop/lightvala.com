<?php
declare(strict_types=1);

/** v0.7.4: log out everywhere (Admin for a firm user; self-service for own other sessions). Tenant-scoped, audited. */
final class SessionControlTest extends TestCase
{
    public function testAdminRevokesAllSessionsOfAUserButKeepsTheDeviceBinding(): void
    {
        $f = $this->firm(); $l = $this->labour($f);
        $web = $this->loginWeb($f['slug'], $l['phone'], $l['pin']);
        $r = $this->ok('POST', "/users/{$l['user_id']}/sessions/revoke", [], $f['admin']);
        $this->assertSame(2, $r['sessions_revoked'], 'phone + website session');
        $this->assertSame(401, $this->api('GET', '/me', [], $l)['status']);
        $this->assertSame(401, $this->api('GET', '/me', [], $web)['status']);
        $this->assertSame(200, $this->api('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $l['device']])['status'], 'same phone logs in again without new approval');
        $this->assertContains('sessions.revoke_all', array_column($this->ok('GET', '/admin/audit', [], $f['admin'])['audit'], 'action'));
        // Admin acting on themself keeps the current session
        $other = $this->loginWeb($f['slug'], $f['admin']['phone'], 'AdminPass123');
        $this->ok('POST', "/users/{$f['admin']['user_id']}/sessions/revoke", [], $f['admin']);
        $this->assertSame(200, $this->api('GET', '/me', [], $f['admin'])['status'], 'current session kept');
        $this->assertSame(401, $this->api('GET', '/me', [], $other)['status']);
    }

    public function testOnlyAdminAndOnlyOwnFirm(): void
    {
        $f = $this->firm(); $g = $this->firm('firm-b'); $l = $this->labour($f); $m = $this->manager($f);
        $this->assertDenied($this->api('POST', "/users/{$l['user_id']}/sessions/revoke", [], $m));
        $this->assertDenied($this->api('POST', "/users/{$m['user_id']}/sessions/revoke", [], $l));
        $this->assertSame(404, $this->api('POST', "/users/{$l['user_id']}/sessions/revoke", [], $g['admin'])['status']);
        $this->assertSame(200, $this->api('GET', '/me', [], $l)['status'], 'nothing revoked by refused calls');
    }

    public function testLogoutOtherSessionsSelfService(): void
    {
        $f = $this->firm(); $l = $this->labour($f);
        $web = $this->loginWeb($f['slug'], $l['phone'], $l['pin']);
        $this->assertSame(1, $this->ok('POST', '/auth/logout-all', [], $web)['sessions_revoked'], 'Labour on the website may do this');
        $this->assertSame(200, $this->api('GET', '/me', [], $web)['status']);
        $this->assertSame(401, $this->api('GET', '/me', [], $l)['status'], 'phone session ended');
    }
}
