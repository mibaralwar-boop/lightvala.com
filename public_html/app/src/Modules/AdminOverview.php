<?php
declare(strict_types=1);
namespace Lighthouse\Modules;

use Lighthouse\Auth\{AuthService, Perm};
use Lighthouse\Core\{Clock, Ctx, Db};

/** Exception-first Admin home: what is happening / what to approve / where problems are. Counts only; drill-down via other APIs. */
final class AdminOverview
{
    public static function today(Ctx $c): array
    {
        Perm::requireStaff($c);
        $db = Db::get(); $t = $c->tid();
        $today = Clock::localDate($c->tz());
        $sites = array_values(array_filter(Prefill::candidateSites($c), fn($s) => Perm::canSite($c, $s['event_site_id'])));
        $siteCards = [];
        foreach ($sites as $s) {
            $att = $db->all("SELECT a.status, a.source, sh.kind FROM attendance a JOIN shift_instances sh ON sh.id = a.shift_instance_id WHERE a.tenant_id = ? AND sh.business_date = ? AND EXISTS (SELECT 1 FROM attendance_segments g WHERE g.attendance_id = a.id AND g.event_site_id = ?)", [$t, $today, $s['event_site_id']]);
            $count = fn($f) => count(array_filter($att, $f));
            $siteCards[] = ['event_site_id' => $s['event_site_id'], 'code' => $s['code'], 'venue_hi' => $s['name_hi'], 'event' => $s['event_title'], 'client' => $s['client_name'], 'vendor' => $s['vendor_name'], 'status' => $s['status'],
                'assigned' => (int)$db->val('SELECT COUNT(DISTINCT worker_id) FROM assignments a JOIN shift_instances sh ON sh.id = a.shift_instance_id WHERE a.tenant_id = ? AND a.event_site_id = ? AND sh.business_date = ?', [$t, $s['event_site_id'], $today]),
                'attendance' => ['day' => $count(fn($a) => $a['kind'] === 'DAY'), 'night' => $count(fn($a) => $a['kind'] === 'NIGHT'), 'approved' => $count(fn($a) => $a['status'] === 'APPROVED'),
                    'pending' => $count(fn($a) => $a['status'] === 'PENDING_VERIFICATION'), 'assisted' => $count(fn($a) => in_array($a['source'], ['MANAGER_ASSISTED', 'DRIVER_ASSISTED'], true))],
                'food' => Food::summary($c, $s['event_site_id'], $today),
                'photos_today' => (int)$db->val('SELECT COUNT(*) FROM media WHERE tenant_id = ? AND event_site_id = ? AND created_at >= ?', [$t, $s['event_site_id'], Clock::sql(Clock::now()->modify('-24 hours'))])];
        }
        $out = ['date' => $today, 'sites' => $siteCards,
            'on_duty' => ['workers' => (int)$db->val("SELECT COUNT(*) FROM duty_sessions WHERE tenant_id = ? AND status = 'ACTIVE' AND mode = 'WORKER'", [$t]), 'drivers' => (int)$db->val("SELECT COUNT(*) FROM duty_sessions WHERE tenant_id = ? AND status = 'ACTIVE' AND mode = 'DRIVER'", [$t])],
            'to_approve' => ['suggestion_groups' => (int)$db->val("SELECT COUNT(*) FROM suggestion_groups WHERE tenant_id = ? AND status = 'OPEN'", [$t]),
                'conflicts' => (int)$db->val("SELECT COUNT(*) FROM suggestion_groups WHERE tenant_id = ? AND status = 'OPEN' AND has_conflict = 1", [$t]),
                'attendance' => (int)$db->val("SELECT COUNT(*) FROM attendance WHERE tenant_id = ? AND status = 'PENDING_VERIFICATION'", [$t])]];
        if ($c->isAdmin()) {
            $out['to_approve'] += ['advance_requests' => (int)$db->val("SELECT COUNT(*) FROM advance_requests WHERE tenant_id = ? AND status = 'REQUESTED'", [$t]),
                'advances_approved_unpaid' => (int)$db->val("SELECT COUNT(*) FROM advance_requests WHERE tenant_id = ? AND status = 'APPROVED'", [$t]),
                'expenses' => (int)$db->val("SELECT COUNT(*) FROM expenses WHERE tenant_id = ? AND status = 'SUBMITTED'", [$t]),
                'device_changes' => (int)$db->val("SELECT COUNT(*) FROM device_bindings WHERE tenant_id = ? AND status = 'PENDING'", [$t])];
            $out['money'] = ['cash_paise' => Ledger::balance($t, 'CASH'), 'bank_paise' => Ledger::balance($t, 'BANK'), 'upi_paise' => Ledger::balance($t, 'UPI'),
                'wages_payable_paise' => -Ledger::balance($t, 'WAGES_PAYABLE'), 'advances_outstanding_paise' => Ledger::balance($t, 'WORKER_ADV'),
                'client_receivable_paise' => Ledger::balance($t, 'CLIENT_AR'), 'vendor_payable_paise' => -Ledger::balance($t, 'VENDOR_AP'),
                'today_in_paise' => (int)$db->val("SELECT COALESCE(SUM(l.debit_paise),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id WHERE l.tenant_id = ? AND a.is_money = 1 AND e.occurred_on = ?", [$t, $today]),
                'today_out_paise' => (int)$db->val("SELECT COALESCE(SUM(l.credit_paise),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id WHERE l.tenant_id = ? AND a.is_money = 1 AND e.occurred_on = ?", [$t, $today])];
            $out['problems'] = ['material_discrepancies' => (int)$db->val("SELECT COUNT(*) FROM audit_log WHERE tenant_id = ? AND action = 'stock.discrepancy' AND created_at >= ?", [$t, Clock::sql(Clock::now()->modify('-7 days'))]),
                'stale_gps' => count(array_filter(Duty::map($c)['on_duty'], fn($r) => $r['location_state'] !== 'LIVE')),
                'auto_off_duty_today' => (int)$db->val("SELECT COUNT(*) FROM duty_sessions WHERE tenant_id = ? AND status = 'AUTO_ENDED' AND ended_at >= ?", [$t, Clock::sql(Clock::now()->modify('-24 hours'))])];
        }
        return $out;
    }

    public static function audit(Ctx $c, array $q): array
    {
        Perm::requireAdmin($c);
        $rows = Db::get()->all('SELECT id, actor_user_id, action, entity_type, entity_id, detail_json, created_at FROM audit_log WHERE tenant_id = ? ORDER BY id DESC LIMIT 300', [$c->tid()]);
        return ['audit' => $rows];
    }

    /**
     * Admin → Settings → System: app version, database version, last upgrade, backups, migration history.
     * Platform-wide facts only (no other firm's data); failure details stay in the server log, not in a firm's view.
     */
    public static function system(Ctx $c): array
    {
        Perm::requireAdmin($c);
        $db = Db::get();
        $rel = \Lighthouse\Core\ReleaseRunner::release();
        $st = (new \Lighthouse\Core\Migrator($db))->status();
        $h = \Lighthouse\Core\ReleaseRunner::history($db, 15);
        $runs = array_map(fn($r) => ['release' => $r['release_version'], 'status' => $r['status'], 'from' => $r['from_version'], 'to' => $r['to_version'], 'applied' => $r['applied'],
            'backup' => $r['backup_name'], 'backup_verified' => (int)$r['backup_verified'] === 1, 'trigger' => $r['trigger_source'], 'started_at' => $r['started_at'], 'finished_at' => $r['finished_at'],
            'problem' => $r['status'] === 'FAILED' ? 'stopped safely; previous version kept running' : null], $h['runs']);
        $backups = [];
        foreach (glob(\Lighthouse\Core\Backup::root() . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            $m = json_decode((string)@file_get_contents($d . '/backup.json'), true);
            if (!is_array($m)) continue;
            $backups[] = ['name' => basename($d), 'kind' => $m['kind'] ?? null, 'created_at' => $m['created_at'] ?? null, 'encrypted' => !empty($m['encrypted'])];
        }
        usort($backups, fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));
        $last = $runs[0] ?? null;
        return ['app_version' => $rel['version'] ?? 'dev', 'app_commit' => $rel['commit'] ?? null, 'built_at' => $rel['built_at'] ?? null,
            'db_version' => \Lighthouse\Core\ReleaseRunner::latestApplied($db), 'schema_required' => \Lighthouse\App::SCHEMA_REQUIRED, 'pending' => array_column($st['pending'], 'version'),
            'problems' => $st['problems'] ? count($st['problems']) : 0, 'last_upgrade' => $last, 'runs' => $runs, 'migrations' => $h['migrations'],
            'backups' => array_slice($backups, 0, 10), 'last_scheduled_backup' => current(array_filter($backups, fn($b) => $b['kind'] === 'scheduled')) ?: null,
            'last_preupgrade_backup' => current(array_filter($backups, fn($b) => $b['kind'] === 'preupgrade')) ?: null,
            'backup' => \Lighthouse\Core\BackupService::status(),
            'auto_upgrade' => [
                'enabled' => true,
                'mode' => 'approved_release_cli_cron',
                'check_on_admin_login' => true,
                'pending' => count($st['pending']) > 0,
                'next_action' => $st['problems'] ? 'fix_migration_problem' : ($st['pending'] ? 'await_encrypted_backup_and_cron' : 'none'),
                'last_status' => $last['status'] ?? null,
            ]];
    }

    /** Read-only current operational settings, scoped to this Admin's firm. */
    public static function settingsCurrent(Ctx $c): array
    {
        Perm::requireAdmin($c);
        $s = \Lighthouse\Core\Util::dejson($c->tenant['settings_json'], []);
        return ['settings' => array_replace(Setup::DEFAULT_SETTINGS, is_array($s) ? array_intersect_key($s, Setup::DEFAULT_SETTINGS) : [])];
    }

    /** Operational settings input is allowlisted; secrets/schema/roles cannot be changed through this path. */
    public static function validatedSettings(array $b): array
    {
        $ranges = [
            'gps_interval_moving_sec' => [10,600], 'gps_interval_still_sec' => [30,1800],
            'gps_interval_low_battery_sec' => [60,3600], 'gps_batch_max' => [1,100],
            'gps_stale_after_sec' => [60,3600], 'map_poll_sec' => [15,120],
            'gps_retention_days' => [1,365], 'geofence_default_m' => [25,2000],
            'auto_off_grace_min' => [0,360], 'duty_reminder_before_end_min' => [0,180],
            'suggestion_window_min' => [15,1440], 'photo_max_px' => [640,4096],
            'video_max_mb' => [1,500], 'video_max_sec' => [5,600], 'late_grace_min' => [0,360],
        ];
        $allowed = array_merge(array_keys(Setup::DEFAULT_SETTINGS), ['late_grace_min']);
        foreach ($b as $k => $v) {
            if (!is_string($k) || !in_array($k, $allowed, true)) throw \Lighthouse\Core\HttpError::bad('settings_key', 'अनुमति नहीं वाली सेटिंग।', 'Unknown setting');
            if (isset($ranges[$k])) {
                if (!is_int($v) || $v < $ranges[$k][0] || $v > $ranges[$k][1]) throw \Lighthouse\Core\HttpError::bad('settings_range', 'सेटिंग की सीमा सही नहीं है।', "Out of range: $k");
            } elseif (in_array($k, ['day_shift_start','day_shift_end','night_shift_start','night_shift_end'], true)) {
                if (!is_string($v) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $v)) throw \Lighthouse\Core\HttpError::bad('settings_time', 'समय HH:MM में भरें।', 'Invalid time format');
            } elseif ($k === 'food_wage_deduction') {
                if (!is_bool($v)) throw \Lighthouse\Core\HttpError::bad('settings_type', 'गलत हाँ/नहीं मान।', 'Expected boolean');
            } elseif ($k === 'partial_shift_policy') {
                if (!in_array($v, ['ADMIN_DECIDES'], true)) throw \Lighthouse\Core\HttpError::bad('settings_policy', 'अभी सिर्फ Admin approval उपलब्ध है।', 'Unsupported partial shift policy');
            } elseif ($k === 'advance_allocation') {
                if ($v !== 'OLDEST_FIRST') throw \Lighthouse\Core\HttpError::bad('settings_policy', 'अभी सिर्फ Oldest First उपलब्ध है।', 'Unsupported allocation policy');
            } else {
                throw \Lighthouse\Core\HttpError::bad('settings_key', 'इस सेटिंग की वैधता तय नहीं है।', 'Unvalidated setting');
            }
        }
        return $b;
    }

    public static function settings(Ctx $c, array $b): array
    {
        Perm::requireAdmin($c);
        $input = self::validatedSettings($b);
        // Re-read latest settings under a row lock so a concurrent save (or the Android update policy) is never lost.
        $s = Db::get()->tx(function (Db $db) use ($c, $input) {
            $row = $db->one('SELECT settings_json FROM tenants WHERE id = ? FOR UPDATE', [$c->tid()]);
            if (!$row) throw \Lighthouse\Core\HttpError::notFound('tenant');
            $s = \Lighthouse\Core\Util::dejson($row['settings_json'], []);
            if (!is_array($s)) $s = [];
            $before = array_intersect_key($s, $input); // v0.7.3: audit before/after so any change can be rolled back by hand
            $s = array_replace($s, $input);
            $db->exec('UPDATE tenants SET settings_json = ? WHERE id = ?', [\Lighthouse\Core\Util::json($s), $c->tid()]);
            \Lighthouse\Core\Audit::log($c->tid(), $c->uid(), 'settings.update', 'tenant', $c->tid(), ['before' => $before, 'after' => $input], $c->ip);
            return $s;
        });
        return ['settings' => $s];
    }
}
