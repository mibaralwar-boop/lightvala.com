<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Core\{Audit, Clock, Db, Util};

/**
 * Short, idempotent cron jobs for Hostinger hPanel (one entry every 5 minutes: `php bin/cron.php`).
 * Each job claims a (job, time-bucket) row first; a second overlapping run of the same bucket does nothing.
 * Every job processes a bounded batch so a run stays well inside shared-hosting CPU/time limits.
 */
final class Cron
{
    public static function runAll(): array
    {
        $out = [];
        // Approved release waiting (marker uploaded by the deploy tool) or code shipping pending migrations: upgrade first.
        // Cheap check (file + one query); the runner itself locks, backs up, verifies and logs.
        if (\Lighthouse\Core\ReleaseRunner::due()) {
            $r = \Lighthouse\Core\ReleaseRunner::run(['trigger' => 'cron']);
            $out['release'] = ['status' => $r['status'], 'to_version' => $r['to_version'] ?? null, 'error' => $r['error'] ?? null];
            if ($r['status'] === 'FAILED' || $r['status'] === 'LOCKED') return $out; // nothing else runs on a half-upgraded schema
        }
        foreach (['protectionCheck' => 60, 'autoOffDuty' => 5, 'dutyEndReminders' => 5, 'purgeGps' => 60, 'cleanup' => 60, 'outbox' => 5, 'backupWatch' => 60, 'restoreTest' => 1440] as $job => $minutes) {
            $bucket = (string)intdiv(Clock::now()->getTimestamp(), $minutes * 60);
            if (!self::claim($job, $bucket)) { $out[$job] = 'skipped (already ran for this bucket)'; continue; }
            try { $res = self::$job(); } catch (\Throwable $e) { $res = ['error' => $e->getMessage()]; }
            Db::get()->exec('UPDATE cron_runs SET finished_at = ?, result_json = ? WHERE job = ? AND bucket = ?', [Clock::nowSql(), Util::json($res), $job, $bucket]);
            $out[$job] = $res;
        }
        return $out;
    }

    private static function claim(string $job, string $bucket): bool
    {
        return Db::get()->insertOrSkip('cron_runs', ['job' => $job, 'bucket' => $bucket, 'started_at' => Clock::nowSql(), 'finished_at' => null, 'result_json' => null]);
    }

    /** Hourly: re-verify on the live host that private folders are still HTTP-blocked (e.g. after a hosting change). */
    public static function protectionCheck(): array
    {
        $url = \Lighthouse\Core\Config::get('APP_URL');
        if (!$url) return ['skipped' => 'APP_URL not configured'];
        $res = \Lighthouse\Core\Protection::check($url);
        self::recordProtection($res);
        return ['overall' => $res['overall']];
    }

    public static function recordProtection(array $res): void
    {
        $db = Db::get();
        $col = $res['overall'] === 'PASS' ? 'last_protection_ok_at' : 'last_protection_fail_at';
        if ($res['overall'] === 'UNREACHABLE') return; // inconclusive: keep the previous state
        $n = $db->exec("UPDATE install_state SET $col = ?, protection_check_json = ? WHERE id = 1", [Clock::nowSql(), Util::json($res)]);
        // No install_state row = a database not created by the installer: nothing can be recorded, so protectionOk()
        // stays false and backups/upgrades keep refusing (fail-safe). Say so in the log instead of failing silently.
        if ($n === 0 && !$db->val('SELECT 1 FROM install_state WHERE id = 1')) error_log('[lighthouse] protection result ' . $res['overall'] . ' not recorded: install_state row missing (database not created by the installer)');
        if ($res['overall'] === 'FAIL') {
            foreach ($db->all('SELECT id FROM tenants') as $t) Notify::admins($t['id'], 'SECURITY_PROTECTION_FAILED', 'protfail:' . gmdate('Ymd'), ['text_hi' => 'सुरक्षा जाँच फेल: निजी फ़ाइलें इंटरनेट पर खुल सकती हैं। तुरंत डेवलपर/होस्टिंग से संपर्क करें।']);
        }
    }

    /** Backups are written only if the most recent conclusive protection check passed. */
    public static function protectionOk(): bool
    {
        $r = Db::get()->one('SELECT last_protection_ok_at, last_protection_fail_at FROM install_state WHERE id = 1');
        if (!$r || !$r['last_protection_ok_at']) return false;
        return !$r['last_protection_fail_at'] || $r['last_protection_fail_at'] < $r['last_protection_ok_at'];
    }

    /** Auto-end forgotten duty sessions after shift end + grace (firm setting). Flags attendance AUTO_OFF for Admin review; wages untouched. */
    public static function autoOffDuty(): array
    {
        $db = Db::get(); $n = 0;
        foreach ($db->all("SELECT d.*, t.settings_json, t.timezone FROM duty_sessions d JOIN tenants t ON t.id = d.tenant_id WHERE d.status = 'ACTIVE' ORDER BY d.started_at LIMIT 500") as $d) {
            $tenant = $db->one('SELECT * FROM tenants WHERE id = ?', [$d['tenant_id']]);
            $grace = (int)((Util::dejson($tenant['settings_json'], []) + Setup::DEFAULT_SETTINGS)['auto_off_grace_min']);
            $shift = Payroll::currentShift($tenant, Clock::parse($d['started_at']));
            $deadline = Clock::parse($shift['ends_at'])->getTimestamp() + $grace * 60;
            if (Clock::now()->getTimestamp() < $deadline) continue;
            $db->tx(function () use ($d, &$n) {
                $cur = Db::get()->one("SELECT * FROM duty_sessions WHERE id = ? AND status = 'ACTIVE' FOR UPDATE", [$d['id']]);
                if (!$cur) return;
                Duty::end($d['tenant_id'], $cur, 'AUTO_ENDED', 'SHIFT_EXPIRED');
                Audit::log($d['tenant_id'], null, 'duty.auto_off', 'duty_session', $d['id'], ['reason' => 'shift_end_plus_grace']);
                Notify::user($d['tenant_id'], $d['user_id'], 'DUTY_AUTO_OFF', 'autooff:' . $d['id']);
                $n++;
            });
        }
        return ['auto_ended' => $n];
    }

    /** "क्या आपकी ड्यूटी खत्म हो गई?" — one reminder per session near shift end. */
    public static function dutyEndReminders(): array
    {
        $db = Db::get(); $n = 0;
        foreach ($db->all("SELECT * FROM duty_sessions WHERE status = 'ACTIVE' AND last_reminder_at IS NULL LIMIT 500") as $d) {
            $tenant = $db->one('SELECT * FROM tenants WHERE id = ?', [$d['tenant_id']]);
            $before = (int)((Util::dejson($tenant['settings_json'], []) + Setup::DEFAULT_SETTINGS)['duty_reminder_before_end_min']);
            $shift = Payroll::currentShift($tenant, Clock::parse($d['started_at']));
            if (Clock::now()->getTimestamp() < Clock::parse($shift['ends_at'])->getTimestamp() - $before * 60) continue;
            Notify::user($d['tenant_id'], $d['user_id'], 'DUTY_END_REMINDER', 'remind:' . $d['id'], ['text_hi' => 'क्या आपकी ड्यूटी खत्म हो गई? फोटो और बाकी काम देख लें।']);
            $db->exec('UPDATE duty_sessions SET last_reminder_at = ? WHERE id = ?', [Clock::nowSql(), $d['id']]);
            $n++;
        }
        return ['reminded' => $n];
    }

    /** GPS history retention per firm; deletes in bounded batches. */
    public static function purgeGps(): array
    {
        $db = Db::get(); $total = 0;
        foreach ($db->all('SELECT id, settings_json FROM tenants') as $t) {
            $days = (int)((Util::dejson($t['settings_json'], []) + Setup::DEFAULT_SETTINGS)['gps_retention_days']);
            $cut = Clock::sql(Clock::now()->modify("-$days days"));
            $ids = array_column($db->all('SELECT id FROM location_samples WHERE tenant_id = ? AND received_at < ? ORDER BY id LIMIT 5000', [$t['id'], $cut]), 'id');
            if ($ids) $total += $db->exec('DELETE FROM location_samples WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
        }
        return ['deleted_samples' => $total];
    }

    public static function cleanup(): array
    {
        $db = Db::get();
        return [
            'rate_limits' => $db->exec('DELETE FROM rate_limits WHERE window_start < ?', [Clock::sql(Clock::now()->modify('-1 day'))]),
            'idempotency' => $db->exec('DELETE FROM idempotency_keys WHERE created_at < ?', [Clock::sql(Clock::now()->modify('-45 days'))]),
            'sessions' => $db->exec('DELETE FROM sessions WHERE expires_at < ?', [Clock::sql(Clock::now()->modify('-7 days'))]),
            'cron_runs' => $db->exec('DELETE FROM cron_runs WHERE started_at < ?', [Clock::sql(Clock::now()->modify('-3 days'))]),
        ];
    }

    /**
     * Push delivery for pending notifications via FCM HTTP v1 (adapter). NOT VERIFIED: needs a Firebase project + service account.
     * Without FCM config, notifications stay in-app (fetched by the app's polling) — nothing is lost.
     */
    public static function outbox(): array
    {
        $db = Db::get();
        $pending = $db->all("SELECT n.id, n.tenant_id, n.user_id, n.kind, d.push_token FROM notifications n LEFT JOIN device_bindings d ON d.user_id = n.user_id AND d.status = 'ACTIVE'
            WHERE n.push_status = 'PENDING' ORDER BY n.created_at LIMIT 200");
        $sent = 0; $skipped = 0;
        foreach ($pending as $p) {
            if (!$p['push_token'] || !\Lighthouse\Core\Config::get('FCM_PROJECT_ID')) { $db->exec("UPDATE notifications SET push_status = 'INAPP' WHERE id = ?", [$p['id']]); $skipped++; continue; }
            // Real FCM send would go here (service-account JWT -> OAuth token -> messages:send). Payload carries kind only, no PII.
            $db->exec("UPDATE notifications SET push_status = 'QUEUED' WHERE id = ?", [$p['id']]);
            $sent++;
        }
        return ['queued' => $sent, 'in_app_only' => $skipped];
    }

    /** Hourly: alert Admins when no successful scheduled backup exists for more than 26 hours. */
    public static function backupWatch(): array { return \Lighthouse\Core\BackupService::watch(); }

    /** Daily: restore the newest backup into the isolated restore-test database and check it (only when configured). */
    public static function restoreTest(): array
    {
        $r = \Lighthouse\Core\RestoreTest::run();
        return ['status' => $r['status'], 'backup' => $r['backup'], 'rows' => $r['rows'] ?? null, 'error' => $r['error']];
    }
}
