<?php

namespace XeCron;

/**
 * A project's jobs: `xe-cron.json` at its root.
 *
 *   {"name": "TCG Merchants", "jobs": [
 *       {"id": "cron", "name": "Scheduler", "run": ["php", "bin/cron.php"], "every": "1m", "timeout": 600,
 *        "description": "…"},
 *       {"id": "sealed", "name": "Fill sealed products", "run": ["php", "bin/sealed.php"], "manual": true}
 *   ]}
 *
 * `run` is a program and its arguments (never a shell line); it runs in the project's folder. A job has `every`, `cron`
 * or `manual: true` (only run by hand). Anything wrong is reported as a problem and the job is left out.
 */
final class Manifest
{
    public const FILE = 'xe-cron.json';
    public const MAX_JOBS = 40;
    public const MAX_TIMEOUT = 86400;

    /** ['name' => ?string, 'jobs' => [...], 'problems' => [...], 'hash' => ?string] (jobs empty when there's no file). */
    public static function Read(string $folder): array
    {
        $file = rtrim($folder, '/') . '/' . self::FILE;
        $out = ['name' => null, 'jobs' => [], 'problems' => [], 'hash' => null, 'found' => is_file($file)];
        if (!$out['found'])
            return $out;
        $text = (string)@file_get_contents($file, false, null, 0, 200_000);
        $data = json_decode($text, true);
        if (!is_array($data))
        {
            $out['problems'][] = self::FILE . " isn't valid JSON.";
            return $out;
        }
        if (is_string($data['name'] ?? null))
            $out['name'] = mb_substr(trim($data['name']), 0, 80);
        $seen = [];
        foreach (array_slice(is_array($data['jobs'] ?? null) ? $data['jobs'] : [], 0, self::MAX_JOBS) as $i => $j)
        {
            $n = $i + 1;
            $id = is_array($j) ? ($j['id'] ?? null) : null;
            if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $id) || isset($seen[$id]))
            {
                $out['problems'][] = "Job $n needs an id of its own (a-z, 0-9, - and _).";
                continue;
            }
            $run = $j['run'] ?? null;
            if (!is_array($run) || !$run || !array_is_list($run) || array_filter($run, fn($a) => !is_string($a) || $a === '' && false || str_contains($a, "\0")))
            {
                $out['problems'][] = "Job $id: \"run\" is a list of the program and its arguments, like [\"php\", \"bin/cron.php\"].";
                continue;
            }
            $job = ['id' => $id, 'name' => is_string($j['name'] ?? null) ? mb_substr($j['name'], 0, 80) : $id,
                'description' => is_string($j['description'] ?? null) ? mb_substr($j['description'], 0, 300) : '',
                'run' => $run, 'timeout' => max(1, min(self::MAX_TIMEOUT, (int)($j['timeout'] ?? 3600)))];
            if (isset($j['every']))
            {
                if (!is_string($j['every']) || Schedule::Every($j['every']) === null)
                {
                    $out['problems'][] = "Job $id: \"every\" is like \"1m\", \"15m\", \"2h\" or \"1d\".";
                    continue;
                }
                $job['every'] = $j['every'];
            }
            elseif (isset($j['cron']))
            {
                if (!is_string($j['cron']) || Schedule::Cron($j['cron']) === null)
                {
                    $out['problems'][] = "Job $id: \"cron\" is five fields, like \"*/5 * * * *\".";
                    continue;
                }
                $job['cron'] = $j['cron'];
            }
            elseif (($j['manual'] ?? false) !== true)
            {
                $out['problems'][] = "Job $id needs \"every\", \"cron\" or \"manual\": true.";
                continue;
            }
            $job['schedule'] = isset($job['every']) || isset($job['cron']) ? Schedule::Describe($job) : 'by hand';
            $seen[$id] = true;
            $out['jobs'][] = $job;
        }
        // Approval covers exactly what runs: the commands and schedules, not names or descriptions.
        $out['hash'] = hash('sha256', json_encode(array_map(fn($j) => [$j['id'], $j['run'], $j['every'] ?? null, $j['cron'] ?? null, $j['timeout']], $out['jobs'])));
        return $out;
    }
}
