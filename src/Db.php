<?php

namespace XeCron;

/**
 * xe-cron's SQLite database (xe-cron.sqlite in its data folder), through the sqlite3 extension. WAL + a busy timeout:
 * the window's PHP workers, the ticker and running jobs all write to it.
 */
final class Db
{
    public const VERSION = 1;
    public \SQLite3 $db;

    public function __construct(string $file)
    {
        @mkdir(dirname($file), 0700, true);
        $this->db = new \SQLite3($file);
        @chmod($file, 0600);
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(10000);
        $this->db->exec('PRAGMA journal_mode = WAL');
        if ((int)$this->db->querySingle('PRAGMA user_version') < 1)
            $this->db->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS folders (path TEXT PRIMARY KEY, label TEXT NOT NULL DEFAULT '', added_at TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS projects (
                    path TEXT PRIMARY KEY,
                    approved_hash TEXT,
                    auto INTEGER NOT NULL DEFAULT 1
                );
                CREATE TABLE IF NOT EXISTS runs (
                    id INTEGER PRIMARY KEY,
                    path TEXT NOT NULL,
                    job TEXT NOT NULL,
                    trigger TEXT NOT NULL,
                    pid INTEGER,
                    started_at TEXT NOT NULL,
                    ended_at TEXT,
                    exit_code INTEGER,
                    output TEXT NOT NULL DEFAULT ''
                );
                CREATE INDEX IF NOT EXISTS runs_job ON runs (path, job, id);
                PRAGMA user_version = 1;
                SQL);
    }

    public function All(string $sql, array $args = []): array
    {
        $r = $this->Run($sql, $args);
        $rows = [];
        while ($row = $r->fetchArray(SQLITE3_ASSOC))
            $rows[] = $row;
        return $rows;
    }

    public function One(string $sql, array $args = []): ?array
    {
        return $this->All($sql, $args)[0] ?? null;
    }

    public function Run(string $sql, array $args = []): \SQLite3Result
    {
        $st = $this->db->prepare($sql);
        foreach ($args as $k => $v)
            $st->bindValue(is_int($k) ? $k + 1 : ":$k", $v, match (true) { is_int($v) => SQLITE3_INTEGER, $v === null => SQLITE3_NULL, default => SQLITE3_TEXT });
        return $st->execute();
    }

    public function Get(string $key, mixed $default = null): mixed
    {
        $v = $this->db->querySingle('SELECT value FROM settings WHERE key = ' . "'" . \SQLite3::escapeString($key) . "'");
        return $v === null ? $default : json_decode($v, true);
    }

    public function Set(string $key, mixed $value): void
    {
        $this->Run('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', [$key, json_encode($value)]);
    }
}
