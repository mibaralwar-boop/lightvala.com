<?php
declare(strict_types=1);
// CLI (optional, if you ever have SSH): php app/bin/migrate.php status|up
// Without SSH use https://<domain>/install/?action=upgrade (platform operator login).
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Config, Db, Migrator};
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
Config::load();
$m = new Migrator(Db::get());
$st = $m->status();
echo "state: {$st['state']}\napplied: " . implode(', ', $st['applied']) . "\npending: " . implode(', ', array_column($st['pending'], 'version')) . "\n";
foreach ($st['problems'] as $p) echo "PROBLEM: $p\n";
if (($argv[1] ?? 'status') === 'up') { foreach ($m->applyPending() as $v) echo "applied $v\n"; }
