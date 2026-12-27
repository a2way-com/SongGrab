<?php

namespace SongGrab;

use InvalidArgumentException;

/**
 * A YouTube or YouTube Music link that points to one video or one playlist.
 */
final readonly class YouTubeLink
{
    private const ALLOWED_HOSTS = [
        'youtube.com',
        'www.youtube.com',
        'm.youtube.com',
        'music.youtube.com',
        'youtu.be',
        'www.youtu.be',
    ];

    private const VIDEO_ID = '/^[A-Za-z0-9_-]{11}$/';

    private const LIST_ID = '/^[A-Za-z0-9_-]{2,}$/';

    private function __construct(
        public string $url,
        public string $canonical,
        public string $kind,
        public ?string $videoId = null,
        public ?string $listId = null,
    ) {}

    /**
     * Read a link out of anything the Android share sheet (or a paste) sent.
     */
    public static function fromText(string $text): self
    {
        $url = self::extractUrl($text);
        if ($url === null) {
            throw new InvalidArgumentException('No YouTube or YouTube Music link found.');
        }

        return self::parse($url);
    }

    public static function extractUrl(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        if (preg_match('~https?://[^\s<>"\']+~i', $text, $matches) === 1) {
            return self::trimUrl($matches[0]);
        }

        if (preg_match('~(?:^|\s)((?:(?:www|m|music)\.)?(?:youtube\.com|youtu\.be)/[^\s<>"\']+)~i', $text, $matches) === 1) {
            return self::trimUrl('https://'.$matches[1]);
        }

        return null;
    }

    public static function parse(string $url): self
    {
        $url = trim($url);
        if (! preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) {
            $url = 'https://'.$url;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host'])) {
            throw new InvalidArgumentException('That does not look like a valid link.');
        }

        $host = strtolower($parts['host']);
        if (! in_array($host, self::ALLOWED_HOSTS, true)) {
            throw new InvalidArgumentException('Only YouTube and YouTube Music links are supported.');
        }

        $path = rtrim($parts['path'] ?? '', '/');
        $query = [];
        parse_str($parts['query'] ?? '', $query);

        if ($host === 'youtu.be' || $host === 'www.youtu.be') {
            $videoId = ltrim($path, '/');
            if (self::isVideoId($videoId)) {
                return self::video($url, $videoId);
            }

            throw new InvalidArgumentException('This YouTube link does not point to a video.');
        }

        if ($path === '/watch' && isset($query['v']) && is_string($query['v']) && self::isVideoId($query['v'])) {
            // A watch link can also carry a mix/playlist id; the shared song is the video.
            return self::video($url, $query['v']);
        }

        if (preg_match('~^/(?:shorts|embed|live)/([^/]+)$~', $path, $matches) === 1 && self::isVideoId($matches[1])) {
            return self::video($url, $matches[1]);
        }

        if ($path === '/playlist' && isset($query['list']) && is_string($query['list']) && preg_match(self::LIST_ID, $query['list']) === 1) {
            $playlistHost = $host === 'music.youtube.com' ? 'music.youtube.com' : 'www.youtube.com';
            $canonical = "https://{$playlistHost}/playlist?list={$query['list']}";

            return new self($url, $canonical, 'playlist', null, $query['list']);
        }

        throw new InvalidArgumentException('This YouTube link does not point to a video or playlist.');
    }

    public static function watchUrl(string $videoId): string
    {
        return 'https://www.youtube.com/watch?v='.$videoId;
    }

    public static function isVideoId(string $value): bool
    {
        return preg_match(self::VIDEO_ID, $value) === 1;
    }

    private static function video(string $url, string $videoId): self
    {
        return new self($url, self::watchUrl($videoId), 'video', $videoId);
    }

    private static function trimUrl(string $url): string
    {
        return rtrim($url, ".,;:!?)]}>'\"");
    }
}
