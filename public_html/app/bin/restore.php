<?php
declare(strict_types=1);
// php bin/restore.php <backup_dir>   — restores into the configured (EMPTY, migrated) database. Use a staging DB first.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Backup, Config, Db};
Config::load();
if (!isset($argv[1])) { fwrite(STDERR, "usage: php bin/restore.php <backup_dir>\n"); exit(1); }
$c = Backup::restore(Db::get(), $argv[1]);
echo 'restore ok: rows=', array_sum($c), "\n";
