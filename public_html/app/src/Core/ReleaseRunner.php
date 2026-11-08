<?php
declare(strict_types=1);
namespace Lighthouse\Core;

use Lighthouse\Modules\{Cron, Notify};

/**
 * Automatic, production-safe database upgrade for an APPROVED release (CLI/cron only — never an HTTP endpoint).
 *
 *   lock (file + database advisory lock, non-blocking)  → preflight (checksums, destructive-SQL guard, protection)
 *   → encrypted backup + VERIFY  → row counts  → apply pending migrations one by one (each logged STARTED/APPLIED/FAILED)
 *   → health checks (schema, data preserved, tenant integrity, logins, staff links, attendance, ledger balance)
 *   → report (DB tables + JSON file in app/storage/logs) → notify every firm's Admins → unlock.
 *
 * A failure at any step stops the run (exit code ≠ 0) and the deploy tool does NOT activate the new application files.
 * MariaDB commits DDL implicitly, so a failed migration may be partly applied: migrations must be additive and
 * re-runnable (IF NOT EXISTS); recovery = fix + rerun, or restore the verified pre-upgrade backup into a NEW database.
 */
final class ReleaseRunner
{
    /** Tables that must never lose rows during an upgrade (business data). Volatile tables are excluded. */
    private const VOLATILE = ['sessions', 'platform_sessions', 'idempotency_keys', 'rate_limits', 'cron_runs', 'notifications', 'location_samples',
        'otp_requests', 'dev_otp_outbox', 'outbox', 'ai_usage', 'schema_migrations', 'schema_release_runs', 'schema_migration_log', 'install_state', 'audit_log',
        'backup_runs', 'backup_restore_tests'];

    public static function markerFile(): string { return Config::appRoot() . '/storage/releases/pending.json'; }
    public static function logDir(): string { return Config::appRoot() . '/storage/logs'; }
    /** Schema the release being installed needs: from app/release.json (written by the build), else the active code. */
    public static function requiredSchema(): ?string
    {
        $r = self::release()['schema_required'] ?? null;
        if (is_string($r) && $r !== '') return $r;
        return defined(\Lighthouse\App::class . '::SCHEMA_REQUIRED') ? constant(\Lighthouse\App::class . '::SCHEMA_REQUIRED') : null;
    }

    public static function release(): array
    {
        $f = Config::appRoot() . '/release.json';
        $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($j) ? $j : ['version' => 'dev', 'commit' => null];
    }

    /**
     * @param array{trigger?:string, skip_protection?:bool, lock_timeout?:int} $opt
     * @return array result (status SUCCEEDED | NOOP | FAILED | LOCKED)
     */
    public static function run(array $opt = []): array
    {
        $db = Db::get();
        $rel = self::release();
        $marker = is_file(self::markerFile()) ? (json_decode((string)file_get_contents(self::markerFile()), true) ?: []) : null;
        $run = ['id' => Util::uuid(), 'release_version' => $marker['version'] ?? $rel['version'] ?? null, 'release_commit' => $marker['commit'] ?? $rel['commit'] ?? null,
            'trigger' => $opt['trigger'] ?? 'cli', 'status' => 'RUNNING', 'started_at' => Clock::nowSql(), 'steps' => [], 'migrations' => [], 'health' => null, 'error' => null, 'backup' => null];
        $step = function (string $name, array $info = []) use (&$run) { $run['steps'][] = ['at' => gmdate('c'), 'step' => $name] + $info; };

        // ---- 1. lock (two layers: a crashed process frees both automatically)
        @mkdir(self::logDir(), 0700, true); @mkdir(dirname(self::markerFile()), 0700, true);
        $fh = fopen(Config::appRoot() . '/storage/upgrade.lock', 'c');
        if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) return ['status' => 'LOCKED', 'error' => 'another upgrade is running (file lock)'];
        $dbLock = self::dbLock($db, true);
        if (!$dbLock) { flock($fh, LOCK_UN); fclose($fh); return ['status' => 'LOCKED', 'error' => 'another upgrade is running (database lock)']; }
        $step('locked');
        try {
            $mig = new Migrator($db);
            $st = $mig->status();
            $run['from_version'] = $st['applied'] ? max($st['applied']) : null;
            // ---- 2. preflight
            if ($st['state'] !== 'LIGHTHOUSE') throw new \RuntimeException('Database is not an installed Lighthouse database (state ' . $st['state'] . ').');
            if ($st['problems']) throw new \RuntimeException('Preflight refused: ' . implode(' ', $st['problems']));
            $pending = array_column($st['pending'], 'version');
            $run['pending_fp'] = self::fingerprint($st['pending']);
            $step('preflight', ['pending' => $pending]);
            if ($pending) {
                if (empty($opt['skip_protection']) && !Cron::protectionOk()) throw new \RuntimeException('Private-file protection is not confirmed on this host; the backup (and so the upgrade) is refused. Run Admin → Security check.');
                // ---- 3. encrypted backup + verify BEFORE touching the schema
                $bk = BackupService::run('preupgrade'); // encrypted + verified + recorded; own retention category
                if ($bk['status'] !== 'OK') throw new \RuntimeException('Pre-upgrade backup failed or did not verify; nothing was migrated. ' . ($bk['error'] ?? ''));
                $dir = Backup::root() . '/' . $bk['name'];
                $run['backup'] = ['name' => $bk['name'], 'verified' => true, 'rows' => $bk['rows'], 'tables' => $bk['tables']];
                $step('backup_verified', $run['backup']);
                $before = self::counts($db);
                // ---- 4. migrations, one at a time, each logged
                foreach ($st['pending'] as $m) {
                    $t0 = microtime(true);
                    $row = ['version' => $m['version'], 'checksum' => $m['checksum'], 'status' => 'STARTED', 'started_at' => Clock::nowSql()];
                    self::logMigration($db, $run['id'], $row);
                    try {
                        $mig->applyPending($m['version']);
                    } catch (\Throwable $e) {
                        $row = ['status' => 'FAILED', 'finished_at' => Clock::nowSql(), 'duration_ms' => (int)round((microtime(true) - $t0) * 1000), 'error_text' => mb_substr($e->getMessage(), 0, 2000)] + $row;
                        self::logMigration($db, $run['id'], $row, true);
                        $run['migrations'][] = $row;
                        throw new \RuntimeException("Migration {$m['version']} failed: " . $e->getMessage() . '. Later migrations were not run. MariaDB may have applied part of it (DDL auto-commits); the verified backup ' . $run['backup']['name'] . ' is the recovery point.', 0, $e);
                    }
                    $row = ['status' => 'APPLIED', 'finished_at' => Clock::nowSql(), 'duration_ms' => (int)round((microtime(true) - $t0) * 1000), 'error_text' => null] + $row;
                    self::logMigration($db, $run['id'], $row, true);
                    $run['migrations'][] = $row;
                }
                $step('migrated', ['applied' => array_column($run['migrations'], 'version')]);
            } else {
                $before = null;
                $step('nothing_to_apply');
            }
            // ---- 5. health checks (also on a no-op run: proves the release is consistent)
            $run['health'] = self::health($db, $before);
            SchemaState::refresh($db);
            if (!$run['health']['ok']) throw new \RuntimeException('Post-upgrade health check failed: ' . implode('; ', $run['health']['failures']));
            $run['status'] = $pending ? 'SUCCEEDED' : 'NOOP';
        } catch (\Throwable $e) {
            $run['status'] = 'FAILED';
            $run['error'] = mb_substr($e->getMessage(), 0, 2000);
            error_log('[lighthouse] release runner FAILED: ' . $run['error']);
        } finally {
            $run['finished_at'] = Clock::nowSql();
            $run['to_version'] = self::latestApplied($db);
            $run['log_file'] = 'release_' . gmdate('Ymd_His') . '_' . substr($run['id'], 0, 8) . '.json';
            @file_put_contents(self::logDir() . '/' . $run['log_file'], json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            @chmod(self::logDir() . '/' . $run['log_file'], 0600);
            self::persist($db, $run);
            self::closeMarker($run, $marker !== null);
            self::notify($db, $run);
            self::dbLock($db, false);
            flock($fh, LOCK_UN); fclose($fh);
        }
        return $run;
    }

    /** Should the cron fallback run? Yes when an approved release left a marker, or the code ships pending migrations. */
    public static function due(): bool
    {
        if (is_file(self::markerFile())) return true; // a newly approved release always gets a run
        try { $pending = (new Migrator(Db::get()))->status()['pending']; } catch (\Throwable) { return false; }
        if (!$pending) return false;
        // Never retry the SAME failed migrations every 5 minutes (each try = a new backup + notification):
        // after a FAILED run only a new approved release (marker) or a changed migration set starts another run.
        $last = self::lastResult();
        return !($last && $last['status'] === 'FAILED' && ($last['pending_fp'] ?? null) === self::fingerprint($pending));
    }

    public static function fingerprint(array $pending): string
    {
        return hash('sha256', implode('|', array_map(fn($m) => $m['version'] . ':' . $m['checksum'], $pending)));
    }

    public static function lastResult(): ?array
    {
        $f = dirname(self::markerFile()) . '/last_result.json';
        $j = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        return is_array($j) ? $j : null;
    }

    // ---------------------------------------------------------------- health
    public static function health(Db $db, ?array $before = null): array
    {
        $checks = []; $fail = [];
        $ok = function (string $name, bool $pass, $detail = null) use (&$checks, &$fail) { $checks[] = ['check' => $name, 'ok' => $pass, 'detail' => $detail]; if (!$pass) $fail[] = $name . ($detail !== null ? ' (' . (is_scalar($detail) ? $detail : json_encode($detail)) . ')' : ''); };
        try { $ok('database reachable', (int)$db->val('SELECT 1') === 1); } catch (\Throwable $e) { $ok('database reachable', false, $e->getMessage()); return ['ok' => false, 'checks' => $checks, 'failures' => $fail]; }
        $st = (new Migrator($db))->status();
        $ok('schema at release version (no pending, no problems)', !$st['pending'] && !$st['problems'], ['pending' => array_column($st['pending'], 'version'), 'problems' => $st['problems']]);
        $req = self::requiredSchema();
        if ($req !== null) $ok('database meets what the release code needs (' . $req . ')', strcmp((string)self::latestApplied($db), $req) >= 0, $req);
        if ($before !== null) {
            $after = self::counts($db); $lost = [];
            foreach ($before as $t => $n) if (($after[$t] ?? 0) < $n) $lost[$t] = ['before' => $n, 'after' => $after[$t] ?? 0];
            $ok('no business rows lost (users, labour, attendance, wages, ledger, stock, parties, …)', !$lost, $lost ?: count($before) . ' tables compared');
        }
        $orphans = [];
        foreach (['users', 'workers', 'attendance', 'journal_entries', 'journal_lines', 'advance_requests', 'device_bindings'] as $t) {
            $n = (int)$db->val("SELECT COUNT(*) FROM $t x WHERE NOT EXISTS (SELECT 1 FROM tenants t WHERE t.id = x.tenant_id)");
            if ($n) $orphans[$t] = $n;
        }
        $ok('tenant isolation: every row belongs to an existing firm', !$orphans, $orphans ?: null);
        $cross = (int)$db->val('SELECT COUNT(*) FROM users u JOIN workers w ON w.id = u.worker_id WHERE w.tenant_id <> u.tenant_id')
            + (int)$db->val('SELECT COUNT(*) FROM attendance a JOIN workers w ON w.id = a.worker_id WHERE w.tenant_id <> a.tenant_id')
            + (int)$db->val('SELECT COUNT(*) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE e.tenant_id <> l.tenant_id');
        $ok('no cross-firm links (login↔staff, attendance↔staff, ledger lines↔entries)', $cross === 0, $cross ?: null);
        $noLogin = (int)$db->val("SELECT COUNT(*) FROM tenants t WHERE t.status = 'ACTIVE' AND NOT EXISTS (SELECT 1 FROM users u WHERE u.tenant_id = t.id AND u.role = 'ADMIN' AND u.status = 'ACTIVE' AND u.secret_hash IS NOT NULL)");
        $ok('user login: every active firm keeps an active Admin with a password', $noLogin === 0, $noLogin ?: null);
        $unbalanced = (int)$db->val('SELECT COUNT(*) FROM (SELECT entry_id FROM journal_lines GROUP BY entry_id HAVING SUM(debit_paise) <> SUM(credit_paise)) x');
        $ok('payments & cashbook: every journal entry balances (debit = credit)', $unbalanced === 0, $unbalanced ?: null);
        $badRoles = (int)$db->val("SELECT COUNT(*) FROM users WHERE role NOT IN ('ADMIN','MANAGER','LABOUR')");
        $ok('exactly three firm roles', $badRoles === 0, $badRoles ?: null);
        return ['ok' => !$fail, 'checks' => $checks, 'failures' => $fail];
    }

    public static function counts(Db $db): array
    {
        $out = [];
        foreach (Backup::tables() as $t) {
            if (in_array($t, self::VOLATILE, true)) continue;
            try { $out[$t] = (int)$db->val("SELECT COUNT(*) FROM $t"); } catch (\Throwable) {}
        }
        return $out;
    }

    public static function latestApplied(Db $db): ?string
    {
        try { $v = $db->val('SELECT MAX(version) FROM schema_migrations'); return $v !== null ? (string)$v : null; } catch (\Throwable) { return null; }
    }

    // ---------------------------------------------------------------- history (Admin → Settings)
    public static function history(Db $db, int $limit = 20): array
    {
        $has = self::tableExists($db, 'schema_release_runs');
        $runs = $has ? $db->all('SELECT id, release_version, release_commit, trigger_source, status, from_version, to_version, applied_json, backup_name, backup_verified, backup_rows, error_text, started_at, finished_at FROM schema_release_runs ORDER BY started_at DESC LIMIT ' . (int)$limit) : [];
        $log = $has ? $db->all('SELECT version, status, started_at, finished_at, duration_ms, error_text FROM schema_migration_log ORDER BY started_at DESC LIMIT 50') : [];
        return ['runs' => array_map(fn($r) => ['applied' => Util::dejson($r['applied_json'], [])] + array_diff_key($r, ['applied_json' => 1]), $runs), 'migration_log' => $log,
            'migrations' => $db->all('SELECT version, applied_at, checksum FROM schema_migrations ORDER BY version')];
    }

    // ---------------------------------------------------------------- internals
    public static function lockName(): string { return 'lighthouse_upgrade_' . substr(hash('sha256', (string)Config::get('DB_NAME')), 0, 16); }
    public static function lockKey(): int { return (int)hexdec(substr(hash('sha256', self::lockName()), 0, 12)); }

    private static function dbLock(Db $db, bool $acquire): bool
    {
        $name = self::lockName();
        try {
            if ($db->driver === 'mysql') return $acquire ? (int)$db->val('SELECT GET_LOCK(?, 0)', [$name]) === 1 : (bool)$db->val('SELECT RELEASE_LOCK(?)', [$name]);
            $key = self::lockKey();
            return $acquire ? (bool)$db->val('SELECT pg_try_advisory_lock(?)', [$key]) : (bool)$db->val('SELECT pg_advisory_unlock(?)', [$key]);
        } catch (\Throwable) { return !$acquire ? true : false; }
    }

    private static function tableExists(Db $db, string $t): bool
    {
        try { $db->pdo->query("SELECT 1 FROM $t LIMIT 1"); return true; } catch (\PDOException) { return false; }
    }

    private static function logMigration(Db $db, string $runId, array $row, bool $update = false): void
    {
        if (!self::tableExists($db, 'schema_migration_log')) return; // first run creates it (004); the JSON file log is complete anyway
        try {
            if ($update && $db->val('SELECT 1 FROM schema_migration_log WHERE run_id = ? AND version = ?', [$runId, $row['version']])) {
                $db->exec('UPDATE schema_migration_log SET status = ?, finished_at = ?, duration_ms = ?, error_text = ? WHERE run_id = ? AND version = ?', [$row['status'], $row['finished_at'] ?? null, $row['duration_ms'] ?? null, $row['error_text'] ?? null, $runId, $row['version']]);
            } else {
                $db->insert('schema_migration_log', ['id' => Util::uuid(), 'run_id' => $runId, 'version' => $row['version'], 'checksum' => $row['checksum'], 'status' => $row['status'],
                    'started_at' => $row['started_at'], 'finished_at' => $row['finished_at'] ?? null, 'duration_ms' => $row['duration_ms'] ?? null, 'error_text' => $row['error_text'] ?? null]);
            }
        } catch (\Throwable) {}
    }

    private static function persist(Db $db, array $run): void
    {
        try {
            if (!self::tableExists($db, 'schema_release_runs')) return;
            foreach ($run['migrations'] as $m) if (!$db->val('SELECT 1 FROM schema_migration_log WHERE run_id = ? AND version = ?', [$run['id'], $m['version']])) self::logMigration($db, $run['id'], $m);
            $db->insert('schema_release_runs', ['id' => $run['id'], 'release_version' => $run['release_version'], 'release_commit' => $run['release_commit'], 'trigger_source' => $run['trigger'],
                'status' => $run['status'], 'from_version' => $run['from_version'] ?? null, 'to_version' => $run['to_version'], 'applied_json' => Util::json(array_column(array_filter($run['migrations'], fn($m) => $m['status'] === 'APPLIED'), 'version')),
                'backup_name' => $run['backup']['name'] ?? null, 'backup_verified' => !empty($run['backup']['verified']) ? 1 : 0, 'backup_rows' => $run['backup']['rows'] ?? null,
                'health_json' => $run['health'] ? Util::json($run['health']) : null, 'error_text' => $run['error'], 'log_file' => $run['log_file'], 'started_at' => $run['started_at'], 'finished_at' => $run['finished_at']]);
            Audit::log(null, null, 'upgrade.' . strtolower($run['status']), 'schema', $run['id'], ['release' => $run['release_version'], 'from' => $run['from_version'] ?? null, 'to' => $run['to_version'], 'backup' => $run['backup']['name'] ?? null, 'error' => $run['error']]);
        } catch (\Throwable $e) { error_log('[lighthouse] could not persist release run: ' . $e->getMessage()); }
    }

    private static function closeMarker(array $run, bool $hadMarker): void
    {
        if ($hadMarker) @rename(self::markerFile(), dirname(self::markerFile()) . '/' . ($run['status'] === 'FAILED' ? 'failed_' : 'done_') . gmdate('Ymd_His') . '.json');
        @file_put_contents(dirname(self::markerFile()) . '/last_result.json', json_encode(['run_id' => $run['id'], 'status' => $run['status'], 'release' => $run['release_version'], 'to_version' => $run['to_version'],
            'error' => $run['error'], 'log_file' => $run['log_file'], 'pending_fp' => $run['pending_fp'] ?? null, 'at' => gmdate('c')], JSON_PRETTY_PRINT));
    }

    /** In-app notification for every firm's active Admins (deduplicated per run). Only real work is announced. */
    private static function notify(Db $db, array $run): void
    {
        if ($run['status'] === 'NOOP' || $run['status'] === 'LOCKED') return;
        try {
            foreach ($db->all("SELECT id FROM tenants WHERE status = 'ACTIVE'") as $t) {
                Notify::admins($t['id'], $run['status'] === 'SUCCEEDED' ? 'SYSTEM_UPGRADE_OK' : 'SYSTEM_UPGRADE_FAILED', 'upgrade:' . $run['id'],
                    ['release' => $run['release_version'], 'to_version' => $run['to_version'], 'backup' => $run['backup']['name'] ?? null, 'error' => $run['status'] === 'FAILED' ? 'Upgrade stopped; the app keeps running the previous version. Support has the log.' : null]);
            }
        } catch (\Throwable) {}
    }
}
