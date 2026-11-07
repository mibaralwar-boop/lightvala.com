<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/** Small validation helpers. All client input is untrusted. */
final class V
{
    public static function str(array $b, string $k, int $max = 255, bool $required = true): ?string
    {
        $v = $b[$k] ?? null;
        if ($v === null || $v === '') { if ($required) self::missing($k); return null; }
        if (!is_string($v) && !is_numeric($v)) self::invalid($k);
        $v = trim((string)$v);
        if (mb_strlen($v) > $max) self::invalid($k);
        return $v;
    }
    public static function int(array $b, string $k, ?int $min = null, ?int $max = null, bool $required = true): ?int
    {
        $v = $b[$k] ?? null;
        if ($v === null || $v === '') { if ($required) self::missing($k); return null; }
        if (is_string($v) && preg_match('/^-?\d+$/', $v)) $v = (int)$v;
        if (!is_int($v)) self::invalid($k);
        if (($min !== null && $v < $min) || ($max !== null && $v > $max)) self::invalid($k);
        return $v;
    }
    public static function float(array $b, string $k, float $min, float $max, bool $required = true): ?float
    {
        $v = $b[$k] ?? null;
        if ($v === null || $v === '') { if ($required) self::missing($k); return null; }
        if (!is_numeric($v)) self::invalid($k);
        $v = (float)$v;
        if ($v < $min || $v > $max) self::invalid($k);
        return $v;
    }
    public static function uuid(array $b, string $k, bool $required = true): ?string
    {
        $v = $b[$k] ?? null;
        if ($v === null || $v === '') { if ($required) self::missing($k); return null; }
        if (!Util::isUuid($v)) self::invalid($k);
        return $v;
    }
    public static function enum(array $b, string $k, array $allowed, bool $required = true): ?string
    {
        $v = self::str($b, $k, 40, $required);
        if ($v !== null && !in_array($v, $allowed, true)) self::invalid($k);
        return $v;
    }
    public static function date(array $b, string $k, bool $required = true): ?string
    {
        $v = self::str($b, $k, 10, $required);
        if ($v !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)))) self::invalid($k);
        return $v;
    }
    public static function datetime(array $b, string $k, bool $required = true): ?string
    {
        $v = self::str($b, $k, 40, $required);
        if ($v === null) return null;
        try { return Clock::sql(Clock::parse($v)); } catch (\Exception) { self::invalid($k); }
    }
    public static function missing(string $k): never { throw HttpError::bad('missing_field', "ज़रूरी जानकारी नहीं मिली: $k", "Missing field: $k", ['field' => $k]); }
    public static function invalid(string $k): never { throw HttpError::bad('invalid_field', "गलत जानकारी: $k", "Invalid field: $k", ['field' => $k]); }
}
