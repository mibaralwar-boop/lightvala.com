<?php
declare(strict_types=1);
namespace Lighthouse\Core;

/** Server clock (UTC). Tests may freeze it. Device clocks are never trusted for authority. */
final class Clock
{
    private static ?\DateTimeImmutable $frozen = null;
    public static function now(): \DateTimeImmutable { return self::$frozen ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')); }
    public static function freeze(?string $utc): void { self::$frozen = $utc === null ? null : new \DateTimeImmutable($utc, new \DateTimeZone('UTC')); }
    public static function advance(string $modifier): void { self::$frozen = self::now()->modify($modifier); }
    public static function nowSql(): string { return self::now()->format('Y-m-d H:i:s'); }
    public static function sql(\DateTimeInterface $d): string { return (new \DateTimeImmutable('@' . $d->getTimestamp()))->format('Y-m-d H:i:s'); }
    public static function parse(string $s): \DateTimeImmutable
    {
        $d = new \DateTimeImmutable($s, new \DateTimeZone('UTC'));
        return $d->setTimezone(new \DateTimeZone('UTC'));
    }
    public static function localDate(string $tz, ?\DateTimeImmutable $at = null): string
    {
        return ($at ?? self::now())->setTimezone(new \DateTimeZone($tz))->format('Y-m-d');
    }
}
