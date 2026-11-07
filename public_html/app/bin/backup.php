<?php
declare(strict_types=1);
// Logical backup to app/storage/backups/<UTC timestamp>_<random>/ (random suffix = unguessable path). Keeps the newest 7.
// Hostinger cron (daily): /usr/bin/php /home/<user>/public_html/app/bin/backup.php
// Refuses to write if the last private-folder protection check failed (backups must never be downloadable).
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Backup, Config, Db};
use Lighthouse\Modules\Cron;
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
Config::load();
if (!Cron::protectionOk() && !in_array('--force-local', $argv, true)) { fwrite(STDERR, "REFUSED: private-folder protection not confirmed (see Admin → Settings → Security check).\n"); exit(2); }
$root = dirname(__DIR__) . '/storage/backups';
$dir = $argv[1] ?? $root . '/' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(8));
if (str_starts_with($dir, '--')) $dir = $root . '/' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(8));
$m = Backup::dump(Db::get(), $dir);
echo 'backup ok: ', basename($dir), ' tables=', count($m['tables']), ' rows=', array_sum(array_column($m['tables'], 'rows')), "\n";
$all = glob($root . '/2*', GLOB_ONLYDIR) ?: []; sort($all);
foreach (array_slice($all, 0, max(0, count($all) - 7)) as $old) { array_map('unlink', glob("$old/*")); rmdir($old); }
