<?php
declare(strict_types=1);
namespace Lighthouse\Core;

use Lighthouse\Modules\Notify;

/**
 * One backup run of a category (scheduled | manual | preupgrade): write encrypted → verify → record → optional offsite
 * copy → per-category retention → alert Admins on any failure. Used by bin/backup.php (cron + manual) and the release
 * runner. Never deletes legacy backups or the newest restore-tested backup.
 */
final class BackupService
{
    public static function run(string $category, ?string $dir = null, bool $prune = true): array
    {
        $db = Db::get();
        $id = Util::uuid();
        $started = Clock::nowSql();
        $dir ??= Backup::newDir($category);
        $res = ['id' => $id, 'category' => $category, 'name' => basename($dir), 'status' => 'FAILED', 'error' => null, 'pruned' => [], 'offsite' => null];
        try {
            Backup::dump($db, $dir, $category);
            $v = Backup::verify($dir);
            if (empty($v['ok']) || empty($v['encrypted'])) throw new \RuntimeException('backup did not verify');
            $res += ['tables' => $v['tables'], 'rows' => $v['rows']];
            $res['status'] = 'OK';
            $size = 0; foreach (glob("$dir/{,.}*", GLOB_BRACE) ?: [] as $f) if (is_file($f)) $size += filesize($f);
            $res['size_bytes'] = $size;
            if (Offsite::configured() && in_array($category, Offsite::categories(), true)) {
                try { $res['offsite'] = Offsite::upload($dir); }
                catch (\Throwable $e) { $res['offsite'] = ['status' => 'FAILED', 'error' => mb_substr($e->getMessage(), 0, 500)]; self::alert('OFFSITE_FAILED', 'offsite:' . gmdate('Y-m-d'), ['backup' => basename($dir), 'error' => 'offsite copy failed (see server log)']); error_log('[lighthouse] offsite copy failed: ' . $e->getMessage()); }
            }
            if ($prune) $res['pruned'] = Backup::prune(self::protectedNames());
        } catch (\Throwable $e) {
            $res['error'] = mb_substr($e->getMessage(), 0, 1000);
            error_log('[lighthouse] BACKUP FAILED (' . $category . '): ' . $e->getMessage());
            self::alert('BACKUP_FAILED', 'backup:' . $category . ':' . gmdate('Y-m-d'), ['category' => $category, 'error' => 'backup failed (see server log)']);
        }
        self::record($db, $res, $started);
        return $res;
    }

    /** Never pruned: the newest backup that passed a restore test (it is the proven recovery point). */
    public static function protectedNames(): array
    {
        try { $n = Db::get()->val("SELECT backup_name FROM backup_restore_tests WHERE status = 'PASSED' ORDER BY tested_at DESC LIMIT 1"); return $n ? [(string)$n] : []; }
        catch (\Throwable) { return []; }
    }

    /** Missed-backup watch (hourly from cron): no successful scheduled backup for > 26 h → alert once per day. */
    public static function watch(): array
    {
        $inv = array_values(array_filter(Backup::inventory(), fn($b) => $b['category'] === 'scheduled' && $b['complete']));
        $newest = $inv[0]['created_at'] ?? null;
        $age = $newest ? (Clock::now()->getTimestamp() - strtotime($newest)) / 3600 : null;
        if ($age === null || $age > 26) { self::alert('BACKUP_MISSING', 'backup-missing:' . gmdate('Y-m-d'), ['last_scheduled' => $newest]); return ['ok' => false, 'last_scheduled' => $newest, 'age_h' => $age !== null ? round($age, 1) : null]; }
        return ['ok' => true, 'last_scheduled' => $newest, 'age_h' => round($age, 1)];
    }

    /** In-app alert to every active firm's Admins (platform-wide event; deduplicated per key). */
    public static function alert(string $kind, string $dedupe, array $payload): void
    {
        try { foreach (Db::get()->all("SELECT id FROM tenants WHERE status = 'ACTIVE'") as $t) Notify::admins($t['id'], $kind, $dedupe, $payload); }
        catch (\Throwable $e) { error_log('[lighthouse] could not raise alert ' . $kind . ': ' . $e->getMessage()); }
    }

    /** Status for Admin → System & Updates. */
    public static function status(): array
    {
        $db = Db::get();
        $inv = Backup::inventory();
        $keep = Backup::retention();
        $cats = [];
        foreach (Backup::CATEGORIES as $c) {
            $l = array_values(array_filter($inv, fn($b) => $b['category'] === $c));
            $cats[$c] = ['count' => count($l), 'legacy' => count(array_filter($l, fn($b) => $b['legacy'])), 'keep' => $keep[$c], 'newest' => $l[0]['created_at'] ?? null, 'newest_name' => $l[0]['name'] ?? null];
        }
        $q = function (string $sql) use ($db) { try { return $db->one($sql); } catch (\Throwable) { return null; } };
        return ['categories' => $cats, 'total_size_bytes' => array_sum(array_column($inv, 'size_bytes')),
            'last_run' => $q('SELECT category, backup_name, status, rows_count, offsite_status, started_at FROM backup_runs ORDER BY started_at DESC LIMIT 1'),
            'last_failure' => $q("SELECT category, started_at FROM backup_runs WHERE status <> 'OK' ORDER BY started_at DESC LIMIT 1"),
            'last_restore_test' => $q('SELECT backup_name, status, tables_count, rows_count, duration_ms, tested_at FROM backup_restore_tests ORDER BY tested_at DESC LIMIT 1'),
            'last_restore_pass' => $q("SELECT backup_name, tested_at FROM backup_restore_tests WHERE status = 'PASSED' ORDER BY tested_at DESC LIMIT 1"),
            'restore_test_configured' => RestoreTest::configured(), 'offsite' => ['configured' => Offsite::configured(), 'categories' => Offsite::configured() ? Offsite::categories() : [],
                'last' => $q('SELECT backup_name, offsite_status, started_at FROM backup_runs WHERE offsite_status IS NOT NULL ORDER BY started_at DESC LIMIT 1')],
            'protected' => self::protectedNames()];
    }

    private static function record(Db $db, array $r, string $started): void
    {
        try {
            $db->insert('backup_runs', ['id' => $r['id'], 'category' => $r['category'], 'backup_name' => $r['name'], 'status' => $r['status'], 'tables_count' => $r['tables'] ?? null, 'rows_count' => $r['rows'] ?? null,
                'size_bytes' => $r['size_bytes'] ?? null, 'error_text' => $r['error'], 'offsite_status' => $r['offsite']['status'] ?? null, 'offsite_error' => $r['offsite']['error'] ?? null, 'started_at' => $started, 'finished_at' => Clock::nowSql()]);
        } catch (\Throwable) { /* before migration 005 the table does not exist; the backup itself is unaffected */ }
    }
}
