<?php

namespace XeCron;

/**
 * Runs one job: its `run` list as a program and arguments (no shell) in the project's folder, output (stdout + stderr,
 * the last `KEEP` bytes) and exit code into `runs`, stopped after its timeout. "php" means the computer's PHP
 * (setting `php`, else the first php on the PATH), not xe-cron's own bundled one: projects expect their own extensions.
 * Each run is a separate process (`Spawn`) so the window and the ticker never wait for a job.
 */
final class Runner
{
    public const KEEP = 64_000;
    public const KEEP_RUNS = 50;

    public function __construct(private Db $db, private Projects $projects, private string $dataDir)
    {
    }

    public static function Alive(int $pid): bool
    {
        if ($pid <= 0)
            return false;
        // PHP caches stat results: without this a loop never sees a process end.
        clearstatcache(true, "/proc/$pid");
        return is_dir("/proc/$pid");
    }

    /**
     * The process id of the PHP server answering this request. With PHP_CLI_SERVER_WORKERS it forks workers, and the
     * server itself answers requests too, so this process' parent is the server only when it's the same command.
     */
    public static function Server(): int
    {
        $parent = preg_match('~^PPid:\s*(\d+)~m', (string)@file_get_contents('/proc/self/status'), $m) ? (int)$m[1] : 0;
        $mine = (string)@file_get_contents('/proc/self/cmdline');
        return $mine !== '' && @file_get_contents("/proc/$parent/cmdline") === $mine ? $parent : (int)getmypid();
    }

    /** The PHP projects' "php" means. */
    public function Php(): string
    {
        $set = $this->db->Get('php');
        if (is_string($set) && $set !== '' && is_executable($set))
            return $set;
        foreach (explode(':', (string)getenv('PATH') . ':/usr/local/bin:/usr/bin') as $dir)
            if ($dir !== '' && is_file("$dir/php") && is_executable("$dir/php"))
                return "$dir/php";
        return PHP_BINARY;
    }

    /**
     * Starts job $id of $path in its own process and returns the run id. Refuses when the project's jobs aren't
     * approved or it's already running.
     */
    public function Spawn(string $path, string $id, string $trigger): int
    {
        $p = $this->projects->Get($path) ?? throw new \InvalidArgumentException('xe-cron doesn\'t look after that folder.');
        if (!$p['approved'])
            throw new \InvalidArgumentException('Approve this project\'s jobs first.');
        $job = null;
        foreach ($p['jobs'] as $j)
            if ($j['id'] === $id)
                $job = $j;
        if ($job === null)
            throw new \InvalidArgumentException("There's no job $id.");
        if ($job['running'])
            throw new \InvalidArgumentException("{$job['name']} is running already.");
        $this->db->Run('INSERT INTO runs (path, job, trigger, started_at) VALUES (?, ?, ?, ?)', [$path, $id, $trigger, Clock::Stamp()]);
        $run = $this->db->db->lastInsertRowID();
        $pid = self::Background('run', [$this->dataDir, (string)$run]);
        $this->db->Run('UPDATE runs SET pid = ? WHERE id = ? AND pid IS NULL', [$pid, $run]);
        $this->Prune($path, $id);
        return $run;
    }

    /** Starts bin/worker.php <what> <args…> with this PHP, detached; returns its pid (0 if it couldn't). */
    public static function Background(string $what, array $args): int
    {
        $worker = dirname(__DIR__) . '/bin/worker.php';
        $argv = [PHP_BINARY, '-r', 'require $argv[1];', '--', $worker, $what, ...$args];
        // Close every descriptor past stderr first: the web server's listening socket would otherwise live on in the
        // worker (and the job), keeping the app's port taken after the app quits. A fixed script; arguments go as "$@".
        foreach (['/bin/bash', '/usr/bin/bash'] as $bash)
            if (is_executable($bash))
            {
                $argv = [$bash, '-c', 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; exec "$@"', 'xe-cron', ...$argv];
                break;
            }
        if (is_executable('/usr/bin/setsid'))
            $argv = ['/usr/bin/setsid', ...$argv];
        $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($p))
            return 0;
        $pid = (int)proc_get_status($p)['pid'];
        return $pid;
    }

    /** Carries out run $run (in the worker process): the job as approved now, with its timeout. */
    public function Execute(int $run): void
    {
        $r = $this->db->One('SELECT * FROM runs WHERE id = ?', [$run]);
        if ($r === null || $r['ended_at'] !== null)
            return;
        $this->db->Run('UPDATE runs SET pid = ? WHERE id = ?', [getmypid(), $run]);
        $p = $this->projects->Get($r['path']);
        $job = null;
        foreach ($p['jobs'] ?? [] as $j)
            if ($j['id'] === $r['job'])
                $job = $j;
        if ($p === null || !$p['approved'] || $job === null)
        {
            $this->Finish($run, 127, "Not run: the job is gone or isn't approved any more.\n");
            return;
        }
        $argv = $job['run'];
        if ($argv[0] === 'php')
            $argv[0] = $this->Php();
        $env = [];
        foreach (getenv() as $k => $v)
            if (!str_starts_with((string)$k, 'PHPXE_') && $k !== 'PHP_INI_SCAN_DIR' && $k !== 'LD_LIBRARY_PATH')
                $env[$k] = $v;
        $env['XE_CRON'] = '1';
        $env['XE_CRON_TRIGGER'] = $r['trigger'];
        $out = '';
        $proc = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $r['path'], $env);
        if (!is_resource($proc))
        {
            $this->Finish($run, 127, 'Couldn\'t start ' . $argv[0] . "\n");
            return;
        }
        stream_set_blocking($pipes[1], false);
        $deadline = time() + $job['timeout'];
        $saved = 0;
        while (true)
        {
            $read = [$pipes[1]];
            $w = $e = null;
            if (@stream_select($read, $w, $e, 1) > 0)
            {
                $chunk = (string)fread($pipes[1], 65536);
                $out .= $chunk;
                if (strlen($out) > self::KEEP * 2)
                    $out = substr($out, -self::KEEP);
                if ($chunk === '' && feof($pipes[1]))
                    break;
            }
            if (time() >= $deadline)
            {
                proc_terminate($proc, 15);
                sleep(2);
                proc_terminate($proc, 9);
                $out .= "\n[xe-cron: stopped after {$job['timeout']} s]\n";
                break;
            }
            if (time() - $saved >= 2)
            {
                $this->db->Run('UPDATE runs SET output = ? WHERE id = ?', [self::Tail($out), $run]);
                $saved = time();
            }
        }
        fclose($pipes[1]);
        $code = proc_close($proc);
        $this->Finish($run, $code, $out);
    }

    private function Finish(int $run, int $code, string $out): void
    {
        $this->db->Run('UPDATE runs SET ended_at = ?, exit_code = ?, output = ? WHERE id = ?', [Clock::Stamp(), $code, self::Tail($out), $run]);
    }

    private static function Tail(string $out): string
    {
        $out = strlen($out) > self::KEEP ? substr($out, -self::KEEP) : $out;
        return mb_scrub($out, 'UTF-8');
    }

    /** Stops a running run. */
    public function Stop(int $run): void
    {
        $r = $this->db->One('SELECT pid, ended_at FROM runs WHERE id = ?', [$run]);
        if ($r === null || $r['ended_at'] !== null)
            return;
        // The worker leads its own session (setsid): end the whole group, the job with it.
        if ($r['pid'] && self::Alive((int)$r['pid']) && function_exists('posix_kill'))
            @posix_kill(-(int)$r['pid'], 15) || @posix_kill((int)$r['pid'], 15);
        $this->db->Run('UPDATE runs SET ended_at = ?, exit_code = ?, output = output || ? WHERE id = ? AND ended_at IS NULL', [Clock::Stamp(), 143, "\n[xe-cron: stopped by you]\n", $run]);
    }

    /** Runs whose process is gone without finishing are closed (the computer slept or rebooted). */
    public function Sweep(): void
    {
        foreach ($this->db->All('SELECT id, pid, started_at FROM runs WHERE ended_at IS NULL') as $r)
            if (!self::Alive((int)$r['pid']) && Clock::Now() - Clock::Time($r['started_at']) > 10)
                $this->db->Run('UPDATE runs SET ended_at = ?, exit_code = -1 WHERE id = ?', [Clock::Stamp(), $r['id']]);
    }

    private function Prune(string $path, string $id): void
    {
        $this->db->Run('DELETE FROM runs WHERE path = ? AND job = ? AND id <= (SELECT id FROM runs WHERE path = ? AND job = ? ORDER BY id DESC LIMIT 1 OFFSET ?)', [$path, $id, $path, $id, self::KEEP_RUNS]);
    }

    public function Runs(string $path, string $id, int $limit = 20): array
    {
        return $this->db->All('SELECT id, trigger, started_at, ended_at, exit_code FROM runs WHERE path = ? AND job = ? ORDER BY id DESC LIMIT ?', [$path, $id, $limit]);
    }

    public function Run(int $id): ?array
    {
        return $this->db->One('SELECT * FROM runs WHERE id = ?', [$id]);
    }
}
