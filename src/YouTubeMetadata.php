<?php

namespace SongGrab;

/**
 * The YouTube-side lookups the job runner needs.
 */
interface YouTubeMetadata
{
    /**
     * A playlist's title and its videos, in playlist order.
     *
     * @return array{title: string, entries: list<array{video_id: string, url: string, title: string}>}
     */
    public function playlist(string $url): array;

    /**
     * Seed metadata from the video's own YouTube / YouTube Music page.
     *
     * @return array{title: string, album: string, artists: list<string>}
     */
    public function seed(string $url, string $videoId): array;
}
