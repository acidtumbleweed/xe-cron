<?php

/*
 * xe-cron's background processes, started by Runner::Background (with xe-cron's own PHP, detached):
 *   worker.php loop <dataDir> <watchPid>   the minute clock (Ticker::Loop) while process <watchPid> lives
 *   worker.php run <dataDir> <runId>       carries out one run (Runner::Execute)
 */

use XeCron\Db;
use XeCron\Projects;
use XeCron\Runner;
use XeCron\Ticker;

require __DIR__ . '/../vendor/autoload.php';

// Started as `php -r 'require $argv[1];' -- worker.php …` (works inside a packed app) or `php worker.php …`.
$args = array_slice($argv, str_ends_with((string)($argv[1] ?? ''), 'worker.php') ? 2 : 1);
[$what, $dataDir, $arg] = $args + [null, null, null];
if (!is_string($dataDir) || !is_dir($dataDir))
    exit(2);
if ($xedev = getenv('XECRON_XEDEV'))
    Projects::$xeDeveloperDb = $xedev;
$db = new Db("$dataDir/xe-cron.sqlite");
$projects = new Projects($db);
$runner = new Runner($db, $projects, $dataDir);
if ($what === 'run')
    $runner->Execute((int)$arg);
elseif ($what === 'loop')
    (new Ticker($db, $projects, $runner))->Loop($dataDir, (int)$arg);
