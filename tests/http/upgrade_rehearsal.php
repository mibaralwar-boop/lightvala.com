<?php
declare(strict_types=1);
/**
 * File Manager upgrade + rollback REHEARSAL on a real Apache 2.4 + mod_php + MariaDB copy (throw-away; never a real host).
 *
 *   php tests/http/upgrade_rehearsal.php --docroot=/var/www/lhup/public_html --base=https://lh.test \
 *        --old-zip=ROLLBACK_v0.6.0.zip --new-zip=LIGHTVALA_PRODUCTION_DEPLOY_ONLY_v0.7.0.zip [--json=out.json]
 *
 * 1. "production as it is now": extract the OLD code ZIP, write a private config + install lock, migrate a fresh database,
 *    seed synthetic business data through the real API (firm, labour, attendance+wage, advance, payment, stock, expense),
 *    and drop fake runtime files into app/config, app/storage/{backups,media,logs,releases} (stand-ins for real ones).
 * 2. Fingerprint: every table's row count + content checksum, plus SHA-256 of every runtime/config file.
 * 3. Extract the NEW ZIP over it exactly like File Manager ("overwrite existing files", nothing deleted).
 * 4. Verify: health ok + upgrade_pending false, same schema, identical data fingerprint, runtime/config files untouched,
 *    private paths 403, login + money/stock reads work, release.json = new version (via Admin system API).
 * 5. ROLLBACK: extract the OLD ZIP over it again → same checks with the old version.
 */
$o = getopt('', ['docroot:', 'base:', 'old-zip:', 'new-zip:', 'json::']);
$docroot = rtrim($o['docroot'] ?? '', '/'); $base = rtrim($o['base'] ?? 'https://lh.test', '/');
if ($docroot === '' || !isset($o['old-zip'], $o['new-zip'])) { fwrite(STDERR, "usage: see header\n"); exit(2); }
$results = []; $fail = 0;
function check(string $n, bool $ok, string $d = ''): void { global $results, $fail; $results[] = ['check' => $n, 'status' => $ok ? 'PASS' : 'FAIL', 'detail' => $d]; if (!$ok) $fail++; printf("  %s  %s%s\n", $ok ? 'PASS' : 'FAIL', $n, $d !== '' ? "  ($d)" : ''); }
function http(string $m, string $url, ?array $json = null, array $h = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_NOPROXY => '*', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $m]);
    if ($json !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json)); $h[] = 'Content-Type: application/json'; }
    if ($m === 'POST') $h[] = 'Idempotency-Key: rh-' . bin2hex(random_bytes(6));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    $b = (string)curl_exec($ch); $s = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return ['status' => $s, 'body' => $b, 'json' => json_decode($b, true)];
}
function extractOver(string $zip, string $dir): int
{
    $z = new ZipArchive(); if ($z->open($zip) !== true) throw new RuntimeException("cannot open $zip");
    $n = 0;
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = $z->getNameIndex($i);
        if (str_contains($name, '..') || str_starts_with($name, '/')) throw new RuntimeException("unsafe $name");
        $dest = "$dir/$name";
        if (str_ends_with($name, '/')) { if (!is_dir($dest)) mkdir($dest, 0755, true); continue; }
        if (!is_dir(dirname($dest))) mkdir(dirname($dest), 0755, true);
        file_put_contents($dest, $z->getFromIndex($i)); $n++; // overwrite, never delete (like hPanel File Manager)
    }
    $z->close(); return $n;
}
function treeHashes(string $dir, array $sub): array
{
    $out = [];
    foreach ($sub as $s) {
        if (!is_dir("$dir/$s")) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$dir/$s", FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) if ($f->isFile() && !in_array($f->getFilename(), ['.htaccess', 'index.html'], true)) $out[substr($f->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $f->getPathname());
    }
    ksort($out); return $out;
}
$pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'lh', getenv('LH_TEST_DB_PASS') ?: 'lhtest', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function fingerprint(PDO $pdo, string $db, array $dropCols = []): array
{
    $fp = [];
    foreach ($pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = " . $pdo->quote($db) . " ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (in_array($t, ['rate_limits', 'sessions', 'audit_log', 'cron_runs', 'notifications', 'outbox_events'], true)) { $fp[$t] = 'volatile'; continue; } // touched by any login/read
        $rows = $pdo->query("SELECT * FROM `$db`.`$t`")->fetchAll(PDO::FETCH_ASSOC);
        if (isset($dropCols[$t])) $rows = array_map(fn($r) => array_diff_key($r, array_flip($dropCols[$t])), $rows); // compare only the columns the old schema had
        usort($rows, fn($a, $b) => strcmp(json_encode($a), json_encode($b)));
        $fp[$t] = count($rows) . ':' . hash('sha256', json_encode($rows));
    }
    return $fp;
}

// ---------------------------------------------------------------- 1. production "as it is now" (old code)
if (is_dir($docroot) && count(scandir($docroot)) > 2) { fwrite(STDERR, "refusing: $docroot not empty\n"); exit(2); }
@mkdir($docroot, 0755, true);
$nOld = extractOver($o['old-zip'], $docroot);
$db = 'lh_up_' . bin2hex(random_bytes(3));
$pdo->exec("CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$cfg = ['APP_ENV' => 'production', 'APP_KEY' => bin2hex(random_bytes(32)), 'APP_URL' => $base, 'API_BASE_PATH' => '/api/v1', 'DB_DRIVER' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
    'DB_NAME' => $db, 'DB_USER' => 'lh', 'DB_PASS' => getenv('LH_TEST_DB_PASS') ?: 'lhtest'];
file_put_contents("$docroot/app/config/config.php", "<?php\nreturn " . var_export($cfg, true) . ";\n"); chmod("$docroot/app/config/config.php", 0640);
require "$docroot/app/src/bootstrap.php";
\Lighthouse\Core\Config::load("$docroot/app/config/config.php");
(new \Lighthouse\Core\Migrator(\Lighthouse\Core\Db::get()))->applyPending();
\Lighthouse\Core\Db::get()->insert('install_state', ['id' => 1, 'installed_at' => gmdate('Y-m-d H:i:s'), 'installed_by' => 'rehearsal@test.invalid', 'protection_check_json' => '{"overall":"PASS"}', 'last_protection_ok_at' => gmdate('Y-m-d H:i:s'), 'last_protection_fail_at' => null]);
file_put_contents("$docroot/app/config/installed.lock.php", "<?php // installed\n");
$adminPw = 'Rh' . bin2hex(random_bytes(5)) . '9'; $adminPhone = '9' . random_int(100000000, 999999999);
$tid = \Lighthouse\Modules\Setup::createTenant('rehearsal', 'रिहर्सल फर्म', 'Rehearsal Firm');
\Lighthouse\Modules\Setup::addUser($tid, $adminPhone, 'Admin', 'ADMIN', [], null, $adminPw, false);
// fake runtime state (stand-ins for real backups/media/logs) that an upload must never touch
@mkdir("$docroot/app/storage/backups/20261108_000000_fake", 0700, true); file_put_contents("$docroot/app/storage/backups/20261108_000000_fake/users.ndjson.gz.enc", random_bytes(256));
@mkdir("$docroot/app/storage/media/t1", 0700, true); file_put_contents("$docroot/app/storage/media/t1/photo.jpg", random_bytes(512));
@mkdir("$docroot/app/storage/logs", 0700, true); file_put_contents("$docroot/app/storage/logs/release_x.json", '{"x":1}');
@mkdir("$docroot/app/storage/releases", 0700, true); file_put_contents("$docroot/app/storage/releases/last_result.json", '{"status":"SUCCEEDED"}');
file_put_contents("$docroot/app/config/config.extra.php", "<?php return ['BACKUP_RETENTION_DAILY' => '7'];\n");
// leftovers seen on the real host (older full-repo uploads): Flutter source, docs, tests, a nested public_html copy
foreach (['mobile/lib/main.dart' => 'void main() {}', 'docs/v0.7.0/report.html' => '<p>internal</p>', 'tests/run.php' => '<?php echo "x";', 'design/a.png' => 'png', 'tools/x.py' => 'print(1)',
          'public_html/.htaccess' => "RewriteEngine On\n", 'public_html/index.html' => '<p>old copy</p>', 'public_html/app/migrations/001_core_schema.sql' => 'CREATE TABLE x (id INT);', 'README.md' => '# repo'] as $f => $c) {
    @mkdir(dirname("$docroot/$f"), 0755, true); file_put_contents("$docroot/$f", $c);
}
exec('chown -R www-data:www-data ' . escapeshellarg(dirname($docroot)));
echo "old code: $nOld files, db $db\n";
$login = fn() => http('POST', "$base/api/v1/auth/login", ['phone' => $adminPhone, 'secret' => $adminPw, 'client' => 'web']);
$r = $login(); $tok = $r['json']['data']['token'] ?? null;
check('old: admin web login', $r['status'] === 200 && $tok !== null, (string)$r['status']);
$A = ['Authorization: Bearer ' . $tok];
$w = http('POST', "$base/api/v1/workers", ['name_hi' => 'राम', 'phone' => '8' . random_int(100000000, 999999999), 'rate_paise' => 80000, 'rate_from' => '2026-01-01'], $A)['json']['data']['worker']['id'] ?? null;
$venue = http('POST', "$base/api/v1/venues", ['name_hi' => 'रॉयल गार्डन', 'name_en' => 'Royal Garden', 'lat' => 27.55, 'lng' => 76.63, 'radius_m' => 200], $A)['json']['data']['venue']['id'] ?? null;
$ev = http('POST', "$base/api/v1/events", ['title' => 'Sharma Wedding', 'start_date' => '2026-11-10', 'end_date' => '2026-11-12'], $A)['json']['data']['event']['id'] ?? null;
$site = http('POST', "$base/api/v1/sites", ['event_id' => $ev, 'venue_id' => $venue, 'starts_at' => '2026-11-10T02:00:00Z', 'ends_at' => '2026-11-11T18:00:00Z'], $A)['json']['data']['site']['id'] ?? null;
http('POST', "$base/api/v1/assignments", ['worker_id' => $w, 'event_site_id' => $site, 'shift_kind' => 'DAY', 'business_date' => '2026-11-10'], $A);
$att = http('POST', "$base/api/v1/attendance/assisted", ['worker_id' => $w, 'event_site_id' => $site, 'verified_by' => 'KNOWN_PERSONALLY', 'shift_kind' => 'DAY', 'business_date' => '2026-11-10'], $A)['json']['data']['attendance'] ?? null;
if ($att) http('POST', "$base/api/v1/attendance/{$att['id']}/decide", ['decision' => 'approve', 'version' => $att['version'], 'payable_fraction' => 1.0], $A);
http('POST', "$base/api/v1/advances/pay", ['worker_id' => $w, 'amount_paise' => 20000, 'pay_account' => 'CASH'], $A);
http('POST', "$base/api/v1/payroll/settle", ['worker_id' => $w, 'pay_paise' => 30000, 'pay_account' => 'UPI'], $A);
$item = http('POST', "$base/api/v1/items", ['sku' => 'PAR64', 'name_hi' => 'पार लाइट', 'category' => 'PAR', 'unit' => 'pcs'], $A)['json']['data']['item']['id'] ?? null;
http('POST', "$base/api/v1/stock/movements", ['kind' => 'STOCK_IN', 'item_id' => $item, 'qty' => 30, 'to' => ['kind' => 'WAREHOUSE']], $A);
$bal = http('GET', "$base/api/v1/workers/$w/ledger", null, $A)['json']['data']['balance'] ?? [];
check('old: seeded wage, advance, payment, stock through the real API', ($bal['gross_earned_paise'] ?? 0) === 80000 && ($bal['pending_wages_paise'] ?? -1) === 50000, json_encode(array_intersect_key($bal, array_flip(['gross_earned_paise', 'pending_wages_paise', 'advance_outstanding_paise']))));
$fp0 = fingerprint($pdo, $db); $rt0 = treeHashes($docroot, ['app/config', 'app/storage']);
$tb0 = http('GET', "$base/api/v1/finance/trial-balance", null, $A)['json']['data'] ?? [];

$verify = function (string $label, string $expectVersion) use ($base, $login, $pdo, $db, $docroot, &$fp0, &$rt0, $tb0, $w) {
    $h = http('GET', "$base/api/v1/health");
    check("$label: health ok, upgrade_pending false", $h['status'] === 200 && ($h['json']['data']['upgrade_pending'] ?? true) === false, $h['body']);
    $r = $login(); $tok = $r['json']['data']['token'] ?? null; $A = ['Authorization: Bearer ' . $tok];
    check("$label: admin login still works (same password, same account)", $r['status'] === 200 && $tok !== null);
    $sys = http('GET', "$base/api/v1/admin/system", null, $A)['json']['data'] ?? [];
    $ver = $sys['app_version'] ?? 'unknown';
    check("$label: running version is $expectVersion", str_contains((string)$ver, $expectVersion), (string)$ver);
    $tb = http('GET', "$base/api/v1/finance/trial-balance", null, $A)['json']['data'] ?? [];
    check("$label: trial balance identical and balanced", ($tb['balanced'] ?? false) === true && ($tb['total_dr'] ?? null) === ($tb0['total_dr'] ?? 'x'));
    $bal = http('GET', "$base/api/v1/workers/$w/ledger", null, $A)['json']['data']['balance'] ?? [];
    check("$label: worker balance unchanged", ($bal['pending_wages_paise'] ?? -1) === 50000 && ($bal['advance_outstanding_paise'] ?? -1) === 20000);
    $fp = fingerprint($pdo, $db);
    $diff = array_keys(array_filter($fp, fn($v, $k) => ($fp0[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
    check("$label: every business table identical (row count + content hash, " . count($fp) . ' tables)', $diff === [], implode(',', $diff));
    $rt = treeHashes($docroot, ['app/config', 'app/storage']);
    check("$label: config + runtime storage files untouched (" . count($rt) . ' files)', $rt === $rt0, json_encode(array_keys(array_diff_assoc($rt, $rt0) + array_diff_assoc($rt0, $rt))));
    foreach (['/app/config/config.php', '/app/config/config.extra.php', '/app/config/installed.lock.php', '/app/release.json', '/app/storage/backups/20261108_000000_fake/users.ndjson.gz.enc',
                 '/app/storage/media/t1/photo.jpg', '/app/storage/logs/release_x.json', '/app/src/App.php', '/app/migrations/005_backup_tracking.sql', '/app/bin/release.php', '/.htaccess'] as $p) {
        $x = http('GET', $base . $p);
        check("$label: $p is not downloadable", in_array($x['status'], [403, 404], true) && !str_contains($x['body'], 'DB_PASS') && !str_contains($x['body'], '<?php'), (string)$x['status']);
    }
    $idx = http('GET', "$base/");
    check("$label: homepage + versioned assets served", $idx['status'] === 200 && preg_match('#/app\.js\?v=[0-9a-f]{12}#', $idx['body']) === 1);
};

// ---------------------------------------------------------------- 3+4. upgrade by File-Manager-style extraction
$nNew = extractOver($o['new-zip'], $docroot); exec('chown -R www-data:www-data ' . escapeshellarg(dirname($docroot)));
echo "\nUPGRADE: extracted $nNew files over the live copy\n";
$z = new ZipArchive(); $z->open($o['new-zip']); $newVer = json_decode($z->getFromName('app/release.json'), true)['version']; $z->close();
$z = new ZipArchive(); $z->open($o['old-zip']); $oldVer = json_decode($z->getFromName('app/release.json'), true)['version']; $z->close();
// v0.7.5: a release that ships a NEW migration. Uploading the files alone must not run new code on the old schema:
// the API answers 503 "upgrade_pending" (Hindi) and no data changes; then the protected runner (what Hostinger cron runs:
// lock -> encrypted backup + verify -> migrate -> health) upgrades the database exactly once.
$h0 = http('GET', "$base/api/v1/health");
if (($h0['json']['data']['upgrade_pending'] ?? false) === true) {
    $l = $login(); $LA = ['Authorization: Bearer ' . ($l['json']['data']['token'] ?? '')];
    check('after upload: Admin can still log in and is told an upgrade is pending (login never migrates)', $l['status'] === 200 && ($l['json']['data']['db_upgrade']['pending'] ?? false) === true, (string)$l['status']);
    $sy = http('GET', "$base/api/v1/admin/system", null, $LA);
    check('after upload: Admin System page lists 006_labour_360 as pending', $sy['status'] === 200 && in_array('006_labour_360', $sy['json']['data']['pending'] ?? [], true), (string)$sy['status']);
    $ov = http('GET', "$base/api/v1/admin/overview", null, $LA);
    check('after upload: business API refuses with 503 upgrade_pending (Hindi) until the DB upgrade runs', $ov['status'] === 503 && ($ov['json']['error']['code'] ?? '') === 'upgrade_pending' && str_contains((string)($ov['json']['error']['message_hi'] ?? ''), 'अपडेट'), $ov['body']);
    $fpUp = fingerprint($pdo, $db);
    check('after upload, before upgrade: database untouched', $fpUp === $fp0);
    exec('cd ' . escapeshellarg($docroot) . ' && runuser -u www-data -- php app/bin/release.php run 2>&1', $outRun, $rcRun);
    $runTxt = implode("\n", $outRun);
    check('protected release runner: SUCCEEDED (lock, encrypted backup verified, migrations, health)', $rcRun === 0 && str_contains($runTxt, 'RESULT: SUCCEEDED') && str_contains($runTxt, '"applied": [') && str_contains($runTxt, '006_labour_360'), implode(' ', array_slice($outRun, -3)));
    check('pre-upgrade encrypted backup written', (bool)glob("$docroot/app/storage/backups/*_preupgrade_*", GLOB_ONLYDIR));
    $after = fingerprint($pdo, $db, ['earnings' => ['rate_source']]); // 006 adds one NULL column to earnings
    $runnerTables = ['schema_migrations', 'schema_release_runs', 'schema_migration_log', 'backup_runs', 'backup_restore_tests', 'install_state'];
    $changed = array_keys(array_filter($fp0, fn($v, $k) => !in_array($k, $runnerTables, true) && ($after[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
    check('upgrade kept every existing business table identical (row count + content hash)', $changed === [], implode(',', $changed));
    $added = array_diff(array_keys($after), array_keys($fp0));
    check('upgrade only ADDED tables (' . implode(',', $added) . '), all empty', $added !== [] && !array_filter($added, fn($t) => !str_starts_with((string)$after[$t], '0:')));
    exec('cd ' . escapeshellarg($docroot) . ' && runuser -u www-data -- php app/bin/release.php run 2>&1', $out2, $rc2);
    check('runner again = NOOP (migration applied exactly once)', $rc2 === 0 && str_contains(implode("\n", $out2), 'RESULT: NOOP'), (string)end($out2));
    $fp0 = fingerprint($pdo, $db); $rt0 = treeHashes($docroot, ['app/config', 'app/storage']); // new baseline (runner logs + backup are new runtime files)
}
$verify('after upgrade', $newVer);
foreach (['/mobile/lib/main.dart', '/docs/v0.7.0/report.html', '/tests/run.php', '/design/a.png', '/tools/x.py', '/public_html/index.html', '/public_html/app/migrations/001_core_schema.sql', '/README.md'] as $p) {
    $x = http('GET', $base . $p);
    check("after upgrade: leftover $p is not served", in_array($x['status'], [403, 404], true), (string)$x['status']);
}
if (($h0['json']['data']['upgrade_pending'] ?? false) === true) {
    $r = $login(); $A = ['Authorization: Bearer ' . ($r['json']['data']['token'] ?? '')];
    $ls = http('GET', "$base/api/v1/admin/labour-settings", null, $A);
    $rt = http('POST', "$base/api/v1/workers/$w/rate", ['rate_paise' => 60000, 'effective_from' => '2026-11-11', 'shift_kind' => 'NIGHT'], $A);
    $bal = http('GET', "$base/api/v1/workers/$w/ledger", null, $A)['json']['data']['balance'] ?? [];
    check('after upgrade: Labour 360 live (settings + Night rate) and old wage NOT re-priced', $ls['status'] === 200 && $rt['status'] === 200 && ($bal['gross_earned_paise'] ?? 0) === 80000, "$ls[status]/$rt[status]");
    $fp0 = fingerprint($pdo, $db);
}
// new behaviour actually live: Hindi-digit PIN equals ASCII PIN (v0.7.0)
$r = $login(); $A = ['Authorization: Bearer ' . ($r['json']['data']['token'] ?? '')];
$lp = '8' . random_int(100000000, 999999999);
$mk = http('POST', "$base/api/v1/workers", ['name_hi' => 'श्याम', 'phone' => $lp, 'rate_paise' => 70000, 'rate_from' => '2026-01-01', 'create_login' => 1, 'pin' => '472918'], $A);
$hd = http('POST', "$base/api/v1/auth/login", ['phone' => $lp, 'secret' => '४७२९१८', 'client' => 'web']);
check('after upgrade: new code active (Hindi-digit PIN accepted)', $mk['status'] === 200 && $hd['status'] === 200, "$mk[status]/$hd[status]");
$fp0 = fingerprint($pdo, $db); $rt0 = treeHashes($docroot, ['app/config', 'app/storage']); // new baseline incl. the extra worker

// ---------------------------------------------------------------- 5. rollback to the old code
$nBack = extractOver($o['old-zip'], $docroot); exec('chown -R www-data:www-data ' . escapeshellarg(dirname($docroot)));
echo "\nROLLBACK: extracted $nBack old files over it\n";
$verify('after rollback', $oldVer);
$pdo->exec("DROP DATABASE $db");
echo "\nUpgrade rehearsal: " . count($results) . " checks, " . (count($results) - $fail) . " pass, $fail fail\n";
if (isset($o['json'])) file_put_contents($o['json'], json_encode(['old' => $oldVer, 'new' => $newVer, 'results' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
exit($fail ? 1 : 0);
