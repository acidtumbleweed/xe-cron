<?php

/*
 * xe-cron's front controller.
 *   GET  /                    the page (drawn by app.js from /api/state)
 *   GET  /start               phpxe-desktop's background.onStart: starts the minute clock (bin/worker.php loop)
 *   GET  /api/state           projects (dev = xe-developer's, live = added folders), their jobs, the clock
 *   GET  /api/runs?path=&job= a job's recent runs; GET /api/runs/{id} one run with its output
 *   POST /api/run {path, job}, /api/runs/{id}/stop, /api/approve {path, hash}, /api/revoke {path},
 *        /api/auto {path, on}, /api/folders {path}, /api/folders/remove {path}, /api/settings {paused?, php?, autostart?}
 *   POSTs need header X-Xe-Cron: 1 (a page elsewhere can't send it without asking first).
 * Outside phpxe-desktop: XECRON_DATA = the data folder, XECRON_XEDEV = xe-developer's database.
 */

use Phpxe\Desktop\Desktop;
use XeCron\Db;
use XeCron\Projects;
use XeCron\Runner;
use XeCron\Ticker;
use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Assembly\Pipeline\Import\PhpImporter;

// Under php -S (working on the page), files in public/ are served as they are.
if (PHP_SAPI === 'cli-server' && preg_match('~^/[\w./-]+\.(css|js|png)$~', (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), $f)
    && !str_contains($f[0], '..') && is_file(__DIR__ . $f[0]))
    return false;

require __DIR__ . '/../vendor/autoload.php';

$desktop = class_exists(Desktop::class) && Desktop::IsDesktop();
$dataDir = $desktop ? Desktop::DataDir() : (getenv('XECRON_DATA') ?: __DIR__ . '/../storage/data');
@mkdir($dataDir, 0700, true);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$db = new Db("$dataDir/xe-cron.sqlite");
$projects = new Projects($db);
$runner = new Runner($db, $projects, $dataDir);

/** Starts the minute clock unless it runs; it lives as long as this server (our parent: php -S). */
$startClock = function () use ($dataDir) {
    if (!Ticker::Running($dataDir))
        // The server's own process: with PHP_CLI_SERVER_WORKERS the workers' parent, else this process.
        Runner::Background('loop', [$dataDir, (string)((int)getenv('PHP_CLI_SERVER_WORKERS') > 1 && function_exists('posix_getppid') ? posix_getppid() : getmypid())]);
};

$tray = function () use ($desktop, $db, $projects) {
    if (!$desktop)
        return;
    $failed = 0;
    $n = 0;
    foreach ($projects->All() as $p)
        foreach ($p['jobs'] as $j)
        {
            $n++;
            if (($j['last']['exit_code'] ?? 0) !== 0 && ($j['last']['ended_at'] ?? null) !== null)
                $failed++;
        }
    $tip = 'xe-cron · ' . ($db->Get('paused', false) ? 'paused' : "$n jobs") . ($failed ? " · $failed failed" : '');
    try { Desktop::SetTray($tip, $failed > 0); } catch (\Throwable) { }
};

if ($method === 'GET' && $path === '/start')
{
    $startClock();
    $tray();
    json_out(['ok' => true]);
}

if (str_starts_with($path, '/api/'))
{
    try
    {
        if ($method === 'POST')
        {
            if (($_SERVER['HTTP_X_XE_CRON'] ?? '') !== '1')
                json_out(['error' => 'Not from xe-cron\'s window.'], 403);
            $in = json_decode((string)file_get_contents('php://input', false, null, 0, 100_000), true) ?: [];
            $str = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : throw new \InvalidArgumentException("Missing $k.");
            switch (true)
            {
                case $path === '/api/run':
                    json_out(['run' => $runner->Spawn($str('path'), $str('job'), 'manual')]);
                case (bool)preg_match('~^/api/runs/(\d+)/stop$~', $path, $m):
                    $runner->Stop((int)$m[1]);
                    json_out(['ok' => true]);
                case $path === '/api/approve':
                    $projects->Approve($str('path'), $str('hash'));
                    $startClock();
                    json_out(['ok' => true]);
                case $path === '/api/revoke':
                    $projects->Revoke($str('path'));
                    json_out(['ok' => true]);
                case $path === '/api/auto':
                    $projects->SetAuto($str('path'), (bool)($in['on'] ?? false));
                    json_out(['ok' => true]);
                case $path === '/api/folders':
                    json_out(['path' => $projects->AddFolder($str('path'))]);
                case $path === '/api/folders/remove':
                    $projects->RemoveFolder($str('path'));
                    json_out(['ok' => true]);
                case $path === '/api/settings':
                    if (array_key_exists('paused', $in))
                        $db->Set('paused', (bool)$in['paused']);
                    if (array_key_exists('autostart', $in) && $desktop)
                        Desktop::Autostart((bool)$in['autostart']);
                    if (array_key_exists('php', $in))
                    {
                        $php = trim((string)$in['php']);
                        if ($php !== '' && !is_executable($php))
                            throw new \InvalidArgumentException("$php isn't a program.");
                        $db->Set('php', $php);
                    }
                    $tray();
                    json_out(['ok' => true]);
            }
        }
        else
        {
            switch (true)
            {
                case $path === '/api/state':
                    $runner->Sweep();
                    $all = $projects->All();
                    $startClock();
                    $auto = null;
                    if ($desktop)
                        try { $auto = Desktop::Autostart(); } catch (\Throwable) { }
                    json_out(['projects' => $all, 'autostart' => $auto, 'home' => rtrim((string)getenv('HOME'), '/'), 'paused' => (bool)$db->Get('paused', false), 'clock' => Ticker::Running($dataDir),
                        'ticked_at' => $db->Get('ticked_at'), 'php' => $runner->Php(), 'php_setting' => (string)$db->Get('php', ''),
                        'xedev' => is_file(Projects::XeDeveloperDb()), 'desktop' => $desktop]);
                case $path === '/api/runs':
                    json_out(['runs' => $runner->Runs((string)($_GET['path'] ?? ''), (string)($_GET['job'] ?? ''))]);
                case (bool)preg_match('~^/api/runs/(\d+)$~', $path, $m):
                    json_out(['run' => $runner->Run((int)$m[1]) ?? json_out(['error' => 'No such run.'], 404)]);
            }
        }
        json_out(['error' => 'No such thing.'], 404);
    }
    catch (\InvalidArgumentException $e)
    {
        json_out(['error' => $e->getMessage()], 422);
    }
}

if ($method !== 'GET' || $path !== '/')
    json_out(['error' => 'No such thing.'], 404);
if (!is_file(dirname(__DIR__) . '/build/index.php'))
{
    http_response_code(500);
    echo 'Run composer build first.';
    exit;
}
$tray();
header('Cache-Control: no-store');
(new AssemblyLoader(dirname(__DIR__) . '/build', new PhpImporter()))->Context('index')->Execute();
