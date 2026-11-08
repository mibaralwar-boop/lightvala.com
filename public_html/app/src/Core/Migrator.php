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
        foreach (array_merge(glob($this->dir . '/*.sql') ?: [], glob($this->dir . '/*.php') ?: []) as $f) {
            $base = basename($f);
            if (!preg_match('/^(\d{3}_[a-z0-9_]+)\.(sql|php)$/', $base, $m)) continue; // excludes *.down.sql and anything else
            $src = (string)file_get_contents($f);
            // PHP migrations change DATA: they always need a reviewed data-migration plan (header), see destructiveProblems()
            $out[] = ['version' => $m[1], 'file' => $f, 'checksum' => hash('sha256', $src), 'kind' => $m[2], 'destructive' => $m[2] === 'php' ? true : self::isDestructive($src)];
        }
        usort($out, fn($a, $b) => strcmp($a['version'], $b['version']));
        return $out;
    }

    private static function destructiveProblems(array $pending): array
    {
        $out = [];
        foreach ($pending as $m) {
            $src = (string)file_get_contents($m['file']);
            if (($m['kind'] ?? 'sql') === 'php') {
                if (!preg_match('~^\s*//\s*@data-migration-reviewed:\s*\S+~m', $src)) $out[] = "PHP data migration {$m['version']} has no '// @data-migration-reviewed: <plan/reviewer>' header — refused.";
            } elseif ($m['destructive'] && !str_starts_with(ltrim($src), '-- @destructive-approved:')) $out[] = "Migration {$m['version']} contains destructive SQL without approval header — refused.";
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

    /**
     * Apply pending migrations in order (all, or only up to and including $upTo — used by restore --migrate to rebuild
     * a database at exactly a backup's schema). Returns applied versions. Throws on any problem; never runs down-migrations.
     *
     * Transaction safety: on PostgreSQL each migration + its schema_migrations row run in ONE transaction (DDL is
     * transactional there). MariaDB/MySQL implicitly commit every DDL statement, so a migration that fails half-way
     * cannot be rolled back by the database: that is why every web upgrade first writes a verified encrypted
     * pre-upgrade backup (Upgrade::run) and the rollback procedure restores it into a fresh database.
     */
    public function applyPending(?string $upTo = null): array
    {
        $st = $this->status();
        if ($st['problems']) throw new \RuntimeException(implode(' ', $st['problems']));
        $done = [];
        foreach ($st['pending'] as $m) {
            if ($upTo !== null && strcmp($m['version'], $upTo) > 0) break;
            if (($m['kind'] ?? 'sql') === 'php') {
                // data migration: `return static function (Db $db): void { ... };` — runs in ONE transaction with its record
                $fn = (static fn($f) => require $f)($m['file']);
                if (!is_callable($fn)) throw new \RuntimeException("PHP migration {$m['version']} must return a callable");
                $this->db->tx(function () use ($fn, $m) { $fn($this->db); $this->record($m['version'], $m['checksum']); });
                $done[] = $m['version'];
                continue;
            }
            $sql = (string)file_get_contents($m['file']);
            if ($this->db->driver === 'pgsql') $sql = SqlDialect::toPostgres($sql);
            $run = function () use ($sql, $m) {
                foreach (SqlDialect::split($sql) as $stmt) $this->db->pdo->exec($stmt);
                $this->record($m['version'], $m['checksum']);
            };
            if ($this->db->driver === 'pgsql') $this->db->tx(fn() => $run(), 1); else $run();
            $done[] = $m['version'];
        }
        if ($upTo !== null && !in_array($upTo, array_merge($st['applied'], $done), true)) throw new \RuntimeException("migration $upTo not found");
        return $done;
    }

    /** Pending migration versions (for display). */
    public function pendingVersions(): array { return array_column($this->status()['pending'], 'version'); }

    private function record(string $version, string $checksum): void
    {
        // the checksum column is added by 002; look it up instead of try/catch (a failed INSERT aborts a PostgreSQL transaction)
        $hasChecksum = (bool)$this->db->val($this->db->driver === 'mysql'
            ? "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'schema_migrations' AND column_name = 'checksum'"
            : "SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'schema_migrations' AND column_name = 'checksum'");
        $this->db->insert('schema_migrations', ['version' => $version, 'applied_at' => Clock::nowSql()] + ($hasChecksum ? ['checksum' => $checksum] : []));
        if ($this->db === Db::get()) SchemaState::refresh($this->db); // keep the code-compatibility cache in step (never from a restore-test DB)
        if ($version === '002_password_auth') {
            // back-fill checksums now that the column exists
            foreach ($this->available() as $m) $this->db->exec('UPDATE schema_migrations SET checksum = ? WHERE version = ? AND checksum IS NULL', [$m['checksum'], $m['version']]);
        }
    }
}
