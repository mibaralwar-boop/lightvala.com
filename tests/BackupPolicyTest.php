<?php
declare(strict_types=1);

use Lighthouse\Core\{Backup, BackupService, Config, Db, Offsite, RestoreTest};
use Lighthouse\Modules\Cron;

/**
 * v0.6 backups: separate categories with independent retention (manual never pushes scheduled out), legacy backups never
 * auto-deleted, automatic restore test in an ISOLATED database (guards, wipe, record), alerts on failure, missed-backup
 * watch, optional encrypted offsite copy (SigV4 against a signature-checking mock), Admin status.
 */
final class BackupPolicyTest extends TestCase
{
    private ?string $testDb = null;

    private function clearBackups(): void
    {
        foreach (glob(Backup::root() . '/2*', GLOB_ONLYDIR) ?: [] as $d) { foreach (glob("$d/{,.}*", GLOB_BRACE) ?: [] as $f) if (is_file($f)) unlink($f); @rmdir($d); }
    }
    private function makeTestDb(): string
    {
        $name = 'lh_rtest_' . bin2hex(random_bytes(3));
        $GLOBALS['LH_TEST_ADMIN_PDO']->exec(TestCase::$driver === 'mysql' ? "CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" : "CREATE DATABASE $name");
        Config::set('RESTORE_TEST_DB_NAME', $name);
        Config::set('RESTORE_TEST_DB_USER', $GLOBALS['LH_TEST_CONFIG']['DB_USER']);
        Config::set('RESTORE_TEST_DB_PASS', $GLOBALS['LH_TEST_CONFIG']['DB_PASS']);
        return $this->testDb = $name;
    }
    private function dropTestDb(): void
    {
        foreach (['RESTORE_TEST_DB_NAME', 'RESTORE_TEST_DB_USER', 'RESTORE_TEST_DB_PASS'] as $k) Config::set($k, '');
        if ($this->testDb) { if (TestCase::$driver === 'pgsql') $GLOBALS['LH_TEST_ADMIN_PDO']->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$this->testDb}'"); $GLOBALS['LH_TEST_ADMIN_PDO']->exec("DROP DATABASE IF EXISTS {$this->testDb}"); }
        $this->testDb = null;
    }
    private function seed(): array
    {
        $f = $this->firm();
        $this->labour($f);
        $this->ok('POST', '/finance/vendor-payment', ['party_id' => $this->party($f, 'VENDOR', 'Tent'), 'amount_paise' => 5000, 'account' => 'CASH'], $f['admin']);
        return $f;
    }

    public function testCategoriesAndIndependentRetentionManualNeverPushesScheduledOut(): void
    {
        $this->clearBackups();
        $this->seed();
        Config::set('BACKUP_KEEP_SCHEDULED', '3'); Config::set('BACKUP_KEEP_MANUAL', '2'); Config::set('BACKUP_KEEP_PREUPGRADE', '1');
        try {
            for ($i = 0; $i < 3; $i++) { $this->assertSame('OK', BackupService::run('scheduled')['status']); sleep(1); }
            for ($i = 0; $i < 6; $i++) { $r = BackupService::run('manual'); $this->assertSame('OK', $r['status']); $this->assertTrue(str_contains($r['name'], '_manual_')); sleep(1); }
            $inv = Backup::inventory();
            $cnt = fn($c) => count(array_filter($inv, fn($b) => $b['category'] === $c));
            $this->assertSame(3, $cnt('scheduled'), 'six manual backups did not remove any scheduled backup');
            $this->assertSame(2, $cnt('manual'), 'manual keeps its own limit');
            $r = BackupService::run('scheduled');
            $this->assertSame(3, count(array_filter(Backup::inventory(), fn($b) => $b['category'] === 'scheduled')), 'scheduled limit applies only to scheduled');
            $this->assertSame(1, count(array_filter($r['pruned'], fn($n) => str_contains($n, '_scheduled_'))));
            $runs = $this->db()->all('SELECT category, status FROM backup_runs');
            $this->assertSame(10, count($runs)); $this->assertSame(['OK'], array_values(array_unique(array_column($runs, 'status'))));
            $this->assertSame(['scheduled' => 14, 'manual' => 5, 'preupgrade' => 5], (function () { foreach (['BACKUP_KEEP_SCHEDULED', 'BACKUP_KEEP_MANUAL', 'BACKUP_KEEP_PREUPGRADE'] as $k) Config::set($k, ''); return Backup::retention(); })(), 'defaults');
        } finally { foreach (['BACKUP_KEEP_SCHEDULED', 'BACKUP_KEEP_MANUAL', 'BACKUP_KEEP_PREUPGRADE'] as $k) Config::set($k, ''); $this->clearBackups(); }
    }

    public function testLegacyBackupsAndTheNewestRestoreTestedBackupAreNeverPruned(): void
    {
        $this->clearBackups();
        $root = Backup::root(); @mkdir($root, 0700, true);
        // pre-v0.6 backups: kind "scheduled" but no category (incl. manual ones that were mislabelled) + one legacy pre-upgrade
        for ($i = 1; $i <= 9; $i++) { $d = sprintf('%s/202611%02d_000000_%s', $root, $i, bin2hex(random_bytes(4))); mkdir($d); file_put_contents("$d/backup.json", json_encode(['kind' => 'scheduled', 'created_at' => "2026-11-0{$i}T00:00:00+00:00"])); file_put_contents("$d/manifest.enc", 'x'); }
        mkdir("$root/20261101_000001_preupgrade_aaaa");
        Config::set('BACKUP_KEEP_SCHEDULED', '1');
        try {
            $this->seed();
            BackupService::run('scheduled'); sleep(1);
            $newest = BackupService::run('scheduled')['name'];
            $legacy = array_filter(Backup::inventory(), fn($b) => $b['legacy']);
            $this->assertSame(10, count($legacy), 'all 10 legacy backups preserved');
            $this->assertSame([$newest], array_column(array_filter(Backup::inventory(), fn($b) => !$b['legacy']), 'name'));
            // protect: a restore-tested backup survives even past its category limit
            $this->db()->insert('backup_restore_tests', ['id' => \Lighthouse\Core\Util::uuid(), 'backup_name' => $newest, 'status' => 'PASSED', 'tables_count' => 1, 'rows_count' => 1, 'checks_json' => '[]', 'duration_ms' => 1, 'error_text' => null, 'tested_at' => \Lighthouse\Core\Clock::nowSql()]);
            sleep(1);
            $n3 = BackupService::run('scheduled')['name'];
            $names = array_column(array_filter(Backup::inventory(), fn($b) => !$b['legacy']), 'name');
            $this->assertContains($newest, $names, 'restore-tested backup kept');
            $this->assertContains($n3, $names);
        } finally { Config::set('BACKUP_KEEP_SCHEDULED', ''); $this->clearBackups(); }
    }

    public function testRestoreTestPassesInIsolatedDatabaseAndWipesIt(): void
    {
        $this->clearBackups();
        $f = $this->seed();
        $this->makeTestDb();
        try {
            $this->assertSame('OK', BackupService::run('scheduled')['status']);
            $before = (int)$this->db()->val('SELECT COUNT(*) FROM users');
            $r = RestoreTest::run();
            $this->assertSame('PASSED', $r['status'], (string)$r['error']);
            $this->assertTrue($r['rows'] > 10);
            $this->assertSame(5, count(array_filter($r['checks'], fn($c) => $c['ok'])));
            $t = RestoreTest::connect();
            $left = TestCase::$driver === 'mysql' ? array_column($t->all('SELECT table_name AS n FROM information_schema.tables WHERE table_schema = DATABASE()'), 'n') : array_column($t->all("SELECT tablename AS n FROM pg_tables WHERE schemaname = 'public'"), 'n');
            $this->assertSame(['lh_restore_test_marker'], $left, 'test DB wiped after the test (no second copy of personal data), marker kept');
            unset($t);
            $this->assertSame($before, (int)$this->db()->val('SELECT COUNT(*) FROM users'), 'production DB untouched');
            $this->assertSame('PASSED', $this->db()->val('SELECT status FROM backup_restore_tests ORDER BY tested_at DESC LIMIT 1'));
            $this->assertSame('PASSED', RestoreTest::run()['status'], 'runs again (marker recognised)');
            $sys = $this->ok('GET', '/admin/system', [], $f['admin'])['backup'];
            $this->assertSame('PASSED', $sys['last_restore_test']['status']);
            $this->assertTrue($sys['restore_test_configured']);
            $this->assertSame(14, $sys['categories']['scheduled']['keep']);
            $out = Cron::runAll();
            $this->assertSame('PASSED', $out['restoreTest']['status'], 'daily cron job');
            $this->assertTrue($out['backupWatch']['ok']);
        } finally { $this->dropTestDb(); $this->clearBackups(); }
    }

    public function testRestoreTestGuardsAndFailureAlerts(): void
    {
        $this->clearBackups();
        $f = $this->seed();
        // 1) same database as production → refused
        Config::set('RESTORE_TEST_DB_NAME', Config::get('DB_NAME')); Config::set('RESTORE_TEST_DB_USER', 'x');
        BackupService::run('scheduled');
        $r = RestoreTest::run();
        $this->assertSame('FAILED', $r['status']); $this->assertTrue(str_contains((string)$r['error'], 'separate database'));
        $this->makeTestDb();
        try {
            // 2) a foreign, non-empty database is never wiped
            $t = RestoreTest::connect(); $t->pdo->exec('CREATE TABLE someone_elses_data (id INT PRIMARY KEY)'); $t->pdo->exec('INSERT INTO someone_elses_data VALUES (7)');
            $r = RestoreTest::run();
            $this->assertSame('FAILED', $r['status']); $this->assertTrue(str_contains((string)$r['error'], 'refusing to wipe'));
            $this->assertSame(1, (int)$t->val('SELECT COUNT(*) FROM someone_elses_data'), 'foreign data untouched');
            $t->pdo->exec('DROP TABLE someone_elses_data'); unset($t);
            // 3) a corrupted backup fails the restore test and alerts every Admin
            $name = RestoreTest::pick();
            $enc = glob(Backup::root() . "/$name/users.ndjson.gz.enc")[0];
            $raw = file_get_contents($enc); $raw[40] = chr(ord($raw[40]) ^ 1); file_put_contents($enc, $raw);
            $r = RestoreTest::run();
            $this->assertSame('FAILED', $r['status']);
            $this->assertTrue((int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'RESTORE_TEST_FAILED' AND user_id = ?", [$f['admin']['user_id']]) >= 1);
            $this->assertSame('FAILED', $this->ok('GET', '/admin/system', [], $f['admin'])['backup']['last_restore_test']['status']);
        } finally { $this->dropTestDb(); $this->clearBackups(); }
    }

    public function testBackupFailureAndMissedBackupAlertAdmins(): void
    {
        $this->clearBackups();
        $f = $this->seed();
        $w = BackupService::watch();
        $this->assertFalse($w['ok'], 'no scheduled backup → missing');
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'BACKUP_MISSING'"));
        $root = Config::get('BACKUP_ROOT');
        $blocker = sys_get_temp_dir() . '/lh_not_a_dir_' . bin2hex(random_bytes(3)); file_put_contents($blocker, 'x');
        Config::set('BACKUP_ROOT', $blocker . '/sub'); // cannot be created → backup fails
        try {
            $r = BackupService::run('scheduled');
            $this->assertSame('FAILED', $r['status']);
        } finally { Config::set('BACKUP_ROOT', (string)$root); @unlink($blocker); }
        $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'BACKUP_FAILED' AND user_id = ?", [$f['admin']['user_id']]));
        $this->assertSame('FAILED', $this->db()->val("SELECT status FROM backup_runs ORDER BY started_at DESC LIMIT 1"));
        $this->assertSame('OK', BackupService::run('scheduled')['status']);
        $this->assertTrue(BackupService::watch()['ok']);
        $this->clearBackups();
    }

    public function testOffsiteCopyIsEncryptedSignedAndVerified(): void
    {
        // signer = AWS documentation example (S3 SigV4, GET /test.txt) — must reproduce the published signature
        $h = Offsite::sign('GET', 'examplebucket.s3.amazonaws.com', '/test.txt', '', ['range' => 'bytes=0-9', 'x-amz-content-sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 'x-amz-date' => '20130524T000000Z'],
            'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 'us-east-1', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', '20130524T000000Z');
        $this->assertTrue(str_ends_with($h['authorization'], 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41'), 'AWS published example');
        $this->assertFalse(Offsite::configured(), 'off by default');
        $this->clearBackups();
        $this->seed();
        $store = sys_get_temp_dir() . '/lh_s3_' . bin2hex(random_bytes(3)); mkdir($store);
        $port = random_int(20000, 40000);
        $env = ['MOCK_S3_DIR' => $store, 'MOCK_S3_KEY' => 'TESTKEY', 'MOCK_S3_SECRET' => 'test/secret+KEY', 'PATH' => getenv('PATH')];
        $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", dirname(__DIR__) . '/tests/http/mock_s3.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, $env);
        usleep(400000);
        foreach (['OFFSITE_S3_ENDPOINT' => "http://127.0.0.1:$port", 'OFFSITE_S3_BUCKET' => 'lv-backups', 'OFFSITE_S3_REGION' => 'ap-south-1', 'OFFSITE_S3_KEY' => 'TESTKEY', 'OFFSITE_S3_SECRET' => 'test/secret+KEY', 'OFFSITE_S3_PREFIX' => 'prod'] as $k => $v) Config::set($k, $v);
        try {
            $r = BackupService::run('scheduled');
            $this->assertSame('OK', $r['offsite']['status'] ?? null, json_encode($r['offsite']));
            $objs = glob("$store/*");
            $this->assertTrue(count($objs) >= 10);
            foreach ($objs as $o) if (!str_ends_with($o, 'backup.json')) $this->assertFalse(str_contains((string)file_get_contents($o), 'AdminPass') || str_contains((string)file_get_contents($o), 'firm-a'), 'only ciphertext leaves the server');
            Config::set('OFFSITE_S3_SECRET', 'wrong');
            $bad = BackupService::run('scheduled');
            $this->assertSame('OK', $bad['status'], 'the local backup still succeeds');
            $this->assertSame('FAILED', $bad['offsite']['status']);
            $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'OFFSITE_FAILED'"));
        } finally {
            foreach (['OFFSITE_S3_ENDPOINT', 'OFFSITE_S3_BUCKET', 'OFFSITE_S3_REGION', 'OFFSITE_S3_KEY', 'OFFSITE_S3_SECRET', 'OFFSITE_S3_PREFIX'] as $k) Config::set($k, '');
            proc_terminate($proc); proc_close($proc);
            array_map('unlink', glob("$store/*") ?: []); @rmdir($store);
            $this->clearBackups();
        }
    }

    public function testConfigExtraAcceptsOnlyBackupSettings(): void
    {
        $dir = sys_get_temp_dir() . '/lh_cfg_' . bin2hex(random_bytes(3)); mkdir($dir);
        file_put_contents("$dir/config.php", "<?php return ['DB_NAME' => 'real_db', 'APP_KEY' => 'k1'];");
        file_put_contents("$dir/config.extra.php", "<?php return ['RESTORE_TEST_DB_NAME' => 'rt_db', 'BACKUP_KEEP_MANUAL' => '9', 'OFFSITE_S3_BUCKET' => 'b', 'DB_NAME' => 'hijack', 'APP_KEY' => 'k2'];");
        try {
            Config::load("$dir/config.php");
            $this->assertSame('real_db', Config::get('DB_NAME'), 'extra file cannot change DB access');
            $this->assertSame('k1', Config::get('APP_KEY'), 'extra file cannot change APP_KEY');
            $this->assertSame('rt_db', Config::get('RESTORE_TEST_DB_NAME'));
            $this->assertSame(9, Backup::retention()['manual']);
            $this->assertSame('b', Config::get('OFFSITE_S3_BUCKET'));
        } finally { lh_test_config(); @unlink("$dir/config.php"); @unlink("$dir/config.extra.php"); @rmdir($dir); }
    }
}
