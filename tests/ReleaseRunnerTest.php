<?php
declare(strict_types=1);

use Lighthouse\Core\{Backup, Config, Db, ReleaseRunner, SchemaState};
use Lighthouse\Modules\Cron;

/**
 * Automatic database upgrade for approved releases (ReleaseRunner): backup+verify first, per-migration log, lock,
 * destructive-SQL guard, protection gate, health checks, data preservation, failure stops safely, rerun, code guard,
 * Admin system panel, cron fallback. Probe migrations are written into the sandbox copy only and removed afterwards.
 */
final class ReleaseRunnerTest extends TestCase
{
    private array $probes = [];

    private function probe(string $version, string $sql): void
    {
        foreach (['sql', 'php'] as $ext) { $old = Config::appRoot() . "/migrations/$version.$ext"; if (is_file($old)) @unlink($old); }
        $f = Config::appRoot() . "/migrations/$version." . (str_starts_with($sql, '<?php') ? 'php' : 'sql');
        file_put_contents($f, $sql);
        $this->probes[$version] = $f;
    }
    private function cleanup(array $tables = []): void
    {
        foreach ($this->probes as $v => $f) { @unlink($f); Db::get()->exec('DELETE FROM schema_migrations WHERE version = ?', [$v]); }
        $this->probes = [];
        foreach ($tables as $t) { try { Db::get()->pdo->exec("DROP TABLE $t"); } catch (\Throwable) {} }
        @unlink(ReleaseRunner::markerFile());
        SchemaState::refresh(Db::get());
    }
    private function seedBusiness(): array
    {
        $f = $this->firm();
        $l = $this->labour($f);
        $this->worker($f);
        $this->ok('POST', '/finance/vendor-payment', ['party_id' => $this->party($f, 'VENDOR', 'Tent house'), 'amount_paise' => 25000, 'account' => 'CASH'], $f['admin'], ['Idempotency-Key' => 'exp-' . bin2hex(random_bytes(5))]);
        return [$f, $l];
    }
    private function preupgradeDirs(): array { return glob(Backup::root() . '/*preupgrade*', GLOB_ONLYDIR) ?: []; }

    public function testAppliesPendingWithVerifiedBackupLogsNotifiesAndRerunIsNoop(): void
    {
        [$f] = $this->seedBusiness();
        $this->installState(true);
        $this->probe('098_probe_ok', "-- @statement-separator ;\nCREATE TABLE IF NOT EXISTS probe_ok (id INT NOT NULL PRIMARY KEY, note VARCHAR(20) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n");
        try {
            $before = ReleaseRunner::counts(Db::get());
            $r = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('SUCCEEDED', $r['status'], (string)$r['error']);
            $this->assertSame(['098_probe_ok'], array_column($r['migrations'], 'version'));
            $this->assertTrue($r['backup']['verified']);
            $this->assertTrue(Backup::verify(Backup::root() . '/' . $r['backup']['name'])['ok'], 'backup independently re-verifiable');
            $this->assertTrue($r['health']['ok']);
            $this->assertSame($before, array_intersect_key(ReleaseRunner::counts(Db::get()), $before), 'no business row changed');
            $run = Db::get()->one('SELECT * FROM schema_release_runs WHERE id = ?', [$r['id']]);
            $this->assertSame('SUCCEEDED', $run['status']); $this->assertSame(1, (int)$run['backup_verified']);
            $this->assertSame('APPLIED', Db::get()->val("SELECT status FROM schema_migration_log WHERE run_id = ? AND version = '098_probe_ok'", [$r['id']]));
            $this->assertTrue(is_file(ReleaseRunner::logDir() . '/' . $r['log_file']), 'JSON run log kept');
            $this->assertSame(1, (int)Db::get()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'SYSTEM_UPGRADE_OK' AND user_id = ?", [$f['admin']['user_id']]));
            $n = count($this->preupgradeDirs());
            $again = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('NOOP', $again['status'], 'rerun is safe and does nothing');
            $this->assertSame($n, count($this->preupgradeDirs()), 'no backup when nothing to apply');
            $this->assertTrue($again['health']['ok']);
        } finally { $this->cleanup(['probe_ok']); }
    }

    public function testFailingMigrationStopsKeepsDataLogsAndCanBeFixedAndRerun(): void
    {
        [$f] = $this->seedBusiness();
        $this->installState(true);
        $users = (int)$this->db()->val('SELECT COUNT(*) FROM users');
        $this->probe('097_probe_bad', "-- @statement-separator ;\nCREATE TABLE IF NOT EXISTS probe_part (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\nALTER TABLE probe_missing_table ADD COLUMN x INT NULL;\n");
        $this->probe('098_probe_after', "-- @statement-separator ;\nCREATE TABLE IF NOT EXISTS probe_after (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n");
        file_put_contents(ReleaseRunner::markerFile(), json_encode(['version' => 'v-test-bad', 'commit' => 'abc']));
        try {
            $r = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('FAILED', $r['status']);
            $this->assertTrue(str_contains((string)$r['error'], '097_probe_bad'), (string)$r['error']);
            $this->assertTrue($r['backup']['verified'], 'backup existed before the failure');
            $applied = array_column($this->db()->all('SELECT version FROM schema_migrations'), 'version');
            $this->assertFalse(in_array('097_probe_bad', $applied, true), 'failed migration not recorded as applied');
            $this->assertFalse(in_array('098_probe_after', $applied, true), 'later migrations never run after a failure');
            $this->assertSame($users, (int)$this->db()->val('SELECT COUNT(*) FROM users'), 'data intact');
            $this->assertSame('FAILED', $this->db()->val("SELECT status FROM schema_migration_log WHERE run_id = ? AND version = '097_probe_bad'", [$r['id']]));
            $this->assertSame('[]', $this->db()->val('SELECT applied_json FROM schema_release_runs WHERE id = ?', [$r['id']]), 'a failed migration is never listed as applied');
            $this->assertSame(1, (int)$this->db()->val("SELECT COUNT(*) FROM notifications WHERE kind = 'SYSTEM_UPGRADE_FAILED'"));
            $this->assertFalse(is_file(ReleaseRunner::markerFile()), 'marker closed');
            $last = json_decode((string)file_get_contents(dirname(ReleaseRunner::markerFile()) . '/last_result.json'), true);
            $this->assertSame('FAILED', $last['status']); $this->assertSame('v-test-bad', $last['release']);
            // the release pipeline sees FAILED and does not activate new code; the API on the old code keeps working
            $this->ok('GET', '/me', [], $f['admin']);
            // the cron fallback does NOT retry the same failed migrations every 5 minutes (no backup/notification spam)
            $backups = count($this->preupgradeDirs());
            $this->assertFalse(ReleaseRunner::due(), 'same failed set → not due');
            $this->assertFalse(isset(Cron::runAll()['release']));
            $this->assertSame($backups, count($this->preupgradeDirs()));
            file_put_contents(ReleaseRunner::markerFile(), json_encode(['version' => 'v-test-retry']));
            $this->assertTrue(ReleaseRunner::due(), 'a newly approved release (marker) always gets a run');
            @unlink(ReleaseRunner::markerFile());
            // fix the migration (re-runnable thanks to IF NOT EXISTS) and run again
            $this->probe('097_probe_bad', "-- @statement-separator ;\nCREATE TABLE IF NOT EXISTS probe_part (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n");
            $r2 = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('SUCCEEDED', $r2['status'], (string)$r2['error']);
            $this->assertSame(['097_probe_bad', '098_probe_after'], array_column($r2['migrations'], 'version'));
        } finally { $this->cleanup(['probe_part', 'probe_after']); @unlink(dirname(ReleaseRunner::markerFile()) . '/last_result.json'); }
    }

    public function testLockPreventsConcurrentUpgrades(): void
    {
        $this->firm();
        $this->installState(true);
        // database lock held by another process/connection
        $other = Db::fromConfig();
        $held = $other->driver === 'mysql' ? (int)$other->val('SELECT GET_LOCK(?, 0)', [ReleaseRunner::lockName()]) === 1 : (bool)$other->val('SELECT pg_try_advisory_lock(?)', [ReleaseRunner::lockKey()]);
        $this->assertTrue($held);
        $r = ReleaseRunner::run(['trigger' => 'test']);
        $this->assertSame('LOCKED', $r['status']);
        $other->driver === 'mysql' ? $other->val('SELECT RELEASE_LOCK(?)', [ReleaseRunner::lockName()]) : $other->val('SELECT pg_advisory_unlock(?)', [ReleaseRunner::lockKey()]);
        // file lock held by another process
        $fh = fopen(Config::appRoot() . '/storage/upgrade.lock', 'c'); flock($fh, LOCK_EX);
        $this->assertSame('LOCKED', ReleaseRunner::run(['trigger' => 'test'])['status']);
        flock($fh, LOCK_UN); fclose($fh);
        $this->assertSame('NOOP', ReleaseRunner::run(['trigger' => 'test'])['status'], 'free again after release');
    }

    public function testDestructiveSqlAndMissingProtectionAreRefusedBeforeAnyBackupOrChange(): void
    {
        [$f] = $this->seedBusiness();
        $users = (int)$this->db()->val('SELECT COUNT(*) FROM users');
        $n = count($this->preupgradeDirs());
        $this->installState(true);
        $this->probe('098_probe_destroy', "DELETE FROM users WHERE role = 'LABOUR';\n");
        try {
            $r = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('FAILED', $r['status']);
            $this->assertTrue(str_contains((string)$r['error'], 'destructive'), (string)$r['error']);
            $this->assertSame($users, (int)$this->db()->val('SELECT COUNT(*) FROM users'));
            $this->assertSame($n, count($this->preupgradeDirs()), 'refused before backup/migration');
        } finally { $this->cleanup(); }
        $this->db()->exec('UPDATE install_state SET last_protection_ok_at = NULL, last_protection_fail_at = ?', [\Lighthouse\Core\Clock::nowSql()]);
        $this->probe('098_probe_ok2', "CREATE TABLE IF NOT EXISTS probe_ok2 (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n");
        try {
            $r = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('FAILED', $r['status']);
            $this->assertTrue(str_contains((string)$r['error'], 'protection'), (string)$r['error']);
            $this->assertSame($n, count($this->preupgradeDirs()), 'no backup written while files could be exposed');
        } finally { $this->cleanup(['probe_ok2']); }
    }

    public function testHealthChecksDetectLostRowsAndCrossFirmLinks(): void
    {
        [$a, $l] = $this->seedBusiness();
        $b = $this->firm('firm-b');
        $db = Db::get();
        $this->assertTrue(ReleaseRunner::health($db)['ok']);
        $before = ReleaseRunner::counts($db);
        $before['workers']++; // pretend one more worker existed before the upgrade
        $h = ReleaseRunner::health($db, $before);
        $this->assertFalse($h['ok']);
        $this->assertTrue((bool)array_filter($h['failures'], fn($x) => str_contains($x, 'no business rows lost')));
        $db->exec('UPDATE users SET tenant_id = ? WHERE id = ?', [$b['tid'], $l['user_id']]); // corrupt: firm-B login linked to firm-A worker
        $h2 = ReleaseRunner::health($db);
        $this->assertTrue((bool)array_filter($h2['failures'], fn($x) => str_contains($x, 'cross-firm')));
        $db->exec('UPDATE users SET tenant_id = ? WHERE id = ?', [$a['tid'], $l['user_id']]);
    }

    public function testNewCodeIsNotActiveOnAnOlderSchemaAndHealthReportsIt(): void
    {
        $f = $this->firm();
        $db = Db::get();
        $req = \Lighthouse\App::SCHEMA_REQUIRED;
        $row = $db->one('SELECT * FROM schema_migrations WHERE version = ?', [$req]);
        $db->exec('DELETE FROM schema_migrations WHERE version = ?', [$req]);
        SchemaState::refresh($db);
        try {
            $r = $this->api('GET', '/admin/overview', [], $f['admin']);
            $this->assertSame(503, $r['status']); $this->assertError('upgrade_pending', $r);
            $this->ok('GET', '/me', [], $f['admin']); // v0.7.5 OPS-001: Admin may still sign in and see the pending upgrade
            $h = $this->ok('GET', '/health');
            $this->assertTrue($h['upgrade_pending']);
        } finally {
            $db->insert('schema_migrations', $row);
            SchemaState::refresh($db);
        }
        $this->ok('GET', '/me', [], $f['admin']);
        $this->assertFalse($this->ok('GET', '/health')['upgrade_pending']);
        $versions = array_column((new \Lighthouse\Core\Migrator($db))->available(), 'version');
        $this->assertContains(\Lighthouse\App::SCHEMA_REQUIRED, $versions, 'SCHEMA_REQUIRED names a shipped migration');
    }

    public function testAdminSystemPanelAndCronFallback(): void
    {
        $f = $this->firm();
        $this->installState(true);
        file_put_contents(ReleaseRunner::markerFile(), json_encode(['version' => 'v9.9.9-test', 'commit' => 'deadbeef']));
        $out = Cron::runAll();
        $this->assertSame('NOOP', $out['release']['status'], 'cron picks up an approved release marker');
        $this->assertFalse(is_file(ReleaseRunner::markerFile()));
        $s = $this->ok('GET', '/admin/system', [], $f['admin']);
        $this->assertSame(\Lighthouse\App::SCHEMA_REQUIRED <= $s['db_version'], true);
        $this->assertSame([], $s['pending']);
        $this->assertSame('v9.9.9-test', $s['last_upgrade']['release']);
        $this->assertSame('NOOP', $s['last_upgrade']['status']);
        $this->assertTrue(count($s['migrations']) >= 4);
        $this->assertDenied($this->api('GET', '/admin/system', [], $this->manager($f)));
        $this->assertSame(null, $out['release']['error']);
        @unlink(dirname(ReleaseRunner::markerFile()) . '/last_result.json');
    }

    public function testPhpDataMigrationsNeedReviewHeaderRunInOneTransactionAndRollBackOnError(): void
    {
        $f = $this->firm();
        $w = $this->worker($f);
        $this->installState(true);
        $this->db()->exec("UPDATE workers SET notes = NULL WHERE id = ?", [$w]);
        $this->probe('098_probe_data', "<?php\nreturn static function (\\Lighthouse\\Core\\Db \$db): void { \$db->exec(\"UPDATE workers SET notes = 'migrated'\"); };\n");
        try {
            $r = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('FAILED', $r['status']);
            $this->assertTrue(str_contains((string)$r['error'], 'data-migration-reviewed'), (string)$r['error']);
            $this->assertSame(null, $this->db()->val('SELECT notes FROM workers WHERE id = ?', [$w]), 'unreviewed data migration never runs');
            // reviewed, but fails half-way: the whole data change rolls back (single transaction) and is not recorded
            $this->probe('098_probe_data', "<?php\n// @data-migration-reviewed: test plan T-1 (rollback on error)\nreturn static function (\\Lighthouse\\Core\\Db \$db): void { \$db->exec(\"UPDATE workers SET notes = 'half'\"); throw new \\RuntimeException('boom'); };\n");
            $r = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('FAILED', $r['status']);
            $this->assertSame(null, $this->db()->val('SELECT notes FROM workers WHERE id = ?', [$w]), 'all-or-nothing');
            $this->assertSame(0, (int)$this->db()->val("SELECT COUNT(*) FROM schema_migrations WHERE version = '098_probe_data'"));
            // reviewed and correct
            $this->probe('098_probe_data', "<?php\n// @data-migration-reviewed: test plan T-2\nreturn static function (\\Lighthouse\\Core\\Db \$db): void { \$db->exec(\"UPDATE workers SET notes = 'migrated' WHERE notes IS NULL\"); };\n");
            $r = ReleaseRunner::run(['trigger' => 'test']);
            $this->assertSame('SUCCEEDED', $r['status'], (string)$r['error']);
            $this->assertSame('migrated', $this->db()->val('SELECT notes FROM workers WHERE id = ?', [$w]));
            $this->assertTrue($r['health']['ok']);
        } finally { $this->cleanup(); }
    }
}
