<?php
declare(strict_types=1);
/**
 * Temporary verification firm for real-browser checks on staging/production (CLI only; one-shot cron; file deletes itself).
 *   php verify_firm.php <site_root> create  <slug>     → firm "zz-verify-…" + Admin, Manager, Labour (worker + PIN login)
 *   php verify_firm.php <site_root> cleanup <slug>     → deletes EVERY row of that firm only (all tables with tenant_id)
 *
 * Secrets: the password/PIN HASHES are baked into the uploaded copy (__HASHES__ placeholder); plaintext never reaches the
 * server, cron output or logs. Only slugs starting with "zz-verify-" are accepted, so no real firm can be touched.
 * Output: JSON with counts only (no phones, no hashes).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
[$root, $mode, $slug] = [rtrim($argv[1] ?? '', '/'), $argv[2] ?? '', strtolower($argv[3] ?? '')];
@unlink(__FILE__);
if (!is_file("$root/app/src/bootstrap.php") || !in_array($mode, ['create', 'cleanup'], true) || !preg_match('/^zz-verify-[a-z0-9]{4,16}$/', $slug)) {
    fwrite(STDERR, "usage: php verify_firm.php <site_root> create|cleanup zz-verify-xxxx\n"); exit(4);
}
require "$root/app/src/bootstrap.php";
use Lighthouse\Core\{Clock, Config, Db, Util};
use Lighthouse\Modules\Setup;
Config::load("$root/app/config/config.php");
$db = Db::get();
$out = ['mode' => $mode, 'slug' => $slug];
$tid = $db->val('SELECT id FROM tenants WHERE slug = ?', [$slug]);

if ($mode === 'create') {
    $H = json_decode('__HASHES__', true);
    if (!is_array($H) || count(array_filter($H, fn($h) => is_string($h) && str_starts_with($h, '$2y$'))) !== 3) { echo json_encode($out + ['error' => 'hashes missing']), "\nRESULT: FAILED\n"; exit(1); }
    if ($tid) { echo json_encode($out + ['error' => 'slug exists']), "\nRESULT: FAILED\n"; exit(1); }
    foreach (['admin', 'manager', 'labour'] as $k) {
        if ($db->val('SELECT 1 FROM users WHERE phone = ?', [$H[$k . '_phone']]) || $db->val('SELECT 1 FROM workers WHERE phone = ?', [$H[$k . '_phone']])) {
            echo json_encode($out + ['error' => "$k phone already used by a real account"]), "\nRESULT: FAILED\n"; exit(1);
        }
    }
    $tid = Setup::createTenant($slug, 'ZZ सत्यापन (अस्थायी)', 'ZZ Verification (temporary)');
    $ids = [];
    $ids[] = Setup::addUser($tid, $H['admin_phone'], 'सत्यापन एडमिन', 'ADMIN');
    $ids[] = Setup::addUser($tid, $H['manager_phone'], 'सत्यापन मैनेजर', 'MANAGER', ['events.manage', 'work.verify', 'attendance.assist', 'workers.propose', 'map.view']);
    $wid = Util::uuid();
    $db->insert('workers', ['id' => $wid, 'tenant_id' => $tid, 'code' => 'ZV-001', 'name_hi' => 'सत्यापन लेबर', 'name_en' => 'Verify Labour', 'phone' => $H['labour_phone'], 'phone_type' => 'SMARTPHONE',
        'category' => 'PERMANENT', 'photo_media_id' => null, 'status' => 'ACTIVE', 'created_by' => null, 'created_at' => Clock::nowSql()]);
    $db->insert('worker_rates', ['id' => Util::uuid(), 'tenant_id' => $tid, 'worker_id' => $wid, 'rate_paise' => 80000, 'effective_from' => '2026-01-01', 'created_by' => null, 'created_at' => Clock::nowSql()]);
    $ids[] = Setup::addUser($tid, $H['labour_phone'], 'सत्यापन लेबर', 'LABOUR', [], $wid);
    foreach (['admin', 'manager', 'labour'] as $i => $k) {
        $db->exec('UPDATE users SET secret_hash = ?, secret_changed_at = ? WHERE id = ? AND tenant_id = ?', [$H[$k], Clock::nowSql(), $ids[$i], $tid]);
    }
    echo json_encode($out + ['created' => true, 'users' => 3, 'workers' => 1]), "\nRESULT: OK\n";
    exit(0);
}

// cleanup: only this firm's rows, in every table that has a tenant_id column
if (!$tid) { echo json_encode($out + ['deleted' => 0, 'note' => 'firm not found (already cleaned)']), "\nRESULT: OK\n"; exit(0); }
$tables = array_column($db->all("SELECT table_name AS t FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'tenant_id'"), 't');
$counts = [];
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
try {
    $db->tx(function (Db $db) use ($tables, $tid, &$counts) {
        foreach ($tables as $t) {
            if (!preg_match('/^[a-z_]+$/', $t)) continue;
            $n = (int)$db->val("SELECT COUNT(*) FROM `$t` WHERE tenant_id = ?", [$tid]);
            if ($n) { $db->exec("DELETE FROM `$t` WHERE tenant_id = ?", [$tid]); $counts[$t] = $n; }
        }
        $db->exec('DELETE FROM tenants WHERE id = ?', [$tid]);
    });
} finally {
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
}
$left = 0;
foreach ($tables as $t) if (preg_match('/^[a-z_]+$/', $t)) $left += (int)$db->val("SELECT COUNT(*) FROM `$t` WHERE tenant_id = ?", [$tid]);
$left += (int)$db->val('SELECT COUNT(*) FROM tenants WHERE id = ?', [$tid]);
echo json_encode($out + ['deleted' => $counts, 'rows_left' => $left]), "\nRESULT: " . ($left === 0 ? 'OK' : 'FAILED') . "\n";
exit($left === 0 ? 0 : 1);
