<?php

namespace SongGrab;

use RuntimeException;

/**
 * Paths and tunables read from SONGGRAB_* environment variables.
 */
final readonly class Config
{
    public function __construct(
        public string $dataDir,
        public string $outputDir,
        public ?string $cookiesPath = null,
        public float $sleepSeconds = 1.0,
        public string $ytDlpBinary = 'yt-dlp',
    ) {}

    public static function fromEnv(): self
    {
        $data = rtrim((string) (getenv('SONGGRAB_DATA') ?: '/data'), '/');
        $output = rtrim((string) (getenv('SONGGRAB_OUTPUT') ?: '/output'), '/');
        $cookies = trim((string) (getenv('SONGGRAB_COOKIES') ?: ''));
        if ($cookies === '') {
            $cookies = ($data === '' ? '' : $data).'/cookies.txt';
        }
        $sleep = (float) (getenv('SONGGRAB_SLEEP') ?: '1');
        $binary = trim((string) (getenv('SONGGRAB_YTDLP') ?: 'yt-dlp'));

        return new self(
            dataDir: $data === '' ? '/' : $data,
            outputDir: $output === '' ? '/' : $output,
            cookiesPath: $cookies !== '' ? $cookies : null,
            sleepSeconds: $sleep >= 0 ? $sleep : 0.0,
            ytDlpBinary: $binary !== '' ? $binary : 'yt-dlp',
        );
    }

    public function databasePath(): string
    {
        return rtrim($this->dataDir, '/').'/songgrab.sqlite';
    }

    public function engineStateDir(): string
    {
        return rtrim($this->dataDir, '/').'/engine';
    }

    public function cookiesFile(): ?string
    {
        return $this->cookiesPath !== null && is_file($this->cookiesPath) ? $this->cookiesPath : null;
    }

    public function ensureDirectories(): void
    {
        foreach ([$this->dataDir, $this->outputDir, $this->engineStateDir()] as $directory) {
            if (! is_dir($directory) && ! @mkdir($directory, 0777, true) && ! is_dir($directory)) {
                throw new RuntimeException("cannot create {$directory}");
            }
        }
    }
}
