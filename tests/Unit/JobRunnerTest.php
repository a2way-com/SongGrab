<?php

use Songbook\Engine\Song;
use Songbook\Engine\TrackProcessor;
use Songbook\Engine\TrackResult;
use SongGrab\Config;
use SongGrab\Database;
use SongGrab\JobRunner;
use SongGrab\JobStore;
use SongGrab\TrackDownloader;
use SongGrab\YouTubeMetadata;

function songgrabRunnerEnv(): array
{
    $dir = sys_get_temp_dir().'/songgrab-runner-'.bin2hex(random_bytes(4));
    $config = new Config(dataDir: $dir.'/data', outputDir: $dir.'/output', sleepSeconds: 0.0);
    $config->ensureDirectories();
    $store = new JobStore(new Database($config->databasePath()));

    return [$config, $store, $dir];
}

function removeSongGrabTree(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

function fakeMetadata(array $seeds = [], array $playlist = [], ?string $playlistError = null): YouTubeMetadata
{
    return new class($seeds, $playlist, $playlistError) implements YouTubeMetadata
    {
        public array $probed = [];

        public ?string $playlistError;

        public function __construct(private array $seeds, private array $playlist, ?string $playlistError)
        {
            $this->playlistError = $playlistError;
        }

        public function playlist(string $url): array
        {
            if ($this->playlistError !== null) {
                throw new RuntimeException($this->playlistError);
            }

            return ['title' => 'Test Playlist', 'entries' => $this->playlist];
        }

        public function seed(string $url, string $videoId): array
        {
            $this->probed[] = $videoId;

            return $this->seeds[$videoId] ?? ['title' => '', 'album' => '', 'artists' => []];
        }
    };
}

function fakeDownloader(string $outputDir, array $failures = []): TrackDownloader
{
    return new class($outputDir, $failures) implements TrackDownloader
    {
        public array $processed = [];

        public array $stages = [];

        public array $failures;

        public function __construct(private string $outputDir, array $failures)
        {
            $this->failures = $failures;
        }

        public function process(Song $song, callable $onStage): TrackResult
        {
            $this->processed[] = $song;
            $onStage(TrackProcessor::STAGE_DOWNLOADING);
            $this->stages[$song->videoId][] = 'downloading';
            $onStage(TrackProcessor::STAGE_TAGGING);
            $this->stages[$song->videoId][] = 'tagging';

            if (isset($this->failures[$song->videoId])) {
                return TrackResult::failure($song, $this->failures[$song->videoId]);
            }

            $file = $song->title.'.m4a';
            file_put_contents($this->outputDir.'/'.$file, 'fake audio');

            return TrackResult::success($song, $file, true);
        }
    };
}

it('processes a single video using its YouTube Music seed metadata', function () {
    [$config, $store, $dir] = songgrabRunnerEnv();
    $youtube = fakeMetadata([
        'aaaaaaaaaaa' => ['title' => 'YTM Title', 'album' => 'YTM Album', 'artists' => ['Artist One', 'Artist Two']],
    ]);
    $downloader = fakeDownloader($config->outputDir);
    $runner = new JobRunner($config, $store, $youtube, $downloader);

    $job = $store->createJob('https://www.youtube.com/watch?v=aaaaaaaaaaa', 'video');
    expect($runner->runNext())->toBeTrue()
        ->and($runner->runNext())->toBeFalse();

    $finished = $store->getJob($job['id']);
    expect($finished['status'])->toBe('completed')
        ->and($finished['title'])->toBe('YTM Title')
        ->and($finished['counts']['done'])->toBe(1)
        ->and($finished['items'][0])->toMatchArray([
            'video_id' => 'aaaaaaaaaaa',
            'title' => 'YTM Title',
            'album' => 'YTM Album',
            'artists' => ['Artist One', 'Artist Two'],
            'status' => 'done',
            'file' => 'YTM Title.m4a',
        ])
        ->and($downloader->processed)->toHaveCount(1)
        ->and($downloader->processed[0]->videoId)->toBe('aaaaaaaaaaa')
        ->and($downloader->processed[0]->title)->toBe('YTM Title')
        ->and($downloader->processed[0]->line)->toBe(0)
        ->and($downloader->stages['aaaaaaaaaaa'])->toBe(['downloading', 'tagging'])
        ->and(is_file($config->outputDir.'/YTM Title.m4a'))->toBeTrue();

    removeSongGrabTree($dir);
});

it('falls back to the playlist title when the seed has no title', function () {
    [$config, $store, $dir] = songgrabRunnerEnv();
    $youtube = new class implements YouTubeMetadata
    {
        public function playlist(string $url): array
        {
            return ['title' => '', 'entries' => [['video_id' => 'aaaaaaaaaaa', 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa', 'title' => 'From Playlist']]];
        }

        public function seed(string $url, string $videoId): array
        {
            return ['title' => '', 'album' => '', 'artists' => []];
        }
    };
    $downloader = fakeDownloader($config->outputDir);
    $runner = new JobRunner($config, $store, $youtube, $downloader);

    $job = $store->createJob('https://www.youtube.com/playlist?list=PL1', 'playlist');
    $runner->runNext();

    $finished = $store->getJob($job['id']);
    expect($finished['status'])->toBe('completed')
        ->and($finished['items'][0]['title'])->toBe('From Playlist')
        ->and($finished['items'][0]['artists'])->toBe([]);

    removeSongGrabTree($dir);
});

it('skips a video whose file is already in OUTPUT_DIR, and fetches it again when it is gone', function () {
    [$config, $store, $dir] = songgrabRunnerEnv();
    $youtube = fakeMetadata(['aaaaaaaaaaa' => ['title' => 'Title', 'album' => '', 'artists' => ['Artist']]]);
    $downloader = fakeDownloader($config->outputDir);
    $runner = new JobRunner($config, $store, $youtube, $downloader);

    $first = $store->createJob('https://www.youtube.com/watch?v=aaaaaaaaaaa', 'video');
    $runner->runNext();
    expect($store->getJob($first['id'])['items'][0]['file'])->toBe('Title.m4a');

    $second = $store->createJob('https://www.youtube.com/watch?v=aaaaaaaaaaa', 'video');
    $runner->runNext();
    $secondJob = $store->getJob($second['id']);
    expect($secondJob['status'])->toBe('completed')
        ->and($secondJob['title'])->toBe('Title')
        ->and($secondJob['items'][0]['status'])->toBe('skipped')
        ->and($secondJob['items'][0]['file'])->toBe('Title.m4a')
        ->and($secondJob['counts']['skipped'])->toBe(1)
        ->and($downloader->processed)->toHaveCount(1);

    unlink($config->outputDir.'/Title.m4a');
    $third = $store->createJob('https://www.youtube.com/watch?v=aaaaaaaaaaa', 'video');
    $runner->runNext();
    $thirdJob = $store->getJob($third['id']);
    expect($thirdJob['items'][0]['status'])->toBe('done')
        ->and($downloader->processed)->toHaveCount(2)
        ->and(is_file($config->outputDir.'/Title.m4a'))->toBeTrue();

    removeSongGrabTree($dir);
});

it('expands a playlist and retries only its failed track', function () {
    [$config, $store, $dir] = songgrabRunnerEnv();
    $playlist = [
        ['video_id' => 'aaaaaaaaaaa', 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa', 'title' => 'One'],
        ['video_id' => 'bbbbbbbbbbb', 'url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb', 'title' => 'Two'],
        ['video_id' => 'ccccccccccc', 'url' => 'https://www.youtube.com/watch?v=ccccccccccc', 'title' => 'Three'],
    ];
    $youtube = fakeMetadata([
        'aaaaaaaaaaa' => ['title' => 'One', 'album' => 'Album', 'artists' => ['A']],
        'bbbbbbbbbbb' => ['title' => 'Two', 'album' => 'Album', 'artists' => ['B']],
        'ccccccccccc' => ['title' => 'Three', 'album' => 'Album', 'artists' => ['C']],
    ], $playlist);
    $downloader = fakeDownloader($config->outputDir, ['bbbbbbbbbbb' => 'boom']);
    $runner = new JobRunner($config, $store, $youtube, $downloader);

    $job = $store->createJob('https://music.youtube.com/playlist?list=OLAK5uy_abc', 'playlist');
    $runner->runNext();

    $finished = $store->getJob($job['id']);
    expect($finished['status'])->toBe('partial')
        ->and($finished['title'])->toBe('Test Playlist')
        ->and($finished['counts'])->toMatchArray(['total' => 3, 'done' => 2, 'failed' => 1, 'pending' => 0])
        ->and(array_column($finished['items'], 'status'))->toBe(['done', 'failed', 'done'])
        ->and($finished['items'][1]['error'])->toBe('boom')
        ->and($downloader->processed)->toHaveCount(3);

    expect($store->resetJobForRetry($job['id']))->toBeTrue();
    $downloader->failures = [];
    $runner->runNext();

    $retried = $store->getJob($job['id']);
    expect($retried['status'])->toBe('completed')
        ->and($retried['counts'])->toMatchArray(['done' => 3, 'failed' => 0, 'pending' => 0])
        ->and($downloader->processed)->toHaveCount(4)
        ->and($downloader->processed[3]->videoId)->toBe('bbbbbbbbbbb');

    removeSongGrabTree($dir);
});

it('fails a job whose playlist cannot be expanded, and can retry it', function () {
    [$config, $store, $dir] = songgrabRunnerEnv();
    $youtube = fakeMetadata([], [], 'No playable videos were found in this playlist.');
    $downloader = fakeDownloader($config->outputDir);
    $runner = new JobRunner($config, $store, $youtube, $downloader);

    $job = $store->createJob('https://www.youtube.com/playlist?list=PL1', 'playlist');
    $runner->runNext();

    $failed = $store->getJob($job['id']);
    expect($failed['status'])->toBe('failed')
        ->and($failed['error'])->toBe('No playable videos were found in this playlist.')
        ->and($failed['items'])->toBe([])
        ->and($downloader->processed)->toBe([]);

    expect($store->resetJobForRetry($job['id']))->toBeTrue();
    $runner = new JobRunner($config, $store, fakeMetadata(), $downloader);
    $runner->runNext();

    // It failed again, not silently completed.
    expect($store->getJob($job['id'])['status'])->toBe('failed');

    removeSongGrabTree($dir);
});

it('cleans long multi-line error messages', function () {
    expect(JobRunner::cleanError("  first line\n\tsecond   line  "))->toBe('first line second line')
        ->and(JobRunner::cleanError('   '))->toBe('unknown error');
});
