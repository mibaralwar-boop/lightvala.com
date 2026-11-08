<?php
declare(strict_types=1);
// Encrypted logical backup to app/storage/backups/<UTC timestamp>_<category>_<random>/ (random suffix = unguessable path).
// Categories have INDEPENDENT retention (config.php: BACKUP_KEEP_SCHEDULED=14, BACKUP_KEEP_MANUAL=5, BACKUP_KEEP_PREUPGRADE=5):
// a manual or pre-upgrade backup can never push a scheduled one out. Backups made before v0.6 (legacy) are never auto-deleted.
// Every new backup is verified after writing, recorded (backup_runs), optionally copied offsite, and a failure alerts Admins.
// Refuses to write if the last private-folder protection check failed (backups must never be downloadable).
//   php bin/backup.php                    scheduled backup (Hostinger cron, daily)
//   php bin/backup.php --manual           manual backup (own retention)
//   php bin/backup.php --force-local DIR  offline copy only (skips the protection gate; never on the live host)
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Backup, BackupService, Config, Db};
use Lighthouse\Modules\Cron;
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
Config::load();
$force = in_array('--force-local', $argv, true);
$category = in_array('--manual', $argv, true) ? 'manual' : 'scheduled';
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
if (!$force && !Cron::protectionOk()) {
    fwrite(STDERR, "REFUSED: private-folder protection not confirmed (see Admin → Settings → Security check).\n");
    BackupService::alert('BACKUP_FAILED', 'backup:refused:' . gmdate('Y-m-d'), ['category' => $category, 'error' => 'refused: private-folder protection not confirmed']);
    exit(2);
}
$r = BackupService::run($category, $args[0] ?? null, !isset($args[0]));
if ($r['status'] !== 'OK') { fwrite(STDERR, 'BACKUP FAILED: ' . $r['error'] . "\n"); exit(1); }
echo "backup ok (encrypted, verified): {$r['name']} category={$category} tables={$r['tables']} rows={$r['rows']}", $r['offsite'] ? ' offsite=' . $r['offsite']['status'] : '', "\n";
foreach ($r['pruned'] as $old) echo "pruned $old\n";
