<?php
declare(strict_types=1);
namespace Lighthouse\Core;

use PDO;
use PDOException;
use PDOStatement;

/**
 * Thin PDO wrapper. Production driver: mysql (MariaDB/MySQL on Hostinger).
 * Repository SQL is restricted to a portable subset (? placeholders, SELECT ... FOR UPDATE,
 * no ON DUPLICATE KEY / RETURNING), so CI can also run it on pgsql.
 */
final class Db
{
    private static ?Db $instance = null;
    private int $depth = 0;
    public function __construct(public readonly PDO $pdo, public readonly string $driver) {}

    public static function fromConfig(): Db
    {
        $driver = Config::get('DB_DRIVER', 'mysql');
        $host = Config::get('DB_HOST', '127.0.0.1');
        $port = Config::get('DB_PORT', $driver === 'mysql' ? '3306' : '5432');
        $name = Config::require('DB_NAME');
        $dsn = $driver === 'mysql'
            ? "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4"
            : "pgsql:host=$host;port=$port;dbname=$name";
        $opts = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        // Shared hosting (observed on Hostinger, 2026-11-07) briefly refuses new DB connections during request bursts:
        // SQLSTATE[HY000] [2002] "Operation not permitted" (seen 3× on staging, once lasting > 0.5 s). Retry ONLY that
        // transient error, only here (before any query, so nothing can be written twice): 4 retries, ≈ 3 s at most.
        $waits = [150_000, 400_000, 900_000, 1_500_000];
        for ($try = 0; ; $try++) {
            try { $pdo = new PDO($dsn, Config::require('DB_USER'), Config::get('DB_PASS', ''), $opts); break; }
            catch (\PDOException $e) {
                if ($try >= count($waits) || !str_contains($e->getMessage(), '[2002]') || !str_contains($e->getMessage(), 'Operation not permitted')) throw $e;
                usleep($waits[$try]);
            }
        }
        if ($driver === 'mysql') {
            $pdo->exec("SET time_zone = '+00:00'");
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        } else {
            $pdo->exec("SET TIME ZONE 'UTC'");
        }
        return new Db($pdo, $driver);
    }
    public static function get(): Db { return self::$instance ??= self::fromConfig(); }
    public static function setInstance(?Db $db): void { self::$instance = $db; }

    public function q(string $sql, array $p = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        foreach (array_values($p) as $i => $v) {
            $type = is_int($v) ? PDO::PARAM_INT : (is_bool($v) ? PDO::PARAM_BOOL : ($v === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
            $st->bindValue($i + 1, is_bool($v) ? (int)$v : $v, is_bool($v) ? PDO::PARAM_INT : $type);
        }
        $st->execute();
        return $st;
    }
    public function all(string $sql, array $p = []): array { return $this->q($sql, $p)->fetchAll(); }
    public function one(string $sql, array $p = []): ?array { $r = $this->q($sql, $p)->fetch(); return $r === false ? null : $r; }
    public function val(string $sql, array $p = []): mixed { $r = $this->q($sql, $p)->fetchColumn(); return $r === false ? null : $r; }
    public function exec(string $sql, array $p = []): int { return $this->q($sql, $p)->rowCount(); }

    public function insert(string $table, array $row): void
    {
        $cols = array_keys($row);
        $this->q('INSERT INTO ' . $table . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($row));
    }

    /**
     * Insert; on unique-key violation return false instead of failing. Inside a transaction a SAVEPOINT isolates the
     * failed statement (required on PostgreSQL, harmless on MariaDB/MySQL), so the surrounding transaction survives.
     */
    public function insertOrSkip(string $table, array $row): bool
    {
        $sp = null;
        if ($this->depth > 0) { $sp = 'sp' . bin2hex(random_bytes(4)); $this->pdo->exec("SAVEPOINT $sp"); }
        try {
            $this->insert($table, $row);
            if ($sp) $this->pdo->exec("RELEASE SAVEPOINT $sp");
            return true;
        } catch (PDOException $e) {
            if ($sp) $this->pdo->exec("ROLLBACK TO SAVEPOINT $sp");
            if (self::isUniqueViolation($e)) return false;
            throw $e;
        }
    }

    /** Run $fn in a transaction; retries on deadlock/serialization failure. Nested calls join the outer tx. */
    public function tx(callable $fn, int $retries = 3): mixed
    {
        if ($this->depth > 0) { return $fn($this); }
        for ($attempt = 1; ; $attempt++) {
            $this->pdo->beginTransaction();
            $this->depth = 1;
            try {
                $r = $fn($this);
                $this->pdo->commit();
                $this->depth = 0;
                return $r;
            } catch (\Throwable $e) {
                $this->depth = 0;
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                if ($e instanceof PDOException && self::isRetryable($e) && $attempt < $retries) { usleep(20000 * $attempt); continue; }
                throw $e;
            }
        }
    }
    public function inTx(): bool { return $this->depth > 0; }

    public static function isUniqueViolation(\Throwable $e): bool
    {
        if (!$e instanceof PDOException) return false;
        $state = $e->errorInfo[0] ?? $e->getCode();
        $code = $e->errorInfo[1] ?? null;
        return $state === '23505' || ($state === '23000' && in_array($code, [1062, 1586], true));
    }
    public static function isRetryable(PDOException $e): bool
    {
        $state = $e->errorInfo[0] ?? (string)$e->getCode();
        $code = $e->errorInfo[1] ?? null;
        return in_array($state, ['40001', '40P01'], true) || in_array($code, [1213, 1205], true);
    }
}
