<?php
declare(strict_types=1);
/**
 * Lighthouse backend test runner (no Composer / PHPUnit needed — runs the same on a laptop, CI or Hostinger SSH).
 *
 *   php tests/run.php --driver=mysql  [--host=127.0.0.1 --port=3306 --user=lh --pass=... ] [--filter=Name] [--json=results.json]
 *   php tests/run.php --driver=pgsql  [--port=5432 ...]
 *
 * Safety: the whole public_html tree is first COPIED into a temporary sandbox, and the tests load the app from that copy.
 * Tests therefore never write config, media, backups or lock files into the real application folder. The runner creates a
 * NEW database with a random name (lh_test_xxxx) and drops it at the end; it refuses to run against an existing database.
 */
$opt = getopt('', ['driver::', 'host::', 'port::', 'user::', 'pass::', 'filter::', 'json::', 'keep-db']);
$driver = $opt['driver'] ?? 'mysql';
if (!in_array($driver, ['mysql', 'pgsql'], true)) { fwrite(STDERR, "driver must be mysql or pgsql\n"); exit(2); }
$host = $opt['host'] ?? '127.0.0.1';
$port = (int)($opt['port'] ?? ($driver === 'mysql' ? 3306 : 5432));
$user = $opt['user'] ?? 'lh';
$pass = $opt['pass'] ?? (getenv('LH_TEST_DB_PASS') ?: 'lhtest');
$repo = dirname(__DIR__);

// ---------------------------------------------------------------- sandbox copy of public_html
$sandbox = sys_get_temp_dir() . '/lh_sandbox_' . bin2hex(random_bytes(4));
$copy = function (string $src, string $dst) use (&$copy): void {
    mkdir($dst, 0755, true);
    foreach (scandir($src) as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$src/$f") ? $copy("$src/$f", "$dst/$f") : copy("$src/$f", "$dst/$f");
    }
};
$copy($repo . '/public_html', $sandbox . '/public_html');
foreach (['config/config.php', 'config/installed.lock.php', 'config/setup_token.php'] as $f) @unlink("$sandbox/public_html/app/$f"); // never inherit real install state
putenv('LIGHTHOUSE_SANDBOX=' . $sandbox);
require $sandbox . '/public_html/app/src/bootstrap.php';
require __DIR__ . '/lib/TestCase.php';

use Lighthouse\Core\{Clock, Config, Db, Migrator};

// ---------------------------------------------------------------- fresh database
$dbName = 'lh_test_' . bin2hex(random_bytes(4));
$adminDsn = $driver === 'mysql' ? "mysql:host=$host;port=$port;charset=utf8mb4" : "pgsql:host=$host;port=$port;dbname=postgres";
$admin = new PDO($adminDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$exists = $driver === 'mysql'
    ? $admin->query("SELECT 1 FROM information_schema.schemata WHERE schema_name = " . $admin->quote($dbName))->fetchColumn()
    : $admin->query("SELECT 1 FROM pg_database WHERE datname = " . $admin->quote($dbName))->fetchColumn();
if ($exists) { fwrite(STDERR, "refusing: database $dbName exists\n"); exit(2); }
$admin->exec($driver === 'mysql' ? "CREATE DATABASE $dbName CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" : "CREATE DATABASE $dbName");
$serverVersion = (string)$admin->query($driver === 'mysql' ? 'SELECT VERSION()' : 'SHOW server_version')->fetchColumn();

$baseConfig = ['APP_ENV' => 'test', 'APP_KEY' => bin2hex(random_bytes(32)), 'APP_URL' => 'https://test.invalid', 'API_BASE_PATH' => '/api/v1',
    'DB_DRIVER' => $driver, 'DB_HOST' => $host, 'DB_PORT' => (string)$port, 'DB_NAME' => $dbName, 'DB_USER' => $user, 'DB_PASS' => $pass,
    'MEDIA_ROOT' => $sandbox . '/public_html/app/storage/media', 'BACKUP_ROOT' => $sandbox . '/public_html/app/storage/backups'];
$GLOBALS['LH_TEST_CONFIG'] = $baseConfig;
$GLOBALS['LH_TEST_ADMIN_PDO'] = $admin;
$GLOBALS['LH_TEST_SANDBOX'] = $sandbox;
function lh_test_config(array $over = []): void
{
    Config::load('/nonexistent');
    foreach ($over + $GLOBALS['LH_TEST_CONFIG'] as $k => $v) Config::set($k, (string)$v);
}
lh_test_config();
Db::setInstance(Db::fromConfig());
$t0 = microtime(true);
$applied = (new Migrator(Db::get()))->applyPending();
$migrateMs = (int)round((microtime(true) - $t0) * 1000);
$tables = (new Migrator(Db::get()))->tableCount();

function lh_wipe(): void
{
    $db = Db::get();
    $tables = array_reverse(\Lighthouse\Core\Backup::tables());
    $tables = array_values(array_filter($tables, fn($t) => $t !== 'schema_migrations'));
    if ($db->driver === 'mysql') {
        $db->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $t) $db->pdo->exec("DELETE FROM $t");
        $db->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } else {
        $db->pdo->exec('TRUNCATE ' . implode(', ', $tables) . ' RESTART IDENTITY CASCADE');
    }
}

// ---------------------------------------------------------------- discover + run
TestCase::$driver = $driver;
$files = glob(__DIR__ . '/*Test.php'); sort($files);
foreach ($files as $f) require $f;
$results = [];
$filter = $opt['filter'] ?? null;
foreach (get_declared_classes() as $cls) {
    if (!is_subclass_of($cls, TestCase::class)) continue;
    foreach (get_class_methods($cls) as $m) {
        if (!str_starts_with($m, 'test')) continue;
        $name = "$cls::$m";
        if ($filter && !str_contains($name, $filter)) continue;
        lh_test_config();
        Db::setInstance(Db::fromConfig());
        lh_wipe();
        \Lighthouse\Modules\Labour::resetCache();
        Clock::freeze('2026-11-10T05:00:00Z'); // 10:30 IST, inside the default DAY shift
        \Lighthouse\Core\Protection::$fetcher = null;
        $t = microtime(true);
        try {
            $obj = new $cls(); $obj->setUp(); $obj->$m();
            $results[] = ['test' => $name, 'status' => 'PASS', 'ms' => (int)round((microtime(true) - $t) * 1000)];
            echo "  PASS  $name\n";
        } catch (SkipTest $e) {
            $results[] = ['test' => $name, 'status' => 'SKIP', 'reason' => $e->getMessage()];
            echo "  SKIP  $name — {$e->getMessage()}\n";
        } catch (\Throwable $e) {
            $where = basename($e->getFile()) . ':' . $e->getLine();
            foreach ($e->getTrace() as $fr) { if (isset($fr['file']) && str_ends_with($fr['file'], 'Test.php')) { $where = basename($fr['file']) . ':' . $fr['line']; break; } }
            $results[] = ['test' => $name, 'status' => 'FAIL', 'error' => get_class($e) . ': ' . $e->getMessage(), 'at' => $where];
            echo "  FAIL  $name\n        " . get_class($e) . ': ' . $e->getMessage() . " ($where)\n";
        }
    }
}
Clock::freeze(null);

// ---------------------------------------------------------------- teardown + report
Db::setInstance(null);
if (!isset($opt['keep-db'])) {
    if ($driver === 'pgsql') $admin->exec("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '$dbName' AND pid <> pg_backend_pid()");
    $admin->exec("DROP DATABASE $dbName");
}
$rm = function (string $d) use (&$rm): void { foreach (array_diff(scandir($d), ['.', '..']) as $f) is_dir("$d/$f") && !is_link("$d/$f") ? $rm("$d/$f") : unlink("$d/$f"); rmdir($d); };
$rm($sandbox);
$count = array_count_values(array_column($results, 'status')) + ['PASS' => 0, 'FAIL' => 0, 'SKIP' => 0];
$summary = ['driver' => $driver, 'server_version' => $serverVersion, 'php' => PHP_VERSION, 'migrations_applied' => $applied, 'tables' => $tables, 'migrate_ms' => $migrateMs,
    'total' => count($results), 'pass' => $count['PASS'], 'fail' => $count['FAIL'], 'skip' => $count['SKIP'], 'ran_at' => gmdate('c'), 'results' => $results];
if (isset($opt['json'])) file_put_contents($opt['json'], json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
printf("\n%s %s · PHP %s · %d tables · %d tests: %d pass, %d fail, %d skip\n", $driver, $serverVersion, PHP_VERSION, $tables, count($results), $count['PASS'], $count['FAIL'], $count['SKIP']);
exit($count['FAIL'] > 0 ? 1 : 0);
