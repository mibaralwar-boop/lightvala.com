<?php
declare(strict_types=1);
// Encrypted logical backup to app/storage/backups/<UTC timestamp>_<random>/ (random suffix = unguessable path).
// Keeps the newest 7 scheduled and the newest 3 pre-upgrade backups. Every new backup is verified after writing.
// Hostinger cron (daily): /usr/bin/php /home/<user>/public_html/app/bin/backup.php
// Refuses to write if the last private-folder protection check failed (backups must never be downloadable).
//   php bin/backup.php                  scheduled backup
//   php bin/backup.php --force-local DIR  offline copy only (skips the protection gate; never on the live host)
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Backup, Config, Db};
use Lighthouse\Modules\Cron;
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
Config::load();
$force = in_array('--force-local', $argv, true);
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
if (!$force && !Cron::protectionOk()) { fwrite(STDERR, "REFUSED: private-folder protection not confirmed (see Admin → Settings → Security check).\n"); exit(2); }
try {
    $dir = $args[0] ?? Backup::newDir('scheduled');
    $m = Backup::dump(Db::get(), $dir, 'scheduled');
    $v = Backup::verify($dir);
    echo 'backup ok (encrypted, verified): ', basename($dir), ' tables=', $v['tables'], ' rows=', $v['rows'], "\n";
    if (!isset($args[0])) foreach (Backup::prune() as $old) echo "pruned $old\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'BACKUP FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
