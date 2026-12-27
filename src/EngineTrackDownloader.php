<?php

namespace SongGrab;

use Songbook\Engine\Song;
use Songbook\Engine\TrackProcessor;
use Songbook\Engine\TrackResult;

/**
 * Songbook's TrackProcessor wired to SongGrab's directories.
 *
 * No yt-dlp download archive is configured: SongGrab decides whether a video
 * was already downloaded by checking its own job history and OUTPUT_DIR, so a
 * file the user moved away is fetched again instead of being skipped forever.
 */
final class EngineTrackDownloader implements TrackDownloader
{
    private readonly TrackProcessor $processor;

    public function __construct(Config $config)
    {
        $this->processor = new TrackProcessor(
            stateDir: $config->engineStateDir(),
            outputDir: $config->outputDir,
            archivePath: null,
            cookies: $config->cookiesFile(),
            sleep: $config->sleepSeconds,
        );
    }

    public function process(Song $song, callable $onStage): TrackResult
    {
        return $this->processor->process($song, $onStage);
    }
}
