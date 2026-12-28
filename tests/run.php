<?php

/*
 * xe-cron's tests: schedules, manifests, approval, a real job run through the worker, and the router under php -S.
 * php tests/run.php
 */

use XeCron\Clock;
use XeCron\Db;
use XeCron\Manifest;
use XeCron\Projects;
use XeCron\Runner;
use XeCron\Schedule;
use XeCron\Ticker;

require __DIR__ . '/../vendor/autoload.php';

$tmp = sys_get_temp_dir() . '/xe-cron-test-' . getmypid();
@mkdir($tmp, 0700, true);
register_shutdown_function(function () use ($tmp) {
    if (str_starts_with($tmp, sys_get_temp_dir() . '/xe-cron-test-'))
        exec('rm -rf ' . escapeshellarg($tmp));
});

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try { $fn(); $passed++; echo "ok   $name\n"; }
    catch (\Throwable $e) { $failed++; echo "FAIL $name: {$e->getMessage()} (line {$e->getLine()})\n"; }
}
function check(bool $ok, string $what = 'check'): void
{
    if (!$ok)
        throw new \RuntimeException($what);
}
function waitFor(callable $fn, int $seconds = 10): void
{
    for ($i = 0; $i < $seconds * 10; $i++)
    {
        if ($fn())
            return;
        usleep(100_000);
    }
    throw new \RuntimeException('timed out');
}

// A fake xe-developer database with one project, plus a live folder.
$proj = "$tmp/shop";
mkdir("$proj/bin", 0700, true);
file_put_contents("$proj/bin/job.php", "<?php echo 'hello from ', getcwd(), ' ', getenv('XE_CRON_TRIGGER'), \"\\n\"; exit((int)(\$argv[1] ?? 0));");
file_put_contents("$proj/xe-cron.json", json_encode(['name' => 'Shop', 'jobs' => [
    ['id' => 'tick', 'name' => 'Tick', 'run' => ['php', 'bin/job.php'], 'every' => '1m'],
    ['id' => 'fail', 'run' => ['php', 'bin/job.php', '3'], 'cron' => '*/5 * * * *'],
    ['id' => 'fill', 'run' => ['php', 'bin/job.php'], 'manual' => true],
    ['id' => 'bad', 'run' => 'php bin/job.php', 'every' => '1m'],
]]));
$xedev = new \SQLite3("$tmp/xedev.sqlite");
$xedev->exec('CREATE TABLE projects (path TEXT PRIMARY KEY, added_at TEXT NOT NULL, opened_at TEXT NOT NULL)');
$xedev->exec("INSERT INTO projects VALUES ('$proj', '2026-01-01', '2026-01-02'), ('$tmp/none', '2026-01-01', '2026-01-01')");
mkdir("$tmp/none");
Projects::$xeDeveloperDb = "$tmp/xedev.sqlite";
putenv("XECRON_XEDEV=$tmp/xedev.sqlite");

$data = "$tmp/data";
mkdir($data);
$db = new Db("$data/xe-cron.sqlite");
$projects = new Projects($db);
$runner = new Runner($db, $projects, $data);
$ticker = new Ticker($db, $projects, $runner);

test('schedules: every and cron', function () {
    check(Schedule::Every('5m') === 300 && Schedule::Every('2h') === 7200 && Schedule::Every('30s') === null);
    $c = Schedule::Cron('*/15 9-17 * * 1-5');
    check($c !== null && Schedule::Cron('61 * * * *') === null && Schedule::Cron('* * *') === null);
    check(Schedule::Matches($c, mktime(9, 30, 0, 12, 14, 2026)), 'monday 9:30');
    check(!Schedule::Matches($c, mktime(9, 31, 0, 12, 14, 2026)), '9:31');
    check(!Schedule::Matches($c, mktime(9, 30, 0, 12, 13, 2026)), 'sunday');
    check(Schedule::Matches(Schedule::Cron('0 0 * * 7'), mktime(0, 0, 0, 12, 13, 2026)), '7 = sunday');
    $t = mktime(10, 0, 0, 12, 14, 2026);
    check(Schedule::Due(['every' => '5m'], null, $t) && !Schedule::Due(['every' => '5m'], $t - 120, $t) && Schedule::Due(['every' => '5m'], $t - 300, $t));
    check(Schedule::Due(['cron' => '0 * * * *'], $t - 3600, $t) && !Schedule::Due(['cron' => '0 * * * *'], $t + 5, $t + 20));
    check(Schedule::Describe(['every' => '1m']) === 'every minute' && Schedule::Describe(['every' => '2h']) === 'every 2 hours');
});

test('manifest: jobs read, problems named, hash covers commands only', function () use ($proj) {
    $m = Manifest::Read($proj);
    check(array_column($m['jobs'], 'id') === ['tick', 'fail', 'fill'], 'ids');
    check(count($m['problems']) === 1 && str_contains($m['problems'][0], 'bad'), 'problem');
    $data = json_decode(file_get_contents("$proj/xe-cron.json"), true);
    $data['jobs'][0]['name'] = 'Renamed';
    file_put_contents("$proj/xe-cron.json", json_encode($data));
    check(Manifest::Read($proj)['hash'] === $m['hash'], 'rename keeps approval');
});

test('projects: dev from xe-developer (only with xe-cron.json), approval needed and reset on change', function () use ($projects, $runner, $proj) {
    $all = $projects->All();
    check(count($all) === 1 && $all[0]['group'] === 'dev' && $all[0]['name'] === 'Shop' && !$all[0]['approved']);
    try { $runner->Spawn($proj, 'fill', 'manual'); check(false, 'ran unapproved'); } catch (\InvalidArgumentException) { }
    try { $projects->Approve($proj, 'stale'); check(false, 'stale hash'); } catch (\InvalidArgumentException) { }
    $projects->Approve($proj, $all[0]['hash']);
    check($projects->Get($proj)['approved']);
    $data = json_decode(file_get_contents("$proj/xe-cron.json"), true);
    $data['jobs'][2]['run'][] = 'extra';
    file_put_contents("$proj/xe-cron.json", json_encode($data));
    $p = $projects->Get($proj);
    check(!$p['approved'] && $p['changed'], 'changed command needs approval');
    array_pop($data['jobs'][2]['run']);
    file_put_contents("$proj/xe-cron.json", json_encode($data));
    check($projects->Get($proj)['approved'], 'back as approved');
});

test('live folders: added only with an xe-cron.json', function () use ($projects, $tmp, $proj) {
    try { $projects->AddFolder("$tmp/none"); check(false); } catch (\InvalidArgumentException) { }
    mkdir("$tmp/live");
    file_put_contents("$tmp/live/xe-cron.json", '{"jobs": []}');
    $projects->AddFolder("$tmp/live");
    $projects->AddFolder($proj);
    $groups = array_column($projects->All(), 'group', 'path');
    check($groups === [$proj => 'dev', realpath("$tmp/live") => 'live'], json_encode($groups));
    $projects->RemoveFolder(realpath("$tmp/live"));
});

test('a job runs in its folder through the worker, output and exit code kept', function () use ($runner, $projects, $proj) {
    $id = $runner->Spawn($proj, 'fill', 'manual');
    waitFor(fn() => $runner->Run($id)['ended_at'] !== null);
    $r = $runner->Run($id);
    check($r['exit_code'] === 0 && str_contains($r['output'], "hello from $proj manual"), $r['output']);
    $f = $projects->Get($proj)['jobs'][2]['last'];
    check($f['id'] === $id);
});

test('the ticker starts due jobs, not manual or switched-off ones, and not twice', function () use ($ticker, $runner, $projects, $proj, $db) {
    $now = mktime(10, 5, 0, 12, 14, 2026);
    Clock::$now = $now;
    $started = $ticker->Tick($now);
    check(array_column($started, 1) === ['tick', 'fail'], json_encode($started));
    waitFor(fn() => !array_filter($projects->Get($proj)['jobs'], fn($j) => $j['running']));
    check($projects->Get($proj)['jobs'][1]['last']['exit_code'] === 3, 'exit code');
    check($ticker->Tick($now + 30) === [], 'not again in the same minute');
    $projects->SetAuto($proj, false);
    check($ticker->Tick($now + 600) === [], 'auto off');
    $projects->SetAuto($proj, true);
    $db->Set('paused', true);
    check($ticker->Tick($now + 600) === [], 'paused');
    $db->Set('paused', false);
    Clock::$now = null;
});

test('a running job can be stopped; a timeout stops it', function () use ($runner, $proj) {
    $data = json_decode(file_get_contents("$proj/xe-cron.json"), true);
    file_put_contents("$proj/bin/slow.php", '<?php echo "start\n"; sleep(30);');
    $data['jobs'][] = ['id' => 'slow', 'run' => ['php', 'bin/slow.php'], 'manual' => true, 'timeout' => 1];
    file_put_contents("$proj/xe-cron.json", json_encode($data));
    global $projects;
    $projects->Approve($proj, $projects->Get($proj)['hash']);
    $id = $runner->Spawn($proj, 'slow', 'manual');
    waitFor(fn() => $runner->Run($id)['ended_at'] !== null);
    check(str_contains($runner->Run($id)['output'], 'stopped after 1 s'), 'timeout');
    $data['jobs'][4]['timeout'] = 60;
    file_put_contents("$proj/xe-cron.json", json_encode($data));
    $projects->Approve($proj, $projects->Get($proj)['hash']);
    $id = $runner->Spawn($proj, 'slow', 'manual');
    waitFor(fn() => str_contains((string)$runner->Run($id)['output'], 'start') || $projects->Get($proj)['jobs'][3]['running']);
    try { $runner->Spawn($proj, 'slow', 'manual'); check(false, 'twice'); } catch (\InvalidArgumentException) { }
    $runner->Stop($id);
    $r = $runner->Run($id);
    check($r['ended_at'] !== null && str_contains($r['output'], 'stopped by you'));
    waitFor(fn() => !$projects->Get($proj)['jobs'][3]['running']);
});

test('the router: state, POSTs need the header, run by hand', function () use ($tmp, $data, $proj) {
    $port = 18000 + getmypid() % 1000;
    $root = dirname(__DIR__);
    $env = ['XECRON_DATA' => $data, 'XECRON_XEDEV' => "$tmp/xedev.sqlite", 'PATH' => getenv('PATH')];
    $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$root/public", "$root/public/index.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p, null, $env);
    try
    {
        $get = function (string $path) use ($port) { return @file_get_contents("http://127.0.0.1:$port$path"); };
        waitFor(fn() => $get('/api/state') !== false, 5);
        $s = json_decode($get('/api/state'), true);
        check($s['projects'][0]['name'] === 'Shop' && $s['projects'][0]['approved'], 'state');
        $post = function (string $path, array $body, bool $header = true) use ($port) {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true, 'content' => json_encode($body),
                'header' => "Content-Type: application/json\r\n" . ($header ? "X-Xe-Cron: 1\r\n" : '')]]);
            $out = file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
            return [(int)explode(' ', $http_response_header[0])[1], json_decode($out, true)];
        };
        check($post('/api/run', ['path' => $proj, 'job' => 'fill'], false)[0] === 403, 'no header');
        [$code, $r] = $post('/api/run', ['path' => $proj, 'job' => 'fill']);
        check($code === 200 && $r['run'] > 0, json_encode($r));
        waitFor(fn() => json_decode($get("/api/runs/{$r['run']}"), true)['run']['ended_at'] !== null);
        check($post('/api/run', ['path' => "$tmp/none", 'job' => 'x'])[0] === 422, 'unknown folder');
        check(str_contains((string)$get('/'), 'xe-cron'), 'page');
    }
    finally
    {
        proc_terminate($srv);
        proc_close($srv);
    }
    // The clock and runs it started must not keep the server's port (they'd block the app's next start).
    usleep(300_000);
    $sock = @stream_socket_server("tcp://127.0.0.1:$port", $no, $err);
    check($sock !== false, "port still taken: $err");
    fclose($sock);
    waitFor(fn() => !XeCron\Ticker::Running($data), 5);
});

test('the clock watches the server, whichever of its processes answers', function () use ($tmp) {
    file_put_contents("$tmp/pid.php", '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . '; usleep(20000); echo getmypid(), " ", XeCron\Runner::Server();');
    foreach ([1, 4] as $workers)
    {
        $port = 19000 + getmypid() % 1000 + $workers;
        $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$tmp/pid.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p, null, $workers > 1 ? ['PHP_CLI_SERVER_WORKERS' => (string)$workers] : []);
        try
        {
            $pid = proc_get_status($srv)['pid'];
            waitFor(fn() => @file_get_contents("http://127.0.0.1:$port/") !== false, 5);
            $by = [];
            // Requests at the same time, until the server itself and (with workers) one of them have answered.
            waitFor(function () use (&$by, $port, $pid, $workers) {
                $open = [];
                for ($i = 0; $i < 8; $i++)
                    fwrite($open[] = stream_socket_client("tcp://127.0.0.1:$port"), "GET / HTTP/1.0\r\n\r\n");
                foreach ($open as $c)
                {
                    [$answered, $server] = explode(' ', trim(explode("\r\n\r\n", stream_get_contents($c))[1]));
                    check((int)$server === $pid, "process $answered took $server for the server $pid");
                    $by[$answered] = true;
                }
                return isset($by[$pid]) && ($workers === 1 || count($by) > 1);
            });
        }
        finally
        {
            proc_terminate($srv);
            proc_close($srv);
        }
    }
});

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
