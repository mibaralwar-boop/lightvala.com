<?php
declare(strict_types=1);
// CLI (optional, if you ever have SSH): php app/bin/migrate.php status | up UPGRADE
// "up" requires the confirmation word and writes + verifies an encrypted pre-upgrade backup first (see Core/Upgrade).
// Without SSH use https://<domain>/install/?action=upgrade (platform operator login).
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Config, Db, Migrator, Upgrade};
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
Config::load();
$db = Db::get();
$st = (new Migrator($db))->status();
echo "state: {$st['state']}\napplied: " . implode(', ', $st['applied']) . "\npending: " . implode(', ', array_column($st['pending'], 'version')) . "\n";
foreach ($st['problems'] as $p) echo "PROBLEM: $p\n";
if (($argv[1] ?? 'status') === 'up') {
    try {
        $r = Upgrade::run($db, (string)($argv[2] ?? ''), 'cli:' . get_current_user(), in_array('--force-local', $argv, true));
        echo 'pre-upgrade backup: ', $r['backup'] ?? '-', "\n";
        foreach ($r['applied'] as $v) echo "applied $v\n";
    } catch (\Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
}
