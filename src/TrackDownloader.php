<?php

namespace SongGrab;

use Songbook\Engine\Song;
use Songbook\Engine\TrackProcessor;
use Songbook\Engine\TrackResult;

/**
 * Turns one seeded song into a finished file through the Songbook engine.
 */
interface TrackDownloader
{
    /**
     * @param  callable(string): void  $onStage  receives TrackProcessor::STAGE_*
     */
    public function process(Song $song, callable $onStage): TrackResult;
}
