<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/**
 * The canonical schema is MariaDB/MySQL. For CI only, this mechanically translates the restricted subset used in
 * migrations/*.sql to PostgreSQL so business rules can be tested where no MariaDB server exists.
 * It is NOT a general SQL translator and is never used in production.
 */
final class SqlDialect
{
    public static function toPostgres(string $sql): string
    {
        $sql = preg_replace('/\)\s*ENGINE=InnoDB[^;]*;/i', ');', $sql);
        $sql = preg_replace('/BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY/i', 'BIGSERIAL PRIMARY KEY', $sql);
        $sql = preg_replace('/\bDATETIME\b/i', 'TIMESTAMP', $sql);
        $sql = preg_replace('/\b(LONGTEXT|MEDIUMTEXT)\b/i', 'TEXT', $sql);
        $sql = preg_replace('/\bTINYINT(\(\d+\))?/i', 'SMALLINT', $sql);
        return $sql;
    }
    public static function split(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        return array_values(array_filter(array_map('trim', explode(';', $sql)), fn($s) => $s !== ''));
    }
}
