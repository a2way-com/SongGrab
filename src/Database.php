<?php

namespace SongGrab;

use RuntimeException;
use SQLite3;

/**
 * SQLite connection and schema for SongGrab's job queue.
 *
 * The web server and the worker are separate processes sharing this file, so
 * WAL mode and a busy timeout are required. SQLite3 is used instead of PDO so
 * the app also runs on a static PHP CLI build without pdo_sqlite.
 */
final class Database
{
    private SQLite3 $db;

    public function __construct(string $path)
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
            throw new RuntimeException("cannot create {$dir}");
        }

        $this->db = new SQLite3($path);
        $this->db->enableExceptions(true);
        $this->db->busyTimeout(5000);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->migrate();
    }

    public function db(): SQLite3
    {
        return $this->db;
    }

    private function migrate(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                url TEXT NOT NULL,
                title TEXT NOT NULL DEFAULT '',
                kind TEXT NOT NULL DEFAULT 'video',
                status TEXT NOT NULL DEFAULT 'queued',
                error TEXT,
                created_at INTEGER NOT NULL,
                started_at INTEGER,
                finished_at INTEGER
            );

            CREATE TABLE IF NOT EXISTS items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id INTEGER NOT NULL REFERENCES jobs(id) ON DELETE CASCADE,
                position INTEGER NOT NULL DEFAULT 0,
                video_id TEXT,
                url TEXT NOT NULL,
                title TEXT NOT NULL DEFAULT '',
                album TEXT NOT NULL DEFAULT '',
                artists TEXT NOT NULL DEFAULT '[]',
                status TEXT NOT NULL DEFAULT 'queued',
                error TEXT,
                file TEXT,
                created_at INTEGER NOT NULL,
                started_at INTEGER,
                finished_at INTEGER
            );

            CREATE INDEX IF NOT EXISTS idx_items_job ON items(job_id, position, id);
            CREATE INDEX IF NOT EXISTS idx_items_video ON items(video_id, status);
            CREATE INDEX IF NOT EXISTS idx_jobs_status ON jobs(status, id);
            SQL);
    }
}
