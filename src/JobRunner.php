<?php

namespace SongGrab;

use Closure;
use RuntimeException;
use Songbook\Engine\Song;
use Songbook\Engine\TrackProcessor;
use Throwable;

/**
 * Claims queued jobs, expands playlists, and walks each item through probing,
 * downloading and tagging. Run by bin/worker.php, never by the web server.
 */
final class JobRunner
{
    public function __construct(
        private readonly Config $config,
        private readonly JobStore $jobs,
        private readonly YouTubeMetadata $youtube,
        private readonly TrackDownloader $downloader,
        private readonly ?Closure $logger = null,
    ) {}

    /**
     * Process one queued job. Returns false when the queue is empty.
     */
    public function runNext(): bool
    {
        $job = $this->jobs->claimNextJob();
        if ($job === null) {
            return false;
        }

        $jobId = (int) $job['id'];
        $this->log("job #{$jobId} started: {$job['url']}");

        try {
            if (! $this->jobs->hasItems($jobId)) {
                $this->expand($job);
            }
        } catch (Throwable $e) {
            $message = self::cleanError($e->getMessage());
            $this->jobs->failJob($jobId, $message);
            $this->log("job #{$jobId} failed: {$message}");

            return true;
        }

        while (($item = $this->jobs->nextQueuedItem($jobId)) !== null) {
            $this->processItem($job, $item);
        }

        $this->jobs->completeJob($jobId);
        $finished = $this->jobs->getJob($jobId);
        if ($finished !== null) {
            $this->log(sprintf(
                'job #%d %s (%d done, %d skipped, %d failed)',
                $jobId,
                $finished['status'],
                $finished['counts']['done'],
                $finished['counts']['skipped'],
                $finished['counts']['failed'],
            ));
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function expand(array $job): void
    {
        $jobId = (int) $job['id'];
        $link = YouTubeLink::parse((string) $job['url']);

        if ($link->kind === 'playlist') {
            $playlist = $this->youtube->playlist($link->canonical);
            if ($playlist['entries'] === []) {
                throw new RuntimeException('No playable videos were found in this playlist.');
            }
            if ($playlist['title'] !== '') {
                $this->jobs->updateJob($jobId, ['title' => $playlist['title']]);
                $job['title'] = $playlist['title'];
            }
            foreach ($playlist['entries'] as $position => $entry) {
                $this->jobs->addItem(
                    $jobId,
                    $entry['url'],
                    $entry['video_id'],
                    $entry['title'],
                    $position,
                );
            }
            $this->log("job #{$jobId} expanded to ".count($playlist['entries']).' track(s)');

            return;
        }

        $videoId = $link->videoId;
        if ($videoId === null) {
            throw new RuntimeException('This link does not point to a video.');
        }
        $this->jobs->addItem($jobId, YouTubeLink::watchUrl($videoId), $videoId, '', 0);
    }

    /**
     * @param  array<string, mixed>  $job
     * @param  array<string, mixed>  $item
     */
    private function processItem(array $job, array $item): void
    {
        $jobId = (int) $job['id'];
        $itemId = (int) $item['id'];
        $videoId = is_string($item['video_id'] ?? null) ? $item['video_id'] : '';

        if ($videoId === '') {
            $this->failItem($jobId, $itemId, 'This item has no video ID.');

            return;
        }

        $existing = $this->jobs->findCompletedItemByVideoId($videoId, $itemId);
        if ($existing !== null && is_file($this->outputPath($existing['file']))) {
            $existingTitle = $item['title'] !== '' ? $item['title'] : $existing['title'];
            $this->jobs->updateItem($itemId, [
                'status' => 'skipped',
                'file' => $existing['file'],
                'error' => null,
                'title' => $existingTitle,
                'started_at' => time(),
                'finished_at' => time(),
            ]);
            if ($job['kind'] === 'video' && $job['title'] === '' && $existingTitle !== '') {
                $this->jobs->updateJob($jobId, ['title' => $existingTitle]);
                $job['title'] = $existingTitle;
            }
            $this->log("job #{$jobId} {$videoId} skipped; already in OUTPUT_DIR as {$existing['file']}");

            return;
        }

        $this->jobs->updateItem($itemId, [
            'status' => 'resolving',
            'error' => null,
            'started_at' => time(),
            'finished_at' => null,
        ]);

        try {
            $url = is_string($item['url']) && $item['url'] !== '' ? $item['url'] : YouTubeLink::watchUrl($videoId);
            $seed = $this->youtube->seed($url, $videoId);

            $title = trim($seed['title']);
            if ($title === '') {
                $title = $item['title'] !== '' ? $item['title'] : $videoId;
            }
            $album = trim($seed['album']);
            $artists = [];
            foreach ($seed['artists'] as $artist) {
                $artist = trim((string) $artist);
                if ($artist !== '') {
                    $artists[] = $artist;
                }
            }
            $artists = array_values(array_unique($artists));

            $this->jobs->updateItem($itemId, [
                'title' => $title,
                'album' => $album,
                'artists' => $artists,
            ]);
            if ($job['kind'] === 'video' && $job['title'] === '') {
                $this->jobs->updateJob($jobId, ['title' => $title]);
                $job['title'] = $title;
            }

            $song = Song::fromMetadata($videoId, $title, $album, $artists);
            $result = $this->downloader->process($song, function (string $stage) use ($itemId): void {
                $this->jobs->updateItem($itemId, [
                    'status' => $stage === TrackProcessor::STAGE_DOWNLOADING ? 'downloading' : 'tagging',
                ]);
            });

            if (! $result->ok) {
                throw new RuntimeException($result->error ?? 'processing failed');
            }

            $this->jobs->updateItem($itemId, [
                'status' => 'done',
                'file' => $result->file,
                'error' => null,
                'finished_at' => time(),
            ]);
            $this->log("job #{$jobId} {$videoId} done: {$result->file}");
        } catch (Throwable $e) {
            $this->failItem($jobId, $itemId, $e->getMessage());
        }
    }

    private function failItem(int $jobId, int $itemId, string $error): void
    {
        $message = self::cleanError($error);
        $this->jobs->updateItem($itemId, [
            'status' => 'failed',
            'error' => $message,
            'finished_at' => time(),
        ]);
        $this->log("job #{$jobId} item #{$itemId} failed: {$message}");
    }

    private function outputPath(string $file): string
    {
        return rtrim($this->config->outputDir, '/').'/'.basename($file);
    }

    public static function cleanError(string $message): string
    {
        $message = trim(preg_replace('/\s+/u', ' ', $message) ?? $message);

        return $message === '' ? 'unknown error' : mb_substr($message, 0, 500);
    }

    private function log(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($message);
        }
    }
}
