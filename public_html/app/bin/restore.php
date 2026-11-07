<?php
declare(strict_types=1);
// Restore an encrypted backup into the database configured in config.php (or LIGHTHOUSE_CONFIG).
//   php bin/restore.php --verify <backup_dir>    check key, checksums and row counts only (no database needed)
//   php bin/restore.php <backup_dir>             target must be EMPTY and already at the backup's schema version
//   php bin/restore.php --migrate <backup_dir>   target must be a NEW EMPTY database: rebuilds the schema at exactly
//                                                 the backup's version, then restores (= rollback after an upgrade)
//   --allow-plain                                 also accept a legacy unencrypted v0.2.0 backup
// Always rehearse on a staging database first. Restore never overwrites existing data.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';
use Lighthouse\Core\{Backup, Config, Db, Migrator};
Config::load();
$flags = array_filter(array_slice($argv, 1), fn($a) => str_starts_with($a, '--'));
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
if (!isset($args[0])) { fwrite(STDERR, "usage: php bin/restore.php [--verify|--migrate] [--allow-plain] <backup_dir>\n"); exit(1); }
$dir = rtrim($args[0], '/');
$plain = in_array('--allow-plain', $flags, true);
try {
    if (in_array('--verify', $flags, true)) {
        $v = Backup::verify($dir, null, $plain);
        echo 'verify ok: encrypted=', $v['encrypted'] ? 'yes' : 'NO', ' tables=', $v['tables'], ' rows=', $v['rows'], ' schema=', implode(',', $v['schema_versions'] ?? ['?']), "\n";
        exit(0);
    }
    $db = Db::get();
    if (in_array('--migrate', $flags, true)) {
        $m = Backup::manifest($dir, null, $plain);
        if (empty($m['schema_versions'])) throw new RuntimeException('backup has no schema version list (legacy); migrate the target manually first');
        $mig = new Migrator($db);
        if ($mig->status()['state'] !== 'EMPTY') throw new RuntimeException('--migrate needs a NEW EMPTY database');
        $applied = $mig->applyPending(end($m['schema_versions']));
        echo 'schema rebuilt: ', implode(', ', $applied), "\n";
    }
    $c = Backup::restore($db, $dir, null, $plain);
    echo 'restore ok: tables=', count($c), ' rows=', array_sum($c), "\n";
} catch (\Throwable $e) {
    fwrite(STDERR, 'RESTORE FAILED (target left unchanged): ' . $e->getMessage() . "\n");
    exit(1);
}
