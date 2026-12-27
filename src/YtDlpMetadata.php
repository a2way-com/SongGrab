<?php

namespace SongGrab;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Uses yt-dlp's JSON output to expand playlists and read the seed metadata
 * (title, album, artists) from YouTube / YouTube Music itself.
 */
final class YtDlpMetadata implements YouTubeMetadata
{
    public function __construct(
        private readonly string $binary = 'yt-dlp',
        private readonly ?string $cookiesPath = null,
    ) {}

    public function playlist(string $url): array
    {
        $json = $this->fetchJson($url, ['--flat-playlist', '--dump-single-json', '--skip-download']);
        $entries = $json['_type'] === 'playlist' && is_array($json['entries'] ?? null)
            ? $json['entries']
            : [$json];

        $tracks = [];
        $seen = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $videoId = $this->entryVideoId($entry);
            if ($videoId === null || isset($seen[$videoId])) {
                continue;
            }
            $seen[$videoId] = true;
            $title = is_string($entry['title'] ?? null) ? trim($entry['title']) : '';
            $tracks[] = [
                'video_id' => $videoId,
                'url' => YouTubeLink::watchUrl($videoId),
                'title' => $title,
            ];
        }

        if ($tracks === []) {
            throw new RuntimeException('No playable videos were found in this playlist.');
        }

        return [
            'title' => self::firstText($json['title'] ?? null) ?? '',
            'entries' => $tracks,
        ];
    }

    public function seed(string $url, string $videoId): array
    {
        $json = $this->fetchJson(YouTubeLink::watchUrl($videoId), [
            '--dump-single-json',
            '--skip-download',
            '--no-playlist',
        ]);

        $title = self::firstText($json['track'] ?? null)
            ?? self::firstText($json['title'] ?? null)
            ?? '';

        $album = self::firstText($json['album'] ?? null)
            ?? self::firstText($json['album_title'] ?? null)
            ?? '';

        $artists = [];
        if (is_array($json['artists'] ?? null)) {
            foreach ($json['artists'] as $artist) {
                $name = self::firstText($artist);
                if ($name !== null) {
                    $artists[] = $name;
                }
            }
        }
        if ($artists === []) {
            $artist = self::firstText($json['artist'] ?? null)
                ?? self::firstText($json['creator'] ?? null)
                ?? self::firstText($json['uploader'] ?? null)
                ?? self::firstText($json['channel'] ?? null);
            if ($artist !== null) {
                $artist = preg_replace('/\s*-\s*Topic$/iu', '', $artist) ?? $artist;
                $artist = trim($artist);
                if ($artist !== '') {
                    $artists[] = $artist;
                }
            }
        }

        return [
            'title' => $title,
            'album' => $album,
            'artists' => array_values(array_unique($artists)),
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function entryVideoId(array $entry): ?string
    {
        $id = is_string($entry['id'] ?? null) ? trim($entry['id']) : '';
        if (YouTubeLink::isVideoId($id)) {
            return $id;
        }

        $url = is_string($entry['url'] ?? null) ? $entry['url'] : '';
        if ($url !== '') {
            try {
                $link = YouTubeLink::parse($url);

                return $link->kind === 'video' ? $link->videoId : null;
            } catch (\InvalidArgumentException) {
                return null;
            }
        }

        return null;
    }

    private static function firstText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value !== '' ? $value : null;
    }

    /**
     * @param  list<string>  $options
     * @return array<string, mixed>
     */
    private function fetchJson(string $url, array $options): array
    {
        $command = [$this->binary, ...$options, '--no-warnings'];
        if ($this->cookiesPath !== null && is_file($this->cookiesPath)) {
            array_push($command, '--cookies', $this->cookiesPath);
        }
        array_push($command, $url);

        $process = new Process($command);
        $process->setTimeout(180);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException($this->errorMessage($process));
        }

        $json = json_decode($process->getOutput(), true);
        if (! is_array($json)) {
            throw new RuntimeException('yt-dlp did not return readable video information.');
        }

        return $json;
    }

    private function errorMessage(Process $process): string
    {
        $output = trim($process->getErrorOutput() ?: $process->getOutput());
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $output) ?: [])));
        $message = $lines === [] ? 'yt-dlp failed' : implode(' | ', array_slice($lines, -2));

        return mb_substr($message, 0, 500);
    }
}
