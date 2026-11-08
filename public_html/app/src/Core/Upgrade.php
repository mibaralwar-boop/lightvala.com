<?php
declare(strict_types=1);
namespace Lighthouse\Core;

use Lighthouse\Modules\Cron;

/**
 * Safe database upgrade (web: /install/?action=upgrade for the platform operator; CLI: bin/migrate.php up).
 *
 *  1. The operator must type the word UPGRADE (no one-click upgrades).
 *  2. Refused while there are migration problems (modified/destructive files) or while private-file protection is not
 *     confirmed (a backup must never be written where it could be downloaded).
 *  3. An ENCRYPTED pre-upgrade backup is written and then VERIFIED (decrypt + checksums + row counts) before any
 *     migration runs. If that fails, nothing is migrated.
 *  4. Migrations run forward-only (PostgreSQL: one transaction per migration; MariaDB: see Migrator::applyPending).
 *  5. Start, success and failure are written to the audit log with the backup name.
 *
 * Rollback = restore the pre-upgrade backup into a NEW empty database at its exact schema version
 * (bin/restore.php --migrate <dir>), then point config.php at it and re-upload the previous release ZIP.
 */
final class Upgrade
{
    public const CONFIRM_WORD = 'UPGRADE';

    public static function plan(Db $db): array
    {
        $st = (new Migrator($db))->status();
        return ['applied' => $st['applied'], 'pending' => array_column($st['pending'], 'version'), 'problems' => $st['problems'], 'protection_ok' => Cron::protectionOk()];
    }

    /** @param bool $skipProtection only for the CLI with --force-local (no HTTP exposure possible on an offline copy) */
    public static function run(Db $db, string $confirm, string $actor, bool $skipProtection = false): array
    {
        if (!hash_equals(self::CONFIRM_WORD, trim($confirm))) throw new \RuntimeException('Type UPGRADE (capital letters) to confirm.');
        $mig = new Migrator($db);
        $st = $mig->status();
        if ($st['problems']) throw new \RuntimeException(implode(' ', $st['problems']));
        if (!$st['pending']) return ['applied' => [], 'backup' => null, 'note' => 'nothing to apply'];
        if (!$skipProtection && !Cron::protectionOk()) throw new \RuntimeException('Private-file protection is not confirmed on this host. Run Admin → Security check first; upgrade (and its backup) is refused until it passes.');

        $bk = BackupService::run('preupgrade');
        if ($bk['status'] !== 'OK') throw new \RuntimeException('Pre-upgrade backup failed: ' . ($bk['error'] ?? 'unknown'));
        $dir = Backup::root() . '/' . $bk['name'];
        $manifest = Backup::manifest($dir);
        $verified = Backup::verify($dir);
        $pending = array_column($st['pending'], 'version');
        Audit::log(null, null, 'upgrade.start', 'schema', null, ['by' => $actor, 'from' => $manifest['schema_versions'], 'pending' => $pending, 'backup' => basename($dir), 'backup_rows' => $verified['rows']]);
        try {
            $done = $mig->applyPending();
        } catch (\Throwable $e) {
            error_log('[lighthouse] upgrade failed: ' . $e->getMessage());
            try { Audit::log(null, null, 'upgrade.failed', 'schema', null, ['by' => $actor, 'backup' => basename($dir), 'error' => mb_substr($e->getMessage(), 0, 300)]); } catch (\Throwable) {}
            throw new \RuntimeException('Upgrade failed: ' . $e->getMessage() . ' — the database may be partly upgraded. Roll back with the pre-upgrade backup ' . basename($dir) . ' (DEPLOY_LIGHTVALA.md §6a).', 0, $e);
        }
        Audit::log(null, null, 'upgrade.applied', 'schema', null, ['by' => $actor, 'applied' => $done, 'backup' => basename($dir)]);
        return ['applied' => $done, 'backup' => basename($dir), 'backup_rows' => $verified['rows']];
    }
}
