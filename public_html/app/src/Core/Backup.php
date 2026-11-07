<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Pure-PHP logical backup/restore (no exec/mysqldump needed — often disabled on shared hosting).
 * Format: one directory with <table>.ndjson.gz per table + manifest.json (row counts, schema version, sha256 per file).
 * Media files are NOT inside: back them up with Hostinger's file backup or download storage/media (manifest lists counts).
 */
final class Backup
{
    /** Tables in FK-safe insert order = order of CREATE TABLE across all forward migrations. */
    public static function tables(): array
    {
        $out = [];
        $dir = Config::appRoot() . '/migrations';
        foreach ((new Migrator(Db::get(), $dir))->available() as $m) {
            preg_match_all('/CREATE TABLE (\w+)/', (string)file_get_contents($m['file']), $mm);
            foreach ($mm[1] as $t) if (!in_array($t, $out, true)) $out[] = $t;
        }
        return $out;
    }

    public static function dump(Db $db, string $dir): array
    {
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) throw new \RuntimeException("cannot create $dir");
        $manifest = ['created_at' => gmdate('c'), 'driver' => $db->driver, 'tables' => []];
        foreach (self::tables() as $t) {
            $file = "$dir/$t.ndjson.gz";
            $gz = gzopen($file, 'wb6');
            $n = 0;
            $st = $db->pdo->query("SELECT * FROM $t");
            while ($row = $st->fetch(\PDO::FETCH_ASSOC)) { gzwrite($gz, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n"); $n++; }
            gzclose($gz);
            $manifest['tables'][$t] = ['rows' => $n, 'sha256' => hash_file('sha256', $file)];
        }
        file_put_contents("$dir/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT));
        return $manifest;
    }

    /** Restore into an EMPTY database that already has the schema. Verifies hashes and row counts. */
    public static function restore(Db $db, string $dir): array
    {
        $manifest = json_decode((string)file_get_contents("$dir/manifest.json"), true) ?? throw new \RuntimeException('manifest missing');
        foreach (self::tables() as $t) {
            if ($t === 'schema_migrations') continue;
            if ((int)$db->val("SELECT COUNT(*) FROM $t") > 0) throw new \RuntimeException("target table $t is not empty — refusing to restore over data");
        }
        $counts = [];
        $db->tx(function (Db $db) use ($manifest, $dir, &$counts) {
            foreach (self::tables() as $t) {
                if ($t === 'schema_migrations') continue;
                $file = "$dir/$t.ndjson.gz";
                if (!hash_equals($manifest['tables'][$t]['sha256'], hash_file('sha256', $file))) throw new \RuntimeException("checksum mismatch for $t");
                $gz = gzopen($file, 'rb'); $n = 0;
                while (($line = gzgets($gz)) !== false) { if (trim($line) === '') continue; $db->insert($t, json_decode($line, true)); $n++; }
                gzclose($gz);
                if ($n !== (int)$manifest['tables'][$t]['rows']) throw new \RuntimeException("row count mismatch for $t");
                $counts[$t] = $n;
            }
            if ($db->driver === 'pgsql') { // keep sequences ahead of restored ids
                foreach (['location_samples', 'audit_log', 'outbox_events', 'ai_usage'] as $t) $db->pdo->exec("SELECT setval(pg_get_serial_sequence('$t','id'), COALESCE((SELECT MAX(id) FROM $t),0)+1, false)");
            }
        });
        return $counts;
    }
}
