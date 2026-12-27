<?php

namespace SongGrab;

use RuntimeException;
use SQLite3;
use SQLite3Stmt;
use Throwable;

/**
 * Persistent job and track queue on top of SQLite.
 *
 * Jobs move queued -> running -> completed | partial | failed. Items move
 * queued -> resolving -> downloading -> tagging -> done | skipped | failed.
 */
final class JobStore
{
    private const JOB_FIELDS = ['title', 'kind', 'status', 'error', 'started_at', 'finished_at'];

    private const ITEM_FIELDS = ['video_id', 'url', 'title', 'album', 'artists', 'status', 'error', 'file', 'started_at', 'finished_at'];

    public function __construct(private readonly Database $database) {}

    public function createJob(string $url, string $kind, string $title = ''): array
    {
        $this->execute(
            'INSERT INTO jobs (url, title, kind, status, created_at) VALUES (:url, :title, :kind, :status, :created_at)',
            ['url' => $url, 'title' => $title, 'kind' => $kind, 'status' => 'queued', 'created_at' => time()],
        );

        return $this->getJob((int) $this->db()->lastInsertRowID()) ?? throw new RuntimeException('job was not created');
    }

    public function findActiveJobByUrl(string $url): ?array
    {
        $row = $this->fetchOne(
            "SELECT id FROM jobs WHERE url = :url AND status IN ('queued', 'running') ORDER BY id LIMIT 1",
            ['url' => $url],
        );

        return $row === null ? null : $this->getJob((int) $row['id']);
    }

    /**
     * Reuse an already queued or running job for the same URL instead of
     * downloading the link twice.
     */
    public function findOrCreateJob(string $url, string $kind, string $title = ''): array
    {
        return $this->findActiveJobByUrl($url) ?? $this->createJob($url, $kind, $title);
    }

    public function getJob(int $id): ?array
    {
        $row = $this->fetchOne('SELECT * FROM jobs WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            return null;
        }

        $items = $this->fetchAll('SELECT * FROM items WHERE job_id = :id ORDER BY position, id', ['id' => $id]);

        return $this->presentJob($row, $items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listJobs(int $limit = 25): array
    {
        $limit = max(1, min(100, $limit));
        $jobs = $this->fetchAll("SELECT * FROM jobs ORDER BY id DESC LIMIT {$limit}");

        return array_map(function (array $row): array {
            $items = $this->fetchAll('SELECT * FROM items WHERE job_id = :id ORDER BY position, id', ['id' => (int) $row['id']]);

            return $this->presentJob($row, $items);
        }, $jobs);
    }

    public function claimNextJob(): ?array
    {
        $db = $this->db();
        $db->exec('BEGIN IMMEDIATE');

        try {
            $row = $this->fetchOne("SELECT id FROM jobs WHERE status = 'queued' ORDER BY id LIMIT 1");
            if ($row === null) {
                $db->exec('COMMIT');

                return null;
            }

            $this->execute(
                "UPDATE jobs SET status = 'running', error = NULL, started_at = COALESCE(started_at, :now), finished_at = NULL WHERE id = :id AND status = 'queued'",
                ['now' => time(), 'id' => (int) $row['id']],
            );
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            $db->exec('ROLLBACK');

            throw $e;
        }

        return $this->getJob((int) $row['id']);
    }

    public function addItem(int $jobId, string $url, ?string $videoId, string $title, int $position): int
    {
        $this->execute(
            'INSERT INTO items (job_id, position, video_id, url, title, created_at) VALUES (:job_id, :position, :video_id, :url, :title, :created_at)',
            [
                'job_id' => $jobId,
                'position' => $position,
                'video_id' => $videoId,
                'url' => $url,
                'title' => $title,
                'created_at' => time(),
            ],
        );

        return (int) $this->db()->lastInsertRowID();
    }

    public function hasItems(int $jobId): bool
    {
        $row = $this->fetchOne('SELECT COUNT(*) AS n FROM items WHERE job_id = :id', ['id' => $jobId]);

        return $row !== null && (int) $row['n'] > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function nextQueuedItem(int $jobId): ?array
    {
        $row = $this->fetchOne(
            "SELECT * FROM items WHERE job_id = :job_id AND status = 'queued' ORDER BY position, id LIMIT 1",
            ['job_id' => $jobId],
        );
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'job_id' => (int) $row['job_id'],
            'position' => (int) $row['position'],
            'video_id' => $row['video_id'],
            'url' => $row['url'],
            'title' => $row['title'],
            'album' => $row['album'],
            'artists' => $this->decodeArtists($row['artists']),
            'status' => $row['status'],
            'error' => $row['error'],
            'file' => $row['file'],
        ];
    }

    public function updateJob(int $id, array $fields): void
    {
        $this->updateRow('jobs', self::JOB_FIELDS, $id, $fields);
    }

    public function updateItem(int $id, array $fields): void
    {
        $this->updateRow('items', self::ITEM_FIELDS, $id, $fields);
    }

    public function failJob(int $jobId, string $error): void
    {
        $this->updateJob($jobId, [
            'status' => 'failed',
            'error' => $error,
            'finished_at' => time(),
        ]);
    }

    /**
     * Give the job its final status once no queued items remain.
     */
    public function completeJob(int $jobId): void
    {
        $items = $this->fetchAll('SELECT status FROM items WHERE job_id = :id', ['id' => $jobId]);
        $failed = 0;
        $completed = 0;
        foreach ($items as $item) {
            if ($item['status'] === 'failed') {
                $failed++;
            } elseif (in_array($item['status'], ['done', 'skipped'], true)) {
                $completed++;
            }
        }

        if ($items === []) {
            $status = 'failed';
        } elseif ($failed > 0 && $completed > 0) {
            $status = 'partial';
        } elseif ($failed > 0) {
            $status = 'failed';
        } else {
            $status = 'completed';
        }

        $this->updateJob($jobId, ['status' => $status, 'finished_at' => time()]);
    }

    public function resetJobForRetry(int $jobId): bool
    {
        $job = $this->fetchOne('SELECT id, status FROM jobs WHERE id = :id', ['id' => $jobId]);
        if ($job === null || in_array($job['status'], ['queued', 'running'], true)) {
            return false;
        }

        $failed = $this->fetchOne("SELECT COUNT(*) AS n FROM items WHERE job_id = :id AND status = 'failed'", ['id' => $jobId]);
        $failedCount = $failed === null ? 0 : (int) $failed['n'];
        if ($failedCount === 0 && $job['status'] !== 'failed') {
            return false;
        }

        $now = time();
        $this->execute(
            "UPDATE items SET status = 'queued', error = NULL, started_at = NULL, finished_at = NULL WHERE job_id = :id AND status = 'failed'",
            ['id' => $jobId],
        );
        $this->updateJob($jobId, [
            'status' => 'queued',
            'error' => null,
            'started_at' => null,
            'finished_at' => null,
        ]);

        return true;
    }

    /**
     * The most recent finished copy of a video, used to avoid downloading the
     * same link twice while its file is still in OUTPUT_DIR.
     *
     * @return array<string, mixed>|null
     */
    public function findCompletedItemByVideoId(string $videoId, int $excludeItemId = 0): ?array
    {
        $row = $this->fetchOne(
            "SELECT * FROM items WHERE video_id = :video_id AND id != :exclude AND status IN ('done', 'skipped') AND file IS NOT NULL AND file != '' ORDER BY id DESC LIMIT 1",
            ['video_id' => $videoId, 'exclude' => $excludeItemId],
        );
        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'file' => (string) $row['file'],
            'title' => (string) $row['title'],
        ];
    }

    /**
     * On worker start, put anything that was mid-flight back in the queue.
     */
    public function recoverInterrupted(): void
    {
        $this->execute(
            "UPDATE items SET status = 'queued', error = NULL, started_at = NULL, finished_at = NULL WHERE status IN ('resolving', 'downloading', 'tagging')",
        );
        $this->execute(
            "UPDATE jobs SET status = 'queued', started_at = NULL, finished_at = NULL WHERE status = 'running'",
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function presentJob(array $row, array $items): array
    {
        $presented = [];
        $counts = ['total' => count($items), 'done' => 0, 'skipped' => 0, 'failed' => 0, 'pending' => 0];
        foreach ($items as $item) {
            $status = (string) $item['status'];
            if ($status === 'done') {
                $counts['done']++;
            } elseif ($status === 'skipped') {
                $counts['skipped']++;
            } elseif ($status === 'failed') {
                $counts['failed']++;
            } else {
                $counts['pending']++;
            }

            $presented[] = [
                'id' => (int) $item['id'],
                'position' => (int) $item['position'],
                'video_id' => $item['video_id'],
                'url' => (string) $item['url'],
                'title' => (string) $item['title'],
                'album' => (string) $item['album'],
                'artists' => $this->decodeArtists($item['artists']),
                'status' => $status,
                'error' => $item['error'],
                'file' => $item['file'],
            ];
        }

        return [
            'id' => (int) $row['id'],
            'url' => (string) $row['url'],
            'title' => (string) $row['title'],
            'kind' => (string) $row['kind'],
            'status' => (string) $row['status'],
            'error' => $row['error'],
            'created_at' => (int) $row['created_at'],
            'started_at' => $row['started_at'] === null ? null : (int) $row['started_at'],
            'finished_at' => $row['finished_at'] === null ? null : (int) $row['finished_at'],
            'counts' => $counts,
            'items' => $presented,
        ];
    }

    /**
     * @return list<string>
     */
    private function decodeArtists(mixed $artists): array
    {
        $decoded = json_decode((string) $artists, true);
        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, 'is_string'));
    }

    /**
     * @param  list<string>  $allowed
     * @param  array<string, mixed>  $fields
     */
    private function updateRow(string $table, array $allowed, int $id, array $fields): void
    {
        $sets = [];
        $params = ['id' => $id];
        foreach ($fields as $field => $value) {
            if (! in_array($field, $allowed, true)) {
                continue;
            }
            if ($field === 'artists' && is_array($value)) {
                $value = json_encode(array_values($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $sets[] = "{$field} = :{$field}";
            $params[$field] = $value;
        }
        if ($sets === []) {
            return;
        }

        $this->execute("UPDATE {$table} SET ".implode(', ', $sets).' WHERE id = :id', $params);
    }

    private function db(): SQLite3
    {
        return $this->database->db();
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function execute(string $sql, array $params = []): void
    {
        $stmt = $this->db()->prepare($sql);
        $this->bind($stmt, $params);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->db()->prepare($sql);
        $this->bind($stmt, $params);
        $result = $stmt->execute();
        $row = $result->fetchArray(SQLITE3_ASSOC);
        $result->finalize();
        $stmt->close();

        return is_array($row) ? $row : null;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->db()->prepare($sql);
        $this->bind($stmt, $params);
        $result = $stmt->execute();
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = $row;
        }
        $result->finalize();
        $stmt->close();

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function bind(SQLite3Stmt $stmt, array $params): void
    {
        foreach ($params as $key => $value) {
            if ($value === null) {
                $stmt->bindValue($key, null, SQLITE3_NULL);
            } elseif (is_int($value)) {
                $stmt->bindValue($key, $value, SQLITE3_INTEGER);
            } else {
                $stmt->bindValue($key, (string) $value, SQLITE3_TEXT);
            }
        }
    }
}
