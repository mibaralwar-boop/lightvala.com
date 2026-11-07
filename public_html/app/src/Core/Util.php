<?php
declare(strict_types=1);
namespace Lighthouse\Core;

final class Util
{
    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
    public static function isUuid(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v) === 1;
    }
    public static function token(int $bytes = 32): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '='); }
    public static function sha(string $s): string { return hash('sha256', $s); }
    public static function json(mixed $v): string { return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR); }
    public static function dejson(?string $s, mixed $default = null): mixed
    {
        if ($s === null || $s === '') return $default;
        return json_decode($s, true, 512, JSON_THROW_ON_ERROR);
    }
    /** Format paise as Indian rupee string, e.g. 240000 -> ₹2,400 */
    public static function inr(int $paise): string
    {
        $neg = $paise < 0; $paise = abs($paise);
        $r = intdiv($paise, 100); $p = $paise % 100;
        $s = (string)$r;
        if (strlen($s) > 3) {
            $last3 = substr($s, -3); $rest = substr($s, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $s = $rest . ',' . $last3;
        }
        return ($neg ? '-' : '') . '₹' . $s . ($p ? '.' . str_pad((string)$p, 2, '0', STR_PAD_LEFT) : '');
    }
    public static function haversineM(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $R = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1); $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
        return 2 * $R * asin(min(1.0, sqrt($a)));
    }
}
