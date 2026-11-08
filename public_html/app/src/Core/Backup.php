<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Pure-PHP logical backup/restore (no exec/mysqldump — usually disabled on shared hosting).
 *
 * v0.2.1 format (encrypted, see Crypto):
 *   <dir>/backup.json          non-secret label: format, created_at, kind, key fingerprint (no row data)
 *   <dir>/manifest.enc         encrypted JSON: tables in FK-safe order, rows + sha256 per table, applied schema versions
 *   <dir>/<table>.ndjson.gz.enc  encrypted gzip'd NDJSON per table
 * Nothing in a backup directory is readable without the backup key (Crypto::backupKey()).
 *
 * Legacy v0.2.0 plain backups (manifest.json + *.ndjson.gz) can still be verified/restored, only with $allowPlain = true.
 * Media files are NOT inside: back them up with Hostinger's file backup (storage/media).
 */
final class Backup
{
    public const FORMAT = 'lighthouse-backup-2';

    /** Tables in FK-safe insert order = order of CREATE TABLE across forward migrations (optionally only up to a version). */
    public static function tables(?array $versions = null): array
    {
        $out = [];
        foreach ((new Migrator(Db::get(), Config::appRoot() . '/migrations'))->available() as $m) {
            if ($versions !== null && !in_array($m['version'], $versions, true)) continue;
            preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?(\w+)/i', (string)file_get_contents($m['file']), $mm);
            foreach ($mm[1] as $t) if (!in_array($t, $out, true)) $out[] = $t;
        }
        return $out;
    }

    public static function appliedVersions(Db $db): array
    {
        $v = array_column($db->all('SELECT version FROM schema_migrations ORDER BY version'), 'version');
        sort($v);
        return $v;
    }

    /** Write an encrypted backup of the whole database into $dir (created, mode 0700). */
    public static function dump(Db $db, string $dir, string $kind = 'scheduled', ?string $key = null): array
    {
        $key ??= Crypto::backupKey();
        if (is_dir($dir) && (glob("$dir/*") ?: [])) throw new \RuntimeException("backup directory $dir is not empty");
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new \RuntimeException("cannot create $dir");
        @chmod($dir, 0700);
        // same HTTP deny rules as the parent storage/backups folder (defence in depth if the backup root is moved)
        file_put_contents("$dir/index.html", '');
        $deny = Config::appRoot() . '/storage/backups/.htaccess';
        file_put_contents("$dir/.htaccess", is_file($deny) ? (string)file_get_contents($deny) : "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
        $versions = self::appliedVersions($db);
        $manifest = ['format' => self::FORMAT, 'created_at' => Clock::now()->format('c'), 'kind' => $kind, 'driver' => $db->driver, 'schema_versions' => $versions, 'tables' => []];
        foreach (self::tables($versions) as $t) {
            $plain = "$dir/.$t.tmp.gz";
            $gz = gzopen($plain, 'wb6');
            $n = 0;
            $st = $db->pdo->query("SELECT * FROM $t");
            while ($row = $st->fetch(\PDO::FETCH_ASSOC)) { gzwrite($gz, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n"); $n++; }
            gzclose($gz);
            $sha = hash_file('sha256', $plain);
            Crypto::encryptFile($plain, "$dir/$t.ndjson.gz.enc", $key);
            @unlink($plain);
            $manifest['tables'][$t] = ['rows' => $n, 'sha256' => $sha, 'enc_sha256' => hash_file('sha256', "$dir/$t.ndjson.gz.enc")];
        }
        file_put_contents("$dir/manifest.enc", Crypto::encryptString(Util::json($manifest), $key));
        @chmod("$dir/manifest.enc", 0600);
        // 'category' marks a v0.6+ backup (independent retention per category); backups without it are LEGACY and are never auto-deleted
        file_put_contents("$dir/backup.json", Util::json(['format' => self::FORMAT, 'created_at' => $manifest['created_at'], 'kind' => $kind, 'category' => $kind, 'key_id' => Crypto::fingerprint($key), 'encrypted' => true]));
        @chmod("$dir/backup.json", 0600);
        return $manifest;
    }

    /** Read and authenticate the manifest. */
    public static function manifest(string $dir, ?string $key = null, bool $allowPlain = false): array
    {
        if (is_file("$dir/manifest.enc")) {
            $key ??= Crypto::backupKey();
            $info = Util::dejson((string)@file_get_contents("$dir/backup.json"), []);
            if (!empty($info['key_id']) && !hash_equals((string)$info['key_id'], Crypto::fingerprint($key))) throw new \RuntimeException('wrong backup key: this backup was made with a different APP_KEY/BACKUP_KEY');
            $m = Util::dejson(Crypto::decryptString((string)file_get_contents("$dir/manifest.enc"), $key), null);
            if (!is_array($m) || ($m['format'] ?? '') !== self::FORMAT) throw new \RuntimeException('unsupported backup format');
            $m['_encrypted'] = true;
            return $m;
        }
        if (is_file("$dir/manifest.json")) {
            if (!$allowPlain) throw new \RuntimeException('plain (unencrypted, v0.2.0) backup: pass --allow-plain to use it, then delete it');
            $m = json_decode((string)file_get_contents("$dir/manifest.json"), true) ?? throw new \RuntimeException('manifest unreadable');
            $m['_encrypted'] = false;
            $m['schema_versions'] ??= null;
            return $m;
        }
        throw new \RuntimeException("no backup manifest in $dir");
    }

    /** Opens the decrypted gzip stream of one table into a temp file; returns its path (caller deletes). */
    private static function tableFile(string $dir, string $t, array $manifest, ?string $key): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'lhr');
        if ($manifest['_encrypted']) {
            $enc = "$dir/$t.ndjson.gz.enc";
            if (!is_file($enc)) throw new \RuntimeException("missing file for $t");
            if (!hash_equals($manifest['tables'][$t]['enc_sha256'], hash_file('sha256', $enc))) throw new \RuntimeException("checksum mismatch for $t (file changed)");
            Crypto::decryptFile($enc, $tmp, $key ?? Crypto::backupKey());
        } else {
            if (!copy("$dir/$t.ndjson.gz", $tmp)) throw new \RuntimeException("missing file for $t");
        }
        if (!hash_equals($manifest['tables'][$t]['sha256'], hash_file('sha256', $tmp))) { @unlink($tmp); throw new \RuntimeException("checksum mismatch for $t"); }
        return $tmp;
    }

    /** Verify a backup without touching any database: authenticity, checksums and row counts of every table. */
    public static function verify(string $dir, ?string $key = null, bool $allowPlain = false): array
    {
        $m = self::manifest($dir, $key, $allowPlain);
        $rows = 0;
        foreach ($m['tables'] as $t => $meta) {
            $tmp = self::tableFile($dir, $t, $m, $key);
            try {
                $gz = gzopen($tmp, 'rb'); $n = 0;
                while (($line = gzgets($gz)) !== false) { if (trim($line) === '') continue; json_decode($line, true, 512, JSON_THROW_ON_ERROR); $n++; }
                gzclose($gz);
            } finally { @unlink($tmp); }
            if ($n !== (int)$meta['rows']) throw new \RuntimeException("row count mismatch for $t");
            $rows += $n;
        }
        return ['ok' => true, 'encrypted' => $m['_encrypted'], 'created_at' => $m['created_at'], 'kind' => $m['kind'] ?? null, 'tables' => count($m['tables']), 'rows' => $rows, 'schema_versions' => $m['schema_versions']];
    }

    /**
     * Restore into an EMPTY database whose schema is exactly the backup's schema version (see bin/restore.php --migrate).
     * Everything runs in ONE transaction: any checksum, decryption or insert failure leaves the target empty.
     */
    public static function restore(Db $db, string $dir, ?string $key = null, bool $allowPlain = false): array
    {
        $m = self::manifest($dir, $key, $allowPlain);
        $target = self::appliedVersions($db);
        if ($m['schema_versions'] !== null && $m['schema_versions'] !== $target) {
            throw new \RuntimeException('schema mismatch: backup has [' . implode(', ', $m['schema_versions']) . '], target has [' . implode(', ', $target) . ']. Use restore.php --migrate on a new empty database.');
        }
        foreach (array_keys($m['tables']) as $t) {
            if ($t === 'schema_migrations') continue;
            if ((int)$db->val("SELECT COUNT(*) FROM $t") > 0) throw new \RuntimeException("target table $t is not empty — refusing to restore over data");
        }
        $counts = [];
        $db->tx(function (Db $db) use ($m, $dir, $key, &$counts) {
            foreach ($m['tables'] as $t => $meta) {
                if ($t === 'schema_migrations') continue;
                $tmp = self::tableFile($dir, $t, $m, $key);
                try {
                    $gz = gzopen($tmp, 'rb'); $n = 0;
                    while (($line = gzgets($gz)) !== false) { if (trim($line) === '') continue; $db->insert($t, json_decode($line, true, 512, JSON_THROW_ON_ERROR)); $n++; }
                    gzclose($gz);
                } finally { @unlink($tmp); }
                if ($n !== (int)$meta['rows']) throw new \RuntimeException("row count mismatch for $t");
                $counts[$t] = $n;
            }
            if ($db->driver === 'pgsql') { // keep sequences ahead of restored ids
                foreach (['location_samples', 'audit_log', 'outbox_events', 'ai_usage'] as $t) {
                    if (isset($m['tables'][$t])) $db->pdo->exec("SELECT setval(pg_get_serial_sequence('$t','id'), COALESCE((SELECT MAX(id) FROM $t),0)+1, false)");
                }
            }
        });
        return $counts;
    }

    /** Backup root inside the HTTP-blocked storage folder. */
    public static function root(): string { return Config::get('BACKUP_ROOT') ?: Config::appRoot() . '/storage/backups'; }

    public const CATEGORIES = ['scheduled', 'manual', 'preupgrade'];

    public static function newDir(string $kind): string
    {
        if (!in_array($kind, self::CATEGORIES, true)) throw new \InvalidArgumentException("unknown backup category $kind");
        return self::root() . '/' . gmdate('Ymd_His') . '_' . $kind . '_' . bin2hex(random_bytes(8));
    }

    /** Retention per category (count of newest backups kept). Configurable in config.php; never below 1. */
    public static function retention(): array
    {
        $g = function (string $k, int $d): int { $v = Config::get($k); return max(1, ($v === null || trim($v) === '' || !is_numeric($v)) ? $d : (int)$v); };
        return ['scheduled' => $g('BACKUP_KEEP_SCHEDULED', 14), 'manual' => $g('BACKUP_KEEP_MANUAL', 5), 'preupgrade' => $g('BACKUP_KEEP_PREUPGRADE', 5)];
    }

    /** Every backup folder with its category; legacy = written before v0.6 (no category stored) → kept until removed by a person. */
    public static function inventory(): array
    {
        $out = [];
        foreach (glob(self::root() . '/2*', GLOB_ONLYDIR) ?: [] as $d) {
            $j = is_file("$d/backup.json") ? (json_decode((string)file_get_contents("$d/backup.json"), true) ?: []) : [];
            $legacy = !isset($j['category']);
            $cat = $j['category'] ?? (str_contains(basename($d), '_preupgrade_') ? 'preupgrade' : 'scheduled');
            $size = 0; foreach (glob("$d/{,.}*", GLOB_BRACE) ?: [] as $f) if (is_file($f)) $size += filesize($f);
            $out[] = ['name' => basename($d), 'category' => $cat, 'legacy' => $legacy, 'created_at' => $j['created_at'] ?? null, 'size_bytes' => $size, 'complete' => is_file("$d/manifest.enc") || is_file("$d/manifest.json")];
        }
        usort($out, fn($a, $b) => strcmp($b['name'], $a['name'])); // newest first (names start with UTC timestamp)
        return $out;
    }

    /**
     * Independent retention per category: only v0.6+ backups of the SAME category count against that category's limit,
     * so manual or pre-upgrade backups can never push scheduled backups out. Legacy backups and every name in $protect
     * (e.g. the newest restore-tested backup) are never deleted.
     */
    public static function prune(array $protect = []): array
    {
        $keep = self::retention();
        $removed = [];
        foreach (self::CATEGORIES as $cat) {
            $list = array_values(array_filter(self::inventory(), fn($b) => $b['category'] === $cat && !$b['legacy']));
            foreach (array_slice($list, $keep[$cat]) as $old) {
                if (in_array($old['name'], $protect, true)) continue;
                $dir = self::root() . '/' . $old['name'];
                foreach (glob("$dir/{,.}*", GLOB_BRACE) ?: [] as $f) if (is_file($f)) unlink($f);
                @rmdir($dir);
                $removed[] = $old['name'];
            }
        }
        return $removed;
    }
}
