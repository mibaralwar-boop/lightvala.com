<?php
declare(strict_types=1);
/**
 * Local throw-away site for browser tests of the unified login (NOT for any real host).
 *   php tests/http/local_ui_env.php <empty_dir> <out_accounts.json>   then:   php -S 127.0.0.1:8099 -t <empty_dir>/public_html
 * Copies public_html, creates a fresh MariaDB database (lh_ui_xxxx), writes app/config/config.php, migrates and seeds:
 *   firm-a (Admin, Manager, Driver, Labour), firm-b (Admin), one phone with the SAME password in firm-a and firm-b,
 *   and a platform operator. All passwords are random and written only to <out_accounts.json> (0600).
 */
if (PHP_SAPI !== 'cli' || $argc < 3) { fwrite(STDERR, "usage: php local_ui_env.php <empty_dir> <out.json>\n"); exit(2); }
[$dir, $out] = [rtrim($argv[1], '/'), $argv[2]];
$repo = dirname(__DIR__, 2);
if (is_dir("$dir/public_html")) { fwrite(STDERR, "refusing: $dir/public_html exists\n"); exit(2); }
exec('cp -a ' . escapeshellarg("$repo/public_html") . ' ' . escapeshellarg("$dir/public_html"), $_, $rc);
if ($rc) exit(1);
foreach (['config.php', 'installed.lock.php', 'setup_token.php'] as $f) @unlink("$dir/public_html/app/config/$f");
$db = 'lh_ui_' . bin2hex(random_bytes(3));
$pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'lh', getenv('LH_TEST_DB_PASS') ?: 'lhtest', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$cfg = ['APP_ENV' => 'staging', 'APP_KEY' => bin2hex(random_bytes(32)), 'APP_URL' => 'http://127.0.0.1:8099', 'DB_DRIVER' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306',
    'DB_NAME' => $db, 'DB_USER' => 'lh', 'DB_PASS' => getenv('LH_TEST_DB_PASS') ?: 'lhtest'];
file_put_contents("$dir/public_html/app/config/config.php", "<?php\nreturn " . var_export($cfg, true) . ";\n");
require "$dir/public_html/app/src/bootstrap.php";
use Lighthouse\Core\{Clock, Config, Db, Migrator, Util};
use Lighthouse\Modules\Setup;
Config::load("$dir/public_html/app/config/config.php");
(new Migrator(Db::get()))->applyPending();
$pw = fn() => 'Ui' . bin2hex(random_bytes(5)) . '7';
$A = Setup::createTenant('firm-a', 'रोशनी लाइट हाउस', 'Roshni Lights');
$B = Setup::createTenant('firm-b', 'दीपक डेकोरेशन', 'Deepak Decoration');
$acc = ['db' => $db];
$add = function (string $key, string $tid, string $phone, string $role, array $caps = []) use (&$acc, $pw) {
    $p = $pw(); Setup::addUser($tid, $phone, $key, $role, $caps, null, $p, false); $acc[$key] = ['phone' => $phone, 'password' => $p];
};
$add('adminA', $A, '9811000001', 'ADMIN');
$add('managerA', $A, '9811000002', 'MANAGER', ['events.manage', 'work.verify', 'attendance.assist', 'attendance.approve', 'stock.handoff', 'expense.submit', 'food.confirm', 'workers.propose', 'map.view']);
$add('driverA', $A, '9811000003', 'MANAGER', ['driver', 'transport', 'pickup', 'attendance.assist', 'stock.handoff', 'expense.submit']);
$add('adminB', $B, '9811000004', 'ADMIN');
$shared = $pw();
Setup::addUser($A, '9811000005', 'Shared A', 'MANAGER', ['sites.all'], null, $shared, false);
Setup::addUser($B, '9811000005', 'Shared B', 'ADMIN', [], null, $shared, false);
$acc['shared'] = ['phone' => '9811000005', 'password' => $shared];
$lp = '4' . random_int(10000, 99999);
$wid = Util::uuid();
Db::get()->insert('workers', ['id' => $wid, 'tenant_id' => $A, 'code' => 'W-001', 'name_hi' => 'मोहन', 'name_en' => 'Mohan', 'phone' => '9811000006', 'phone_type' => 'SMARTPHONE', 'category' => 'PERMANENT', 'photo_media_id' => null, 'status' => 'ACTIVE', 'created_by' => null, 'created_at' => Clock::nowSql()]);
Db::get()->insert('worker_rates', ['id' => Util::uuid(), 'tenant_id' => $A, 'worker_id' => $wid, 'rate_paise' => 80000, 'effective_from' => '2026-01-01', 'created_by' => null, 'created_at' => Clock::nowSql()]);
Setup::addUser($A, '9811000006', 'मोहन', 'LABOUR', [], $wid, $lp, false);
$acc['labourA'] = ['phone' => '9811000006', 'password' => $lp];
$op = $pw();
Db::get()->insert('platform_admins', ['id' => Util::uuid(), 'email' => 'ops@ui.test', 'password_hash' => password_hash($op, PASSWORD_DEFAULT), 'status' => 'ACTIVE', 'created_at' => Clock::nowSql()]);
$acc['operator'] = ['email' => 'ops@ui.test', 'password' => $op];
umask(077);
file_put_contents($out, json_encode($acc, JSON_PRETTY_PRINT));
echo "ready: $dir/public_html db=$db\n";
