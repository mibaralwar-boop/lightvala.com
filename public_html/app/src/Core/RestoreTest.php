<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Automatic restore test: decrypt the newest backup and restore it into a SEPARATE, dedicated MariaDB database
 * (RESTORE_TEST_DB_NAME / _USER / _PASS / _HOST in config.php — its own DB user, no access to production), check it,
 * then wipe it again so no second copy of personal data stays around.
 *
 * Isolation guards: the test DB must differ from DB_NAME; it is only wiped when it is empty or carries the marker table
 * `lh_restore_test_marker` written by this class (never someone else's database). Results go to backup_restore_tests in
 * the PRODUCTION database (history only) and a failure alerts every firm's Admins.
 */
final class RestoreTest
{
    private const MARKER = 'lh_restore_test_marker';

    public static function configured(): bool { return (bool)Config::get('RESTORE_TEST_DB_NAME') && (bool)Config::get('RESTORE_TEST_DB_USER'); }

    public static function connect(): Db
    {
        $name = (string)Config::get('RESTORE_TEST_DB_NAME');
        if ($name === '' || $name === (string)Config::get('DB_NAME')) throw new \RuntimeException('RESTORE_TEST_DB_NAME must be a separate database (not the production DB)');
        $driver = Config::get('DB_DRIVER', 'mysql');
        $host = Config::get('RESTORE_TEST_DB_HOST') ?: Config::get('DB_HOST', '127.0.0.1');
        $port = Config::get('DB_PORT', $driver === 'mysql' ? '3306' : '5432');
        $dsn = $driver === 'mysql' ? "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4" : "pgsql:host=$host;port=$port;dbname=$name";
        $pdo = new \PDO($dsn, (string)Config::get('RESTORE_TEST_DB_USER'), (string)Config::get('RESTORE_TEST_DB_PASS', ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_EMULATE_PREPARES => false, \PDO::ATTR_STRINGIFY_FETCHES => false]);
        if ($driver === 'mysql') { $pdo->exec("SET time_zone = '+00:00'"); $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'"); }
        return new Db($pdo, $driver);
    }

    /** Newest complete backup not yet tested (any category), or a given one. */
    public static function pick(?string $name = null): ?string
    {
        if ($name !== null) return is_dir(Backup::root() . "/$name") ? $name : null;
        foreach (Backup::inventory() as $b) if ($b['complete']) return $b['name'];
        return null;
    }

    public static function run(?string $name = null): array
    {
        $t0 = microtime(true);
        $res = ['id' => Util::uuid(), 'backup' => null, 'status' => 'FAILED', 'checks' => [], 'error' => null];
        try {
            if (!self::configured()) { $res['status'] = 'SKIPPED'; $res['error'] = 'restore-test database not configured'; return $res; }
            $res['backup'] = self::pick($name) ?? throw new \RuntimeException('no backup to test');
            $dir = Backup::root() . '/' . $res['backup'];
            $test = self::connect();
            self::wipe($test, true);   // throws (and leaves the DB untouched) unless it is empty or carries our marker
            $owned = true;             // only from here on may the cleanup below wipe this database
            $m = Backup::manifest($dir);
            $applied = (new Migrator($test))->applyPending(end($m['schema_versions']));
            $counts = Backup::restore($test, $dir);
            $check = function (string $n, bool $ok, $d = null) use (&$res) { $res['checks'][] = ['check' => $n, 'ok' => $ok, 'detail' => $d]; if (!$ok) throw new \RuntimeException("restore check failed: $n"); };
            $check('schema rebuilt at the backup version', $applied === $m['schema_versions'], implode(',', $applied));
            $mismatch = [];
            foreach ($m['tables'] as $t => $meta) if ($t !== 'schema_migrations' && (int)$test->val("SELECT COUNT(*) FROM $t") !== (int)$meta['rows']) $mismatch[] = $t;
            $check('every table has exactly the backed-up row count', !$mismatch, $mismatch ?: array_sum($counts) . ' rows');
            $check('every journal entry balances', (int)$test->val('SELECT COUNT(*) FROM (SELECT entry_id FROM journal_lines GROUP BY entry_id HAVING SUM(debit_paise) <> SUM(credit_paise)) x') === 0);
            $check('every user/worker/ledger row belongs to an existing firm', (int)$test->val('SELECT (SELECT COUNT(*) FROM users u WHERE NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = u.tenant_id)) + (SELECT COUNT(*) FROM workers w WHERE NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = w.tenant_id)) + (SELECT COUNT(*) FROM journal_lines l WHERE NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = l.tenant_id))') === 0);
            $check('every active firm has an Admin who can log in', (int)$test->val("SELECT COUNT(*) FROM tenants t WHERE t.status = 'ACTIVE' AND NOT EXISTS (SELECT 1 FROM users u WHERE u.tenant_id = t.id AND u.role = 'ADMIN' AND u.secret_hash IS NOT NULL)") === 0);
            $res += ['tables' => count($counts), 'rows' => array_sum($counts)];
            $res['status'] = 'PASSED';
        } catch (\Throwable $e) {
            $res['error'] = mb_substr($e->getMessage(), 0, 1000);
            error_log('[lighthouse] RESTORE TEST FAILED: ' . $e->getMessage());
        } finally {
            if (!empty($owned)) { try { self::wipe($test, false); } catch (\Throwable $e) { $res['wipe_error'] = $e->getMessage(); } }
            $res['duration_ms'] = (int)round((microtime(true) - $t0) * 1000);
            if ($res['status'] !== 'SKIPPED') {
                try {
                    Db::get()->insert('backup_restore_tests', ['id' => $res['id'], 'backup_name' => (string)($res['backup'] ?? '-'), 'status' => $res['status'], 'tables_count' => $res['tables'] ?? null, 'rows_count' => $res['rows'] ?? null,
                        'checks_json' => Util::json($res['checks']), 'duration_ms' => $res['duration_ms'], 'error_text' => $res['error'], 'tested_at' => Clock::nowSql()]);
                } catch (\Throwable) {}
                if ($res['status'] === 'FAILED') BackupService::alert('RESTORE_TEST_FAILED', 'restore-test:' . gmdate('Y-m-d'), ['backup' => $res['backup'], 'error' => 'restore test failed (see server log)']);
            }
        }
        return $res;
    }

    /** Drop every table in the TEST database. $before: refuse unless empty or marked as ours. Always leaves the marker. */
    private static function wipe(Db $t, bool $before): void
    {
        $tables = $t->driver === 'mysql'
            ? array_column($t->all('SELECT table_name AS n FROM information_schema.tables WHERE table_schema = DATABASE()'), 'n')
            : array_column($t->all("SELECT tablename AS n FROM pg_tables WHERE schemaname = 'public'"), 'n');
        if ($before && $tables && !in_array(self::MARKER, $tables, true)) throw new \RuntimeException('restore-test database is not empty and has no Lighthouse restore-test marker — refusing to wipe it');
        if ($t->driver === 'mysql') $t->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $n) $t->pdo->exec($t->driver === 'mysql' ? "DROP TABLE `$n`" : "DROP TABLE \"$n\" CASCADE");
        if ($t->driver === 'mysql') $t->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        if (!$before) $t->pdo->exec('CREATE TABLE ' . self::MARKER . ' (id INT NOT NULL PRIMARY KEY)');
    }
}
