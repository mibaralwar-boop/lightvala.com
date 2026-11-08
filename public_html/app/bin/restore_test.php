<?php
declare(strict_types=1);
// Restore test (CLI only): restores a backup into the ISOLATED restore-test database (RESTORE_TEST_DB_* in config.php),
// checks row counts, ledger balance, firm integrity and Admin logins, then wipes the test database again.
//   php bin/restore_test.php [backup_name]     default: newest complete backup.   Exit 0 = PASSED, 2 = FAILED, 3 = not configured
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Config, RestoreTest};
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
Config::load();
$r = RestoreTest::run($argv[1] ?? null);
echo json_encode(array_intersect_key($r, array_flip(['status', 'backup', 'tables', 'rows', 'duration_ms', 'error', 'checks'])), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\nRESULT: {$r['status']}\n";
exit(match ($r['status']) { 'PASSED' => 0, 'SKIPPED' => 3, default => 2 });
