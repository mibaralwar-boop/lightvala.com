<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * Which schema version the database is at, cached in app/storage/schema_state.json (private folder) so the API can
 * refuse to run NEW code on an OLD database without querying schema_migrations on every request.
 * The cache is rewritten by Migrator after every applied migration and by the release runner.
 */
final class SchemaState
{
    public static function file(): string { return Config::appRoot() . '/storage/schema_state.json'; }

    public static function cachedLatest(): ?string
    {
        $f = self::file();
        if (!is_file($f)) return null;
        $j = json_decode((string)@file_get_contents($f), true);
        return is_array($j) && is_string($j['latest'] ?? null) ? $j['latest'] : null;
    }

    public static function refresh(Db $db): ?string
    {
        try { $v = $db->val('SELECT MAX(version) FROM schema_migrations'); } catch (\Throwable) { return null; }
        $v = $v !== null ? (string)$v : null;
        @file_put_contents(self::file(), json_encode(['latest' => $v, 'at' => gmdate('c')]), LOCK_EX);
        @chmod(self::file(), 0600);
        return $v;
    }

    /** True when the database is at (or past) $required. Uses the cache; re-reads the DB only when the cache is behind. */
    public static function satisfies(string $required): bool
    {
        $v = self::cachedLatest();
        if ($v !== null && strcmp($v, $required) >= 0) return true;
        $v = self::refresh(Db::get());
        return $v === null ? true /* unreadable: never block on a cache problem; the runner reports it */ : strcmp($v, $required) >= 0;
    }
}
