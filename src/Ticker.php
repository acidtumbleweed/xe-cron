<?php

namespace XeCron;

/**
 * The minute clock. `Tick()` starts every due job of every approved project with automatic runs on (and the whole
 * app's switch, setting `paused`, off). `Loop()` = the background process the app starts (GET /start): one tick at the
 * top of each minute, for as long as the app's server runs (it ends with it), one loop at a time (a lock file).
 */
final class Ticker
{
    public function __construct(private Db $db, private Projects $projects, private Runner $runner)
    {
    }

    /** Starts what's due; returns [path, job] pairs started. */
    public function Tick(?int $now = null): array
    {
        $now ??= Clock::Now();
        $this->runner->Sweep();
        $this->db->Set('ticked_at', Clock::Stamp($now));
        if ($this->db->Get('paused', false))
            return [];
        $started = [];
        foreach ($this->projects->All() as $p)
        {
            if (!$p['approved'] || !$p['auto'])
                continue;
            foreach ($p['jobs'] as $j)
            {
                if ($j['running'] || (!isset($j['every']) && !isset($j['cron'])))
                    continue;
                $last = Clock::Time($j['last']['started_at'] ?? null);
                if (!Schedule::Due($j, $last, $now))
                    continue;
                try
                {
                    $this->runner->Spawn($p['path'], $j['id'], 'schedule');
                    $started[] = [$p['path'], $j['id']];
                }
                catch (\Throwable)
                {
                }
            }
        }
        return $started;
    }

    /** Runs ticks until the process $watch (the app's PHP server) is gone. */
    public function Loop(string $dataDir, int $watch): void
    {
        $lock = fopen("$dataDir/ticker.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB))
            return;
        file_put_contents("$dataDir/ticker.pid", (string)getmypid());
        while ($watch <= 0 || Runner::Alive($watch))
        {
            try { $this->Tick(); } catch (\Throwable) { }
            $wait = 60 - (time() % 60);
            for ($i = 0; $i < $wait && ($watch <= 0 || Runner::Alive($watch)); $i++)
                sleep(1);
        }
    }

    /** Whether a loop runs now. */
    public static function Running(string $dataDir): bool
    {
        $lock = @fopen("$dataDir/ticker.lock", 'c');
        if (!$lock)
            return false;
        $free = flock($lock, LOCK_EX | LOCK_NB);
        if ($free)
            flock($lock, LOCK_UN);
        fclose($lock);
        return !$free;
    }
}
