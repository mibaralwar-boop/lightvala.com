<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Versioned, forward-only migration runner used by the installer, the upgrade page and bin/migrate.php.
 * Safety rules:
 *  - Only files named NNN_name.sql in app/migrations are migrations. *.down.sql and sub-folders are never run.
 *  - A non-empty database WITHOUT schema_migrations is refused (could be someone else's data).
 *  - Applied migrations are recorded with a SHA-256 checksum; a changed applied file blocks further runs.
 *  - A migration containing DROP / TRUNCATE / DELETE FROM / RENAME TABLE is refused unless its first line is
 *    "-- @destructive-approved: <reason>" (none ship today) — and even then the installer shows it before running.
 */
final class Migrator
{
    public function __construct(private Db $db, private ?string $dir = null) { $this->dir ??= Config::appRoot() . '/migrations'; }

    /** @return array<int,array{version:string,file:string,checksum:string,destructive:bool}> */
    public function available(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.sql') ?: [] as $f) {
            $base = basename($f);
            if (!preg_match('/^(\d{3}_[a-z0-9_]+)\.sql$/', $base, $m)) continue; // excludes *.down.sql and anything else
            $sql = (string)file_get_contents($f);
            $out[] = ['version' => $m[1], 'file' => $f, 'checksum' => hash('sha256', $sql), 'destructive' => self::isDestructive($sql)];
        }
        usort($out, fn($a, $b) => strcmp($a['version'], $b['version']));
        return $out;
    }

    private static function destructiveProblems(array $pending): array
    {
        $out = [];
        foreach ($pending as $m) {
            if ($m['destructive'] && !str_starts_with(ltrim((string)file_get_contents($m['file'])), '-- @destructive-approved:')) $out[] = "Migration {$m['version']} contains destructive SQL without approval header — refused.";
        }
        return $out;
    }

    public static function isDestructive(string $sql): bool
    {
        $body = preg_replace('/^\s*--.*$/m', '', $sql);
        return (bool)preg_match('/\b(DROP\s+(TABLE|COLUMN|DATABASE|INDEX)|TRUNCATE|DELETE\s+FROM|RENAME\s+TABLE)\b/i', $body);
    }

    private function tableExists(string $t): bool
    {
        try { $this->db->pdo->query("SELECT 1 FROM $t LIMIT 1"); return true; } catch (\PDOException) { return false; }
    }

    public function tableCount(): int
    {
        return $this->db->driver === 'mysql'
            ? (int)$this->db->val('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')
            : (int)$this->db->val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public'");
    }

    /** @return array{state:string, applied:array, pending:array, problems:array} state: EMPTY | LIGHTHOUSE | FOREIGN */
    public function status(): array
    {
        $avail = $this->available();
        $hasMeta = $this->tableExists('schema_migrations');
        if (!$hasMeta) {
            $state = $this->tableCount() === 0 ? 'EMPTY' : 'FOREIGN';
            if ($state === 'FOREIGN') return ['state' => $state, 'applied' => [], 'pending' => [], 'problems' => ['Database is not empty and has no Lighthouse migration table — refusing to touch it. Use an empty database.']];
            return ['state' => $state, 'applied' => [], 'pending' => $avail, 'problems' => self::destructiveProblems($avail)];
        }
        $hasChecksum = true;
        try { $rows = $this->db->all('SELECT version, checksum FROM schema_migrations'); }
        catch (\PDOException) { $hasChecksum = false; $rows = $this->db->all('SELECT version FROM schema_migrations'); }
        $applied = array_column($rows, $hasChecksum ? 'checksum' : 'version', 'version');
        $problems = []; $pending = [];
        foreach ($avail as $m) {
            if (array_key_exists($m['version'], $applied)) {
                if ($hasChecksum && $applied[$m['version']] !== null && $applied[$m['version']] !== $m['checksum']) $problems[] = "Applied migration {$m['version']} was modified after it ran.";
            } else $pending[] = $m;
        }
        $problems = array_merge($problems, self::destructiveProblems($pending));
        return ['state' => 'LIGHTHOUSE', 'applied' => array_keys($applied), 'pending' => $pending, 'problems' => $problems];
    }

    /** Apply all pending migrations in order. Returns applied versions. Throws on any problem; never runs down-migrations. */
    public function applyPending(): array
    {
        $st = $this->status();
        if ($st['problems']) throw new \RuntimeException(implode(' ', $st['problems']));
        $done = [];
        foreach ($st['pending'] as $m) {
            $sql = (string)file_get_contents($m['file']);
            if ($this->db->driver === 'pgsql') $sql = SqlDialect::toPostgres($sql);
            foreach (SqlDialect::split($sql) as $stmt) $this->db->pdo->exec($stmt); // MariaDB DDL auto-commits per statement
            $this->record($m['version'], $m['checksum']);
            $done[] = $m['version'];
        }
        return $done;
    }

    private function record(string $version, string $checksum): void
    {
        try { $this->db->insert('schema_migrations', ['version' => $version, 'applied_at' => Clock::nowSql(), 'checksum' => $checksum]); }
        catch (\PDOException) { $this->db->insert('schema_migrations', ['version' => $version, 'applied_at' => Clock::nowSql()]); } // before 002 adds the column
        if ($version === '002_password_auth') {
            // back-fill checksums now that the column exists
            foreach ($this->available() as $m) $this->db->exec('UPDATE schema_migrations SET checksum = ? WHERE version = ? AND checksum IS NULL', [$m['checksum'], $m['version']]);
        }
    }
}
