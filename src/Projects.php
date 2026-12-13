<?php

namespace XeCron;

/**
 * The projects xe-cron looks after, in two groups: **dev** = the projects open in xe-developer (read from its database,
 * never written) and **live** = folders the person added here (a live copy, another site). A project shows when its
 * folder has an xe-cron.json. Nothing in a project runs until the person approves its jobs; a changed list of commands
 * or schedules (`Manifest` hash) needs approving again.
 */
final class Projects
{
    /** Tests and people working outside phpxe-desktop point this at another xe-developer database. */
    public static ?string $xeDeveloperDb = null;

    public function __construct(private Db $db)
    {
    }

    /** xe-developer's database: XECRON_XEDEV, else its data folder ($XDG_DATA_HOME/com.acidtumbleweed.xedeveloper). */
    public static function XeDeveloperDb(): string
    {
        if (self::$xeDeveloperDb !== null)
            return self::$xeDeveloperDb;
        if ($env = getenv('XECRON_XEDEV'))
            return $env;
        $data = getenv('XDG_DATA_HOME') ?: rtrim((string)getenv('HOME'), '/') . '/.local/share';
        return "$data/com.acidtumbleweed.xedeveloper/xe-developer.sqlite";
    }

    /** The folders xe-developer has open, most recently opened first ([] when it isn't installed). */
    public static function DevFolders(): array
    {
        $file = self::XeDeveloperDb();
        if (!is_file($file))
            return [];
        try
        {
            $db = new \SQLite3($file, SQLITE3_OPEN_READONLY);
            $db->busyTimeout(2000);
            $r = @$db->query('SELECT path FROM projects ORDER BY opened_at DESC');
            $out = [];
            while ($r && ($row = $r->fetchArray(SQLITE3_ASSOC)))
                if (is_string($row['path']) && is_dir($row['path']))
                    $out[] = $row['path'];
            $db->close();
            return $out;
        }
        catch (\Throwable)
        {
            return [];
        }
    }

    public function LiveFolders(): array
    {
        return array_column($this->db->All('SELECT path FROM folders ORDER BY added_at'), 'path');
    }

    public function AddFolder(string $path): string
    {
        $real = realpath(trim($path));
        if ($real === false || !is_dir($real))
            throw new \InvalidArgumentException("There's no folder at $path.");
        if (!is_file("$real/" . Manifest::FILE))
            throw new \InvalidArgumentException("$real has no " . Manifest::FILE . ' listing its jobs.');
        $this->db->Run('INSERT OR IGNORE INTO folders (path, added_at) VALUES (?, ?)', [$real, Clock::Stamp()]);
        return $real;
    }

    public function RemoveFolder(string $path): void
    {
        $this->db->Run('DELETE FROM folders WHERE path = ?', [$path]);
    }

    /**
     * Every project with an xe-cron.json: [path, group (dev|live), name, jobs (each with its last run and whether it's
     * running), problems, approved (the current list), changed (approved once, changed since), auto].
     */
    public function All(): array
    {
        $out = [];
        $seen = [];
        foreach ([['dev', self::DevFolders()], ['live', $this->LiveFolders()]] as [$group, $folders])
            foreach ($folders as $path)
            {
                if (isset($seen[$path]))
                    continue;
                $seen[$path] = true;
                $p = $this->Get($path, $group);
                if ($p !== null)
                    $out[] = $p;
            }
        return $out;
    }

    /** One project, or null when its folder has no xe-cron.json (and isn't one of the added folders). */
    public function Get(string $path, ?string $group = null): ?array
    {
        $group ??= in_array($path, self::DevFolders(), true) ? 'dev' : (in_array($path, $this->LiveFolders(), true) ? 'live' : null);
        if ($group === null)
            return null;
        $m = Manifest::Read($path);
        if (!$m['found'] && $group === 'dev')
            return null;
        $state = $this->db->One('SELECT approved_hash, auto FROM projects WHERE path = ?', [$path]);
        $approved = $state !== null && $m['hash'] !== null && $state['approved_hash'] === $m['hash'];
        $jobs = [];
        foreach ($m['jobs'] as $j)
        {
            $last = $this->db->One('SELECT id, trigger, started_at, ended_at, exit_code, pid FROM runs WHERE path = ? AND job = ? ORDER BY id DESC LIMIT 1', [$path, $j['id']]);
            $j['last'] = $last;
            $j['running'] = $last !== null && $last['ended_at'] === null && Runner::Alive((int)$last['pid']);
            $jobs[] = $j;
        }
        return ['path' => $path, 'group' => $group, 'name' => $m['name'] ?? basename($path), 'jobs' => $jobs,
            'problems' => $m['problems'], 'found' => $m['found'], 'hash' => $m['hash'], 'approved' => $approved,
            'changed' => $state !== null && $state['approved_hash'] !== null && !$approved,
            'auto' => $state === null ? true : (bool)$state['auto']];
    }

    /** Approves the jobs as they are now ($hash = what the person saw, so a list changed meanwhile isn't approved). */
    public function Approve(string $path, string $hash): void
    {
        $p = $this->Get($path) ?? throw new \InvalidArgumentException('xe-cron doesn\'t look after that folder.');
        if ($p['hash'] !== $hash)
            throw new \InvalidArgumentException('Its jobs changed since you looked: check them again.');
        $this->db->Run('INSERT INTO projects (path, approved_hash) VALUES (?, ?) ON CONFLICT(path) DO UPDATE SET approved_hash = excluded.approved_hash', [$path, $hash]);
    }

    public function Revoke(string $path): void
    {
        $this->db->Run('UPDATE projects SET approved_hash = NULL WHERE path = ?', [$path]);
    }

    public function SetAuto(string $path, bool $on): void
    {
        $this->db->Run('INSERT INTO projects (path, auto) VALUES (?, ?) ON CONFLICT(path) DO UPDATE SET auto = excluded.auto', [$path, $on ? 1 : 0]);
    }
}
