<?php
declare(strict_types=1);

use Lighthouse\Core\{Backup, Clock, Config, Crypto, Db, Migrator, Upgrade};

/** Encrypted backups, verification, restore, safe upgrade and rollback — on the real database driver under test. */
final class OpsTest extends TestCase
{
    private function seed(): array
    {
        $f = $this->firm();
        $s = $this->site($f);
        $l = $this->labour($f);
        $this->assign($f, $l['worker_id'], $s['site_id']);
        $a = $this->ok('POST', '/attendance/assisted', ['worker_id' => $l['worker_id'], 'event_site_id' => $s['site_id'], 'verified_by' => 'KNOWN_PERSONALLY'], $f['admin'])['attendance'];
        $this->ok('POST', "/attendance/{$a['id']}/decide", ['decision' => 'approve', 'version' => 1, 'payable_fraction' => 1.0], $f['admin']);
        $this->ok('POST', '/advances/pay', ['worker_id' => $l['worker_id'], 'amount_paise' => 30000, 'pay_account' => 'CASH'], $f['admin']);
        return $f + ['labour' => $l];
    }

    /** New empty database on the same server, with its own Db handle. Caller must drop it. */
    private function newDb(): array
    {
        $name = 'lh_rt_' . bin2hex(random_bytes(4));
        $GLOBALS['LH_TEST_ADMIN_PDO']->exec(TestCase::$driver === 'mysql' ? "CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" : "CREATE DATABASE $name");
        $cur = Config::get('DB_NAME');
        Config::set('DB_NAME', $name); $db = Db::fromConfig(); Config::set('DB_NAME', $cur);
        return [$name, $db];
    }
    private function dropDb(string $name, ?Db $db): void
    {
        unset($db);
        if (TestCase::$driver === 'pgsql') $GLOBALS['LH_TEST_ADMIN_PDO']->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '$name' AND pid <> pg_backend_pid()");
        $GLOBALS['LH_TEST_ADMIN_PDO']->exec("DROP DATABASE $name");
    }

    private function cli(string $script, array $args, array $configOver = []): array
    {
        $cfg = tempnam(sys_get_temp_dir(), 'lhcfg') . '.env';
        $lines = [];
        foreach ($configOver + $GLOBALS['LH_TEST_CONFIG'] as $k => $v) $lines[] = "$k=$v";
        file_put_contents($cfg, implode("\n", $lines) . "\n");
        $cmd = 'LIGHTHOUSE_CONFIG=' . escapeshellarg($cfg) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($GLOBALS['LH_TEST_SANDBOX'] . "/public_html/app/bin/$script") . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec($cmd, $out, $code);
        unlink($cfg);
        return ['code' => $code, 'out' => implode("\n", $out)];
    }

    public function testBackupIsEncryptedAndVerifiable(): void
    {
        $f = $this->seed();
        $dir = $this->tmpDir('bk');
        rmdir($dir);
        $m = Backup::dump(Db::get(), $dir);
        $files = array_map('basename', glob("$dir/*"));
        $this->assertContains('manifest.enc', $files);
        $this->assertFalse(in_array('manifest.json', $files, true), 'no plain manifest');
        foreach (glob("$dir/*.enc") as $file) {
            $raw = (string)file_get_contents($file);
            $this->assertTrue(str_starts_with($raw, 'LHENC1'), basename($file));
            foreach (['$2y$', $f['labour']['phone'], 'Admin firm-a', 'राम', 'firm-a'] as $secret) $this->assertStringNotContains($secret, $raw, basename($file) . " leaks $secret");
            $this->assertFalse(@gzdecode($raw) !== false, 'not plain gzip');
        }
        $this->assertSame([], glob("$dir/*.gz") ?: [], 'no plaintext temp files left behind');
        $info = json_decode((string)file_get_contents("$dir/backup.json"), true);
        $this->assertSame(Crypto::fingerprint(Crypto::backupKey()), $info['key_id']);
        $this->assertStringNotContains(Config::get('APP_KEY'), (string)file_get_contents("$dir/backup.json"), 'key never in a backup');
        $v = Backup::verify($dir);
        $this->assertTrue($v['ok']); $this->assertTrue($v['encrypted']);
        $this->assertSame(array_sum(array_column($m['tables'], 'rows')), $v['rows']);
        $this->assertTrue($v['rows'] > 20);
        $this->assertSame(['001_core_schema', '002_password_auth', '003_staff_profiles', '004_release_runs', '005_backup_tracking', '006_labour_360'], $v['schema_versions']);
    }

    public function testWrongKeyTamperAndTruncationDetected(): void
    {
        $this->seed();
        $dir = $this->tmpDir('bk'); rmdir($dir);
        Backup::dump(Db::get(), $dir);
        $other = random_bytes(32);
        $this->assertThrows(fn() => Backup::verify($dir, $other), 'wrong backup key');
        // tamper with one byte of a table file
        $t = "$dir/users.ndjson.gz.enc";
        $raw = file_get_contents($t); $raw[60] = chr(ord($raw[60]) ^ 1); file_put_contents($t, $raw);
        $this->assertThrows(fn() => Backup::verify($dir), 'users');
        // truncation (drop the final chunk) — recompute the outer checksum so only the crypto check can catch it
        $dir2 = $this->tmpDir('bk'); rmdir($dir2);
        Backup::dump(Db::get(), $dir2);
        $plain = tempnam(sys_get_temp_dir(), 'x');
        Crypto::decryptFile("$dir2/workers.ndjson.gz.enc", $plain, Crypto::backupKey());
        $this->assertTrue(filesize($plain) > 0);
        $enc = file_get_contents("$dir2/workers.ndjson.gz.enc");
        file_put_contents("$dir2/workers.ndjson.gz.enc", substr($enc, 0, strlen($enc) - 5));
        $this->assertThrows(fn() => Crypto::decryptFile("$dir2/workers.ndjson.gz.enc", $plain, Crypto::backupKey()), 'truncated');
        @unlink($plain);
    }

    public function testRestoreRoundTripIntoNewDatabase(): void
    {
        $f = $this->seed();
        $dir = $this->tmpDir('bk'); rmdir($dir);
        $m = Backup::dump(Db::get(), $dir);
        [$name, $db2] = $this->newDb();
        try {
            (new Migrator($db2))->applyPending();
            $counts = Backup::restore($db2, $dir);
            foreach ($m['tables'] as $t => $meta) {
                if ($t === 'schema_migrations') continue;
                $this->assertSame((int)$meta['rows'], (int)$db2->val("SELECT COUNT(*) FROM $t"), "rows in $t");
            }
            // restored data is usable: same balances, same password hash
            $this->assertSame(Db::get()->val('SELECT secret_hash FROM users WHERE id = ?', [$f['labour']['user_id']]), $db2->val('SELECT secret_hash FROM users WHERE id = ?', [$f['labour']['user_id']]));
            $this->assertSame((int)Db::get()->val('SELECT SUM(debit_paise) FROM journal_lines'), (int)$db2->val('SELECT SUM(debit_paise) FROM journal_lines'));
            // a second restore over data is refused
            $this->assertThrows(fn() => Backup::restore($db2, $dir), 'not empty');
            // new rows after restore get fresh ids (auto-increment/sequence moved past restored ids)
            $db2->insert('audit_log', ['tenant_id' => null, 'actor_user_id' => null, 'action' => 'probe', 'entity_type' => 'x', 'entity_id' => null, 'detail_json' => null, 'ip' => null, 'created_at' => Clock::nowSql()]);
            $this->assertSame((int)Db::get()->val('SELECT COUNT(*) FROM audit_log') + 1, (int)$db2->val('SELECT COUNT(*) FROM audit_log'));
        } finally { $this->dropDb($name, $db2); }
    }

    public function testFailedRestoreLeavesTargetEmpty(): void
    {
        $this->seed();
        $dir = $this->tmpDir('bk'); rmdir($dir);
        Backup::dump(Db::get(), $dir);
        // corrupt a LATE table so earlier tables are already inserted when the failure happens
        $tables = array_keys(Backup::manifest($dir)['tables']);
        $late = $tables[count($tables) - 3];
        $raw = file_get_contents("$dir/$late.ndjson.gz.enc"); $raw[40] = chr(ord($raw[40]) ^ 255); file_put_contents("$dir/$late.ndjson.gz.enc", $raw);
        [$name, $db2] = $this->newDb();
        try {
            (new Migrator($db2))->applyPending();
            $this->assertThrows(fn() => Backup::restore($db2, $dir), $late);
            foreach (['tenants', 'users', 'workers', 'journal_entries'] as $t) $this->assertSame(0, (int)$db2->val("SELECT COUNT(*) FROM $t"), "$t empty after failed restore");
        } finally { $this->dropDb($name, $db2); }
    }

    public function testSchemaMismatchRefusedAndLegacyPlainNeedsFlag(): void
    {
        $this->seed();
        $dir = $this->tmpDir('bk'); rmdir($dir);
        Backup::dump(Db::get(), $dir);
        [$name, $db2] = $this->newDb();
        try {
            (new Migrator($db2))->applyPending('001_core_schema'); // older schema than the backup
            $this->assertThrows(fn() => Backup::restore($db2, $dir), 'schema mismatch');
        } finally { $this->dropDb($name, $db2); }
        // legacy v0.2.0 plain backup layout
        $legacy = $this->tmpDir('legacy');
        file_put_contents("$legacy/manifest.json", json_encode(['created_at' => gmdate('c'), 'tables' => []]));
        $this->assertThrows(fn() => Backup::verify($legacy), 'allow-plain');
        $this->assertTrue(Backup::verify($legacy, null, true)['ok']);
    }

    public function testBackupCliRefusesWithoutProtectionAndWritesEncrypted(): void
    {
        $this->seed();
        $r = $this->cli('backup.php', []);
        $this->assertSame(2, $r['code'], 'no install_state → protection not confirmed → refused: ' . $r['out']);
        $this->installState(true);
        $r = $this->cli('backup.php', []);
        $this->assertSame(0, $r['code'], $r['out']);
        $this->assertTrue(str_contains($r['out'], 'encrypted, verified'), $r['out']);
        $dirs = glob(Backup::root() . '/2*', GLOB_ONLYDIR);
        $this->assertSame(1, count($dirs));
        $this->assertSame('0700', substr(sprintf('%o', fileperms($dirs[0])), -4), 'backup folder mode 0700');
        $v = $this->cli('restore.php', ['--verify', $dirs[0]]);
        $this->assertSame(0, $v['code'], $v['out']);
        // protection FAIL recorded later → backups refused again
        Db::get()->exec('UPDATE install_state SET last_protection_fail_at = ? WHERE id = 1', [Clock::sql(Clock::now()->modify('+1 minute'))]);
        $this->assertSame(2, $this->cli('backup.php', [])['code']);
        foreach ($dirs as $d) { array_map('unlink', glob("$d/{,.}*", GLOB_BRACE) ?: []); @rmdir($d); }
    }

    private function probeMigration(string $sql): string
    {
        $file = Config::appRoot() . '/migrations/099_probe_upgrade.sql';
        file_put_contents($file, $sql);
        return $file;
    }

    public function testUpgradeNeedsConfirmationProtectionAndWritesPreUpgradeBackup(): void
    {
        $this->seed();
        $file = $this->probeMigration("-- probe\nCREATE TABLE probe_upgrade (id INT NOT NULL PRIMARY KEY, note VARCHAR(20) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n");
        try {
            $db = Db::get();
            $this->assertThrows(fn() => Upgrade::run($db, 'yes', 'test'), 'Type UPGRADE');
            $this->assertThrows(fn() => Upgrade::run($db, 'UPGRADE', 'test'), 'protection'); // no confirmed protection check
            $this->assertSame([], glob(Backup::root() . '/*preupgrade*') ?: [], 'nothing written when refused');
            $this->installState(true);
            $r = Upgrade::run($db, 'UPGRADE', 'test');
            $this->assertSame(['099_probe_upgrade'], $r['applied']);
            $this->assertTrue(str_contains($r['backup'], '_preupgrade_'));
            $bdir = Backup::root() . '/' . $r['backup'];
            $v = Backup::verify($bdir);
            $this->assertSame(['001_core_schema', '002_password_auth', '003_staff_profiles', '004_release_runs', '005_backup_tracking', '006_labour_360'], $v['schema_versions'], 'backup taken BEFORE the migration');
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM audit_log WHERE action = 'upgrade.start'"));
            $this->assertSame(1, (int)$db->val("SELECT COUNT(*) FROM audit_log WHERE action = 'upgrade.applied'"));
            $this->assertSame(0, (int)$db->val('SELECT COUNT(*) FROM probe_upgrade'));
            $this->assertSame('nothing to apply', Upgrade::run($db, 'UPGRADE', 'test')['note']);
        } finally {
            @unlink($file);
            try { Db::get()->pdo->exec('DROP TABLE probe_upgrade'); } catch (\Throwable) {}
            Db::get()->exec("DELETE FROM schema_migrations WHERE version = '099_probe_upgrade'");
            foreach (glob(Backup::root() . '/2*', GLOB_ONLYDIR) ?: [] as $d) { array_map('unlink', glob("$d/{,.}*", GLOB_BRACE) ?: []); @rmdir($d); }
        }
    }

    public function testDestructiveOrModifiedMigrationsRefused(): void
    {
        $this->installState(true);
        $file = $this->probeMigration("DROP TABLE workers;\n");
        try {
            $this->assertThrows(fn() => Upgrade::run(Db::get(), 'UPGRADE', 'test'), 'destructive');
            $this->assertSame(1, (int)Db::get()->val('SELECT COUNT(*) FROM information_schema.tables WHERE table_name = ?', ['workers']) >= 1 ? 1 : 0);
        } finally { @unlink($file); }
        $orig = Db::get()->val("SELECT checksum FROM schema_migrations WHERE version = '002_password_auth'");
        Db::get()->exec("UPDATE schema_migrations SET checksum = 'x' WHERE version = '002_password_auth'");
        try {
            $this->assertTrue(str_contains(implode(' ', (new Migrator(Db::get()))->status()['problems']), 'modified'));
            $this->assertThrows(fn() => Upgrade::run(Db::get(), 'UPGRADE', 'test'), 'modified');
        } finally { Db::get()->exec("UPDATE schema_migrations SET checksum = ? WHERE version = '002_password_auth'", [$orig]); }
    }

    /** Failed upgrade → rollback = restore the pre-upgrade backup into a NEW empty database at its exact schema (bin/restore.php --migrate). */
    public function testFailedUpgradeThenRollbackWithRestoreMigrate(): void
    {
        $f = $this->seed();
        $this->installState(true);
        $before = (int)Db::get()->val('SELECT COUNT(*) FROM journal_lines');
        $file = $this->probeMigration("CREATE TABLE probe_half (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\nALTER TABLE no_such_table ADD COLUMN x INT NULL;\n");
        [$name, $db2] = [null, null];
        try {
            $e = $this->assertThrows(fn() => Upgrade::run(Db::get(), 'UPGRADE', 'test'), 'pre-upgrade backup');
            $this->assertSame(1, (int)Db::get()->val("SELECT COUNT(*) FROM audit_log WHERE action = 'upgrade.failed'"));
            $this->assertSame(0, (int)Db::get()->val("SELECT COUNT(*) FROM schema_migrations WHERE version = '099_probe_upgrade'"), 'failed migration not recorded');
            $half = (int)Db::get()->val("SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'probe_half'" . (TestCase::$driver === 'mysql' ? ' AND table_schema = DATABASE()' : ''));
            // PostgreSQL rolled the whole migration back; MariaDB auto-committed the first DDL (documented: that is why we restore)
            $this->assertSame(TestCase::$driver === 'pgsql' ? 0 : 1, $half, 'transaction behaviour per driver');
            $bdir = glob(Backup::root() . '/*_preupgrade_*', GLOB_ONLYDIR)[0];
            @unlink($file); // the "previous release" has no 099 probe
            [$name, $db2] = $this->newDb();
            unset($db2);
            $r = $this->cli('restore.php', ['--migrate', $bdir], ['DB_NAME' => $name]);
            $this->assertSame(0, $r['code'], $r['out']);
            $this->assertTrue(str_contains($r['out'], 'schema rebuilt: 001_core_schema, 002_password_auth, 003_staff_profiles, 004_release_runs, 005_backup_tracking'), $r['out']);
            Config::set('DB_NAME', $name); $db2 = Db::fromConfig(); Config::set('DB_NAME', $GLOBALS['LH_TEST_CONFIG']['DB_NAME']);
            $this->assertSame($before, (int)$db2->val('SELECT COUNT(*) FROM journal_lines'), 'ledger restored exactly');
            $this->assertSame(0, (int)$db2->val("SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'probe_half'" . (TestCase::$driver === 'mysql' ? " AND table_schema = '$name'" : '')), 'rolled-back DB has no half-applied table');
            $this->assertSame(1, (int)$db2->val('SELECT COUNT(*) FROM tenants'));
            // the restored database works with the app: login succeeds against it
            Db::setInstance($db2);
            $this->loginWeb('firm-a', $f['admin']['phone'], 'AdminPass123');
            Db::setInstance(Db::fromConfig());
        } finally {
            @unlink($file);
            try { Db::get()->pdo->exec('DROP TABLE probe_half'); } catch (\Throwable) {}
            if ($name) $this->dropDb($name, $db2);
            foreach (glob(Backup::root() . '/2*', GLOB_ONLYDIR) ?: [] as $d) { array_map('unlink', glob("$d/{,.}*", GLOB_BRACE) ?: []); @rmdir($d); }
        }
    }

    public function testPruneNeverDeletesLegacyBackups(): void
    {
        $root = Backup::root();
        @mkdir($root, 0700, true);
        for ($i = 1; $i <= 9; $i++) mkdir(sprintf('%s/202611%02d_000000_%s', $root, $i, bin2hex(random_bytes(4))));
        for ($i = 1; $i <= 4; $i++) mkdir(sprintf('%s/202611%02d_000001_preupgrade_%s', $root, $i, bin2hex(random_bytes(4))));
        $this->assertSame([], Backup::prune(), 'pre-v0.6 backups (no category) are kept until a person removes them');
        $this->assertSame(13, count(glob("$root/2*", GLOB_ONLYDIR)));
        foreach (glob("$root/2*", GLOB_ONLYDIR) as $d) @rmdir($d);
    }
}
