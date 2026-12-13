<?php

namespace XeCron;

/**
 * When a job is due. A job says either `every` ("30s" is refused: the smallest is "1m"; "5m", "2h", "1d") or `cron`
 * (five fields, local time: minute hour day-of-month month day-of-week; *, lists, ranges, steps; day-of-week 0-7).
 */
final class Schedule
{
    /** Seconds for an `every`, or null when it isn't one. */
    public static function Every(string $every): ?int
    {
        if (!preg_match('/^(\d{1,4})\s*(m|min|h|d)$/', trim($every), $m) || (int)$m[1] < 1)
            return null;
        return (int)$m[1] * ['m' => 60, 'min' => 60, 'h' => 3600, 'd' => 86400][$m[2]];
    }

    /** The five fields as lists of allowed values, or null when the expression isn't valid. */
    public static function Cron(string $expr): ?array
    {
        $parts = preg_split('/\s+/', trim($expr));
        if (count($parts) !== 5)
            return null;
        $ranges = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 7]];
        $out = [];
        foreach ($parts as $i => $part)
        {
            [$lo, $hi] = $ranges[$i];
            $set = [];
            foreach (explode(',', $part) as $item)
            {
                if (!preg_match('~^(\*|(\d+)(?:-(\d+))?)(?:/(\d+))?$~', $item, $m))
                    return null;
                $a = $m[1] === '*' ? $lo : (int)$m[2];
                $b = $m[1] === '*' ? $hi : (isset($m[3]) && $m[3] !== '' ? (int)$m[3] : (isset($m[4]) ? $hi : $a));
                $step = isset($m[4]) ? (int)$m[4] : 1;
                if ($a < $lo || $b > $hi || $a > $b || $step < 1)
                    return null;
                for ($v = $a; $v <= $b; $v += $step)
                    $set[$i === 4 && $v === 7 ? 0 : $v] = true;
            }
            $out[] = $set;
        }
        return $out;
    }

    /** Whether a cron expression matches the minute of $t (local time). */
    public static function Matches(array $cron, int $t): bool
    {
        [$min, $hour, $dom, $mon, $dow] = array_map('intval', explode(' ', date('i G j n w', $t)));
        return isset($cron[0][$min], $cron[1][$hour], $cron[3][$mon], $cron[2][$dom], $cron[4][$dow]);
    }

    /**
     * Whether a job is due at $now, given when it last started (null = never). `every` jobs: once that long has
     * passed (a first run right away). `cron` jobs: when this minute matches and it hasn't started in this minute.
     */
    public static function Due(array $job, ?int $last, int $now): bool
    {
        if (isset($job['every']))
            return $last === null || $now - $last >= self::Every($job['every']) - 5;
        $cron = self::Cron($job['cron'] ?? '');
        return $cron !== null && self::Matches($cron, $now) && ($last === null || intdiv($last, 60) !== intdiv($now, 60));
    }

    /** Plain words for a job's schedule. */
    public static function Describe(array $job): string
    {
        if (isset($job['every']))
        {
            $s = self::Every($job['every']);
            foreach ([86400 => 'day', 3600 => 'hour', 60 => 'minute'] as $n => $w)
                if ($s % $n === 0)
                    return $s === $n ? "every $w" : 'every ' . ($s / $n) . " {$w}s";
        }
        return 'cron ' . ($job['cron'] ?? '?');
    }
}
