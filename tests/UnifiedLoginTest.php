<?php
declare(strict_types=1);

use Lighthouse\Core\Clock;
use Lighthouse\Modules\Setup;

/**
 * One website, one login: the firm is found from mobile + password/PIN. The firm code is optional and is asked only
 * when the SAME mobile + secret opens accounts in more than one firm. Tenant isolation and lockout must be unchanged.
 */
final class UnifiedLoginTest extends TestCase
{
    private function login(array $b): array { return $this->api('POST', '/auth/login', $b + ['client' => 'web']); }

    public function testFirmIsFoundFromPhoneAndSecret(): void
    {
        $a = $this->firm('firm-a'); $b = $this->firm('firm-b');
        $d = $this->assertStatus(200, $this->login(['phone' => $a['admin']['phone'], 'secret' => 'AdminPass123']));
        $this->assertSame('firm-a', $d['user']['firm']['slug']);
        $this->assertSame('ADMIN', $d['user']['role']);
        // the session really belongs to firm A and sees nothing of firm B
        $who = ['token' => $d['token']];
        $this->assertSame('firm-a', $this->ok('GET', '/me', [], $who)['user']['firm']['slug']);
        $this->worker($b);
        $this->assertSame(0, count($this->ok('GET', '/workers', [], $who)['workers']));
        // giving the firm code still works exactly as before (old app versions)
        $this->assertStatus(200, $this->login(['firm' => 'firm-a', 'phone' => $a['admin']['phone'], 'secret' => 'AdminPass123']));
        // mobile client without firm code: labour lands in its own firm with device binding
        $l = $this->labour($a);
        $m = $this->assertStatus(200, $this->api('POST', '/auth/login', ['phone' => $l['phone'], 'secret' => $l['pin'], 'client' => 'mobile', 'install_id' => $l['device']]));
        $this->assertSame('LABOUR', $m['user']['role']);
        $this->assertSame('firm-a', $m['user']['firm']['slug']);
    }

    public function testSamePhoneInTwoFirmsDifferentSecretsPicksTheRightFirm(): void
    {
        $a = $this->firm('firm-a'); $b = $this->firm('firm-b');
        $phone = self::phone();
        Setup::addUser($a['tid'], $phone, 'Manager A', 'MANAGER', ['sites.all'], null, 'SecretA12345', false);
        Setup::addUser($b['tid'], $phone, 'Admin B', 'ADMIN', [], null, 'SecretB12345', false);
        $this->assertSame('firm-a', $this->assertStatus(200, $this->login(['phone' => $phone, 'secret' => 'SecretA12345']))['user']['firm']['slug']);
        $db = $this->assertStatus(200, $this->login(['phone' => $phone, 'secret' => 'SecretB12345']));
        $this->assertSame('firm-b', $db['user']['firm']['slug']);
        $this->assertSame('ADMIN', $db['user']['role'], 'role comes from the matched account, never from the client');
        // naming the wrong firm never falls through to another firm
        $this->assertError('login_failed', $this->login(['firm' => 'firm-a', 'phone' => $phone, 'secret' => 'SecretB12345']));
    }

    public function testSamePhoneAndSecretInTwoFirmsAsksToChooseOnlyThoseFirms(): void
    {
        $a = $this->firm('firm-a'); $b = $this->firm('firm-b'); $c = $this->firm('firm-c');
        $phone = self::phone();
        Setup::addUser($a['tid'], $phone, 'X', 'MANAGER', [], null, 'SharedPass123', false);
        Setup::addUser($b['tid'], $phone, 'X', 'ADMIN', [], null, 'SharedPass123', false);
        Setup::addUser($c['tid'], $phone, 'X', 'MANAGER', [], null, 'OtherPass1234', false);
        $sessionsBefore = (int)$this->db()->val('SELECT COUNT(*) FROM sessions');
        $r = $this->login(['phone' => $phone, 'secret' => 'SharedPass123']);
        $this->assertSame(409, $r['status']);
        $this->assertError('choose_firm', $r);
        $slugs = array_column($r['body']['error']['firms'], 'slug'); sort($slugs);
        $this->assertSame(['firm-a', 'firm-b'], $slugs, 'only firms where this secret is valid are listed (firm-c is not revealed)');
        $this->assertSame($sessionsBefore, (int)$this->db()->val('SELECT COUNT(*) FROM sessions'), 'no session before the firm is chosen');
        $this->assertSame('firm-b', $this->assertStatus(200, $this->login(['firm' => 'firm-b', 'phone' => $phone, 'secret' => 'SharedPass123']))['user']['firm']['slug']);
        // a wrong secret never reveals that the phone is in several firms
        $this->assertError('login_failed', $this->login(['phone' => $phone, 'secret' => 'WrongPass9999']));
    }

    public function testNoEnumerationAndLockoutWithoutFirmCode(): void
    {
        $a = $this->firm('firm-a'); $b = $this->firm('firm-b');
        $phone = self::phone();
        Setup::addUser($a['tid'], $phone, 'X', 'MANAGER', [], null, 'RightPass123', false);
        Setup::addUser($b['tid'], $phone, 'X', 'MANAGER', [], null, 'OtherPass123', false);
        $unknown = $this->login(['phone' => self::phone(), 'secret' => 'RightPass123']);
        $wrong = $this->login(['phone' => $phone, 'secret' => 'WrongPass999']);
        $this->assertSame(401, $unknown['status']);
        $this->assertSame($unknown['body']['error'], $wrong['body']['error'], 'unknown phone and wrong secret look identical');
        $this->assertSame(2, (int)$this->db()->val('SELECT COUNT(*) FROM users WHERE phone = ? AND failed_logins = 1', [$phone]), 'a failure counts on every account of that phone');
        for ($i = 0; $i < 7; $i++) $this->login(['phone' => $phone, 'secret' => 'WrongPass999']);
        $locked = $this->login(['phone' => $phone, 'secret' => 'RightPass123']);
        $this->assertSame(423, $locked['status'], 'all accounts locked → even the right secret is refused');
        Clock::advance('+16 minutes');
        $this->assertSame('firm-a', $this->assertStatus(200, $this->login(['phone' => $phone, 'secret' => 'RightPass123']))['user']['firm']['slug']);
    }

    public function testInactiveAccountsAndSuspendedRulesUnchanged(): void
    {
        $a = $this->firm('firm-a');
        $l = $this->labour($a);
        $this->assertSame('LABOUR', $this->assertStatus(200, $this->login(['phone' => $l['phone'], 'secret' => $l['pin']]))['user']['role'], 'labour web login (own data only, see LabourWebTest)');
        $before = (int)$this->db()->val('SELECT COUNT(*) FROM sessions');
        $this->db()->exec("UPDATE tenants SET status = 'SUSPENDED' WHERE id = ?", [$a['tid']]);
        $this->assertError('firm_suspended', $this->login(['phone' => $a['admin']['phone'], 'secret' => 'AdminPass123']), 'suspended firm: correct secret but no session');
        $this->assertSame($before, (int)$this->db()->val('SELECT COUNT(*) FROM sessions'));
        $this->db()->exec("UPDATE tenants SET status = 'ACTIVE' WHERE id = ?", [$a['tid']]);
        $this->db()->exec("UPDATE users SET status = 'INACTIVE' WHERE phone = ?", [$a['admin']['phone']]);
        $this->assertError('login_failed', $this->login(['phone' => $a['admin']['phone'], 'secret' => 'AdminPass123']));
    }

    public function testPlatformOperatorLogoutRevokesToken(): void
    {
        $this->db()->insert('platform_admins', ['id' => \Lighthouse\Core\Util::uuid(), 'email' => 'ops@example.com', 'password_hash' => password_hash('OpsPass12345', PASSWORD_DEFAULT), 'status' => 'ACTIVE', 'created_at' => Clock::nowSql()]);
        $tok = $this->ok('POST', '/platform/login', ['email' => 'ops@example.com', 'password' => 'OpsPass12345'])['token'];
        $h = ['authorization' => 'Bearer ' . $tok];
        $list = $this->ok('GET', '/platform/tenants', [], null, $h);
        $this->assertTrue(isset($list['tenants']));
        $this->ok('POST', '/platform/logout', [], null, $h);
        $this->assertSame(401, $this->api('GET', '/platform/tenants', [], null, $h)['status']);
        $this->assertSame(401, $this->api('POST', '/platform/logout', [], null, [])['status']);
    }
}
