<?php

namespace XeCron;

/** The time (UTC). Tests set `$now`. */
final class Clock
{
    public static ?int $now = null;

    public static function Now(): int
    {
        return self::$now ?? time();
    }

    /** 'Y-m-d H:i:s' in UTC. */
    public static function Stamp(?int $t = null): string
    {
        return gmdate('Y-m-d H:i:s', $t ?? self::Now());
    }

    /** A stamp back as seconds. */
    public static function Time(?string $stamp): ?int
    {
        return $stamp === null || $stamp === '' ? null : (int)strtotime($stamp . ' UTC');
    }
}
