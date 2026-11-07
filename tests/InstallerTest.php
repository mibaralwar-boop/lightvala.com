<?php
declare(strict_types=1);

use Lighthouse\Core\{Clock, Config, Db, Protection};
use Lighthouse\Install\Installer;
use Lighthouse\Modules\Cron;

/** Web installer (token, protection gate, DB, lock) and the private-file protection check logic. */
final class InstallerTest extends TestCase
{
    public function setUp(): void
    {
        foreach (['config.php', 'installed.lock.php', 'setup_token.php'] as $f) @unlink(Installer::configDir() . "/$f");
    }

    private function cleanup(): void { $this->setUp(); }

    public function testSetupTokenFileAndRotation(): void
    {
        try {
            $this->assertTrue(Installer::ensureToken());
            $this->assertFalse(Installer::ensureToken(), 'not regenerated while valid');
            $this->assertSame('0600', substr(sprintf('%o', fileperms(Installer::tokenFile())), -4));
            $raw = (string)file_get_contents(Installer::tokenFile());
            preg_match('/SETUP TOKEN:\s+([A-Z0-9-]+)/', $raw, $m);
            $tok = $m[1];
            $this->assertTrue(str_starts_with($raw, '<?php'), 'token file is PHP: prints nothing if requested over HTTP');
            ob_start(); (static fn($f) => require $f)(Installer::tokenFile()); $printed = ob_get_clean();
            $this->assertSame('', $printed, 'executing the token file prints nothing');
            for ($i = 0; $i < 9; $i++) $this->assertFalse(Installer::verifyToken('WRONG-TOKEN-' . $i));
            $this->assertTrue(Installer::verifyToken(strtolower($tok)), 'case-insensitive, still valid after 9 failures');
            $this->assertFalse(Installer::verifyToken('WRONG'));
            $raw2 = (string)file_get_contents(Installer::tokenFile());
            $this->assertTrue(str_contains($raw2, 'SETUP TOKEN'), 'token comment kept after a failed attempt');
            Clock::advance('+49 hours');
        } finally { $this->cleanup(); }
    }

    public function testTokenRotatesAfterTenFailures(): void
    {
        try {
            Installer::ensureToken();
            preg_match('/SETUP TOKEN:\s+([A-Z0-9-]+)/', (string)file_get_contents(Installer::tokenFile()), $m);
            for ($i = 0; $i < 10; $i++) Installer::verifyToken('BAD' . $i);
            $this->assertFalse(Installer::verifyToken($m[1]), 'old token dead after 10 failures');
            preg_match('/SETUP TOKEN:\s+([A-Z0-9-]+)/', (string)file_get_contents(Installer::tokenFile()), $m2);
            $this->assertTrue($m2[1] !== $m[1], 'a new token was written');
        } finally { $this->cleanup(); }
    }

    public function testDatabaseStepRefusesForeignDbAndNeverEchoesPassword(): void
    {
        $admin = $GLOBALS['LH_TEST_ADMIN_PDO'];
        $name = 'lh_inst_' . bin2hex(random_bytes(4));
        $admin->exec(TestCase::$driver === 'mysql' ? "CREATE DATABASE $name" : "CREATE DATABASE $name");
        $cfg = $GLOBALS['LH_TEST_CONFIG'];
        $in = ['db_host' => $cfg['DB_HOST'], 'db_port' => $cfg['DB_PORT'], 'db_name' => $name, 'db_user' => $cfg['DB_USER'], 'db_pass' => $cfg['DB_PASS']];
        try {
            $r = Installer::saveDatabase($in, 'https://lightvala.com', TestCase::$driver);
            $this->assertSame('EMPTY', $r['state']);
            $this->assertStringNotContains($cfg['DB_PASS'], json_encode($r), 'password not echoed');
            $file = Config::configFile();
            $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
            ob_start(); $vals = (static fn($f) => require $f)($file); $printed = ob_get_clean();
            $this->assertSame('', $printed, 'config.php prints nothing when executed');
            $this->assertSame('production', $vals['APP_ENV']);
            $this->assertSame(64, strlen($vals['APP_KEY']));
            $key = $vals['APP_KEY'];
            // staging host → staging env, and APP_KEY is preserved on re-entry
            Installer::saveDatabase($in, 'https://staging.lightvala.com', TestCase::$driver);
            $vals2 = (static fn($f) => require $f)($file);
            $this->assertSame('staging', $vals2['APP_ENV']);
            $this->assertSame($key, $vals2['APP_KEY'], 'APP_KEY kept when DB details are re-entered');
            // foreign (non-empty, non-Lighthouse) database is refused
            $pdo = new PDO(TestCase::$driver === 'mysql' ? "mysql:host={$cfg['DB_HOST']};port={$cfg['DB_PORT']};dbname=$name" : "pgsql:host={$cfg['DB_HOST']};port={$cfg['DB_PORT']};dbname=$name", $cfg['DB_USER'], $cfg['DB_PASS']);
            $pdo->exec('CREATE TABLE wp_posts (id INT)');
            unset($pdo);
            $this->assertThrows(fn() => Installer::saveDatabase($in, 'https://lightvala.com', TestCase::$driver), 'not empty');
            $this->assertThrows(fn() => Installer::saveDatabase(['db_name' => "x'; DROP"] + $in, 'https://lightvala.com', TestCase::$driver), 'Invalid db_name');
        } finally {
            $this->cleanup();
            Db::setInstance(null);
            if (TestCase::$driver === 'pgsql') $admin->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '$name' AND pid <> pg_backend_pid()");
            $admin->exec("DROP DATABASE $name");
        }
    }

    public function testFirstAccountsLockPermanently(): void
    {
        try {
            Config::writePhp(Config::configFile(), $GLOBALS['LH_TEST_CONFIG']);
            $this->assertFalse(Installer::isLocked());
            $prot = ['overall' => 'PASS', 'method' => 'server', 'results' => []];
            $in = ['firm_slug' => 'lightvala', 'firm_name_hi' => 'लाइटहाउस', 'firm_name_en' => 'Lighthouse', 'admin_name' => 'Owner', 'admin_phone' => '9876501234',
                'admin_password' => 'OwnerPass123', 'admin_password2' => 'OwnerPass123', 'platform_email' => 'ops@example.com', 'platform_password' => 'PlatformPass99'];
            $this->assertThrows(fn() => Installer::createFirstAccounts(['platform_password' => 'OwnerPass123'] + $in, $prot), 'different passwords');
            $this->assertThrows(fn() => Installer::createFirstAccounts(['admin_password2' => 'x'] + $in, $prot), 'do not match');
            $r = Installer::createFirstAccounts($in, $prot);
            $this->assertTrue(Installer::isLocked());
            $this->assertFalse(is_file(Installer::tokenFile()), 'setup token deleted on completion');
            unlink(Installer::lockFile());
            $this->assertTrue(Installer::isLocked(), 'still locked via DB install_state row after deleting the lock file');
            $this->assertThrows(fn() => Installer::createFirstAccounts($in, $prot), 'locked');
            lh_test_config(); Db::setInstance(Db::fromConfig());
            $admin = $this->loginWeb('lightvala', '9876501234', 'OwnerPass123');
            $this->assertFalse($admin['user']['must_change_secret']);
            $this->assertTrue(Cron::protectionOk(), 'install recorded the PASS protection check');
        } finally { $this->cleanup(); }
    }

    public function testProtectionCheckFailsSafe(): void
    {
        $leak = function (string $url): array {
            $path = (string)parse_url($url, PHP_URL_PATH);
            $file = dirname(Config::appRoot()) . $path;
            return is_file($file) ? ['status' => 200, 'body' => (string)file_get_contents($file), 'error' => null] : ['status' => 404, 'body' => '', 'error' => null];
        };
        Protection::$fetcher = $leak; // host that ignores .htaccess
        $r = Protection::check('https://lightvala.com');
        $this->assertSame('FAIL', $r['overall']);
        $this->assertTrue(count(array_filter($r['results'], fn($x) => $x['state'] === 'EXPOSED')) >= 10);
        $this->assertSame([], glob(Config::appRoot() . '/*/_lh_probe_*') ?: [], 'sentinel files removed');
        Protection::$fetcher = fn() => ['status' => 403, 'body' => 'Forbidden', 'error' => null];
        $this->assertSame('PASS', Protection::check('https://lightvala.com')['overall']);
        Protection::$fetcher = fn() => ['status' => 404, 'body' => 'LHPROBE-', 'error' => null];
        $this->assertSame('PASS', Protection::check('https://lightvala.com')['overall'], 'token prefix alone is not a leak');
        Protection::$fetcher = fn() => ['status' => 302, 'body' => '', 'error' => null];
        $this->assertSame('FAIL', Protection::check('https://lightvala.com')['overall'], 'redirect is not proof of protection');
        Protection::$fetcher = fn() => ['status' => 0, 'body' => '', 'error' => 'timeout'];
        $this->assertSame('UNREACHABLE', Protection::check('https://lightvala.com')['overall']);
        // the hourly cron records FAIL → admins alerted, backups refused
        $this->installState(true);
        Protection::$fetcher = $leak;
        $f = $this->firm();
        Clock::advance('+1 minute');
        $res = Cron::protectionCheck();
        $this->assertSame('FAIL', $res['overall']);
        $this->assertFalse(Cron::protectionOk());
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'SECURITY_PROTECTION_FAILED'"));
        // Admin → Security check (route) records too; UNREACHABLE keeps the previous (FAIL) state
        Protection::$fetcher = fn() => ['status' => 0, 'body' => '', 'error' => 'timeout'];
        $this->ok('GET', '/admin/security-check', [], $f['admin']);
        $this->assertFalse(Cron::protectionOk(), 'inconclusive check does not clear a FAIL');
        Protection::$fetcher = fn() => ['status' => 403, 'body' => '', 'error' => null];
        Clock::advance('+1 minute');
        $this->ok('GET', '/admin/security-check', [], $f['admin']);
        $this->assertTrue(Cron::protectionOk());
    }

    public function testProtectionWithoutInstallStateIsFailSafe(): void
    {
        Protection::$fetcher = fn() => ['status' => 403, 'body' => '', 'error' => null];
        Cron::protectionCheck();
        $this->assertFalse(Cron::protectionOk(), 'no install_state row → never "ok" (backups refuse)');
    }
}
